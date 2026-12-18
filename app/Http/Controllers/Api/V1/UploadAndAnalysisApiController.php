<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Deployments\AnalysisService;
use App\Domain\Identity\AuthContext;
use App\Domain\Security\ApiProblemException;
use App\Http\Controllers\Controller;
use App\Infrastructure\Storage\SignedUploadService;
use App\Models\Analysis;
use App\Models\Artifact;
use App\Models\Project;
use App\Models\Upload;
use App\Policies\ProjectAccessGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UploadAndAnalysisApiController extends Controller
{
    public function __construct(
        private readonly ProjectAccessGuard $guard,
        private readonly SignedUploadService $uploadService,
        private readonly AnalysisService $analysisService,
    ) {}

    public function authorizeUpload(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess(
            ctx: $ctx,
            project: $project,
            humanRoles: ['owner', 'admin', 'developer'],
            allowedAgentScope: 'uploads:write'
        );

        $validated = $request->validate([
            'size_bytes' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'sha256' => ['sometimes', 'nullable', 'string', 'size:64', 'regex:/^[a-fA-F0-9]{64}$/'],
        ]);

        $authorized = $this->uploadService->authorizeUpload(
            project: $project,
            ctx: $ctx,
            requestedSizeBytes: isset($validated['size_bytes']) ? (int) $validated['size_bytes'] : null,
            expectedSha256: $validated['sha256'] ?? null,
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'upload_id' => $authorized['upload']->id,
                'status' => $authorized['upload']->status,
                'upload_url' => $authorized['upload_url'],
                'resumable_chunk_url' => $authorized['resumable_chunk_url'],
                'method' => $authorized['method'],
                'max_bytes' => $authorized['max_bytes'],
                'max_chunk_bytes' => $authorized['max_chunk_bytes'],
                'expires_at' => $authorized['expires_at'],
            ],
        ], 201);
    }

    public function showUpload(Request $request, Upload $upload, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess(
            ctx: $ctx,
            project: $upload->project,
            humanRoles: ['owner', 'admin', 'developer', 'viewer'],
            allowedAgentScope: 'uploads:write'
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'upload_id' => $upload->id,
                'status' => $upload->status,
                'uploaded_bytes' => $upload->uploaded_bytes,
                'chunk_count' => $upload->chunk_count,
                'max_bytes' => $upload->max_bytes,
                'expires_at' => $upload->expires_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * Signed URL target for binary PUT or multipart file upload into quarantine.
     */
    public function uploadSignedContent(Request $request, Upload $upload): JsonResponse
    {
        $expires = (int) $request->query('expires', 0);
        $signature = (string) $request->query('signature', '');

        $this->uploadService->verifySignedPutRequest($upload, $expires, $signature);

        if ($request->hasFile('archive')) {
            $file = $request->file('archive');
            $bytes = (string) file_get_contents($file->getRealPath());
        } else {
            $bytes = (string) $request->getContent();
        }

        $updated = $this->uploadService->storeQuarantinedBytes($upload, $bytes);

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'upload_id' => $updated->id,
                'status' => $updated->status,
                'uploaded_bytes' => $updated->uploaded_bytes,
                'actual_bytes' => $updated->actual_bytes,
                'actual_sha256' => $updated->actual_sha256,
            ],
        ]);
    }

    /**
     * Signed URL target for resumable chunked uploads (PATCH / POST with Upload-Offset header or offset query).
     */
    public function uploadSignedChunk(Request $request, Upload $upload): JsonResponse
    {
        $expires = (int) $request->query('expires', 0);
        $signature = (string) $request->query('signature', '');

        $this->uploadService->verifySignedPutRequest($upload, $expires, $signature);

        $offsetRaw = $request->header('Upload-Offset', $request->query('offset', '0'));
        $offset = max(0, (int) $offsetRaw);
        $bytes = (string) $request->getContent();

        $updated = $this->uploadService->appendResumableChunk($upload, $bytes, $offset);

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'upload_id' => $updated->id,
                'status' => $updated->status,
                'uploaded_bytes' => $updated->uploaded_bytes,
                'chunk_count' => $updated->chunk_count,
                'max_bytes' => $updated->max_bytes,
            ],
        ])->header('Upload-Offset', (string) $updated->uploaded_bytes);
    }

    public function completeUpload(Request $request, Upload $upload, AuthContext $ctx): JsonResponse
    {
        $project = $upload->project;
        $this->guard->assertProjectAccess(
            ctx: $ctx,
            project: $project,
            humanRoles: ['owner', 'admin', 'developer'],
            allowedAgentScope: 'uploads:write'
        );

        $validated = $request->validate([
            'sha256' => ['sometimes', 'nullable', 'string', 'size:64', 'regex:/^[a-fA-F0-9]{64}$/'],
        ]);

        $artifact = $this->uploadService->completeUpload(
            upload: $upload,
            ctx: $ctx,
            clientSha256: $validated['sha256'] ?? null,
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'upload_id' => $upload->id,
                'upload_status' => 'validated',
                'artifact' => $artifact,
            ],
        ]);
    }

    public function startAnalysis(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess(
            ctx: $ctx,
            project: $project,
            humanRoles: ['owner', 'admin', 'developer'],
            allowedAgentScope: 'analyses:write'
        );

        $validated = $request->validate([
            'artifact_id' => ['sometimes', 'required_without:upload_id', 'uuid'],
            'upload_id' => ['sometimes', 'required_without:artifact_id', 'uuid'],
            'use_ai' => ['sometimes', 'boolean'],
        ]);

        if (! empty($validated['artifact_id'])) {
            $artifact = Artifact::query()
                ->where('id', $validated['artifact_id'])
                ->where('project_id', $project->id)
                ->first();
        } else {
            $artifact = Artifact::query()
                ->where('upload_id', $validated['upload_id'])
                ->where('project_id', $project->id)
                ->first();
        }

        if (! $artifact) {
            throw new ApiProblemException(404, 'ARTIFACT_NOT_FOUND', 'Validated artifact not found for this project.');
        }

        $analysis = $this->analysisService->analyzeArtifact(
            project: $project,
            artifact: $artifact,
            ctx: $ctx,
            useAi: (bool) ($validated['use_ai'] ?? true)
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $analysis,
        ], 202);
    }

    public function showAnalysis(Request $request, Analysis $analysis, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess(
            ctx: $ctx,
            project: $analysis->project,
            humanRoles: ['owner', 'admin', 'developer', 'viewer'],
            allowedAgentScope: 'analyses:read'
        );

        $refreshed = $this->analysisService->refreshConfigurationReadiness($analysis);

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $refreshed,
        ]);
    }
}
