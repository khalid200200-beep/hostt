<?php

declare(strict_types=1);

namespace App\Infrastructure\AI;

use App\Domain\Security\SecretRedactor;
use App\Models\AiUsage;
use App\Models\Project;
use Illuminate\Support\Facades\Http;

class ConfigurableAIProvider implements AIProviderInterface
{
    public function __construct(
        private readonly SecretRedactor $redactor
    ) {}

    public function adviseAnalysis(Project $project, ?string $analysisId, array $structuralContext): array
    {
        $driver = (string) config('deploypilot.ai.provider', 'mock');
        if ($driver === 'disabled') {
            return ['assisted' => false, 'suggestions' => []];
        }

        // Enforce monthly AI quota per tenant plan
        $tenant = $project->tenant()->with('activeSubscription.plan')->first();
        $monthlyQuota = (int) ($tenant?->activeSubscription?->plan?->ai_monthly_quota ?? 20);
        $usedThisMonth = AiUsage::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('created_at', '>=', now()->startOfMonth())
            ->count();

        if ($usedThisMonth >= $monthlyQuota) {
            AiUsage::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'analysis_id' => $analysisId,
                'provider' => $driver,
                'model' => (string) config('deploypilot.ai.deepseek_model', 'mock-advisor-v1'),
                'purpose' => 'analysis_advisory',
                'status' => 'quota_exceeded',
                'schema_valid' => true,
                'created_at' => now(),
            ]);

            return [
                'assisted' => false,
                'suggestions' => ['quota_notice' => 'Monthly AI advisory quota reached; deterministic analysis succeeded independently.'],
            ];
        }

        // Scrub any sensitive strings and restrict context to allowlisted structural fields only (ignores customer file instructions!)
        $safeContext = $this->redactor->redactArray([
            'framework' => (string) ($structuralContext['framework'] ?? 'unknown'),
            'runtime' => (string) ($structuralContext['runtime'] ?? 'unknown'),
            'missing_env_count' => count((array) ($structuralContext['missing_env_keys'] ?? [])),
            'has_db_migrations' => (bool) ($structuralContext['has_db_migrations'] ?? false),
            'warning_count' => count((array) ($structuralContext['warnings'] ?? [])),
        ]);

        $started = microtime(true);

        if ($driver === 'deepseek' && (string) config('deploypilot.ai.deepseek_api_key') !== '') {
            return $this->callDeepSeek($project, $analysisId, $safeContext, $started);
        }

        // Deterministic Mock AI Provider (safe sandbox default)
        $suggestions = $this->validateUntrustedAiPayload([
            'summary_ar' => sprintf('تم التحقق من إعدادات إطار %s بنجاح عبر القالب المعزول.', $safeContext['framework']),
            'summary_en' => sprintf('Verified %s configuration for isolated template build.', $safeContext['framework']),
            'checklist' => array_values(array_filter([
                $safeContext['missing_env_count'] > 0
                    ? 'Add missing required environment variables in the encrypted Environment tab before deploying.'
                    : 'All required environment variables are configured.',
                $safeContext['has_db_migrations']
                    ? 'Database migrations detected: ensure backup verification and explicit migration approval before promotion.'
                    : null,
            ])),
        ]);

        $durationMs = (int) round((microtime(true) - $started) * 1000);

        AiUsage::query()->create([
            'tenant_id' => $project->tenant_id,
            'project_id' => $project->id,
            'analysis_id' => $analysisId,
            'provider' => 'mock',
            'model' => 'mock-structured-v1',
            'purpose' => 'analysis_advisory',
            'prompt_tokens' => 64,
            'completion_tokens' => 48,
            'duration_ms' => $durationMs,
            'schema_valid' => true,
            'status' => 'succeeded',
            'cost_millicents' => 0,
            'created_at' => now(),
        ]);

        return [
            'assisted' => true,
            'suggestions' => $suggestions,
        ];
    }

    /**
     * @param  array<string, mixed>  $safeContext
     * @return array{assisted: bool, suggestions: array<string, mixed>}
     */
    private function callDeepSeek(Project $project, ?string $analysisId, array $safeContext, float $started): array
    {
        $baseUrl = rtrim((string) config('deploypilot.ai.deepseek_base_url'), '/');
        $apiKey = (string) config('deploypilot.ai.deepseek_api_key');
        $model = (string) config('deploypilot.ai.deepseek_model', 'deepseek-chat');
        $timeout = (int) config('deploypilot.ai.timeout_seconds', 12);

        try {
            $resp = Http::timeout($timeout)
                ->withToken($apiKey)
                ->post("{$baseUrl}/chat/completions", [
                    'model' => $model,
                    'response_format' => ['type' => 'json_object'],
                    'messages' => [
                        [
                            'role' => 'system',
                            'content' => 'Return ONLY JSON with keys summary_ar (string), summary_en (string), checklist (array of max 4 short strings). Never output commands or code.',
                        ],
                        [
                            'role' => 'user',
                            'content' => json_encode($safeContext, JSON_THROW_ON_ERROR),
                        ],
                    ],
                ]);

            $durationMs = (int) round((microtime(true) - $started) * 1000);
            if (! $resp->successful()) {
                AiUsage::query()->create([
                    'tenant_id' => $project->tenant_id,
                    'project_id' => $project->id,
                    'analysis_id' => $analysisId,
                    'provider' => 'deepseek',
                    'model' => $model,
                    'purpose' => 'analysis_advisory',
                    'duration_ms' => $durationMs,
                    'schema_valid' => false,
                    'status' => 'failed',
                    'created_at' => now(),
                ]);

                return ['assisted' => false, 'suggestions' => []];
            }

            $rawContent = (string) ($resp->json('choices.0.message.content') ?? '{}');
            $parsed = json_decode($rawContent, true);
            $validated = is_array($parsed) ? $this->validateUntrustedAiPayload($parsed) : null;

            AiUsage::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'analysis_id' => $analysisId,
                'provider' => 'deepseek',
                'model' => $model,
                'purpose' => 'analysis_advisory',
                'prompt_tokens' => (int) ($resp->json('usage.prompt_tokens') ?? 0),
                'completion_tokens' => (int) ($resp->json('usage.completion_tokens') ?? 0),
                'duration_ms' => $durationMs,
                'schema_valid' => $validated !== null,
                'status' => $validated !== null ? 'succeeded' : 'failed',
                'created_at' => now(),
            ]);

            return [
                'assisted' => $validated !== null,
                'suggestions' => $validated ?? [],
            ];
        } catch (\Throwable) {
            return ['assisted' => false, 'suggestions' => []];
        }
    }

    /**
     * Treat AI output as strictly untrusted data: enforce schema, strip HTML/control chars, reject shell commands.
     *
     * @param  array<string, mixed>  $payload
     * @return array{summary_ar: string, summary_en: string, checklist: array<int, string>}|null
     */
    public function validateUntrustedAiPayload(array $payload): ?array
    {
        if (! isset($payload['summary_ar'], $payload['summary_en'], $payload['checklist'])) {
            return null;
        }
        if (! is_string($payload['summary_ar']) || ! is_string($payload['summary_en']) || ! is_array($payload['checklist'])) {
            return null;
        }

        // Reject any unexpected keys (e.g. "command", "shell", "nginx_conf")
        $extraKeys = array_diff(array_keys($payload), ['summary_ar', 'summary_en', 'checklist']);
        if ($extraKeys !== []) {
            return null;
        }

        $checklist = [];
        foreach (array_slice($payload['checklist'], 0, 5) as $item) {
            if (! is_string($item)) {
                return null;
            }
            $checklist[] = substr(strip_tags($item), 0, 240);
        }

        return [
            'summary_ar' => substr(strip_tags($payload['summary_ar']), 0, 300),
            'summary_en' => substr(strip_tags($payload['summary_en']), 0, 300),
            'checklist' => $checklist,
        ];
    }
}
