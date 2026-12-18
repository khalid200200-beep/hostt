export type Locale = 'ar' | 'en';
export type UiMode = 'beginner' | 'advanced';

export interface Plan {
    id: string;
    code: string;
    name_ar: string;
    name_en: string;
    price_monthly_sar: number;
    currency: string;
    is_market_test: boolean;
    is_active: boolean;
    max_projects: number;
    max_ram_mb: number;
    max_storage_mb: number;
    max_databases: number;
    allows_dynamic_runtime: boolean;
    allows_custom_domains: boolean;
    ai_monthly_quota: number;
    build_minutes_monthly: number;
}

export interface Release {
    id: string;
    version_number: number;
    image_reference: string;
    image_digest: string;
    status: string;
    routing_active: boolean;
    upstream_port: number | null;
    health_result: Record<string, unknown> | null;
    deployed_at: string | null;
}

export interface DomainRecord {
    id: string;
    hostname: string;
    type: 'platform_subdomain' | 'custom_domain';
    verification_token: string;
    txt_record_name: string;
    verification_status: 'pending' | 'verified' | 'failed';
    ssl_status: 'pending' | 'issuing' | 'active' | 'failed';
    verified_at: string | null;
}

export interface DatabaseResource {
    id: string;
    engine: 'postgresql' | 'mysql' | 'mongodb' | 'redis';
    name: string;
    status: string;
    host: string;
    port: number;
    database_name: string;
    username: string;
    storage_quota_mb: number;
    container_identifier?: string | null;
}

export interface ProjectServiceItem {
    id: string;
    name: string;
    role: 'frontend' | 'backend' | 'api' | 'worker' | 'scheduler' | 'websocket';
    framework: string;
    runtime: string;
    root_dir: string;
    port: number | null;
    health_path: string | null;
    start_profile: string;
    ram_limit_mb: number;
    status: string;
    container_identifier: string | null;
    upstream_port: number | null;
    image_digest: string | null;
}

export interface PersistentVolumeItem {
    id: string;
    service_name: string;
    name: string;
    mount_path: string;
    size_quota_mb: number;
    used_mb: number;
    docker_volume_name: string;
    status: string;
}

export interface ResourceMetricItem {
    id: number;
    service_name: string;
    container_identifier: string | null;
    cpu_percent: number;
    ram_used_mb: number;
    ram_limit_mb: number;
    disk_used_mb: number;
    network_rx_kb: number;
    network_tx_kb: number;
    recorded_at: string;
}

export interface EnvironmentVarSummary {
    id: string;
    project_id: string;
    key: string;
    value_fingerprint: string;
    is_secret: boolean;
    updated_at: string;
}

export interface Project {
    id: string;
    tenant_id: string;
    name: string;
    slug: string;
    subdomain: string;
    framework: string | null;
    detection_mode: 'auto' | 'manual';
    deploy_method: 'agent' | 'zip';
    status: 'draft' | 'active' | 'stopped' | 'suspended';
    current_release_id: string | null;
    ram_limit_mb: number;
    cpu_limit_millicores?: number;
    storage_limit_mb: number;
    network_identifier?: string | null;
    auto_rollback_enabled?: boolean;
    current_release?: Release | null;
    domains?: DomainRecord[];
    database_resources?: DatabaseResource[];
    services?: ProjectServiceItem[];
    persistent_volumes?: PersistentVolumeItem[];
}

export interface AgentSession {
    id: string;
    status: 'pending_approval' | 'approved' | 'exchanged' | 'revoked' | 'expired';
    expires_at: string;
    approved_at: string | null;
    exchanged_at: string | null;
    revoked_at: string | null;
    client_metadata?: { label?: string; initiated_by?: string } | null;
}

export interface Analysis {
    id: string;
    artifact_id: string | null;
    status: 'queued' | 'validating' | 'analyzing' | 'needs_configuration' | 'ready' | 'failed';
    detected_framework: string | null;
    detected_runtime: string | null;
    is_monorepo?: boolean;
    manifest: Record<string, unknown> | null;
    build_plan: Record<string, unknown> | null;
    missing_env_keys: string[] | null;
    required_services: Array<{ type: string; name: string }> | null;
    detected_services?: Array<Record<string, unknown>> | null;
    vulnerability_findings?: Array<{ severity: string; package: string; advisory: string }> | null;
    warnings: string[] | null;
    ai_assisted: boolean;
    ai_suggestions: {
        summary_ar?: string;
        summary_en?: string;
        checklist?: string[];
    } | null;
    error_code: string | null;
    error_message: string | null;
}

export interface AiDoctorDiagnosis {
    category?: string;
    root_cause_ar?: string;
    root_cause_en?: string;
    fix_steps?: string[];
}

export interface Deployment {
    id: string;
    artifact_id: string;
    analysis_id: string | null;
    release_id: string | null;
    triggered_by_type: string;
    idempotency_key: string;
    state: string;
    provider: string;
    build_plan: Record<string, unknown>;
    service_topology?: Array<Record<string, unknown>> | null;
    candidate_endpoint?: string | null;
    health_check_status: string | null;
    requires_db_migration_approval: boolean;
    error_code: string | null;
    error_message: string | null;
    ai_diagnosis?: AiDoctorDiagnosis | null;
    created_at: string;
    completed_at: string | null;
    release?: Release | null;
}

export interface DeploymentLogEvent {
    cursor: number;
    from_state: string | null;
    to_state: string | null;
    phase: string;
    level: 'info' | 'warning' | 'error';
    message: string;
    created_at: string;
}

export interface BackupRecord {
    id: string;
    scope: string;
    encrypted: boolean;
    checksum_sha256: string;
    size_bytes: number;
    status: 'completed' | 'restored_test_ok' | 'failed';
    retention_until: string;
    restored_tested_at: string | null;
    created_at: string;
}

export interface Invoice {
    id: string;
    number: string;
    amount_sar: number;
    currency: string;
    status: 'open' | 'paid' | 'void';
    is_sandbox: boolean;
    issued_at: string;
    paid_at: string | null;
    metadata?: { plan_code?: string } | null;
}

export interface SharedPageProps {
    [key: string]: unknown;
    csrf_token: string;
    locale: Locale;
    uiMode: UiMode;
    auth: {
        api_token: string | null;
        user: {
            id: number;
            name: string;
            email: string;
            email_verified_at: string | null;
            is_super_admin: boolean;
            locale: Locale;
            ui_mode: UiMode;
        } | null;
        tenant: {
            id: string;
            name: string;
            slug: string;
            status: string;
        } | null;
        subscription: {
            id: string;
            status: string;
            plan: Plan;
        } | null;
    };
    platform: {
        provider: string;
        billing_mode: string;
        dns_mode: string;
        ai_provider: string;
        apps_domain: string;
    };
    flash: {
        success?: string | null;
        error?: string | null;
    };
}
