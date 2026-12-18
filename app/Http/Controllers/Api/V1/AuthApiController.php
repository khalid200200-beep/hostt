<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Identity\AuthContext;
use App\Domain\Identity\TenantRegistrationService;
use App\Domain\Security\ApiProblemException;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AuthApiController extends Controller
{
    public function __construct(
        private readonly TenantRegistrationService $registrationService
    ) {}

    public function register(Request $request): JsonResponse
    {
        $policy = \App\Models\PlatformSetting::getValue('security_policy', ['registration_mode' => 'public']);
        if (($policy['registration_mode'] ?? 'public') === 'operator_only') {
            throw new ApiProblemException(403, 'REGISTRATION_LOCKED_OPERATOR_ONLY', 'Public account registration is disabled on this operator-private instance.');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190', 'unique:users,email'],
            'password' => ['required', 'string', 'min:10', 'max:128'],
            'locale' => ['sometimes', 'string', 'in:ar,en'],
            'workspace_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'plan_code' => ['sometimes', 'nullable', 'string', 'exists:plans,code'],
        ]);

        $user = $this->registrationService->registerCustomer(
            name: $validated['name'],
            email: $validated['email'],
            password: $validated['password'],
            locale: $validated['locale'] ?? 'ar',
            workspaceName: $validated['workspace_name'] ?? null,
            planCode: $validated['plan_code'] ?? null,
        );

        $rawToken = 'dp_usr_'.Str::random(40);
        Cache::put('dp_usr_token:'.hash('sha256', $rawToken), $user->id, now()->addHours(4));

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'locale' => $user->locale,
                    'current_tenant_id' => $user->current_tenant_id,
                ],
                'access_token' => $rawToken,
                'token_type' => 'Bearer',
                'expires_in_seconds' => 14400,
            ],
        ], 201);
    }

    public function issueToken(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::query()->where('email', strtolower(trim($validated['email'])))->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            throw new ApiProblemException(401, 'INVALID_CREDENTIALS', 'Invalid email or password.');
        }

        if ($user->status !== 'active') {
            throw new ApiProblemException(403, 'ACCOUNT_SUSPENDED', 'User account is suspended.');
        }

        $rawToken = 'dp_usr_'.Str::random(40);
        Cache::put('dp_usr_token:'.hash('sha256', $rawToken), $user->id, now()->addHours(4));

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'access_token' => $rawToken,
                'token_type' => 'Bearer',
                'expires_in_seconds' => 14400,
                'tenant_id' => $user->resolveActiveTenant()?->id,
            ],
        ]);
    }

    public function me(Request $request, AuthContext $ctx): JsonResponse
    {
        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'principal_type' => $ctx->isAgent() ? 'agent_token' : 'user',
                'tenant_id' => $ctx->tenant()?->id,
                'user' => $ctx->user() ? [
                    'id' => $ctx->user()->id,
                    'name' => $ctx->user()->name,
                    'email' => $ctx->user()->email,
                    'locale' => $ctx->user()->locale,
                ] : null,
                'agent_scope' => $ctx->agentToken() ? [
                    'project_id' => $ctx->agentToken()->project_id,
                    'scopes' => $ctx->agentToken()->scopes,
                    'expires_at' => $ctx->agentToken()->expires_at?->toIso8601String(),
                ] : null,
            ],
        ]);
    }
}
