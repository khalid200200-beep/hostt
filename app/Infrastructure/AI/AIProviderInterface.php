<?php

declare(strict_types=1);

namespace App\Infrastructure\AI;

use App\Models\Project;

interface AIProviderInterface
{
    /**
     * Produce strictly schema-validated advisory notes from redacted structural metadata.
     * NEVER receives raw customer secrets or arbitrary source code, and NEVER returns shell commands.
     *
     * @param  array<string, mixed>  $structuralContext
     * @return array{assisted: bool, suggestions: array<string, mixed>}
     */
    public function adviseAnalysis(Project $project, ?string $analysisId, array $structuralContext): array;
}
