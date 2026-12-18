<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Deployments\ServerTelemetryService;
use App\Domain\Identity\AuthContext;
use App\Domain\Projects\PersistentStorageService;
use App\Domain\Projects\ProjectService;
use App\Domain\Security\ApiProblemException;
use App\Domain\Security\SecretRedactor;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Project;
use App\Policies\ProjectAccessGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProjectApiController extends Controller
{
    public function __construct(
        private readonly ProjectAccessGuard $guard,
        private readonly ProjectService $projectService,
        private readonly PersistentStorageService $storageService,
        private readonly ServerTelemetryService $telemetryService,
        private readonly SecretRedactor $redactor,
    ) {}

    public function index(Request $request, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertAuthenticated($ctx);

        if ($ctx->isAgent()) {
            $token = $ctx->agentToken();
            $projects = Project::query()
                ->where('id', $token?->project_id)
                ->where('tenant_id', $token?->tenant_id)
                ->with(['currentRelease', 'domains', 'services'])
                ->get();
        } else {
            $tenant = $ctx->tenant();
            if (! $tenant) {
                throw new ApiProblemException(403, 'NO_ACTIVE_WORKSPACE', 'No active workspace found.');
            }
            $this->guard->assertHumanTenantRole($ctx, $tenant, ['owner', 'admin', 'developer', 'billing', 'viewer']);
            $projects = $tenant->projects()->with(['currentRelease', 'domains', 'services'])->latest()->get();
        }

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $projects,
        ]);
    }

    public function store(Request $request, AuthContext $ctx): JsonResponse
    {
        $tenant = $ctx->tenant();
        if (! $tenant) {
            throw new ApiProblemException(403, 'NO_ACTIVE_WORKSPACE', 'No active workspace found.');
        }

        $this->guard->assertHumanTenantRole($ctx, $tenant, ['owner', 'admin', 'developer']);

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'subdomain_prefix' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^[a-zA-Z0-9\-]+$/'],
            'framework' => ['sometimes', 'nullable', 'string', 'max:48'],
            'deploy_method' => ['sometimes', 'string', 'in:agent,zip'],
            'ram_limit_mb' => ['sometimes', 'integer', 'min:128', 'max:4096'],
            'cpu_limit_millicores' => ['sometimes', 'integer', 'min:100', 'max:4000'],
            'storage_limit_mb' => ['sometimes', 'integer', 'min:256', 'max:40960'],
        ]);

        $project = $this->projectService->createProject($tenant, $ctx, $validated);

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $project,
        ], 201);
    }

    public function show(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess(
            ctx: $ctx,
            project: $project,
            humanRoles: ['owner', 'admin', 'developer', 'billing', 'viewer'],
            allowedAgentScope: 'project:read'
        );

        $project->load([
            'currentRelease',
            'domains',
            'databaseResources',
            'services',
            'persistentVolumes',
            'environmentVariables:id,project_id,key,value_fingerprint,is_secret,updated_at',
        ]);

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $project,
        ]);
    }

    public function update(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer'], null);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:100'],
            'ram_limit_mb' => ['sometimes', 'integer', 'min:128', 'max:4096'],
            'cpu_limit_millicores' => ['sometimes', 'integer', 'min:100', 'max:4000'],
            'auto_rollback_enabled' => ['sometimes', 'boolean'],
        ]);

        $updated = $this->projectService->updateProjectSettings($project, $ctx, $validated);

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $updated,
        ]);
    }

    public function destroy(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        // Strictly human owner/admin only (never agent tokens)
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin'], null);

        $teardown = $this->projectService->destroyProject($project, $ctx);

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $teardown,
        ]);
    }

    public function services(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer', 'viewer'], 'project:read');

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'app_services' => $project->services()->orderBy('name')->get(),
                'data_services' => $project->databaseResources()->orderBy('name')->get(),
            ],
        ]);
    }

    public function volumes(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer', 'viewer'], 'project:read');

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $project->persistentVolumes()->orderBy('name')->get(),
        ]);
    }

    public function storeVolume(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer'], 'services:write');

        $validated = $request->validate([
            'name' => ['required', 'string', 'regex:/^[a-z][a-z0-9_\-]{1,31}$/'],
            'mount_path' => ['required', 'string', 'max:160'],
            'size_quota_mb' => ['sometimes', 'integer', 'min:64', 'max:20480'],
            'service_name' => ['sometimes', 'string', 'max:64'],
        ]);

        $volume = $this->storageService->createVolume(
            project: $project,
            name: $validated['name'],
            mountPath: $validated['mount_path'],
            sizeQuotaMb: (int) ($validated['size_quota_mb'] ?? 256),
            ctx: $ctx,
            serviceName: (string) ($validated['service_name'] ?? 'app'),
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $volume,
        ], 201);
    }

    public function metrics(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer', 'viewer'], 'project:read');

        if ($request->boolean('refresh')) {
            $this->telemetryService->collectProjectMetrics($project);
        }

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'quotas' => [
                    'ram_limit_mb' => $project->ram_limit_mb,
                    'cpu_limit_millicores' => $project->cpu_limit_millicores,
                    'storage_limit_mb' => $project->storage_limit_mb,
                ],
                'metrics' => $project->resourceMetrics()->orderByDesc('id')->limit(40)->get(),
            ],
        ]);
    }

    public function security(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer', 'viewer'], null);

        $latestAnalysis = $project->analyses()
            ->whereIn('status', ['ready', 'needs_configuration'])
            ->orderByDesc('completed_at')
            ->orderByDesc('created_at')
            ->first() ?? $project->analyses()->latest()->first();
        $auditTrail = AuditLog::query()
            ->where('project_id', $project->id)
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'action' => $log->action,
                'actor_type' => $log->actor_type,
                'target_type' => $log->target_type,
                'metadata' => $this->redactor->redactArray((array) ($log->metadata ?? [])),
                'created_at' => $log->created_at?->toIso8601String(),
            ]);

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'isolation_profile' => [
                    'non_root_enforced' => true,
                    'cap_drop' => ['ALL'],
                    'no_new_privileges' => true,
                    'isolated_network' => $project->dockerNetworkName(),
                    'docker_socket_mounted' => false,
                ],
                'vulnerability_findings' => $latestAnalysis?->vulnerability_findings ?? [],
                'active_agent_tokens_count' => $project->accessTokens()
                    ->whereNull('revoked_at')
                    ->where('expires_at', '>', now())
                    ->count(),
                'audit_logs' => $auditTrail,
            ],
        ]);
    }

    public function restart(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer'], null);
        $updated = $this->projectService->controlProjectRuntime($project, $ctx, 'restart');

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $updated,
        ]);
    }

    public function stop(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer'], null);
        $updated = $this->projectService->controlProjectRuntime($project, $ctx, 'stop');

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $updated,
        ]);
    }

    public function start(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer'], null);
        $updated = $this->projectService->controlProjectRuntime($project, $ctx, 'start');

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $updated,
        ]);
    }
}
