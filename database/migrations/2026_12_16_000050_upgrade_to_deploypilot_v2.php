<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_settings', function (Blueprint $table) {
            $table->string('key', 96)->primary();
            $table->jsonb('value');
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('uploads', function (Blueprint $table) {
            $table->unsignedBigInteger('uploaded_bytes')->default(0)->after('max_bytes');
            $table->unsignedInteger('chunk_count')->default(0)->after('uploaded_bytes');
            $table->boolean('is_resumable')->default(true)->after('chunk_count');
        });

        Schema::table('analyses', function (Blueprint $table) {
            $table->boolean('is_monorepo')->default(false)->after('detected_runtime');
            $table->jsonb('detected_services')->nullable()->after('required_services');
            $table->jsonb('vulnerability_findings')->nullable()->after('secret_findings');
        });

        Schema::table('database_resources', function (Blueprint $table) {
            $table->string('container_identifier', 128)->nullable()->after('storage_quota_mb');
            $table->string('volume_identifier', 128)->nullable()->after('container_identifier');
            $table->string('network_identifier', 128)->nullable()->after('volume_identifier');
        });

        Schema::table('servers', function (Blueprint $table) {
            $table->unsignedSmallInteger('max_concurrent_builds')->default(1)->after('accepting_builds');
            $table->unsignedSmallInteger('active_builds')->default(0)->after('max_concurrent_builds');
            $table->boolean('use_live_host_telemetry')->default(false)->after('active_builds');
            $table->string('endpoint_url')->nullable()->after('role');
        });

        Schema::table('deployments', function (Blueprint $table) {
            $table->jsonb('service_topology')->nullable()->after('build_plan');
            $table->jsonb('ai_diagnosis')->nullable()->after('error_message');
        });

        Schema::table('projects', function (Blueprint $table) {
            $table->unsignedInteger('cpu_limit_millicores')->default(1000)->after('ram_limit_mb');
            $table->string('network_identifier', 128)->nullable()->after('suspended_reason');
            $table->boolean('auto_rollback_enabled')->default(true)->after('network_identifier');
        });

        Schema::create('project_services', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('name', 64);
            $table->string('role', 32); // frontend, backend, api, worker, scheduler, websocket
            $table->string('framework', 48);
            $table->string('runtime', 48);
            $table->string('root_dir', 160)->default('.');
            $table->unsignedInteger('port')->nullable();
            $table->string('health_path', 120)->nullable();
            $table->string('build_profile', 64);
            $table->string('start_profile', 64);
            $table->unsignedInteger('cpu_millicores')->default(500);
            $table->unsignedInteger('ram_limit_mb')->default(256);
            $table->string('status', 32)->default('configured');
            $table->string('container_identifier', 128)->nullable();
            $table->unsignedInteger('upstream_port')->nullable();
            $table->string('image_digest', 128)->nullable();
            $table->timestamps();

            $table->unique(['project_id', 'name']);
            $table->index(['project_id', 'role']);
        });

        Schema::create('persistent_volumes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('service_name', 64)->default('app');
            $table->string('name', 64);
            $table->string('mount_path', 160);
            $table->unsignedInteger('size_quota_mb')->default(512);
            $table->decimal('used_mb', 10, 2)->default(0);
            $table->string('docker_volume_name', 128)->unique();
            $table->string('status', 24)->default('active');
            $table->timestamps();

            $table->unique(['project_id', 'name']);
            $table->unique(['project_id', 'service_name', 'mount_path']);
        });

        Schema::create('resource_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('service_name', 64)->default('app');
            $table->string('container_identifier', 128)->nullable();
            $table->decimal('cpu_percent', 6, 2)->default(0);
            $table->decimal('ram_used_mb', 10, 2)->default(0);
            $table->unsignedInteger('ram_limit_mb')->default(0);
            $table->decimal('disk_used_mb', 10, 2)->default(0);
            $table->unsignedBigInteger('network_rx_kb')->default(0);
            $table->unsignedBigInteger('network_tx_kb')->default(0);
            $table->timestamp('recorded_at')->useCurrent();

            $table->index(['project_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resource_metrics');
        Schema::dropIfExists('persistent_volumes');
        Schema::dropIfExists('project_services');

        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn(['cpu_limit_millicores', 'network_identifier', 'auto_rollback_enabled']);
        });

        Schema::table('deployments', function (Blueprint $table) {
            $table->dropColumn(['service_topology', 'ai_diagnosis']);
        });

        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn(['max_concurrent_builds', 'active_builds', 'use_live_host_telemetry', 'endpoint_url']);
        });

        Schema::table('database_resources', function (Blueprint $table) {
            $table->dropColumn(['container_identifier', 'volume_identifier', 'network_identifier']);
        });

        Schema::table('analyses', function (Blueprint $table) {
            $table->dropColumn(['is_monorepo', 'detected_services', 'vulnerability_findings']);
        });

        Schema::table('uploads', function (Blueprint $table) {
            $table->dropColumn(['uploaded_bytes', 'chunk_count', 'is_resumable']);
        });

        Schema::dropIfExists('platform_settings');
    }
};
