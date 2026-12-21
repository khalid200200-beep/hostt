<?php

declare(strict_types=1);

namespace App\Providers;

use App\Infrastructure\Providers\DeploymentProviderInterface;
use App\Infrastructure\Providers\IsolatedWorkerDockerProvider;
use App\Infrastructure\Providers\MockDeploymentProvider;
use App\Infrastructure\Providers\RealDockerDeploymentProvider;
use App\Models\Project;
use App\Policies\ProjectPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(DeploymentProviderInterface::class, function ($app) {
            $driver = (string) config('deploypilot.deployment_provider', 'mock');

            if ($driver === 'real_docker') {
                return $app->make(RealDockerDeploymentProvider::class);
            }

            if ($driver === 'isolated_worker' && class_exists(IsolatedWorkerDockerProvider::class)) {
                return $app->make(IsolatedWorkerDockerProvider::class);
            }

            return $app->make(MockDeploymentProvider::class);
        });

        $this->app->bind(
            \App\Infrastructure\AI\AIProviderInterface::class,
            \App\Infrastructure\AI\ConfigurableAIProvider::class
        );

        $this->app->bind(
            \App\Domain\Domains\DnsTxtResolverInterface::class,
            \App\Domain\Domains\ConfigurableDnsTxtResolver::class
        );

        $this->app->bind(
            \App\Domain\Domains\AcmeCertificateServiceInterface::class,
            \App\Domain\Domains\ConfigurableAcmeCertificateService::class
        );
    }

    public function boot(): void
    {
        if (str_starts_with((string) config('app.url'), 'https://')) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }

        Gate::policy(Project::class, ProjectPolicy::class);

        RateLimiter::for('api-v1', function (Request $request) {
            $key = $request->bearerToken()
                ? hash('sha256', (string) $request->bearerToken())
                : ($request->user()?->id ?? $request->ip());

            return Limit::perMinute(120)->by((string) $key);
        });

        RateLimiter::for('agent-exchange', function (Request $request) {
            return Limit::perMinute(15)->by((string) $request->ip());
        });

        RateLimiter::for('project-restart', function (Request $request) {
            $projectId = (string) ($request->route('project')?->id ?? $request->route('project') ?? $request->ip());

            return Limit::perMinute(5)->by($projectId);
        });
    }
}
