<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('servers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 120)->unique();
            $table->string('role', 32)->default('shared_dev_control');
            $table->unsignedSmallInteger('total_vcpu')->default(6);
            $table->unsignedInteger('total_ram_mb')->default(11264);
            $table->unsignedInteger('mem_available_mb')->default(9318);
            $table->unsignedInteger('disk_free_gb')->default(151);
            $table->decimal('load_average', 5, 2)->default(0.50);
            $table->unsignedInteger('active_containers')->default(0);
            $table->unsignedInteger('min_mem_available_mb')->default(3072);
            $table->unsignedInteger('min_disk_free_gb')->default(25);
            $table->decimal('max_load_threshold', 5, 2)->default(4.50);
            $table->boolean('accepting_builds')->default(true);
            $table->timestamp('measured_at')->nullable();
            $table->timestamps();
        });

        Schema::create('resource_reservations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignUuid('deployment_id')->nullable()->constrained('deployments')->nullOnDelete();
            $table->foreignUuid('server_id')->nullable()->constrained('servers')->nullOnDelete();
            $table->unsignedInteger('ram_mb');
            $table->unsignedInteger('storage_mb');
            $table->unsignedInteger('cpu_millicores')->default(500);
            $table->string('status', 24)->default('reserved');
            $table->timestamp('released_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
        });

        Schema::create('backup_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->nullable()->constrained('tenants')->nullOnDelete();
            $table->foreignUuid('project_id')->nullable()->constrained('projects')->nullOnDelete();
            $table->string('scope', 32);
            $table->string('storage_location');
            $table->boolean('encrypted')->default(true);
            $table->string('checksum_sha256', 64);
            $table->unsignedBigInteger('size_bytes');
            $table->string('status', 32)->default('completed');
            $table->timestamp('retention_until');
            $table->timestamp('restored_tested_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'scope']);
        });

        Schema::create('ai_usage', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('project_id')->nullable()->constrained('projects')->nullOnDelete();
            $table->foreignUuid('analysis_id')->nullable()->constrained('analyses')->nullOnDelete();
            $table->string('provider', 32);
            $table->string('model', 64);
            $table->string('purpose', 64);
            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('completion_tokens')->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->boolean('schema_valid')->default(true);
            $table->string('status', 32)->default('succeeded');
            $table->unsignedInteger('cost_millicents')->default(0);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'created_at']);
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('project_id')->nullable()->index();
            $table->string('actor_type', 24);
            $table->string('actor_id', 64)->nullable();
            $table->string('action', 128);
            $table->string('target_type', 64);
            $table->string('target_id', 64)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('request_id', 64)->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'created_at']);
            $table->index(['action', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('ai_usage');
        Schema::dropIfExists('backup_records');
        Schema::dropIfExists('resource_reservations');
        Schema::dropIfExists('servers');
    }
};
