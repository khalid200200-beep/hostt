<?php

declare(strict_types=1);

namespace Tests\RealDocker;

use App\Models\Server;
use App\Models\Subscription;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\Fixtures\RealV2StackFixtures;
use Tests\TestCase;

/**
 * DeployPilot V2 Real Docker Universal Hosting Verification Suite.
 *
 * Exercises RealDockerDeploymentProvider + deployment-worker/worker.php (NOT MockDeploymentProvider)
 * across ALL 14 technologies + Full-Stack Multi-Service Monorepo, verifying all 15 mandatory lifecycle steps:
 *  1. File upload (SHA-256 verified)
 *  2. Automatic stack detection
 *  3. Requirement analysis
 *  4. Deployment plan creation
 *  5. Real Docker image build (OCI sha256 digest verified via docker image inspect)
 *  6. Real container startup (non-root UID, cap-drop=ALL, cgroup RAM/CPU enforced)
 *  7. Real database connection over isolated per-project Docker network when needed
 *  8. Real HTTP response check against live loopback port
 *  9. Core functional execution (SSR, REST POST/GET, SQL/NoSQL write & read, logical DB backup & live restore)
 * 10. Deploy v2 update (blue/green zero-downtime promotion)
 * 11. Deploy intentional failing v3 update (build/health failure + AI Deployment Doctor diagnosis)
 * 12. Verify live v2 release stayed running and serving HTTP 200 uninterrupted
 * 13. Digest-pinned Rollback to v1
 * 14. Stop, Start, and Restart runtime controls (verifying container state & HTTP availability)
 * 15. Delete project and verify 100% safe cleanup of containers, volumes, networks, and images
 *     without touching pre-existing host containers (deploypilot-local-pg, deploypilot-local-redis).
 */
class V2RealDockerUniversalStacksTest extends TestCase
{
    use RefreshDatabase;

    private string $ownerToken;

    private string $tenantId;

    private string $gatewayDir;

    private string $workDir;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->gatewayDir = sys_get_temp_dir().'/dp_real_gw_'.bin2hex(random_bytes(4));
        $this->workDir = sys_get_temp_dir().'/dp_real_wrk_'.bin2hex(random_bytes(4));

        // Force REAL DOCKER engine BEFORE any service resolution
        Config::set('deploypilot.deployment_provider', 'real_docker');
        Config::set('deploypilot.worker.nginx_sites_dir', $this->gatewayDir);
        Config::set('deploypilot.worker.work_dir', $this->workDir);
        Config::set('deploypilot.worker.build_timeout_seconds', 420);
        Config::set('deploypilot.worker.health_timeout_seconds', 60);

        $this->seed(PlanSeeder::class);

        // Enable live host telemetry from /proc/meminfo & disk_free_space on our local Linux VM
        Server::query()->update([
            'use_live_host_telemetry' => true,
            'max_concurrent_builds' => 1,
            'min_mem_available_mb' => 2048,
            'min_disk_free_gb' => 15,
        ]);

        $reg = $this->postJson('/api/v1/auth/register', [
            'name' => 'Real Docker V2 Operator',
            'email' => 'real-docker@test.invalid',
            'password' => 'StrongPass#2026!',
            'plan_code' => 'business',
        ])->assertCreated();

        $this->ownerToken = $reg->json('data.access_token');
        $this->tenantId = $reg->json('data.user.current_tenant_id');
        Subscription::query()->where('tenant_id', $this->tenantId)->update(['status' => 'active']);
    }

    public function test_real_docker_15_step_lifecycle_01_html_static(): void
    {
        $this->executeFifteenStepLifecycle('html-static');
    }

    public function test_real_docker_15_step_lifecycle_02_react_vite(): void
    {
        $this->executeFifteenStepLifecycle('react-vite');
    }

    public function test_real_docker_15_step_lifecycle_03_vuejs(): void
    {
        $this->executeFifteenStepLifecycle('vuejs');
    }

    public function test_real_docker_15_step_lifecycle_04_angular(): void
    {
        $this->executeFifteenStepLifecycle('angular');
    }

    public function test_real_docker_15_step_lifecycle_05_nextjs_ssr(): void
    {
        $this->executeFifteenStepLifecycle('nextjs');
    }

    public function test_real_docker_15_step_lifecycle_06_node_express_postgresql(): void
    {
        $this->executeFifteenStepLifecycle('node-express', 'postgresql');
    }

    public function test_real_docker_15_step_lifecycle_07_laravel_mysql(): void
    {
        $this->executeFifteenStepLifecycle('laravel-mysql', 'mysql');
    }

    public function test_real_docker_15_step_lifecycle_08_wordpress_mysql(): void
    {
        $this->executeFifteenStepLifecycle('wordpress', 'mysql');
    }

    public function test_real_docker_15_step_lifecycle_09_python_fastapi(): void
    {
        $this->executeFifteenStepLifecycle('python-fastapi');
    }

    public function test_real_docker_15_step_lifecycle_10_python_django(): void
    {
        $this->executeFifteenStepLifecycle('python-django');
    }

    public function test_real_docker_15_step_lifecycle_11_go_http(): void
    {
        $this->executeFifteenStepLifecycle('go-http');
    }

    public function test_real_docker_15_step_lifecycle_12_aspnet_core(): void
    {
        $this->executeFifteenStepLifecycle('aspnet-core');
    }

    public function test_real_docker_15_step_lifecycle_13_java_spring_boot(): void
    {
        $this->executeFifteenStepLifecycle('java-spring');
    }

    public function test_real_docker_15_step_lifecycle_14_custom_dockerfile(): void
    {
        $this->executeFifteenStepLifecycle('custom-dockerfile');
    }

    public function test_real_docker_15_fullstack_multiservice_monorepo_with_postgres_mongo_redis_ws_worker_scheduler_and_volume(): void
    {
        $t0 = microtime(true);

        $proj = $this->withToken($this->ownerToken)->postJson('/api/v1/projects', [
            'name' => 'FullStack MultiService Suite',
            'deploy_method' => 'zip',
            'ram_limit_mb' => 512,
            'cpu_limit_millicores' => 1000,
            'storage_limit_mb' => 2048,
        ])->assertCreated();
        $projectId = (string) $proj->json('data.id');

        try {
            // Provision 3 real managed data containers on the project's isolated Docker bridge network: PostgreSQL + MongoDB + Redis
            $pg = $this->withToken($this->ownerToken)
                ->postJson("/api/v1/projects/{$projectId}/databases", ['engine' => 'postgresql', 'name' => 'pgmain'])
                ->assertCreated();
            $this->assertSame('ready', $pg->json('data.status'));
            $this->assertTrue($this->isDockerContainerRunning((string) $pg->json('data.container_identifier')));

            $mongo = $this->withToken($this->ownerToken)
                ->postJson("/api/v1/projects/{$projectId}/databases", ['engine' => 'mongodb', 'name' => 'mongodocs'])
                ->assertCreated();
            $this->assertSame('ready', $mongo->json('data.status'));
            $this->assertTrue($this->isDockerContainerRunning((string) $mongo->json('data.container_identifier')));

            $redis = $this->withToken($this->ownerToken)
                ->postJson("/api/v1/projects/{$projectId}/databases", ['engine' => 'redis', 'name' => 'rediscache'])
                ->assertCreated();
            $this->assertSame('ready', $redis->json('data.status'));
            $this->assertTrue($this->isDockerContainerRunning((string) $redis->json('data.container_identifier')));

            // Provision real Persistent Volume mounted at /app/storage/shared on the 'api' service
            $vol = $this->withToken($this->ownerToken)
                ->postJson("/api/v1/projects/{$projectId}/volumes", [
                    'name' => 'shared_data',
                    'service_name' => 'api',
                    'mount_path' => '/app/storage/shared',
                    'size_quota_mb' => 256,
                ])->assertCreated();
            $dockerVolName = (string) $vol->json('data.docker_volume_name');
            $this->assertNotEmpty($dockerVolName);

            // Upload Full-Stack Multi-Service ZIP (frontend + api + websocket + worker + scheduler)
            $zipV1 = RealV2StackFixtures::buildFullStackMultiServiceZip('v1');
            $artifactV1 = $this->uploadZipArchive($projectId, $zipV1);
            @unlink($zipV1);

            $analysis = $this->withToken($this->ownerToken)
                ->postJson("/api/v1/projects/{$projectId}/analyses", ['artifact_id' => $artifactV1])
                ->assertStatus(202);
            $this->assertTrue((bool) $analysis->json('data.is_monorepo'));
            $this->assertSame('ready', $analysis->json('data.status'));
            $this->assertCount(5, (array) $analysis->json('data.detected_services'));

            // Deploy all 5 application services onto isolated Docker bridge network
            $dep = $this->withToken($this->ownerToken)
                ->postJson("/api/v1/projects/{$projectId}/deployments", [
                    'artifact_id' => $artifactV1,
                    'analysis_id' => $analysis->json('data.id'),
                    'idempotency_key' => 'idem-fullstack-v1',
                ])->assertStatus(202);

            $this->assertSame('LIVE', $dep->json('data.state'));
            $this->assertSame('real_docker', $dep->json('data.provider'));
            $topology = (array) $dep->json('data.service_topology');
            $this->assertCount(5, $topology);

            $frontendPort = (int) $dep->json('data.release.upstream_port');
            $wsService = collect($topology)->firstWhere('name', 'websocket');
            $wsPort = (int) ($wsService['upstream_port'] ?? 0);
            $this->assertGreaterThan(1024, $frontendPort);
            $this->assertGreaterThan(1024, $wsPort);

            // Allow 1.2s for worker & scheduler to write at least 1 heartbeat/tick into Redis
            usleep(1200000);

            // 1. Verify full end-to-end topology through Frontend -> API -> PostgreSQL + MongoDB + Redis (Worker & Scheduler keys) + Persistent Volume + WebSocket
            $topoHttp = $this->httpRequest('GET', "http://127.0.0.1:{$frontendPort}/topology");
            $this->assertSame(200, $topoHttp['status'], 'Topology body: '.$topoHttp['body']);
            $topoJson = json_decode($topoHttp['body'], true);
            $this->assertIsArray($topoJson);
            $this->assertTrue((bool) ($topoJson['ok'] ?? false), 'Topology payload: '.$topoHttp['body']);
            $this->assertSame('v1', $topoJson['version']);
            $this->assertGreaterThanOrEqual(1, (int) ($topoJson['api']['pg_rows'] ?? 0));
            $this->assertGreaterThanOrEqual(1, (int) ($topoJson['api']['mongo_docs'] ?? 0));
            $this->assertStringStartsWith('alive:', (string) ($topoJson['api']['worker_heartbeat'] ?? ''));
            $this->assertStringStartsWith('scheduled:', (string) ($topoJson['api']['scheduler_tick'] ?? ''));
            $this->assertSame('v1', $topoJson['api']['persistent_storage'] ?? '');

            // 2. Verify real WebSocket RFC 6455 HTTP/1.1 101 Switching Protocols upgrade on websocket container!
            $wsUpgrade = $this->verifyWebSocketHandshake($wsPort);
            $this->assertTrue($wsUpgrade, 'WebSocket RFC 6455 handshake did not return 101 Switching Protocols');

            // 3. Restart all multi-service containers & verify persistent volume file survived container restart!
            $this->withToken($this->ownerToken)
                ->postJson("/api/v1/projects/{$projectId}/restart")
                ->assertOk();
            usleep(1500000);

            $topoAfterRestart = $this->httpRequest('GET', "http://127.0.0.1:{$frontendPort}/topology");
            $this->assertSame(200, $topoAfterRestart['status']);
            $afterJson = json_decode($topoAfterRestart['body'], true);
            $this->assertSame('v1,v1', $afterJson['api']['persistent_storage'] ?? '');

            // 4. Collect live Docker stats metrics across all 8 containers (5 app services + 3 data services)
            $metricsResp = $this->withToken($this->ownerToken)
                ->getJson("/api/v1/projects/{$projectId}/metrics?refresh=1")
                ->assertOk();
            $metricsRows = (array) $metricsResp->json('data.metrics');
            $this->assertGreaterThanOrEqual(5, count($metricsRows));

            $totalRamMb = array_sum(array_map(fn ($m) => (float) ($m['ram_used_mb'] ?? 0), $metricsRows));

            // 5. Destroy project & verify all 8 containers, 4 volumes, network, and 5 images are removed cleanly
            $del = $this->withToken($this->ownerToken)
                ->deleteJson("/api/v1/projects/{$projectId}")
                ->assertOk();

            $this->assertZeroDockerFootprintForProject($projectId);
            $this->assertHostBaselineContainersUntouched();

            $this->recordEvidence('fullstack-multiservice', [
                'detected_framework' => 'node-express (5-service monorepo)',
                'services_verified' => ['frontend', 'api', 'websocket', 'worker', 'scheduler', 'postgresql', 'mongodb', 'redis', 'persistent_volume'],
                'test_url' => "http://127.0.0.1:{$frontendPort}/topology",
                'ws_url' => "ws://127.0.0.1:{$wsPort}",
                'image_digest' => (string) $dep->json('data.release.image_digest'),
                'http_status' => 200,
                'websocket_101_upgrade' => true,
                'measured_ram_mb' => round($totalRamMb, 2),
                'duration_seconds' => round(microtime(true) - $t0, 2),
                'cleanup' => $del->json('data'),
            ]);
        } catch (\Throwable $e) {
            $this->emergencyCleanupProject($projectId);
            throw $e;
        }
    }

    /**
     * Execute all 15 mandatory lifecycle steps on real Docker for a single technology stack.
     */
    private function executeFifteenStepLifecycle(string $stack, ?string $dbEngine = null): void
    {
        $t0 = microtime(true);

        $proj = $this->withToken($this->ownerToken)->postJson('/api/v1/projects', [
            'name' => "Real V2 {$stack}",
            'deploy_method' => 'zip',
            'ram_limit_mb' => in_array($stack, ['java-spring', 'nextjs', 'wordpress'], true) ? 768 : 512,
            'cpu_limit_millicores' => 1000,
            'storage_limit_mb' => 2048,
        ])->assertCreated();
        $projectId = (string) $proj->json('data.id');

        try {
            // STEP 1: Upload v1 ZIP Archive (SHA-256 verified)
            $zipV1 = RealV2StackFixtures::buildStackZip($stack, 'v1');
            $artifactV1 = $this->uploadZipArchive($projectId, $zipV1);
            @unlink($zipV1);

            // STEP 2 & STEP 3: Auto-detect technology & analyze requirements
            $analysisV1 = $this->withToken($this->ownerToken)
                ->postJson("/api/v1/projects/{$projectId}/analyses", ['artifact_id' => $artifactV1])
                ->assertStatus(202);

            $analysisV1Id = (string) $analysisV1->json('data.id');
            $this->assertSame($stack, $analysisV1->json('data.detected_framework'), "Auto-detector mismatch for {$stack}");
            $this->assertNotEmpty($analysisV1->json('data.detected_runtime'));

            // STEP 4: Deployment plan & missing environment / managed DB provisioning when required
            $buildPlan = (array) $analysisV1->json('data.build_plan');
            $this->assertSame($stack, $buildPlan['framework'] ?? '');

            $dbContainerId = null;
            if ($dbEngine !== null) {
                // Before provisioning DB, analysis requires DB credentials (needs_configuration)
                $this->assertSame('needs_configuration', $analysisV1->json('data.status'));

                $dbResp = $this->withToken($this->ownerToken)
                    ->postJson("/api/v1/projects/{$projectId}/databases", [
                        'engine' => $dbEngine,
                        'name' => 'main',
                    ])->assertCreated();

                $dbContainerId = (string) $dbResp->json('data.container_identifier');
                $this->assertSame('ready', $dbResp->json('data.status'));
                $this->assertTrue($this->isDockerContainerRunning($dbContainerId), "Managed {$dbEngine} container must be running");
            }

            if ($stack === 'laravel-mysql') {
                $this->withToken($this->ownerToken)
                    ->putJson("/api/v1/projects/{$projectId}/environment/APP_KEY", [
                        'value' => 'base64:'.base64_encode(random_bytes(32)),
                        'is_secret' => true,
                    ])->assertOk();
            }

            // Refresh analysis readiness after configuring required env/DB
            $readyCheck = $this->withToken($this->ownerToken)
                ->getJson("/api/v1/analyses/{$analysisV1Id}")
                ->assertOk();
            $this->assertSame('ready', $readyCheck->json('data.status'));

            // STEP 5 & STEP 6: Real Docker image build & real isolated container startup
            $approveMigrations = $stack === 'laravel-mysql';
            $depV1 = $this->withToken($this->ownerToken)
                ->postJson("/api/v1/projects/{$projectId}/deployments", [
                    'artifact_id' => $artifactV1,
                    'analysis_id' => $analysisV1Id,
                    'idempotency_key' => "idem-{$stack}-v1",
                    'approve_db_migrations' => $approveMigrations,
                ])->assertStatus(202);

            $this->assertSame(
                'LIVE',
                $depV1->json('data.state'),
                "Real Docker v1 deployment failed for {$stack}: ".json_encode($depV1->json('data'))
            );
            $this->assertSame('real_docker', $depV1->json('data.provider'));

            $releaseV1Id = (string) $depV1->json('data.release.id');
            $imageRefV1 = (string) $depV1->json('data.release.image_reference');
            $digestV1 = (string) $depV1->json('data.release.image_digest');
            $containerV1 = (string) $depV1->json('data.release.container_identifier');
            $portV1 = (int) $depV1->json('data.release.upstream_port');

            $this->assertStringStartsWith('sha256:', $digestV1);
            $this->assertTrue($this->dockerImageExists($imageRefV1), "Real Docker image {$imageRefV1} must exist in daemon");
            $this->assertTrue($this->isDockerContainerRunning($containerV1), "Real container {$containerV1} must be running");

            // Verify non-root execution & dropped Linux capabilities via docker inspect
            $inspect = $this->inspectDockerContainer($containerV1);
            $this->assertContains($inspect['Config']['User'] ?? '', ['101:101', '65532:65532']);
            $this->assertContains('ALL', (array) ($inspect['HostConfig']['CapDrop'] ?? []));
            $this->assertGreaterThan(0, (int) ($inspect['HostConfig']['Memory'] ?? 0));

            // STEP 7, STEP 8 & STEP 9: Real DB connection, Real HTTP response check, & Core Functional Execution
            $functionalProof = $this->verifyStackHttpAndCoreFunctionality($stack, $portV1, 'v1', $projectId);

            // Sample real container CPU & RAM metrics via docker stats
            $metricsResp = $this->withToken($this->ownerToken)
                ->getJson("/api/v1/projects/{$projectId}/metrics?refresh=1")
                ->assertOk();
            $metricsList = (array) $metricsResp->json('data.metrics');
            $this->assertNotEmpty($metricsList, "Live docker stats metrics must be recorded for {$stack}");
            $ramUsedMb = (float) ($metricsList[0]['ram_used_mb'] ?? 0.0);
            $cpuPercent = (float) ($metricsList[0]['cpu_percent'] ?? 0.0);

            // For laravel-mysql (which requires a recent encrypted DB backup before live migration updates),
            // AND to test real logical DB backup & live SQL restore on real MySQL/PostgreSQL containers:
            if ($dbEngine !== null) {
                $backupResp = $this->withToken($this->ownerToken)
                    ->postJson("/api/v1/projects/{$projectId}/backups", ['scope' => 'project_db'])
                    ->assertCreated();
                $backupId = (string) $backupResp->json('data.id');
                $this->assertTrue((bool) $backupResp->json('data.encrypted'));

                // Verify live SQL logical restore drill against the real running DB container!
                $this->withToken($this->ownerToken)
                    ->postJson("/api/v1/backups/{$backupId}/verify-restore", ['apply_live_restore' => true])
                    ->assertOk()
                    ->assertJsonPath('data.status', 'restored_test_ok');
            }

            // STEP 10: Deploy v2 Update -> verify blue/green cutover to v2 and retirement of v1 container
            $zipV2 = RealV2StackFixtures::buildStackZip($stack, 'v2');
            $artifactV2 = $this->uploadZipArchive($projectId, $zipV2);
            @unlink($zipV2);

            $depV2 = $this->withToken($this->ownerToken)
                ->postJson("/api/v1/projects/{$projectId}/deployments", [
                    'artifact_id' => $artifactV2,
                    'idempotency_key' => "idem-{$stack}-v2",
                    'approve_db_migrations' => $approveMigrations,
                ])->assertStatus(202);

            $this->assertSame('LIVE', $depV2->json('data.state'), "v2 update failed for {$stack}: ".json_encode($depV2->json('data')));
            $containerV2 = (string) $depV2->json('data.release.container_identifier');
            $portV2 = (int) $depV2->json('data.release.upstream_port');

            $this->assertFalse($this->isDockerContainerRunning($containerV1), 'Superseded v1 container must be retired after v2 cutover');
            $this->assertTrue($this->isDockerContainerRunning($containerV2), 'Promoted v2 container must be running');
            $this->verifyStackHttpAndCoreFunctionality($stack, $portV2, 'v2', $projectId);

            // STEP 11: Deploy intentional broken v3 update -> must FAIL and trigger AI Deployment Doctor
            $zipBroken = RealV2StackFixtures::buildStackZip($stack, 'broken');
            $artifactBroken = $this->uploadZipArchive($projectId, $zipBroken);
            @unlink($zipBroken);

            $depBroken = $this->withToken($this->ownerToken)
                ->postJson("/api/v1/projects/{$projectId}/deployments", [
                    'artifact_id' => $artifactBroken,
                    'idempotency_key' => "idem-{$stack}-v3-broken",
                    'approve_db_migrations' => $approveMigrations,
                ])->assertStatus(202);

            $this->assertSame('FAILED', $depBroken->json('data.state'), "Broken v3 release should have failed for {$stack}");
            $this->assertNotEmpty($depBroken->json('data.ai_diagnosis.category'), 'AI Deployment Doctor must diagnose failed v3 update');

            // STEP 12: Verify live v2 release stayed running without interruption and STILL serves v2 HTTP 200!
            $this->assertTrue($this->isDockerContainerRunning($containerV2), "Live v2 container for {$stack} must stay alive when v3 fails");
            $this->verifyStackHttpAndCoreFunctionality($stack, $portV2, 'v2', $projectId);

            // STEP 13: Digest-pinned Rollback to v1
            $rollback = $this->withToken($this->ownerToken)
                ->postJson("/api/v1/projects/{$projectId}/rollback", [
                    'target_release_id' => $releaseV1Id,
                    'acknowledge_db_not_rolled_back' => true,
                    'idempotency_key' => "idem-{$stack}-rollback-v1",
                ])->assertStatus(202);

            $this->assertSame('LIVE', $rollback->json('data.state'), "Rollback to v1 failed for {$stack}");
            $this->assertSame($digestV1, $rollback->json('data.release.image_digest'));
            $containerRb = (string) $rollback->json('data.release.container_identifier');
            $portRb = (int) $rollback->json('data.release.upstream_port');

            $this->assertFalse($this->isDockerContainerRunning($containerV2), 'v2 container must be retired after rollback to v1');
            $this->assertTrue($this->isDockerContainerRunning($containerRb), 'Rolled-back v1 container must be running');
            $this->verifyStackHttpAndCoreFunctionality($stack, $portRb, 'v1', $projectId);

            // STEP 14: Stop, Start, and Restart project runtime controls
            $this->withToken($this->ownerToken)->postJson("/api/v1/projects/{$projectId}/stop")->assertOk();
            $this->assertFalse($this->isDockerContainerRunning($containerRb), "Container {$containerRb} must stop after POST /stop");
            $stoppedProbe = $this->httpRequest('GET', "http://127.0.0.1:{$portRb}/");
            $this->assertSame(0, $stoppedProbe['status'], 'Stopped container must not accept HTTP connections');

            $this->withToken($this->ownerToken)->postJson("/api/v1/projects/{$projectId}/start")->assertOk();
            $this->assertTrue($this->isDockerContainerRunning($containerRb), "Container {$containerRb} must start after POST /start");
            $this->waitForContainerHttpReady($stack, $portRb);
            $this->verifyStackHttpAndCoreFunctionality($stack, $portRb, 'v1', $projectId);

            $this->withToken($this->ownerToken)->postJson("/api/v1/projects/{$projectId}/restart")->assertOk();
            $this->assertTrue($this->isDockerContainerRunning($containerRb), "Container {$containerRb} must run after POST /restart");
            $this->waitForContainerHttpReady($stack, $portRb);
            $this->verifyStackHttpAndCoreFunctionality($stack, $portRb, 'v1', $projectId);

            // STEP 15: Delete project and verify 100% safe cleanup of all Docker & gateway resources
            $delResp = $this->withToken($this->ownerToken)
                ->deleteJson("/api/v1/projects/{$projectId}")
                ->assertOk();

            $this->assertFileDoesNotExist("{$this->gatewayDir}/{$projectId}.conf");
            $this->assertZeroDockerFootprintForProject($projectId);
            $this->assertHostBaselineContainersUntouched();

            $this->recordEvidence($stack, [
                'detected_framework' => $stack,
                'detected_runtime' => $analysisV1->json('data.detected_runtime'),
                'database_engine' => $dbEngine ?? 'none',
                'test_url_v1' => "http://127.0.0.1:{$portV1}",
                'test_url_v2' => "http://127.0.0.1:{$portV2}",
                'test_url_rollback' => "http://127.0.0.1:{$portRb}",
                'image_reference' => $imageRefV1,
                'image_digest' => $digestV1,
                'non_root_user' => $inspect['Config']['User'] ?? '',
                'http_status' => $functionalProof['http_status'],
                'functional_check' => $functionalProof['summary'],
                'measured_ram_mb' => round($ramUsedMb, 2),
                'measured_cpu_percent' => round($cpuPercent, 2),
                'duration_seconds' => round(microtime(true) - $t0, 2),
                'all_15_steps_passed' => true,
                'cleanup' => $delResp->json('data'),
            ]);
        } catch (\Throwable $e) {
            $this->emergencyCleanupProject($projectId);
            throw $e;
        }
    }

    /**
     * Verify real HTTP responses AND execute stack-specific core functionality (SQL/ORM/SSR/REST/SPA).
     *
     * @return array{http_status: int, summary: string}
     */
    private function verifyStackHttpAndCoreFunctionality(string $stack, int $port, string $expectedVersion, string $projectId): array
    {
        $base = "http://127.0.0.1:{$port}";

        return match ($stack) {
            'html-static' => (function () use ($base, $expectedVersion) {
                $home = $this->httpRequest('GET', "{$base}/");
                $this->assertSame(200, $home['status']);
                $this->assertStringContainsString("data-version=\"{$expectedVersion}\"", $home['body']);
                $api = $this->httpRequest('GET', "{$base}/api.json");
                $this->assertSame(200, $api['status']);
                $this->assertSame($expectedVersion, json_decode($api['body'], true)['version'] ?? '');

                return ['http_status' => 200, 'summary' => "Served RTL HTML + CSS/JS + /api.json ({$expectedVersion})"];
            })(),

            'react-vite', 'vuejs', 'angular' => (function () use ($stack, $base, $expectedVersion) {
                $home = $this->httpRequest('GET', "{$base}/");
                $this->assertSame(200, $home['status']);
                $this->assertStringContainsString("data-version=\"{$expectedVersion}\"", $home['body']);
                $meta = $this->httpRequest('GET', "{$base}/meta.json");
                $this->assertSame(200, $meta['status']);
                $this->assertSame($expectedVersion, json_decode($meta['body'], true)['version'] ?? '');
                // Verify SPA fallback route serves compiled index.html
                $spaRoute = $this->httpRequest('GET', "{$base}/dashboard/deep-route");
                $this->assertSame(200, $spaRoute['status']);

                return ['http_status' => 200, 'summary' => "Compiled {$stack} production bundle + SPA fallback + /meta.json ({$expectedVersion})"];
            })(),

            'nextjs' => (function () use ($base, $expectedVersion) {
                $ssr1 = $this->httpRequest('GET', "{$base}/");
                $this->assertSame(200, $ssr1['status']);
                $this->assertStringContainsString("Next.js SSR Release {$expectedVersion}", $ssr1['body']);
                $this->assertStringContainsString('Server Rendered At:', $ssr1['body']);
                $api = $this->httpRequest('GET', "{$base}/api/meta");
                $this->assertSame(200, $api['status']);
                $json = json_decode($api['body'], true);
                $this->assertTrue((bool) ($json['ssr'] ?? false));
                $this->assertSame($expectedVersion, $json['version'] ?? '');

                return ['http_status' => 200, 'summary' => "Dynamic Next.js 14 App Router SSR + /api/meta ({$expectedVersion})"];
            })(),

            'node-express' => (function () use ($base, $expectedVersion) {
                $ins = $this->httpRequest('POST', "{$base}/api/items", ['title' => "pg-row-{$expectedVersion}"]);
                $this->assertSame(201, $ins['status'], 'Node+PG POST error: '.$ins['body']);
                $list = $this->httpRequest('GET', "{$base}/api/items");
                $this->assertSame(200, $list['status']);
                $data = json_decode($list['body'], true);
                $this->assertSame($expectedVersion, $data['version'] ?? '');
                $this->assertGreaterThanOrEqual(1, (int) ($data['count'] ?? 0));

                return ['http_status' => 200, 'summary' => "Express REST + live PostgreSQL 16 INSERT/SELECT ({$data['count']} rows)"];
            })(),

            'laravel-mysql' => (function () use ($base, $expectedVersion) {
                $up = $this->httpRequest('GET', "{$base}/up");
                $this->assertSame(200, $up['status'], 'Laravel /up error: '.$up['body']);
                $upJson = json_decode($up['body'], true);
                $this->assertSame($expectedVersion, $upJson['version'] ?? '');
                $this->assertNotEmpty($upJson['laravel_version'] ?? '');

                $ins = $this->httpRequest('POST', "{$base}/api/notes", ['body' => "mysql-note-{$expectedVersion}"]);
                $this->assertSame(201, $ins['status'], 'Laravel MySQL POST error: '.$ins['body']);
                $list = $this->httpRequest('GET', "{$base}/api/notes");
                $this->assertSame(200, $list['status']);
                $listJson = json_decode($list['body'], true);
                $this->assertGreaterThanOrEqual(1, (int) ($listJson['count'] ?? 0));

                return ['http_status' => 200, 'summary' => "Laravel {$upJson['laravel_version']} + live MySQL 8.0 PDO INSERT/SELECT"];
            })(),

            'wordpress' => (function () use ($base, $expectedVersion) {
                // Core WordPress front controller returns 302 -> /wp-admin/install.php ONLY when MySQL 8.0 connection succeeds!
                $front = $this->httpRequest('GET', "{$base}/");
                $this->assertContains($front['status'], [200, 302], 'WordPress front controller failed: '.$front['body']);

                $wpWrite = $this->httpRequest('POST', "{$base}/dp-api.php", ['title' => "wp-post-{$expectedVersion}"]);
                $this->assertSame(200, $wpWrite['status'], 'WordPress MySQL API error: '.$wpWrite['body']);
                $wpJson = json_decode($wpWrite['body'], true);
                $this->assertTrue((bool) ($wpJson['ok'] ?? false));
                $this->assertSame($expectedVersion, $wpJson['version'] ?? '');
                $this->assertGreaterThanOrEqual(1, (int) ($wpJson['posts_count'] ?? 0));

                return ['http_status' => $front['status'], 'summary' => "WordPress {$wpJson['wp_core_version']} + live MySQL 8.0 mysqli read/write"];
            })(),

            'python-fastapi' => (function () use ($base, $expectedVersion) {
                $health = $this->httpRequest('GET', "{$base}/health");
                $this->assertSame(200, $health['status']);
                $this->assertSame($expectedVersion, json_decode($health['body'], true)['version'] ?? '');
                $calc = $this->httpRequest('POST', "{$base}/api/sum", ['a' => 19, 'b' => 23]);
                $this->assertSame(200, $calc['status']);
                $this->assertSame(42, json_decode($calc['body'], true)['sum'] ?? 0);

                return ['http_status' => 200, 'summary' => "FastAPI + Uvicorn + Pydantic POST /api/sum=42 ({$expectedVersion})"];
            })(),

            'python-django' => (function () use ($base, $expectedVersion) {
                $health = $this->httpRequest('GET', "{$base}/health/");
                $this->assertSame(200, $health['status']);
                $this->assertSame($expectedVersion, json_decode($health['body'], true)['version'] ?? '');
                $rec = $this->httpRequest('POST', "{$base}/api/records/", ['label' => "django-{$expectedVersion}"]);
                $this->assertSame(200, $rec['status'], 'Django ORM error: '.$rec['body']);
                $this->assertGreaterThanOrEqual(1, (int) (json_decode($rec['body'], true)['count'] ?? 0));

                return ['http_status' => 200, 'summary' => "Django 5.1 + Gunicorn + SQLite ORM write/read ({$expectedVersion})"];
            })(),

            'go-http' => (function () use ($base, $expectedVersion) {
                $health = $this->httpRequest('GET', "{$base}/health");
                $this->assertSame(200, $health['status']);
                $this->assertSame($expectedVersion, json_decode($health['body'], true)['version'] ?? '');
                $echo = $this->httpRequest('POST', "{$base}/api/echo", ['ping' => 'golang']);
                $this->assertSame(200, $echo['status']);
                $this->assertSame('golang', json_decode($echo['body'], true)['echo']['ping'] ?? '');

                return ['http_status' => 200, 'summary' => "Go 1.24 static binary + POST /api/echo ({$expectedVersion})"];
            })(),

            'aspnet-core' => (function () use ($base, $expectedVersion) {
                $health = $this->httpRequest('GET', "{$base}/health");
                $this->assertSame(200, $health['status']);
                $this->assertSame($expectedVersion, json_decode($health['body'], true)['version'] ?? '');
                $mult = $this->httpRequest('GET', "{$base}/api/multiply/6/7");
                $this->assertSame(200, $mult['status']);
                $this->assertSame(42, json_decode($mult['body'], true)['product'] ?? 0);

                return ['http_status' => 200, 'summary' => "ASP.NET Core 8.0 Kestrel + Minimal API /api/multiply/6/7=42 ({$expectedVersion})"];
            })(),

            'java-spring' => (function () use ($base, $expectedVersion) {
                $health = $this->httpRequest('GET', "{$base}/health");
                $this->assertSame(200, $health['status']);
                $this->assertSame($expectedVersion, json_decode($health['body'], true)['version'] ?? '');
                $greet = $this->httpRequest('POST', "{$base}/api/greet", ['name' => 'DeployPilot']);
                $this->assertSame(200, $greet['status']);
                $this->assertSame('Hello DeployPilot', json_decode($greet['body'], true)['greeting'] ?? '');

                return ['http_status' => 200, 'summary' => "Java 21 + Spring Boot 3.3.5 REST POST /api/greet ({$expectedVersion})"];
            })(),

            'custom-dockerfile' => (function () use ($base, $expectedVersion) {
                $root = $this->httpRequest('GET', "{$base}/");
                $this->assertSame(200, $root['status']);
                $json = json_decode($root['body'], true);
                $this->assertSame($expectedVersion, $json['version'] ?? '');
                $this->assertSame(65532, $json['uid'] ?? 0, 'Custom Dockerfile container must run as UID 65532');

                return ['http_status' => 200, 'summary' => "Policy-validated Custom Dockerfile running as non-root UID 65532 ({$expectedVersion})"];
            })(),
        };
    }

    private function waitForContainerHttpReady(string $stack, int $port, int $timeoutSeconds = 40): void
    {
        $path = match ($stack) {
            'laravel-mysql' => '/up',
            'python-django' => '/health/',
            'node-express', 'python-fastapi', 'go-http', 'aspnet-core', 'java-spring', 'custom-dockerfile' => '/health',
            default => '/',
        };

        $deadline = microtime(true) + $timeoutSeconds;
        while (microtime(true) < $deadline) {
            $res = $this->httpRequest('GET', "http://127.0.0.1:{$port}{$path}");
            if ($res['status'] >= 200 && $res['status'] < 400) {
                return;
            }
            usleep(350000);
        }
    }

    private function verifyWebSocketHandshake(int $port): bool
    {
        $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 5.0);
        if (! is_resource($fp)) {
            return false;
        }
        stream_set_timeout($fp, 5);
        $key = base64_encode(random_bytes(16));
        $req = "GET / HTTP/1.1\r\n"
            ."Host: 127.0.0.1:{$port}\r\n"
            ."Upgrade: websocket\r\n"
            ."Connection: Upgrade\r\n"
            ."Sec-WebSocket-Key: {$key}\r\n"
            ."Sec-WebSocket-Version: 13\r\n\r\n";

        fwrite($fp, $req);
        $resp = (string) fread($fp, 1024);
        fclose($fp);

        return str_contains($resp, '101 Switching Protocols');
    }

    /**
     * @param  array<string, mixed>|null  $jsonBody
     * @return array{status: int, body: string}
     */
    private function httpRequest(string $method, string $url, ?array $jsonBody = null): array
    {
        $headers = "Connection: close\r\nUser-Agent: DeployPilot-V2-Verifier/1.0\r\n";
        $content = '';
        if ($jsonBody !== null) {
            $content = json_encode($jsonBody, JSON_THROW_ON_ERROR);
            $headers .= "Content-Type: application/json\r\nContent-Length: ".strlen($content)."\r\n";
        }

        $ctx = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => $headers,
                'content' => $content,
                'timeout' => 8.0,
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
        ]);

        $body = @file_get_contents($url, false, $ctx);
        $respHeaders = $http_response_header ?? [];
        $status = 0;
        if ($respHeaders !== [] && preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $respHeaders[0], $m)) {
            $status = (int) $m[1];
        }

        return [
            'status' => $status,
            'body' => is_string($body) ? $body : '',
        ];
    }

    private function uploadZipArchive(string $projectId, string $zipPath): string
    {
        $bytes = (string) file_get_contents($zipPath);
        $sha = hash('sha256', $bytes);

        $auth = $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$projectId}/uploads", [
                'size_bytes' => strlen($bytes),
                'sha256' => $sha,
            ])->assertCreated();

        $uploadId = (string) $auth->json('data.upload_id');
        $parsed = parse_url((string) $auth->json('data.upload_url'));
        $relative = ($parsed['path'] ?? '').(isset($parsed['query']) ? '?'.$parsed['query'] : '');

        $this->call('PUT', $relative, [], [], [], ['CONTENT_TYPE' => 'application/zip'], $bytes)->assertOk();

        $done = $this->withToken($this->ownerToken)
            ->postJson("/api/v1/uploads/{$uploadId}/complete", ['sha256' => $sha])
            ->assertOk();

        return (string) $done->json('data.artifact.id');
    }

    private function dockerImageExists(string $imageRef): bool
    {
        $p = new Process(['docker', 'image', 'inspect', '--format', '{{.Id}}', $imageRef]);
        $p->run();

        return $p->isSuccessful() && str_starts_with(trim($p->getOutput()), 'sha256:');
    }

    private function isDockerContainerRunning(string $containerName): bool
    {
        if ($containerName === '') {
            return false;
        }
        $p = new Process(['docker', 'inspect', '--format', '{{.State.Running}}', $containerName]);
        $p->run();

        return $p->isSuccessful() && trim($p->getOutput()) === 'true';
    }

    /**
     * @return array<string, mixed>
     */
    private function inspectDockerContainer(string $containerName): array
    {
        $p = new Process(['docker', 'inspect', $containerName]);
        $p->run();
        $decoded = json_decode($p->getOutput(), true);

        return is_array($decoded) && isset($decoded[0]) ? (array) $decoded[0] : [];
    }

    private function assertZeroDockerFootprintForProject(string $projectId): void
    {
        $filter = "label=deploypilot.project_id={$projectId}";

        $c = new Process(['docker', 'ps', '-aq', '--filter', $filter]);
        $c->run();
        $this->assertSame('', trim($c->getOutput()), "Leftover containers found for deleted project {$projectId}");

        $v = new Process(['docker', 'volume', 'ls', '-q', '--filter', $filter]);
        $v->run();
        $this->assertSame('', trim($v->getOutput()), "Leftover volumes found for deleted project {$projectId}");

        $n = new Process(['docker', 'network', 'ls', '-q', '--filter', $filter]);
        $n->run();
        $this->assertSame('', trim($n->getOutput()), "Leftover networks found for deleted project {$projectId}");

        $i = new Process(['docker', 'images', '-q', '--filter', $filter]);
        $i->run();
        $this->assertSame('', trim($i->getOutput()), "Leftover images found for deleted project {$projectId}");
    }

    private function assertHostBaselineContainersUntouched(): void
    {
        $this->assertTrue($this->isDockerContainerRunning('deploypilot-local-pg'), 'Baseline PostgreSQL container must never be touched');
        $this->assertTrue($this->isDockerContainerRunning('deploypilot-local-redis'), 'Baseline Redis container must never be touched');
    }

    private function emergencyCleanupProject(string $projectId): void
    {
        $filter = "label=deploypilot.project_id={$projectId}";
        $shortProj = substr(str_replace('-', '', $projectId), 0, 12);

        $c = new Process(['docker', 'ps', '-aq', '--filter', $filter]);
        $c->run();
        $cIds = array_filter(array_map('trim', explode("\n", trim($c->getOutput()))));
        if ($cIds !== []) {
            (new Process(array_merge(['docker', 'rm', '-f'], $cIds)))->run();
        }

        $v = new Process(['docker', 'volume', 'ls', '-q', '--filter', $filter]);
        $v->run();
        $vIds = array_filter(array_map('trim', explode("\n", trim($v->getOutput()))));
        if ($vIds !== []) {
            (new Process(array_merge(['docker', 'volume', 'rm', '-f'], $vIds)))->run();
        }

        (new Process(['docker', 'network', 'rm', "dp-net-{$shortProj}"]))->run();

        $i = new Process(['docker', 'images', '-q', '--filter', $filter]);
        $i->run();
        $iIds = array_unique(array_filter(array_map('trim', explode("\n", trim($i->getOutput())))));
        if ($iIds !== []) {
            (new Process(array_merge(['docker', 'image', 'rm', '-f'], $iIds)))->run();
        }
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function recordEvidence(string $stackKey, array $entry): void
    {
        $ledgerPath = base_path('storage/logs/v2-real-docker-evidence.json');
        $existing = [];
        if (is_file($ledgerPath)) {
            $existing = json_decode((string) file_get_contents($ledgerPath), true) ?: [];
        }
        $existing[$stackKey] = array_merge($entry, ['verified_at' => now()->toIso8601String()]);
        file_put_contents($ledgerPath, json_encode($existing, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
