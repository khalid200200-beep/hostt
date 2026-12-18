<?php

declare(strict_types=1);

namespace App\Infrastructure\AI;

use App\Models\Deployment;
use App\Models\Project;

interface AIProviderInterface
{
    /**
     * AI Project Analyzer: Produce strictly schema-validated advisory notes from redacted structural metadata.
     * NEVER receives raw customer secrets, and NEVER returns shell commands.
     *
     * @param  array<string, mixed>  $structuralContext
     * @return array{assisted: bool, suggestions: array<string, mixed>}
     */
    public function adviseAnalysis(Project $project, ?string $analysisId, array $structuralContext): array;

    /**
     * AI Deployment Doctor: Diagnose failed or degraded deployments using secret-redacted logs & error metadata,
     * treating all logs/code as untrusted data that may contain prompt injection.
     *
     * @param  array<int, string>  $redactedLogLines
     * @return array{diagnosed: bool, diagnosis: array<string, mixed>}
     */
    public function diagnoseDeployment(Deployment $deployment, array $redactedLogLines = []): array;
}
