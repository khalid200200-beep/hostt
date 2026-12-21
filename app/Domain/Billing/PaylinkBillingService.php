<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Domain\Security\ApiProblemException;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\Subscription;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class PaylinkBillingService
{
    /**
     * Resolve effective Paylink configuration (DB platform_settings override .env defaults).
     *
     * @return array{mode: string, environment: string, base_url: string, api_id: string, secret_key: string, webhook_secret: string, vat_rate: float}
     */
    public function resolvedConfig(): array
    {
        $saved = PlatformSetting::getValue('billing_config', []);
        $mode = (string) ($saved['mode'] ?? config('deploypilot.billing.mode', 'sandbox'));
        $env = (string) ($saved['paylink_environment'] ?? config('deploypilot.billing.paylink.environment', 'test'));
        $defaultBase = $env === 'production' ? 'https://restapi.paylink.sa' : 'https://restpilot.paylink.sa';
        $baseUrl = rtrim((string) ($saved['paylink_base_url'] ?? config('deploypilot.billing.paylink.base_url', '') ?: $defaultBase), '/');
        $apiId = (string) ($saved['paylink_api_id'] ?? config('deploypilot.billing.paylink.api_id', ''));

        $secretKey = (string) config('deploypilot.billing.paylink.secret_key', '');
        if (! empty($saved['encrypted_paylink_secret_key'])) {
            try {
                $secretKey = Crypt::decryptString((string) $saved['encrypted_paylink_secret_key']);
            } catch (\Throwable) {
                $secretKey = '';
            }
        }

        $webhookSecret = (string) config('deploypilot.billing.webhook_secrets.paylink', '');
        if (! empty($saved['encrypted_paylink_webhook_secret'])) {
            try {
                $webhookSecret = Crypt::decryptString((string) $saved['encrypted_paylink_webhook_secret']);
            } catch (\Throwable) {
                $webhookSecret = '';
            }
        }

        $vatRate = isset($saved['vat_rate'])
            ? max(0.0, (float) $saved['vat_rate'])
            : max(0.0, (float) config('deploypilot.billing.vat_rate', 0.15));

        return [
            'mode' => $mode,
            'environment' => $env,
            'base_url' => $baseUrl,
            'api_id' => $apiId,
            'secret_key' => $secretKey,
            'webhook_secret' => $webhookSecret,
            'vat_rate' => $vatRate,
        ];
    }

    public function isConfigured(): bool
    {
        $cfg = $this->resolvedConfig();

        return $cfg['api_id'] !== '' && $cfg['secret_key'] !== '';
    }

    private function authenticate(array $cfg): string
    {
        $response = Http::timeout(20)->post("{$cfg['base_url']}/api/auth", [
            'apiId' => $cfg['api_id'],
            'secretKey' => $cfg['secret_key'],
            'persistToken' => false,
        ]);

        $data = $response->json();
        $token = is_array($data) ? (string) ($data['id_token'] ?? '') : '';

        if (! $response->successful() || $token === '') {
            $msg = is_array($data) ? (string) ($data['detail'] ?? $data['title'] ?? 'Paylink authentication failed.') : 'Paylink authentication request failed.';
            throw new ApiProblemException(502, 'PAYLINK_AUTH_FAILED', $msg);
        }

        return $token;
    }

    /**
     * Create a hosted Paylink Invoice (mada, Visa/Mastercard, STC Pay, Tabby, Tamara, UrPay, Sadad, Amex).
     *
     * @return array{provider: string, external_id: string, checkout_url: string, mobile_url: string|null, amount_sar: float, status: string}
     */
    public function createHostedInvoice(
        Invoice $invoice,
        Plan $plan,
        string $callbackUrl,
        string $cancelUrl,
        string $clientName,
        string $clientEmail,
        string $clientMobile = '0500000000',
    ): array {
        $cfg = $this->resolvedConfig();

        if ($cfg['api_id'] === '' || $cfg['secret_key'] === '') {
            throw new ApiProblemException(
                503,
                'PAYLINK_NOT_CONFIGURED',
                'Paylink API ID and Secret Key are not configured yet. Configure them in /admin -> Settings.'
            );
        }

        $token = $this->authenticate($cfg);
        $netAmount = round((float) $invoice->amount_sar, 2);
        $vatAmount = round($netAmount * $cfg['vat_rate'], 2);
        $grossAmount = round($netAmount + $vatAmount, 2);

        $response = Http::withToken($token)
            ->timeout(20)
            ->post("{$cfg['base_url']}/api/addInvoice", [
                'orderNumber' => $invoice->number,
                'amount' => $grossAmount,
                'callBackUrl' => $callbackUrl,
                'cancelUrl' => $cancelUrl,
                'clientName' => $clientName !== '' ? $clientName : 'Customer',
                'clientEmail' => $clientEmail !== '' ? $clientEmail : 'customer@deploypilot.local',
                'clientMobile' => $clientMobile !== '' ? $clientMobile : '0500000000',
                'currency' => 'SAR',
                'note' => "DeployPilot Plan: {$plan->name_en}",
                'products' => [
                    [
                        'title' => "DeployPilot — {$plan->name_en}",
                        'price' => $netAmount,
                        'qty' => 1,
                        'description' => "Monthly hosting subscription ({$plan->code})",
                        'isDigital' => true,
                        'vat' => round($cfg['vat_rate'] * 100, 2),
                    ],
                ],
            ]);

        $data = $response->json();
        if (! $response->successful() || ! is_array($data) || empty($data['transactionNo']) || empty($data['url'])) {
            $errMsg = is_array($data) ? (string) ($data['detail'] ?? $data['title'] ?? $data['message'] ?? 'Failed to create Paylink invoice.') : 'Paylink addInvoice request failed.';
            throw new ApiProblemException(502, 'PAYLINK_INVOICE_FAILED', $errMsg);
        }

        $meta = (array) ($invoice->metadata ?? []);
        $meta['paylink_transaction_no'] = (string) $data['transactionNo'];
        $meta['checkout_url'] = (string) $data['url'];
        $meta['mobile_url'] = $data['mobileUrl'] ?? null;
        $meta['tax_breakdown'] = [
            'net_amount' => $netAmount,
            'vat_rate' => $cfg['vat_rate'],
            'vat_amount' => $vatAmount,
            'gross_amount' => $grossAmount,
            'zatca_ready' => true,
        ];
        $invoice->update(['metadata' => $meta]);

        return [
            'provider' => 'paylink',
            'external_id' => (string) $data['transactionNo'],
            'checkout_url' => (string) $data['url'],
            'mobile_url' => isset($data['mobileUrl']) ? (string) $data['mobileUrl'] : null,
            'amount_sar' => $grossAmount,
            'status' => (string) ($data['orderStatus'] ?? 'Pending'),
        ];
    }

    /**
     * Process Paylink Payment Webhook (v1/v2) and idempotently activate subscription when orderStatus == "Paid".
     *
     * @return array{duplicate: bool, status: string, invoice_id: string|null}
     */
    public function processWebhook(string $rawBody, ?string $authorizationHeader = null): array
    {
        $cfg = $this->resolvedConfig();

        if ($cfg['webhook_secret'] !== '') {
            $provided = trim((string) $authorizationHeader);
            if (str_starts_with(strtolower($provided), 'bearer ')) {
                $provided = trim(substr($provided, 7));
            }
            if ($provided === '' || ! hash_equals($cfg['webhook_secret'], $provided)) {
                throw new ApiProblemException(401, 'INVALID_WEBHOOK_SIGNATURE', 'Paylink webhook Authorization token verification failed.');
            }
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            throw new ApiProblemException(422, 'INVALID_WEBHOOK_PAYLOAD', 'Invalid Paylink webhook JSON payload.');
        }

        $transactionNo = (string) ($payload['transactionNo'] ?? '');
        $orderNumber = (string) ($payload['merchantOrderNumber'] ?? $payload['orderNumber'] ?? '');
        $orderStatus = (string) ($payload['orderStatus'] ?? '');
        $eventId = $transactionNo !== '' ? "paylink:{$transactionNo}:{$orderStatus}" : '';

        if ($eventId === '' || $orderNumber === '') {
            throw new ApiProblemException(422, 'INVALID_WEBHOOK_PAYLOAD', 'Missing Paylink transactionNo or merchantOrderNumber.');
        }

        // Extra safety: if API credentials are configured and webhook secret is empty, verify directly via Paylink getInvoice
        if ($cfg['webhook_secret'] === '' && $this->isConfigured() && strcasecmp($orderStatus, 'Paid') === 0) {
            try {
                $token = $this->authenticate($cfg);
                $verifyResp = Http::withToken($token)->timeout(15)->get("{$cfg['base_url']}/api/getInvoice/{$transactionNo}");
                $verifyData = $verifyResp->json();
                if (! $verifyResp->successful() || strcasecmp((string) ($verifyData['orderStatus'] ?? ''), 'Paid') !== 0) {
                    throw new ApiProblemException(401, 'PAYLINK_VERIFICATION_FAILED', 'Server-to-server Paylink invoice verification did not confirm Paid status.');
                }
            } catch (ApiProblemException $e) {
                throw $e;
            } catch (\Throwable) {
                throw new ApiProblemException(502, 'PAYLINK_VERIFICATION_ERROR', 'Unable to verify Paylink transaction status.');
            }
        }

        return DB::transaction(function () use ($eventId, $transactionNo, $orderNumber, $orderStatus, $rawBody) {
            $existing = PaymentEvent::query()
                ->where('provider', 'paylink')
                ->where('event_id', $eventId)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return [
                    'duplicate' => true,
                    'status' => 'duplicate_ignored',
                    'invoice_id' => null,
                ];
            }

            PaymentEvent::query()->create([
                'provider' => 'paylink',
                'event_id' => $eventId,
                'event_type' => $orderStatus !== '' ? strtolower($orderStatus) : 'unknown',
                'signature_valid' => true,
                'payload_hash' => hash('sha256', $rawBody),
                'status' => 'processed',
                'processed_at' => now(),
            ]);

            if (strcasecmp($orderStatus, 'Paid') !== 0) {
                return [
                    'duplicate' => false,
                    'status' => 'recorded_noop',
                    'invoice_id' => null,
                ];
            }

            $invoice = Invoice::query()->where('number', $orderNumber)->lockForUpdate()->first();
            if (! $invoice) {
                return [
                    'duplicate' => false,
                    'status' => 'invoice_not_found',
                    'invoice_id' => null,
                ];
            }

            if ($invoice->status === 'paid') {
                return [
                    'duplicate' => true,
                    'status' => 'invoice_already_paid',
                    'invoice_id' => $invoice->id,
                ];
            }

            $planId = (string) ($invoice->metadata['plan_id'] ?? '');
            $plan = Plan::query()->find($planId) ?? Plan::query()->where('code', 'starter')->firstOrFail();

            Subscription::query()
                ->where('tenant_id', $invoice->tenant_id)
                ->whereIn('status', ['trial_analysis', 'active', 'past_due'])
                ->update(['status' => 'cancelled', 'cancelled_at' => now()]);

            $subscription = Subscription::query()->create([
                'tenant_id' => $invoice->tenant_id,
                'plan_id' => $plan->id,
                'status' => 'active',
                'provider' => 'paylink',
                'external_id' => $transactionNo,
                'current_period_start' => now(),
                'current_period_end' => now()->addMonth(),
            ]);

            $invoice->update([
                'subscription_id' => $subscription->id,
                'status' => 'paid',
                'paid_at' => now(),
            ]);

            Payment::query()->create([
                'tenant_id' => $invoice->tenant_id,
                'invoice_id' => $invoice->id,
                'provider' => 'paylink',
                'provider_payment_id' => $transactionNo,
                'idempotency_key' => "paylink:{$transactionNo}",
                'amount_sar' => $invoice->amount_sar,
                'currency' => $invoice->currency,
                'status' => 'succeeded',
                'is_sandbox' => false,
                'paid_at' => now(),
            ]);

            return [
                'duplicate' => false,
                'status' => 'activated',
                'invoice_id' => $invoice->id,
            ];
        });
    }
}
