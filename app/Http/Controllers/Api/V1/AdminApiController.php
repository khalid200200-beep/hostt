<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Deployments\DeploymentService;
use App\Domain\Identity\AuthContext;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\SecretRedactor;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Deployment;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Project;
use App\Models\Server;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminApiController extends Controller
{
    public function __construct(
        private readonly DeploymentService $deploymentService,
        private readonly AuditLogger $auditLogger,
        private readonly SecretRedactor $redactor,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $servers = Server::query()->orderBy('name')->get()->map(fn (Server $s) => array_merge(
            $s->toArray(),
            ['admission' => $s->checkAdmission()]
        ));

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

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'tenants' => Tenant::query()->with(['owner:id,name,email,status', 'activeSubscription.plan'])->withCount('projects')->latest()->limit(50)->get(),
                'projects' => Project::query()->with(['tenant:id,name,slug,status', 'currentRelease'])->latest()->limit(50)->get(),
                'plans' => Plan::query()->orderBy('price_monthly_sar')->get(),
                'payments' => Payment::query()->with('invoice:id,number,amount_sar,status,is_sandbox')->latest()->limit(30)->get(),
                'deployment_queue' => Deployment::query()->with('project:id,name,subdomain')->latest()->limit(30)->get(),
                'servers' => $servers,
                'templates' => config('deploypilot.frameworks', []),
                'audit_logs' => $auditLogs,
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

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => array_merge($server->fresh()->toArray(), ['admission' => $server->fresh()->checkAdmission()]),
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
