<?php

declare(strict_types=1);

namespace Tests\Security;

use App\Models\AgentSession;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\FixtureArchiveBuilder;
use Tests\TestCase;

class Phase3AgentDeployAndScopeGateTest extends TestCase
{
    use RefreshDatabase;

    private string $ownerAToken;

    private string $projectA1Id;

    private string $projectA2Id;

    private string $ownerBToken;

    private string $projectBId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(PlanSeeder::class);

        $regA = $this->postJson('/api/v1/auth/register', [
            'name' => 'Customer A',
            'email' => 'agent-owner-a@test.invalid',
            'password' => 'StrongPass#2026!',
            'plan_code' => 'business',
        ])->assertCreated();
        $this->ownerAToken = $regA->json('data.access_token');

        $this->projectA1Id = $this->withToken($this->ownerAToken)
            ->postJson('/api/v1/projects', ['name' => 'Agent Target Project A1', 'deploy_method' => 'agent'])
            ->assertCreated()
            ->json('data.id');

        $this->projectA2Id = $this->withToken($this->ownerAToken)
            ->postJson('/api/v1/projects', ['name' => 'Sibling Project A2', 'deploy_method' => 'zip'])
            ->assertCreated()
            ->json('data.id');

        $regB = $this->postJson('/api/v1/auth/register', [
            'name' => 'Customer B',
            'email' => 'agent-owner-b@test.invalid',
            'password' => 'StrongPass#2026!',
            'plan_code' => 'starter',
        ])->assertCreated();
        $this->ownerBToken = $regB->json('data.access_token');

        $this->projectBId = $this->withToken($this->ownerBToken)
            ->postJson('/api/v1/projects', ['name' => 'Foreign Project B', 'deploy_method' => 'agent'])
            ->assertCreated()
            ->json('data.id');
    }

    public function test_dynamic_prompt_contains_no_permanent_keys_and_requires_customer_approval_for_one_time_exchange(): void
    {
        $sessionResp = $this->withToken($this->ownerAToken)
            ->postJson("/api/v1/projects/{$this->projectA1Id}/agent-sessions", ['label' => 'Claude/Cursor Agent'])
            ->assertCreated();

        $sessionId = $sessionResp->json('data.session.id');
        $pairingCode = $sessionResp->json('data.pairing_code');
        $promptAr = (string) $sessionResp->json('data.prompt_ar');

        // Prompt contains real project ID and domain, no permanent bearer tokens (dp_agt_ or dp_usr_), and no leftover placeholders
        $this->assertStringContainsString($this->projectA1Id, $promptAr);
        $this->assertStringNotContainsString('{{project_id}}', $promptAr);
        $this->assertStringNotContainsString('dp_agt_', $promptAr);
        $this->assertStringNotContainsString('dp_usr_', $promptAr);

        // Exchange BEFORE customer approval -> strictly rejected with 409
        $this->postJson('/api/v1/agent-sessions/exchange', [
            'session_id' => $sessionId,
            'pairing_code' => $pairingCode,
        ])->assertStatus(409)->assertJsonPath('error.code', 'PAIRING_AWAITING_CUSTOMER_APPROVAL');

        // Customer B attempts to approve Customer A's pairing session -> 403 Forbidden
        $this->withToken($this->ownerBToken)
            ->postJson("/api/v1/agent-sessions/{$sessionId}/approve")
            ->assertStatus(403);

        // Customer A approves the pairing session in dashboard
        $this->withToken($this->ownerAToken)
            ->postJson("/api/v1/agent-sessions/{$sessionId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        // Agent exchanges the one-time pairing code -> succeeds once
        $exchange = $this->postJson('/api/v1/agent-sessions/exchange', [
            'session_id' => $sessionId,
            'pairing_code' => $pairingCode,
        ])->assertOk();

        $agentToken = (string) $exchange->json('data.access_token');
        $this->assertStringStartsWith('dp_agt_', $agentToken);
        // Opaque hash only in DB: raw token must NOT exist in access_tokens table
        $this->assertDatabaseMissing('access_tokens', ['token_hash' => $agentToken]);
        $this->assertDatabaseHas('access_tokens', ['token_hash' => hash('sha256', $agentToken)]);

        // Second replay of the same one-time pairing code -> 409 rejected AND defense-in-depth revokes session tokens!
        $this->postJson('/api/v1/agent-sessions/exchange', [
            'session_id' => $sessionId,
            'pairing_code' => $pairingCode,
        ])->assertStatus(409)->assertJsonPath('error.code', 'PAIRING_CODE_ALREADY_USED');

        // Verify replay defense immediately invalidated the previously issued token
        $this->withToken($agentToken)
            ->getJson("/api/v1/projects/{$this->projectA1Id}")
            ->assertStatus(401);
    }

    public function test_expired_and_revoked_agent_sessions_are_rejected(): void
    {
        // 1. Expired pairing session cannot be approved or exchanged
        $s1 = $this->withToken($this->ownerAToken)
            ->postJson("/api/v1/projects/{$this->projectA1Id}/agent-sessions")
            ->assertCreated();
        $s1Id = $s1->json('data.session.id');
        $s1Code = $s1->json('data.pairing_code');

        AgentSession::query()->where('id', $s1Id)->update(['expires_at' => now()->subMinute()]);

        $this->withToken($this->ownerAToken)
            ->postJson("/api/v1/agent-sessions/{$s1Id}/approve")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'SESSION_EXPIRED');

        $this->postJson('/api/v1/agent-sessions/exchange', [
            'session_id' => $s1Id,
            'pairing_code' => $s1Code,
        ])->assertStatus(401)->assertJsonPath('error.code', 'SESSION_EXPIRED');

        // 2. Active exchanged agent token is immediately invalidated when customer revokes the session
        $s2 = $this->withToken($this->ownerAToken)
            ->postJson("/api/v1/projects/{$this->projectA1Id}/agent-sessions")
            ->assertCreated();
        $s2Id = $s2->json('data.session.id');
        $s2Code = $s2->json('data.pairing_code');

        $this->withToken($this->ownerAToken)->postJson("/api/v1/agent-sessions/{$s2Id}/approve")->assertOk();
        $agentToken = (string) $this->postJson('/api/v1/agent-sessions/exchange', [
            'session_id' => $s2Id,
            'pairing_code' => $s2Code,
        ])->assertOk()->json('data.access_token');

        $this->withToken($agentToken)->getJson("/api/v1/projects/{$this->projectA1Id}")->assertOk();

        // Customer revokes session via DELETE /agent-sessions/{session}
        $this->withToken($this->ownerAToken)
            ->deleteJson("/api/v1/agent-sessions/{$s2Id}")
            ->assertOk();

        $this->withToken($agentToken)
            ->getJson("/api/v1/projects/{$this->projectA1Id}")
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'INVALID_OR_EXPIRED_TOKEN');
    }

    public function test_agent_token_enforces_strict_project_isolation_and_executes_real_agent_upload_and_analysis(): void
    {
        $session = $this->withToken($this->ownerAToken)
            ->postJson("/api/v1/projects/{$this->projectA1Id}/agent-sessions")
            ->assertCreated();
        $sessionId = $session->json('data.session.id');
        $pairingCode = $session->json('data.pairing_code');

        $this->withToken($this->ownerAToken)->postJson("/api/v1/agent-sessions/{$sessionId}/approve")->assertOk();
        $agentToken = (string) $this->postJson('/api/v1/agent-sessions/exchange', [
            'session_id' => $sessionId,
            'pairing_code' => $pairingCode,
        ])->assertOk()->json('data.access_token');

        // Agent paired to Project A1 CANNOT access Customer B's Project B -> 403
        $this->withToken($agentToken)
            ->getJson("/api/v1/projects/{$this->projectBId}")
            ->assertStatus(403);

        // Agent paired to Project A1 CANNOT even access Sibling Project A2 inside the SAME tenant -> 403!
        $this->withToken($agentToken)
            ->getJson("/api/v1/projects/{$this->projectA2Id}")
            ->assertStatus(403);

        $this->withToken($agentToken)
            ->postJson("/api/v1/projects/{$this->projectA2Id}/uploads")
            ->assertStatus(403);

        // Agent CANNOT create new projects, generate new agent sessions, or restart/stop projects -> 403
        $this->withToken($agentToken)
            ->postJson('/api/v1/projects', ['name' => 'Rogue Agent Project'])
            ->assertStatus(403);

        $this->withToken($agentToken)
            ->postJson("/api/v1/projects/{$this->projectA1Id}/agent-sessions")
            ->assertStatus(403);

        $this->withToken($agentToken)
            ->postJson("/api/v1/projects/{$this->projectA1Id}/restart")
            ->assertStatus(403);

        // Simulated Real AI Coding Agent Workflow on Paired Project A1:
        // 1. Packages React/Vite project locally into clean ZIP
        $zipPath = FixtureArchiveBuilder::buildValidFixtureZip('react-vite');
        $rawBytes = (string) file_get_contents($zipPath);
        $sha = hash('sha256', $rawBytes);
        @unlink($zipPath);

        // 2. Requests signed upload URL with scoped agent token
        $uploadAuth = $this->withToken($agentToken)
            ->postJson("/api/v1/projects/{$this->projectA1Id}/uploads", [
                'size_bytes' => strlen($rawBytes),
                'sha256' => $sha,
            ])->assertCreated();

        $uploadId = $uploadAuth->json('data.upload_id');
        $uploadUrl = $uploadAuth->json('data.upload_url');
        $relUrl = parse_url($uploadUrl, PHP_URL_PATH).'?'.parse_url($uploadUrl, PHP_URL_QUERY);

        // 3. Uploads clean ZIP bytes to signed URL
        $this->call('PUT', $relUrl, [], [], [], ['CONTENT_TYPE' => 'application/zip'], $rawBytes)->assertOk();

        // 4. Completes upload -> produces unified immutable Artifact with source_type = 'agent_upload'
        $complete = $this->withToken($agentToken)
            ->postJson("/api/v1/uploads/{$uploadId}/complete", ['sha256' => $sha])
            ->assertOk();

        $artifactId = $complete->json('data.artifact.id');
        $this->assertSame('agent_upload', $complete->json('data.artifact.source_type'));

        // 5. Triggers deterministic analysis & polls readiness
        $analysis = $this->withToken($agentToken)
            ->postJson("/api/v1/projects/{$this->projectA1Id}/analyses", ['artifact_id' => $artifactId])
            ->assertStatus(202);

        $analysisId = $analysis->json('data.id');
        $this->assertSame('react-vite', $analysis->json('data.detected_framework'));
        $this->assertSame('ready', $analysis->json('data.status'));

        $this->withToken($agentToken)
            ->getJson("/api/v1/analyses/{$analysisId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'ready');
    }
}
