<?php

declare(strict_types=1);

namespace App\Infrastructure\Storage;

use App\Domain\Identity\AuthContext;
use App\Domain\Security\ApiProblemException;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\ZipQuarantineValidator;
use App\Models\Artifact;
use App\Models\Project;
use App\Models\Upload;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SignedUploadService
{
    public function __construct(
        private readonly ZipQuarantineValidator $zipValidator,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Authorize a short-lived size-bounded upload session and return a signed upload URL.
     *
     * @return array{upload: Upload, upload_url: string, method: string, max_bytes: int, expires_at: string}
     */
    public function authorizeUpload(
        Project $project,
        AuthContext $ctx,
        ?int $requestedSizeBytes = null,
        ?string $expectedSha256 = null,
    ): array {
        $configMax = (int) config('deploypilot.quarantine.max_compressed_bytes', 52428800);
        $planStorageBytes = ((int) $project->storage_limit_mb) * 1024 * 1024;
        $maxBytes = min($configMax, $planStorageBytes > 0 ? $planStorageBytes : $configMax);

        if ($requestedSizeBytes !== null && $requestedSizeBytes > $maxBytes) {
            throw new ApiProblemException(
                422,
                'UPLOAD_EXCEEDS_MAX_BYTES',
                "Requested archive size ({$requestedSizeBytes} bytes) exceeds limit ({$maxBytes} bytes)."
            );
        }

        $disk = (string) config('deploypilot.quarantine.disk', 'local');
        $ttlMinutes = (int) config('deploypilot.quarantine.upload_url_ttl_minutes', 15);
        $expiresAt = now()->addMinutes($ttlMinutes);
        $nonce = Str::random(48);
        $uploadId = (string) Str::uuid();
        $storageKey = "quarantine/{$project->tenant_id}/{$project->id}/{$uploadId}.zip";

        $upload = new Upload([
            'tenant_id' => $project->tenant_id,
            'project_id' => $project->id,
            'uploaded_by_user_id' => $ctx->user()?->id,
            'agent_session_id' => $ctx->agentToken()?->agent_session_id,
            'source_type' => $ctx->isAgent() ? 'agent_upload' : 'zip_upload',
            'status' => 'authorized',
            'storage_disk' => $disk,
            'storage_key' => $storageKey,
            'max_bytes' => $maxBytes,
            'expected_sha256' => $expectedSha256 ? strtolower($expectedSha256) : null,
            'signature_nonce' => $nonce,
            'expires_at' => $expiresAt,
        ]);
        $upload->id = $uploadId;
        $upload->save();

        $uploadUrl = $this->generateSignedPutUrl($upload);

        $this->auditLogger->record(
            action: 'upload.authorized',
            targetType: 'upload',
            targetId: $upload->id,
            tenantId: $project->tenant_id,
            projectId: $project->id,
            actorType: $ctx->actorType(),
            actorId: $ctx->actorId(),
            metadata: ['source_type' => $upload->source_type, 'max_bytes' => $maxBytes]
        );

        return [
            'upload' => $upload,
            'upload_url' => $uploadUrl,
            'resumable_chunk_url' => $this->generateSignedChunkUrl($upload),
            'method' => 'PUT',
            'max_bytes' => $maxBytes,
            'max_chunk_bytes' => (int) config('deploypilot.quarantine.max_chunk_bytes', 10485760),
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    public function generateSignedPutUrl(Upload $upload): string
    {
        if ($upload->storage_disk === 's3') {
            try {
                return Storage::disk('s3')->temporaryUploadUrl(
                    $upload->storage_key,
                    $upload->expires_at
                )['url'];
            } catch (\Throwable) {
                // Fallback to platform signed upload proxy if local/test S3 driver lacks credentials
            }
        }

        $expTs = $upload->expires_at->getTimestamp();
        $sig = $this->computeUploadSignature($upload->id, $expTs, $upload->signature_nonce);

        return url("/api/v1/uploads/{$upload->id}/content?expires={$expTs}&signature={$sig}");
    }

    public function generateSignedChunkUrl(Upload $upload): string
    {
        $expTs = $upload->expires_at->getTimestamp();
        $sig = $this->computeUploadSignature($upload->id, $expTs, $upload->signature_nonce);

        return url("/api/v1/uploads/{$upload->id}/chunks?expires={$expTs}&signature={$sig}");
    }

    public function verifySignedPutRequest(Upload $upload, int $expiresTs, string $signature): void
    {
        if (now()->getTimestamp() > $expiresTs || $upload->expires_at->isPast()) {
            $upload->update(['status' => 'expired']);
            throw new ApiProblemException(401, 'UPLOAD_URL_EXPIRED', 'Signed upload URL has expired.');
        }

        $expected = $this->computeUploadSignature($upload->id, $expiresTs, $upload->signature_nonce);
        if (! hash_equals($expected, $signature)) {
            throw new ApiProblemException(403, 'INVALID_UPLOAD_SIGNATURE', 'Signed upload URL signature is invalid.');
        }

        if (! in_array($upload->status, ['authorized', 'uploading'], true)) {
            throw new ApiProblemException(409, 'UPLOAD_ALREADY_FINALIZED', 'Upload session is immutable and cannot be overwritten.');
        }
    }

    public function storeQuarantinedBytes(Upload $upload, string $rawBytes): Upload
    {
        $byteLength = strlen($rawBytes);
        if ($byteLength <= 0) {
            throw new ApiProblemException(422, 'EMPTY_UPLOAD_BODY', 'Upload body cannot be empty.');
        }

        if ($byteLength > $upload->max_bytes) {
            $upload->update([
                'status' => 'rejected',
                'rejection_code' => 'UPLOAD_MAX_BYTES_EXCEEDED',
                'rejection_reason' => "Payload ({$byteLength} bytes) exceeds authorized cap ({$upload->max_bytes} bytes).",
            ]);
            throw new ApiProblemException(422, 'UPLOAD_MAX_BYTES_EXCEEDED', 'Payload exceeds authorized maximum size.');
        }

        Storage::disk($upload->storage_disk)->put($upload->storage_key, $rawBytes);

        $upload->update([
            'status' => 'quarantined',
            'uploaded_bytes' => $byteLength,
            'chunk_count' => 1,
            'actual_bytes' => $byteLength,
            'actual_sha256' => hash('sha256', $rawBytes),
        ]);

        return $upload->fresh();
    }

    /**
     * Append a resumable byte chunk at an exact byte offset within safe quota caps.
     */
    public function appendResumableChunk(Upload $upload, string $chunkBytes, int $offset): Upload
    {
        $chunkLen = strlen($chunkBytes);
        $maxChunk = (int) config('deploypilot.quarantine.max_chunk_bytes', 10485760);

        if ($chunkLen <= 0) {
            throw new ApiProblemException(422, 'EMPTY_UPLOAD_CHUNK', 'Chunk payload cannot be empty.');
        }
        if ($chunkLen > $maxChunk) {
            throw new ApiProblemException(422, 'CHUNK_TOO_LARGE', "Chunk exceeds maximum single chunk limit ({$maxChunk} bytes).");
        }

        $currentOffset = (int) $upload->uploaded_bytes;
        if ($offset !== $currentOffset) {
            throw new ApiProblemException(
                409,
                'UPLOAD_OFFSET_MISMATCH',
                "Resumable offset mismatch: expected {$currentOffset}, received {$offset}.",
                ['expected_offset' => $currentOffset]
            );
        }

        $newTotal = $currentOffset + $chunkLen;
        if ($newTotal > $upload->max_bytes) {
            Storage::disk($upload->storage_disk)->delete($upload->storage_key);
            $upload->update([
                'status' => 'rejected',
                'rejection_code' => 'UPLOAD_MAX_BYTES_EXCEEDED',
                'rejection_reason' => "Cumulative upload ({$newTotal} bytes) exceeds authorized cap ({$upload->max_bytes} bytes).",
            ]);
            throw new ApiProblemException(422, 'UPLOAD_MAX_BYTES_EXCEEDED', 'Cumulative resumable upload exceeds authorized quota.');
        }

        $disk = Storage::disk($upload->storage_disk);
        if ($upload->storage_disk === 'local') {
            $absPath = $disk->path($upload->storage_key);
            $dir = dirname($absPath);
            if (! is_dir($dir)) {
                mkdir($dir, 0750, true);
            }
            $mode = $currentOffset === 0 ? 'wb' : 'ab';
            $fh = fopen($absPath, $mode);
            if ($fh === false) {
                throw new ApiProblemException(500, 'STORAGE_WRITE_FAILED', 'Unable to open quarantine chunk target.');
            }
            fwrite($fh, $chunkBytes);
            fclose($fh);
        } else {
            $existing = $currentOffset > 0 && $disk->exists($upload->storage_key) ? (string) $disk->get($upload->storage_key) : '';
            $disk->put($upload->storage_key, $existing.$chunkBytes);
        }

        $upload->update([
            'status' => 'uploading',
            'uploaded_bytes' => $newTotal,
            'chunk_count' => ((int) $upload->chunk_count) + 1,
        ]);

        return $upload->fresh();
    }

    /**
     * Finalize upload: verify size, SHA-256 digest, run ZIP quarantine validation without extraction,
     * and lock a unified immutable Artifact.
     */
    public function completeUpload(Upload $upload, AuthContext $ctx, ?string $clientSha256 = null): Artifact
    {
        if ($upload->status === 'validated' && $upload->artifact) {
            return $upload->artifact;
        }

        if ($upload->status === 'rejected') {
            throw new ApiProblemException(422, $upload->rejection_code ?? 'UPLOAD_REJECTED', $upload->rejection_reason ?? 'Upload was rejected.');
        }

        if ($upload->expires_at->isPast() && $upload->status === 'authorized') {
            $upload->update(['status' => 'expired']);
            throw new ApiProblemException(409, 'UPLOAD_SESSION_EXPIRED', 'Upload session expired before completion.');
        }

        $disk = Storage::disk($upload->storage_disk);
        if (! $disk->exists($upload->storage_key)) {
            throw new ApiProblemException(409, 'UPLOAD_CONTENT_MISSING', 'No archive file has been uploaded to the signed URL yet.');
        }

        $localInspectionPath = $this->materializeLocalPathForInspection($upload);

        try {
            $actualSize = (int) filesize($localInspectionPath);
            $actualSha = (string) hash_file('sha256', $localInspectionPath);

            if ($actualSize > $upload->max_bytes) {
                $this->rejectAndPurge($upload, 'UPLOAD_MAX_BYTES_EXCEEDED', 'Uploaded archive exceeds authorized byte limit.');
            }

            $expectedDigest = $clientSha256 ? strtolower($clientSha256) : $upload->expected_sha256;
            if ($expectedDigest !== null && $expectedDigest !== '' && ! hash_equals($expectedDigest, $actualSha)) {
                $this->rejectAndPurge($upload, 'UPLOAD_SHA256_MISMATCH', 'SHA-256 digest mismatch against expected checksum.');
            }

            $upload->update([
                'status' => 'quarantined',
                'actual_bytes' => $actualSize,
                'actual_sha256' => $actualSha,
            ]);

            $report = $this->zipValidator->validateArchive($localInspectionPath);
            if (! $report->valid) {
                $this->rejectAndPurge(
                    $upload,
                    $report->rejectionCode ?? 'ZIP_QUARANTINE_REJECTED',
                    $report->rejectionReason ?? 'Archive failed security quarantine validation.'
                );
            }

            // Promote from quarantine to immutable artifact storage key
            $artifactsDiskName = (string) config('deploypilot.quarantine.artifacts_disk', 'local');
            $artifactKey = "artifacts/{$upload->tenant_id}/{$upload->project_id}/{$actualSha}.zip";

            if (! Storage::disk($artifactsDiskName)->exists($artifactKey)) {
                Storage::disk($artifactsDiskName)->put($artifactKey, (string) file_get_contents($localInspectionPath));
            }

            // Delete mutable quarantine copy immediately after promoting immutable artifact
            $disk->delete($upload->storage_key);

            $retentionHours = (int) config('deploypilot.quarantine.retention_hours', 24);
            $upload->update([
                'status' => 'validated',
                'completed_at' => now(),
                'retention_expires_at' => now()->addHours($retentionHours),
                'deleted_from_storage_at' => now(),
            ]);

            $artifact = Artifact::query()->create([
                'tenant_id' => $upload->tenant_id,
                'project_id' => $upload->project_id,
                'upload_id' => $upload->id,
                'source_type' => $upload->source_type,
                'sha256_digest' => $actualSha,
                'size_bytes' => $actualSize,
                'uncompressed_bytes' => $report->uncompressedBytes,
                'file_count' => $report->fileCount,
                'storage_disk' => $artifactsDiskName,
                'storage_key' => $artifactKey,
                'immutable_locked_at' => now(),
                'expires_at' => now()->addDays(30),
            ]);

            $this->auditLogger->record(
                action: 'artifact.locked',
                targetType: 'artifact',
                targetId: $artifact->id,
                tenantId: $upload->tenant_id,
                projectId: $upload->project_id,
                actorType: $ctx->actorType(),
                actorId: $ctx->actorId(),
                metadata: [
                    'sha256_digest' => $artifact->sha256_digest,
                    'size_bytes' => $artifact->size_bytes,
                    'file_count' => $artifact->file_count,
                    'source_type' => $artifact->source_type,
                ]
            );

            return $artifact;
        } finally {
            if ($upload->storage_disk !== 'local' && is_file($localInspectionPath)) {
                @unlink($localInspectionPath);
            }
        }
    }

    /**
     * Purge expired uncompleted or retained quarantine files safely.
     */
    public function purgeExpiredQuarantineFiles(): int
    {
        $expired = Upload::query()
            ->whereNull('deleted_from_storage_at')
            ->where(function ($q) {
                $q->where('expires_at', '<', now())
                    ->orWhere('retention_expires_at', '<', now());
            })
            ->get();

        $purged = 0;
        foreach ($expired as $upload) {
            Storage::disk($upload->storage_disk)->delete($upload->storage_key);
            $upload->update([
                'status' => $upload->status === 'authorized' ? 'expired' : $upload->status,
                'deleted_from_storage_at' => now(),
            ]);
            $purged++;
        }

        return $purged;
    }

    private function materializeLocalPathForInspection(Upload $upload): string
    {
        if ($upload->storage_disk === 'local') {
            return Storage::disk('local')->path($upload->storage_key);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'dp_quar_');
        file_put_contents($tmp, Storage::disk($upload->storage_disk)->get($upload->storage_key));

        return $tmp;
    }

    private function rejectAndPurge(Upload $upload, string $code, string $reason): never
    {
        Storage::disk($upload->storage_disk)->delete($upload->storage_key);

        $upload->update([
            'status' => 'rejected',
            'rejection_code' => $code,
            'rejection_reason' => $reason,
            'deleted_from_storage_at' => now(),
        ]);

        $this->auditLogger->record(
            action: 'upload.rejected',
            targetType: 'upload',
            targetId: $upload->id,
            tenantId: $upload->tenant_id,
            projectId: $upload->project_id,
            actorType: 'system',
            actorId: 'zip_quarantine',
            metadata: ['rejection_code' => $code, 'rejection_reason' => $reason]
        );

        throw new ApiProblemException(422, $code, $reason);
    }

    private function computeUploadSignature(string $uploadId, int $expiresTs, string $nonce): string
    {
        return hash_hmac('sha256', "{$uploadId}:{$expiresTs}:{$nonce}", (string) config('app.key'));
    }
}
