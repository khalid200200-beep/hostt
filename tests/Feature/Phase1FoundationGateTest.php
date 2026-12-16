<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantMember;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Phase1FoundationGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
    }

    public function test_customer_registration_creates_isolated_tenant_and_trial_subscription(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Ahmad Test',
            'email' => 'ahmad@test.invalid',
            'password' => 'StrongPass#2026!',
            'locale' => 'ar',
            'plan_code' => 'starter',
        ]);

        $response->assertCreated()
            ->assertHeader('X-Request-Id')
            ->assertJsonStructure([
                'request_id',
                'data' => [
                    'user' => ['id', 'email', 'locale', 'current_tenant_id'],
                    'access_token',
                    'token_type',
                ],
            ]);

        $tenantId = $response->json('data.user.current_tenant_id');
        $this->assertDatabaseHas('tenants', ['id' => $tenantId, 'status' => 'active']);
        $this->assertDatabaseHas('subscriptions', ['tenant_id' => $tenantId, 'status' => 'trial_analysis']);
    }

    public function test_tenant_isolation_prevents_customer_a_from_reading_or_spoofing_customer_b(): void
    {
        $regA = $this->postJson('/api/v1/auth/register', [
            'name' => 'Tenant A Owner',
            'email' => 'owner-a@test.invalid',
            'password' => 'StrongPass#2026!',
            'plan_code' => 'developer',
        ])->assertCreated();
        $tokenA = $regA->json('data.access_token');
        $tenantAId = $regA->json('data.user.current_tenant_id');

        $regB = $this->postJson('/api/v1/auth/register', [
            'name' => 'Tenant B Owner',
            'email' => 'owner-b@test.invalid',
            'password' => 'StrongPass#2026!',
            'plan_code' => 'developer',
        ])->assertCreated();
        $tokenB = $regB->json('data.access_token');
        $tenantBId = $regB->json('data.user.current_tenant_id');

        // Customer B creates a project
        $projectBResp = $this->withToken($tokenB)->postJson('/api/v1/projects', [
            'name' => 'Private App B',
            'deploy_method' => 'zip',
        ])->assertCreated();
        $projectBId = $projectBResp->json('data.id');

        // Customer A attempts to read Customer B's project -> strictly 403 Forbidden
        $this->withToken($tokenA)
            ->getJson("/api/v1/projects/{$projectBId}")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_PROJECT_ACCESS');

        // Customer A attempts to spoof tenant_id in POST /projects payload -> spoofed tenant_id is ignored
        $projectAResp = $this->withToken($tokenA)->postJson('/api/v1/projects', [
            'name' => 'Spoof Attempt Project',
            'tenant_id' => $tenantBId,
        ])->assertCreated();

        $this->assertSame($tenantAId, $projectAResp->json('data.tenant_id'));
        $this->assertNotSame($tenantBId, $projectAResp->json('data.tenant_id'));
    }

    public function test_rbac_viewer_role_cannot_create_projects_and_plan_quota_is_enforced(): void
    {
        $reg = $this->postJson('/api/v1/auth/register', [
            'name' => 'Starter Owner',
            'email' => 'starter@test.invalid',
            'password' => 'StrongPass#2026!',
            'plan_code' => 'starter', // max_projects = 1
        ])->assertCreated();

        $ownerToken = $reg->json('data.access_token');
        $tenantId = $reg->json('data.user.current_tenant_id');

        // Add a read-only viewer to the same workspace
        $viewer = User::query()->create([
            'name' => 'Read Only Viewer',
            'email' => 'viewer@test.invalid',
            'password' => 'StrongPass#2026!',
            'current_tenant_id' => $tenantId,
            'status' => 'active',
        ]);
        TenantMember::query()->create([
            'tenant_id' => $tenantId,
            'user_id' => $viewer->id,
            'role' => 'viewer',
        ]);

        // Viewer cannot create projects
        $this->actingAs($viewer)
            ->postJson('/api/v1/projects', ['name' => 'Unauthorized Viewer App'])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_TENANT_ROLE');

        // Owner creates 1st project on Starter plan -> allowed
        $first = $this->withToken($ownerToken)
            ->postJson('/api/v1/projects', ['name' => 'First Starter App'])
            ->assertCreated();

        // Viewer CAN read the project within their workspace
        $this->actingAs($viewer)
            ->getJson('/api/v1/projects/'.$first->json('data.id'))
            ->assertOk();

        // Owner tries to create 2nd project on Starter plan (max_projects = 1) -> 429 Quota Exceeded
        $this->withToken($ownerToken)
            ->postJson('/api/v1/projects', ['name' => 'Second Starter App'])
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'PLAN_PROJECT_QUOTA_EXCEEDED');

        // Suspended workspace blocks access immediately
        Tenant::query()->where('id', $tenantId)->update(['status' => 'suspended']);
        $this->withToken($ownerToken)
            ->getJson('/api/v1/projects/'.$first->json('data.id'))
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'TENANT_SUSPENDED');
    }
}
