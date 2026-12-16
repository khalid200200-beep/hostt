<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Models\Subscription;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\FixtureArchiveBuilder;
use Tests\TestCase;

class DualPathParityAndLaravelMigrationPolicyTest extends TestCase
{
    use RefreshDatabase;

    private string $ownerToken;

    private string $tenantId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(PlanSeeder::class);

        $reg = $this->postJson('/api/v1/auth/register', [
            'name' => 'Parity Owner',
            'email' => 'parity@test.invalid',
            'password' => 'StrongPass#2026!',
            'plan_code' => 'business',
        ])->assertCreated();

        $this->ownerToken = $reg->json('data.access_token');
        $this->tenantId = $reg->json('data.user.current_tenant_id');
        Subscription::query()->where('tenant_id', $this->tenantId)->update(['status' => 'active']);
    }

    public function test_agent_deploy_and_zip_deploy_produce_unified_artifacts_and_reach_live_via_same_state_machine(): void
    {
        $project = $this->withToken($this->ownerToken)
            ->postJson('/api/v1/projects', ['name' => 'Dual Path Project', 'deploy_method' => 'agent'])
            ->assertCreated()
            ->json('data');
        $projectId = $project['id'];

        // Path 1: Agent Deploy (Pairing -> Approval -> One-time Exchange -> Upload -> Analysis -> Deploy -> LIVE)
        $sess = $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$projectId}/agent-sessions")
            ->assertCreated();
        $sessionId = $sess->json('data.session.id');
        $pairCode = $sess->json('data.pairing_code');

        $this->withToken($this->ownerToken)->postJson("/api/v1/agent-sessions/{$sessionId}/approve")->assertOk();
        $agentToken = (string) $this->postJson('/api/v1/agent-sessions/exchange', [
            'session_id' => $sessionId,
            'pairing_code' => $pairCode,
        ])->assertOk()->json('data.access_token');

        $zipPath = FixtureArchiveBuilder::buildValidFixtureZip('nextjs');
        $bytes = (string) file_get_contents($zipPath);
        $sha = hash('sha256', $bytes);
        @unlink($zipPath);

        $agentArtifact = $this->uploadWithToken($agentToken, $projectId, $bytes, $sha);
        $this->assertSame('agent_upload', $agentArtifact['source_type']);
        $this->assertSame($sha, $agentArtifact['sha256_digest']);

        $agentDeploy = $this->withToken($agentToken)
            ->postJson("/api/v1/projects/{$projectId}/deployments", [
                'artifact_id' => $agentArtifact['id'],
                'idempotency_key' => 'agent-path-v1',
            ])->assertStatus(202);
        $this->assertSame('LIVE', $agentDeploy->json('data.state'));
        $this->assertSame(1, $agentDeploy->json('data.release.version_number'));

        // Path 2: Customer Dashboard ZIP Deploy on the exact same project -> produces identical Artifact schema & v2 LIVE release
        $customerArtifact = $this->uploadWithToken($this->ownerToken, $projectId, $bytes, $sha);
        $this->assertSame('zip_upload', $customerArtifact['source_type']);
        $this->assertSame($sha, $customerArtifact['sha256_digest']);

        $zipDeploy = $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$projectId}/deployments", [
                'artifact_id' => $customerArtifact['id'],
                'idempotency_key' => 'zip-path-v2',
            ])->assertStatus(202);
        $this->assertSame('LIVE', $zipDeploy->json('data.state'));
        $this->assertSame(2, $zipDeploy->json('data.release.version_number'));
    }

    public function test_laravel_mysql_migration_policy_requires_explicit_approval_and_verified_backup_before_live_update(): void
    {
        $projectId = $this->withToken($this->ownerToken)
            ->postJson('/api/v1/projects', ['name' => 'Laravel Policy App', 'deploy_method' => 'zip'])
            ->assertCreated()
            ->json('data.id');

        // Provision MySQL database (automatically injects encrypted DB_HOST, DB_DATABASE, DB_USERNAME, DB_PASSWORD)
        $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$projectId}/databases", ['engine' => 'mysql', 'name' => 'main'])
            ->assertCreated();

        // Supply APP_KEY
        $this->withToken($this->ownerToken)
            ->putJson("/api/v1/projects/{$projectId}/environment/APP_KEY", ['value' => 'base64:SyntheticAppKeyForTestingOnly123456='])
            ->assertOk();

        $zip = FixtureArchiveBuilder::buildValidFixtureZip('laravel-mysql');
        $bytes = (string) file_get_contents($zip);
        $sha = hash('sha256', $bytes);
        @unlink($zip);

        $artifact = $this->uploadWithToken($this->ownerToken, $projectId, $bytes, $sha);

        // 1. Attempt deployment WITHOUT approve_db_migrations -> 409 DB_MIGRATION_APPROVAL_REQUIRED
        $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$projectId}/deployments", [
                'artifact_id' => $artifact['id'],
                'idempotency_key' => 'laravel-no-approval',
                'approve_db_migrations' => false,
            ])->assertStatus(409)->assertJsonPath('error.code', 'DB_MIGRATION_APPROVAL_REQUIRED');

        // 2. Initial v1 deployment WITH approve_db_migrations=true -> LIVE
        $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$projectId}/deployments", [
                'artifact_id' => $artifact['id'],
                'idempotency_key' => 'laravel-v1-approved',
                'approve_db_migrations' => true,
            ])->assertStatus(202)->assertJsonPath('data.state', 'LIVE');

        // 3. Updating a LIVE Laravel app with migrations WITHOUT a recent BackupRecord -> 409 DB_BACKUP_REQUIRED_BEFORE_MIGRATION
        $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$projectId}/deployments", [
                'artifact_id' => $artifact['id'],
                'idempotency_key' => 'laravel-v2-no-backup',
                'approve_db_migrations' => true,
            ])->assertStatus(409)->assertJsonPath('error.code', 'DB_BACKUP_REQUIRED_BEFORE_MIGRATION');

        // 4. Create encrypted backup -> v2 update with migrations now succeeds!
        $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$projectId}/backups", ['scope' => 'project_db'])
            ->assertCreated();

        $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$projectId}/deployments", [
                'artifact_id' => $artifact['id'],
                'idempotency_key' => 'laravel-v2-with-backup',
                'approve_db_migrations' => true,
            ])->assertStatus(202)->assertJsonPath('data.state', 'LIVE');
    }

    /**
     * @return array<string, mixed>
     */
    private function uploadWithToken(string $token, string $projectId, string $bytes, string $sha): array
    {
        $auth = $this->withToken($token)
            ->postJson("/api/v1/projects/{$projectId}/uploads", [
                'size_bytes' => strlen($bytes),
                'sha256' => $sha,
            ])->assertCreated();

        $uploadUrl = $auth->json('data.upload_url');
        $rel = parse_url($uploadUrl, PHP_URL_PATH).'?'.parse_url($uploadUrl, PHP_URL_QUERY);
        $this->call('PUT', $rel, [], [], [], ['CONTENT_TYPE' => 'application/zip'], $bytes)->assertOk();

        return (array) $this->withToken($token)
            ->postJson('/api/v1/uploads/'.$auth->json('data.upload_id').'/complete', ['sha256' => $sha])
            ->assertOk()
            ->json('data.artifact');
    }
}
