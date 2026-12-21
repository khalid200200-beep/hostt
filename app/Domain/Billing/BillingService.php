<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Domain\Identity\AuthContext;
use App\Domain\Security\ApiProblemException;
use App\Domain\Security\AuditLogger;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BillingService
{
    public function __construct(
        private readonly AuditLogger $auditLogger
    ) {}

    /**
     * Create an open sandbox invoice for plan subscription/upgrade.
     * NEVER activates the subscription on checkout creation or client redirect!
     */
    public function createCheckoutInvoice(Tenant $tenant, Plan $plan, AuthContext $ctx): Invoice
    {
        if (! $plan->is_active) {
            throw new ApiProblemException(422, 'PLAN_INACTIVE', 'Selected plan is not available.');
        }

        $savedBilling = \App\Models\PlatformSetting::getValue('billing_config', []);
        $billingMode = (string) ($savedBilling['mode'] ?? config('deploypilot.billing.mode', 'sandbox'));
        $isSandbox = $billingMode === 'sandbox';
        $vatRate = isset($savedBilling['vat_rate'])
            ? max(0.0, (float) $savedBilling['vat_rate'])
            : max(0.0, (float) config('deploypilot.billing.vat_rate', 0.15));
        $netAmount = round((float) $plan->price_monthly_sar, 2);
        $vatAmount = round($netAmount * $vatRate, 2);
        $grossAmount = round($netAmount + $vatAmount, 2);

        $invoice = Invoice::query()->create([
            'tenant_id' => $tenant->id,
            'number' => 'INV-'.now()->format('Ymd').'-'.strtoupper(Str::random(6)),
            'amount_sar' => $plan->price_monthly_sar,
            'currency' => $plan->currency,
            'status' => 'open',
            'is_sandbox' => $isSandbox,
            'issued_at' => now(),
            'metadata' => [
                'plan_id' => $plan->id,
                'plan_code' => $plan->code,
                'billing_mode' => $billingMode,
                'tax_breakdown' => [
                    'net_amount' => $netAmount,
                    'vat_rate' => $vatRate,
                    'vat_amount' => $vatAmount,
                    'gross_amount' => $grossAmount,
                    'zatca_ready' => true,
                ],
            ],
        ]);

        $this->auditLogger->record(
            action: 'billing.invoice_created',
            targetType: 'invoice',
            targetId: $invoice->id,
            tenantId: $tenant->id,
            actorType: $ctx->actorType(),
            actorId: $ctx->actorId(),
            metadata: [
                'plan_code' => $plan->code,
                'amount_sar' => $invoice->amount_sar,
                'billing_mode' => $billingMode,
                'is_sandbox' => $isSandbox,
            ]
        );

        return $invoice;
    }

    /**
     * Verify timestamped HMAC-SHA256 webhook signature and process payment idempotently.
     *
     * @return array{duplicate: bool, status: string, invoice_id: string|null}
     */
    public function processSignedWebhook(
        string $provider,
        string $rawBody,
        string $timestampHeader,
        string $signatureHeader,
    ): array {
        $secret = (string) config("deploypilot.billing.webhook_secrets.{$provider}", '');
        if ($secret === '') {
            throw new ApiProblemException(401, 'UNKNOWN_WEBHOOK_PROVIDER', "Unsupported or unconfigured billing provider '{$provider}'.");
        }

        if ($timestampHeader === '' || ! ctype_digit($timestampHeader) || $signatureHeader === '') {
            throw new ApiProblemException(401, 'MISSING_WEBHOOK_SIGNATURE', 'Missing webhook signature or timestamp headers.');
        }

        $ts = (int) $timestampHeader;
        $tolerance = (int) config('deploypilot.billing.webhook_tolerance_seconds', 300);
        if (abs(now()->getTimestamp() - $ts) > $tolerance) {
            throw new ApiProblemException(401, 'WEBHOOK_TIMESTAMP_EXPIRED', 'Webhook timestamp is outside replay tolerance window.');
        }

        $expectedSig = hash_hmac('sha256', "{$ts}.{$rawBody}", $secret);
        if (! hash_equals($expectedSig, $signatureHeader)) {
            throw new ApiProblemException(401, 'INVALID_WEBHOOK_SIGNATURE', 'Webhook HMAC signature verification failed.');
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload) || empty($payload['event_id']) || empty($payload['event_type'])) {
            throw new ApiProblemException(422, 'INVALID_WEBHOOK_PAYLOAD', 'Webhook JSON must contain event_id and event_type.');
        }

        $eventId = (string) $payload['event_id'];
        $eventType = (string) $payload['event_type'];
        $payloadHash = hash('sha256', $rawBody);

        return DB::transaction(function () use ($provider, $eventId, $eventType, $payloadHash, $payload) {
            // Check unique (provider, event_id) idempotency table
            $existingEvent = PaymentEvent::query()
                ->where('provider', $provider)
                ->where('event_id', $eventId)
                ->lockForUpdate()
                ->first();

            if ($existingEvent !== null) {
                return [
                    'duplicate' => true,
                    'status' => 'duplicate_ignored',
                    'invoice_id' => $payload['data']['invoice_id'] ?? null,
                ];
            }

            PaymentEvent::query()->create([
                'provider' => $provider,
                'event_id' => $eventId,
                'event_type' => $eventType,
                'signature_valid' => true,
                'payload_hash' => $payloadHash,
                'status' => 'processed',
                'processed_at' => now(),
            ]);

            if ($eventType !== 'invoice.paid') {
                return [
                    'duplicate' => false,
                    'status' => 'recorded_noop',
                    'invoice_id' => null,
                ];
            }

            $invoiceId = (string) ($payload['data']['invoice_id'] ?? '');
            $invoice = Invoice::query()->where('id', $invoiceId)->lockForUpdate()->first();
            if (! $invoice) {
                throw new ApiProblemException(404, 'INVOICE_NOT_FOUND', 'Target invoice not found.');
            }

            // Secondary invoice-level idempotency check (e.g. two distinct webhook event IDs referencing an already paid invoice)
            if ($invoice->status === 'paid') {
                return [
                    'duplicate' => true,
                    'status' => 'invoice_already_paid',
                    'invoice_id' => $invoice->id,
                ];
            }

            $planId = (string) ($invoice->metadata['plan_id'] ?? '');
            $plan = Plan::query()->find($planId) ?? Plan::query()->where('code', 'starter')->firstOrFail();

            // Supersede older subscriptions and activate the paid plan
            Subscription::query()
                ->where('tenant_id', $invoice->tenant_id)
                ->whereIn('status', ['trial_analysis', 'active', 'past_due'])
                ->update(['status' => 'cancelled', 'cancelled_at' => now()]);

            $subscription = Subscription::query()->create([
                'tenant_id' => $invoice->tenant_id,
                'plan_id' => $plan->id,
                'status' => 'active',
                'provider' => $provider,
                'external_id' => (string) ($payload['data']['subscription_ref'] ?? 'sub_'.$invoice->id),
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
                'provider' => $provider,
                'provider_payment_id' => (string) ($payload['data']['payment_id'] ?? $eventId),
                'idempotency_key' => "{$provider}:{$eventId}",
                'amount_sar' => $invoice->amount_sar,
                'currency' => $invoice->currency,
                'status' => 'succeeded',
                'is_sandbox' => $invoice->is_sandbox,
                'paid_at' => now(),
            ]);

            $this->auditLogger->record(
                action: 'billing.subscription_activated',
                targetType: 'subscription',
                targetId: $subscription->id,
                tenantId: $invoice->tenant_id,
                actorType: 'system',
                actorId: "webhook:{$provider}",
                metadata: [
                    'invoice_id' => $invoice->id,
                    'plan_code' => $plan->code,
                    'event_id' => $eventId,
                    'is_sandbox' => $invoice->is_sandbox,
                ]
            );

            return [
                'duplicate' => false,
                'status' => 'activated',
                'invoice_id' => $invoice->id,
            ];
        });
    }

    /**
     * Helper strictly for local/sandbox mode to construct a properly signed webhook payload for an open sandbox invoice.
     *
     * @return array{raw_body: string, timestamp: string, signature: string}
     */
    public function buildSignedSandboxWebhookPayload(Invoice $invoice, ?string $customEventId = null): array
    {
        if (config('deploypilot.billing.mode') !== 'sandbox' || ! $invoice->is_sandbox) {
            throw new ApiProblemException(403, 'SANDBOX_ONLY', 'Sandbox webhook simulator is disabled outside sandbox mode.');
        }

        $ts = (string) now()->getTimestamp();
        $rawBody = json_encode([
            'event_id' => $customEventId ?? ('evt_sandbox_'.Str::uuid()),
            'event_type' => 'invoice.paid',
            'data' => [
                'invoice_id' => $invoice->id,
                'payment_id' => 'pay_sandbox_'.Str::random(12),
            ],
        ], JSON_THROW_ON_ERROR);

        $secret = (string) config('deploypilot.billing.webhook_secrets.sandbox');
        $sig = hash_hmac('sha256', "{$ts}.{$rawBody}", $secret);

        return [
            'raw_body' => $rawBody,
            'timestamp' => $ts,
            'signature' => $sig,
        ];
    }
}
