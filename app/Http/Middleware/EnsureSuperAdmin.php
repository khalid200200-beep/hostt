<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Identity\AuthContext;
use App\Domain\Security\ApiProblemException;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSuperAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        if (! ($user instanceof User) && app()->bound(AuthContext::class)) {
            $user = app(AuthContext::class)->user();
        }

        if (! ($user instanceof User) || ! $user->isSuperAdmin()) {
            if ($request->expectsJson() || $request->is('api/*')) {
                throw new ApiProblemException(403, 'ADMIN_REQUIRED', 'Platform administrator privileges are required.');
            }

            abort(403, 'Platform administrator privileges are required.');
        }

        return $next($request);
    }
}
