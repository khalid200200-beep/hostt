<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Project;
use App\Models\User;

class ProjectPolicy
{
    public function view(User $user, Project $project): bool
    {
        return $user->status === 'active'
            && ! $project->tenant?->isSuspended()
            && in_array($user->roleInTenant($project->tenant_id), ['owner', 'admin', 'developer', 'billing', 'viewer'], true);
    }

    public function deploy(User $user, Project $project): bool
    {
        return $user->status === 'active'
            && $project->status !== 'suspended'
            && ! $project->tenant?->isSuspended()
            && in_array($user->roleInTenant($project->tenant_id), ['owner', 'admin', 'developer'], true);
    }

    public function manageSecrets(User $user, Project $project): bool
    {
        return $user->status === 'active'
            && ! $project->tenant?->isSuspended()
            && in_array($user->roleInTenant($project->tenant_id), ['owner', 'admin', 'developer'], true);
    }

    public function manageDomainsAndDatabases(User $user, Project $project): bool
    {
        return $user->status === 'active'
            && ! $project->tenant?->isSuspended()
            && in_array($user->roleInTenant($project->tenant_id), ['owner', 'admin'], true);
    }
}
