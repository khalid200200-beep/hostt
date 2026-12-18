<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Identity\AuthContext;
use App\Domain\Security\BackupService;
use App\Http\Controllers\Controller;
use App\Models\BackupRecord;
use App\Models\Project;
use App\Policies\ProjectAccessGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BackupApiController extends Controller
{
    public function __construct(
        private readonly ProjectAccessGuard $guard,
        private readonly BackupService $backupService,
    ) {}

    public function index(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer', 'viewer'], null);

        $backups = BackupRecord::query()
            ->where('project_id', $project->id)
            ->latest()
            ->limit(25)
            ->get();

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $backups,
        ]);
    }

    public function store(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer'], null);

        $validated = $request->validate([
            'scope' => ['sometimes', 'string', 'in:project_db,project_artifacts'],
        ]);

        $record = $this->backupService->createEncryptedProjectBackup(
            project: $project,
            ctx: $ctx,
            scope: (string) ($validated['scope'] ?? 'project_db'),
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $record,
        ], 201);
    }

    public function verifyRestore(Request $request, BackupRecord $backup, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $backup->project, ['owner', 'admin'], null);

        $verified = $this->backupService->verifyEncryptedBackupRestore(
            $backup,
            $ctx,
            $request->boolean('apply_live_restore')
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $verified,
        ]);
    }
}
