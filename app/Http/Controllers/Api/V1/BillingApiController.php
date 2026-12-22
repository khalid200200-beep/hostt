<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Billing\BillingService;
use App\Domain\Billing\PaylinkBillingService;
use App\Domain\Identity\AuthContext;
use App\Domain\Security\ApiProblemException;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Plan;
use App\Policies\ProjectAccessGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BillingApiController extends Controller
{
    public function __construct(
        private readonly ProjectAccessGuard $guard,
        private readonly BillingService $billingService,
        private readonly PaylinkBillingService $paylinkService,
    ) {}

    public function plans(Request $request): JsonResponse
    {
        $cfg = $this->paylinkService->resolvedConfig();

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'billing_mode' => $cfg['mode'],
                'vat_rate' => $cfg['vat_rate'],
                'plans' => Plan::query()->where('is_active', true)->orderBy('price_monthly_sar')->get(),
            ],
        ]);
    }

    public function status(Request $request, AuthContext $ctx): JsonResponse
    {
        $tenant = $ctx->tenant();
        if (! $tenant) {
            throw new ApiProblemException(403, 'NO_ACTIVE_WORKSPACE', 'No active workspace.');
        }

        $this->guard->assertHumanTenantRole($ctx, $tenant, ['owner', 'admin', 'billing', 'developer', 'viewer']);
        $cfg = $this->paylinkService->resolvedConfig();

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'billing_mode' => $cfg['mode'],
                'vat_rate' => $cfg['vat_rate'],
                'subscription' => $tenant->activeSubscription()->with('plan')->first(),
                'invoices' => $tenant->invoices()->latest()->limit(20)->get(),
                'payments' => $tenant->payments()->latest()->limit(20)->get(),
            ],
        ]);
    }

    public function checkout(Request $request, AuthContext $ctx): JsonResponse
    {
        $tenant = $ctx->tenant();
        if (! $tenant) {
            throw new ApiProblemException(403, 'NO_ACTIVE_WORKSPACE', 'No active workspace.');
        }

        $this->guard->assertHumanTenantRole($ctx, $tenant, ['owner', 'admin', 'billing']);

        $validated = $request->validate([
            'plan_code' => ['required', 'string', 'exists:plans,code'],
            'client_mobile' => ['sometimes', 'nullable', 'string', 'max:20'],
        ]);

        $plan = Plan::query()->where('code', $validated['plan_code'])->firstOrFail();
        $invoice = $this->billingService->createCheckoutInvoice($tenant, $plan, $ctx);

        $checkout = null;
        $cfg = $this->paylinkService->resolvedConfig();
        if ($cfg['mode'] === 'paylink' && $this->paylinkService->isConfigured()) {
            $baseAppUrl = rtrim((string) config('app.url'), '/');
            $callbackUrl = "{$baseAppUrl}/dashboard?billing=return&invoice={$invoice->id}";
            $cancelUrl = "{$baseAppUrl}/dashboard?billing=cancelled&invoice={$invoice->id}";
            $user = $ctx->user();
            $checkout = $this->paylinkService->createHostedInvoice(
                invoice: $invoice,
                plan: $plan,
                callbackUrl: $callbackUrl,
                cancelUrl: $cancelUrl,
                clientName: (string) ($user?->name ?? 'Customer'),
                clientEmail: (string) ($user?->email ?? 'customer@deploypilot.local'),
                clientMobile: (string) ($validated['client_mobile'] ?? '0500000000'),
            );
        }

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'invoice' => $invoice->fresh(),
                'checkout' => $checkout,
                'notice' => 'Service is NOT activated by client redirect. Activation occurs strictly via verified Paylink webhook.',
            ],
        ], 201);
    }

    /**
     * Sandbox-only helper allowing local testers/UI to fire a genuinely HMAC-signed webhook against an open sandbox invoice.
     */
    public function simulateSandboxWebhook(Request $request, Invoice $invoice, AuthContext $ctx): JsonResponse
    {
        $tenant = $ctx->tenant();
        if (! $tenant || $invoice->tenant_id !== $tenant->id) {
            throw new ApiProblemException(403, 'FORBIDDEN_INVOICE', 'You cannot access this invoice.');
        }

        $this->guard->assertHumanTenantRole($ctx, $tenant, ['owner', 'admin', 'billing']);

        $signed = $this->billingService->buildSignedSandboxWebhookPayload($invoice);
        $result = $this->billingService->processSignedWebhook(
            provider: 'sandbox',
            rawBody: $signed['raw_body'],
            timestampHeader: $signed['timestamp'],
            signatureHeader: $signed['signature'],
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $result,
        ]);
    }

    public function webhook(Request $request, string $provider): JsonResponse
    {
        $rawBody = (string) $request->getContent();

        if ($provider === 'paylink') {
            $result = $this->paylinkService->processWebhook(
                rawBody: $rawBody,
                authorizationHeader: (string) $request->header('Authorization', ''),
            );

            return response()->json([
                'request_id' => $request->attributes->get('request_id'),
                'data' => $result,
            ]);
        }

        $timestamp = (string) $request->header('X-Webhook-Timestamp', '');
        $signature = (string) $request->header('X-Webhook-Signature', '');

        $result = $this->billingService->processSignedWebhook(
            provider: $provider,
            rawBody: $rawBody,
            timestampHeader: $timestamp,
            signatureHeader: $signature,
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $result,
        ]);
    }
}
