<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Identity\AuthContext;
use App\Domain\Projects\DatabaseProvisioningService;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Policies\ProjectAccessGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DatabaseApiController extends Controller
{
    public function __construct(
        private readonly ProjectAccessGuard $guard,
        private readonly DatabaseProvisioningService $dbService,
    ) {}

    public function index(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer', 'viewer'], 'project:read');

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $project->databaseResources()->orderBy('created_at')->get(),
        ]);
    }

    public function store(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        // Human owner/admin/developer OR project-scoped agent token with services:write (strictly bounded by plan quota!)
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer'], 'services:write');

        $validated = $request->validate([
            'engine' => ['required', 'string', 'in:postgresql,mysql,mongodb,redis'],
            'name' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,31}$/'],
            'inject_env' => ['sometimes', 'boolean'],
        ]);

        $dbResource = $this->dbService->provisionDatabase(
            project: $project,
            engine: $validated['engine'],
            name: $validated['name'],
            ctx: $ctx,
            injectEnvironment: (bool) ($validated['inject_env'] ?? true),
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $dbResource,
        ], 201);
    }
}
