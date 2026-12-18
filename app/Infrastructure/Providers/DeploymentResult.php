<?php

declare(strict_types=1);

namespace App\Infrastructure\Providers;

class DeploymentResult
{
    /**
     * @param  array<int, array{phase: string, level: string, message: string}>  $logs
     * @param  array<string, mixed>  $healthResult
     * @param  array<int, array<string, mixed>>  $serviceTopology
     */
    public function __construct(
        public readonly bool $succeeded,
        public readonly string $imageReference,
        public readonly string $imageDigest,
        public readonly ?string $containerIdentifier = null,
        public readonly ?int $upstreamPort = null,
        public readonly array $healthResult = [],
        public readonly array $logs = [],
        public readonly ?string $errorCode = null,
        public readonly ?string $errorMessage = null,
        public readonly array $serviceTopology = [],
        public readonly ?string $networkIdentifier = null,
    ) {}
}
