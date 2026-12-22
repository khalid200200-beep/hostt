<?php

declare(strict_types=1);

use App\Domain\Security\ApiProblemException;
use App\Http\Middleware\AttachRequestId;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ResolveApiAuthContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->append(AttachRequestId::class);

        $middleware->web(append: [
            HandleInertiaRequests::class,
        ]);

        $middleware->alias([
            'dp.auth' => ResolveApiAuthContext::class,
            'dp.admin' => EnsureSuperAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            $requestId = (string) ($request->attributes->get('request_id') ?? 'req_unknown');

            if ($e instanceof ApiProblemException) {
                return response()->json([
                    'request_id' => $requestId,
                    'error' => array_filter([
                        'code' => $e->errorCode,
                        'message' => $e->getMessage(),
                        'details' => $e->details,
                    ], fn ($v) => $v !== null),
                ], $e->httpStatus)->header('X-Request-Id', $requestId);
            }

            if ($e instanceof ValidationException) {
                return response()->json([
                    'request_id' => $requestId,
                    'error' => [
                        'code' => 'VALIDATION_ERROR',
                        'message' => $e->getMessage(),
                        'details' => $e->errors(),
                    ],
                ], 422)->header('X-Request-Id', $requestId);
            }

            if ($e instanceof AuthenticationException) {
                return response()->json([
                    'request_id' => $requestId,
                    'error' => [
                        'code' => 'UNAUTHENTICATED',
                        'message' => 'Authentication is required.',
                    ],
                ], 401)->header('X-Request-Id', $requestId);
            }

            if ($e instanceof AuthorizationException) {
                return response()->json([
                    'request_id' => $requestId,
                    'error' => [
                        'code' => 'FORBIDDEN',
                        'message' => $e->getMessage() ?: 'This action is unauthorized.',
                    ],
                ], 403)->header('X-Request-Id', $requestId);
            }

            if ($e instanceof ModelNotFoundException || $e instanceof NotFoundHttpException) {
                return response()->json([
                    'request_id' => $requestId,
                    'error' => [
                        'code' => 'RESOURCE_NOT_FOUND',
                        'message' => 'The requested resource was not found.',
                    ],
                ], 404)->header('X-Request-Id', $requestId);
            }

            if ($e instanceof ThrottleRequestsException) {
                return response()->json([
                    'request_id' => $requestId,
                    'error' => [
                        'code' => 'RATE_LIMIT_EXCEEDED',
                        'message' => 'Too many requests. Please slow down.',
                    ],
                ], 429)->header('X-Request-Id', $requestId);
            }

            return null;
        });
    })->create();
