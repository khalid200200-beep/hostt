<?php

declare(strict_types=1);

namespace App\Infrastructure\Queue;

use App\Domain\Deployments\DeploymentService;
use App\Models\Deployment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ExecuteDeploymentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 300;

    public function __construct(
        public readonly string $deploymentId
    ) {
        $this->onQueue('deployments');
    }

    public function handle(DeploymentService $deploymentService): void
    {
        $deployment = Deployment::query()->find($this->deploymentId);
        if (! $deployment || $deployment->isTerminal()) {
            return;
        }

        $deploymentService->executeQueuedDeployment($deployment);
    }
}
