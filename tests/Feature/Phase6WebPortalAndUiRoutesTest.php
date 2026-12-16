<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Phase6WebPortalAndUiRoutesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
    }

    public function test_public_landing_and_contract_documentation_routes_render_cleanly(): void
    {
        $this->get('/')->assertOk()->assertSee('DeployPilot');
        $this->get('/docs/openapi')->assertOk();
        $this->get('/contracts/openapi.yaml')->assertOk()->assertSee('openapi: 3.1.0');
        $this->get('/contracts/manifest.schema.json')->assertOk()->assertSee('deploypilot.json');
    }

    public function test_web_registration_rtl_ltr_preferences_project_workspace_and_admin_guard(): void
    {
        // Register through Web form
        $this->post('/register', [
            'name' => 'Sara Web Builder',
            'email' => 'sara-web@test.invalid',
            'password' => 'StrongPass#2026!',
            'password_confirmation' => 'StrongPass#2026!',
            'plan_code' => 'developer',
        ])->assertRedirect('/dashboard');

        $this->assertAuthenticated();
        $this->get('/dashboard')->assertOk();
        $this->get('/projects/create')->assertOk();

        // Switch locale to English LTR & Advanced UI Mode
        $this->patch('/preferences', [
            'locale' => 'en',
            'ui_mode' => 'advanced',
        ])->assertRedirect();

        $user = User::query()->where('email', 'sara-web@test.invalid')->firstOrFail();
        $this->assertSame('en', $user->locale);
        $this->assertSame('advanced', $user->ui_mode);

        // Regular customer cannot access /admin web route -> 403
        $this->get('/admin')->assertStatus(403);

        // Promote to Super Admin -> /admin renders 200 OK
        $user->update(['is_super_admin' => true]);
        $this->actingAs($user->fresh())->get('/admin')->assertOk();
    }
}
