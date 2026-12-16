<?php

declare(strict_types=1);

namespace App\Policies;

use App\Domain\Identity\AuthContext;
use App\Domain\Security\ApiProblemException;
use App\Models\Project;
use App\Models\Tenant;

class ProjectAccessGuard
{
    public function assertAuthenticated(AuthContext $ctx): void
    {
        if (! $ctx->isAuthenticated()) {
            throw new ApiProblemException(401, 'UNAUTHENTICATED', 'Valid authentication is required.');
        }

        $tenant = $ctx->tenant();
        if ($tenant !== null && $tenant->isSuspended()) {
            throw new ApiProblemException(403, 'TENANT_SUSPENDED', 'Workspace is suspended.');
        }

        if ($ctx->user() !== null && $ctx->user()->status !== 'active') {
            throw new ApiProblemException(403, 'ACCOUNT_SUSPENDED', 'User account is suspended.');
        }
    }

    /**
     * Require a human customer user (never an agent token) with one of the specified tenant roles.
     *
     * @param  array<int, string>  $roles
     */
    public function assertHumanTenantRole(AuthContext $ctx, Tenant $tenant, array $roles = ['owner', 'admin', 'developer']): void
    {
        $this->assertAuthenticated($ctx);

        if ($ctx->isAgent()) {
            throw new ApiProblemException(403, 'AGENT_FORBIDDEN', 'Agent tokens are not permitted to perform account or administrative actions.');
        }

        if ($tenant->isSuspended()) {
            throw new ApiProblemException(403, 'TENANT_SUSPENDED', 'Workspace is suspended.');
        }

        if (! $ctx->hasTenantRole($tenant->id, $roles)) {
            throw new ApiProblemException(403, 'FORBIDDEN_TENANT_ROLE', 'Insufficient permissions in this workspace.');
        }
    }

    /**
     * Authorize access to a specific project by either a human tenant member with required roles OR a project-scoped agent token.
     *
     * @param  array<int, string>  $humanRoles
     */
    public function assertProjectAccess(
        AuthContext $ctx,
        Project $project,
        array $humanRoles = ['owner', 'admin', 'developer', 'viewer'],
        ?string $allowedAgentScope = null,
    ): void {
        $this->assertAuthenticated($ctx);

        if ($project->status === 'suspended' && ! ($ctx->user()?->isSuperAdmin())) {
            throw new ApiProblemException(403, 'PROJECT_SUSPENDED', 'This project is currently suspended.');
        }

        if ($ctx->isAgent()) {
            if ($allowedAgentScope === null) {
                throw new ApiProblemException(403, 'INSUFFICIENT_TOKEN_SCOPE', 'Agent token is forbidden from accessing this endpoint.');
            }
            if (! $ctx->canAccessProject($project, $allowedAgentScope)) {
                throw new ApiProblemException(403, 'FORBIDDEN_PROJECT_OR_SCOPE', 'Agent token is restricted to its paired project and granted scopes.');
            }

            return;
        }

        if (! $ctx->hasTenantRole($project->tenant_id, $humanRoles)) {
            throw new ApiProblemException(403, 'FORBIDDEN_PROJECT_ACCESS', 'You do not have permission to access this project.');
        }
    }
}
