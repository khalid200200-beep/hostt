<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Deployments\DeploymentStateMachine;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\Subscription;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\FixtureArchiveBuilder;
use Tests\TestCase;

class Phase4DeploymentAndWorkerGateTest extends TestCase
{
    use RefreshDatabase;

    private string $ownerToken;

    private string $tenantId;

    private string $projectId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(PlanSeeder::class);

        $reg = $this->postJson('/api/v1/auth/register', [
            'name' => 'Deploy Gate Owner',
            'email' => 'deploy-gate@test.invalid',
            'password' => 'StrongPass#2026!',
            'plan_code' => 'business',
        ])->assertCreated();

        $this->ownerToken = $reg->json('data.access_token');
        $this->tenantId = $reg->json('data.user.current_tenant_id');

        $proj = $this->withToken($this->ownerToken)->postJson('/api/v1/projects', [
            'name' => 'Unified Engine App',
            'deploy_method' => 'zip',
            'ram_limit_mb' => 512,
        ])->assertCreated();

        $this->projectId = $proj->json('data.id');
    }

    public function test_isolated_worker_deploys_fixture_renders_nginx_gateway_and_failed_update_preserves_previous_live_release(): void
    {
        // Use the single selected real engine: IsolatedWorkerDockerProvider + deployment-worker/worker.php
        $gatewayDir = sys_get_temp_dir().'/dp_test_gw_'.bin2hex(random_bytes(4));
        $workDir = sys_get_temp_dir().'/dp_test_wrk_'.bin2hex(random_bytes(4));
        Config::set('deploypilot.deployment_provider', 'isolated_worker');
        Config::set('deploypilot.worker.nginx_sites_dir', $gatewayDir);
        Config::set('deploypilot.worker.work_dir', $workDir);

        $artifactV1 = $this->uploadFixture('node-express');

        // 1. Missing DATABASE_URL -> analysis is needs_configuration, deployment blocked with 409
        $analysis = $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/analyses", ['artifact_id' => $artifactV1])
            ->assertStatus(202);
        $analysisId = $analysis->json('data.id');
        $this->assertSame('needs_configuration', $analysis->json('data.status'));

        // Activate subscription first, try deploying while missing DATABASE_URL -> 409 DEPLOYMENT_NEEDS_CONFIGURATION
        Subscription::query()->where('tenant_id', $this->tenantId)->update(['status' => 'active']);

        $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/deployments", [
                'artifact_id' => $artifactV1,
                'analysis_id' => $analysisId,
                'idempotency_key' => 'idem-missing-cfg-1',
            ])->assertStatus(409)->assertJsonPath('error.code', 'DEPLOYMENT_NEEDS_CONFIGURATION');

        // 2. Customer saves encrypted secret via PUT /environment/DATABASE_URL (verify NEVER echoed!)
        $secretVal = 'postgres://db_user:TopSecretPass#8844@10.20.0.5:5432/prod';
        $envResp = $this->withToken($this->ownerToken)
            ->putJson("/api/v1/projects/{$this->projectId}/environment/DATABASE_URL", [
                'value' => $secretVal,
                'is_secret' => true,
            ])->assertOk();

        $this->assertStringNotContainsString('TopSecretPass#8844', $envResp->getContent());
        $this->assertStringStartsWith('sha256:', (string) $envResp->json('data.value_fingerprint'));

        // 3. Deploy Release v1 via IsolatedWorkerDockerProvider -> reaches LIVE with sha256 digest & Nginx gateway conf
        $depV1 = $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/deployments", [
                'artifact_id' => $artifactV1,
                'analysis_id' => $analysisId,
                'idempotency_key' => 'idem-v1-release',
            ])->assertStatus(202);

        $depV1Id = $depV1->json('data.id');
        $this->assertSame('LIVE', $depV1->json('data.state'));
        $this->assertSame('isolated_worker', $depV1->json('data.provider'));
        $releaseV1Id = $depV1->json('data.release.id');
        $digestV1 = (string) $depV1->json('data.release.image_digest');
        $this->assertStringStartsWith('sha256:', $digestV1);
        $this->assertStringNotContainsString(':latest', (string) $depV1->json('data.release.image_reference'));
        $this->assertFileExists("{$gatewayDir}/{$this->projectId}.conf");

        // Idempotency check: repeating same idempotency_key returns exact same deployment ID
        $dupResp = $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/deployments", [
                'artifact_id' => $artifactV1,
                'idempotency_key' => 'idem-v1-release',
            ])->assertStatus(202);
        $this->assertSame($depV1Id, $dupResp->json('data.id'));

        // Verify secret redaction in deployment logs even if secret text were injected into an event
        app(DeploymentStateMachine::class)->appendLog(
            Deployment::query()->findOrFail($depV1Id),
            'runtime',
            'info',
            "Attempted leak: {$secretVal}",
            [$secretVal]
        );
        $logsResp = $this->withToken($this->ownerToken)
            ->getJson("/api/v1/deployments/{$depV1Id}/logs?cursor=0")
            ->assertOk();
        $this->assertStringNotContainsString('TopSecretPass#8844', $logsResp->getContent());
        $this->assertStringContainsString('[REDACTED_SECRET]', $logsResp->getContent());

        // 4. Failed Update v2 (simulated health probe failure) MUST NOT disrupt LIVE Release v1!
        $this->withToken($this->ownerToken)
            ->putJson("/api/v1/projects/{$this->projectId}/environment/DP_SIMULATE_FAIL_STAGE", ['value' => 'health'])
            ->assertOk();

        $artifactV2 = $this->uploadCustomNodeZip('// v2 broken health change');
        $depV2 = $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/deployments", [
                'artifact_id' => $artifactV2,
                'idempotency_key' => 'idem-v2-broken',
            ])->assertStatus(202);

        $this->assertSame('FAILED', $depV2->json('data.state'));
        $this->assertSame('HEALTH_CHECK_FAILED', $depV2->json('data.error_code'));

        // Project's current_release_id is STILL Release v1 and Release v1 is STILL live + routing_active!
        $projState = $this->withToken($this->ownerToken)->getJson("/api/v1/projects/{$this->projectId}")->assertOk();
        $this->assertSame($releaseV1Id, $projState->json('data.current_release_id'));
        $this->assertSame('live', $projState->json('data.current_release.status'));
        $this->assertTrue((bool) $projState->json('data.current_release.routing_active'));

        // 5. Healthy Update v3 succeeds, then Rollback to Release v1 restores exact digest v1!
        $this->withToken($this->ownerToken)
            ->deleteJson("/api/v1/projects/{$this->projectId}/environment/DP_SIMULATE_FAIL_STAGE")
            ->assertOk();

        $artifactV3 = $this->uploadCustomNodeZip('// v3 healthy release');
        $depV3 = $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/deployments", [
                'artifact_id' => $artifactV3,
                'idempotency_key' => 'idem-v3-healthy',
            ])->assertStatus(202);

        $this->assertSame('LIVE', $depV3->json('data.state'));
        $digestV3 = (string) $depV3->json('data.release.image_digest');
        $this->assertNotSame($digestV1, $digestV3);

        // Rollback without DB non-rollback acknowledgement -> rejected with 422
        $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/rollback", [
                'target_release_id' => $releaseV1Id,
                'acknowledge_db_not_rolled_back' => false,
            ])->assertStatus(422)->assertJsonPath('error.code', 'DB_NON_ROLLBACK_ACKNOWLEDGEMENT_REQUIRED');

        // Rollback WITH acknowledgement -> restores exact Release v1 image_digest!
        $rollback = $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/rollback", [
                'target_release_id' => $releaseV1Id,
                'acknowledge_db_not_rolled_back' => true,
                'idempotency_key' => 'idem-rollback-to-v1',
            ])->assertStatus(202);

        $this->assertSame('LIVE', $rollback->json('data.state'));
        $this->assertSame($digestV1, $rollback->json('data.release.image_digest'));
    }

    public function test_server_resource_admission_guardrails_and_trial_subscription_gate_are_enforced(): void
    {
        $artifact = $this->uploadFixture('html-static');

        // 1. Trial subscription cannot run paid deployment before activation
        $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/deployments", [
                'artifact_id' => $artifact,
                'idempotency_key' => 'idem-trial-blocked',
            ])->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_ACTIVATION_REQUIRED');

        Subscription::query()->where('tenant_id', $this->tenantId)->update(['status' => 'active']);

        // 2. Drop server MemAvailable below 3 GiB (3072 MiB) safety floor -> 429 SERVER_CAPACITY_GUARDRAIL_TRIGGERED
        Server::query()->update(['mem_available_mb' => 2048]);

        $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/deployments", [
                'artifact_id' => $artifact,
                'idempotency_key' => 'idem-low-mem-blocked',
            ])->assertStatus(429)->assertJsonPath('error.code', 'SERVER_CAPACITY_GUARDRAIL_TRIGGERED');

        // Restore MemAvailable, drop DiskFree below 25 GB -> 429
        Server::query()->update(['mem_available_mb' => 8192, 'disk_free_gb' => 18]);

        $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/deployments", [
                'artifact_id' => $artifact,
                'idempotency_key' => 'idem-low-disk-blocked',
            ])->assertStatus(429)->assertJsonPath('error.code', 'SERVER_CAPACITY_GUARDRAIL_TRIGGERED');

        // Restore DiskFree -> deployment succeeds cleanly
        Server::query()->update(['disk_free_gb' => 120]);

        $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/deployments", [
                'artifact_id' => $artifact,
                'idempotency_key' => 'idem-capacity-ok',
            ])->assertStatus(202)->assertJsonPath('data.state', 'LIVE');
    }

    private function uploadFixture(string $name): string
    {
        $zip = FixtureArchiveBuilder::buildValidFixtureZip($name);
        $id = $this->uploadRawZipFile($zip);
        @unlink($zip);

        return $id;
    }

    private function uploadCustomNodeZip(string $extraComment): string
    {
        $zip = FixtureArchiveBuilder::createZipFromMap([
            'package.json' => json_encode([
                'name' => 'node-app',
                'version' => '1.0.1',
                'scripts' => ['start' => 'node server.js'],
                'dependencies' => ['express' => '^4.21.0'],
            ], JSON_THROW_ON_ERROR),
            'package-lock.json' => '{"name":"node-app","lockfileVersion":3,"packages":{}}',
            'server.js' => "console.log('ok'); {$extraComment}\n",
        ]);
        $id = $this->uploadRawZipFile($zip);
        @unlink($zip);

        return $id;
    }

    private function uploadRawZipFile(string $path): string
    {
        $raw = (string) file_get_contents($path);
        $sha = hash('sha256', $raw);
        $auth = $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/uploads", [
                'size_bytes' => strlen($raw),
                'sha256' => $sha,
            ])->assertCreated();

        $uploadUrl = $auth->json('data.upload_url');
        $rel = parse_url($uploadUrl, PHP_URL_PATH).'?'.parse_url($uploadUrl, PHP_URL_QUERY);
        $this->call('PUT', $rel, [], [], [], ['CONTENT_TYPE' => 'application/zip'], $raw)->assertOk();

        return (string) $this->withToken($this->ownerToken)
            ->postJson('/api/v1/uploads/'.$auth->json('data.upload_id').'/complete', ['sha256' => $sha])
            ->assertOk()
            ->json('data.artifact.id');
    }
}
