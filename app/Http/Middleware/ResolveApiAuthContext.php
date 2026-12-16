<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Identity\AuthContext;
use App\Domain\Security\ApiProblemException;
use App\Models\AccessToken;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class ResolveApiAuthContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $bearer = $request->bearerToken();

        if (is_string($bearer) && $bearer !== '') {
            if (str_starts_with($bearer, 'dp_agt_')) {
                $hash = hash('sha256', $bearer);
                $token = AccessToken::query()
                    ->with(['tenant', 'agentSession'])
                    ->where('token_hash', $hash)
                    ->first();

                if ($token === null || ! $token->isValid()) {
                    throw new ApiProblemException(401, 'INVALID_OR_EXPIRED_TOKEN', 'Agent access token is invalid, expired, or revoked.');
                }

                $token->forceFill(['last_used_at' => now()])->saveQuietly();
                $ctx = AuthContext::forAgentToken($token);
                app()->instance(AuthContext::class, $ctx);
                $request->attributes->set('auth_context', $ctx);

                return $next($request);
            }

            if (str_starts_with($bearer, 'dp_usr_')) {
                $hash = hash('sha256', $bearer);
                $userId = Cache::get('dp_usr_token:'.$hash);
                $user = $userId ? User::query()->find($userId) : null;

                if ($user === null || $user->status !== 'active') {
                    throw new ApiProblemException(401, 'INVALID_USER_TOKEN', 'User session token is invalid or expired.');
                }

                $ctx = AuthContext::forUser($user);
                app()->instance(AuthContext::class, $ctx);
                $request->attributes->set('auth_context', $ctx);

                return $next($request);
            }

            throw new ApiProblemException(401, 'UNRECOGNIZED_TOKEN_FORMAT', 'Unrecognized bearer token prefix.');
        }

        /** @var User|null $sessionUser */
        $sessionUser = Auth::guard('web')->user() ?? $request->user();
        if ($sessionUser instanceof User) {
            if ($sessionUser->status !== 'active') {
                throw new ApiProblemException(403, 'ACCOUNT_SUSPENDED', 'User account is suspended.');
            }
            $ctx = AuthContext::forUser($sessionUser);
            app()->instance(AuthContext::class, $ctx);
            $request->attributes->set('auth_context', $ctx);

            return $next($request);
        }

        throw new ApiProblemException(401, 'UNAUTHENTICATED', 'Authentication credentials were not provided.');
    }
}
