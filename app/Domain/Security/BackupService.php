<?php

declare(strict_types=1);

namespace App\Domain\Security;

use App\Domain\Identity\AuthContext;
use App\Infrastructure\Providers\WorkerRpcClient;
use App\Models\BackupRecord;
use App\Models\DatabaseResource;
use App\Models\Project;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class BackupService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly WorkerRpcClient $workerClient,
    ) {}

    public function createEncryptedProjectBackup(Project $project, AuthContext $ctx, string $scope = 'project_db'): BackupRecord
    {
        if (! in_array($scope, ['platform_db', 'project_db', 'project_artifacts'], true)) {
            throw new ApiProblemException(422, 'INVALID_BACKUP_SCOPE', 'Unsupported backup scope.');
        }

        $realDbDumps = [];
        if ($scope === 'project_db' && config('deploypilot.deployment_provider') === 'real_docker') {
            foreach ($project->databaseResources()->where('status', 'ready')->get() as $dbRes) {
                /** @var DatabaseResource $dbRes */
                if ($dbRes->container_identifier && str_starts_with($dbRes->container_identifier, 'dp-db-')) {
                    try {
                        $dump = $this->workerClient->invoke([
                            'operation' => 'backup_database',
                            'container_identifier' => $dbRes->container_identifier,
                            'engine' => $dbRes->engine,
                            'database_name' => $dbRes->database_name,
                            'username' => $dbRes->username,
                            'password' => $dbRes->decryptPasswordForRuntime(),
                        ], 65.0);
                        $realDbDumps[$dbRes->name] = [
                            'engine' => $dbRes->engine,
                            'database_name' => $dbRes->database_name,
                            'dump_base64' => $dump['result']['dump_base64'] ?? '',
                            'byte_length' => $dump['result']['byte_length'] ?? 0,
                        ];
                    } catch (\Throwable) {
                        // Record metadata if container is stopped
                    }
                }
            }
        }

        $snapshotPayload = [
            'backup_format_version' => 2,
            'created_at' => now()->toIso8601String(),
            'tenant_id' => $project->tenant_id,
            'project_id' => $project->id,
            'subdomain' => $project->subdomain,
            'current_release_id' => $project->current_release_id,
            'scope' => $scope,
            'env_fingerprints' => $project->environmentVariables()->pluck('value_fingerprint', 'key')->all(),
            'databases' => $project->databaseResources()->get(['id', 'engine', 'name', 'database_name'])->toArray(),
            'logical_dumps' => $realDbDumps,
        ];

        $plaintextJson = json_encode($snapshotPayload, JSON_THROW_ON_ERROR);
        $ciphertext = Crypt::encryptString($plaintextJson);
        $checksum = hash('sha256', $ciphertext);
        $sizeBytes = strlen($ciphertext);

        $primaryDisk = (string) config('deploypilot.backups.primary_disk', 'local');
        $offsiteDisk = (string) config('deploypilot.backups.offsite_disk', '');
        $retentionDays = max(1, (int) config('deploypilot.backups.retention_days', 30));

        $backupId = (string) Str::uuid();
        $storageKey = "backups/{$project->tenant_id}/{$project->id}/{$backupId}.enc";
        Storage::disk($primaryDisk)->put($storageKey, $ciphertext);

        $offsiteReplicated = false;
        if ($offsiteDisk !== '' && $offsiteDisk !== $primaryDisk) {
            try {
                Storage::disk($offsiteDisk)->put($storageKey, $ciphertext);
                $offsiteReplicated = Storage::disk($offsiteDisk)->exists($storageKey);
            } catch (\Throwable) {
                $offsiteReplicated = false;
            }
        }

        $record = new BackupRecord([
            'tenant_id' => $project->tenant_id,
            'project_id' => $project->id,
            'scope' => $scope,
            'storage_location' => $storageKey,
            'encrypted' => true,
            'checksum_sha256' => $checksum,
            'size_bytes' => $sizeBytes,
            'status' => 'completed',
            'retention_until' => now()->addDays($retentionDays),
        ]);
        $record->id = $backupId;
        $record->save();

        $this->auditLogger->record(
            action: 'backup.created',
            targetType: 'backup_record',
            targetId: $record->id,
            tenantId: $project->tenant_id,
            projectId: $project->id,
            actorType: $ctx->actorType(),
            actorId: $ctx->actorId(),
            metadata: [
                'scope' => $scope,
                'checksum_sha256' => $checksum,
                'encrypted' => true,
                'logical_dump_count' => count($realDbDumps),
                'primary_disk' => $primaryDisk,
                'offsite_disk' => $offsiteDisk !== '' ? $offsiteDisk : null,
                'offsite_replicated' => $offsiteReplicated,
            ]
        );

        return $record;
    }

    /**
     * Verify encrypted backup integrity, decrypt into memory, and optionally restore live logical SQL dump when $applyLiveRestore = true.
     */
    public function verifyEncryptedBackupRestore(BackupRecord $backup, AuthContext $ctx, bool $applyLiveRestore = false): BackupRecord
    {
        $primaryDisk = (string) config('deploypilot.backups.primary_disk', 'local');
        $offsiteDisk = (string) config('deploypilot.backups.offsite_disk', '');

        $resolvedDisk = null;
        if (Storage::disk($primaryDisk)->exists($backup->storage_location)) {
            $resolvedDisk = $primaryDisk;
        } elseif ($offsiteDisk !== '' && $offsiteDisk !== $primaryDisk && Storage::disk($offsiteDisk)->exists($backup->storage_location)) {
            $resolvedDisk = $offsiteDisk;
        }

        if ($resolvedDisk === null) {
            $backup->update(['status' => 'failed']);
            throw new ApiProblemException(404, 'BACKUP_ARCHIVE_MISSING', 'Encrypted backup archive could not be found.');
        }

        $ciphertext = (string) Storage::disk($resolvedDisk)->get($backup->storage_location);
        $actualChecksum = hash('sha256', $ciphertext);

        if (! hash_equals($backup->checksum_sha256, $actualChecksum)) {
            $backup->update(['status' => 'failed']);
            throw new ApiProblemException(422, 'BACKUP_CHECKSUM_MISMATCH', 'Encrypted backup integrity checksum verification failed.');
        }

        try {
            $decryptedJson = Crypt::decryptString($ciphertext);
            $decoded = json_decode($decryptedJson, true, 32, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            $backup->update(['status' => 'failed']);
            throw new ApiProblemException(422, 'BACKUP_DECRYPTION_FAILED', 'Unable to decrypt or parse backup archive.');
        }

        if (! is_array($decoded) || ($decoded['project_id'] ?? null) !== $backup->project_id) {
            $backup->update(['status' => 'failed']);
            throw new ApiProblemException(422, 'BACKUP_MANIFEST_INVALID', 'Decrypted backup metadata does not match project identity.');
        }

        if ($applyLiveRestore && config('deploypilot.deployment_provider') === 'real_docker' && ! empty($decoded['logical_dumps'])) {
            $project = $backup->project;
            foreach ((array) $decoded['logical_dumps'] as $dbKey => $dumpData) {
                $dbRes = $project?->databaseResources()->where('name', $dbKey)->first();
                if ($dbRes && $dbRes->container_identifier && ! empty($dumpData['dump_base64'])) {
                    $this->workerClient->invoke([
                        'operation' => 'restore_database',
                        'container_identifier' => $dbRes->container_identifier,
                        'engine' => $dbRes->engine,
                        'database_name' => $dbRes->database_name,
                        'username' => $dbRes->username,
                        'password' => $dbRes->decryptPasswordForRuntime(),
                        'dump_base64' => (string) $dumpData['dump_base64'],
                    ], 65.0);
                }
            }
        }

        $backup->update([
            'status' => 'restored_test_ok',
            'restored_tested_at' => now(),
        ]);

        $this->auditLogger->record(
            action: $applyLiveRestore ? 'backup.live_restored' : 'backup.restore_drill_passed',
            targetType: 'backup_record',
            targetId: $backup->id,
            tenantId: $backup->tenant_id,
            projectId: $backup->project_id,
            actorType: $ctx->actorType(),
            actorId: $ctx->actorId(),
            metadata: [
                'checksum_sha256' => $actualChecksum,
                'live_restore' => $applyLiveRestore,
                'restored_from_disk' => $resolvedDisk,
            ]
        );

        return $backup->fresh();
    }
}
