<?php

declare(strict_types=1);

namespace App\Domain\Deployments;

use App\Domain\Identity\AuthContext;
use App\Domain\Security\ApiProblemException;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\SecretRedactor;
use App\Infrastructure\AI\AIProviderInterface;
use App\Infrastructure\Providers\DeploymentProviderInterface;
use App\Infrastructure\Queue\ExecuteDeploymentJob;
use App\Models\Analysis;
use App\Models\Artifact;
use App\Models\BackupRecord;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\ProjectServiceModel;
use App\Models\Release;
use App\Models\ResourceReservation;
use App\Models\Server;
use Illuminate\Support\Facades\DB;

class DeploymentService
{
    private const ACTIVE_STATES = [
        'CREATED', 'UPLOADING', 'QUARANTINED', 'VALIDATING', 'ANALYZING',
        'READY', 'QUEUED', 'BUILDING', 'SCANNING', 'STARTING', 'HEALTH_CHECK', 'ROLLING_BACK',
    ];

    public function __construct(
        private readonly DeploymentStateMachine $stateMachine,
        private readonly AnalysisService $analysisService,
        private readonly DeploymentProviderInterface $provider,
        private readonly SecretRedactor $redactor,
        private readonly AuditLogger $auditLogger,
        private readonly ServerTelemetryService $telemetryService,
        private readonly AIProviderInterface $aiProvider,
    ) {}

    public function scheduleDeployment(
        Project $project,
        Artifact $artifact,
        ?Analysis $analysis,
        AuthContext $ctx,
        string $idempotencyKey,
        bool $approveDbMigrations = false,
    ): Deployment {
        if ($artifact->project_id !== $project->id || $artifact->tenant_id !== $project->tenant_id) {
            throw new ApiProblemException(403, 'ARTIFACT_PROJECT_MISMATCH', 'Artifact does not belong to this project.');
        }

        $existing = Deployment::query()
            ->where('project_id', $project->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            return $existing->load(['release', 'artifact']);
        }

        if ($analysis === null) {
            $analysis = Analysis::query()
                ->where('project_id', $project->id)
                ->where('artifact_id', $artifact->id)
                ->latest()
                ->first() ?? $this->analysisService->analyzeArtifact($project, $artifact, $ctx);
        } else {
            if ($analysis->project_id !== $project->id || $analysis->artifact_id !== $artifact->id) {
                throw new ApiProblemException(422, 'ANALYSIS_ARTIFACT_MISMATCH', 'Analysis does not match the specified artifact.');
            }
            $analysis = $this->analysisService->refreshConfigurationReadiness($analysis);
        }

        if ($analysis->status === 'needs_configuration') {
            throw new ApiProblemException(
                409,
                'DEPLOYMENT_NEEDS_CONFIGURATION',
                'Missing required environment variables. Configure them before starting deployment.',
                ['missing_env_keys' => $analysis->missing_env_keys]
            );
        }

        if ($analysis->status !== 'ready') {
            throw new ApiProblemException(409, 'ANALYSIS_NOT_READY', "Analysis is in '{$analysis->status}' state and cannot be deployed.");
        }

        $buildPlan = (array) ($analysis->build_plan ?? []);
        $requiresMigrationApproval = (bool) ($buildPlan['requires_migration_approval'] ?? false);

        if ($requiresMigrationApproval) {
            if (! $approveDbMigrations) {
                throw new ApiProblemException(
                    409,
                    'DB_MIGRATION_APPROVAL_REQUIRED',
                    'Database migrations were detected. Explicit migration approval (approve_db_migrations=true) is required.'
                );
            }

            if ($project->current_release_id !== null) {
                $hasRecentBackup = BackupRecord::query()
                    ->where('project_id', $project->id)
                    ->whereIn('status', ['completed', 'restored_test_ok'])
                    ->where('created_at', '>=', now()->subHours(24))
                    ->exists();

                if (! $hasRecentBackup) {
                    throw new ApiProblemException(
                        409,
                        'DB_BACKUP_REQUIRED_BEFORE_MIGRATION',
                        'Updating a live application with database migrations requires a verified backup within the last 24 hours.'
                    );
                }
            }
        }

        $deployment = DB::transaction(function () use ($project, $artifact, $analysis, $ctx, $idempotencyKey, $buildPlan, $requiresMigrationApproval, $approveDbMigrations) {
            Project::query()->where('id', $project->id)->lockForUpdate()->first();

            $dup = Deployment::query()
                ->where('project_id', $project->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($dup !== null) {
                return $dup;
            }

            $inFlight = Deployment::query()
                ->where('project_id', $project->id)
                ->whereIn('state', self::ACTIVE_STATES)
                ->exists();

            if ($inFlight) {
                throw new ApiProblemException(409, 'DEPLOYMENT_ALREADY_IN_PROGRESS', 'Another deployment is currently active for this project.');
            }

            $tenant = $project->tenant()->with('activeSubscription.plan')->first();
            $sub = $tenant?->activeSubscription;
            if (! $sub || $sub->status !== 'active') {
                throw new ApiProblemException(
                    409,
                    'SUBSCRIPTION_ACTIVATION_REQUIRED',
                    'Trial analysis succeeded, but an active plan subscription is required before running live deployments.'
                );
            }

            $plan = $sub->plan;
            $framework = (string) ($buildPlan['framework'] ?? 'html-static');
            $fwSpec = (array) config("deploypilot.frameworks.{$framework}", []);
            if (($fwSpec['requires_dynamic'] ?? false) && ! $plan->allows_dynamic_runtime) {
                throw new ApiProblemException(422, 'PLAN_STATIC_ONLY', "Plan '{$plan->code}' only permits static HTML/SPA deployments.");
            }

            $otherProjectsRam = (int) ResourceReservation::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', '!=', $project->id)
                ->whereIn('status', ['reserved', 'active'])
                ->sum('ram_mb');

            if (($otherProjectsRam + $project->ram_limit_mb) > $plan->max_ram_mb) {
                throw new ApiProblemException(
                    429,
                    'PLAN_RAM_QUOTA_EXCEEDED',
                    "Deploying this project ({$project->ram_limit_mb} MiB) exceeds your plan's total RAM quota ({$plan->max_ram_mb} MiB)."
                );
            }

            // Server Resource & Concurrent Build Admission Check
            $server = Server::query()->orderBy('created_at')->lockForUpdate()->first();
            if ($server !== null) {
                $server = $this->telemetryService->syncHostTelemetry($server);
                $admission = $server->checkAdmission();
                if (! $admission['allowed']) {
                    throw new ApiProblemException(
                        429,
                        'SERVER_CAPACITY_GUARDRAIL_TRIGGERED',
                        'Build admission paused to protect host stability: '.implode(' ', $admission['reasons']),
                        ['reasons' => $admission['reasons']]
                    );
                }
                // Reserve 1 concurrent build slot atomically inside DB lock
                $server->increment('active_builds');
            }

            $deployment = Deployment::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'artifact_id' => $artifact->id,
                'analysis_id' => $analysis->id,
                'previous_release_id' => $project->current_release_id,
                'triggered_by_type' => $ctx->isAgent() ? 'agent' : 'user',
                'triggered_by_id' => $ctx->actorId(),
                'idempotency_key' => $idempotencyKey,
                'state' => 'CREATED',
                'provider' => $this->provider->name(),
                'build_plan' => $buildPlan,
                'requires_db_migration_approval' => $requiresMigrationApproval,
                'db_migration_approved_at' => ($requiresMigrationApproval && $approveDbMigrations) ? now() : null,
            ]);

            $this->stateMachine->transition($deployment, 'READY', 'Validated artifact and build plan accepted.', 'prepare');
            $this->stateMachine->transition($deployment, 'QUEUED', 'Reserved resources and queued deployment job.', 'queue');

            ResourceReservation::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'deployment_id' => $deployment->id,
                'server_id' => $server?->id,
                'ram_mb' => $project->ram_limit_mb,
                'storage_mb' => $project->storage_limit_mb,
                'cpu_millicores' => $project->cpu_limit_millicores ?: 500,
                'status' => 'reserved',
            ]);

            $this->auditLogger->record(
                action: 'deployment.queued',
                targetType: 'deployment',
                targetId: $deployment->id,
                tenantId: $project->tenant_id,
                projectId: $project->id,
                actorType: $ctx->actorType(),
                actorId: $ctx->actorId(),
                metadata: [
                    'artifact_sha256' => $artifact->sha256_digest,
                    'provider' => $deployment->provider,
                    'framework' => $framework,
                ]
            );

            return $deployment;
        });

        if ($deployment->state === 'QUEUED') {
            ExecuteDeploymentJob::dispatch($deployment->id);
        }

        return $deployment->fresh(['release', 'previousRelease', 'artifact']);
    }

    public function executeQueuedDeployment(Deployment $deployment): Deployment
    {
        $project = $deployment->project()->with('currentRelease')->firstOrFail();
        $projectSecrets = $this->redactor->collectProjectSecrets($project);

        if ($deployment->state === 'CANCELLED') {
            $this->releaseBuildSlotAndReservation($deployment->id, 'released', true);

            return $deployment;
        }

        $runtimeEnv = [];
        foreach ($project->environmentVariables()->get() as $envVar) {
            try {
                $runtimeEnv[$envVar->key] = $envVar->decryptForRuntime();
            } catch (\Throwable) {
            }
        }

        $nextVersion = ((int) Release::query()->where('project_id', $project->id)->max('version_number')) + 1;

        try {
            $isRollback = $deployment->triggered_by_type === 'rollback' && $deployment->target_rollback_release_id !== null;

            if ($isRollback) {
                $targetRelease = Release::query()->findOrFail($deployment->target_rollback_release_id);
                $this->stateMachine->transition(
                    $deployment,
                    'ROLLING_BACK',
                    "Restoring verified digest {$targetRelease->image_digest} (v{$targetRelease->version_number}). Database state is NOT rolled back.",
                    'rollback',
                    'info',
                    $projectSecrets
                );
                $this->stateMachine->transition($deployment, 'STARTING', 'Starting isolated rollback container from verified image digest.', 'start', 'info', $projectSecrets);
                $result = $this->provider->deployCandidate($deployment, $nextVersion, $runtimeEnv);
                $imageReference = $targetRelease->image_reference;
                $imageDigest = $targetRelease->image_digest;
            } else {
                $this->stateMachine->transition($deployment, 'BUILDING', 'Building candidate image from approved template.', 'build', 'info', $projectSecrets);
                $this->stateMachine->transition($deployment, 'SCANNING', 'Verifying non-root UID, dropped capabilities, and image digest.', 'scan', 'info', $projectSecrets);
                $this->stateMachine->transition($deployment, 'STARTING', 'Starting isolated candidate container(s).', 'start', 'info', $projectSecrets);
                $result = $this->provider->deployCandidate($deployment, $nextVersion, $runtimeEnv);
                $imageReference = $result->imageReference;
                $imageDigest = $result->imageDigest;
            }

            foreach ($result->logs as $logLine) {
                $this->stateMachine->appendLog(
                    $deployment,
                    (string) ($logLine['phase'] ?? 'runtime'),
                    (string) ($logLine['level'] ?? 'info'),
                    (string) ($logLine['message'] ?? ''),
                    $projectSecrets
                );
            }

            $this->stateMachine->transition($deployment, 'HEALTH_CHECK', 'Evaluating candidate HTTP health probe before routing switch.', 'health_check', 'info', $projectSecrets);

            $deployment->refresh();
            if ($deployment->state === 'CANCELLED') {
                $this->releaseBuildSlotAndReservation($deployment->id, 'released', true);

                return $deployment;
            }

            if (! $result->succeeded) {
                Release::query()->create([
                    'tenant_id' => $project->tenant_id,
                    'project_id' => $project->id,
                    'deployment_id' => $deployment->id,
                    'artifact_id' => $deployment->artifact_id,
                    'version_number' => $nextVersion,
                    'image_reference' => $imageReference,
                    'image_digest' => $imageDigest,
                    'status' => 'failed_health',
                    'routing_active' => false,
                    'container_identifier' => $result->containerIdentifier,
                    'upstream_port' => $result->upstreamPort,
                    'health_result' => $result->healthResult,
                ]);

                $deployment->update([
                    'health_check_status' => 'failed',
                    'health_check_attempts' => 3,
                    'error_code' => $result->errorCode ?? 'CANDIDATE_FAILED',
                    'error_message' => $this->redactor->redactText($result->errorMessage ?? 'Candidate deployment failed.', $projectSecrets),
                ]);

                $this->stateMachine->transition(
                    $deployment,
                    'FAILED',
                    'Candidate deployment failed; previous live release (if any) remains untouched and active.',
                    'failure',
                    'error',
                    $projectSecrets
                );

                // Run AI Deployment Doctor automatically on failed deployment
                $this->aiProvider->diagnoseDeployment($deployment->fresh());

                $this->releaseBuildSlotAndReservation($deployment->id, 'failed', true);

                return $deployment->fresh(['release', 'previousRelease']);
            }

            // Candidate passed health check -> atomically promote release and switch routing!
            $promoted = DB::transaction(function () use ($deployment, $project, $nextVersion, $imageReference, $imageDigest, $result, $projectSecrets) {
                $previousLive = $project->currentRelease;

                $newRelease = Release::query()->create([
                    'tenant_id' => $project->tenant_id,
                    'project_id' => $project->id,
                    'deployment_id' => $deployment->id,
                    'artifact_id' => $deployment->artifact_id,
                    'version_number' => $nextVersion,
                    'image_reference' => $imageReference,
                    'image_digest' => $imageDigest,
                    'status' => 'live',
                    'routing_active' => true,
                    'container_identifier' => $result->containerIdentifier,
                    'upstream_port' => $result->upstreamPort,
                    'health_result' => $result->healthResult,
                    'deployed_at' => now(),
                ]);

                $this->provider->activateReleaseRouting($project, $newRelease, $previousLive);

                if ($previousLive !== null && $previousLive->id !== $newRelease->id) {
                    $previousLive->update([
                        'status' => $deployment->triggered_by_type === 'rollback' ? 'rolled_back' : 'superseded',
                        'routing_active' => false,
                    ]);
                    ResourceReservation::query()
                        ->where('project_id', $project->id)
                        ->where('deployment_id', '!=', $deployment->id)
                        ->whereIn('status', ['reserved', 'active'])
                        ->update(['status' => 'released', 'released_at' => now()]);
                }

                ResourceReservation::query()
                    ->where('deployment_id', $deployment->id)
                    ->update(['status' => 'active']);

                $projectUpdates = [
                    'current_release_id' => $newRelease->id,
                    'status' => 'active',
                ];
                if ($result->networkIdentifier) {
                    $projectUpdates['network_identifier'] = $result->networkIdentifier;
                }
                $project->update($projectUpdates);

                // Sync multi-service status rows
                foreach ($result->serviceTopology as $svc) {
                    if (! is_array($svc) || empty($svc['name'])) {
                        continue;
                    }
                    ProjectServiceModel::query()->where('project_id', $project->id)
                        ->where('name', (string) $svc['name'])
                        ->update([
                            'status' => 'live',
                            'container_identifier' => $svc['container_identifier'] ?? null,
                            'upstream_port' => $svc['upstream_port'] ?? null,
                            'image_digest' => $svc['image_digest'] ?? $imageDigest,
                        ]);
                }

                $deployment->update([
                    'release_id' => $newRelease->id,
                    'service_topology' => $result->serviceTopology,
                    'candidate_endpoint' => $result->upstreamPort ? "127.0.0.1:{$result->upstreamPort}" : null,
                    'health_check_status' => 'healthy',
                    'health_check_attempts' => 1,
                ]);

                $this->stateMachine->transition(
                    $deployment,
                    'LIVE',
                    "Release v{$nextVersion} ({$imageDigest}) passed health check and is now LIVE at https://{$project->subdomain}",
                    'promote',
                    'info',
                    $projectSecrets
                );

                return $deployment->fresh(['release', 'previousRelease']);
            });

            $this->releaseBuildSlotOnly($deployment->id);
            $this->telemetryService->collectProjectMetrics($project);

            return $promoted;
        } catch (\Throwable $e) {
            $safeMsg = $this->redactor->redactText($e->getMessage(), $projectSecrets);
            $deployment->update([
                'error_code' => 'UNEXPECTED_EXECUTION_ERROR',
                'error_message' => $safeMsg,
            ]);
            if (! $deployment->isTerminal()) {
                $this->stateMachine->transition($deployment, 'FAILED', "Deployment aborted: {$safeMsg}", 'error', 'error', $projectSecrets);
            }
            $this->aiProvider->diagnoseDeployment($deployment->fresh());
            $this->releaseBuildSlotAndReservation($deployment->id, 'failed', true);

            return $deployment->fresh();
        }
    }

    public function cancelDeployment(Deployment $deployment, AuthContext $ctx): Deployment
    {
        if ($deployment->isTerminal()) {
            throw new ApiProblemException(409, 'DEPLOYMENT_ALREADY_TERMINAL', "Deployment is already in terminal state '{$deployment->state}'.");
        }

        $projectSecrets = $this->redactor->collectProjectSecrets($deployment->project);
        $this->stateMachine->transition($deployment, 'CANCELLED', 'Deployment cancelled by authorized actor.', 'cancel', 'warning', $projectSecrets);
        $this->releaseBuildSlotAndReservation($deployment->id, 'released', true);

        $this->auditLogger->record(
            action: 'deployment.cancelled',
            targetType: 'deployment',
            targetId: $deployment->id,
            tenantId: $deployment->tenant_id,
            projectId: $deployment->project_id,
            actorType: $ctx->actorType(),
            actorId: $ctx->actorId()
        );

        return $deployment->fresh();
    }

    public function rollbackToRelease(
        Project $project,
        Release $targetRelease,
        AuthContext $ctx,
        bool $acknowledgeDbNotRolledBack,
        string $idempotencyKey,
    ): Deployment {
        if ($targetRelease->project_id !== $project->id) {
            throw new ApiProblemException(403, 'RELEASE_PROJECT_MISMATCH', 'Target release does not belong to this project.');
        }

        if (! $acknowledgeDbNotRolledBack) {
            throw new ApiProblemException(
                422,
                'DB_NON_ROLLBACK_ACKNOWLEDGEMENT_REQUIRED',
                'You must explicitly acknowledge that rolling back the application container does NOT revert database schema or data.'
            );
        }

        if (! str_starts_with($targetRelease->image_digest, 'sha256:') || $targetRelease->status === 'failed_health') {
            throw new ApiProblemException(422, 'INVALID_ROLLBACK_TARGET', 'Target release was never healthy or lacks a verified sha256 image digest.');
        }

        $deployment = DB::transaction(function () use ($project, $targetRelease, $ctx, $idempotencyKey) {
            Project::query()->where('id', $project->id)->lockForUpdate()->first();

            $existing = Deployment::query()
                ->where('project_id', $project->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing) {
                return $existing;
            }

            $inFlight = Deployment::query()
                ->where('project_id', $project->id)
                ->whereIn('state', self::ACTIVE_STATES)
                ->exists();
            if ($inFlight) {
                throw new ApiProblemException(409, 'DEPLOYMENT_ALREADY_IN_PROGRESS', 'Cannot start rollback while another deployment is running.');
            }

            $server = Server::query()->orderBy('created_at')->lockForUpdate()->first();
            $server?->increment('active_builds');

            $sourceBuildPlan = (array) ($targetRelease->deployment?->build_plan ?? [
                'framework' => $project->framework ?? 'html-static',
                'port' => 8080,
                'health_path' => '/',
            ]);
            unset($sourceBuildPlan['simulate_build_failure'], $sourceBuildPlan['simulate_health_failure']);

            $deployment = Deployment::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'artifact_id' => $targetRelease->artifact_id,
                'previous_release_id' => $project->current_release_id,
                'target_rollback_release_id' => $targetRelease->id,
                'triggered_by_type' => 'rollback',
                'triggered_by_id' => $ctx->actorId(),
                'idempotency_key' => $idempotencyKey,
                'state' => 'CREATED',
                'provider' => $this->provider->name(),
                'build_plan' => $sourceBuildPlan,
            ]);

            $this->stateMachine->transition($deployment, 'QUEUED', "Queued rollback to release v{$targetRelease->version_number} ({$targetRelease->image_digest}).", 'rollback');

            ResourceReservation::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'deployment_id' => $deployment->id,
                'server_id' => $server?->id,
                'ram_mb' => $project->ram_limit_mb,
                'storage_mb' => $project->storage_limit_mb,
                'cpu_millicores' => $project->cpu_limit_millicores ?: 500,
                'status' => 'reserved',
            ]);

            $this->auditLogger->record(
                action: 'project.rollback_initiated',
                targetType: 'release',
                targetId: $targetRelease->id,
                tenantId: $project->tenant_id,
                projectId: $project->id,
                actorType: $ctx->actorType(),
                actorId: $ctx->actorId(),
                metadata: [
                    'target_version' => $targetRelease->version_number,
                    'target_digest' => $targetRelease->image_digest,
                    'db_data_preserved' => true,
                ]
            );

            return $deployment;
        });

        if ($deployment->state === 'QUEUED') {
            ExecuteDeploymentJob::dispatch($deployment->id);
        }

        return $deployment->fresh(['release', 'previousRelease']);
    }

    private function releaseBuildSlotOnly(string $deploymentId): void
    {
        $serverId = ResourceReservation::query()
            ->where('deployment_id', $deploymentId)
            ->value('server_id');

        if ($serverId) {
            DB::transaction(function () use ($serverId) {
                $srv = Server::query()->where('id', $serverId)->lockForUpdate()->first();
                if ($srv && $srv->active_builds > 0) {
                    $srv->decrement('active_builds');
                }
            });
        }
    }

    private function releaseBuildSlotAndReservation(string $deploymentId, string $status, bool $decrementBuildSlot): void
    {
        if ($decrementBuildSlot) {
            $this->releaseBuildSlotOnly($deploymentId);
        }

        ResourceReservation::query()
            ->where('deployment_id', $deploymentId)
            ->whereIn('status', ['reserved', 'active'])
            ->update(['status' => $status, 'released_at' => now()]);
    }
}
