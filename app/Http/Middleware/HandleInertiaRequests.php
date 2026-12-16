<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        /** @var User|null $user */
        $user = $request->user();
        $tenant = $user?->resolveActiveTenant();
        $subscription = $tenant?->activeSubscription()->with('plan')->first();

        $webApiToken = null;
        if ($user && $user->status === 'active') {
            $webApiToken = $request->session()->get('dp_web_api_token');
            if (! is_string($webApiToken) || ! str_starts_with($webApiToken, 'dp_usr_')) {
                $webApiToken = 'dp_usr_'.\Illuminate\Support\Str::random(40);
                $request->session()->put('dp_web_api_token', $webApiToken);
            }
            \Illuminate\Support\Facades\Cache::put('dp_usr_token:'.hash('sha256', $webApiToken), $user->id, now()->addHours(2));
        }

        return [
            ...parent::share($request),
            'csrf_token' => csrf_token(),
            'locale' => $user?->locale ?? $request->session()->get('locale', 'ar'),
            'uiMode' => $user?->ui_mode ?? $request->session()->get('ui_mode', 'beginner'),
            'auth' => [
                'api_token' => $webApiToken,
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'email_verified_at' => $user->email_verified_at?->toIso8601String(),
                    'is_super_admin' => $user->isSuperAdmin(),
                    'locale' => $user->locale,
                    'ui_mode' => $user->ui_mode,
                ] : null,
                'tenant' => $tenant ? [
                    'id' => $tenant->id,
                    'name' => $tenant->name,
                    'slug' => $tenant->slug,
                    'status' => $tenant->status,
                ] : null,
                'subscription' => $subscription ? [
                    'id' => $subscription->id,
                    'status' => $subscription->status,
                    'plan' => $subscription->plan,
                ] : null,
            ],
            'platform' => [
                'provider' => config('deploypilot.deployment_provider', 'mock'),
                'billing_mode' => config('deploypilot.billing.mode', 'sandbox'),
                'dns_mode' => config('deploypilot.dns.mode', 'sandbox'),
                'ai_provider' => config('deploypilot.ai.provider', 'mock'),
                'apps_domain' => config('deploypilot.apps_base_domain', 'apps.deploypilot.local'),
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
        ];
    }
}
