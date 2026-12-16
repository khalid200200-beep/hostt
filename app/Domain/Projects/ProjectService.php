<?php

declare(strict_types=1);

namespace App\Domain\Projects;

use App\Domain\Identity\AuthContext;
use App\Domain\Security\ApiProblemException;
use App\Domain\Security\AuditLogger;
use App\Infrastructure\Providers\DeploymentProviderInterface;
use App\Models\Domain;
use App\Models\Plan;
use App\Models\Project;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProjectService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly DeploymentProviderInterface $deploymentProvider,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function createProject(Tenant $tenant, AuthContext $ctx, array $input): Project
    {
        if ($tenant->isSuspended()) {
            throw new ApiProblemException(403, 'TENANT_SUSPENDED', 'Cannot create projects in a suspended workspace.');
        }

        return DB::transaction(function () use ($tenant, $ctx, $input) {
            // Lock tenant row to prevent race conditions bypassing max_projects quota
            Tenant::query()->where('id', $tenant->id)->lockForUpdate()->first();

            $subscription = $tenant->activeSubscription()->with('plan')->first();
            $plan = $subscription?->plan ?? Plan::query()->where('code', 'starter')->first();

            if (! $plan) {
                throw new ApiProblemException(422, 'NO_PLAN_AVAILABLE', 'No active or trial plan is configured.');
            }

            $existingCount = $tenant->projects()->count();
            if ($existingCount >= $plan->max_projects) {
                throw new ApiProblemException(
                    429,
                    'PLAN_PROJECT_QUOTA_EXCEEDED',
                    "Your current plan ({$plan->code}) allows at most {$plan->max_projects} project(s)."
                );
            }

            $framework = isset($input['framework']) && $input['framework'] !== '' && $input['framework'] !== 'auto'
                ? (string) $input['framework']
                : null;

            if ($framework !== null) {
                $frameworks = config('deploypilot.frameworks', []);
                if (! isset($frameworks[$framework])) {
                    throw new ApiProblemException(422, 'UNSUPPORTED_FRAMEWORK', "Framework '{$framework}' is not in the verified MVP allowlist.");
                }

                if (($frameworks[$framework]['requires_dynamic'] ?? false) && ! $plan->allows_dynamic_runtime) {
                    throw new ApiProblemException(
                        422,
                        'PLAN_DOES_NOT_SUPPORT_DYNAMIC_RUNTIME',
                        "Plan '{$plan->code}' supports static sites only. Upgrade to Starter or higher for dynamic frameworks."
                    );
                }
            }

            $name = trim((string) $input['name']);
            $baseSlug = Str::slug((string) ($input['subdomain_prefix'] ?? $name)) ?: 'app';
            $baseSlug = substr($baseSlug, 0, 40);
            $uniqueSlug = $baseSlug.'-'.strtolower(Str::random(5));
            $appsDomain = (string) config('deploypilot.apps_base_domain', 'apps.deploypilot.local');
            $subdomain = "{$uniqueSlug}.{$appsDomain}";

            $projectRam = min((int) ($input['ram_limit_mb'] ?? ($plan->allows_dynamic_runtime ? 512 : 256)), $plan->max_ram_mb);
            $projectStorage = min((int) ($input['storage_limit_mb'] ?? 1024), $plan->max_storage_mb);

            $deployMethod = (string) ($input['deploy_method'] ?? 'zip');

            $project = Project::query()->create([
                'tenant_id' => $tenant->id,
                'name' => $name,
                'slug' => $uniqueSlug,
                'subdomain' => $subdomain,
                'framework' => $framework,
                'detection_mode' => $framework === null ? 'auto' : 'manual',
                'deploy_method' => in_array($deployMethod, ['agent', 'zip'], true) ? $deployMethod : 'zip',
                'status' => 'draft',
                'ram_limit_mb' => $projectRam,
                'storage_limit_mb' => $projectStorage,
            ]);

            // Auto-provision verified platform HTTPS subdomain record
            Domain::query()->create([
                'tenant_id' => $tenant->id,
                'project_id' => $project->id,
                'hostname' => $subdomain,
                'type' => 'platform_subdomain',
                'verification_token' => 'platform_managed',
                'txt_record_name' => '_deploypilot-challenge.'.$subdomain,
                'verification_status' => 'verified',
                'ssl_status' => 'active',
                'verified_at' => now(),
                'ssl_issued_at' => now(),
            ]);

            $this->auditLogger->record(
                action: 'project.created',
                targetType: 'project',
                targetId: $project->id,
                tenantId: $tenant->id,
                projectId: $project->id,
                actorType: $ctx->actorType(),
                actorId: $ctx->actorId(),
                metadata: [
                    'name' => $project->name,
                    'subdomain' => $project->subdomain,
                    'deploy_method' => $project->deploy_method,
                    'framework' => $project->framework ?? 'auto',
                ]
            );

            return $project->load(['domains', 'currentRelease']);
        });
    }

    public function controlProjectRuntime(Project $project, AuthContext $ctx, string $action): Project
    {
        if (! in_array($action, ['restart', 'stop', 'start'], true)) {
            throw new ApiProblemException(422, 'INVALID_RUNTIME_ACTION', 'Unsupported runtime control action.');
        }

        if ($project->status === 'suspended') {
            throw new ApiProblemException(403, 'PROJECT_SUSPENDED', 'Suspended projects cannot be started or restarted.');
        }

        $release = $project->currentRelease;
        if (! $release) {
            throw new ApiProblemException(409, 'NO_ACTIVE_RELEASE', 'Project does not have a deployed release yet.');
        }

        $this->deploymentProvider->controlRuntime($project, $release, $action);

        if ($action === 'stop') {
            $project->update(['status' => 'stopped']);
            $release->update(['routing_active' => false, 'status' => 'stopped']);
        } elseif ($action === 'start' || $action === 'restart') {
            $project->update(['status' => 'active']);
            $release->update(['routing_active' => true, 'status' => 'live']);
        }

        $this->auditLogger->record(
            action: "project.{$action}",
            targetType: 'project',
            targetId: $project->id,
            tenantId: $project->tenant_id,
            projectId: $project->id,
            actorType: $ctx->actorType(),
            actorId: $ctx->actorId(),
            metadata: ['release_id' => $release->id]
        );

        return $project->fresh(['currentRelease', 'domains']);
    }
}
