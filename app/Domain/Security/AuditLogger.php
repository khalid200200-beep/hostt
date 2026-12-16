<?php

declare(strict_types=1);

namespace App\Domain\Security;

use App\Models\AuditLog;
use Illuminate\Http\Request;

class AuditLogger
{
    public function __construct(
        private readonly SecretRedactor $redactor
    ) {}

    /**
     * Record an immutable, secret-redacted audit entry.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function record(
        string $action,
        string $targetType,
        ?string $targetId = null,
        ?string $tenantId = null,
        ?string $projectId = null,
        string $actorType = 'system',
        ?string $actorId = null,
        array $metadata = [],
        ?Request $request = null,
    ): AuditLog {
        $req = $request ?? (app()->bound('request') ? request() : null);

        return AuditLog::query()->create([
            'tenant_id' => $tenantId,
            'project_id' => $projectId,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'ip_address' => $req?->ip(),
            'request_id' => $req?->attributes->get('request_id'),
            'metadata' => $this->redactor->redactArray($metadata),
            'created_at' => now(),
        ]);
    }
}
