<?php

declare(strict_types=1);

namespace App\Infrastructure\Providers;

use App\Models\Deployment;
use App\Models\Project;
use App\Models\Release;

interface DeploymentProviderInterface
{
    public function name(): string;

    /**
     * Build, scan, start candidate container(s) isolated from current live release, and run health check.
     *
     * @param  array<string, string>  $runtimeEnv
     */
    public function deployCandidate(Deployment $deployment, int $versionNumber, array $runtimeEnv): DeploymentResult;

    /**
     * Switch reverse-proxy routing atomically to the verified healthy release and retire superseded containers.
     */
    public function activateReleaseRouting(Project $project, Release $newRelease, ?Release $previousRelease = null): void;

    /**
     * Stop, start, or restart a currently live release within rate/policy bounds.
     */
    public function controlRuntime(Project $project, Release $release, string $action): void;

    /**
     * Safely destroy all containers, volumes, networks, images, and gateway files belonging to a project.
     *
     * @return array<string, mixed>
     */
    public function destroyProjectResources(Project $project): array;
}
