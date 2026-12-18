<?php

declare(strict_types=1);

namespace App\Infrastructure\Providers;

use App\Models\Deployment;
use App\Models\Project;
use App\Models\Release;

class MockDeploymentProvider implements DeploymentProviderInterface
{
    public function name(): string
    {
        return 'mock';
    }

    public function deployCandidate(Deployment $deployment, int $versionNumber, array $runtimeEnv): DeploymentResult
    {
        $plan = $deployment->build_plan ?? [];
        $framework = (string) ($plan['framework'] ?? 'html-static');
        $port = (int) ($plan['port'] ?? 8080);
        $healthPath = (string) ($plan['health_path'] ?? '/');
        $artifactSha = (string) ($deployment->artifact?->sha256_digest ?? hash('sha256', $deployment->id));

        // Deterministic Digest (never :latest)
        $digest = 'sha256:'.hash('sha256', "mock-image:{$deployment->project_id}:v{$versionNumber}:{$artifactSha}");
        $imageRef = "registry.deploypilot.local/{$deployment->project_id}@{$digest}";

        // Deterministic failure hooks for testing failed updates & health check failures
        if (! empty($plan['simulate_build_failure']) || ($runtimeEnv['DP_SIMULATE_FAIL_STAGE'] ?? '') === 'build') {
            return new DeploymentResult(
                succeeded: false,
                imageReference: $imageRef,
                imageDigest: $digest,
                logs: [
                    ['phase' => 'build', 'level' => 'info', 'message' => "Rendering approved template [{$framework}]"],
                    ['phase' => 'build', 'level' => 'error', 'message' => 'Build exited with non-zero status code (simulated failure).'],
                ],
                errorCode: 'BUILD_FAILED',
                errorMessage: 'Candidate image build failed before container startup.',
            );
        }

        if (! empty($plan['simulate_health_failure']) || ($runtimeEnv['DP_SIMULATE_FAIL_STAGE'] ?? '') === 'health') {
            return new DeploymentResult(
                succeeded: false,
                imageReference: $imageRef,
                imageDigest: $digest,
                containerIdentifier: 'mock-cand-'.substr($deployment->id, 0, 8),
                upstreamPort: 32000 + ($versionNumber % 1000),
                healthResult: [
                    'healthy' => false,
                    'status_code' => 502,
                    'checked_path' => $healthPath,
                    'latency_ms' => 142,
                ],
                logs: [
                    ['phase' => 'build', 'level' => 'info', 'message' => "Built digest-pinned image {$digest}"],
                    ['phase' => 'scan', 'level' => 'info', 'message' => 'Image metadata & non-root UID check passed.'],
                    ['phase' => 'start', 'level' => 'info', 'message' => "Started isolated candidate container on port {$port}"],
                    ['phase' => 'health_check', 'level' => 'error', 'message' => "Health probe GET {$healthPath} returned HTTP 502; aborting promotion."],
                ],
                errorCode: 'HEALTH_CHECK_FAILED',
                errorMessage: "Candidate container failed health check on {$healthPath}; previous live release kept active.",
            );
        }

        $upstreamPort = 31000 + ($versionNumber % 2000);

        return new DeploymentResult(
            succeeded: true,
            imageReference: $imageRef,
            imageDigest: $digest,
            containerIdentifier: 'mock-rel-'.substr($deployment->id, 0, 8).'-v'.$versionNumber,
            upstreamPort: $upstreamPort,
            healthResult: [
                'healthy' => true,
                'status_code' => 200,
                'checked_path' => $healthPath,
                'latency_ms' => 18,
                'provider_mode' => 'mock',
            ],
            logs: [
                ['phase' => 'build', 'level' => 'info', 'message' => "Rendered immutable template [{$framework}] and built {$digest}"],
                ['phase' => 'scan', 'level' => 'info', 'message' => 'Verified non-root user (65532), dropped capabilities, and read-only rootfs compatibility.'],
                ['phase' => 'start', 'level' => 'info', 'message' => "Started candidate container listening internally on {$port} -> loopback {$upstreamPort}"],
                ['phase' => 'health_check', 'level' => 'info', 'message' => "Health check GET {$healthPath} succeeded (HTTP 200 in 18ms)."],
            ],
        );
    }

    public function activateReleaseRouting(Project $project, Release $newRelease, ?Release $previousRelease = null): void
    {
        // Mock gateway swap (no external system changes)
    }

    public function controlRuntime(Project $project, Release $release, string $action): void
    {
        // Mock start/stop/restart runtime hook
    }

    public function destroyProjectResources(Project $project): array
    {
        return ['removed_containers' => 0, 'removed_volumes' => 0, 'removed_images' => 0, 'network_removed' => true];
    }
}
