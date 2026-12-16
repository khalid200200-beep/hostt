<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('slug')->unique();
            $table->foreignId('owner_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 24)->default('active')->index();
            $table->string('suspended_reason')->nullable();
            $table->timestamps();
        });

        Schema::create('tenant_members', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role', 24)->default('owner');
            $table->timestamps();

            $table->unique(['tenant_id', 'user_id']);
            $table->index(['user_id', 'role']);
        });

        Schema::create('plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code', 32)->unique();
            $table->string('name_ar');
            $table->string('name_en');
            $table->unsignedInteger('price_monthly_sar');
            $table->string('currency', 8)->default('SAR');
            $table->boolean('is_market_test')->default(true);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('max_projects');
            $table->unsignedInteger('max_ram_mb');
            $table->unsignedInteger('max_storage_mb');
            $table->unsignedInteger('max_databases')->default(0);
            $table->boolean('allows_dynamic_runtime')->default(true);
            $table->boolean('allows_custom_domains')->default(false);
            $table->unsignedInteger('ai_monthly_quota')->default(20);
            $table->unsignedInteger('build_minutes_monthly')->default(120);
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('plan_id')->constrained('plans');
            $table->string('status', 32)->default('trial_analysis');
            $table->string('provider', 32)->default('sandbox');
            $table->string('external_id')->nullable()->index();
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('subscription_id')->nullable()->constrained('subscriptions')->nullOnDelete();
            $table->string('number', 64)->unique();
            $table->unsignedInteger('amount_sar');
            $table->string('currency', 8)->default('SAR');
            $table->string('status', 24)->default('open');
            $table->boolean('is_sandbox')->default(true);
            $table->timestamp('issued_at');
            $table->timestamp('paid_at')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->string('provider', 32);
            $table->string('provider_payment_id', 128)->nullable();
            $table->string('idempotency_key', 128)->unique();
            $table->unsignedInteger('amount_sar');
            $table->string('currency', 8)->default('SAR');
            $table->string('status', 24)->default('pending');
            $table->boolean('is_sandbox')->default(true);
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
        });

        Schema::create('payment_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('provider', 32);
            $table->string('event_id', 128);
            $table->string('event_type', 64);
            $table->boolean('signature_valid')->default(false);
            $table->string('payload_hash', 64);
            $table->string('status', 32)->default('processed');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_events');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('plans');
        Schema::dropIfExists('tenant_members');
        Schema::dropIfExists('tenants');
    }
};
