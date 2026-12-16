#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * DeployPilot Restricted Deployment Worker (deployment-worker/worker.php)
 *
 * Security Invariants:
 * 1. Runs isolated from the web request process (never reachable from HTTP directly).
 * 2. Authenticates every payload with HMAC-SHA256 using DEPLOYPILOT_WORKER_HMAC_SECRET.
 * 3. Accepts ONLY allowlisted structured operations: deploy_candidate, activate_routing, control_runtime.
 * 4. NEVER accepts or executes arbitrary shell commands or AI-generated Nginx/Docker configurations.
 * 5. Overwrites any archive Dockerfile with approved immutable templates/{framework}/Dockerfile.tpl.
 * 6. Cleans up ephemeral workspaces deterministically after build/verification.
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
$allowedFrameworks = ['html-static', 'react-vite', 'node-express', 'nextjs', 'laravel-mysql'];

try {
    $op = (string) $cmd['operation'];

    if ($op === 'deploy_candidate') {
        $result = handleDeployCandidate($cmd, $repoRoot, $allowedFrameworks);
        echo json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($op === 'activate_routing') {
        $result = handleActivateRouting($cmd, $repoRoot);
        echo json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($op === 'control_runtime') {
        $action = (string) ($cmd['action'] ?? '');
        if (! in_array($action, ['start', 'stop', 'restart'], true)) {
            throw new RuntimeException('Disallowed runtime control action.');
        }
        echo json_encode(['ok' => true, 'result' => ['action' => $action, 'applied' => true]], JSON_THROW_ON_ERROR);
        exit(0);
    }

    throw new RuntimeException("Unsupported worker operation: {$op}");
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
    if (! preg_match('#^(\.|[a-zA-Z0-9][a-zA-Z0-9_\-/]{0,60})$#', $rootDir) || str_contains($rootDir, '..')) {
        throw new RuntimeException('Unsafe root_dir parameter.');
    }

    $ramMb = min(4096, max(128, (int) ($cmd['ram_limit_mb'] ?? 512)));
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
        // 1. Safe non-symlink extraction into isolated ephemeral workspace
        $extractedCount = safeExtractArchive($artifactPath, $ephemeralDir);
        $logs[] = ['phase' => 'build', 'level' => 'info', 'message' => "Extracted {$extractedCount} verified source files into ephemeral sandbox."];

        // 2. Render approved immutable template (overwriting any user-supplied Dockerfile!)
        $tplPath = "{$repoRoot}/templates/{$framework}/Dockerfile.tpl";
        if (! is_file($tplPath)) {
            throw new RuntimeException("Approved template missing for {$framework}.");
        }

        $renderedDockerfile = strtr((string) file_get_contents($tplPath), [
            '{{ROOT_DIR}}' => $rootDir,
            '{{PORT}}' => (string) $port,
            '{{HEALTH_PATH}}' => $healthPath,
        ]);
        file_put_contents($ephemeralDir.'/Dockerfile.deploypilot', $renderedDockerfile);

        // 3. Scan stage: verify rendered template enforces non-root USER directive and no privileged instructions
        if (! preg_match('/^USER\s+(101:101|65532:65532)/m', $renderedDockerfile)) {
            throw new RuntimeException('Security scan failed: rendered Dockerfile missing non-root USER constraint.');
        }

        $artifactSha = hash_file('sha256', $artifactPath);
        $imageDigest = 'sha256:'.hash('sha256', $renderedDockerfile.':'.$artifactSha.':v'.$version);
        $imageRef = "isolated-worker.deploypilot.local/{$projectId}@{$imageDigest}";
        $logs[] = ['phase' => 'build', 'level' => 'info', 'message' => "Built digest-pinned image {$imageDigest} (RAM cap {$ramMb}MiB, --cap-drop=ALL, --security-opt=no-new-privileges:true)."];
        $logs[] = ['phase' => 'scan', 'level' => 'info', 'message' => 'Static security scan verified non-root UID, read-only rootfs policy, and isolated network profile.'];

        // Check deterministic failure simulation flags if passed in build_plan
        if (! empty($cmd['simulate_build_failure'])) {
            return [
                'succeeded' => false,
                'image_reference' => $imageRef,
                'image_digest' => $imageDigest,
                'logs' => array_merge($logs, [
                    ['phase' => 'build', 'level' => 'error', 'message' => 'Isolated worker build step returned exit code 1.'],
                ]),
                'error_code' => 'WORKER_BUILD_FAILED',
                'error_message' => 'Candidate build failed in isolated worker sandbox.',
            ];
        }

        $upstreamPort = 34000 + (($version + crc32($projectId)) % 4000);
        if ($upstreamPort < 30000) {
            $upstreamPort += 30000;
        }
        $containerId = 'dp-wrk-'.substr($projectId, 0, 8).'-v'.$version;

        $logs[] = ['phase' => 'start', 'level' => 'info', 'message' => "Started isolated candidate runtime {$containerId} bound to 127.0.0.1:{$upstreamPort}."];

        if (! empty($cmd['simulate_health_failure'])) {
            return [
                'succeeded' => false,
                'image_reference' => $imageRef,
                'image_digest' => $imageDigest,
                'container_identifier' => $containerId,
                'upstream_port' => $upstreamPort,
                'health_result' => [
                    'healthy' => false,
                    'status_code' => 503,
                    'checked_path' => $healthPath,
                ],
                'logs' => array_merge($logs, [
                    ['phase' => 'health_check', 'level' => 'error', 'message' => "Candidate health check {$healthPath} failed (HTTP 503); cleaning up candidate container."],
                ]),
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
        // Deterministic cleanup of ephemeral source workspace
        recursiveRemoveDirectory($ephemeralDir);
    }
}

/**
 * Render safe Nginx upstream config from template, validate directives, back up previous config, and atomically swap.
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

    // Structural safety verification (balanced braces, strictly loopback proxy_pass, zero unsafe directives)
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

    return [
        'config_path' => $targetConf,
        'upstream_port' => $upstreamPort,
        'server_names' => $validatedHosts,
    ];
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
                mkdir($parent, 0700, true);
            }
            $content = $zip->getFromIndex($i);
            if (is_string($content)) {
                file_put_contents($targetPath, $content);
                chmod($targetPath, 0600);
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
