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
use App\Models\ResourceReservation;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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
                    throw new ApiProblemException(422, 'UNSUPPORTED_FRAMEWORK', "Framework '{$framework}' is not in the verified allowlist.");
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
            $projectCpu = min((int) ($input['cpu_limit_millicores'] ?? 1000), 2000);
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
                'cpu_limit_millicores' => $projectCpu,
                'storage_limit_mb' => $projectStorage,
                'auto_rollback_enabled' => true,
            ]);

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

    /**
     * @param  array<string, mixed>  $input
     */
    public function updateProjectSettings(Project $project, AuthContext $ctx, array $input): Project
    {
        $tenant = $project->tenant()->with('activeSubscription.plan')->first();
        $plan = $tenant?->activeSubscription?->plan;

        $updates = [];
        if (isset($input['name']) && trim((string) $input['name']) !== '') {
            $updates['name'] = trim((string) $input['name']);
        }
        if (isset($input['ram_limit_mb'])) {
            $maxRam = $plan ? $plan->max_ram_mb : 4096;
            if ((int) $input['ram_limit_mb'] > $maxRam) {
                throw new ApiProblemException(422, 'EXCEEDS_PLAN_RAM_LIMIT', "Requested RAM exceeds plan maximum ({$maxRam} MiB).");
            }
            $updates['ram_limit_mb'] = (int) $input['ram_limit_mb'];
        }
        if (isset($input['cpu_limit_millicores'])) {
            $updates['cpu_limit_millicores'] = min(2000, max(100, (int) $input['cpu_limit_millicores']));
        }
        if (isset($input['auto_rollback_enabled'])) {
            $updates['auto_rollback_enabled'] = (bool) $input['auto_rollback_enabled'];
        }

        if ($updates !== []) {
            $project->update($updates);
            $this->auditLogger->record(
                action: 'project.settings_updated',
                targetType: 'project',
                targetId: $project->id,
                tenantId: $project->tenant_id,
                projectId: $project->id,
                actorType: $ctx->actorType(),
                actorId: $ctx->actorId(),
                metadata: $updates
            );
        }

        return $project->fresh(['currentRelease', 'domains']);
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
            $project->services()->update(['status' => 'stopped']);
        } elseif ($action === 'start' || $action === 'restart') {
            $project->update(['status' => 'active']);
            $release->update(['routing_active' => true, 'status' => 'live']);
            $project->services()->update(['status' => 'live']);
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

    /**
     * Safely destroy a project and clean up all containers, DB containers, volumes, networks, images, artifacts, and reservations.
     *
     * @return array<string, mixed>
     */
    public function destroyProject(Project $project, AuthContext $ctx): array
    {
        $projectId = $project->id;
        $tenantId = $project->tenant_id;
        $projectName = $project->name;

        // 1. Destroy Docker containers, DB containers, volumes, networks, images, and Nginx gateway files
        $teardownStats = $this->deploymentProvider->destroyProjectResources($project);

        // 2. Delete stored artifacts, uploads, and encrypted backups for this project
        foreach ($project->artifacts()->get() as $artifact) {
            Storage::disk($artifact->storage_disk)->delete($artifact->storage_key);
        }
        foreach ($project->uploads()->whereNull('deleted_from_storage_at')->get() as $upload) {
            Storage::disk($upload->storage_disk)->delete($upload->storage_key);
        }

        // 3. Release reservations & delete DB row atomically, recording audit log
        DB::transaction(function () use ($project, $projectId, $tenantId, $projectName, $ctx, $teardownStats) {
            ResourceReservation::query()
                ->where('project_id', $projectId)
                ->update(['status' => 'released', 'released_at' => now()]);

            $project->delete();

            $this->auditLogger->record(
                action: 'project.deleted',
                targetType: 'project',
                targetId: $projectId,
                tenantId: $tenantId,
                projectId: null,
                actorType: $ctx->actorType(),
                actorId: $ctx->actorId(),
                metadata: array_merge(['name' => $projectName], $teardownStats)
            );
        });

        return array_merge(['deleted' => true, 'project_id' => $projectId], $teardownStats);
    }
}
