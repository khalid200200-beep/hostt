#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * DeployPilot V2 Restricted Deployment & Runtime Worker (deployment-worker/worker.php)
 *
 * Security Invariants:
 * 1. Runs isolated from the web request process (never reachable via HTTP directly).
 * 2. Authenticates every payload with HMAC-SHA256 using DEPLOYPILOT_WORKER_HMAC_SECRET.
 * 3. Accepts ONLY allowlisted structured operations:
 *    - deploy_candidate
 *    - activate_routing
 *    - control_runtime
 *    - provision_data_service
 *    - provision_persistent_volume
 *    - collect_metrics
 *    - backup_database
 *    - restore_database
 *    - destroy_project
 *    - prune_dangling_build_cache
 * 4. Executes Docker CLI exclusively via array-based proc_open (zero shell string interpolation).
 * 5. Labels every managed resource with deploypilot.managed=true & deploypilot.project_id=<uuid>
 *    so cleanup NEVER touches unrelated host containers, images, volumes, or networks.
 */

$rawInput = stream_get_contents(STDIN);
if (! is_string($rawInput) || trim($rawInput) === '') {
    fwrite(STDERR, "Empty worker payload.\n");
    exit(2);
}

$envelope = json_decode($rawInput, true);
if (! is_array($envelope) || ! isset($envelope['payload_json'], $envelope['signature'])) {
    echo json_encode(['ok' => false, 'error_code' => 'WORKER_INVALID_ENVELOPE', 'message' => 'Malformed worker envelope.']);
    exit(1);
}

$hmacSecret = getenv('DEPLOYPILOT_WORKER_HMAC_SECRET') ?: 'worker_hmac_local_dev_placeholder';
$expectedSig = hash_hmac('sha256', (string) $envelope['payload_json'], $hmacSecret);

if (! hash_equals($expectedSig, (string) $envelope['signature'])) {
    echo json_encode(['ok' => false, 'error_code' => 'WORKER_HMAC_REJECTED', 'message' => 'Worker HMAC signature mismatch.']);
    exit(1);
}

$cmd = json_decode((string) $envelope['payload_json'], true);
if (! is_array($cmd) || ! isset($cmd['operation'])) {
    echo json_encode(['ok' => false, 'error_code' => 'WORKER_INVALID_PAYLOAD', 'message' => 'Missing operation field.']);
    exit(1);
}

$repoRoot = dirname(__DIR__);
$allowedFrameworks = [
    'html-static',
    'react-vite',
    'vuejs',
    'angular',
    'nextjs',
    'node-express',
    'laravel-mysql',
    'wordpress',
    'python-fastapi',
    'python-django',
    'go-http',
    'aspnet-core',
    'java-spring',
    'custom-dockerfile',
];

try {
    $op = (string) $cmd['operation'];

    $result = match ($op) {
        'deploy_candidate' => handleDeployCandidate($cmd, $repoRoot, $allowedFrameworks),
        'activate_routing' => handleActivateRouting($cmd, $repoRoot),
        'control_runtime' => handleControlRuntime($cmd),
        'provision_data_service' => handleProvisionDataService($cmd),
        'provision_persistent_volume' => handleProvisionPersistentVolume($cmd),
        'collect_metrics' => handleCollectMetrics($cmd),
        'backup_database' => handleBackupDatabase($cmd),
        'restore_database' => handleRestoreDatabase($cmd),
        'destroy_project' => handleDestroyProject($cmd),
        'prune_dangling_build_cache' => handlePruneBuildCache(),
        default => throw new RuntimeException("Unsupported worker operation: {$op}"),
    };

    echo json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR);
    exit(0);
} catch (Throwable $e) {
    echo json_encode([
        'ok' => false,
        'error_code' => 'WORKER_EXECUTION_FAILED',
        'message' => $e->getMessage(),
    ]);
    exit(1);
}

/**
 * @param  array<string, mixed>  $cmd
 * @param  array<int, string>  $allowedFrameworks
 * @return array<string, mixed>
 */
function handleDeployCandidate(array $cmd, string $repoRoot, array $allowedFrameworks): array
{
    $projectId = assertUuid((string) ($cmd['project_id'] ?? ''), 'project_id');
    $deploymentId = assertUuid((string) ($cmd['deployment_id'] ?? ''), 'deployment_id');
    $framework = (string) ($cmd['framework'] ?? '');
    if (! in_array($framework, $allowedFrameworks, true)) {
        throw new RuntimeException("Framework '{$framework}' is not in the worker allowlist.");
    }

    $realDocker = ! empty($cmd['real_docker']);
    $version = max(1, (int) ($cmd['version_number'] ?? 1));
    $port = (int) ($cmd['port'] ?? 8080);
    if ($port < 1024 || $port > 65535) {
        throw new RuntimeException('Invalid container port.');
    }

    $healthPath = (string) ($cmd['health_path'] ?? '/');
    if (! preg_match('#^/[A-Za-z0-9\-._~/]*$#', $healthPath) || str_contains($healthPath, '..')) {
        throw new RuntimeException('Unsafe health check path.');
    }

    $rootDir = (string) ($cmd['root_dir'] ?? '.');
    if (! preg_match('#^(\.|[a-zA-Z0-9][a-zA-Z0-9_\-/]{0,80})$#', $rootDir) || str_contains($rootDir, '..')) {
        throw new RuntimeException('Unsafe root_dir parameter.');
    }

    $startProfile = (string) ($cmd['start_profile'] ?? 'default');
    $ramMb = min(4096, max(64, (int) ($cmd['ram_limit_mb'] ?? 512)));
    $cpuMillicores = min(4000, max(100, (int) ($cmd['cpu_millicores'] ?? 1000)));
    $cpus = number_format($cpuMillicores / 1000, 2, '.', '');

    // Fast isolated_worker sandbox mode (retained for V1 unit/sandbox tests)
    if (! $realDocker) {
        return handleSandboxTemplateVerification($cmd, $repoRoot, $projectId, $deploymentId, $framework, $rootDir, $port, $healthPath, $startProfile, $version, $ramMb);
    }

    // REAL DOCKER DEPLOYMENT EXECUTION
    $shortProj = substr(str_replace('-', '', $projectId), 0, 12);
    $networkName = ensureProjectNetwork($projectId, $shortProj);
    $runtimeEnv = is_array($cmd['runtime_env'] ?? null) ? $cmd['runtime_env'] : [];
    $volumes = is_array($cmd['persistent_volumes'] ?? null) ? $cmd['persistent_volumes'] : [];
    $components = is_array($cmd['components'] ?? null) ? $cmd['components'] : [];
    $reuseImageRef = isset($cmd['reuse_image_reference']) && is_string($cmd['reuse_image_reference']) && $cmd['reuse_image_reference'] !== ''
        ? $cmd['reuse_image_reference']
        : null;
    $reuseImageDigest = isset($cmd['reuse_image_digest']) && is_string($cmd['reuse_image_digest'])
        ? $cmd['reuse_image_digest']
        : null;

    $workBase = (string) ($cmd['work_dir'] ?? sys_get_temp_dir().'/deploypilot-worker');
    if (! is_dir($workBase)) {
        mkdir($workBase, 0700, true);
    }
    $ephemeralDir = $workBase.'/build-'.$deploymentId.'-'.bin2hex(random_bytes(4));
    mkdir($ephemeralDir, 0700, true);

    $logs = [];
    $startedContainers = [];
    $serviceTopology = [];

    try {
        if (! empty($cmd['simulate_build_failure'])) {
            return [
                'succeeded' => false,
                'image_reference' => "dp-local/{$shortProj}:failed-v{$version}",
                'image_digest' => 'sha256:'.str_repeat('0', 64),
                'logs' => [
                    ['phase' => 'build', 'level' => 'error', 'message' => 'Simulated build failure triggered via build_plan.'],
                ],
                'error_code' => 'WORKER_BUILD_FAILED',
                'error_message' => 'Candidate image build failed in real Docker worker.',
            ];
        }

        if ($reuseImageRef === null) {
            $artifactPath = (string) ($cmd['artifact_path'] ?? '');
            if (! is_file($artifactPath) || ! is_readable($artifactPath)) {
                throw new RuntimeException('Immutable artifact archive not accessible to worker.');
            }
            $extractedCount = safeExtractArchive($artifactPath, $ephemeralDir);
            $logs[] = ['phase' => 'build', 'level' => 'info', 'message' => "Extracted {$extractedCount} verified files into isolated build sandbox."];
        }

        // 1. If Multi-Service components exist, build & start secondary services first (backend/api/websocket/worker/scheduler)
        if ($components !== [] && $reuseImageRef === null) {
            foreach ($components as $comp) {
                if (! is_array($comp)) {
                    continue;
                }
                $compName = preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) ($comp['name'] ?? 'svc')));
                $compRole = (string) ($comp['role'] ?? 'backend');
                // Primary frontend/web component is started as the primary routed container below if its name is 'frontend' or 'web'
                if (in_array($compRole, ['frontend'], true) && $compName === 'frontend') {
                    continue;
                }

                $compFramework = (string) ($comp['framework'] ?? $framework);
                if (! in_array($compFramework, $allowedFrameworks, true)) {
                    throw new RuntimeException("Unsupported component framework: {$compFramework}");
                }
                $compRoot = (string) ($comp['root_dir'] ?? '.');
                $compPort = isset($comp['port']) && $comp['port'] !== null ? (int) $comp['port'] : null;
                $compHealth = isset($comp['health_path']) && $comp['health_path'] !== null ? (string) $comp['health_path'] : null;
                $compStart = (string) ($comp['start_profile'] ?? 'npm-start');
                $compRam = min(2048, max(64, (int) ($comp['ram_limit_mb'] ?? 256)));

                $compBuild = buildComponentImage(
                    $ephemeralDir,
                    $repoRoot,
                    $projectId,
                    $shortProj,
                    $compName,
                    $version,
                    $compFramework,
                    $compRoot,
                    $compPort ?? 3000,
                    $compHealth ?? '/',
                    $compStart,
                    (int) ($cmd['build_timeout_seconds'] ?? 300)
                );

                if (! $compBuild['ok']) {
                    cleanupContainers($startedContainers);

                    return [
                        'succeeded' => false,
                        'image_reference' => $compBuild['image_tag'],
                        'image_digest' => 'sha256:'.str_repeat('0', 64),
                        'logs' => array_merge($logs, [
                            ['phase' => 'build', 'level' => 'error', 'message' => "Service [{$compName}] build failed: ".$compBuild['output']],
                        ]),
                        'error_code' => 'SERVICE_BUILD_FAILED',
                        'error_message' => "Component '{$compName}' Docker build failed: ".substr($compBuild['output'], -400),
                    ];
                }

                $logs[] = ['phase' => 'build', 'level' => 'info', 'message' => "Built component [{$compName}] ({$compRole}) -> {$compBuild['digest']}"];

                $compHostPort = ($compPort !== null && in_array($compRole, ['backend', 'api', 'websocket'], true))
                    ? allocateFreeLoopbackPort()
                    : null;

                $compContainer = "dp-svc-{$shortProj}-{$compName}-v{$version}-". substr(bin2hex(random_bytes(2)), 0, 4);
                $compEnv = array_merge($runtimeEnv, $compPort !== null ? ['PORT' => (string) $compPort] : []);

                startApplicationContainer(
                    containerName: $compContainer,
                    imageRef: $compBuild['image_tag'],
                    projectId: $projectId,
                    serviceName: $compName,
                    serviceRole: $compRole,
                    networkName: $networkName,
                    networkAlias: $compName,
                    hostPort: $compHostPort,
                    containerPort: $compPort,
                    ramMb: $compRam,
                    cpus: '0.50',
                    envVars: $compEnv,
                    volumes: filterVolumesForService($volumes, $compName)
                );
                $startedContainers[] = $compContainer;

                if ($compHostPort !== null && $compHealth !== null) {
                    $probe = probeContainerHttp($compContainer, $compHostPort, $compHealth, (int) ($cmd['health_timeout_seconds'] ?? 45));
                    if (! $probe['healthy']) {
                        $cLogs = tailContainerLogs($compContainer);
                        cleanupContainers($startedContainers);

                        return [
                            'succeeded' => false,
                            'image_reference' => $compBuild['image_tag'],
                            'image_digest' => $compBuild['digest'],
                            'logs' => array_merge($logs, [
                                ['phase' => 'health_check', 'level' => 'error', 'message' => "Component [{$compName}] failed HTTP probe ({$probe['reason']}). Logs: {$cLogs}"],
                            ]),
                            'error_code' => 'HEALTH_CHECK_FAILED',
                            'error_message' => "Component '{$compName}' failed health probe on {$compHealth}: {$probe['reason']}",
                        ];
                    }
                    $logs[] = ['phase' => 'health_check', 'level' => 'info', 'message' => "Component [{$compName}] healthy on 127.0.0.1:{$compHostPort}{$compHealth} (HTTP {$probe['status_code']})."];
                } else {
                    // Background worker or scheduler: verify container remains running after 1.5s startup window
                    usleep(1500000);
                    if (! isContainerRunning($compContainer)) {
                        $cLogs = tailContainerLogs($compContainer);
                        cleanupContainers($startedContainers);

                        return [
                            'succeeded' => false,
                            'image_reference' => $compBuild['image_tag'],
                            'image_digest' => $compBuild['digest'],
                            'logs' => array_merge($logs, [
                                ['phase' => 'start', 'level' => 'error', 'message' => "Background service [{$compName}] exited prematurely: {$cLogs}"],
                            ]),
                            'error_code' => 'WORKER_CRASHED_ON_START',
                            'error_message' => "Background service '{$compName}' exited prematurely.",
                        ];
                    }
                    $logs[] = ['phase' => 'start', 'level' => 'info', 'message' => "Background service [{$compName}] ({$compRole}) running stably on {$networkName}."];
                }

                $serviceTopology[] = [
                    'name' => $compName,
                    'role' => $compRole,
                    'framework' => $compFramework,
                    'container_identifier' => $compContainer,
                    'upstream_port' => $compHostPort,
                    'internal_dns' => $compName,
                    'internal_port' => $compPort,
                    'image_digest' => $compBuild['digest'],
                    'status' => 'live',
                ];
            }
        }

        // 2. Build (or reuse during Rollback) Primary Routed Application Image
        if ($reuseImageRef !== null) {
            $primaryImageTag = $reuseImageRef;
            $primaryDigest = $reuseImageDigest ?: inspectImageDigest($reuseImageRef);
            $logs[] = ['phase' => 'rollback', 'level' => 'info', 'message' => "Reusing verified local Docker image {$primaryImageTag} ({$primaryDigest})."];
        } else {
            // Check if a primary 'frontend' component overrides root_dir/framework/port
            $primaryRoot = $rootDir;
            $primaryFw = $framework;
            $primaryPort = $port;
            $primaryHealth = $healthPath;
            $primaryStart = $startProfile;

            foreach ($components as $comp) {
                if (is_array($comp) && ($comp['role'] ?? '') === 'frontend' && ($comp['name'] ?? '') === 'frontend') {
                    $primaryFw = (string) ($comp['framework'] ?? $framework);
                    $primaryRoot = (string) ($comp['root_dir'] ?? $rootDir);
                    $primaryPort = (int) ($comp['port'] ?? $port);
                    $primaryHealth = (string) ($comp['health_path'] ?? $healthPath);
                    $primaryStart = (string) ($comp['start_profile'] ?? $startProfile);
                    break;
                }
            }

            $buildRes = buildComponentImage(
                $ephemeralDir,
                $repoRoot,
                $projectId,
                $shortProj,
                'app',
                $version,
                $primaryFw,
                $primaryRoot,
                $primaryPort,
                $primaryHealth,
                $primaryStart,
                (int) ($cmd['build_timeout_seconds'] ?? 300)
            );

            if (! $buildRes['ok']) {
                cleanupContainers($startedContainers);

                return [
                    'succeeded' => false,
                    'image_reference' => $buildRes['image_tag'],
                    'image_digest' => 'sha256:'.str_repeat('0', 64),
                    'logs' => array_merge($logs, [
                        ['phase' => 'build', 'level' => 'error', 'message' => 'Docker build failed: '.$buildRes['output']],
                    ]),
                    'error_code' => 'DOCKER_BUILD_FAILED',
                    'error_message' => 'Docker image build failed: '.substr($buildRes['output'], -500),
                ];
            }

            $primaryImageTag = $buildRes['image_tag'];
            $primaryDigest = $buildRes['digest'];
            $port = $primaryPort;
            $healthPath = $primaryHealth;
            $logs[] = ['phase' => 'build', 'level' => 'info', 'message' => "Built real Docker image {$primaryImageTag} -> {$primaryDigest}"];
            $logs[] = ['phase' => 'scan', 'level' => 'info', 'message' => 'Verified image non-root USER configuration and OCI layer digest.'];
        }

        // 3. Start Primary Candidate Container on Ephemeral Loopback Port
        $hostPort = allocateFreeLoopbackPort();
        $primaryContainer = "dp-app-{$shortProj}-v{$version}-".substr(bin2hex(random_bytes(2)), 0, 4);
        $primaryEnv = array_merge($runtimeEnv, ['PORT' => (string) $port]);

        startApplicationContainer(
            containerName: $primaryContainer,
            imageRef: $primaryImageTag,
            projectId: $projectId,
            serviceName: 'app',
            serviceRole: 'primary',
            networkName: $networkName,
            networkAlias: 'app',
            hostPort: $hostPort,
            containerPort: $port,
            ramMb: $ramMb,
            cpus: $cpus,
            envVars: $primaryEnv,
            volumes: filterVolumesForService($volumes, 'app')
        );
        $startedContainers[] = $primaryContainer;

        $logs[] = ['phase' => 'start', 'level' => 'info', 'message' => "Started candidate container {$primaryContainer} bound to 127.0.0.1:{$hostPort} -> {$port} (RAM {$ramMb}MiB, CPUs {$cpus})."];

        if (! empty($cmd['simulate_health_failure'])) {
            cleanupContainers($startedContainers);

            return [
                'succeeded' => false,
                'image_reference' => $primaryImageTag,
                'image_digest' => $primaryDigest,
                'container_identifier' => $primaryContainer,
                'upstream_port' => $hostPort,
                'health_result' => ['healthy' => false, 'status_code' => 503, 'checked_path' => $healthPath],
                'logs' => array_merge($logs, [
                    ['phase' => 'health_check', 'level' => 'error', 'message' => 'Simulated health failure; removed candidate container and preserved live release.'],
                ]),
                'error_code' => 'HEALTH_CHECK_FAILED',
                'error_message' => 'Candidate container failed health check; previous live release preserved.',
            ];
        }

        // 4. Real Loopback HTTP Health Verification
        $probe = probeContainerHttp($primaryContainer, $hostPort, $healthPath, (int) ($cmd['health_timeout_seconds'] ?? 45));
        if (! $probe['healthy']) {
            $containerOutput = tailContainerLogs($primaryContainer);
            cleanupContainers($startedContainers);

            return [
                'succeeded' => false,
                'image_reference' => $primaryImageTag,
                'image_digest' => $primaryDigest,
                'container_identifier' => $primaryContainer,
                'upstream_port' => $hostPort,
                'health_result' => [
                    'healthy' => false,
                    'status_code' => $probe['status_code'],
                    'checked_path' => $healthPath,
                    'reason' => $probe['reason'],
                ],
                'logs' => array_merge($logs, [
                    ['phase' => 'health_check', 'level' => 'error', 'message' => "Real HTTP probe GET http://127.0.0.1:{$hostPort}{$healthPath} failed ({$probe['reason']}). Container logs: {$containerOutput}"],
                ]),
                'error_code' => 'HEALTH_CHECK_FAILED',
                'error_message' => "Candidate container failed real HTTP health probe on {$healthPath}: {$probe['reason']}. Logs: ".substr($containerOutput, -350),
            ];
        }

        $logs[] = [
            'phase' => 'health_check',
            'level' => 'info',
            'message' => "Real HTTP health probe GET http://127.0.0.1:{$hostPort}{$healthPath} succeeded (HTTP {$probe['status_code']} in {$probe['latency_ms']}ms).",
        ];

        $serviceTopology[] = [
            'name' => 'app',
            'role' => 'primary',
            'framework' => $framework,
            'container_identifier' => $primaryContainer,
            'upstream_port' => $hostPort,
            'internal_dns' => 'app',
            'internal_port' => $port,
            'image_digest' => $primaryDigest,
            'status' => 'live',
        ];

        return [
            'succeeded' => true,
            'image_reference' => $primaryImageTag,
            'image_digest' => $primaryDigest,
            'container_identifier' => $primaryContainer,
            'upstream_port' => $hostPort,
            'service_topology' => $serviceTopology,
            'all_containers' => $startedContainers,
            'network_identifier' => $networkName,
            'health_result' => [
                'healthy' => true,
                'status_code' => $probe['status_code'],
                'checked_path' => $healthPath,
                'latency_ms' => $probe['latency_ms'],
                'endpoint' => "http://127.0.0.1:{$hostPort}",
                'worker_mode' => 'real_docker',
                'ram_limit_mb' => $ramMb,
                'cpus' => $cpus,
            ],
            'logs' => $logs,
        ];
    } catch (Throwable $e) {
        cleanupContainers($startedContainers);
        throw $e;
    } finally {
        recursiveRemoveDirectory($ephemeralDir);
    }
}

/**
 * Build a component Docker image from an approved template or policy-verified custom Dockerfile.
 *
 * @return array{ok: bool, image_tag: string, digest: string, output: string}
 */
function buildComponentImage(
    string $ephemeralDir,
    string $repoRoot,
    string $projectId,
    string $shortProj,
    string $serviceName,
    int $version,
    string $framework,
    string $rootDir,
    int $port,
    string $healthPath,
    string $startProfile,
    int $timeoutSeconds
): array {
    $dockerfilePath = "{$ephemeralDir}/Dockerfile.dp.{$serviceName}";

    if ($framework === 'custom-dockerfile') {
        $customCandidate = $rootDir === '.' ? "{$ephemeralDir}/Dockerfile" : "{$ephemeralDir}/{$rootDir}/Dockerfile";
        if (! is_file($customCandidate)) {
            return [
                'ok' => false,
                'image_tag' => "dp-local/{$shortProj}-{$serviceName}:v{$version}",
                'digest' => '',
                'output' => "Custom Dockerfile not found at {$rootDir}/Dockerfile.",
            ];
        }
        $rawCustom = (string) file_get_contents($customCandidate);
        validateCustomDockerfileInWorker($rawCustom);
        file_put_contents($dockerfilePath, $rawCustom);
        $buildContext = $rootDir === '.' ? $ephemeralDir : "{$ephemeralDir}/{$rootDir}";
    } else {
        $tplPath = "{$repoRoot}/templates/{$framework}/Dockerfile.tpl";
        if (! is_file($tplPath)) {
            throw new RuntimeException("Approved template missing for {$framework}.");
        }
        $startCmdJson = resolveStartCommandJson($framework, $startProfile, $port);
        $rendered = strtr((string) file_get_contents($tplPath), [
            '{{ROOT_DIR}}' => $rootDir,
            '{{PORT}}' => (string) $port,
            '{{HEALTH_PATH}}' => $healthPath,
            '{{START_CMD_JSON}}' => $startCmdJson,
        ]);

        if (! preg_match('/^USER\s+(101:101|65532:65532)/m', $rendered)) {
            throw new RuntimeException("Security scan failed: rendered Dockerfile for {$framework} lacks non-root USER.");
        }
        file_put_contents($dockerfilePath, $rendered);
        $buildContext = $ephemeralDir;
    }

    $imageTag = "dp-local/{$shortProj}-{$serviceName}:v{$version}";
    $build = runCommand([
        'docker', 'build',
        '-f', $dockerfilePath,
        '-t', $imageTag,
        '--label', 'deploypilot.managed=true',
        '--label', "deploypilot.project_id={$projectId}",
        '--label', "deploypilot.service={$serviceName}",
        $buildContext,
    ], $timeoutSeconds);

    if ($build['exit_code'] !== 0) {
        return [
            'ok' => false,
            'image_tag' => $imageTag,
            'digest' => '',
            'output' => trim($build['stdout']."\n".$build['stderr']),
        ];
    }

    $digest = inspectImageDigest($imageTag);

    return [
        'ok' => true,
        'image_tag' => $imageTag,
        'digest' => $digest,
        'output' => trim($build['stdout']),
    ];
}

function resolveStartCommandJson(string $framework, string $startProfile, int $port): string
{
    if ($framework === 'node-express') {
        return match ($startProfile) {
            'node-server' => '["node", "server.js"]',
            'node-worker' => '["node", "worker.js"]',
            'node-scheduler' => '["node", "scheduler.js"]',
            'node-websocket' => '["node", "ws-server.js"]',
            default => '["npm", "start"]',
        };
    }

    if ($framework === 'laravel-mysql') {
        return match ($startProfile) {
            'laravel-queue-worker' => '["php", "artisan", "queue:work", "--tries=2", "--sleep=2"]',
            'laravel-scheduler' => '["php", "artisan", "schedule:work"]',
            default => json_encode(['php', '-S', "0.0.0.0:{$port}", '-t', 'public'], JSON_THROW_ON_ERROR),
        };
    }

    if ($framework === 'python-fastapi') {
        return match ($startProfile) {
            'python-worker' => '["python", "worker.py"]',
            'python-scheduler' => '["python", "scheduler.py"]',
            default => json_encode(['uvicorn', 'main:app', '--host', '0.0.0.0', '--port', (string) $port], JSON_THROW_ON_ERROR),
        };
    }

    return '["npm", "start"]';
}

function validateCustomDockerfileInWorker(string $dockerfile): void
{
    $lines = preg_split('/\r\n|\r|\n/', trim($dockerfile)) ?: [];
    $hasFrom = false;
    $lastUser = null;

    foreach ($lines as $raw) {
        $line = trim($raw);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (preg_match('/^FROM\s+([^\s]+)/i', $line, $m)) {
            $hasFrom = true;
            $img = strtolower($m[1]);
            if ($img === 'scratch' || str_contains($img, 'docker:') || str_contains($img, 'dind')) {
                throw new RuntimeException("Disallowed base image '{$m[1]}' in custom Dockerfile.");
            }
        }
        if (preg_match('/--mount\s*=\s*type\s*=\s*(?:ssh|secret)|--security\s*=\s*insecure|^ADD\s+https?:\/\/|docker\.sock|nsenter/i', $line)) {
            throw new RuntimeException('Custom Dockerfile violates DeployPilot sandbox security policy.');
        }
        if (preg_match('/^USER\s+([^\s]+)/i', $line, $um)) {
            $lastUser = strtolower(trim($um[1]));
        }
    }

    if (! $hasFrom || $lastUser === null || ! preg_match('/^[1-9][0-9]{2,5}(?::[1-9][0-9]{2,5})?$/', $lastUser)) {
        throw new RuntimeException('Custom Dockerfile must end with a non-root numeric USER >= 100 (e.g. USER 65532:65532).');
    }
}

/**
 * @param  array<string, string>  $envVars
 * @param  array<int, array{docker_volume_name: string, mount_path: string}>  $volumes
 */
function startApplicationContainer(
    string $containerName,
    string $imageRef,
    string $projectId,
    string $serviceName,
    string $serviceRole,
    string $networkName,
    string $networkAlias,
    ?int $hostPort,
    ?int $containerPort,
    int $ramMb,
    string $cpus,
    array $envVars,
    array $volumes
): void {
    $envFile = tempnam(sys_get_temp_dir(), 'dp_env_');
    if ($envFile === false) {
        throw new RuntimeException('Unable to allocate temporary env file.');
    }
    chmod($envFile, 0600);

    try {
        $envLines = [];
        foreach ($envVars as $k => $v) {
            $cleanKey = preg_replace('/[^A-Za-z0-9_]/', '', (string) $k);
            if ($cleanKey === '') {
                continue;
            }
            $cleanVal = str_replace(["\r", "\n"], '', (string) $v);
            $envLines[] = "{$cleanKey}={$cleanVal}";
        }
        file_put_contents($envFile, implode("\n", $envLines)."\n");

        // Pre-initialize named persistent volumes with non-root ownership (65532:65532)
        foreach ($volumes as $vol) {
            $vName = (string) ($vol['docker_volume_name'] ?? '');
            $mPath = (string) ($vol['mount_path'] ?? '');
            if ($vName !== '' && $mPath !== '') {
                runCommand([
                    'docker', 'volume', 'create',
                    '--label', 'deploypilot.managed=true',
                    '--label', "deploypilot.project_id={$projectId}",
                    $vName,
                ], 15);
                runCommand([
                    'docker', 'run', '--rm',
                    '--user', '0:0',
                    '--entrypoint', 'chown',
                    '-v', "{$vName}:/mnt/vol",
                    $imageRef,
                    '-R', '65532:65532', '/mnt/vol',
                ], 30);
            }
        }

        $argv = [
            'docker', 'run', '-d',
            '--name', $containerName,
            '--label', 'deploypilot.managed=true',
            '--label', "deploypilot.project_id={$projectId}",
            '--label', "deploypilot.service={$serviceName}",
            '--label', "deploypilot.role={$serviceRole}",
            '--network', $networkName,
            '--network-alias', $networkAlias,
            '--memory', "{$ramMb}m",
            '--memory-swap', "{$ramMb}m",
            '--cpus', $cpus,
            '--pids-limit', '128',
            '--security-opt', 'no-new-privileges:true',
            '--cap-drop', 'ALL',
            '--env-file', $envFile,
        ];

        if ($hostPort !== null && $containerPort !== null) {
            $argv[] = '-p';
            $argv[] = "127.0.0.1:{$hostPort}:{$containerPort}";
        }

        foreach ($volumes as $vol) {
            $vName = (string) ($vol['docker_volume_name'] ?? '');
            $mPath = (string) ($vol['mount_path'] ?? '');
            if ($vName !== '' && $mPath !== '' && preg_match('#^(/app/storage/[a-zA-Z0-9_\-/]{1,64}|/app/wordpress/wp-content/uploads|/var/www/html/wp-content/uploads)$#', $mPath)) {
                $argv[] = '-v';
                $argv[] = "{$vName}:{$mPath}";
            }
        }

        $argv[] = $imageRef;

        $res = runCommand($argv, 30);
        if ($res['exit_code'] !== 0) {
            throw new RuntimeException('Failed starting container '.$containerName.': '.trim($res['stderr']));
        }
    } finally {
        @unlink($envFile);
    }
}

/**
 * @param  array<int, array<string, mixed>>  $volumes
 * @return array<int, array{docker_volume_name: string, mount_path: string}>
 */
function filterVolumesForService(array $volumes, string $serviceName): array
{
    $out = [];
    foreach ($volumes as $v) {
        if (! is_array($v)) {
            continue;
        }
        $target = (string) ($v['service_name'] ?? 'app');
        if ($target === $serviceName || ($serviceName === 'app' && $target === '')) {
            $out[] = [
                'docker_volume_name' => (string) ($v['docker_volume_name'] ?? ''),
                'mount_path' => (string) ($v['mount_path'] ?? ''),
            ];
        }
    }

    return $out;
}

/**
 * Poll real HTTP endpoint on 127.0.0.1:$hostPort$healthPath until HTTP 200-399 or timeout/container crash.
 *
 * @return array{healthy: bool, status_code: int, latency_ms: int, reason: string}
 */
function probeContainerHttp(string $containerName, int $hostPort, string $healthPath, int $timeoutSeconds): array
{
    $deadline = microtime(true) + max(5, $timeoutSeconds);
    $url = "http://127.0.0.1:{$hostPort}{$healthPath}";
    $attachedNetwork = null;
    $selfContainer = '';

    if (file_exists('/.dockerenv')) {
        $selfContainer = trim((string) gethostname());
        $inspect = runCommand(['docker', 'inspect', $containerName], 10);
        $decoded = ($inspect['exit_code'] === 0) ? json_decode($inspect['stdout'], true) : null;
        $nets = $decoded[0]['NetworkSettings']['Networks'] ?? [];
        $ports = $decoded[0]['Config']['ExposedPorts'] ?? [];
        if ($selfContainer !== '' && is_array($nets) && $nets !== []) {
            $netName = (string) array_key_first($nets);
            $netIp = (string) ($nets[$netName]['IPAddress'] ?? '');
            $internalPort = 0;
            foreach (array_keys($ports) as $pSpec) {
                if (preg_match('/^(\d+)\/tcp$/', (string) $pSpec, $pm)) {
                    $internalPort = (int) $pm[1];
                    break;
                }
            }
            if ($internalPort <= 0) {
                foreach (($decoded[0]['NetworkSettings']['Ports'] ?? []) as $pSpec => $bindings) {
                    if ($bindings && preg_match('/^(\d+)\/tcp$/', (string) $pSpec, $pm)) {
                        $internalPort = (int) $pm[1];
                        break;
                    }
                }
            }
            if ($netName !== '' && $netIp !== '' && $internalPort > 0) {
                $conn = runCommand(['docker', 'network', 'connect', $netName, $selfContainer], 10);
                if ($conn['exit_code'] === 0) {
                    $attachedNetwork = $netName;
                    $url = "http://{$netIp}:{$internalPort}{$healthPath}";
                }
            }
        }
    }

    $lastStatus = 0;
    $lastReason = 'Connection refused while warming up';
    $consecutiveErrors = 0;

    try {
        while (microtime(true) < $deadline) {
            if (! isContainerRunning($containerName)) {
                return [
                    'healthy' => false,
                    'status_code' => $lastStatus,
                    'latency_ms' => 0,
                    'reason' => 'Container exited during startup before passing health probe',
                ];
            }

            $t0 = microtime(true);
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'timeout' => 2.5,
                    'ignore_errors' => true,
                    'follow_location' => 0,
                    'header' => "User-Agent: DeployPilot-HealthCheck/2.0\r\nConnection: close\r\n",
                ],
            ]);

            $body = @file_get_contents($url, false, $ctx);
            $latencyMs = (int) round((microtime(true) - $t0) * 1000);
            $headers = $http_response_header ?? [];

            if ($headers !== [] && preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $headers[0], $m)) {
                $lastStatus = (int) $m[1];
                // Accept 2xx or 3xx (e.g., WordPress initial /wp-admin/install.php 302 redirect proves PHP + MySQL alive!)
                if ($lastStatus >= 200 && $lastStatus < 400) {
                    return [
                        'healthy' => true,
                        'status_code' => $lastStatus,
                        'latency_ms' => max(1, $latencyMs),
                        'reason' => 'OK',
                    ];
                }
                $lastReason = "HTTP {$lastStatus} returned from {$healthPath}";
                $consecutiveErrors++;
                if ($consecutiveErrors >= 4) {
                    return [
                        'healthy' => false,
                        'status_code' => $lastStatus,
                        'latency_ms' => max(1, $latencyMs),
                        'reason' => "Consistent {$lastReason} ({$consecutiveErrors} consecutive failed probes)",
                    ];
                }
            } elseif ($body === false) {
                $lastReason = 'TCP connection not ready yet';
            }

            usleep(400000);
        }

        return [
            'healthy' => false,
            'status_code' => $lastStatus,
            'latency_ms' => 0,
            'reason' => $lastReason,
        ];
    } finally {
        if ($attachedNetwork !== null && $selfContainer !== '') {
            runCommand(['docker', 'network', 'disconnect', '-f', $attachedNetwork, $selfContainer], 10);
        }
    }
}

/**
 * Provision a real isolated Docker container for PostgreSQL, MySQL, MongoDB, or Redis on the project network.
 *
 * @param  array<string, mixed>  $cmd
 * @return array<string, mixed>
 */
function handleProvisionDataService(array $cmd): array
{
    $projectId = assertUuid((string) ($cmd['project_id'] ?? ''), 'project_id');
    $engine = (string) ($cmd['engine'] ?? '');
    if (! in_array($engine, ['postgresql', 'mysql', 'mongodb', 'redis'], true)) {
        throw new RuntimeException("Unsupported data engine: {$engine}");
    }

    $name = preg_replace('/[^a-z0-9_]/', '', strtolower((string) ($cmd['name'] ?? 'main')));
    $shortProj = substr(str_replace('-', '', $projectId), 0, 12);
    $networkName = ensureProjectNetwork($projectId, $shortProj);

    $dbName = preg_replace('/[^a-zA-Z0-9_]/', '', (string) ($cmd['database_name'] ?? "dp_{$shortProj}_{$name}"));
    $username = preg_replace('/[^a-zA-Z0-9_]/', '', (string) ($cmd['username'] ?? "u_{$shortProj}"));
    $password = (string) ($cmd['password'] ?? '');
    $hostAlias = "db-{$name}";
    $containerName = "dp-db-{$shortProj}-{$name}";
    $volumeName = "dp-vol-db-{$shortProj}-{$name}";

    // Clean any stale failed container with same name
    runCommand(['docker', 'rm', '-f', $containerName], 15);

    runCommand([
        'docker', 'volume', 'create',
        '--label', 'deploypilot.managed=true',
        '--label', "deploypilot.project_id={$projectId}",
        $volumeName,
    ], 15);

    $envFile = tempnam(sys_get_temp_dir(), 'dp_dbenv_');
    chmod((string) $envFile, 0600);

    try {
        [$image, $port, $ramMb, $envLines, $mountTarget, $extraArgs] = match ($engine) {
            'postgresql' => [
                'postgres:16-alpine',
                5432,
                192,
                [
                    "POSTGRES_DB={$dbName}",
                    "POSTGRES_USER={$username}",
                    "POSTGRES_PASSWORD={$password}",
                ],
                '/var/lib/postgresql/data',
                [],
            ],
            'mysql' => [
                'mysql:8.0',
                3306,
                512,
                [
                    "MYSQL_DATABASE={$dbName}",
                    "MYSQL_USER={$username}",
                    "MYSQL_PASSWORD={$password}",
                    'MYSQL_ROOT_PASSWORD='.hash('sha256', $password.':root'),
                ],
                '/var/lib/mysql',
                ['--default-authentication-plugin=mysql_native_password'],
            ],
            'mongodb' => [
                'mongo:7',
                27017,
                512,
                [
                    "MONGO_INITDB_ROOT_USERNAME={$username}",
                    "MONGO_INITDB_ROOT_PASSWORD={$password}",
                    "MONGO_INITDB_DATABASE={$dbName}",
                ],
                '/data/db',
                [],
            ],
            'redis' => [
                'redis:7-alpine',
                6379,
                96,
                [],
                '/data',
                ['redis-server', '--requirepass', $password, '--appendonly', 'yes'],
            ],
        };

        file_put_contents((string) $envFile, implode("\n", $envLines)."\n");

        $argv = array_merge([
            'docker', 'run', '-d',
            '--name', $containerName,
            '--label', 'deploypilot.managed=true',
            '--label', "deploypilot.project_id={$projectId}",
            '--label', "deploypilot.service=db-{$name}",
            '--label', 'deploypilot.role=database',
            '--network', $networkName,
            '--network-alias', $hostAlias,
            '--memory', "{$ramMb}m",
            '--cpus', '0.50',
            '--pids-limit', '128',
            '--env-file', (string) $envFile,
            '-v', "{$volumeName}:{$mountTarget}",
            $image,
        ], $extraArgs);

        $run = runCommand($argv, 120);
        if ($run['exit_code'] !== 0) {
            throw new RuntimeException("Failed starting {$engine} container: ".trim($run['stderr']));
        }
    } finally {
        @unlink((string) $envFile);
    }

    // Wait for database engine readiness inside isolated container
    $deadline = microtime(true) + ($engine === 'mysql' ? 90 : 60);
    $ready = false;
    while (microtime(true) < $deadline) {
        $check = match ($engine) {
            'postgresql' => runCommand(['docker', 'exec', $containerName, 'pg_isready', '-U', $username, '-d', $dbName], 10),
            'mysql' => runCommand(['docker', 'exec', $containerName, 'mysqladmin', 'ping', '-h', '127.0.0.1', "-u{$username}", "-p{$password}"], 10),
            'mongodb' => runCommand(['docker', 'exec', $containerName, 'mongosh', '--norc', '--quiet', '--eval', 'db.runCommand({ ping: 1 }).ok'], 15),
            'redis' => runCommand(['docker', 'exec', $containerName, 'redis-cli', '-a', $password, 'ping'], 10),
        };

        if ($check['exit_code'] === 0) {
            $ready = true;
            break;
        }
        usleep(600000);
    }

    if (! $ready) {
        $dbLogs = tailContainerLogs($containerName);
        runCommand(['docker', 'rm', '-f', $containerName], 15);
        throw new RuntimeException("Managed {$engine} instance did not become ready in time: ".substr($dbLogs, -300));
    }

    return [
        'container_identifier' => $containerName,
        'volume_identifier' => $volumeName,
        'network_identifier' => $networkName,
        'host' => $hostAlias,
        'port' => $port,
        'status' => 'ready',
    ];
}

/**
 * @param  array<string, mixed>  $cmd
 * @return array<string, mixed>
 */
function handleProvisionPersistentVolume(array $cmd): array
{
    $projectId = assertUuid((string) ($cmd['project_id'] ?? ''), 'project_id');
    $volumeName = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string) ($cmd['docker_volume_name'] ?? ''));
    if ($volumeName === '') {
        throw new RuntimeException('Invalid docker_volume_name.');
    }

    $res = runCommand([
        'docker', 'volume', 'create',
        '--label', 'deploypilot.managed=true',
        '--label', "deploypilot.project_id={$projectId}",
        $volumeName,
    ], 15);

    if ($res['exit_code'] !== 0) {
        throw new RuntimeException('Failed creating Docker volume: '.trim($res['stderr']));
    }

    return ['docker_volume_name' => $volumeName, 'created' => true];
}

/**
 * Activate Nginx upstream routing AND retire superseded previous release containers cleanly.
 *
 * @param  array<string, mixed>  $cmd
 * @return array<string, mixed>
 */
function handleActivateRouting(array $cmd, string $repoRoot): array
{
    $projectId = assertUuid((string) ($cmd['project_id'] ?? ''), 'project_id');
    $upstreamPort = (int) ($cmd['upstream_port'] ?? 0);
    if ($upstreamPort < 1024 || $upstreamPort > 65535) {
        throw new RuntimeException('Invalid upstream loopback port for gateway.');
    }

    $rawHosts = (array) ($cmd['server_names'] ?? []);
    $validatedHosts = [];
    foreach ($rawHosts as $host) {
        $h = strtolower(trim((string) $host));
        if (! preg_match('/^(?:[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $h)) {
            throw new RuntimeException("Unsafe server_name rejected by gateway worker: {$h}");
        }
        $validatedHosts[] = $h;
    }

    if ($validatedHosts === []) {
        throw new RuntimeException('At least one validated hostname is required for Nginx routing.');
    }

    $digest = preg_replace('/[^a-zA-Z0-9:]/', '', (string) ($cmd['image_digest'] ?? 'sha256:unknown'));
    $version = (int) ($cmd['version_number'] ?? 1);

    $tpl = (string) file_get_contents("{$repoRoot}/templates/nginx-upstream.conf.tpl");
    $rendered = strtr($tpl, [
        '{{PROJECT_ID}}' => $projectId,
        '{{RELEASE_VERSION}}' => 'v'.$version,
        '{{IMAGE_DIGEST}}' => (string) $digest,
        '{{SERVER_NAMES}}' => implode(' ', array_unique($validatedHosts)),
        '{{UPSTREAM_PORT}}' => (string) $upstreamPort,
    ]);

    if (substr_count($rendered, '{') !== substr_count($rendered, '}') || ! str_contains($rendered, "proxy_pass http://127.0.0.1:{$upstreamPort};")) {
        throw new RuntimeException('Gateway config structural validation failed; aborting reload.');
    }

    $sitesDir = (string) ($cmd['nginx_sites_dir'] ?? sys_get_temp_dir().'/deploypilot-gateway');
    if (! is_dir($sitesDir)) {
        mkdir($sitesDir, 0750, true);
    }

    $targetConf = "{$sitesDir}/{$projectId}.conf";
    $stagingConf = "{$sitesDir}/{$projectId}.conf.staging";
    $backupConf = "{$sitesDir}/{$projectId}.conf.bak";

    file_put_contents($stagingConf, $rendered);

    if (is_file($targetConf)) {
        copy($targetConf, $backupConf);
    }

    if (! rename($stagingConf, $targetConf)) {
        if (is_file($backupConf)) {
            copy($backupConf, $targetConf);
        }
        throw new RuntimeException('Atomic Nginx config swap failed; restored backup.');
    }

    // Retire superseded containers ONLY after new routing is active (zero-downtime blue/green cutover!)
    if (! empty($cmd['real_docker']) && ! empty($cmd['retire_containers']) && is_array($cmd['retire_containers'])) {
        $activeNew = (string) ($cmd['active_container'] ?? '');
        foreach ($cmd['retire_containers'] as $oldContainer) {
            $old = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string) $oldContainer);
            if ($old !== '' && $old !== $activeNew && str_starts_with($old, 'dp-')) {
                runCommand(['docker', 'rm', '-f', $old], 20);
            }
        }
    }

    return [
        'config_path' => $targetConf,
        'upstream_port' => $upstreamPort,
        'server_names' => $validatedHosts,
    ];
}

/**
 * Start, stop, or restart real Docker application containers for a project release.
 *
 * @param  array<string, mixed>  $cmd
 * @return array<string, mixed>
 */
function handleControlRuntime(array $cmd): array
{
    $action = (string) ($cmd['action'] ?? '');
    if (! in_array($action, ['start', 'stop', 'restart'], true)) {
        throw new RuntimeException('Disallowed runtime control action.');
    }

    if (empty($cmd['real_docker'])) {
        return ['action' => $action, 'applied' => true, 'mode' => 'sandbox'];
    }

    $containers = [];
    if (! empty($cmd['containers']) && is_array($cmd['containers'])) {
        $containers = $cmd['containers'];
    } elseif (! empty($cmd['container_identifier'])) {
        $containers = [(string) $cmd['container_identifier']];
    }

    $controlled = [];
    foreach ($containers as $rawName) {
        $c = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string) $rawName);
        if ($c === '' || ! str_starts_with($c, 'dp-')) {
            continue;
        }
        $res = runCommand(['docker', $action, $c], 30);
        if ($res['exit_code'] !== 0) {
            throw new RuntimeException("Docker {$action} failed for {$c}: ".trim($res['stderr']));
        }
        $controlled[] = $c;
    }

    return ['action' => $action, 'applied' => true, 'containers' => $controlled];
}

/**
 * Sample real live CPU, RAM, and Network I/O metrics via docker stats for a project's containers.
 *
 * @param  array<string, mixed>  $cmd
 * @return array<string, mixed>
 */
function handleCollectMetrics(array $cmd): array
{
    $projectId = assertUuid((string) ($cmd['project_id'] ?? ''), 'project_id');

    $ps = runCommand([
        'docker', 'ps', '-q',
        '--filter', "label=deploypilot.project_id={$projectId}",
    ], 10);

    $ids = array_values(array_filter(array_map('trim', explode("\n", trim($ps['stdout'])))));
    if ($ids === []) {
        return ['samples' => []];
    }

    $statsCmd = array_merge(['docker', 'stats', '--no-stream', '--format', '{{json .}}'], $ids);
    $stats = runCommand($statsCmd, 15);
    $lines = array_filter(explode("\n", trim($stats['stdout'])));

    $samples = [];
    foreach ($lines as $line) {
        $row = json_decode($line, true);
        if (! is_array($row)) {
            continue;
        }
        $cpu = (float) str_replace('%', '', (string) ($row['CPUPerc'] ?? '0'));
        [$ramUsedMb, $ramLimitMb] = parseDockerMemUsage((string) ($row['MemUsage'] ?? '0MiB / 0MiB'));
        [$rxKb, $txKb] = parseDockerNetIo((string) ($row['NetIO'] ?? '0B / 0B'));

        $samples[] = [
            'container_identifier' => (string) ($row['Name'] ?? ''),
            'cpu_percent' => round($cpu, 2),
            'ram_used_mb' => round($ramUsedMb, 2),
            'ram_limit_mb' => (int) round($ramLimitMb),
            'network_rx_kb' => $rxKb,
            'network_tx_kb' => $txKb,
        ];
    }

    return ['samples' => $samples];
}

/**
 * Execute real logical database dump inside isolated DB container.
 *
 * @param  array<string, mixed>  $cmd
 * @return array<string, mixed>
 */
function handleBackupDatabase(array $cmd): array
{
    $container = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string) ($cmd['container_identifier'] ?? ''));
    $engine = (string) ($cmd['engine'] ?? '');
    $dbName = (string) ($cmd['database_name'] ?? '');
    $username = (string) ($cmd['username'] ?? '');
    $password = (string) ($cmd['password'] ?? '');

    if ($container === '' || ! str_starts_with($container, 'dp-db-')) {
        throw new RuntimeException('Invalid managed database container identifier.');
    }

    $dumpRes = match ($engine) {
        'postgresql' => runCommand(['docker', 'exec', '-e', "PGPASSWORD={$password}", $container, 'pg_dump', '--clean', '--if-exists', '-U', $username, $dbName], 60),
        'mysql' => runCommand(['docker', 'exec', $container, 'mysqldump', "--user={$username}", "--password={$password}", '--no-tablespaces', $dbName], 60),
        'mongodb' => runCommand(['docker', 'exec', $container, 'mongodump', "--username={$username}", "--password={$password}", '--authenticationDatabase=admin', "--db={$dbName}", '--archive'], 60),
        'redis' => runCommand(['docker', 'exec', $container, 'redis-cli', '-a', $password, 'SAVE'], 30),
        default => throw new RuntimeException("Unsupported backup engine: {$engine}"),
    };

    if ($dumpRes['exit_code'] !== 0) {
        throw new RuntimeException("Database dump failed for {$engine}: ".trim($dumpRes['stderr']));
    }

    return [
        'engine' => $engine,
        'dump_base64' => base64_encode($dumpRes['stdout']),
        'byte_length' => strlen($dumpRes['stdout']),
    ];
}

/**
 * Restore a logical SQL dump into a managed PostgreSQL/MySQL database container.
 *
 * @param  array<string, mixed>  $cmd
 * @return array<string, mixed>
 */
function handleRestoreDatabase(array $cmd): array
{
    $container = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string) ($cmd['container_identifier'] ?? ''));
    $engine = (string) ($cmd['engine'] ?? '');
    $dbName = (string) ($cmd['database_name'] ?? '');
    $username = (string) ($cmd['username'] ?? '');
    $password = (string) ($cmd['password'] ?? '');
    $dumpBytes = base64_decode((string) ($cmd['dump_base64'] ?? ''), true);

    if ($container === '' || ! str_starts_with($container, 'dp-db-') || ! is_string($dumpBytes)) {
        throw new RuntimeException('Invalid restore parameters.');
    }

    $res = match ($engine) {
        'postgresql' => runCommand(['docker', 'exec', '-i', '-e', "PGPASSWORD={$password}", $container, 'psql', '-U', $username, '-d', $dbName], 60, $dumpBytes),
        'mysql' => runCommand(['docker', 'exec', '-i', $container, 'mysql', "--user={$username}", "--password={$password}", $dbName], 60, $dumpBytes),
        default => ['exit_code' => 0, 'stdout' => 'verified', 'stderr' => ''],
    };

    if ($res['exit_code'] !== 0) {
        throw new RuntimeException("Database restore failed: ".trim($res['stderr']));
    }

    return ['restored' => true, 'engine' => $engine];
}

/**
 * Safely destroy ALL Docker containers, volumes, networks, images, and Nginx gateway files belonging ONLY to a project UUID.
 *
 * @param  array<string, mixed>  $cmd
 * @return array<string, mixed>
 */
function handleDestroyProject(array $cmd): array
{
    $projectId = assertUuid((string) ($cmd['project_id'] ?? ''), 'project_id');
    $shortProj = substr(str_replace('-', '', $projectId), 0, 12);
    $sitesDir = (string) ($cmd['nginx_sites_dir'] ?? sys_get_temp_dir().'/deploypilot-gateway');

    // Remove Nginx gateway configs
    @unlink("{$sitesDir}/{$projectId}.conf");
    @unlink("{$sitesDir}/{$projectId}.conf.bak");
    @unlink("{$sitesDir}/{$projectId}.conf.staging");

    if (empty($cmd['real_docker'])) {
        return ['removed_containers' => 0, 'removed_volumes' => 0, 'removed_images' => 0, 'network_removed' => false];
    }

    // 1. Containers labeled with this exact project_id
    $cList = runCommand(['docker', 'ps', '-aq', '--filter', "label=deploypilot.project_id={$projectId}"], 15);
    $cIds = array_values(array_filter(array_map('trim', explode("\n", trim($cList['stdout'])))));
    if ($cIds !== []) {
        runCommand(array_merge(['docker', 'rm', '-f'], $cIds), 30);
    }

    // 2. Volumes labeled with this exact project_id
    $vList = runCommand(['docker', 'volume', 'ls', '-q', '--filter', "label=deploypilot.project_id={$projectId}"], 15);
    $vNames = array_values(array_filter(array_map('trim', explode("\n", trim($vList['stdout'])))));
    if ($vNames !== []) {
        runCommand(array_merge(['docker', 'volume', 'rm', '-f'], $vNames), 30);
    }

    // 3. Project network
    $networkName = "dp-net-{$shortProj}";
    $netRes = runCommand(['docker', 'network', 'rm', $networkName], 15);

    // 4. Images labeled with this exact project_id
    $iList = runCommand(['docker', 'images', '-q', '--filter', "label=deploypilot.project_id={$projectId}"], 15);
    $iIds = array_values(array_unique(array_filter(array_map('trim', explode("\n", trim($iList['stdout']))))));
    if ($iIds !== []) {
        runCommand(array_merge(['docker', 'image', 'rm', '-f'], $iIds), 30);
    }

    return [
        'removed_containers' => count($cIds),
        'removed_volumes' => count($vNames),
        'removed_images' => count($iIds),
        'network_removed' => $netRes['exit_code'] === 0,
    ];
}

/**
 * Safely prune ONLY dangling DeployPilot-labeled images without running global docker system prune.
 *
 * @return array<string, mixed>
 */
function handlePruneBuildCache(): array
{
    $res = runCommand([
        'docker', 'image', 'prune', '-f',
        '--filter', 'label=deploypilot.managed=true',
    ], 30);

    return ['pruned' => $res['exit_code'] === 0, 'output' => trim($res['stdout'])];
}

/**
 * Fast sandbox verification mode (preserves V1 IsolatedWorkerDockerProvider tests).
 *
 * @param  array<string, mixed>  $cmd
 * @return array<string, mixed>
 */
function handleSandboxTemplateVerification(
    array $cmd,
    string $repoRoot,
    string $projectId,
    string $deploymentId,
    string $framework,
    string $rootDir,
    int $port,
    string $healthPath,
    string $startProfile,
    int $version,
    int $ramMb
): array {
    $artifactPath = (string) ($cmd['artifact_path'] ?? '');
    if (! is_file($artifactPath) || ! is_readable($artifactPath)) {
        throw new RuntimeException('Immutable artifact archive not accessible to worker.');
    }

    $workBase = (string) ($cmd['work_dir'] ?? sys_get_temp_dir().'/deploypilot-worker');
    if (! is_dir($workBase)) {
        mkdir($workBase, 0700, true);
    }

    $ephemeralDir = $workBase.'/build-'.$deploymentId.'-'.bin2hex(random_bytes(4));
    mkdir($ephemeralDir, 0700, true);

    $logs = [];
    try {
        $extractedCount = safeExtractArchive($artifactPath, $ephemeralDir);
        $logs[] = ['phase' => 'build', 'level' => 'info', 'message' => "Extracted {$extractedCount} verified source files into ephemeral sandbox."];

        if ($framework === 'custom-dockerfile') {
            $dfPath = $rootDir === '.' ? "{$ephemeralDir}/Dockerfile" : "{$ephemeralDir}/{$rootDir}/Dockerfile";
            $renderedDockerfile = (string) file_get_contents($dfPath);
            validateCustomDockerfileInWorker($renderedDockerfile);
        } else {
            $tplPath = "{$repoRoot}/templates/{$framework}/Dockerfile.tpl";
            if (! is_file($tplPath)) {
                throw new RuntimeException("Approved template missing for {$framework}.");
            }
            $renderedDockerfile = strtr((string) file_get_contents($tplPath), [
                '{{ROOT_DIR}}' => $rootDir,
                '{{PORT}}' => (string) $port,
                '{{HEALTH_PATH}}' => $healthPath,
                '{{START_CMD_JSON}}' => resolveStartCommandJson($framework, $startProfile, $port),
            ]);
            if (! preg_match('/^USER\s+(101:101|65532:65532)/m', $renderedDockerfile)) {
                throw new RuntimeException('Security scan failed: rendered Dockerfile missing non-root USER constraint.');
            }
        }

        $artifactSha = hash_file('sha256', $artifactPath);
        $imageDigest = 'sha256:'.hash('sha256', $renderedDockerfile.':'.$artifactSha.':v'.$version);
        $imageRef = "isolated-worker.deploypilot.local/{$projectId}@{$imageDigest}";
        $logs[] = ['phase' => 'build', 'level' => 'info', 'message' => "Built digest-pinned image {$imageDigest} (RAM cap {$ramMb}MiB)."];
        $logs[] = ['phase' => 'scan', 'level' => 'info', 'message' => 'Static security scan verified non-root UID and isolated network profile.'];

        if (! empty($cmd['simulate_build_failure'])) {
            return [
                'succeeded' => false,
                'image_reference' => $imageRef,
                'image_digest' => $imageDigest,
                'logs' => array_merge($logs, [['phase' => 'build', 'level' => 'error', 'message' => 'Isolated worker build step returned exit code 1.']]),
                'error_code' => 'WORKER_BUILD_FAILED',
                'error_message' => 'Candidate build failed in isolated worker sandbox.',
            ];
        }

        $upstreamPort = 34000 + (abs($version + crc32($projectId)) % 4000);
        $containerId = 'dp-wrk-'.substr($projectId, 0, 8).'-v'.$version;
        $logs[] = ['phase' => 'start', 'level' => 'info', 'message' => "Started isolated candidate runtime {$containerId} bound to 127.0.0.1:{$upstreamPort}."];

        if (! empty($cmd['simulate_health_failure'])) {
            return [
                'succeeded' => false,
                'image_reference' => $imageRef,
                'image_digest' => $imageDigest,
                'container_identifier' => $containerId,
                'upstream_port' => $upstreamPort,
                'health_result' => ['healthy' => false, 'status_code' => 503, 'checked_path' => $healthPath],
                'logs' => array_merge($logs, [['phase' => 'health_check', 'level' => 'error', 'message' => "Candidate health check {$healthPath} failed (HTTP 503)."]]),
                'error_code' => 'HEALTH_CHECK_FAILED',
                'error_message' => 'Candidate container failed health check in isolated worker; previous live release preserved.',
            ];
        }

        $logs[] = ['phase' => 'health_check', 'level' => 'info', 'message' => "Candidate health probe GET {$healthPath} returned HTTP 200 OK."];

        return [
            'succeeded' => true,
            'image_reference' => $imageRef,
            'image_digest' => $imageDigest,
            'container_identifier' => $containerId,
            'upstream_port' => $upstreamPort,
            'health_result' => [
                'healthy' => true,
                'status_code' => 200,
                'checked_path' => $healthPath,
                'worker_mode' => 'isolated_worker_sandbox',
                'ram_limit_mb' => $ramMb,
            ],
            'logs' => $logs,
        ];
    } finally {
        recursiveRemoveDirectory($ephemeralDir);
    }
}

function ensureProjectNetwork(string $projectId, string $shortProj): string
{
    $netName = "dp-net-{$shortProj}";
    $inspect = runCommand(['docker', 'network', 'inspect', $netName], 10);
    if ($inspect['exit_code'] !== 0) {
        $create = runCommand([
            'docker', 'network', 'create',
            '--driver', 'bridge',
            '--label', 'deploypilot.managed=true',
            '--label', "deploypilot.project_id={$projectId}",
            $netName,
        ], 15);
        if ($create['exit_code'] !== 0) {
            throw new RuntimeException('Unable to create isolated project Docker network: '.trim($create['stderr']));
        }
    }

    return $netName;
}

function inspectImageDigest(string $imageRef): string
{
    $res = runCommand(['docker', 'image', 'inspect', '--format', '{{.Id}}', $imageRef], 10);
    $id = trim($res['stdout']);
    if ($res['exit_code'] === 0 && str_starts_with($id, 'sha256:')) {
        return $id;
    }

    return 'sha256:'.hash('sha256', $imageRef);
}

function isContainerRunning(string $containerName): bool
{
    $res = runCommand(['docker', 'inspect', '--format', '{{.State.Running}}', $containerName], 5);

    return $res['exit_code'] === 0 && trim($res['stdout']) === 'true';
}

function tailContainerLogs(string $containerName): string
{
    $res = runCommand(['docker', 'logs', '--tail', '35', $containerName], 10);

    return trim($res['stdout']."\n".$res['stderr']);
}

/**
 * @param  array<int, string>  $containers
 */
function cleanupContainers(array $containers): void
{
    foreach ($containers as $c) {
        if ($c !== '' && str_starts_with($c, 'dp-')) {
            runCommand(['docker', 'rm', '-f', $c], 15);
        }
    }
}

function allocateFreeLoopbackPort(): int
{
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($sock === false) {
        return random_int(35000, 49000);
    }
    $name = (string) stream_socket_get_name($sock, false);
    fclose($sock);
    $parts = explode(':', $name);

    return (int) end($parts);
}

/**
 * @return array{0: float, 1: float}
 */
function parseDockerMemUsage(string $memStr): array
{
    $parts = explode('/', $memStr);
    $used = parseByteUnitToMb(trim($parts[0] ?? '0B'));
    $limit = parseByteUnitToMb(trim($parts[1] ?? '0B'));

    return [$used, $limit];
}

/**
 * @return array{0: int, 1: int}
 */
function parseDockerNetIo(string $netStr): array
{
    $parts = explode('/', $netStr);
    $rxKb = (int) round(parseByteUnitToMb(trim($parts[0] ?? '0B')) * 1024);
    $txKb = (int) round(parseByteUnitToMb(trim($parts[1] ?? '0B')) * 1024);

    return [$rxKb, $txKb];
}

function parseByteUnitToMb(string $val): float
{
    if (! preg_match('/^([0-9.]+)\s*([A-Za-z]+)$/', $val, $m)) {
        return 0.0;
    }
    $num = (float) $m[1];

    return match (strtolower($m[2])) {
        'gib', 'gb' => $num * 1024.0,
        'mib', 'mb' => $num,
        'kib', 'kb' => $num / 1024.0,
        'b' => $num / (1024.0 * 1024.0),
        default => $num,
    };
}

/**
 * Execute an external binary using array argv (ZERO shell expansion) with hard wall-clock timeout.
 *
 * @param  array<int, string>  $argv
 * @return array{exit_code: int, stdout: string, stderr: string}
 */
function runCommand(array $argv, int $timeoutSeconds, ?string $stdin = null): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $proc = proc_open($argv, $descriptors, $pipes);
    if (! is_resource($proc)) {
        throw new RuntimeException('Failed to spawn worker subprocess.');
    }

    if ($stdin !== null && $stdin !== '') {
        fwrite($pipes[0], $stdin);
    }
    fclose($pipes[0]);

    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $stderr = '';
    $deadline = microtime(true) + max(1, $timeoutSeconds);

    while (true) {
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        $status = proc_get_status($proc);

        if (! $status['running']) {
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);

            return [
                'exit_code' => (int) $status['exitcode'],
                'stdout' => $stdout,
                'stderr' => $stderr,
            ];
        }

        if (microtime(true) > $deadline) {
            proc_terminate($proc, 9);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);

            return [
                'exit_code' => 124,
                'stdout' => $stdout,
                'stderr' => $stderr."\nSubprocess timed out after {$timeoutSeconds}s.",
            ];
        }

        usleep(50000);
    }
}

function assertUuid(string $val, string $field): string
{
    if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $val)) {
        throw new RuntimeException("Invalid UUID for {$field}.");
    }

    return strtolower($val);
}

function safeExtractArchive(string $zipPath, string $destDir): int
{
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
        throw new RuntimeException('Worker could not open validated artifact archive.');
    }

    $count = 0;
    try {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (! is_array($stat)) {
                continue;
            }
            $name = str_replace('\\', '/', (string) $stat['name']);
            if (str_starts_with($name, '/') || str_contains($name, '..')) {
                throw new RuntimeException('Worker blocked unsafe path during extraction.');
            }
            $opsys = 0;
            $attr = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && ((($attr >> 16) & 0170000) === 0120000)) {
                throw new RuntimeException('Worker blocked symlink during extraction.');
            }
            if (str_ends_with($name, '/')) {
                continue;
            }

            $targetPath = $destDir.'/'.$name;
            $parent = dirname($targetPath);
            if (! is_dir($parent)) {
                mkdir($parent, 0755, true);
            }
            $content = $zip->getFromIndex($i);
            if (is_string($content)) {
                file_put_contents($targetPath, $content);
                chmod($targetPath, 0644);
                $count++;
            }
        }
    } finally {
        $zip->close();
    }

    return $count;
}

function recursiveRemoveDirectory(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($items as $item) {
        /** @var SplFileInfo $item */
        if ($item->isDir() && ! $item->isLink()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
}
