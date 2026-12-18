<?php

declare(strict_types=1);

namespace App\Domain\Projects;

use App\Domain\Identity\AuthContext;
use App\Domain\Security\ApiProblemException;
use App\Domain\Security\AuditLogger;
use App\Infrastructure\Providers\WorkerRpcClient;
use App\Models\PersistentVolume;
use App\Models\Project;
use Illuminate\Support\Facades\DB;

class PersistentStorageService
{
    public function __construct(
        private readonly WorkerRpcClient $workerClient,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function createVolume(
        Project $project,
        string $name,
        string $mountPath,
        int $sizeQuotaMb,
        AuthContext $ctx,
        string $serviceName = 'app',
    ): PersistentVolume {
        if (! preg_match('/^[a-z][a-z0-9_\-]{1,31}$/', $name)) {
            throw new ApiProblemException(422, 'INVALID_VOLUME_NAME', 'Volume name must match ^[a-z][a-z0-9_\-]{1,31}$.');
        }

        if (! preg_match('#^(/app/storage/[a-zA-Z0-9_\-/]{1,64}|/app/wordpress/wp-content/uploads|/var/www/html/wp-content/uploads)$#', $mountPath) || str_contains($mountPath, '..')) {
            throw new ApiProblemException(
                422,
                'UNSAFE_MOUNT_PATH',
                'Persistent mount_path must be under /app/storage/<subdir> or /app/wordpress/wp-content/uploads.'
            );
        }

        $volume = DB::transaction(function () use ($project, $name, $mountPath, $sizeQuotaMb, $serviceName) {
            Project::query()->where('id', $project->id)->lockForUpdate()->first();

            $existingUsed = (int) PersistentVolume::query()
                ->where('project_id', $project->id)
                ->sum('size_quota_mb');

            if (($existingUsed + $sizeQuotaMb) > $project->storage_limit_mb) {
                throw new ApiProblemException(
                    429,
                    'STORAGE_QUOTA_EXCEEDED',
                    "Requested volume ({$sizeQuotaMb} MiB) exceeds remaining project storage quota ({$project->storage_limit_mb} MiB total)."
                );
            }

            if (PersistentVolume::query()->where('project_id', $project->id)->where('name', $name)->exists()) {
                throw new ApiProblemException(409, 'VOLUME_ALREADY_EXISTS', "Volume '{$name}' already exists.");
            }

            $shortProj = substr(str_replace('-', '', $project->id), 0, 12);
            $dockerVolName = "dp-vol-{$shortProj}-{$name}";

            return PersistentVolume::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'service_name' => $serviceName ?: 'app',
                'name' => $name,
                'mount_path' => $mountPath,
                'size_quota_mb' => $sizeQuotaMb,
                'used_mb' => 0,
                'docker_volume_name' => $dockerVolName,
                'status' => 'active',
            ]);
        });

        if (config('deploypilot.deployment_provider') === 'real_docker') {
            $this->workerClient->invoke([
                'operation' => 'provision_persistent_volume',
                'project_id' => $project->id,
                'docker_volume_name' => $volume->docker_volume_name,
            ], 20.0);
        }

        $this->auditLogger->record(
            action: 'storage.volume_created',
            targetType: 'persistent_volume',
            targetId: $volume->id,
            tenantId: $project->tenant_id,
            projectId: $project->id,
            actorType: $ctx->actorType(),
            actorId: $ctx->actorId(),
            metadata: ['name' => $name, 'mount_path' => $mountPath, 'size_quota_mb' => $sizeQuotaMb]
        );

        return $volume;
    }
}
