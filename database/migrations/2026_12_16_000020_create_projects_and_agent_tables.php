<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('slug', 120);
            $table->string('subdomain', 160)->unique();
            $table->string('framework', 48)->nullable();
            $table->string('detection_mode', 16)->default('auto');
            $table->string('deploy_method', 16)->default('zip');
            $table->string('status', 24)->default('draft');
            $table->uuid('current_release_id')->nullable()->index();
            $table->unsignedInteger('ram_limit_mb')->default(512);
            $table->unsignedInteger('storage_limit_mb')->default(1024);
            $table->string('suspended_reason')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'slug']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('agent_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('created_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('pairing_code_hash', 64)->unique();
            $table->string('status', 32)->default('pending_approval');
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('exchanged_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('expires_at');
            $table->jsonb('client_metadata')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'status']);
        });

        Schema::create('access_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignUuid('agent_session_id')->constrained('agent_sessions')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('token_prefix', 24);
            $table->string('token_hash', 64)->unique();
            $table->jsonb('scopes');
            $table->timestamp('expires_at');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'revoked_at']);
        });

        Schema::create('uploads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('agent_session_id')->nullable()->constrained('agent_sessions')->nullOnDelete();
            $table->string('source_type', 24)->default('zip_upload');
            $table->string('status', 32)->default('authorized');
            $table->string('storage_disk', 32)->default('local');
            $table->string('storage_key')->unique();
            $table->unsignedBigInteger('max_bytes');
            $table->unsignedBigInteger('actual_bytes')->nullable();
            $table->string('expected_sha256', 64)->nullable();
            $table->string('actual_sha256', 64)->nullable();
            $table->string('signature_nonce', 64);
            $table->timestamp('expires_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('retention_expires_at')->nullable();
            $table->timestamp('deleted_from_storage_at')->nullable();
            $table->string('rejection_code', 64)->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'status']);
        });

        Schema::create('artifacts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignUuid('upload_id')->unique()->constrained('uploads')->cascadeOnDelete();
            $table->string('source_type', 24);
            $table->string('sha256_digest', 64);
            $table->unsignedBigInteger('size_bytes');
            $table->unsignedBigInteger('uncompressed_bytes');
            $table->unsignedInteger('file_count');
            $table->string('storage_disk', 32);
            $table->string('storage_key');
            $table->timestamp('immutable_locked_at');
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'sha256_digest']);
        });

        Schema::create('analyses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignUuid('upload_id')->constrained('uploads')->cascadeOnDelete();
            $table->foreignUuid('artifact_id')->nullable()->constrained('artifacts')->nullOnDelete();
            $table->string('status', 32)->default('queued');
            $table->string('detected_framework', 48)->nullable();
            $table->string('detected_runtime', 48)->nullable();
            $table->jsonb('manifest')->nullable();
            $table->jsonb('build_plan')->nullable();
            $table->jsonb('missing_env_keys')->nullable();
            $table->jsonb('required_services')->nullable();
            $table->jsonb('secret_findings')->nullable();
            $table->jsonb('warnings')->nullable();
            $table->boolean('ai_assisted')->default(false);
            $table->jsonb('ai_suggestions')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analyses');
        Schema::dropIfExists('artifacts');
        Schema::dropIfExists('uploads');
        Schema::dropIfExists('access_tokens');
        Schema::dropIfExists('agent_sessions');
        Schema::dropIfExists('projects');
    }
};
