<?php

declare(strict_types=1);

namespace App\Domain\Deployments;

use App\Domain\Security\ApiProblemException;
use App\Domain\Security\SecretRedactor;
use App\Models\Deployment;
use App\Models\DeploymentEvent;

class DeploymentStateMachine
{
    /**
     * Exact unified deployment lifecycle states and allowed transitions per Spec Section 6.
     *
     * @var array<string, array<int, string>>
     */
    private const ALLOWED_TRANSITIONS = [
        'CREATED' => ['UPLOADING', 'QUARANTINED', 'VALIDATING', 'READY', 'QUEUED', 'ROLLING_BACK', 'CANCELLED', 'FAILED'],
        'UPLOADING' => ['QUARANTINED', 'FAILED', 'CANCELLED'],
        'QUARANTINED' => ['VALIDATING', 'FAILED', 'CANCELLED'],
        'VALIDATING' => ['ANALYZING', 'FAILED', 'CANCELLED'],
        'ANALYZING' => ['NEEDS_CONFIGURATION', 'READY', 'FAILED', 'CANCELLED'],
        'NEEDS_CONFIGURATION' => ['READY', 'CANCELLED', 'FAILED'],
        'READY' => ['QUEUED', 'CANCELLED', 'FAILED'],
        'QUEUED' => ['BUILDING', 'ROLLING_BACK', 'CANCELLED', 'FAILED'],
        'BUILDING' => ['SCANNING', 'FAILED', 'CANCELLED'],
        'SCANNING' => ['STARTING', 'FAILED', 'CANCELLED'],
        'ROLLING_BACK' => ['STARTING', 'FAILED', 'CANCELLED'],
        'STARTING' => ['HEALTH_CHECK', 'FAILED', 'CANCELLED'],
        'HEALTH_CHECK' => ['LIVE', 'FAILED', 'CANCELLED'],
        'LIVE' => ['SUSPENDED', 'ROLLING_BACK'],
        'FAILED' => [],
        'CANCELLED' => [],
        'SUSPENDED' => ['LIVE'],
    ];

    public function __construct(
        private readonly SecretRedactor $redactor
    ) {}

    /**
     * @param  array<int, string>  $projectSecrets
     */
    public function transition(
        Deployment $deployment,
        string $toState,
        string $message,
        string $phase = 'lifecycle',
        string $level = 'info',
        array $projectSecrets = [],
    ): Deployment {
        $fromState = $deployment->state;

        if ($fromState === $toState) {
            $this->appendLog($deployment, $phase, $level, $message, $projectSecrets, $fromState, $toState);

            return $deployment;
        }

        $allowed = self::ALLOWED_TRANSITIONS[$fromState] ?? [];
        if (! in_array($toState, $allowed, true)) {
            throw new ApiProblemException(
                409,
                'INVALID_DEPLOYMENT_STATE_TRANSITION',
                "Illegal deployment state transition from {$fromState} to {$toState}."
            );
        }

        $updates = ['state' => $toState];
        if (in_array($toState, ['BUILDING', 'ROLLING_BACK'], true) && $deployment->started_at === null) {
            $updates['started_at'] = now();
        }
        if (in_array($toState, ['LIVE', 'FAILED'], true)) {
            $updates['completed_at'] = now();
        }
        if ($toState === 'CANCELLED') {
            $updates['cancelled_at'] = now();
            $updates['completed_at'] = now();
        }

        $deployment->update($updates);

        $this->appendLog($deployment, $phase, $level, $message, $projectSecrets, $fromState, $toState);

        return $deployment->fresh();
    }

    /**
     * @param  array<int, string>  $projectSecrets
     */
    public function appendLog(
        Deployment $deployment,
        string $phase,
        string $level,
        string $message,
        array $projectSecrets = [],
        ?string $fromState = null,
        ?string $toState = null,
    ): DeploymentEvent {
        return DeploymentEvent::query()->create([
            'tenant_id' => $deployment->tenant_id,
            'project_id' => $deployment->project_id,
            'deployment_id' => $deployment->id,
            'from_state' => $fromState,
            'to_state' => $toState,
            'phase' => $phase,
            'level' => $level,
            'message' => $this->redactor->redactText($message, $projectSecrets),
            'created_at' => now(),
        ]);
    }
}
