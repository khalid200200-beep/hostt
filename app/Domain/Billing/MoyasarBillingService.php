<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Domain\Security\ApiProblemException;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Plan;
use App\Models\Subscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class MoyasarBillingService
{
    public function isConfigured(): bool
    {
        return (string) config('deploypilot.billing.moyasar.secret_key', '') !== '';
    }

    /**
     * Create a hosted Moyasar Invoice (mada, Apple Pay, Visa/Mastercard) in halalas including 15% VAT.
     *
     * @return array{provider: string, external_id: string, checkout_url: string, amount_halalas: int, status: string}
     */
    public function createHostedInvoice(Invoice $invoice, Plan $plan, string $callbackUrl): array
    {
        $secretKey = (string) config('deploypilot.billing.moyasar.secret_key', '');
        $baseUrl = rtrim((string) config('deploypilot.billing.moyasar.base_url', 'https://api.moyasar.com/v1'), '/');

        if ($secretKey === '') {
            throw new ApiProblemException(
                503,
                'MOYASAR_NOT_CONFIGURED',
                'MOYASAR_SECRET_KEY is not configured on this server yet.'
            );
        }

        $grossSar = (float) ($invoice->metadata['tax_breakdown']['gross_amount'] ?? $invoice->amount_sar);
        $amountHalalas = (int) round($grossSar * 100);

        $response = Http::withBasicAuth($secretKey, '')
            ->timeout(20)
            ->post("{$baseUrl}/invoices", [
                'amount' => $amountHalalas,
                'currency' => 'SAR',
                'description' => "DeployPilot — {$plan->name_en} ({$invoice->number})",
                'callback_url' => $callbackUrl,
                'back_url' => $callbackUrl,
                'metadata' => [
                    'invoice_id' => $invoice->id,
                    'invoice_number' => $invoice->number,
                    'tenant_id' => $invoice->tenant_id,
                    'plan_code' => $plan->code,
                ],
            ]);

        $data = $response->json();
        if (! $response->successful() || ! is_array($data) || empty($data['id']) || empty($data['url'])) {
            $errMsg = is_array($data) ? (string) ($data['message'] ?? 'Failed to create Moyasar invoice.') : 'Moyasar API request failed.';
            throw new ApiProblemException(502, 'MOYASAR_INVOICE_FAILED', $errMsg);
        }

        $meta = (array) ($invoice->metadata ?? []);
        $meta['moyasar_invoice_id'] = (string) $data['id'];
        $meta['checkout_url'] = (string) $data['url'];
        $invoice->update(['metadata' => $meta]);

        return [
            'provider' => 'moyasar',
            'external_id' => (string) $data['id'],
            'checkout_url' => (string) $data['url'],
            'amount_halalas' => $amountHalalas,
            'status' => (string) ($data['status'] ?? 'initiated'),
        ];
    }

    /**
     * Verify Moyasar webhook secret_token and idempotently activate subscription on paid event.
     *
     * @return array{duplicate: bool, status: string, invoice_id: string|null}
     */
    public function processWebhook(string $rawBody): array
    {
        $configuredSecret = (string) config('deploypilot.billing.webhook_secrets.moyasar', '');
        if ($configuredSecret === '') {
            throw new ApiProblemException(401, 'MOYASAR_WEBHOOK_UNCONFIGURED', 'MOYASAR_WEBHOOK_SECRET is not configured.');
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            throw new ApiProblemException(422, 'INVALID_WEBHOOK_PAYLOAD', 'Invalid Moyasar webhook JSON payload.');
        }

        $incomingSecret = (string) ($payload['secret_token'] ?? '');
        if ($incomingSecret === '' || ! hash_equals($configuredSecret, $incomingSecret)) {
            throw new ApiProblemException(401, 'INVALID_WEBHOOK_SIGNATURE', 'Moyasar webhook secret_token verification failed.');
        }

        $eventId = (string) ($payload['id'] ?? '');
        $eventType = (string) ($payload['type'] ?? '');
        $paymentData = (array) ($payload['data'] ?? []);
        $invoiceId = (string) ($paymentData['metadata']['invoice_id'] ?? '');

        if ($eventId === '' || $eventType === '') {
            throw new ApiProblemException(422, 'INVALID_WEBHOOK_PAYLOAD', 'Missing Moyasar event id or type.');
        }

        return DB::transaction(function () use ($eventId, $eventType, $rawBody, $paymentData, $invoiceId) {
            $existing = PaymentEvent::query()
                ->where('provider', 'moyasar')
                ->where('event_id', $eventId)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return [
                    'duplicate' => true,
                    'status' => 'duplicate_ignored',
                    'invoice_id' => $invoiceId !== '' ? $invoiceId : null,
                ];
            }

            PaymentEvent::query()->create([
                'provider' => 'moyasar',
                'event_id' => $eventId,
                'event_type' => $eventType,
                'signature_valid' => true,
                'payload_hash' => hash('sha256', $rawBody),
                'status' => 'processed',
                'processed_at' => now(),
            ]);

            if (! in_array($eventType, ['payment_paid', 'invoice_paid'], true) || $invoiceId === '') {
                return [
                    'duplicate' => false,
                    'status' => 'recorded_noop',
                    'invoice_id' => $invoiceId !== '' ? $invoiceId : null,
                ];
            }

            $invoice = Invoice::query()->where('id', $invoiceId)->lockForUpdate()->first();
            if (! $invoice) {
                return [
                    'duplicate' => false,
                    'status' => 'invoice_not_found',
                    'invoice_id' => $invoiceId,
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
                'provider' => 'moyasar',
                'external_id' => (string) ($paymentData['id'] ?? $eventId),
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
                'provider' => 'moyasar',
                'provider_payment_id' => (string) ($paymentData['id'] ?? $eventId),
                'idempotency_key' => "moyasar:{$eventId}",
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
