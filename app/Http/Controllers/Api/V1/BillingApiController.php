<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Billing\BillingService;
use App\Domain\Billing\MoyasarBillingService;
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
        private readonly MoyasarBillingService $moyasarService,
    ) {}

    public function plans(Request $request): JsonResponse
    {
        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'billing_mode' => config('deploypilot.billing.mode', 'sandbox'),
                'vat_rate' => config('deploypilot.billing.vat_rate', 0.15),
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

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'billing_mode' => config('deploypilot.billing.mode', 'sandbox'),
                'vat_rate' => config('deploypilot.billing.vat_rate', 0.15),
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
        ]);

        $plan = Plan::query()->where('code', $validated['plan_code'])->firstOrFail();
        $invoice = $this->billingService->createCheckoutInvoice($tenant, $plan, $ctx);

        $checkout = null;
        if (config('deploypilot.billing.mode') === 'moyasar' && $this->moyasarService->isConfigured()) {
            $callbackUrl = rtrim((string) config('app.url'), '/').'/dashboard?billing=return&invoice='.$invoice->id;
            $checkout = $this->moyasarService->createHostedInvoice($invoice, $plan, $callbackUrl);
        }

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'invoice' => $invoice->fresh(),
                'checkout' => $checkout,
                'notice' => 'Service is NOT activated by client redirect. Activation occurs strictly via verified signed webhook.',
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

        if ($provider === 'moyasar') {
            $result = $this->moyasarService->processWebhook($rawBody);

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
