<?php

declare(strict_types=1);

namespace App\Domain\Identity;

use App\Domain\Security\AuditLogger;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TenantRegistrationService
{
    public function __construct(
        private readonly AuditLogger $auditLogger
    ) {}

    public function registerCustomer(
        string $name,
        string $email,
        string $password,
        string $locale = 'ar',
        ?string $workspaceName = null,
        ?string $planCode = null,
    ): User {
        return DB::transaction(function () use ($name, $email, $password, $locale, $workspaceName, $planCode) {
            $user = User::query()->create([
                'name' => $name,
                'email' => strtolower(trim($email)),
                'password' => $password,
                'locale' => in_array($locale, ['ar', 'en'], true) ? $locale : 'ar',
                'ui_mode' => 'beginner',
                'is_super_admin' => false,
                'status' => 'active',
            ]);

            $tenantTitle = $workspaceName ?: ($name.' Workspace');
            $baseSlug = Str::slug($tenantTitle) ?: 'workspace';
            $slug = $baseSlug.'-'.strtolower(Str::random(6));

            $tenant = Tenant::query()->create([
                'name' => $tenantTitle,
                'slug' => $slug,
                'owner_user_id' => $user->id,
                'status' => 'active',
            ]);

            TenantMember::query()->create([
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
                'role' => 'owner',
            ]);

            $user->update(['current_tenant_id' => $tenant->id]);

            $plan = Plan::query()
                ->where('code', $planCode ?: 'starter')
                ->first() ?? Plan::query()->orderBy('price_monthly_sar')->first();

            if ($plan) {
                // Starts in trial_analysis: allows project creation and ZIP/manifest analysis before paid runtime activation.
                Subscription::query()->create([
                    'tenant_id' => $tenant->id,
                    'plan_id' => $plan->id,
                    'status' => 'trial_analysis',
                    'provider' => 'sandbox',
                    'current_period_start' => now(),
                    'current_period_end' => now()->addDays(14),
                ]);
            }

            $this->auditLogger->record(
                action: 'identity.registered',
                targetType: 'tenant',
                targetId: $tenant->id,
                tenantId: $tenant->id,
                actorType: 'user',
                actorId: (string) $user->id,
                metadata: ['locale' => $user->locale, 'plan_code' => $plan?->code]
            );

            return $user->fresh();
        });
    }
}
