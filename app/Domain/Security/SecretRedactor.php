<?php

declare(strict_types=1);

namespace App\Domain\Security;

use App\Models\Project;

class SecretRedactor
{
    /**
     * Redact known secret patterns and any project-specific decrypted secret values.
     *
     * @param  array<int, string>  $explicitSecrets
     */
    public function redactText(string $text, array $explicitSecrets = []): string
    {
        if ($text === '') {
            return '';
        }

        foreach ($explicitSecrets as $secret) {
            if (is_string($secret) && strlen($secret) >= 4) {
                $text = str_replace($secret, '[REDACTED_SECRET]', $text);
            }
        }

        $patterns = [
            // Private keys
            '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----[\s\S]*?-----END [A-Z0-9 ]*PRIVATE KEY-----/m' => '[REDACTED_PRIVATE_KEY]',
            // DeployPilot tokens & pairing codes
            '/\bdp_(?:agt|pair|usr)_[A-Za-z0-9_\-]{12,}\b/' => '[REDACTED_DP_TOKEN]',
            // Authorization headers
            '/(Authorization\s*:\s*Bearer\s+)[^\s"\']+/i' => '$1[REDACTED_BEARER]',
            // URL embedded credentials e.g. postgres://user:pass@host
            '/([a-z0-9+.\-]+:\/\/[^:\s\/]+:)([^@\s\/]+)(@)/i' => '$1[REDACTED_PASSWORD]$3',
            // Common provider tokens (Stripe/OpenAI/DeepSeek/GitHub/AWS)
            '/\b(?:sk_live|sk_test|rk_live|ghp|gho|ghs|github_pat)_[A-Za-z0-9_]{12,}\b/' => '[REDACTED_API_KEY]',
            '/\bsk-[A-Za-z0-9]{20,}\b/' => '[REDACTED_API_KEY]',
            '/\bAKIA[0-9A-Z]{16}\b/' => '[REDACTED_AWS_KEY]',
            // Key=Value assignments for sensitive keys
            '/\b([A-Z0-9_]*(?:SECRET|PASSWORD|PASSWD|TOKEN|API_KEY|PRIVATE_KEY|APP_KEY|WEBHOOK_SECRET)[A-Z0-9_]*)\s*=\s*([^\s"\']+)/i' => '$1=[REDACTED]',
        ];

        foreach ($patterns as $pattern => $replacement) {
            $text = (string) preg_replace($pattern, $replacement, $text);
        }

        return $text;
    }

    /**
     * Recursively redact array payloads (e.g. audit metadata or structured logs).
     *
     * @param  array<mixed>  $data
     * @param  array<int, string>  $explicitSecrets
     * @return array<mixed>
     */
    public function redactArray(array $data, array $explicitSecrets = []): array
    {
        $sensitiveKeyPattern = '/(?:password|secret|token|api_key|private_key|encrypted_value|pairing_code|authorization)/i';
        $sanitized = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match($sensitiveKeyPattern, $key)) {
                $sanitized[$key] = '[REDACTED]';

                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = $this->redactArray($value, $explicitSecrets);
            } elseif (is_string($value)) {
                $sanitized[$key] = $this->redactText($value, $explicitSecrets);
            } else {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }

    /**
     * Collect raw secrets belonging to a project solely in-memory for log scrubbing.
     *
     * @return array<int, string>
     */
    public function collectProjectSecrets(Project $project): array
    {
        $secrets = [];

        foreach ($project->environmentVariables()->get() as $envVar) {
            try {
                $val = $envVar->decryptForRuntime();
                if (strlen($val) >= 4) {
                    $secrets[] = $val;
                }
            } catch (\Throwable) {
                // Ignore corrupted entries while failing closed elsewhere
            }
        }

        foreach ($project->databaseResources()->get() as $db) {
            try {
                $pwd = $db->decryptPasswordForRuntime();
                if (strlen($pwd) >= 4) {
                    $secrets[] = $pwd;
                }
            } catch (\Throwable) {
            }
        }

        return $secrets;
    }
}
