<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Identity\AuthContext;
use App\Domain\Projects\AgentPairingService;
use App\Http\Controllers\Controller;
use App\Models\AgentSession;
use App\Models\Project;
use App\Policies\ProjectAccessGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AgentSessionApiController extends Controller
{
    public function __construct(
        private readonly ProjectAccessGuard $guard,
        private readonly AgentPairingService $pairingService,
    ) {}

    public function index(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer'], null);

        $sessions = $project->agentSessions()
            ->with('accessTokens:id,agent_session_id,token_prefix,scopes,expires_at,last_used_at,revoked_at')
            ->latest()
            ->limit(25)
            ->get();

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $sessions,
        ]);
    }

    public function store(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        // Only human workspace members (never agent tokens) can generate pairing sessions
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer'], null);

        $validated = $request->validate([
            'label' => ['sometimes', 'nullable', 'string', 'max:80'],
        ]);

        $created = $this->pairingService->createSession($project, $ctx, $validated);

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'session' => $created['session'],
                'pairing_code' => $created['pairing_code'],
                'prompt_ar' => $created['prompts']['ar'],
                'prompt_en' => $created['prompts']['en'],
                'placeholders' => $created['prompts']['placeholders'],
            ],
        ], 201);
    }

    public function approve(Request $request, AgentSession $session, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $session->project, ['owner', 'admin', 'developer'], null);

        $approved = $this->pairingService->approveSession($session, $ctx);

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $approved,
        ]);
    }

    public function requestPairing(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'project_id' => ['required', 'uuid'],
            'label' => ['sometimes', 'nullable', 'string', 'max:80'],
        ]);

        $created = $this->pairingService->requestPairingFromAgent(
            projectId: $validated['project_id'],
            label: (string) ($validated['label'] ?? 'Autonomous AI Agent'),
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'session_id' => $created['session']->id,
                'status' => $created['session']->status,
                'pairing_code' => $created['pairing_code'],
                'expires_at' => $created['session']->expires_at->toIso8601String(),
                'notice' => 'Customer must approve this session in the DeployPilot dashboard before /agent-sessions/exchange will succeed.',
            ],
        ], 201);
    }

    public function exchange(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'session_id' => ['required', 'uuid'],
            'pairing_code' => ['required', 'string', 'min:16', 'max:128'],
        ]);

        $exchanged = $this->pairingService->exchangeOneTimeCode(
            sessionId: $validated['session_id'],
            rawPairingCode: $validated['pairing_code'],
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $exchanged,
        ]);
    }

    public function destroy(Request $request, AgentSession $session, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $session->project, ['owner', 'admin', 'developer'], null);

        $revoked = $this->pairingService->revokeSession($session, $ctx);

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $revoked,
        ]);
    }
}
