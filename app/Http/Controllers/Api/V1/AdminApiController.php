<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Deployments\DeploymentService;
use App\Domain\Deployments\ServerTelemetryService;
use App\Domain\Identity\AuthContext;
use App\Domain\Identity\TenantRegistrationService;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\SecretRedactor;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Deployment;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\Project;
use App\Models\Server;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

class AdminApiController extends Controller
{
    public function __construct(
        private readonly DeploymentService $deploymentService,
        private readonly ServerTelemetryService $telemetryService,
        private readonly AuditLogger $auditLogger,
        private readonly SecretRedactor $redactor,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $servers = Server::query()->orderBy('name')->get()->map(function (Server $s) {
            $synced = $this->telemetryService->syncHostTelemetry($s);

            return array_merge(
                $synced->toArray(),
                ['admission' => $synced->checkAdmission()]
            );
        });

        $auditLogs = AuditLog::query()
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'tenant_id' => $log->tenant_id,
                'project_id' => $log->project_id,
                'actor_type' => $log->actor_type,
                'actor_id' => $log->actor_id,
                'action' => $log->action,
                'target_type' => $log->target_type,
                'target_id' => $log->target_id,
                'request_id' => $log->request_id,
                'metadata' => $this->redactor->redactArray((array) ($log->metadata ?? [])),
                'created_at' => $log->created_at?->toIso8601String(),
            ]);

        $aiSettings = PlatformSetting::getValue('ai_config', [
            'provider' => config('deploypilot.ai.provider', 'mock'),
            'base_url' => config('deploypilot.ai.deepseek_base_url', 'https://api.deepseek.com/v1'),
            'model' => config('deploypilot.ai.deepseek_model', 'deepseek-chat'),
        ]);
        // Never expose encrypted_api_key in overview!
        $hasCustomKey = ! empty($aiSettings['encrypted_api_key']);
        unset($aiSettings['encrypted_api_key']);
        $aiSettings['has_api_key'] = $hasCustomKey;

        $securitySettings = PlatformSetting::getValue('security_policy', [
            'registration_mode' => 'public',
        ]);

        $users = User::query()
            ->with(['currentTenant:id,name,slug,status'])
            ->latest('id')
            ->limit(100)
            ->get([
                'id',
                'name',
                'email',
                'status',
                'is_super_admin',
                'locale',
                'email_verified_at',
                'current_tenant_id',
                'created_at',
            ]);

        $subscriptions = Subscription::query()
            ->with(['tenant:id,name,slug', 'plan:id,code,name_ar,name_en,price_monthly_sar'])
            ->latest()
            ->limit(100)
            ->get();

        $invoices = Invoice::query()
            ->with(['tenant:id,name,slug'])
            ->latest()
            ->limit(100)
            ->get();

        $payments = Payment::query()
            ->with(['tenant:id,name,slug', 'invoice:id,number,amount_sar,currency,status,is_sandbox,metadata'])
            ->latest()
            ->limit(100)
            ->get();

        $summary = [
            'users_total' => User::query()->count(),
            'users_active' => User::query()->where('status', 'active')->count(),
            'users_super_admins' => User::query()->where('is_super_admin', true)->count(),
            'tenants_total' => Tenant::query()->count(),
            'projects_total' => Project::query()->count(),
            'projects_live' => Project::query()->where('status', 'active')->count(),
            'subscriptions_active' => Subscription::query()->where('status', 'active')->count(),
            'invoices_total' => Invoice::query()->count(),
            'invoices_paid' => Invoice::query()->where('status', 'paid')->count(),
            'revenue_live_sar' => (int) Payment::query()->where('status', 'succeeded')->where('is_sandbox', false)->sum('amount_sar'),
            'revenue_sandbox_sar' => (int) Payment::query()->where('status', 'succeeded')->where('is_sandbox', true)->sum('amount_sar'),
        ];

        $billingSettings = PlatformSetting::getValue('billing_config', [
            'mode' => config('deploypilot.billing.mode', 'sandbox'),
            'vat_rate' => config('deploypilot.billing.vat_rate', 0.15),
            'paylink_environment' => config('deploypilot.billing.paylink.environment', 'test'),
            'paylink_base_url' => config('deploypilot.billing.paylink.base_url', ''),
            'paylink_api_id' => config('deploypilot.billing.paylink.api_id', ''),
        ]);
        $hasPaylinkSecret = ! empty($billingSettings['encrypted_paylink_secret_key']) || (string) config('deploypilot.billing.paylink.secret_key', '') !== '';
        $hasPaylinkWebhook = ! empty($billingSettings['encrypted_paylink_webhook_secret']) || (string) config('deploypilot.billing.webhook_secrets.paylink', '') !== '';
        unset($billingSettings['encrypted_paylink_secret_key'], $billingSettings['encrypted_paylink_webhook_secret']);
        $billingSettings['has_paylink_secret_key'] = $hasPaylinkSecret;
        $billingSettings['has_paylink_webhook_secret'] = $hasPaylinkWebhook;
        $billingSettings['webhook_url'] = rtrim((string) config('app.url'), '/').'/api/v1/billing/webhooks/paylink';

        $mailSettings = PlatformSetting::getValue('mail_config', [
            'mailer' => config('mail.default', 'log'),
            'host' => config('mail.mailers.smtp.host', 'smtp.resend.com'),
            'port' => (int) config('mail.mailers.smtp.port', 465),
            'scheme' => (string) (config('mail.mailers.smtp.scheme', 'smtps') ?: 'smtps'),
            'username' => (string) (config('mail.mailers.smtp.username', 'resend') ?: 'resend'),
            'from_address' => (string) config('mail.from.address', 'noreply@app5.autobrowser.si'),
            'from_name' => (string) config('mail.from.name', 'DeployPilot'),
        ]);
        $hasMailPassword = ! empty($mailSettings['encrypted_password']);
        unset($mailSettings['encrypted_password']);
        $mailSettings['has_password'] = $hasMailPassword;

        $platformSettings = PlatformSetting::getValue('platform_config', [
            'platform_name' => (string) config('app.name', 'DeployPilot'),
            'apps_domain' => (string) config('deploypilot.apps_base_domain', 'apps.app5.autobrowser.si'),
            'dns_mode' => (string) config('deploypilot.dns.mode', 'native_dns'),
            'acme_mode' => (string) config('deploypilot.dns.acme_mode', 'sandbox'),
            'acme_email' => (string) config('deploypilot.dns.acme_email', ''),
            'acme_webhook_url' => (string) config('deploypilot.dns.acme_webhook_url', ''),
            'show_sandbox_banner' => true,
        ]);
        $hasAcmeSecret = ! empty($platformSettings['encrypted_acme_webhook_secret']);
        unset($platformSettings['encrypted_acme_webhook_secret']);
        $platformSettings['has_acme_webhook_secret'] = $hasAcmeSecret;

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'summary' => $summary,
                'users' => $users,
                'tenants' => Tenant::query()->with(['owner:id,name,email,status', 'activeSubscription.plan'])->withCount('projects')->latest()->limit(100)->get(),
                'projects' => Project::query()->with(['tenant:id,name,slug,status', 'currentRelease'])->latest()->limit(100)->get(),
                'plans' => Plan::query()->orderBy('price_monthly_sar')->get(),
                'subscriptions' => $subscriptions,
                'invoices' => $invoices,
                'payments' => $payments,
                'deployment_queue' => Deployment::query()->with('project:id,name,subdomain')->latest()->limit(50)->get(),
                'servers' => $servers,
                'ai_settings' => $aiSettings,
                'security_settings' => $securitySettings,
                'billing_settings' => $billingSettings,
                'mail_settings' => $mailSettings,
                'platform_settings' => $platformSettings,
                'templates' => config('deploypilot.frameworks', []),
                'audit_logs' => $auditLogs,
            ],
        ]);
    }

    public function updateAiSettings(Request $request, AuthContext $ctx): JsonResponse
    {
        $validated = $request->validate([
            'provider' => ['required', 'string', 'in:mock,deepseek,openai_compatible,disabled'],
            'base_url' => ['sometimes', 'nullable', 'url', 'max:255'],
            'model' => ['required', 'string', 'max:120'],
            'api_key' => ['sometimes', 'nullable', 'string', 'max:256'],
        ]);

        $existing = PlatformSetting::getValue('ai_config', []);
        $payload = [
            'provider' => $validated['provider'],
            'base_url' => $validated['base_url'] ?? ($existing['base_url'] ?? 'https://api.deepseek.com/v1'),
            'model' => $validated['model'],
            'encrypted_api_key' => $existing['encrypted_api_key'] ?? null,
        ];

        if (! empty($validated['api_key'])) {
            $payload['encrypted_api_key'] = Crypt::encryptString((string) $validated['api_key']);
        }

        PlatformSetting::putValue('ai_config', $payload, $ctx->user()?->id);

        $this->auditLogger->record(
            action: 'admin.ai_settings_updated',
            targetType: 'platform_setting',
            targetId: 'ai_config',
            actorType: 'admin',
            actorId: $ctx->actorId(),
            metadata: [
                'provider' => $payload['provider'],
                'model' => $payload['model'],
                'base_url' => $payload['base_url'],
            ]
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'provider' => $payload['provider'],
                'base_url' => $payload['base_url'],
                'model' => $payload['model'],
                'has_api_key' => ! empty($payload['encrypted_api_key']),
            ],
        ]);
    }

    public function updateSecuritySettings(Request $request, AuthContext $ctx): JsonResponse
    {
        $validated = $request->validate([
            'registration_mode' => ['required', 'string', 'in:public,operator_only'],
        ]);

        PlatformSetting::putValue('security_policy', $validated, $ctx->user()?->id);

        $this->auditLogger->record(
            action: 'admin.security_settings_updated',
            targetType: 'platform_setting',
            targetId: 'security_policy',
            actorType: 'admin',
            actorId: $ctx->actorId(),
            metadata: $validated
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $validated,
        ]);
    }

    public function registerServer(Request $request, AuthContext $ctx): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120', 'unique:servers,name'],
            'role' => ['required', 'string', 'in:isolated_worker,build_node,runtime_node'],
            'endpoint_url' => ['sometimes', 'nullable', 'url', 'max:255'],
            'total_vcpu' => ['required', 'integer', 'min:1', 'max:256'],
            'total_ram_mb' => ['required', 'integer', 'min:1024', 'max:524288'],
            'max_concurrent_builds' => ['sometimes', 'integer', 'min:1', 'max:16'],
        ]);

        $server = Server::query()->create([
            'name' => $validated['name'],
            'role' => $validated['role'],
            'endpoint_url' => $validated['endpoint_url'] ?? null,
            'total_vcpu' => $validated['total_vcpu'],
            'total_ram_mb' => $validated['total_ram_mb'],
            'mem_available_mb' => (int) ($validated['total_ram_mb'] * 0.8),
            'disk_free_gb' => 100,
            'load_average' => 0.1,
            'min_mem_available_mb' => 3072,
            'min_disk_free_gb' => 25,
            'max_load_threshold' => 4.50,
            'max_concurrent_builds' => (int) ($validated['max_concurrent_builds'] ?? 1),
            'accepting_builds' => true,
            'measured_at' => now(),
        ]);

        $this->auditLogger->record(
            action: 'admin.server_registered',
            targetType: 'server',
            targetId: $server->id,
            actorType: 'admin',
            actorId: $ctx->actorId(),
            metadata: ['name' => $server->name, 'role' => $server->role]
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $server,
        ], 201);
    }

    public function pruneBuildCache(Request $request, Server $server, AuthContext $ctx): JsonResponse
    {
        $result = $this->telemetryService->pruneTemporaryBuildArtifacts();
        $synced = $this->telemetryService->syncHostTelemetry($server, true);

        $this->auditLogger->record(
            action: 'admin.server_cache_pruned',
            targetType: 'server',
            targetId: $server->id,
            actorType: 'admin',
            actorId: $ctx->actorId(),
            metadata: $result
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'prune_result' => $result,
                'server' => $synced,
            ],
        ]);
    }

    public function toggleTenantSuspension(Request $request, Tenant $tenant, AuthContext $ctx): JsonResponse
    {
        $validated = $request->validate([
            'suspend' => ['required', 'boolean'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:190'],
        ]);

        $suspend = (bool) $validated['suspend'];
        $tenant->update([
            'status' => $suspend ? 'suspended' : 'active',
            'suspended_reason' => $suspend ? ($validated['reason'] ?? 'Suspended by platform administrator') : null,
        ]);

        $this->auditLogger->record(
            action: $suspend ? 'admin.tenant_suspended' : 'admin.tenant_unsuspended',
            targetType: 'tenant',
            targetId: $tenant->id,
            tenantId: $tenant->id,
            actorType: 'admin',
            actorId: $ctx->actorId(),
            metadata: ['reason' => $tenant->suspended_reason]
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $tenant->fresh(),
        ]);
    }

    public function stopProjectDeployments(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $activeDeployments = $project->deployments()
            ->whereNotIn('state', ['LIVE', 'FAILED', 'CANCELLED', 'SUSPENDED'])
            ->get();

        $cancelledIds = [];
        foreach ($activeDeployments as $dep) {
            $this->deploymentService->cancelDeployment($dep, $ctx);
            $cancelledIds[] = $dep->id;
        }

        if ($request->boolean('suspend_project')) {
            $project->update([
                'status' => 'suspended',
                'suspended_reason' => (string) $request->input('reason', 'Suspended by platform administrator'),
            ]);
        }

        $this->auditLogger->record(
            action: 'admin.project_deployments_stopped',
            targetType: 'project',
            targetId: $project->id,
            tenantId: $project->tenant_id,
            projectId: $project->id,
            actorType: 'admin',
            actorId: $ctx->actorId(),
            metadata: ['cancelled_count' => count($cancelledIds), 'suspended' => $project->status === 'suspended']
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'project' => $project->fresh(),
                'cancelled_deployment_ids' => $cancelledIds,
            ],
        ]);
    }

    public function updateServerThresholds(Request $request, Server $server, AuthContext $ctx): JsonResponse
    {
        $validated = $request->validate([
            'min_mem_available_mb' => ['required', 'integer', 'min:1024', 'max:65536'],
            'min_disk_free_gb' => ['required', 'integer', 'min:10', 'max:2000'],
            'max_load_threshold' => ['required', 'numeric', 'min:0.5', 'max:64'],
            'accepting_builds' => ['required', 'boolean'],
            'max_concurrent_builds' => ['sometimes', 'integer', 'min:1', 'max:16'],
            'use_live_host_telemetry' => ['sometimes', 'boolean'],
        ]);

        $server->update($validated);

        $this->auditLogger->record(
            action: 'admin.server_thresholds_updated',
            targetType: 'server',
            targetId: $server->id,
            actorType: 'admin',
            actorId: $ctx->actorId(),
            metadata: $validated
        );

        $fresh = $server->fresh();

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => array_merge($fresh->toArray(), ['admission' => $fresh->checkAdmission()]),
        ]);
    }

    public function updatePlan(Request $request, Plan $plan, AuthContext $ctx): JsonResponse
    {
        $validated = $request->validate([
            'price_monthly_sar' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'max_projects' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'max_ram_mb' => ['sometimes', 'integer', 'min:128', 'max:32768'],
            'max_storage_mb' => ['sometimes', 'integer', 'min:256', 'max:512000'],
            'max_databases' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $plan->update($validated);

        $this->auditLogger->record(
            action: 'admin.plan_updated',
            targetType: 'plan',
            targetId: $plan->id,
            actorType: 'admin',
            actorId: $ctx->actorId(),
            metadata: $validated
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $plan->fresh(),
        ]);
    }

    public function createUser(Request $request, AuthContext $ctx, TenantRegistrationService $registrationService): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'max:120'],
            'locale' => ['sometimes', 'string', 'in:ar,en'],
            'workspace_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'plan_code' => ['sometimes', 'nullable', 'string', 'max:64'],
            'is_super_admin' => ['sometimes', 'boolean'],
            'activate_subscription' => ['sometimes', 'boolean'],
        ]);

        $user = $registrationService->registerCustomer(
            name: (string) $validated['name'],
            email: (string) $validated['email'],
            password: (string) $validated['password'],
            locale: (string) ($validated['locale'] ?? 'ar'),
            workspaceName: $validated['workspace_name'] ?? null,
            planCode: $validated['plan_code'] ?? 'starter',
        );

        $user->update([
            'is_super_admin' => (bool) ($validated['is_super_admin'] ?? false),
            'email_verified_at' => now(),
            'status' => 'active',
        ]);

        if (! empty($validated['activate_subscription']) && $user->current_tenant_id) {
            Subscription::query()
                ->where('tenant_id', $user->current_tenant_id)
                ->update([
                    'status' => 'active',
                    'current_period_end' => now()->addMonth(),
                ]);
        }

        $this->auditLogger->record(
            action: 'admin.user_created',
            targetType: 'user',
            targetId: (string) $user->id,
            tenantId: $user->current_tenant_id,
            actorType: 'admin',
            actorId: $ctx->actorId(),
            metadata: [
                'email' => $user->email,
                'is_super_admin' => $user->is_super_admin,
                'plan_code' => $validated['plan_code'] ?? 'starter',
            ]
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $user->fresh()->load('currentTenant:id,name,slug,status'),
        ], 201);
    }

    public function updateUser(Request $request, User $user, AuthContext $ctx): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'string', 'in:active,suspended'],
            'is_super_admin' => ['sometimes', 'boolean'],
        ]);

        $actingUserId = $ctx->user()?->id;
        if ($actingUserId !== null && $actingUserId === $user->id) {
            if (($validated['status'] ?? $user->status) === 'suspended') {
                return response()->json([
                    'request_id' => $request->attributes->get('request_id'),
                    'error' => [
                        'code' => 'SELF_SUSPEND_FORBIDDEN',
                        'message' => 'Cannot suspend your own administrator account.',
                    ],
                ], 422);
            }
            if (array_key_exists('is_super_admin', $validated) && ! $validated['is_super_admin']) {
                return response()->json([
                    'request_id' => $request->attributes->get('request_id'),
                    'error' => [
                        'code' => 'SELF_DEMOTE_FORBIDDEN',
                        'message' => 'Cannot remove super administrator privilege from your own account.',
                    ],
                ], 422);
            }
        }

        $user->update($validated);

        $this->auditLogger->record(
            action: 'admin.user_updated',
            targetType: 'user',
            targetId: (string) $user->id,
            tenantId: $user->current_tenant_id,
            actorType: 'admin',
            actorId: $ctx->actorId(),
            metadata: $validated
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $user->fresh()->load('currentTenant:id,name,slug,status'),
        ]);
    }

    public function updateBillingSettings(Request $request, AuthContext $ctx): JsonResponse
    {
        $validated = $request->validate([
            'mode' => ['required', 'string', 'in:sandbox,paylink,stripe'],
            'vat_rate' => ['required', 'numeric', 'min:0', 'max:1'],
            'paylink_environment' => ['required', 'string', 'in:test,production'],
            'paylink_base_url' => ['sometimes', 'nullable', 'url', 'max:255'],
            'paylink_api_id' => ['sometimes', 'nullable', 'string', 'max:190'],
            'paylink_secret_key' => ['sometimes', 'nullable', 'string', 'max:255'],
            'paylink_webhook_secret' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $existing = PlatformSetting::getValue('billing_config', []);
        $payload = [
            'mode' => $validated['mode'],
            'vat_rate' => round((float) $validated['vat_rate'], 4),
            'paylink_environment' => $validated['paylink_environment'],
            'paylink_base_url' => $validated['paylink_base_url'] ?? '',
            'paylink_api_id' => $validated['paylink_api_id'] ?? ($existing['paylink_api_id'] ?? ''),
            'encrypted_paylink_secret_key' => $existing['encrypted_paylink_secret_key'] ?? null,
            'encrypted_paylink_webhook_secret' => $existing['encrypted_paylink_webhook_secret'] ?? null,
        ];

        if (! empty($validated['paylink_secret_key'])) {
            $payload['encrypted_paylink_secret_key'] = Crypt::encryptString((string) $validated['paylink_secret_key']);
        }
        if (! empty($validated['paylink_webhook_secret'])) {
            $payload['encrypted_paylink_webhook_secret'] = Crypt::encryptString((string) $validated['paylink_webhook_secret']);
        }

        PlatformSetting::putValue('billing_config', $payload, $ctx->user()?->id);

        $this->auditLogger->record(
            action: 'admin.billing_settings_updated',
            targetType: 'platform_setting',
            targetId: 'billing_config',
            actorType: 'admin',
            actorId: $ctx->actorId(),
            metadata: [
                'mode' => $payload['mode'],
                'vat_rate' => $payload['vat_rate'],
                'paylink_environment' => $payload['paylink_environment'],
                'has_api_id' => $payload['paylink_api_id'] !== '',
            ]
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'mode' => $payload['mode'],
                'vat_rate' => $payload['vat_rate'],
                'paylink_environment' => $payload['paylink_environment'],
                'paylink_api_id' => $payload['paylink_api_id'],
                'has_paylink_secret_key' => ! empty($payload['encrypted_paylink_secret_key']),
                'has_paylink_webhook_secret' => ! empty($payload['encrypted_paylink_webhook_secret']),
            ],
        ]);
    }

    public function updateMailSettings(Request $request, AuthContext $ctx): JsonResponse
    {
        $validated = $request->validate([
            'mailer' => ['required', 'string', 'in:log,smtp'],
            'host' => ['required', 'string', 'max:190'],
            'port' => ['required', 'integer', 'min:1', 'max:65535'],
            'scheme' => ['sometimes', 'nullable', 'string', 'in:smtps,smtp,tls,ssl'],
            'username' => ['sometimes', 'nullable', 'string', 'max:190'],
            'password' => ['sometimes', 'nullable', 'string', 'max:255'],
            'from_address' => ['required', 'email', 'max:190'],
            'from_name' => ['required', 'string', 'max:120'],
        ]);

        $existing = PlatformSetting::getValue('mail_config', []);
        $payload = [
            'mailer' => $validated['mailer'],
            'host' => $validated['host'],
            'port' => (int) $validated['port'],
            'scheme' => $validated['scheme'] ?? 'smtps',
            'username' => $validated['username'] ?? '',
            'encrypted_password' => $existing['encrypted_password'] ?? null,
            'from_address' => $validated['from_address'],
            'from_name' => $validated['from_name'],
        ];

        if (! empty($validated['password'])) {
            $payload['encrypted_password'] = Crypt::encryptString((string) $validated['password']);
        }

        PlatformSetting::putValue('mail_config', $payload, $ctx->user()?->id);

        $this->auditLogger->record(
            action: 'admin.mail_settings_updated',
            targetType: 'platform_setting',
            targetId: 'mail_config',
            actorType: 'admin',
            actorId: $ctx->actorId(),
            metadata: [
                'mailer' => $payload['mailer'],
                'host' => $payload['host'],
                'port' => $payload['port'],
                'from_address' => $payload['from_address'],
            ]
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'mailer' => $payload['mailer'],
                'host' => $payload['host'],
                'port' => $payload['port'],
                'scheme' => $payload['scheme'],
                'username' => $payload['username'],
                'from_address' => $payload['from_address'],
                'from_name' => $payload['from_name'],
                'has_password' => ! empty($payload['encrypted_password']),
            ],
        ]);
    }

    public function updatePlatformSettings(Request $request, AuthContext $ctx): JsonResponse
    {
        $validated = $request->validate([
            'platform_name' => ['required', 'string', 'max:120'],
            'apps_domain' => ['required', 'string', 'max:190'],
            'dns_mode' => ['required', 'string', 'in:sandbox,native_dns'],
            'acme_mode' => ['required', 'string', 'in:sandbox,webhook'],
            'acme_email' => ['sometimes', 'nullable', 'email', 'max:190'],
            'acme_webhook_url' => ['sometimes', 'nullable', 'url', 'max:255'],
            'acme_webhook_secret' => ['sometimes', 'nullable', 'string', 'max:255'],
            'show_sandbox_banner' => ['sometimes', 'boolean'],
        ]);

        $existing = PlatformSetting::getValue('platform_config', []);
        $payload = [
            'platform_name' => $validated['platform_name'],
            'apps_domain' => $validated['apps_domain'],
            'dns_mode' => $validated['dns_mode'],
            'acme_mode' => $validated['acme_mode'],
            'acme_email' => $validated['acme_email'] ?? '',
            'acme_webhook_url' => $validated['acme_webhook_url'] ?? '',
            'encrypted_acme_webhook_secret' => $existing['encrypted_acme_webhook_secret'] ?? null,
            'show_sandbox_banner' => (bool) ($validated['show_sandbox_banner'] ?? true),
        ];

        if (! empty($validated['acme_webhook_secret'])) {
            $payload['encrypted_acme_webhook_secret'] = Crypt::encryptString((string) $validated['acme_webhook_secret']);
        }

        PlatformSetting::putValue('platform_config', $payload, $ctx->user()?->id);

        $this->auditLogger->record(
            action: 'admin.platform_settings_updated',
            targetType: 'platform_setting',
            targetId: 'platform_config',
            actorType: 'admin',
            actorId: $ctx->actorId(),
            metadata: [
                'platform_name' => $payload['platform_name'],
                'apps_domain' => $payload['apps_domain'],
                'dns_mode' => $payload['dns_mode'],
                'acme_mode' => $payload['acme_mode'],
                'show_sandbox_banner' => $payload['show_sandbox_banner'],
            ]
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'platform_name' => $payload['platform_name'],
                'apps_domain' => $payload['apps_domain'],
                'dns_mode' => $payload['dns_mode'],
                'acme_mode' => $payload['acme_mode'],
                'acme_email' => $payload['acme_email'],
                'acme_webhook_url' => $payload['acme_webhook_url'],
                'show_sandbox_banner' => $payload['show_sandbox_banner'],
                'has_acme_webhook_secret' => ! empty($payload['encrypted_acme_webhook_secret']),
            ],
        ]);
    }
}
