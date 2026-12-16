<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Identity\AuthContext;
use App\Domain\Security\ApiProblemException;
use App\Domain\Security\AuditLogger;
use App\Http\Controllers\Controller;
use App\Models\EnvironmentVariable;
use App\Models\Project;
use App\Policies\ProjectAccessGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EnvironmentApiController extends Controller
{
    public function __construct(
        private readonly ProjectAccessGuard $guard,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        // Agent tokens are strictly forbidden from listing or reading environment secrets!
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer'], null);

        $vars = $project->environmentVariables()
            ->orderBy('key')
            ->get(['id', 'project_id', 'key', 'value_fingerprint', 'is_secret', 'updated_at']);

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $vars,
        ]);
    }

    public function upsert(Request $request, Project $project, string $key, AuthContext $ctx): JsonResponse
    {
        // Agent tokens are strictly forbidden from writing secrets!
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer'], null);

        if (! preg_match('/^[A-Z][A-Z0-9_]{1,63}$/', $key)) {
            throw new ApiProblemException(422, 'INVALID_ENV_KEY', 'Environment variable key must match ^[A-Z][A-Z0-9_]{1,63}$.');
        }

        $validated = $request->validate([
            'value' => ['required', 'string', 'max:16384'],
            'is_secret' => ['sometimes', 'boolean'],
        ]);

        $rawValue = (string) $validated['value'];
        $fingerprint = EnvironmentVariable::computeFingerprint($rawValue);

        $envVar = EnvironmentVariable::query()->updateOrCreate(
            [
                'project_id' => $project->id,
                'key' => $key,
            ],
            [
                'tenant_id' => $project->tenant_id,
                'encrypted_value' => EnvironmentVariable::encryptSecret($rawValue),
                'value_fingerprint' => $fingerprint,
                'is_secret' => (bool) ($validated['is_secret'] ?? true),
                'updated_by_user_id' => $ctx->user()?->id,
            ]
        );

        $this->auditLogger->record(
            action: 'environment.upserted',
            targetType: 'environment_variable',
            targetId: $envVar->id,
            tenantId: $project->tenant_id,
            projectId: $project->id,
            actorType: $ctx->actorType(),
            actorId: $ctx->actorId(),
            metadata: ['key' => $key, 'fingerprint' => $fingerprint]
        );

        // NEVER echo $rawValue back in JSON response!
        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'id' => $envVar->id,
                'project_id' => $envVar->project_id,
                'key' => $envVar->key,
                'value_fingerprint' => $envVar->value_fingerprint,
                'is_secret' => $envVar->is_secret,
                'updated_at' => $envVar->updated_at?->toIso8601String(),
            ],
        ]);
    }

    public function destroy(Request $request, Project $project, string $key, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer'], null);

        $deleted = EnvironmentVariable::query()
            ->where('project_id', $project->id)
            ->where('key', $key)
            ->delete();

        if (! $deleted) {
            throw new ApiProblemException(404, 'ENV_KEY_NOT_FOUND', "Environment variable '{$key}' not found.");
        }

        $this->auditLogger->record(
            action: 'environment.deleted',
            targetType: 'environment_variable',
            targetId: $key,
            tenantId: $project->tenant_id,
            projectId: $project->id,
            actorType: $ctx->actorType(),
            actorId: $ctx->actorId(),
            metadata: ['key' => $key]
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => ['deleted' => true, 'key' => $key],
        ]);
    }
}
