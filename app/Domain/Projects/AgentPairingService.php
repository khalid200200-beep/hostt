<?php

declare(strict_types=1);

namespace App\Domain\Projects;

use App\Domain\Identity\AuthContext;
use App\Domain\Security\ApiProblemException;
use App\Domain\Security\AuditLogger;
use App\Models\AccessToken;
use App\Models\AgentSession;
use App\Models\Project;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AgentPairingService
{
    public function __construct(
        private readonly AgentPromptGenerator $promptGenerator,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Create a short-lived pairing session requiring customer dashboard approval before token exchange.
     *
     * @param  array<string, mixed>  $clientMetadata
     * @return array{session: AgentSession, pairing_code: string, prompts: array<string, mixed>}
     */
    public function createSession(Project $project, AuthContext $ctx, array $clientMetadata = []): array
    {
        $user = $ctx->user();
        if (! $user) {
            throw new ApiProblemException(403, 'HUMAN_USER_REQUIRED', 'Only authenticated workspace members can initiate agent pairing sessions.');
        }

        $ttlMinutes = (int) config('deploypilot.agent.pairing_ttl_minutes', 15);
        $rawPairingCode = 'dp_pair_'.Str::random(36);
        $pairingHash = hash('sha256', $rawPairingCode);

        $session = AgentSession::query()->create([
            'tenant_id' => $project->tenant_id,
            'project_id' => $project->id,
            'created_by_user_id' => $user->id,
            'pairing_code_hash' => $pairingHash,
            'status' => 'pending_approval',
            'expires_at' => now()->addMinutes($ttlMinutes),
            'client_metadata' => [
                'label' => substr((string) ($clientMetadata['label'] ?? 'AI Coding Agent'), 0, 80),
            ],
        ]);

        $prompts = $this->promptGenerator->generate($project, $session, $rawPairingCode);

        $this->auditLogger->record(
            action: 'agent_session.created',
            targetType: 'agent_session',
            targetId: $session->id,
            tenantId: $project->tenant_id,
            projectId: $project->id,
            actorType: 'user',
            actorId: (string) $user->id,
            metadata: ['expires_at' => $session->expires_at->toIso8601String()]
        );

        return [
            'session' => $session,
            'pairing_code' => $rawPairingCode,
            'prompts' => $prompts,
        ];
    }

    /**
     * Allow an AI coding agent knowing only the non-secret Project ID to request a pairing session.
     * The resulting pairing code CANNOT be exchanged until the authenticated human project owner approves it.
     *
     * @return array{session: AgentSession, pairing_code: string}
     */
    public function requestPairingFromAgent(string $projectId, string $label = 'Autonomous AI Agent'): array
    {
        $project = Project::query()->with('tenant')->find($projectId);
        if (! $project || ! $project->tenant || $project->tenant->isSuspended() || $project->status === 'suspended') {
            throw new ApiProblemException(404, 'PROJECT_NOT_AVAILABLE', 'Target project not found or unavailable for pairing.');
        }

        $pendingCount = AgentSession::query()
            ->where('project_id', $project->id)
            ->where('status', 'pending_approval')
            ->where('expires_at', '>', now())
            ->count();

        if ($pendingCount >= 5) {
            throw new ApiProblemException(429, 'TOO_MANY_PENDING_PAIRINGS', 'Too many pending pairing requests for this project.');
        }

        $ttlMinutes = (int) config('deploypilot.agent.pairing_ttl_minutes', 15);
        $rawPairingCode = 'dp_pair_'.Str::random(36);

        $session = AgentSession::query()->create([
            'tenant_id' => $project->tenant_id,
            'project_id' => $project->id,
            'created_by_user_id' => $project->tenant->owner_user_id,
            'pairing_code_hash' => hash('sha256', $rawPairingCode),
            'status' => 'pending_approval',
            'expires_at' => now()->addMinutes($ttlMinutes),
            'client_metadata' => [
                'label' => substr(trim($label) ?: 'Autonomous AI Agent', 0, 80),
                'initiated_by' => 'agent_request',
            ],
        ]);

        $this->auditLogger->record(
            action: 'agent_session.requested_by_agent',
            targetType: 'agent_session',
            targetId: $session->id,
            tenantId: $project->tenant_id,
            projectId: $project->id,
            actorType: 'system',
            actorId: 'agent_pairing_request',
            metadata: ['label' => $session->client_metadata['label'] ?? '']
        );

        return [
            'session' => $session,
            'pairing_code' => $rawPairingCode,
        ];
    }

    public function approveSession(AgentSession $session, AuthContext $ctx): AgentSession
    {
        $user = $ctx->user();
        if (! $user) {
            throw new ApiProblemException(403, 'HUMAN_APPROVAL_REQUIRED', 'Customer dashboard approval requires a human user session.');
        }

        if ($session->isRevoked()) {
            throw new ApiProblemException(409, 'SESSION_REVOKED', 'Cannot approve a revoked agent session.');
        }

        if ($session->isExpired()) {
            $session->update(['status' => 'expired']);
            throw new ApiProblemException(409, 'SESSION_EXPIRED', 'Agent pairing session has expired.');
        }

        if ($session->status === 'exchanged') {
            throw new ApiProblemException(409, 'SESSION_ALREADY_EXCHANGED', 'Pairing token has already been exchanged.');
        }

        $session->update([
            'status' => 'approved',
            'approved_by_user_id' => $user->id,
            'approved_at' => now(),
        ]);

        $this->auditLogger->record(
            action: 'agent_session.approved',
            targetType: 'agent_session',
            targetId: $session->id,
            tenantId: $session->tenant_id,
            projectId: $session->project_id,
            actorType: 'user',
            actorId: (string) $user->id
        );

        return $session->fresh();
    }

    /**
     * One-time exchange of an approved pairing code for a short-lived project-bounded opaque access token.
     *
     * @return array{access_token: string, token_type: string, expires_at: string, project_id: string, scopes: array<int, string>}
     */
    public function exchangeOneTimeCode(string $sessionId, string $rawPairingCode): array
    {
        $replayDetected = false;

        $result = DB::transaction(function () use ($sessionId, $rawPairingCode, &$replayDetected) {
            $session = AgentSession::query()
                ->where('id', $sessionId)
                ->lockForUpdate()
                ->first();

            if (! $session) {
                throw new ApiProblemException(401, 'INVALID_PAIRING_SESSION', 'Invalid pairing session or code.');
            }

            if ($session->isRevoked()) {
                throw new ApiProblemException(401, 'SESSION_REVOKED', 'Agent pairing session was revoked.');
            }

            if ($session->isExpired()) {
                $session->update(['status' => 'expired']);
                throw new ApiProblemException(401, 'SESSION_EXPIRED', 'Agent pairing session has expired.');
            }

            if (! hash_equals($session->pairing_code_hash, hash('sha256', $rawPairingCode))) {
                throw new ApiProblemException(401, 'INVALID_PAIRING_CODE', 'Pairing code verification failed.');
            }

            if ($session->status === 'exchanged' || $session->exchanged_at !== null) {
                // One-time exchange replay detected -> commit revocation of any issued tokens as defense-in-depth!
                $this->revokeAllSessionTokens($session);
                $session->update(['status' => 'revoked', 'revoked_at' => now()]);
                $replayDetected = true;

                return [];
            }

            if ($session->status !== 'approved') {
                throw new ApiProblemException(409, 'PAIRING_AWAITING_CUSTOMER_APPROVAL', 'Customer has not approved this pairing session in the dashboard yet.');
            }

            $tokenTtlMinutes = (int) config('deploypilot.agent.access_token_ttl_minutes', 120);
            $scopes = (array) config('deploypilot.agent.allowed_scopes', [
                'project:read',
                'uploads:write',
                'analyses:write',
                'analyses:read',
                'deployments:write',
                'deployments:read',
                'logs:read',
            ]);

            $rawAccessToken = 'dp_agt_'.Str::random(44);
            $tokenHash = hash('sha256', $rawAccessToken);
            $expiresAt = now()->addMinutes($tokenTtlMinutes);

            $session->update([
                'status' => 'exchanged',
                'exchanged_at' => now(),
            ]);

            $tokenRecord = AccessToken::query()->create([
                'tenant_id' => $session->tenant_id,
                'project_id' => $session->project_id,
                'agent_session_id' => $session->id,
                'name' => 'Scoped Agent Token',
                'token_prefix' => substr($rawAccessToken, 0, 14),
                'token_hash' => $tokenHash,
                'scopes' => $scopes,
                'expires_at' => $expiresAt,
            ]);

            $this->auditLogger->record(
                action: 'agent_session.exchanged',
                targetType: 'access_token',
                targetId: $tokenRecord->id,
                tenantId: $session->tenant_id,
                projectId: $session->project_id,
                actorType: 'agent_token',
                actorId: $tokenRecord->id,
                metadata: [
                    'scopes' => $scopes,
                    'expires_at' => $expiresAt->toIso8601String(),
                ]
            );

            return [
                'access_token' => $rawAccessToken,
                'token_type' => 'Bearer',
                'expires_at' => $expiresAt->toIso8601String(),
                'project_id' => $session->project_id,
                'scopes' => $scopes,
            ];
        });

        if ($replayDetected) {
            throw new ApiProblemException(409, 'PAIRING_CODE_ALREADY_USED', 'One-time pairing code has already been used; session revoked.');
        }

        return $result;
    }

    public function revokeSession(AgentSession $session, AuthContext $ctx): AgentSession
    {
        DB::transaction(function () use ($session) {
            $session->update([
                'status' => 'revoked',
                'revoked_at' => now(),
            ]);
            $this->revokeAllSessionTokens($session);
        });

        $this->auditLogger->record(
            action: 'agent_session.revoked',
            targetType: 'agent_session',
            targetId: $session->id,
            tenantId: $session->tenant_id,
            projectId: $session->project_id,
            actorType: $ctx->actorType(),
            actorId: $ctx->actorId()
        );

        return $session->fresh();
    }

    private function revokeAllSessionTokens(AgentSession $session): void
    {
        AccessToken::query()
            ->where('agent_session_id', $session->id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }
}
