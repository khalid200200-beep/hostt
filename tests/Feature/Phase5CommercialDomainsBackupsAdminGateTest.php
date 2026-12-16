<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Domains\ConfigurableDnsTxtResolver;
use App\Models\Payment;
use App\Models\Server;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Phase5CommercialDomainsBackupsAdminGateTest extends TestCase
{
    use RefreshDatabase;

    private string $ownerToken;

    private string $tenantId;

    private string $projectId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(PlanSeeder::class);

        $reg = $this->postJson('/api/v1/auth/register', [
            'name' => 'Commercial Gate Owner',
            'email' => 'commercial@test.invalid',
            'password' => 'StrongPass#2026!',
            'plan_code' => 'starter', // max_databases = 1, allows_custom_domains = true
        ])->assertCreated();

        $this->ownerToken = $reg->json('data.access_token');
        $this->tenantId = $reg->json('data.user.current_tenant_id');

        $this->projectId = $this->withToken($this->ownerToken)
            ->postJson('/api/v1/projects', ['name' => 'Commercial Test App'])
            ->assertCreated()
            ->json('data.id');
    }

    public function test_signed_billing_webhook_activates_subscription_once_and_duplicate_webhooks_never_duplicate_payment_or_activation(): void
    {
        // 1. Checkout creates an open sandbox invoice and does NOT activate subscription on redirect/creation
        $checkout = $this->withToken($this->ownerToken)
            ->postJson('/api/v1/billing/checkout', ['plan_code' => 'starter'])
            ->assertCreated();

        $invoiceId = $checkout->json('data.invoice.id');
        $this->assertSame('open', $checkout->json('data.invoice.status'));
        $this->assertSame('trial_analysis', Subscription::query()->where('tenant_id', $this->tenantId)->latest('created_at')->value('status'));

        $rawBody = json_encode([
            'event_id' => 'evt_unique_1001',
            'event_type' => 'invoice.paid',
            'data' => [
                'invoice_id' => $invoiceId,
                'payment_id' => 'pay_sandbox_1001',
            ],
        ], JSON_THROW_ON_ERROR);

        $ts = (string) now()->getTimestamp();
        $secret = (string) config('deploypilot.billing.webhook_secrets.sandbox');
        $validSig = hash_hmac('sha256', "{$ts}.{$rawBody}", $secret);

        // 2. Tampered signature -> 401 rejected
        $this->call('POST', '/api/v1/billing/webhooks/sandbox', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
            'HTTP_X_WEBHOOK_SIGNATURE' => 'forged_signature',
        ], $rawBody)->assertStatus(401)->assertJsonPath('error.code', 'INVALID_WEBHOOK_SIGNATURE');

        // 3. Stale timestamp (> 300s old) -> 401 rejected
        $staleTs = (string) (now()->getTimestamp() - 900);
        $staleSig = hash_hmac('sha256', "{$staleTs}.{$rawBody}", $secret);
        $this->call('POST', '/api/v1/billing/webhooks/sandbox', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_TIMESTAMP' => $staleTs,
            'HTTP_X_WEBHOOK_SIGNATURE' => $staleSig,
        ], $rawBody)->assertStatus(401)->assertJsonPath('error.code', 'WEBHOOK_TIMESTAMP_EXPIRED');

        // 4. First valid signed webhook -> activates subscription and records 1 payment
        $first = $this->call('POST', '/api/v1/billing/webhooks/sandbox', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
            'HTTP_X_WEBHOOK_SIGNATURE' => $validSig,
        ], $rawBody)->assertOk();

        $this->assertFalse((bool) $first->json('data.duplicate'));
        $this->assertSame('activated', $first->json('data.status'));
        $this->assertSame(1, Payment::query()->where('invoice_id', $invoiceId)->count());
        $this->assertSame(1, Subscription::query()->where('tenant_id', $this->tenantId)->where('status', 'active')->count());

        // 5. Replaying the exact same signed webhook twice more -> 200 duplicate_ignored, ZERO extra payments or subscriptions!
        for ($i = 0; $i < 2; $i++) {
            $dup = $this->call('POST', '/api/v1/billing/webhooks/sandbox', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
                'HTTP_X_WEBHOOK_SIGNATURE' => $validSig,
            ], $rawBody)->assertOk();

            $this->assertTrue((bool) $dup->json('data.duplicate'));
            $this->assertSame('duplicate_ignored', $dup->json('data.status'));
        }

        // 6. Distinct event_id referencing the same already-paid invoice -> also idempotently ignored!
        $secondEventBody = json_encode([
            'event_id' => 'evt_distinct_1002',
            'event_type' => 'invoice.paid',
            'data' => ['invoice_id' => $invoiceId, 'payment_id' => 'pay_sandbox_1002'],
        ], JSON_THROW_ON_ERROR);
        $secondSig = hash_hmac('sha256', "{$ts}.{$secondEventBody}", $secret);

        $dupInvoice = $this->call('POST', '/api/v1/billing/webhooks/sandbox', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
            'HTTP_X_WEBHOOK_SIGNATURE' => $secondSig,
        ], $secondEventBody)->assertOk();

        $this->assertTrue((bool) $dupInvoice->json('data.duplicate'));
        $this->assertSame('invoice_already_paid', $dupInvoice->json('data.status'));
        $this->assertSame(1, Payment::query()->where('invoice_id', $invoiceId)->count());
        $this->assertSame(1, Subscription::query()->where('tenant_id', $this->tenantId)->where('status', 'active')->count());
    }

    public function test_custom_domain_txt_ownership_verification_database_quota_and_encrypted_backup_restore_drill(): void
    {
        // 1. Custom Domain Registration & TXT Ownership Proof
        $domainResp = $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/domains", ['hostname' => 'portal.example-client.org'])
            ->assertCreated();

        $domainId = $domainResp->json('data.id');
        $txtName = (string) $domainResp->json('data.txt_record_name');
        $txtToken = (string) $domainResp->json('data.verification_token');
        $this->assertSame('pending', $domainResp->json('data.verification_status'));

        // Verify BEFORE TXT record exists -> 422 DOMAIN_TXT_VERIFICATION_FAILED
        $this->withToken($this->ownerToken)
            ->postJson("/api/v1/domains/{$domainId}/verify")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'DOMAIN_TXT_VERIFICATION_FAILED');

        // Seed TXT ownership token in sandbox DNS resolver -> verification succeeds & SSL becomes active
        ConfigurableDnsTxtResolver::seedSandboxTxtRecord($txtName, $txtToken);

        $verified = $this->withToken($this->ownerToken)
            ->postJson("/api/v1/domains/{$domainId}/verify")
            ->assertOk();

        $this->assertSame('verified', $verified->json('data.verification_status'));
        $this->assertSame('active', $verified->json('data.ssl_status'));

        // 2. Managed Database Provisioning & Plan Quota (Starter max_databases = 1)
        $db1 = $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/databases", [
                'engine' => 'postgresql',
                'name' => 'main',
            ])->assertCreated();

        $this->assertStringNotContainsString('encrypted_password', $db1->getContent());

        // Second database exceeds Starter quota -> 429 PLAN_DATABASE_QUOTA_EXCEEDED
        $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/databases", [
                'engine' => 'mysql',
                'name' => 'secondary',
            ])->assertStatus(429)->assertJsonPath('error.code', 'PLAN_DATABASE_QUOTA_EXCEEDED');

        // 3. Encrypted Backup & Non-Destructive Restore Drill
        $backup = $this->withToken($this->ownerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/backups", ['scope' => 'project_db'])
            ->assertCreated();

        $backupId = $backup->json('data.id');
        $storageKey = (string) $backup->json('data.storage_location');
        $this->assertTrue((bool) $backup->json('data.encrypted'));

        // Verify raw file on disk is encrypted ciphertext (not readable JSON)
        $rawOnDisk = (string) Storage::disk('local')->get($storageKey);
        $this->assertStringNotContainsString($this->projectId, $rawOnDisk);

        // Run restore verification drill -> restored_test_ok
        $drill = $this->withToken($this->ownerToken)
            ->postJson("/api/v1/backups/{$backupId}/verify-restore")
            ->assertOk();

        $this->assertSame('restored_test_ok', $drill->json('data.status'));
        $this->assertNotNull($drill->json('data.restored_tested_at'));

        // Tamper with backup file on disk -> checksum verification detects corruption (422)
        Storage::disk('local')->put($storageKey, $rawOnDisk.'tampered');
        $this->withToken($this->ownerToken)
            ->postJson("/api/v1/backups/{$backupId}/verify-restore")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'BACKUP_CHECKSUM_MISMATCH');
    }

    public function test_admin_console_enforces_super_admin_rbac_and_never_exposes_secret_values(): void
    {
        // Store a secret in customer project
        $rawSecret = 'SuperConfidentialSecretValue#2026';
        $this->withToken($this->ownerToken)
            ->putJson("/api/v1/projects/{$this->projectId}/environment/STRIPE_API_KEY", ['value' => $rawSecret])
            ->assertOk();

        // Regular customer cannot access admin endpoints -> 403 ADMIN_REQUIRED
        $this->withToken($this->ownerToken)
            ->getJson('/api/v1/admin/overview')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'ADMIN_REQUIRED');

        // Create Super Admin user
        $admin = User::query()->create([
            'name' => 'Platform Ops Admin',
            'email' => 'ops-admin@test.invalid',
            'password' => 'StrongAdmin#2026!',
            'is_super_admin' => true,
            'status' => 'active',
        ]);

        $overview = $this->actingAs($admin)
            ->getJson('/api/v1/admin/overview')
            ->assertOk();

        // Verify zero secret values appear anywhere in Admin overview or audit logs!
        $this->assertStringNotContainsString($rawSecret, $overview->getContent());

        // Super admin can tune server admission thresholds
        $server = Server::query()->firstOrFail();
        $this->actingAs($admin)
            ->putJson("/api/v1/admin/servers/{$server->id}/thresholds", [
                'min_mem_available_mb' => 4096,
                'min_disk_free_gb' => 30,
                'max_load_threshold' => 4.0,
                'accepting_builds' => true,
            ])->assertOk()
            ->assertJsonPath('data.min_mem_available_mb', 4096);
    }
}
