<?php

declare(strict_types=1);

namespace App\Infrastructure\Providers;

use App\Models\Deployment;
use App\Models\Project;
use App\Models\Release;
use RuntimeException;

class RealDockerDeploymentProvider implements DeploymentProviderInterface
{
    public function __construct(
        private readonly WorkerRpcClient $workerClient
    ) {}

    public function name(): string
    {
        return 'real_docker';
    }

    public function deployCandidate(Deployment $deployment, int $versionNumber, array $runtimeEnv): DeploymentResult
    {
        $project = $deployment->project()->with('persistentVolumes')->firstOrFail();
        $plan = $deployment->build_plan ?? [];

        $isRollback = $deployment->triggered_by_type === 'rollback' && $deployment->target_rollback_release_id !== null;
        $reuseImageRef = null;
        $reuseImageDigest = null;

        if ($isRollback) {
            $targetRelease = Release::query()->find($deployment->target_rollback_release_id);
            if ($targetRelease && ! str_contains($targetRelease->image_reference, 'registry.deploypilot.local')) {
                $reuseImageRef = $targetRelease->image_reference;
                $reuseImageDigest = $targetRelease->image_digest;
            }
        }

        $localArtifactPath = null;
        $artifact = $deployment->artifact;
        if ($reuseImageRef === null) {
            if (! $artifact) {
                throw new RuntimeException('Deployment has no immutable artifact attached.');
            }
            $localArtifactPath = $this->workerClient->materializeArtifactPath($artifact->storage_disk, $artifact->storage_key);
        }

        $volumesPayload = $project->persistentVolumes->map(fn ($v) => [
            'service_name' => $v->service_name,
            'docker_volume_name' => $v->docker_volume_name,
            'mount_path' => $v->mount_path,
        ])->values()->all();

        $buildTimeout = (int) config('deploypilot.worker.build_timeout_seconds', 300);
        $healthTimeout = (int) config('deploypilot.worker.health_timeout_seconds', 45);

        try {
            $response = $this->workerClient->invoke([
                'operation' => 'deploy_candidate',
                'real_docker' => true,
                'project_id' => $deployment->project_id,
                'deployment_id' => $deployment->id,
                'version_number' => $versionNumber,
                'framework' => (string) ($plan['framework'] ?? 'html-static'),
                'root_dir' => (string) ($plan['root_dir'] ?? '.'),
                'port' => (int) ($plan['port'] ?? 8080),
                'health_path' => (string) ($plan['health_path'] ?? '/'),
                'start_profile' => (string) ($plan['start_profile'] ?? 'default'),
                'components' => (array) ($plan['components'] ?? []),
                'ram_limit_mb' => (int) ($project->ram_limit_mb ?: 512),
                'cpu_millicores' => (int) ($project->cpu_limit_millicores ?: 1000),
                'runtime_env' => $runtimeEnv,
                'persistent_volumes' => $volumesPayload,
                'artifact_path' => $localArtifactPath,
                'reuse_image_reference' => $reuseImageRef,
                'reuse_image_digest' => $reuseImageDigest,
                'work_dir' => (string) config('deploypilot.worker.work_dir', storage_path('app/worker-sandbox')),
                'build_timeout_seconds' => $buildTimeout,
                'health_timeout_seconds' => $healthTimeout,
                'simulate_build_failure' => ! empty($plan['simulate_build_failure']) || ($runtimeEnv['DP_SIMULATE_FAIL_STAGE'] ?? '') === 'build',
                'simulate_health_failure' => ! empty($plan['simulate_health_failure']) || ($runtimeEnv['DP_SIMULATE_FAIL_STAGE'] ?? '') === 'health',
            ], (float) ($buildTimeout + $healthTimeout + 45));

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
                serviceTopology: (array) ($res['service_topology'] ?? []),
                networkIdentifier: isset($res['network_identifier']) ? (string) $res['network_identifier'] : null,
            );
        } finally {
            if ($artifact && $artifact->storage_disk !== 'local' && $localArtifactPath && is_file($localArtifactPath)) {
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

        $retireContainers = [];
        if ($previousRelease !== null && $previousRelease->id !== $newRelease->id) {
            if ($previousRelease->container_identifier) {
                $retireContainers[] = $previousRelease->container_identifier;
            }
            $prevDep = $previousRelease->deployment;
            foreach ((array) ($prevDep?->service_topology ?? []) as $svc) {
                if (! empty($svc['container_identifier'])) {
                    $retireContainers[] = (string) $svc['container_identifier'];
                }
            }
        }

        $this->workerClient->invoke([
            'operation' => 'activate_routing',
            'real_docker' => true,
            'project_id' => $project->id,
            'version_number' => $newRelease->version_number,
            'image_digest' => $newRelease->image_digest,
            'upstream_port' => $newRelease->upstream_port ?? 34001,
            'server_names' => $verifiedDomains,
            'active_container' => $newRelease->container_identifier,
            'retire_containers' => array_values(array_unique($retireContainers)),
            'nginx_sites_dir' => (string) config('deploypilot.worker.nginx_sites_dir', storage_path('app/gateway-configs')),
        ], 45.0);
    }

    public function controlRuntime(Project $project, Release $release, string $action): void
    {
        $containers = [];
        if ($release->container_identifier) {
            $containers[] = $release->container_identifier;
        }
        foreach ((array) ($release->deployment?->service_topology ?? []) as $svc) {
            if (! empty($svc['container_identifier'])) {
                $containers[] = (string) $svc['container_identifier'];
            }
        }

        $this->workerClient->invoke([
            'operation' => 'control_runtime',
            'real_docker' => true,
            'project_id' => $project->id,
            'containers' => array_values(array_unique($containers)),
            'action' => $action,
        ], 45.0);
    }

    public function destroyProjectResources(Project $project): array
    {
        $resp = $this->workerClient->invoke([
            'operation' => 'destroy_project',
            'real_docker' => true,
            'project_id' => $project->id,
            'nginx_sites_dir' => (string) config('deploypilot.worker.nginx_sites_dir', storage_path('app/gateway-configs')),
        ], 60.0);

        return (array) ($resp['result'] ?? []);
    }
}
