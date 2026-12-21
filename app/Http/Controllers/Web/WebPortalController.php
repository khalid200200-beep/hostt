<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domain\Security\SecretRedactor;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BackupRecord;
use App\Models\Plan;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

class WebPortalController extends Controller
{
    public function __construct(
        private readonly SecretRedactor $redactor
    ) {}

    public function landing(): Response
    {
        return Inertia::render('Landing', [
            'plans' => Plan::query()->where('is_active', true)->orderBy('price_monthly_sar')->get(),
            'frameworks' => config('deploypilot.frameworks', []),
        ]);
    }

    public function docs(): Response
    {
        return Inertia::render('DocsContract', [
            'manifestSchemaJson' => (string) file_get_contents(base_path('contracts/manifest.schema.json')),
            'openapiPreview' => (string) file_get_contents(base_path('contracts/openapi.yaml')),
        ]);
    }

    public function rawOpenApi(): HttpResponse
    {
        return response(
            (string) file_get_contents(base_path('contracts/openapi.yaml')),
            200,
            ['Content-Type' => 'application/yaml; charset=utf-8']
        );
    }

    public function rawManifestSchema(): HttpResponse
    {
        return response(
            (string) file_get_contents(base_path('contracts/manifest.schema.json')),
            200,
            ['Content-Type' => 'application/schema+json; charset=utf-8']
        );
    }

    public function dashboard(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $tenant = $user->resolveActiveTenant();

        $projects = $tenant
            ? $tenant->projects()->with(['currentRelease', 'domains', 'services'])->latest()->get()
            : [];

        return Inertia::render('Dashboard', [
            'projects' => $projects,
            'plans' => Plan::query()->where('is_active', true)->orderBy('price_monthly_sar')->get(),
            'invoices' => $tenant ? $tenant->invoices()->latest()->limit(10)->get() : [],
        ]);
    }

    public function createProject(): Response
    {
        return Inertia::render('ProjectCreate', [
            'plans' => Plan::query()->where('is_active', true)->orderBy('price_monthly_sar')->get(),
            'frameworks' => config('deploypilot.frameworks', []),
        ]);
    }

    public function showProject(Request $request, Project $project): Response
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->belongsToTenant($project->tenant_id)) {
            abort(403, 'Unauthorized workspace access.');
        }

        $tenant = $project->tenant;
        $auditLogs = AuditLog::query()
            ->where('project_id', $project->id)
            ->orderByDesc('id')
            ->limit(25)
            ->get()
            ->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'action' => $log->action,
                'actor_type' => $log->actor_type,
                'target_type' => $log->target_type,
                'metadata' => $this->redactor->redactArray((array) ($log->metadata ?? [])),
                'created_at' => $log->created_at?->toIso8601String(),
            ]);

        return Inertia::render('ProjectShow', [
            'project' => $project->load(['currentRelease', 'domains', 'databaseResources', 'services', 'persistentVolumes']),
            'environmentVariables' => $project->environmentVariables()
                ->orderBy('key')
                ->get(['id', 'project_id', 'key', 'value_fingerprint', 'is_secret', 'updated_at']),
            'agentSessions' => $project->agentSessions()
                ->with('accessTokens:id,agent_session_id,token_prefix,scopes,expires_at,last_used_at,revoked_at')
                ->latest()
                ->limit(15)
                ->get(),
            'analyses' => $project->analyses()->latest()->limit(10)->get(),
            'deployments' => $project->deployments()->with(['release', 'previousRelease'])->latest()->limit(15)->get(),
            'releases' => $project->releases()->orderByDesc('version_number')->limit(20)->get(),
            'backups' => BackupRecord::query()->where('project_id', $project->id)->latest()->limit(15)->get(),
            'metrics' => $project->resourceMetrics()->orderByDesc('id')->limit(30)->get(),
            'securityAuditLogs' => $auditLogs,
            'plans' => Plan::query()->where('is_active', true)->orderBy('price_monthly_sar')->get(),
            'invoices' => $tenant->invoices()->latest()->limit(10)->get(),
            'initialTab' => (string) $request->query('tab', 'overview'),
            'initialSessionId' => $request->query('session'),
        ]);
    }

    public function adminConsole(): Response
    {
        return Inertia::render('AdminConsole');
    }

    public function terms(): Response
    {
        return Inertia::render('Terms');
    }

    public function privacy(): Response
    {
        return Inertia::render('Privacy');
    }
}
