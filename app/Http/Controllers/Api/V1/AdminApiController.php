<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Deployments\DeploymentService;
use App\Domain\Deployments\ServerTelemetryService;
use App\Domain\Identity\AuthContext;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\SecretRedactor;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Deployment;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\Project;
use App\Models\Server;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

class AdminApiController extends Controller
{
    public function __construct(
        private readonly DeploymentService $deploymentService,
        private readonly ServerTelemetryService $telemetryService,
        private readonly AuditLogger $auditLogger,
        private readonly SecretRedactor $redactor,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $servers = Server::query()->orderBy('name')->get()->map(function (Server $s) {
            $synced = $this->telemetryService->syncHostTelemetry($s);

            return array_merge(
                $synced->toArray(),
                ['admission' => $synced->checkAdmission()]
            );
        });

        $auditLogs = AuditLog::query()
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'tenant_id' => $log->tenant_id,
                'project_id' => $log->project_id,
                'actor_type' => $log->actor_type,
                'actor_id' => $log->actor_id,
                'action' => $log->action,
                'target_type' => $log->target_type,
                'target_id' => $log->target_id,
                'request_id' => $log->request_id,
                'metadata' => $this->redactor->redactArray((array) ($log->metadata ?? [])),
                'created_at' => $log->created_at?->toIso8601String(),
            ]);

        $aiSettings = PlatformSetting::getValue('ai_config', [
            'provider' => config('deploypilot.ai.provider', 'mock'),
            'base_url' => config('deploypilot.ai.deepseek_base_url', 'https://api.deepseek.com/v1'),
            'model' => config('deploypilot.ai.deepseek_model', 'deepseek-chat'),
        ]);
        // Never expose encrypted_api_key in overview!
        $hasCustomKey = ! empty($aiSettings['encrypted_api_key']);
        unset($aiSettings['encrypted_api_key']);
        $aiSettings['has_api_key'] = $hasCustomKey;

        $securitySettings = PlatformSetting::getValue('security_policy', [
            'registration_mode' => 'public',
        ]);

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'tenants' => Tenant::query()->with(['owner:id,name,email,status', 'activeSubscription.plan'])->withCount('projects')->latest()->limit(50)->get(),
                'projects' => Project::query()->with(['tenant:id,name,slug,status', 'currentRelease'])->latest()->limit(50)->get(),
                'plans' => Plan::query()->orderBy('price_monthly_sar')->get(),
                'payments' => Payment::query()->with('invoice:id,number,amount_sar,status,is_sandbox')->latest()->limit(30)->get(),
                'deployment_queue' => Deployment::query()->with('project:id,name,subdomain')->latest()->limit(30)->get(),
                'servers' => $servers,
                'ai_settings' => $aiSettings,
                'security_settings' => $securitySettings,
                'templates' => config('deploypilot.frameworks', []),
                'audit_logs' => $auditLogs,
            ],
        ]);
    }

    public function updateAiSettings(Request $request, AuthContext $ctx): JsonResponse
    {
        $validated = $request->validate([
            'provider' => ['required', 'string', 'in:mock,deepseek,openai_compatible,disabled'],
            'base_url' => ['sometimes', 'nullable', 'url', 'max:255'],
            'model' => ['required', 'string', 'max:120'],
            'api_key' => ['sometimes', 'nullable', 'string', 'max:256'],
        ]);

        $existing = PlatformSetting::getValue('ai_config', []);
        $payload = [
            'provider' => $validated['provider'],
            'base_url' => $validated['base_url'] ?? ($existing['base_url'] ?? 'https://api.deepseek.com/v1'),
            'model' => $validated['model'],
            'encrypted_api_key' => $existing['encrypted_api_key'] ?? null,
        ];

        if (! empty($validated['api_key'])) {
            $payload['encrypted_api_key'] = Crypt::encryptString((string) $validated['api_key']);
        }

        PlatformSetting::putValue('ai_config', $payload, $ctx->user()?->id);

        $this->auditLogger->record(
            action: 'admin.ai_settings_updated',
            targetType: 'platform_setting',
            targetId: 'ai_config',
            actorType: 'admin',
            actorId: $ctx->actorId(),
            metadata: [
                'provider' => $payload['provider'],
                'model' => $payload['model'],
                'base_url' => $payload['base_url'],
            ]
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'provider' => $payload['provider'],
                'base_url' => $payload['base_url'],
                'model' => $payload['model'],
                'has_api_key' => ! empty($payload['encrypted_api_key']),
            ],
        ]);
    }

    public function updateSecuritySettings(Request $request, AuthContext $ctx): JsonResponse
    {
        $validated = $request->validate([
            'registration_mode' => ['required', 'string', 'in:public,operator_only'],
        ]);

        PlatformSetting::putValue('security_policy', $validated, $ctx->user()?->id);

        $this->auditLogger->record(
            action: 'admin.security_settings_updated',
            targetType: 'platform_setting',
            targetId: 'security_policy',
            actorType: 'admin',
            actorId: $ctx->actorId(),
            metadata: $validated
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $validated,
        ]);
    }

    public function registerServer(Request $request, AuthContext $ctx): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120', 'unique:servers,name'],
            'role' => ['required', 'string', 'in:isolated_worker,build_node,runtime_node'],
            'endpoint_url' => ['sometimes', 'nullable', 'url', 'max:255'],
            'total_vcpu' => ['required', 'integer', 'min:1', 'max:256'],
            'total_ram_mb' => ['required', 'integer', 'min:1024', 'max:524288'],
            'max_concurrent_builds' => ['sometimes', 'integer', 'min:1', 'max:16'],
        ]);

        $server = Server::query()->create([
            'name' => $validated['name'],
            'role' => $validated['role'],
            'endpoint_url' => $validated['endpoint_url'] ?? null,
            'total_vcpu' => $validated['total_vcpu'],
            'total_ram_mb' => $validated['total_ram_mb'],
            'mem_available_mb' => (int) ($validated['total_ram_mb'] * 0.8),
            'disk_free_gb' => 100,
            'load_average' => 0.1,
            'min_mem_available_mb' => 3072,
            'min_disk_free_gb' => 25,
            'max_load_threshold' => 4.50,
            'max_concurrent_builds' => (int) ($validated['max_concurrent_builds'] ?? 1),
            'accepting_builds' => true,
            'measured_at' => now(),
        ]);

        $this->auditLogger->record(
            action: 'admin.server_registered',
            targetType: 'server',
            targetId: $server->id,
            actorType: 'admin',
            actorId: $ctx->actorId(),
            metadata: ['name' => $server->name, 'role' => $server->role]
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $server,
        ], 201);
    }

    public function pruneBuildCache(Request $request, Server $server, AuthContext $ctx): JsonResponse
    {
        $result = $this->telemetryService->pruneTemporaryBuildArtifacts();
        $synced = $this->telemetryService->syncHostTelemetry($server, true);

        $this->auditLogger->record(
            action: 'admin.server_cache_pruned',
            targetType: 'server',
            targetId: $server->id,
            actorType: 'admin',
            actorId: $ctx->actorId(),
            metadata: $result
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'prune_result' => $result,
                'server' => $synced,
            ],
        ]);
    }

    public function toggleTenantSuspension(Request $request, Tenant $tenant, AuthContext $ctx): JsonResponse
    {
        $validated = $request->validate([
            'suspend' => ['required', 'boolean'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:190'],
        ]);

        $suspend = (bool) $validated['suspend'];
        $tenant->update([
            'status' => $suspend ? 'suspended' : 'active',
            'suspended_reason' => $suspend ? ($validated['reason'] ?? 'Suspended by platform administrator') : null,
        ]);

        $this->auditLogger->record(
            action: $suspend ? 'admin.tenant_suspended' : 'admin.tenant_unsuspended',
            targetType: 'tenant',
            targetId: $tenant->id,
            tenantId: $tenant->id,
            actorType: 'admin',
            actorId: $ctx->actorId(),
            metadata: ['reason' => $tenant->suspended_reason]
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $tenant->fresh(),
        ]);
    }

    public function stopProjectDeployments(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $activeDeployments = $project->deployments()
            ->whereNotIn('state', ['LIVE', 'FAILED', 'CANCELLED', 'SUSPENDED'])
            ->get();

        $cancelledIds = [];
        foreach ($activeDeployments as $dep) {
            $this->deploymentService->cancelDeployment($dep, $ctx);
            $cancelledIds[] = $dep->id;
        }

        if ($request->boolean('suspend_project')) {
            $project->update([
                'status' => 'suspended',
                'suspended_reason' => (string) $request->input('reason', 'Suspended by platform administrator'),
            ]);
        }

        $this->auditLogger->record(
            action: 'admin.project_deployments_stopped',
            targetType: 'project',
            targetId: $project->id,
            tenantId: $project->tenant_id,
            projectId: $project->id,
            actorType: 'admin',
            actorId: $ctx->actorId(),
            metadata: ['cancelled_count' => count($cancelledIds), 'suspended' => $project->status === 'suspended']
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'project' => $project->fresh(),
                'cancelled_deployment_ids' => $cancelledIds,
            ],
        ]);
    }

    public function updateServerThresholds(Request $request, Server $server, AuthContext $ctx): JsonResponse
    {
        $validated = $request->validate([
            'min_mem_available_mb' => ['required', 'integer', 'min:1024', 'max:65536'],
            'min_disk_free_gb' => ['required', 'integer', 'min:10', 'max:2000'],
            'max_load_threshold' => ['required', 'numeric', 'min:0.5', 'max:64'],
            'accepting_builds' => ['required', 'boolean'],
            'max_concurrent_builds' => ['sometimes', 'integer', 'min:1', 'max:16'],
            'use_live_host_telemetry' => ['sometimes', 'boolean'],
        ]);

        $server->update($validated);

        $this->auditLogger->record(
            action: 'admin.server_thresholds_updated',
            targetType: 'server',
            targetId: $server->id,
            actorType: 'admin',
            actorId: $ctx->actorId(),
            metadata: $validated
        );

        $fresh = $server->fresh();

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => array_merge($fresh->toArray(), ['admission' => $fresh->checkAdmission()]),
        ]);
    }

    public function updatePlan(Request $request, Plan $plan, AuthContext $ctx): JsonResponse
    {
        $validated = $request->validate([
            'price_monthly_sar' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'max_projects' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'max_ram_mb' => ['sometimes', 'integer', 'min:128', 'max:32768'],
            'max_storage_mb' => ['sometimes', 'integer', 'min:256', 'max:512000'],
            'max_databases' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $plan->update($validated);

        $this->auditLogger->record(
            action: 'admin.plan_updated',
            targetType: 'plan',
            targetId: $plan->id,
            actorType: 'admin',
            actorId: $ctx->actorId(),
            metadata: $validated
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $plan->fresh(),
        ]);
    }
}
