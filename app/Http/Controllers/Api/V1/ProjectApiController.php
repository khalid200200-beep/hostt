<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Identity\AuthContext;
use App\Domain\Projects\ProjectService;
use App\Domain\Security\ApiProblemException;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Policies\ProjectAccessGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProjectApiController extends Controller
{
    public function __construct(
        private readonly ProjectAccessGuard $guard,
        private readonly ProjectService $projectService,
    ) {}

    public function index(Request $request, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertAuthenticated($ctx);

        if ($ctx->isAgent()) {
            $token = $ctx->agentToken();
            $projects = Project::query()
                ->where('id', $token?->project_id)
                ->where('tenant_id', $token?->tenant_id)
                ->with(['currentRelease', 'domains'])
                ->get();
        } else {
            $tenant = $ctx->tenant();
            if (! $tenant) {
                throw new ApiProblemException(403, 'NO_ACTIVE_WORKSPACE', 'No active workspace found.');
            }
            $this->guard->assertHumanTenantRole($ctx, $tenant, ['owner', 'admin', 'developer', 'billing', 'viewer']);
            $projects = $tenant->projects()->with(['currentRelease', 'domains'])->latest()->get();
        }

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $projects,
        ]);
    }

    public function store(Request $request, AuthContext $ctx): JsonResponse
    {
        $tenant = $ctx->tenant();
        if (! $tenant) {
            throw new ApiProblemException(403, 'NO_ACTIVE_WORKSPACE', 'No active workspace found.');
        }

        // Agent tokens are NEVER allowed to create projects!
        $this->guard->assertHumanTenantRole($ctx, $tenant, ['owner', 'admin', 'developer']);

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'subdomain_prefix' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^[a-zA-Z0-9\-]+$/'],
            'framework' => ['sometimes', 'nullable', 'string', 'max:48'],
            'deploy_method' => ['sometimes', 'string', 'in:agent,zip'],
            'ram_limit_mb' => ['sometimes', 'integer', 'min:128', 'max:4096'],
            'storage_limit_mb' => ['sometimes', 'integer', 'min:256', 'max:40960'],
        ]);

        // Note: any client-supplied tenant_id in payload is strictly ignored; $tenant comes solely from verified membership.
        $project = $this->projectService->createProject($tenant, $ctx, $validated);

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $project,
        ], 201);
    }

    public function show(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess(
            ctx: $ctx,
            project: $project,
            humanRoles: ['owner', 'admin', 'developer', 'billing', 'viewer'],
            allowedAgentScope: 'project:read'
        );

        $project->load([
            'currentRelease',
            'domains',
            'databaseResources',
            'environmentVariables:id,project_id,key,value_fingerprint,is_secret,updated_at',
        ]);

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $project,
        ]);
    }

    public function restart(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer'], null);
        $updated = $this->projectService->controlProjectRuntime($project, $ctx, 'restart');

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $updated,
        ]);
    }

    public function stop(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer'], null);
        $updated = $this->projectService->controlProjectRuntime($project, $ctx, 'stop');

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $updated,
        ]);
    }

    public function start(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer'], null);
        $updated = $this->projectService->controlProjectRuntime($project, $ctx, 'start');

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $updated,
        ]);
    }
}
