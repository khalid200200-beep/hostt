<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Server;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\FixtureArchiveBuilder;
use Tests\TestCase;

class V2PlatformFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private string $ownerToken;

    private string $adminToken;

    private string $tenantId;

    private string $projectId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(PlanSeeder::class);

        $reg = $this->postJson('/api/v1/auth/register', [
            'name' => 'V2 Feature Owner',
            'email' => 'v2-features@test.invalid',
            'password' => 'StrongPass#2026!',
            'plan_code' => 'business',
        ])->assertCreated();

        User::query()->where('email', 'v2-features@test.invalid')->update(['is_super_admin' => true]);
        $this->ownerToken = $reg->json('data.access_token');
        $this->adminToken = $this->ownerToken;
        $this->tenantId = $reg->json('data.user.current_tenant_id');
        Subscription::query()->where('tenant_id', $this->tenantId)->update(['status' => 'active']);

        $proj = $this->withToken($this->ownerToken)->postJson('/api/v1/projects', [
            'name' => 'Monorepo & Resumable App',
            'deploy_method' => 'zip',
            'ram_limit_mb' => 512,
            'cpu_limit_millicores' => 1000,
        ])->assertCreated();

        $this->projectId = $proj->json('data.id');
    }

    public function test_resumable_chunked_zip_upload_tracks_offsets_recovers_progress_and_verifies_sha256(): void
    {
        $zipPath = FixtureArchiveBuilder::createZipFromMap([
            'index.html' => '<!doctype html><html><body><h1>Resumable V2</h1><p>'.str_repeat('DeployPilotChunkTest ', 600).'</p></body></html>',
            'assets/app.js' => 'console.log("resumable ok");',
        ]);
        $fullBytes = (string) file_get_contents($zipPath);
        @unlink($zipPath);

        $totalLen = strlen($fullBytes);
        $expectedSha = hash('sha256', $fullBytes);

        // Slice into 3 uneven chunks to simulate interrupted & resumed upload
        $part1Len = (int) floor($totalLen / 3);
        $part2Len = (int) floor($totalLen / 3);
        $chunk1 = substr($fullBytes, 0, $part1Len);
        $chunk2 = substr($fullBytes, $part1Len, $part2Len);
        $chunk3 = substr($fullBytes, $part1Len + $part2Len);

        $auth = $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/uploads", [
                'size_bytes' => $totalLen,
                'sha256' => $expectedSha,
            ])->assertCreated();

        $uploadId = $auth->json('data.upload_id');
        $chunkPath = $this->relativeUrl($auth->json('data.resumable_chunk_url'));

        // Upload Chunk 1 at offset 0
        $c1Resp = $this->call('PATCH', $chunkPath, [], [], [], [
            'CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_UPLOAD_OFFSET' => '0',
        ], $chunk1)->assertOk();
        $this->assertSame(strlen($chunk1), $c1Resp->json('data.uploaded_bytes'));
        $this->assertSame(1, $c1Resp->json('data.chunk_count'));

        // Query upload status endpoint (client reconnects after network drop to discover resume offset)
        $statusResp = $this->withToken($this->ownerToken)
            ->getJson("/api/v1/uploads/{$uploadId}")
            ->assertOk();
        $resumeOffset = (int) $statusResp->json('data.uploaded_bytes');
        $this->assertSame(strlen($chunk1), $resumeOffset);

        // Sending mismatched offset must fail with 409
        $this->call('PATCH', $chunkPath, [], [], [], [
            'CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_UPLOAD_OFFSET' => '999999',
        ], $chunk2)->assertStatus(409);

        // Upload Chunk 2 & Chunk 3 from verified resume offsets
        $c2Resp = $this->call('PATCH', $chunkPath, [], [], [], [
            'CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_UPLOAD_OFFSET' => (string) $resumeOffset,
        ], $chunk2)->assertOk();
        $offsetAfter2 = (int) $c2Resp->json('data.uploaded_bytes');

        $c3Resp = $this->call('PATCH', $chunkPath, [], [], [], [
            'CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_UPLOAD_OFFSET' => (string) $offsetAfter2,
        ], $chunk3)->assertOk();
        $this->assertSame($totalLen, $c3Resp->json('data.uploaded_bytes'));
        $this->assertSame(3, $c3Resp->json('data.chunk_count'));

        // Mismatched final SHA-256 must be rejected before promotion
        $this->withToken($this->ownerToken)
            ->postJson("/api/v1/uploads/{$uploadId}/complete", [
                'sha256' => str_repeat('a', 64),
            ])->assertStatus(422);

        // Re-authorize clean upload and complete with true SHA-256 -> produces immutable validated artifact
        $auth2 = $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/uploads", [
                'size_bytes' => $totalLen,
                'sha256' => $expectedSha,
            ])->assertCreated();
        $u2Id = $auth2->json('data.upload_id');
        $cPath2 = $this->relativeUrl($auth2->json('data.resumable_chunk_url'));

        $this->call('PATCH', $cPath2, [], [], [], ['HTTP_UPLOAD_OFFSET' => '0'], $chunk1)->assertOk();
        $this->call('PATCH', $cPath2, [], [], [], ['HTTP_UPLOAD_OFFSET' => (string) strlen($chunk1)], $chunk2.$chunk3)->assertOk();

        $done = $this->withToken($this->ownerToken)
            ->postJson("/api/v1/uploads/{$u2Id}/complete", ['sha256' => $expectedSha])
            ->assertOk();

        $this->assertSame($expectedSha, $done->json('data.artifact.sha256_digest'));
    }

    public function test_monorepo_auto_detection_agent_initiated_pairing_and_13_section_project_endpoints(): void
    {
        // Build a monorepo archive with frontend/ (Vue.js) + backend/ (Python FastAPI + PostgreSQL & Redis hints)
        $monoZip = FixtureArchiveBuilder::createZipFromMap([
            'frontend/package.json' => json_encode([
                'name' => 'mono-web',
                'dependencies' => ['vue' => '^3.5.0'],
                'devDependencies' => ['vite' => '^6.0.0', '@vitejs/plugin-vue' => '^5.2.0'],
                'scripts' => ['build' => 'vite build'],
            ]),
            'frontend/index.html' => '<!doctype html><div id="app"></div>',
            'backend/requirements.txt' => "fastapi==0.115.0\nuvicorn==0.32.0\npsycopg2-binary==2.9.9\nredis==5.2.0\n",
            'backend/main.py' => "from fastapi import FastAPI\napp = FastAPI()\n",
        ]);
        $bytes = (string) file_get_contents($monoZip);
        @unlink($monoZip);
        $sha = hash('sha256', $bytes);

        // Test Agent-Initiated Pairing Flow (POST /api/v1/agent-sessions/request -> pre-approval blocked -> Owner approve -> Exchange -> services:write)
        $pairReq = $this->postJson('/api/v1/agent-sessions/request', [
            'project_id' => $this->projectId,
            'label' => 'Autonomous V2 Coding Agent',
        ])->assertCreated();

        $sessionId = $pairReq->json('data.session_id');
        $pairingCode = $pairReq->json('data.pairing_code');
        $this->assertSame('pending_approval', $pairReq->json('data.status'));
        $this->assertNotEmpty($pairingCode);

        // Exchange BEFORE customer approval must be rejected!
        $this->postJson('/api/v1/agent-sessions/exchange', [
            'session_id' => $sessionId,
            'pairing_code' => $pairingCode,
        ])->assertStatus(409);

        // Customer approves pairing in dashboard
        $this->withToken($this->ownerToken)
            ->postJson("/api/v1/agent-sessions/{$sessionId}/approve")
            ->assertOk();

        // Agent exchanges pairing code for short-lived project-scoped access token including services:write
        $exchanged = $this->postJson('/api/v1/agent-sessions/exchange', [
            'session_id' => $sessionId,
            'pairing_code' => $pairingCode,
        ])->assertOk();
        $agentAccessToken = $exchanged->json('data.access_token');
        $this->assertContains('services:write', $exchanged->json('data.scopes'));

        // Agent provisions managed PostgreSQL & Redis within plan quota using services:write scope
        $this->withToken($agentAccessToken)
            ->postJson("/api/v1/projects/{$this->projectId}/databases", [
                'engine' => 'postgresql',
                'name' => 'primary_pg',
            ])->assertCreated();

        $this->withToken($agentAccessToken)
            ->postJson("/api/v1/projects/{$this->projectId}/databases", [
                'engine' => 'redis',
                'name' => 'cache_redis',
            ])->assertCreated();

        // Agent uploads monorepo ZIP & triggers analysis
        $uAuth = $this->withToken($agentAccessToken)
            ->postJson("/api/v1/projects/{$this->projectId}/uploads", ['size_bytes' => strlen($bytes), 'sha256' => $sha])
            ->assertCreated();
        $pPath = $this->relativeUrl($uAuth->json('data.upload_url'));
        $this->call('PUT', $pPath, [], [], [], ['CONTENT_TYPE' => 'application/zip'], $bytes)->assertOk();
        $art = $this->withToken($agentAccessToken)
            ->postJson("/api/v1/uploads/{$uAuth->json('data.upload_id')}/complete", ['sha256' => $sha])
            ->assertOk();

        $analysis = $this->withToken($agentAccessToken)
            ->postJson("/api/v1/projects/{$this->projectId}/analyses", ['artifact_id' => $art->json('data.artifact.id')])
            ->assertStatus(202);

        $this->assertTrue((bool) $analysis->json('data.is_monorepo'));
        $this->assertGreaterThanOrEqual(2, count((array) $analysis->json('data.detected_services')));

        // Agent CANNOT delete the project (human owner/admin only!)
        $this->withToken($agentAccessToken)
            ->deleteJson("/api/v1/projects/{$this->projectId}")
            ->assertStatus(403);

        // Verify 13-section project API endpoints respond with real data
        $this->withToken($this->ownerToken)->getJson("/api/v1/projects/{$this->projectId}")->assertOk();
        $this->withToken($this->ownerToken)->getJson("/api/v1/projects/{$this->projectId}/services")->assertOk()
            ->assertJsonCount(2, 'data.data_services');
        $this->withToken($this->ownerToken)->getJson("/api/v1/projects/{$this->projectId}/volumes")->assertOk();
        $this->withToken($this->ownerToken)->getJson("/api/v1/projects/{$this->projectId}/metrics?refresh=1")->assertOk();
        $this->withToken($this->ownerToken)->getJson("/api/v1/projects/{$this->projectId}/security")->assertOk();
        $this->withToken($this->ownerToken)->patchJson("/api/v1/projects/{$this->projectId}", [
            'name' => 'Renamed Monorepo V2',
            'cpu_limit_millicores' => 1500,
            'auto_rollback_enabled' => true,
        ])->assertOk()->assertJsonPath('data.cpu_limit_millicores', 1500);
    }

    public function test_concurrent_build_limiter_and_multi_server_management_protect_host_stability(): void
    {
        $server = Server::query()->firstOrFail();
        $server->update([
            'max_concurrent_builds' => 1,
            'active_builds' => 1, // Simulate 1 build currently occupying the single build slot
            'use_live_host_telemetry' => false,
        ]);

        // Second concurrent build attempt is immediately throttled with 429 SERVER_CAPACITY_GUARDRAIL_TRIGGERED
        $zip = FixtureArchiveBuilder::createZipFromMap(['index.html' => '<h1>Concurrency Test</h1>']);
        $bytes = (string) file_get_contents($zip);
        @unlink($zip);
        $sha = hash('sha256', $bytes);

        $uAuth = $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/uploads", ['size_bytes' => strlen($bytes), 'sha256' => $sha])
            ->assertCreated();
        $this->call('PUT', $this->relativeUrl($uAuth->json('data.upload_url')), [], [], [], ['CONTENT_TYPE' => 'application/zip'], $bytes)->assertOk();
        $artId = $this->withToken($this->ownerToken)
            ->postJson("/api/v1/uploads/{$uAuth->json('data.upload_id')}/complete", ['sha256' => $sha])
            ->assertOk()->json('data.artifact.id');

        $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/deployments", [
                'artifact_id' => $artId,
                'idempotency_key' => 'idem-concurrent-blocked',
            ])->assertStatus(429)
            ->assertJsonPath('error.code', 'SERVER_CAPACITY_GUARDRAIL_TRIGGERED');

        // Once the active build finishes (active_builds = 0), deployment succeeds AND releases its build slot back to 0!
        $server->update(['active_builds' => 0]);

        $dep = $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/deployments", [
                'artifact_id' => $artId,
                'idempotency_key' => 'idem-concurrent-allowed',
            ])->assertStatus(202);

        $this->assertSame('LIVE', $dep->json('data.state'));
        $this->assertSame(0, $server->fresh()->active_builds);

        // Multi-server registration & build cache pruning endpoints
        $this->withToken($this->adminToken)
            ->postJson('/api/v1/admin/servers', [
                'name' => 'secondary-eu-worker-02',
                'role' => 'build_node',
                'endpoint_url' => 'https://worker02.deploypilot.internal',
                'total_vcpu' => 8,
                'total_ram_mb' => 16384,
                'max_concurrent_builds' => 2,
            ])->assertCreated()
            ->assertJsonPath('data.max_concurrent_builds', 2);

        $this->withToken($this->adminToken)
            ->postJson("/api/v1/admin/servers/{$server->id}/prune-cache")
            ->assertOk();
    }

    private function relativeUrl(string $fullUrl): string
    {
        $parsed = parse_url($fullUrl);

        return ($parsed['path'] ?? '').(isset($parsed['query']) ? '?'.$parsed['query'] : '');
    }
}
