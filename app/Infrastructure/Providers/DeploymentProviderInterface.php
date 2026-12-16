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
     * Build, scan, start candidate container isolated from current live release, and run health check.
     *
     * @param  array<string, string>  $runtimeEnv
     */
    public function deployCandidate(Deployment $deployment, int $versionNumber, array $runtimeEnv): DeploymentResult;

    /**
     * Switch reverse-proxy routing atomically to the verified healthy release.
     */
    public function activateReleaseRouting(Project $project, Release $newRelease, ?Release $previousRelease = null): void;

    /**
     * Stop or restart a currently live release within rate/policy bounds.
     */
    public function controlRuntime(Project $project, Release $release, string $action): void;
}
