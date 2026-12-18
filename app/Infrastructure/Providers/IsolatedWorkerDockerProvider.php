<?php

declare(strict_types=1);

namespace App\Infrastructure\Providers;

use App\Models\Deployment;
use App\Models\Project;
use App\Models\Release;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;

class IsolatedWorkerDockerProvider implements DeploymentProviderInterface
{
    public function name(): string
    {
        return 'isolated_worker';
    }

    public function deployCandidate(Deployment $deployment, int $versionNumber, array $runtimeEnv): DeploymentResult
    {
        $artifact = $deployment->artifact;
        if (! $artifact) {
            throw new RuntimeException('Deployment has no immutable artifact attached.');
        }

        $localArtifactPath = $this->materializeArtifactForWorker($artifact->storage_disk, $artifact->storage_key);
        $plan = $deployment->build_plan ?? [];

        try {
            $response = $this->invokeRestrictedWorker([
                'operation' => 'deploy_candidate',
                'project_id' => $deployment->project_id,
                'deployment_id' => $deployment->id,
                'version_number' => $versionNumber,
                'framework' => (string) ($plan['framework'] ?? 'html-static'),
                'root_dir' => (string) ($plan['root_dir'] ?? '.'),
                'port' => (int) ($plan['port'] ?? 8080),
                'health_path' => (string) ($plan['health_path'] ?? '/'),
                'ram_limit_mb' => (int) ($deployment->project?->ram_limit_mb ?? 512),
                'artifact_path' => $localArtifactPath,
                'work_dir' => (string) config('deploypilot.worker.work_dir', storage_path('app/worker-sandbox')),
                'simulate_build_failure' => ! empty($plan['simulate_build_failure']) || ($runtimeEnv['DP_SIMULATE_FAIL_STAGE'] ?? '') === 'build',
                'simulate_health_failure' => ! empty($plan['simulate_health_failure']) || ($runtimeEnv['DP_SIMULATE_FAIL_STAGE'] ?? '') === 'health',
            ]);

            $res = (array) ($response['result'] ?? []);

            return new DeploymentResult(
                succeeded: (bool) ($res['succeeded'] ?? false),
                imageReference: (string) ($res['image_reference'] ?? ''),
                imageDigest: (string) ($res['image_digest'] ?? ''),
                containerIdentifier: isset($res['container_identifier']) ? (string) $res['container_identifier'] : null,
                upstreamPort: isset($res['upstream_port']) ? (int) $res['upstream_port'] : null,
                healthResult: (array) ($res['health_result'] ?? []),
                logs: (array) ($res['logs'] ?? []),
                errorCode: isset($res['error_code']) ? (string) $res['error_code'] : null,
                errorMessage: isset($res['error_message']) ? (string) $res['error_message'] : null,
            );
        } finally {
            if ($artifact->storage_disk !== 'local' && is_file($localArtifactPath)) {
                @unlink($localArtifactPath);
            }
        }
    }

    public function activateReleaseRouting(Project $project, Release $newRelease, ?Release $previousRelease = null): void
    {
        $verifiedDomains = $project->domains()
            ->where('verification_status', 'verified')
            ->pluck('hostname')
            ->all();

        if ($verifiedDomains === []) {
            $verifiedDomains = [$project->subdomain];
        }

        $this->invokeRestrictedWorker([
            'operation' => 'activate_routing',
            'project_id' => $project->id,
            'version_number' => $newRelease->version_number,
            'image_digest' => $newRelease->image_digest,
            'upstream_port' => $newRelease->upstream_port ?? 34001,
            'server_names' => $verifiedDomains,
            'nginx_sites_dir' => (string) config('deploypilot.worker.nginx_sites_dir', storage_path('app/gateway-configs')),
        ]);
    }

    public function controlRuntime(Project $project, Release $release, string $action): void
    {
        $this->invokeRestrictedWorker([
            'operation' => 'control_runtime',
            'project_id' => $project->id,
            'container_identifier' => $release->container_identifier,
            'action' => $action,
        ]);
    }

    public function destroyProjectResources(Project $project): array
    {
        $resp = $this->invokeRestrictedWorker([
            'operation' => 'destroy_project',
            'real_docker' => false,
            'project_id' => $project->id,
            'nginx_sites_dir' => (string) config('deploypilot.worker.nginx_sites_dir', storage_path('app/gateway-configs')),
        ]);

        return (array) ($resp['result'] ?? []);
    }

    /**
     * Invoke deployment-worker/worker.php as a separate restricted child process using array argv (no shell!) and HMAC-signed payload.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function invokeRestrictedWorker(array $payload): array
    {
        $secret = (string) config('deploypilot.worker.shared_hmac_secret', 'worker_hmac_local_dev_placeholder');
        $payloadJson = json_encode($payload, JSON_THROW_ON_ERROR);
        $envelope = json_encode([
            'payload_json' => $payloadJson,
            'signature' => hash_hmac('sha256', $payloadJson, $secret),
        ], JSON_THROW_ON_ERROR);

        $workerScript = base_path('deployment-worker/worker.php');
        $process = new Process(
            [PHP_BINARY, $workerScript],
            base_path(),
            ['DEPLOYPILOT_WORKER_HMAC_SECRET' => $secret],
            $envelope,
            30.0
        );

        $process->run();
        $stdout = trim($process->getOutput());
        $decoded = $stdout !== '' ? json_decode($stdout, true) : null;

        if (! $process->isSuccessful() || ! is_array($decoded) || empty($decoded['ok'])) {
            $msg = is_array($decoded) && isset($decoded['message'])
                ? (string) $decoded['message']
                : ('Worker process failed: '.$process->getErrorOutput());
            throw new RuntimeException($msg);
        }

        return $decoded;
    }

    private function materializeArtifactForWorker(string $diskName, string $key): string
    {
        if ($diskName === 'local') {
            return Storage::disk('local')->path($key);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'dp_wrk_art_');
        file_put_contents($tmp, Storage::disk($diskName)->get($key));

        return $tmp;
    }
}
