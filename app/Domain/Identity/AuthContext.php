<?php

declare(strict_types=1);

namespace App\Domain\Identity;

use App\Models\AccessToken;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;

class AuthContext
{
    public function __construct(
        private readonly ?User $user = null,
        private readonly ?Tenant $tenant = null,
        private readonly ?AccessToken $agentToken = null,
    ) {}

    public static function forUser(User $user, ?Tenant $tenant = null): self
    {
        $resolvedTenant = $tenant ?? $user->resolveActiveTenant();

        return new self($user, $resolvedTenant, null);
    }

    public static function forAgentToken(AccessToken $token): self
    {
        return new self(null, $token->tenant, $token);
    }

    public function isAuthenticated(): bool
    {
        return $this->user !== null || $this->agentToken !== null;
    }

    public function isAgent(): bool
    {
        return $this->agentToken !== null;
    }

    public function isUser(): bool
    {
        return $this->user !== null;
    }

    public function user(): ?User
    {
        return $this->user;
    }

    public function tenant(): ?Tenant
    {
        return $this->tenant;
    }

    public function agentToken(): ?AccessToken
    {
        return $this->agentToken;
    }

    public function actorType(): string
    {
        if ($this->agentToken !== null) {
            return 'agent_token';
        }
        if ($this->user?->isSuperAdmin()) {
            return 'admin';
        }

        return $this->user ? 'user' : 'system';
    }

    public function actorId(): string
    {
        if ($this->agentToken !== null) {
            return (string) $this->agentToken->id;
        }

        return (string) ($this->user?->id ?? 'system');
    }

    public function canAccessProject(Project $project, ?string $requiredAgentScope = null): bool
    {
        if ($this->tenant === null || $this->tenant->isSuspended()) {
            return false;
        }

        if ($this->agentToken !== null) {
            if (! $this->agentToken->isValid()) {
                return false;
            }
            if ($this->agentToken->tenant_id !== $project->tenant_id || $this->agentToken->project_id !== $project->id) {
                return false;
            }
            if ($requiredAgentScope === null) {
                return false; // Agent tokens never get implicit access to un-scoped operations!
            }

            return $this->agentToken->hasScope($requiredAgentScope);
        }

        if ($this->user !== null) {
            if ($this->user->status !== 'active') {
                return false;
            }

            return $this->user->belongsToTenant($project->tenant_id);
        }

        return false;
    }

    /**
     * Check if user has one of the required RBAC roles inside the given tenant.
     *
     * @param  array<int, string>  $allowedRoles
     */
    public function hasTenantRole(string $tenantId, array $allowedRoles): bool
    {
        if ($this->agentToken !== null || $this->user === null || $this->user->status !== 'active') {
            return false;
        }

        $role = $this->user->roleInTenant($tenantId);

        return $role !== null && in_array($role, $allowedRoles, true);
    }
}
