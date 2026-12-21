<?php

declare(strict_types=1);

namespace App\Domain\Domains;

use Illuminate\Support\Facades\Http;

class ConfigurableAcmeCertificateService implements AcmeCertificateServiceInterface
{
    public function issueCertificate(string $hostname): array
    {
        $mode = (string) config('deploypilot.dns.acme_mode', 'sandbox');

        if ($mode === 'webhook') {
            $url = (string) config('deploypilot.dns.acme_webhook_url', '');
            $secret = (string) config('deploypilot.dns.acme_webhook_secret', '');

            if ($url === '' || $secret === '') {
                return [
                    'status' => 'pending',
                    'mode' => 'webhook',
                    'issued_at' => null,
                    'detail' => 'ACME webhook URL or secret is not configured.',
                ];
            }

            $payload = json_encode([
                'hostname' => $hostname,
                'email' => (string) config('deploypilot.dns.acme_email', ''),
                'requested_at' => now()->toIso8601String(),
            ], JSON_THROW_ON_ERROR);
            $ts = (string) now()->getTimestamp();
            $sig = hash_hmac('sha256', "{$ts}.{$payload}", $secret);

            $response = Http::timeout(15)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'X-DeployPilot-Timestamp' => $ts,
                    'X-DeployPilot-Signature' => $sig,
                ])
                ->withBody($payload, 'application/json')
                ->post($url);

            if ($response->successful()) {
                return [
                    'status' => 'active',
                    'mode' => 'webhook',
                    'issued_at' => now()->toIso8601String(),
                    'detail' => 'ACME certificate issuance accepted by webhook.',
                ];
            }

            return [
                'status' => 'failed',
                'mode' => 'webhook',
                'issued_at' => null,
                'detail' => 'ACME webhook returned HTTP '.$response->status(),
            ];
        }

        // Sandbox mode: preserves existing local/dev verification behavior.
        return [
            'status' => 'active',
            'mode' => 'sandbox',
            'issued_at' => now()->toIso8601String(),
            'detail' => 'Sandbox TLS marker activated (configure DEPLOYPILOT_ACME_MODE=webhook for live ACME).',
        ];
    }
}
