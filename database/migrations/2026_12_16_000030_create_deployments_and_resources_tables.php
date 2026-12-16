<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deployments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignUuid('artifact_id')->constrained('artifacts')->cascadeOnDelete();
            $table->foreignUuid('analysis_id')->nullable()->constrained('analyses')->nullOnDelete();
            $table->uuid('release_id')->nullable()->index();
            $table->uuid('previous_release_id')->nullable();
            $table->uuid('target_rollback_release_id')->nullable();
            $table->string('triggered_by_type', 24);
            $table->string('triggered_by_id', 64);
            $table->string('idempotency_key', 128);
            $table->string('state', 32)->default('CREATED');
            $table->string('provider', 32)->default('mock');
            $table->jsonb('build_plan');
            $table->string('candidate_endpoint')->nullable();
            $table->string('health_check_status', 24)->nullable();
            $table->unsignedSmallInteger('health_check_attempts')->default(0);
            $table->boolean('requires_db_migration_approval')->default(false);
            $table->timestamp('db_migration_approved_at')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->unique(['project_id', 'idempotency_key']);
            $table->index(['project_id', 'state']);
        });

        Schema::create('deployment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignUuid('deployment_id')->constrained('deployments')->cascadeOnDelete();
            $table->string('from_state', 32)->nullable();
            $table->string('to_state', 32)->nullable();
            $table->string('phase', 32)->default('lifecycle');
            $table->string('level', 16)->default('info');
            $table->text('message');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['deployment_id', 'id']);
        });

        Schema::create('releases', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignUuid('deployment_id')->constrained('deployments')->cascadeOnDelete();
            $table->foreignUuid('artifact_id')->constrained('artifacts')->cascadeOnDelete();
            $table->unsignedInteger('version_number');
            $table->string('image_reference');
            $table->string('image_digest', 96);
            $table->string('status', 32)->default('candidate');
            $table->boolean('routing_active')->default(false);
            $table->string('container_identifier', 128)->nullable();
            $table->unsignedInteger('upstream_port')->nullable();
            $table->jsonb('health_result')->nullable();
            $table->timestamp('deployed_at')->nullable();
            $table->timestamps();

            $table->unique(['project_id', 'version_number']);
            $table->index(['project_id', 'status']);
        });

        Schema::create('environment_variables', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('key', 128);
            $table->text('encrypted_value');
            $table->string('value_fingerprint', 32);
            $table->boolean('is_secret')->default(true);
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['project_id', 'key']);
        });

        Schema::create('database_resources', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('engine', 24);
            $table->string('name', 64);
            $table->string('status', 24)->default('provisioning');
            $table->string('host');
            $table->unsignedInteger('port');
            $table->string('database_name');
            $table->string('username');
            $table->text('encrypted_password');
            $table->unsignedInteger('storage_quota_mb')->default(512);
            $table->timestamps();

            $table->unique(['project_id', 'name']);
        });

        Schema::create('domains', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('hostname', 255)->unique();
            $table->string('type', 24)->default('custom_domain');
            $table->string('verification_token', 64);
            $table->string('txt_record_name', 255);
            $table->string('verification_status', 24)->default('pending');
            $table->string('ssl_status', 24)->default('pending');
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('ssl_issued_at')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'verification_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('domains');
        Schema::dropIfExists('database_resources');
        Schema::dropIfExists('environment_variables');
        Schema::dropIfExists('releases');
        Schema::dropIfExists('deployment_events');
        Schema::dropIfExists('deployments');
    }
};
