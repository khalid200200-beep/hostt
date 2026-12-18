<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Deployments\DeploymentService;
use App\Domain\Identity\AuthContext;
use App\Domain\Security\ApiProblemException;
use App\Domain\Security\SecretRedactor;
use App\Http\Controllers\Controller;
use App\Models\Analysis;
use App\Models\Artifact;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\Release;
use App\Policies\ProjectAccessGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class DeploymentApiController extends Controller
{
    public function __construct(
        private readonly ProjectAccessGuard $guard,
        private readonly DeploymentService $deploymentService,
        private readonly SecretRedactor $redactor,
        private readonly \App\Infrastructure\AI\AIProviderInterface $aiProvider,
    ) {}

    public function index(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess(
            ctx: $ctx,
            project: $project,
            humanRoles: ['owner', 'admin', 'developer', 'viewer'],
            allowedAgentScope: 'deployments:read'
        );

        $deployments = $project->deployments()
            ->with(['release', 'previousRelease'])
            ->latest()
            ->limit(30)
            ->get();

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $deployments,
        ]);
    }

    public function store(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess(
            ctx: $ctx,
            project: $project,
            humanRoles: ['owner', 'admin', 'developer'],
            allowedAgentScope: 'deployments:write'
        );

        $validated = $request->validate([
            'artifact_id' => ['required', 'uuid'],
            'analysis_id' => ['sometimes', 'nullable', 'uuid'],
            'idempotency_key' => ['sometimes', 'nullable', 'string', 'min:6', 'max:128'],
            'approve_db_migrations' => ['sometimes', 'boolean'],
        ]);

        $idempotencyKey = (string) ($request->header('Idempotency-Key')
            ?? $validated['idempotency_key']
            ?? '');

        if ($idempotencyKey === '') {
            throw new ApiProblemException(422, 'IDEMPOTENCY_KEY_REQUIRED', 'Provide idempotency_key in request body or Idempotency-Key header.');
        }

        $artifact = Artifact::query()
            ->where('id', $validated['artifact_id'])
            ->where('project_id', $project->id)
            ->first();

        if (! $artifact) {
            throw new ApiProblemException(404, 'ARTIFACT_NOT_FOUND', 'Validated artifact not found for this project.');
        }

        $analysis = ! empty($validated['analysis_id'])
            ? Analysis::query()->where('id', $validated['analysis_id'])->where('project_id', $project->id)->first()
            : null;

        // Agent tokens CANNOT approve destructive or schema-altering DB migrations on their own without prior human approval!
        $approveMigrations = (! $ctx->isAgent()) && (bool) ($validated['approve_db_migrations'] ?? false);

        $deployment = $this->deploymentService->scheduleDeployment(
            project: $project,
            artifact: $artifact,
            analysis: $analysis,
            ctx: $ctx,
            idempotencyKey: $idempotencyKey,
            approveDbMigrations: $approveMigrations,
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $deployment,
        ], 202);
    }

    public function show(Request $request, Deployment $deployment, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess(
            ctx: $ctx,
            project: $deployment->project,
            humanRoles: ['owner', 'admin', 'developer', 'viewer'],
            allowedAgentScope: 'deployments:read'
        );

        $deployment->load(['release', 'previousRelease', 'artifact']);

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $deployment,
        ]);
    }

    public function logs(Request $request, Deployment $deployment, AuthContext $ctx): JsonResponse
    {
        $project = $deployment->project;
        $this->guard->assertProjectAccess(
            ctx: $ctx,
            project: $project,
            humanRoles: ['owner', 'admin', 'developer', 'viewer'],
            allowedAgentScope: 'logs:read'
        );

        $cursor = max(0, (int) $request->query('cursor', 0));
        $limit = min(200, max(1, (int) $request->query('limit', 100)));

        $events = $deployment->events()
            ->where('id', '>', $cursor)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        // Double-pass redaction defense before returning logs over API
        $projectSecrets = $this->redactor->collectProjectSecrets($project);
        $sanitized = $events->map(fn ($e) => [
            'cursor' => $e->id,
            'from_state' => $e->from_state,
            'to_state' => $e->to_state,
            'phase' => $e->phase,
            'level' => $e->level,
            'message' => $this->redactor->redactText((string) $e->message, $projectSecrets),
            'created_at' => $e->created_at?->toIso8601String(),
        ])->values();

        $nextCursor = $events->isNotEmpty() ? (int) $events->last()->id : $cursor;

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'deployment_id' => $deployment->id,
                'state' => $deployment->state,
                'events' => $sanitized,
                'next_cursor' => $nextCursor,
            ],
        ]);
    }

    public function cancel(Request $request, Deployment $deployment, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess(
            ctx: $ctx,
            project: $deployment->project,
            humanRoles: ['owner', 'admin', 'developer'],
            allowedAgentScope: 'deployments:write'
        );

        $cancelled = $this->deploymentService->cancelDeployment($deployment, $ctx);

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $cancelled,
        ]);
    }

    public function diagnose(Request $request, Deployment $deployment, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess(
            ctx: $ctx,
            project: $deployment->project,
            humanRoles: ['owner', 'admin', 'developer', 'viewer'],
            allowedAgentScope: 'deployments:read'
        );

        $result = $this->aiProvider->diagnoseDeployment($deployment);

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'deployment_id' => $deployment->id,
                'diagnosed' => $result['diagnosed'],
                'diagnosis' => $result['diagnosis'],
            ],
        ]);
    }

    public function releases(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess(
            ctx: $ctx,
            project: $project,
            humanRoles: ['owner', 'admin', 'developer', 'viewer'],
            allowedAgentScope: 'deployments:read'
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $project->releases()->orderByDesc('version_number')->limit(30)->get(),
        ]);
    }

    public function rollback(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        // Only human workspace members (never autonomous agent tokens) can execute rollbacks after reviewing DB warning!
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer'], null);

        $validated = $request->validate([
            'target_release_id' => ['required', 'uuid'],
            'acknowledge_db_not_rolled_back' => ['required', 'boolean'],
            'idempotency_key' => ['sometimes', 'nullable', 'string', 'max:128'],
        ]);

        $targetRelease = Release::query()
            ->where('id', $validated['target_release_id'])
            ->where('project_id', $project->id)
            ->first();

        if (! $targetRelease) {
            throw new ApiProblemException(404, 'RELEASE_NOT_FOUND', 'Target release not found for this project.');
        }

        $idempotencyKey = (string) ($request->header('Idempotency-Key')
            ?? $validated['idempotency_key']
            ?? 'rollback-'.Str::uuid());

        $deployment = $this->deploymentService->rollbackToRelease(
            project: $project,
            targetRelease: $targetRelease,
            ctx: $ctx,
            acknowledgeDbNotRolledBack: (bool) $validated['acknowledge_db_not_rolled_back'],
            idempotencyKey: $idempotencyKey,
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $deployment,
        ], 202);
    }
}
