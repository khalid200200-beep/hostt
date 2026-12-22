import React, { useEffect, useState } from 'react';
import { Head, router, usePage } from '@inertiajs/react';
import axios from 'axios';
import { AppLayout } from '../Layouts/AppLayout';
import { DeploymentPipelineBar } from '../Components/DeploymentPipelineBar';
import { createApiClient, extractApiError } from '../lib/apiClient';
import { formatDeploymentState } from '../i18n/translations';
import {
    AgentSession,
    AiDoctorDiagnosis,
    Analysis,
    BackupRecord,
    Deployment,
    DeploymentLogEvent,
    EnvironmentVarSummary,
    Invoice,
    Plan,
    Project,
    Release,
    ResourceMetricItem,
    SharedPageProps,
} from '../types/deploypilot';
import {
    Activity,
    AlertTriangle,
    BarChart3,
    Bot,
    Check,
    Copy,
    Database,
    ExternalLink,
    Globe,
    HardDrive,
    KeyRound,
    Layers,
    Play,
    RefreshCw,
    RotateCcw,
    ScrollText,
    Settings as SettingsIcon,
    Shield,
    ShieldAlert,
    Square,
    Stethoscope,
    Trash2,
} from 'lucide-react';

interface SecurityAuditEntry {
    id: number;
    action: string;
    actor_type: string;
    target_type: string;
    metadata: Record<string, unknown>;
    created_at: string;
}

interface Props {
    project: Project;
    environmentVariables: EnvironmentVarSummary[];
    agentSessions: AgentSession[];
    analyses: Analysis[];
    deployments: Deployment[];
    releases: Release[];
    backups: BackupRecord[];
    metrics: ResourceMetricItem[];
    securityAuditLogs: SecurityAuditEntry[];
    plans: Plan[];
    invoices: Invoice[];
    initialTab: string;
    initialSessionId?: string | null;
}

type TabKey =
    | 'overview'
    | 'deployments'
    | 'services'
    | 'domains'
    | 'databases'
    | 'environment'
    | 'logs'
    | 'metrics'
    | 'storage'
    | 'backups'
    | 'settings'
    | 'agent'
    | 'security';

async function computeBrowserSha256(buf: ArrayBuffer): Promise<string> {
    if (typeof crypto !== 'undefined' && crypto.subtle) {
        const hashBuf = await crypto.subtle.digest('SHA-256', buf);
        return Array.from(new Uint8Array(hashBuf))
            .map((b) => b.toString(16).padStart(2, '0'))
            .join('');
    }
    return '';
}

export default function ProjectShow({
    project,
    environmentVariables,
    agentSessions,
    analyses,
    deployments,
    releases,
    backups,
    metrics: initialMetrics,
    securityAuditLogs,
    plans,
    invoices,
    initialTab,
}: Props) {
    const { props } = usePage<SharedPageProps>();
    const locale = props.locale || 'ar';
    const uiMode = props.uiMode || 'beginner';
    const isRtl = locale === 'ar';
    const api = createApiClient(props.auth?.api_token);

    const normalizedInitial = initialTab === 'zip' ? 'deployments' : initialTab === 'backups_billing' ? 'backups' : initialTab;
    const validTabs: TabKey[] = [
        'overview',
        'deployments',
        'services',
        'domains',
        'databases',
        'environment',
        'logs',
        'metrics',
        'storage',
        'backups',
        'settings',
        'agent',
        'security',
    ];
    const [activeTab, setActiveTab] = useState<TabKey>(
        validTabs.includes(normalizedInitial as TabKey) ? (normalizedInitial as TabKey) : 'overview'
    );

    const [busy, setBusy] = useState(false);
    const [bannerError, setBannerError] = useState<string | null>(null);
    const [bannerSuccess, setBannerSuccess] = useState<string | null>(null);

    // Agent Deploy State
    const [generatedPrompt, setGeneratedPrompt] = useState<{ ar: string; en: string; sessionId: string } | null>(null);
    const [copiedPrompt, setCopiedPrompt] = useState(false);

    // Resumable ZIP Deploy & Analysis State
    const [selectedZip, setSelectedZip] = useState<File | null>(null);
    const [uploadProgress, setUploadProgress] = useState<number>(0);
    const [latestAnalysis, setLatestAnalysis] = useState<Analysis | null>(analyses[0] ?? null);
    const [approveMigrations, setApproveMigrations] = useState(false);

    // Deployments, Logs & AI Deployment Doctor State
    const [selectedDeployment, setSelectedDeployment] = useState<Deployment | null>(deployments[0] ?? null);
    const [logs, setLogs] = useState<DeploymentLogEvent[]>([]);
    const [doctorDiagnosis, setDoctorDiagnosis] = useState<AiDoctorDiagnosis | null>(deployments[0]?.ai_diagnosis ?? null);

    // Rollback State
    const [rollbackTargetId, setRollbackTargetId] = useState<string>(releases[1]?.id ?? releases[0]?.id ?? '');
    const [ackDbNotRolledBack, setAckDbNotRolledBack] = useState(false);

    // Environment State
    const [envKey, setEnvKey] = useState('');
    const [envVal, setEnvVal] = useState('');

    // Database / Data Service State (PostgreSQL, MySQL, MongoDB, Redis)
    const [dbEngine, setDbEngine] = useState<'postgresql' | 'mysql' | 'mongodb' | 'redis'>('postgresql');
    const [dbName, setDbName] = useState('main');

    // Domain State
    const [customHostname, setCustomHostname] = useState('');

    // Persistent Storage State
    const [volName, setVolName] = useState('appdata');
    const [volMountPath, setVolMountPath] = useState('/app/storage/data');
    const [volQuotaMb, setVolQuotaMb] = useState(256);

    // Live Metrics State
    const [liveMetrics, setLiveMetrics] = useState<ResourceMetricItem[]>(initialMetrics);

    // Settings & Delete State
    const [settingsName, setSettingsName] = useState(project.name);
    const [settingsRam, setSettingsRam] = useState(project.ram_limit_mb);
    const [settingsCpu, setSettingsCpu] = useState(project.cpu_limit_millicores ?? 1000);
    const [settingsAutoRollback, setSettingsAutoRollback] = useState(project.auto_rollback_enabled ?? true);
    const [deleteConfirmSlug, setDeleteConfirmSlug] = useState('');

    const reloadPage = () => router.reload();

    useEffect(() => {
        if (selectedDeployment) {
            setDoctorDiagnosis(selectedDeployment.ai_diagnosis ?? null);
            fetchDeploymentLogs(selectedDeployment.id);
        }
    }, [selectedDeployment?.id]);

    const fetchDeploymentLogs = async (deploymentId: string) => {
        try {
            const resp = await api.get(`/deployments/${deploymentId}/logs?cursor=0`);
            setLogs(resp.data.data.events || []);
        } catch {
            setLogs([]);
        }
    };

    const runAction = async (fn: () => Promise<void>, successText?: string) => {
        setBusy(true);
        setBannerError(null);
        setBannerSuccess(null);
        try {
            await fn();
            if (successText) setBannerSuccess(successText);
        } catch (err) {
            setBannerError(extractApiError(err));
        } finally {
            setBusy(false);
        }
    };

    // Runtime Start/Stop/Restart
    const handleRuntimeControl = (action: 'start' | 'stop' | 'restart') =>
        runAction(async () => {
            await api.post(`/projects/${project.id}/${action}`);
            reloadPage();
        }, isRtl ? `تم تنفيذ أمر (${action}) على الحاوية الحقيقية.` : `Runtime ${action} executed.`);

    // Agent Deploy Handlers
    const handleCreateAgentSession = () =>
        runAction(async () => {
            const resp = await api.post(`/projects/${project.id}/agent-sessions`, { label: 'V2 Agent Pairing' });
            const d = resp.data.data;
            setGeneratedPrompt({ ar: d.prompt_ar, en: d.prompt_en, sessionId: d.session.id });
            reloadPage();
        }, isRtl ? 'تم توليد جلسة اقتران مؤقتة وتلقينة V2 ديناميكية بدون مفاتيح دائمة.' : 'Generated short-lived V2 pairing session and dynamic prompt.');

    const handleApproveAgentSession = (sessionId: string) =>
        runAction(async () => {
            await api.post(`/agent-sessions/${sessionId}/approve`);
            reloadPage();
        }, isRtl ? 'تمت الموافقة على الاقتران؛ يستطيع الوكيل تبادل الرمز لمرة واحدة.' : 'Session approved for one-time token exchange.');

    const handleRevokeAgentSession = (sessionId: string) =>
        runAction(async () => {
            await api.delete(`/agent-sessions/${sessionId}`);
            reloadPage();
        }, isRtl ? 'تم إلغاء جلسة الوكيل وإبطال رموزه فورًا.' : 'Revoked agent session and tokens immediately.');

    const copyPromptText = async () => {
        if (!generatedPrompt) return;
        const text = isRtl ? generatedPrompt.ar : generatedPrompt.en;
        await navigator.clipboard.writeText(text);
        setCopiedPrompt(true);
        setTimeout(() => setCopiedPrompt(false), 2000);
    };

    // Resumable Chunked ZIP Upload + SHA-256 Integrity + Quarantine Scan + Detector
    const handleUploadAndAnalyzeZip = (e: React.FormEvent) => {
        e.preventDefault();
        if (!selectedZip) return;

        runAction(async () => {
            setUploadProgress(5);
            const buffer = await selectedZip.arrayBuffer();
            const sha256 = await computeBrowserSha256(buffer);

            const authResp = await api.post(`/projects/${project.id}/uploads`, {
                size_bytes: selectedZip.size,
                sha256: sha256 || undefined,
            });

            const { upload_id: uploadId, resumable_chunk_url: chunkUrl, upload_url: putUrl } = authResp.data.data;
            const CHUNK_SIZE = 2 * 1024 * 1024; // 2 MiB resumable chunks

            if (chunkUrl && selectedZip.size > 0) {
                let offset = 0;
                while (offset < selectedZip.size) {
                    const slice = buffer.slice(offset, Math.min(selectedZip.size, offset + CHUNK_SIZE));
                    try {
                        const chunkResp = await axios.patch(chunkUrl, slice, {
                            headers: {
                                'Content-Type': 'application/octet-stream',
                                'Upload-Offset': String(offset),
                            },
                        });
                        offset = Number(chunkResp.data?.data?.uploaded_bytes ?? offset + slice.byteLength);
                    } catch {
                        // Query exact server byte offset and resume cleanly!
                        const statusResp = await api.get(`/uploads/${uploadId}`);
                        offset = Number(statusResp.data?.data?.uploaded_bytes ?? offset);
                        const retrySlice = buffer.slice(offset, Math.min(selectedZip.size, offset + CHUNK_SIZE));
                        const retryResp = await axios.patch(chunkUrl, retrySlice, {
                            headers: {
                                'Content-Type': 'application/octet-stream',
                                'Upload-Offset': String(offset),
                            },
                        });
                        offset = Number(retryResp.data?.data?.uploaded_bytes ?? offset + retrySlice.byteLength);
                    }
                    setUploadProgress(Math.min(88, Math.round((offset / selectedZip.size) * 88)));
                }
            } else {
                await axios.put(putUrl, selectedZip, { headers: { 'Content-Type': 'application/zip' } });
            }

            setUploadProgress(92);
            const compResp = await api.post(`/uploads/${uploadId}/complete`, { sha256: sha256 || undefined });
            const artifactId = compResp.data.data.artifact.id;

            const anResp = await api.post(`/projects/${project.id}/analyses`, { artifact_id: artifactId });
            setUploadProgress(100);
            setLatestAnalysis(anResp.data.data);
            reloadPage();
        }, isRtl ? 'اكتمل الرفع القابل للاستئناف وفحص SHA-256 والحجر الأمني واكتشاف التقنيات والخدمات.' : 'Completed resumable SHA-256 verified upload, quarantine scan, and stack analysis.');
    };

    const handleStartDeploymentFromAnalysis = (analysis: Analysis) =>
        runAction(async () => {
            if (!analysis.artifact_id) return;
            const depResp = await api.post(`/projects/${project.id}/deployments`, {
                artifact_id: analysis.artifact_id,
                analysis_id: analysis.id,
                idempotency_key: `ui-v2-deploy-${analysis.id}-${Date.now()}`,
                approve_db_migrations: approveMigrations,
            });
            setSelectedDeployment(depResp.data.data);
            await fetchDeploymentLogs(depResp.data.data.id);
            reloadPage();
        }, isRtl ? 'اكتملت جدولة وتنفيذ النشر.' : 'Deployment scheduled and executed.');

    const handleRunAiDoctor = (deploymentId: string) =>
        runAction(async () => {
            const resp = await api.post(`/deployments/${deploymentId}/diagnose`);
            setDoctorDiagnosis(resp.data.data.diagnosis);
        }, isRtl ? 'اكتمل تشخيص AI Deployment Doctor للسجلات المنقحة.' : 'AI Deployment Doctor completed root-cause diagnosis.');

    const handleCancelDeployment = (deploymentId: string) =>
        runAction(async () => {
            await api.post(`/deployments/${deploymentId}/cancel`);
            reloadPage();
        }, isRtl ? 'تم إلغاء النشر بأمان.' : 'Cancelled deployment safely.');

    const handleRollback = (e: React.FormEvent) => {
        e.preventDefault();
        runAction(async () => {
            const resp = await api.post(`/projects/${project.id}/rollback`, {
                target_release_id: rollbackTargetId,
                acknowledge_db_not_rolled_back: ackDbNotRolledBack,
            });
            setSelectedDeployment(resp.data.data);
            reloadPage();
        }, isRtl ? 'تمت استعادة الإصدار الموثق بالـ Digest دون المساس بقاعدة البيانات.' : 'Restored verified release digest without touching DB tables.');
    };

    // Secrets
    const handleSaveSecret = (e: React.FormEvent) => {
        e.preventDefault();
        runAction(async () => {
            const cleanKey = envKey.trim().toUpperCase();
            await api.put(`/projects/${project.id}/environment/${cleanKey}`, { value: envVal, is_secret: true });
            setEnvKey('');
            setEnvVal('');
            if (latestAnalysis) {
                const refreshed = await api.get(`/analyses/${latestAnalysis.id}`);
                setLatestAnalysis(refreshed.data.data);
            }
            reloadPage();
        }, isRtl ? 'تم تشفير وحفظ المتغير دون طباعة قيمته.' : 'Encrypted variable saved without echoing value.');
    };

    const handleDeleteSecret = (key: string) =>
        runAction(async () => {
            await api.delete(`/projects/${project.id}/environment/${key}`);
            reloadPage();
        }, isRtl ? `تم حذف المتغير ${key}.` : `Removed variable ${key}.`);

    // Databases (PostgreSQL, MySQL, MongoDB, Redis)
    const handleCreateDatabase = (e: React.FormEvent) => {
        e.preventDefault();
        runAction(async () => {
            await api.post(`/projects/${project.id}/databases`, { engine: dbEngine, name: dbName, inject_env: true });
            reloadPage();
        }, isRtl ? 'تم إنشاء خدمة البيانات وحقن متغيرات الاتصال المشفرة.' : 'Provisioned data service and injected encrypted credentials.');
    };

    // Domains
    const handleRegisterDomain = (e: React.FormEvent) => {
        e.preventDefault();
        runAction(async () => {
            await api.post(`/projects/${project.id}/domains`, { hostname: customHostname });
            setCustomHostname('');
            reloadPage();
        }, isRtl ? 'تم تسجيل طلب ربط الدومين.' : 'Registered custom domain challenge.');
    };

    const handleVerifyDomain = (domainId: string, simulateSandboxTxt: boolean) =>
        runAction(async () => {
            await api.post(`/domains/${domainId}/verify`, { simulate_sandbox_txt: simulateSandboxTxt });
            reloadPage();
        }, isRtl ? 'تم التحقق من ملكية الدومين عبر TXT.' : 'Verified domain TXT ownership.');

    const handleRemoveDomain = (domainId: string) =>
        runAction(async () => {
            await api.delete(`/domains/${domainId}`);
            reloadPage();
        }, isRtl ? 'تمت إزالة ربط الدومين.' : 'Removed custom domain.');

    // Persistent Storage
    const handleCreateVolume = (e: React.FormEvent) => {
        e.preventDefault();
        runAction(async () => {
            await api.post(`/projects/${project.id}/volumes`, {
                name: volName,
                mount_path: volMountPath,
                size_quota_mb: volQuotaMb,
            });
            reloadPage();
        }, isRtl ? 'تم إنشاء وحدة التخزين الدائمة ضمن الحصة.' : 'Created persistent storage volume within quota.');
    };

    // Live Metrics Refresh
    const handleRefreshLiveMetrics = () =>
        runAction(async () => {
            const resp = await api.get(`/projects/${project.id}/metrics?refresh=1`);
            setLiveMetrics(resp.data.data.metrics || []);
        }, isRtl ? 'تم تحديث قياسات CPU وRAM والشبكة الحية من الحاويات.' : 'Sampled live container CPU, RAM, and network metrics.');

    // Backups & Restore
    const handleCreateBackup = () =>
        runAction(async () => {
            await api.post(`/projects/${project.id}/backups`, { scope: 'project_db' });
            reloadPage();
        }, isRtl ? 'تم إنشاء نسخة احتياطية مشفرة مع بصمة SHA-256.' : 'Created AES-256 encrypted backup.');

    const handleVerifyBackupRestore = (backupId: string, applyLiveRestore: boolean) =>
        runAction(async () => {
            await api.post(`/backups/${backupId}/verify-restore`, { apply_live_restore: applyLiveRestore });
            reloadPage();
        }, applyLiveRestore ? (isRtl ? 'تمت استعادة النسخة الاحتياطية المشفرة فعليًا.' : 'Restored encrypted backup.') : isRtl ? 'نجح تمرين فحص سلامة النسخة المشفرة.' : 'Backup integrity & decryption drill passed.');

    const handleSandboxPlanCheckoutAndWebhook = (planCode: string) =>
        runAction(async () => {
            const checkout = await api.post('/billing/checkout', { plan_code: planCode });
            const invoiceId = checkout.data.data.invoice.id;
            await api.post(`/billing/invoices/${invoiceId}/simulate-sandbox-webhook`);
            reloadPage();
        }, isRtl ? 'تم تفعيل الباقة عبر Webhook موقع.' : 'Activated plan via signed webhook.');

    // Settings & Safe Project Deletion
    const handleSaveProjectSettings = (e: React.FormEvent) => {
        e.preventDefault();
        runAction(async () => {
            await api.patch(`/projects/${project.id}`, {
                name: settingsName,
                ram_limit_mb: settingsRam,
                cpu_limit_millicores: settingsCpu,
                auto_rollback_enabled: settingsAutoRollback,
            });
            reloadPage();
        }, isRtl ? 'تم حفظ إعدادات وحدود موارد المشروع.' : 'Saved project settings and resource quotas.');
    };

    const handleDeleteProject = (e: React.FormEvent) => {
        e.preventDefault();
        if (deleteConfirmSlug !== project.slug) {
            setBannerError(isRtl ? `يرجى كتابة المعرف (${project.slug}) لتأكيد الحذف النهائي.` : `Type '${project.slug}' to confirm permanent teardown.`);
            return;
        }
        runAction(async () => {
            await api.delete(`/projects/${project.id}`);
            router.visit('/dashboard');
        });
    };

    // Exact 13 Required Project Management Sections
    const tabs: Array<{ key: TabKey; labelAr: string; labelEn: string; icon: React.ReactNode }> = [
        { key: 'overview', labelAr: 'Overview', labelEn: 'Overview', icon: <Activity className="w-3.5 h-3.5" /> },
        { key: 'deployments', labelAr: 'Deployments', labelEn: 'Deployments', icon: <RefreshCw className="w-3.5 h-3.5" /> },
        { key: 'services', labelAr: 'Services', labelEn: 'Services', icon: <Layers className="w-3.5 h-3.5" /> },
        { key: 'domains', labelAr: 'Domains', labelEn: 'Domains', icon: <Globe className="w-3.5 h-3.5" /> },
        { key: 'databases', labelAr: 'Databases', labelEn: 'Databases', icon: <Database className="w-3.5 h-3.5" /> },
        { key: 'environment', labelAr: 'Environment Variables', labelEn: 'Environment Variables', icon: <KeyRound className="w-3.5 h-3.5" /> },
        { key: 'logs', labelAr: 'Logs', labelEn: 'Logs', icon: <ScrollText className="w-3.5 h-3.5" /> },
        { key: 'metrics', labelAr: 'Metrics', labelEn: 'Metrics', icon: <BarChart3 className="w-3.5 h-3.5" /> },
        { key: 'storage', labelAr: 'Storage', labelEn: 'Storage', icon: <HardDrive className="w-3.5 h-3.5" /> },
        { key: 'backups', labelAr: 'Backups', labelEn: 'Backups', icon: <RotateCcw className="w-3.5 h-3.5" /> },
        { key: 'settings', labelAr: 'Settings', labelEn: 'Settings', icon: <SettingsIcon className="w-3.5 h-3.5" /> },
        { key: 'agent', labelAr: 'Agent Deploy', labelEn: 'Agent Deploy', icon: <Bot className="w-3.5 h-3.5" /> },
        { key: 'security', labelAr: 'Security', labelEn: 'Security', icon: <Shield className="w-3.5 h-3.5" /> },
    ];

    const liveLoopbackUrl =
        (project.current_release?.health_result?.endpoint as string | undefined) ||
        (project.current_release?.upstream_port ? `http://127.0.0.1:${project.current_release.upstream_port}` : null);

    return (
        <AppLayout>
            <Head title={`${project.name} — DeployPilot V2`} />

            <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">
                {/* Project Header */}
                <div className="dp-surface rounded-xl p-6 flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <div className="flex items-center gap-2.5">
                            <h1 className="text-2xl font-bold text-slate-900">{project.name}</h1>
                            <span
                                className={`px-2.5 py-0.5 rounded text-xs font-semibold ${
                                    project.status === 'active'
                                        ? 'bg-emerald-100 text-emerald-800'
                                        : project.status === 'suspended'
                                          ? 'bg-red-100 text-red-800'
                                          : 'bg-slate-200 text-slate-800'
                                }`}
                            >
                                {project.status.toUpperCase()}
                            </span>
                        </div>
                        <div className="mt-1.5 flex flex-wrap items-center gap-3 text-xs text-slate-600">
                            <span dir="ltr" className="font-mono text-teal-700 flex items-center gap-1">
                                <ExternalLink className="w-3.5 h-3.5" />
                                https://{project.subdomain}
                            </span>
                            {liveLoopbackUrl && (
                                <a
                                    href={liveLoopbackUrl}
                                    target="_blank"
                                    rel="noreferrer"
                                    dir="ltr"
                                    className="font-mono text-emerald-700 underline"
                                >
                                    ({liveLoopbackUrl})
                                </a>
                            )}
                            <span>•</span>
                            <span>
                                {isRtl ? 'التقنية:' : 'Stack:'} <strong>{project.framework || (isRtl ? 'تلقائي' : 'Auto')}</strong>
                            </span>
                        </div>
                    </div>

                    {project.current_release && (
                        <div className="flex items-center gap-2">
                            <button
                                id="btn-runtime-restart"
                                type="button"
                                disabled={busy}
                                onClick={() => handleRuntimeControl('restart')}
                                className="px-3 py-1.5 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 text-xs font-medium flex items-center gap-1 cursor-pointer"
                            >
                                <RefreshCw className="w-3.5 h-3.5" />
                                {isRtl ? 'إعادة تشغيل' : 'Restart'}
                            </button>
                            {project.status === 'active' ? (
                                <button
                                    id="btn-runtime-stop"
                                    type="button"
                                    disabled={busy}
                                    onClick={() => handleRuntimeControl('stop')}
                                    className="px-3 py-1.5 rounded-lg border border-amber-300 bg-amber-50 hover:bg-amber-100 text-amber-900 text-xs font-medium flex items-center gap-1 cursor-pointer"
                                >
                                    <Square className="w-3.5 h-3.5" />
                                    {isRtl ? 'إيقاف' : 'Stop'}
                                </button>
                            ) : (
                                <button
                                    id="btn-runtime-start"
                                    type="button"
                                    disabled={busy}
                                    onClick={() => handleRuntimeControl('start')}
                                    className="px-3 py-1.5 rounded-lg dp-btn-primary text-xs font-medium flex items-center gap-1 cursor-pointer"
                                >
                                    <Play className="w-3.5 h-3.5" />
                                    {isRtl ? 'تشغيل' : 'Start'}
                                </button>
                            )}
                        </div>
                    )}
                </div>

                {/* Alerts */}
                {bannerError && (
                    <div role="alert" className="rounded-lg bg-red-50 border border-red-200 p-3.5 text-xs text-red-900 flex items-center gap-2">
                        <AlertTriangle className="w-4 h-4 shrink-0" />
                        <span>{bannerError}</span>
                    </div>
                )}
                {bannerSuccess && (
                    <div aria-live="polite" className="rounded-lg bg-emerald-50 border border-emerald-200 p-3.5 text-xs text-emerald-900 flex items-center gap-2">
                        <Check className="w-4 h-4 shrink-0" />
                        <span>{bannerSuccess}</span>
                    </div>
                )}

                {/* 13-Section Navigation Tab Bar */}
                <div role="tablist" className="flex flex-wrap gap-1.5 border-b border-slate-200 pb-2">
                    {tabs.map((tab) => (
                        <button
                            key={tab.key}
                            id={`tab-btn-${tab.key}`}
                            role="tab"
                            aria-selected={activeTab === tab.key}
                            type="button"
                            onClick={() => setActiveTab(tab.key)}
                            className={`px-2.5 py-1.5 rounded-lg text-xs font-semibold flex items-center gap-1.5 cursor-pointer transition-colors ${
                                activeTab === tab.key
                                    ? 'bg-teal-700 text-white'
                                    : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'
                            }`}
                        >
                            {tab.icon}
                            <span>{isRtl ? tab.labelAr : tab.labelEn}</span>
                        </button>
                    ))}
                </div>

                {/* 1. OVERVIEW */}
                {activeTab === 'overview' && (
                    <div className="space-y-6">
                        <div className="grid sm:grid-cols-4 gap-4">
                            <div className="dp-surface rounded-xl p-5">
                                <span className="text-xs text-slate-500">{isRtl ? 'الإصدار الحي' : 'Live Release'}</span>
                                <div className="text-lg font-bold text-slate-900 mt-1">
                                    {project.current_release ? `v${project.current_release.version_number}` : isRtl ? 'لم يُنشر' : 'Not Deployed'}
                                </div>
                                {project.current_release && (
                                    <div dir="ltr" className="font-mono text-[11px] text-slate-500 truncate mt-1">
                                        {project.current_release.image_digest}
                                    </div>
                                )}
                            </div>
                            <div className="dp-surface rounded-xl p-5">
                                <span className="text-xs text-slate-500">{isRtl ? 'حدود الموارد' : 'Resource Quotas'}</span>
                                <div className="text-lg font-bold text-slate-900 mt-1">
                                    {project.ram_limit_mb} MiB · {((project.cpu_limit_millicores ?? 1000) / 1000).toFixed(1)} vCPU
                                </div>
                            </div>
                            <div className="dp-surface rounded-xl p-5">
                                <span className="text-xs text-slate-500">{isRtl ? 'الخدمات النشطة' : 'Services & DBs'}</span>
                                <div className="text-lg font-bold text-slate-900 mt-1">
                                    {project.services?.length || 1} App · {project.database_resources?.length || 0} Data
                                </div>
                            </div>
                            <div className="dp-surface rounded-xl p-5">
                                <span className="text-xs text-slate-500">{isRtl ? 'التخزين والأسرار' : 'Storage & Secrets'}</span>
                                <div className="text-lg font-bold text-slate-900 mt-1">
                                    {project.persistent_volumes?.length || 0} Vol · {environmentVariables.length} Env
                                </div>
                            </div>
                        </div>

                        {deployments[0] && (
                            <div className="dp-surface rounded-xl p-6">
                                <DeploymentPipelineBar
                                    currentState={deployments[0].state}
                                    locale={locale}
                                    uiMode={uiMode}
                                    errorMessage={deployments[0].error_message}
                                />
                            </div>
                        )}
                    </div>
                )}

                {/* 2. DEPLOYMENTS (Resumable ZIP Upload + Plan Approval + AI Doctor + Rollback) */}
                {activeTab === 'deployments' && (
                    <div className="space-y-6">
                        <div className="dp-surface rounded-xl p-6">
                            <h2 className="text-lg font-bold text-slate-900 mb-1">
                                {isRtl
                                    ? 'رفع ZIP القابل للاستئناف مع تحقق SHA-256 واكتشاف الـ 14 تقنية والـ Monorepos'
                                    : 'Resumable Chunked ZIP Upload, SHA-256 Verification & 14-Stack/Monorepo Detector'}
                            </h2>
                            <p className="text-xs text-slate-600 mb-4">
                                {isRtl
                                    ? 'يُرفع الملف على أجزاء قابلة للاستئناف ضمن الحصة الآمنة مع منع Zip Bomb وZip Slip وSymlinks وفحص الأسرار والثغرات دون تشغيل الكود.'
                                    : 'Uploads in resumable 2 MiB chunks with SHA-256 integrity check, Zip Bomb/Slip/Symlink blocking, and dependency vulnerability scan.'}
                            </p>

                            <form onSubmit={handleUploadAndAnalyzeZip} className="space-y-4">
                                <input
                                    id="zip-file-input"
                                    type="file"
                                    accept=".zip,application/zip"
                                    required
                                    onChange={(e) => setSelectedZip(e.target.files?.[0] ?? null)}
                                    className="block w-full text-xs text-slate-700 file:me-3 file:py-2 file:px-4 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-teal-50 file:text-teal-800 hover:file:bg-teal-100"
                                />
                                {uploadProgress > 0 && (
                                    <div className="space-y-1">
                                        <div className="flex justify-between text-[11px] font-mono text-slate-600">
                                            <span>{isRtl ? 'تقدم الرفع والفحص' : 'Resumable Upload & Scan Progress'}</span>
                                            <span>{uploadProgress}%</span>
                                        </div>
                                        <div className="w-full bg-slate-200 rounded-full h-2">
                                            <div className="bg-teal-700 h-2 rounded-full transition-all" style={{ width: `${uploadProgress}%` }} />
                                        </div>
                                    </div>
                                )}
                                <button
                                    id="btn-upload-analyze-zip"
                                    type="submit"
                                    disabled={busy || !selectedZip}
                                    className="px-5 py-2.5 rounded-lg text-xs font-semibold dp-btn-primary disabled:opacity-50 cursor-pointer"
                                >
                                    {busy ? '...' : isRtl ? 'رفع وفحص وتحليل خطة النشر' : 'Upload, Scan & Generate Deployment Plan'}
                                </button>
                            </form>
                        </div>

                        {latestAnalysis && (
                            <div className="dp-surface rounded-xl p-6 space-y-4">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <h3 className="text-base font-bold text-slate-900">
                                        {isRtl ? 'خطة النشر المكتشفة (تُعرض للموافقة قبل التنفيذ)' : 'Pre-Execution Deployment Plan'}
                                    </h3>
                                    <span className="px-2.5 py-0.5 rounded text-xs font-semibold bg-teal-100 text-teal-900">
                                        {latestAnalysis.status.toUpperCase()} {latestAnalysis.is_monorepo ? '· MONOREPO' : ''}
                                    </span>
                                </div>

                                <div className="grid sm:grid-cols-3 gap-3 text-xs">
                                    <div className="p-3 rounded-lg bg-slate-50 border border-slate-200">
                                        <span className="text-slate-500 block">{isRtl ? 'التقنية' : 'Detected Stack'}</span>
                                        <strong>{latestAnalysis.detected_framework}</strong>
                                    </div>
                                    <div className="p-3 rounded-lg bg-slate-50 border border-slate-200">
                                        <span className="text-slate-500 block">Runtime</span>
                                        <strong className="font-mono">{latestAnalysis.detected_runtime}</strong>
                                    </div>
                                    <div className="p-3 rounded-lg bg-slate-50 border border-slate-200">
                                        <span className="text-slate-500 block">{isRtl ? 'القالب المعزول' : 'Template'}</span>
                                        <strong className="font-mono">{String(latestAnalysis.build_plan?.template ?? '')}</strong>
                                    </div>
                                </div>

                                {latestAnalysis.ai_suggestions && (
                                    <div className="rounded-lg bg-teal-50/60 border border-teal-200 p-3 text-xs text-slate-800">
                                        <strong className="block text-teal-900 mb-1">AI Project Analyzer:</strong>
                                        <p>{isRtl ? latestAnalysis.ai_suggestions.summary_ar : latestAnalysis.ai_suggestions.summary_en}</p>
                                    </div>
                                )}

                                {(latestAnalysis.missing_env_keys?.length ?? 0) > 0 && (
                                    <div className="rounded-lg bg-amber-50 border border-amber-200 p-4 text-xs text-amber-950 space-y-2">
                                        <div className="font-bold">
                                            {isRtl ? 'متغيرات البيئة الناقصة:' : 'Missing Required Environment Variables:'}
                                        </div>
                                        <div className="flex flex-wrap gap-1.5">
                                            {latestAnalysis.missing_env_keys?.map((k) => (
                                                <code key={k} className="px-2 py-0.5 rounded bg-white border border-amber-300 font-mono">
                                                    {k}
                                                </code>
                                            ))}
                                        </div>
                                        <button
                                            type="button"
                                            onClick={() => setActiveTab('environment')}
                                            className="px-3 py-1.5 rounded bg-amber-800 text-white font-semibold cursor-pointer"
                                        >
                                            {isRtl ? 'إدخال المتغيرات الناقصة بأمان' : 'Supply Missing Variables Securely'}
                                        </button>
                                    </div>
                                )}

                                {Boolean(latestAnalysis.build_plan?.requires_migration_approval) && (
                                    <label className="flex items-start gap-2 rounded-lg bg-slate-50 border border-slate-200 p-3 text-xs cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={approveMigrations}
                                            onChange={(e) => setApproveMigrations(e.target.checked)}
                                            className="mt-0.5"
                                        />
                                        <span>
                                            {isRtl
                                                ? 'موافقة صريحة على تنفيذ Laravel Migrations.'
                                                : 'Explicitly approve forward Laravel database migrations.'}
                                        </span>
                                    </label>
                                )}

                                <button
                                    id="btn-approve-deploy-plan"
                                    type="button"
                                    disabled={busy || latestAnalysis.status !== 'ready'}
                                    onClick={() => handleStartDeploymentFromAnalysis(latestAnalysis)}
                                    className="px-5 py-2.5 rounded-lg text-xs font-semibold dp-btn-primary disabled:opacity-50 cursor-pointer"
                                >
                                    {isRtl ? 'اعتماد خطة البناء وبدء النشر الحقيقي' : 'Approve Build Plan & Deploy'}
                                </button>
                            </div>
                        )}

                        {selectedDeployment && (
                            <div className="dp-surface rounded-xl p-6 space-y-4">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div className="text-sm font-bold text-slate-900">
                                        Deployment <code className="font-mono text-xs">{selectedDeployment.id.slice(0, 8)}</code> (
                                        <code>{selectedDeployment.provider}</code>)
                                    </div>
                                    <div className="flex items-center gap-2">
                                        <button
                                            id="btn-ai-deployment-doctor"
                                            type="button"
                                            disabled={busy}
                                            onClick={() => handleRunAiDoctor(selectedDeployment.id)}
                                            className="px-3 py-1.5 rounded-lg border border-teal-700 text-teal-800 hover:bg-teal-50 text-xs font-semibold flex items-center gap-1.5 cursor-pointer"
                                        >
                                            <Stethoscope className="w-3.5 h-3.5" />
                                            <span>AI Deployment Doctor</span>
                                        </button>
                                        {!['LIVE', 'FAILED', 'CANCELLED', 'SUSPENDED'].includes(selectedDeployment.state) && (
                                            <button
                                                type="button"
                                                disabled={busy}
                                                onClick={() => handleCancelDeployment(selectedDeployment.id)}
                                                className="px-3 py-1.5 rounded-lg border border-red-300 text-red-700 text-xs font-semibold cursor-pointer"
                                            >
                                                {isRtl ? 'إلغاء' : 'Cancel'}
                                            </button>
                                        )}
                                    </div>
                                </div>

                                <DeploymentPipelineBar
                                    currentState={selectedDeployment.state}
                                    locale={locale}
                                    uiMode={uiMode}
                                    errorMessage={selectedDeployment.error_message}
                                />

                                {doctorDiagnosis && (doctorDiagnosis.root_cause_ar || doctorDiagnosis.root_cause_en) && (
                                    <div className="rounded-lg bg-slate-900 text-slate-100 p-4 text-xs space-y-2">
                                        <div className="font-bold text-teal-300 flex items-center gap-1.5">
                                            <Stethoscope className="w-4 h-4" />
                                            <span>AI Deployment Doctor ({doctorDiagnosis.category}):</span>
                                        </div>
                                        <p>{isRtl ? doctorDiagnosis.root_cause_ar : doctorDiagnosis.root_cause_en}</p>
                                        {doctorDiagnosis.fix_steps && (
                                            <ul className="list-disc ps-5 space-y-1 text-slate-300">
                                                {doctorDiagnosis.fix_steps.map((s, idx) => (
                                                    <li key={idx}>{s}</li>
                                                ))}
                                            </ul>
                                        )}
                                    </div>
                                )}
                            </div>
                        )}

                        {/* Releases & Rollback */}
                        {releases.filter((r) => r.status !== 'failed_health').length > 0 && (
                            <form onSubmit={handleRollback} className="dp-surface rounded-xl p-6 space-y-4">
                                <div className="flex items-center gap-2 text-amber-900 font-bold text-sm">
                                    <ShieldAlert className="w-5 h-5 text-amber-700" />
                                    <span>{isRtl ? 'استعادة إصدار سابق موثق بالـ Digest (Rollback)' : 'Digest-Pinned Release Rollback'}</span>
                                </div>
                                <select
                                    id="rollback-select"
                                    value={rollbackTargetId}
                                    onChange={(e) => setRollbackTargetId(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs bg-white"
                                >
                                    {releases
                                        .filter((r) => r.status !== 'failed_health')
                                        .map((r) => (
                                            <option key={r.id} value={r.id}>
                                                v{r.version_number} — {r.image_digest.slice(0, 26)}... ({r.status})
                                            </option>
                                        ))}
                                </select>
                                <label className="flex items-start gap-2 rounded-lg bg-amber-50 border border-amber-200 p-3 text-xs text-amber-950 cursor-pointer">
                                    <input
                                        id="chk-rollback-db-warning"
                                        type="checkbox"
                                        checked={ackDbNotRolledBack}
                                        onChange={(e) => setAckDbNotRolledBack(e.target.checked)}
                                        className="mt-0.5"
                                    />
                                    <span>
                                        {isRtl
                                            ? 'أقر بأن استعادة التطبيق لا تستعيد أو تحذف بيانات قاعدة البيانات.'
                                            : 'I acknowledge application rollback does NOT revert database schema or data.'}
                                    </span>
                                </label>
                                <button
                                    id="btn-execute-rollback"
                                    type="submit"
                                    disabled={busy || !ackDbNotRolledBack || !rollbackTargetId}
                                    className="px-5 py-2 rounded-lg text-xs font-semibold bg-amber-800 text-white disabled:opacity-50 cursor-pointer"
                                >
                                    {isRtl ? 'تنفيذ استعادة الإصدار' : 'Execute Rollback'}
                                </button>
                            </form>
                        )}
                    </div>
                )}

                {/* 3. SERVICES (Multi-Service Full-Stack Topology) */}
                {activeTab === 'services' && (
                    <div className="dp-surface rounded-xl p-6 space-y-4">
                        <h2 className="text-lg font-bold text-slate-900">
                            {isRtl
                                ? 'خدمات المشروع (Frontend · Backend · API · Worker · Scheduler · WebSocket)'
                                : 'Full-Stack Multi-Service Topology'}
                        </h2>
                        <p className="text-xs text-slate-500">
                            Isolated Docker Network: <code className="font-mono text-teal-800">{project.network_identifier || `dp-net-${project.id.slice(0, 8)}`}</code>
                        </p>
                        {(project.services?.length ?? 0) === 0 ? (
                            <p className="text-xs text-slate-500">
                                {isRtl ? 'ارفع مشروعًا أو deploypilot.json لاكتشاف وتشغيل الخدمات.' : 'Upload a project or multi-service deploypilot.json to populate services.'}
                            </p>
                        ) : (
                            <div className="grid md:grid-cols-2 gap-3">
                                {project.services?.map((svc) => (
                                    <div key={svc.id} className="p-4 rounded-lg border border-slate-200 text-xs space-y-1.5">
                                        <div className="flex items-center justify-between">
                                            <span className="font-bold text-slate-900">
                                                {svc.name} <span className="text-teal-700 uppercase">[{svc.role}]</span>
                                            </span>
                                            <span className="px-2 py-0.5 rounded bg-emerald-100 text-emerald-800 font-semibold">
                                                {svc.status}
                                            </span>
                                        </div>
                                        <div className="text-slate-600">
                                            Stack: <code>{svc.framework}</code> ({svc.runtime}) · Dir: <code>{svc.root_dir}</code>
                                        </div>
                                        <div className="text-slate-500 font-mono">
                                            {svc.port ? `Internal Port: ${svc.port}` : 'Background Worker/Scheduler'}
                                            {svc.upstream_port ? ` -> 127.0.0.1:${svc.upstream_port}` : ''} · RAM: {svc.ram_limit_mb} MiB
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>
                )}

                {/* 4. DOMAINS */}
                {activeTab === 'domains' && (
                    <div className="space-y-6">
                        <form onSubmit={handleRegisterDomain} className="dp-surface rounded-xl p-6 space-y-4">
                            <h2 className="text-lg font-bold text-slate-900">
                                {isRtl ? 'إدارة الدومينات وشهادات HTTPS' : 'Domains & DNS TXT Verification'}
                            </h2>
                            <div className="flex flex-wrap gap-2">
                                <input
                                    id="domain-hostname-input"
                                    type="text"
                                    dir="ltr"
                                    required
                                    placeholder="app.yourdomain.com"
                                    value={customHostname}
                                    onChange={(e) => setCustomHostname(e.target.value)}
                                    className="flex-1 min-w-60 rounded-lg border border-slate-300 px-3 py-2 text-xs font-mono"
                                />
                                <button
                                    id="btn-add-domain"
                                    type="submit"
                                    disabled={busy}
                                    className="px-4 py-2 rounded-lg text-xs font-semibold dp-btn-primary cursor-pointer"
                                >
                                    {isRtl ? 'إضافة دومين' : 'Add Domain'}
                                </button>
                            </div>
                        </form>

                        <div className="dp-surface rounded-xl p-6 space-y-3">
                            {project.domains?.map((dom) => (
                                <div key={dom.id} className="p-4 rounded-lg border border-slate-200 text-xs space-y-2">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <span dir="ltr" className="font-mono font-bold">https://{dom.hostname}</span>
                                        <div className="flex items-center gap-2">
                                            <span className="px-2 py-0.5 rounded bg-slate-100">DNS: {dom.verification_status}</span>
                                            <span className="px-2 py-0.5 rounded bg-emerald-100 text-emerald-800 font-semibold">SSL: {dom.ssl_status}</span>
                                            {dom.type === 'custom_domain' && (
                                                <button type="button" onClick={() => handleRemoveDomain(dom.id)} className="text-red-600 hover:underline cursor-pointer">
                                                    {isRtl ? 'حذف' : 'Remove'}
                                                </button>
                                            )}
                                        </div>
                                    </div>
                                    {dom.type === 'custom_domain' && dom.verification_status !== 'verified' && (
                                        <div className="rounded bg-slate-50 border border-slate-200 p-3 space-y-2">
                                            <div className="text-[11px] text-slate-600">
                                                {isRtl
                                                    ? 'أضف السجلّين التاليين عند مزوّد الدومين (Cloudflare / Namecheap / GoDaddy) ثم اضغط «تحقق وربط»:'
                                                    : 'Add both DNS records at your domain registrar, then click Verify & Connect:'}
                                            </div>
                                            <div dir="ltr" className="font-mono text-[11px] bg-white border border-slate-200 rounded p-2 space-y-1">
                                                <div>
                                                    <span className="text-teal-700 font-bold">A</span> · <strong>{dom.hostname}</strong> → <strong>94.72.98.0</strong>
                                                </div>
                                                <div>
                                                    <span className="text-teal-700 font-bold">TXT</span> · <strong>{dom.txt_record_name}</strong> → <strong>{dom.verification_token}</strong>
                                                </div>
                                            </div>
                                            <div className="text-[10px] text-emerald-700">
                                                {isRtl
                                                    ? 'بعد التحقق، يتم ربط الدومين بـ Nginx وإصدار شهادة HTTPS تلقائياً خلال 30–60 ثانية.'
                                                    : 'Once verified, Nginx routing and Let’s Encrypt HTTPS SSL are provisioned automatically within 30–60s.'}
                                            </div>
                                            <div className="flex flex-wrap gap-2">
                                                <button type="button" onClick={() => handleVerifyDomain(dom.id, false)} className="px-3 py-1 rounded dp-btn-primary cursor-pointer">
                                                    {isRtl ? 'تحقق وربط الدومين' : 'Verify DNS & Connect'}
                                                </button>
                                                {props.platform?.dns_mode === 'sandbox' && (
                                                    <button type="button" onClick={() => handleVerifyDomain(dom.id, true)} className="px-3 py-1 rounded bg-amber-700 text-white cursor-pointer">
                                                        [Sandbox] Simulate TXT & Verify
                                                    </button>
                                                )}
                                            </div>
                                        </div>
                                    )}
                                </div>
                            ))}
                        </div>
                    </div>
                )}

                {/* 5. DATABASES (PostgreSQL, MySQL, MongoDB, Redis) */}
                {activeTab === 'databases' && (
                    <div className="space-y-6">
                        <form onSubmit={handleCreateDatabase} className="dp-surface rounded-xl p-6 space-y-4">
                            <h2 className="text-lg font-bold text-slate-900">
                                {isRtl
                                    ? 'قواعد البيانات وخدمات البيانات المعزولة (PostgreSQL · MySQL · MongoDB · Redis)'
                                    : 'Isolated Managed Data Services (PostgreSQL · MySQL · MongoDB · Redis)'}
                            </h2>
                            <div className="grid sm:grid-cols-2 gap-3">
                                <select
                                    id="db-engine-select"
                                    value={dbEngine}
                                    onChange={(e) => setDbEngine(e.target.value as 'postgresql' | 'mysql' | 'mongodb' | 'redis')}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs bg-white"
                                >
                                    <option value="postgresql">PostgreSQL 16</option>
                                    <option value="mysql">MySQL 8.0</option>
                                    <option value="mongodb">MongoDB 7.0</option>
                                    <option value="redis">Redis 7</option>
                                </select>
                                <input
                                    id="db-name-input"
                                    type="text"
                                    dir="ltr"
                                    required
                                    value={dbName}
                                    onChange={(e) => setDbName(e.target.value.toLowerCase().replace(/[^a-z0-9_]/g, ''))}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs font-mono"
                                />
                            </div>
                            <button id="btn-create-database" type="submit" disabled={busy} className="px-4 py-2 rounded-lg text-xs font-semibold dp-btn-primary cursor-pointer">
                                {isRtl ? 'إنشاء الحاوية المعزولة وحقن متغيرات الاتصال' : 'Provision Isolated Container & Inject Secrets'}
                            </button>
                        </form>

                        <div className="dp-surface rounded-xl p-6 space-y-2">
                            {(project.database_resources?.length ?? 0) === 0 ? (
                                <p className="text-xs text-slate-500">{isRtl ? 'لا توجد خدمات بيانات بعد.' : 'No data services provisioned yet.'}</p>
                            ) : (
                                project.database_resources?.map((db) => (
                                    <div key={db.id} className="p-3.5 rounded-lg border border-slate-200 text-xs flex flex-wrap justify-between gap-2">
                                        <div>
                                            <strong>{db.name}</strong> ({db.engine}) — Host: <code className="font-mono">{db.host}:{db.port}</code> · DB:{' '}
                                            <code className="font-mono">{db.database_name}</code>
                                        </div>
                                        <span className="px-2 py-0.5 rounded bg-emerald-100 text-emerald-800 font-semibold">{db.status}</span>
                                    </div>
                                ))
                            )}
                        </div>
                    </div>
                )}

                {/* 6. ENVIRONMENT VARIABLES */}
                {activeTab === 'environment' && (
                    <div className="space-y-6">
                        <form onSubmit={handleSaveSecret} className="dp-surface rounded-xl p-6 space-y-4">
                            <h2 className="text-lg font-bold text-slate-900">
                                {isRtl ? 'متغيرات البيئة المشفرة (Write-Only — بدون طباعة للقيم)' : 'Encrypted Environment Variables (Write-Only)'}
                            </h2>
                            <div className="grid sm:grid-cols-2 gap-3">
                                <input
                                    id="env-key-input"
                                    type="text"
                                    dir="ltr"
                                    required
                                    placeholder="API_SECRET_KEY"
                                    value={envKey}
                                    onChange={(e) => setEnvKey(e.target.value.toUpperCase())}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs font-mono"
                                />
                                <input
                                    id="env-val-input"
                                    type="password"
                                    dir="ltr"
                                    required
                                    placeholder="••••••••••••"
                                    value={envVal}
                                    onChange={(e) => setEnvVal(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs font-mono"
                                />
                            </div>
                            <button id="btn-save-secret" type="submit" disabled={busy} className="px-4 py-2 rounded-lg text-xs font-semibold dp-btn-primary cursor-pointer">
                                {isRtl ? 'تشفير وحفظ' : 'Encrypt & Save'}
                            </button>
                        </form>

                        <div className="dp-surface rounded-xl p-6 space-y-2">
                            {environmentVariables.map((ev) => (
                                <div key={ev.id} className="flex items-center justify-between p-3 rounded-lg border border-slate-200 text-xs">
                                    <div>
                                        <code className="font-bold">{ev.key}</code>
                                        <span dir="ltr" className="ms-3 font-mono text-slate-400">{ev.value_fingerprint}</span>
                                    </div>
                                    <button type="button" onClick={() => handleDeleteSecret(ev.key)} className="text-red-600 p-1 cursor-pointer">
                                        <Trash2 className="w-4 h-4" />
                                    </button>
                                </div>
                            ))}
                        </div>
                    </div>
                )}

                {/* 7. LOGS (Dedicated Redacted Build & Runtime Log Stream) */}
                {activeTab === 'logs' && (
                    <div className="dp-surface rounded-xl p-6 space-y-4">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <h2 className="text-lg font-bold text-slate-900">
                                    {isRtl ? 'سجلات البناء والتشغيل (منقحة من الأسرار)' : 'Secret-Redacted Build & Runtime Logs'}
                                </h2>
                                {deployments.length > 0 && (
                                    <select
                                        value={selectedDeployment?.id || ''}
                                        onChange={(e) => {
                                            const found = deployments.find((d) => d.id === e.target.value) || null;
                                            setSelectedDeployment(found);
                                        }}
                                        className="mt-2 rounded border border-slate-300 px-2.5 py-1 text-xs bg-white font-mono"
                                    >
                                        {deployments.map((d) => (
                                            <option key={d.id} value={d.id}>
                                                {d.id.slice(0, 8)} — {formatDeploymentState(d.state, locale, uiMode)} ({new Date(d.created_at).toLocaleTimeString()})
                                            </option>
                                        ))}
                                    </select>
                                )}
                            </div>
                            {selectedDeployment && (
                                <div className="flex gap-2">
                                    <button
                                        type="button"
                                        onClick={() => fetchDeploymentLogs(selectedDeployment.id)}
                                        className="px-3 py-1.5 rounded border border-slate-300 text-xs font-medium cursor-pointer"
                                    >
                                        {isRtl ? 'تحديث' : 'Refresh'}
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => handleRunAiDoctor(selectedDeployment.id)}
                                        className="px-3 py-1.5 rounded dp-btn-primary text-xs font-semibold flex items-center gap-1 cursor-pointer"
                                    >
                                        <Stethoscope className="w-3.5 h-3.5" />
                                        AI Doctor
                                    </button>
                                </div>
                            )}
                        </div>

                        <div dir="ltr" className="bg-slate-950 text-slate-100 rounded-xl p-4 font-mono text-xs space-y-1.5 max-h-96 overflow-y-auto">
                            {logs.length === 0 ? (
                                <div className="text-slate-500">No log events recorded yet.</div>
                            ) : (
                                logs.map((ev) => (
                                    <div key={ev.cursor} className="flex items-start gap-2">
                                        <span className="text-slate-500 shrink-0">#{ev.cursor}</span>
                                        <span className={ev.level === 'error' ? 'text-red-400' : ev.level === 'warning' ? 'text-amber-300' : 'text-teal-400'}>
                                            [{ev.phase}]
                                        </span>
                                        <span className="break-all">{ev.message}</span>
                                    </div>
                                ))
                            )}
                        </div>
                    </div>
                )}

                {/* 8. METRICS (Real Container CPU, RAM & Network Telemetry) */}
                {activeTab === 'metrics' && (
                    <div className="dp-surface rounded-xl p-6 space-y-4">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <h2 className="text-lg font-bold text-slate-900">
                                    {isRtl ? 'مقاييس استهلاك الموارد الفعلية (CPU · RAM · Network)' : 'Live Container Resource Metrics'}
                                </h2>
                                <p className="text-xs text-slate-500">
                                    Quota: {project.ram_limit_mb} MiB RAM · {((project.cpu_limit_millicores ?? 1000) / 1000).toFixed(2)} vCPU ·{' '}
                                    {project.storage_limit_mb} MiB Storage
                                </p>
                            </div>
                            <button
                                id="btn-refresh-live-metrics"
                                type="button"
                                disabled={busy}
                                onClick={handleRefreshLiveMetrics}
                                className="px-4 py-2 rounded-lg text-xs font-semibold dp-btn-primary cursor-pointer"
                            >
                                {isRtl ? 'قياس الاستهلاك الحي الآن' : 'Sample Live Metrics Now'}
                            </button>
                        </div>

                        {liveMetrics.length === 0 ? (
                            <p className="text-xs text-slate-500">
                                {isRtl ? 'لا توجد عينات قياس بعد؛ انشر المشروع أو اضغط قياس الاستهلاك الحي.' : 'No telemetry samples yet; deploy the project or click Sample Live Metrics.'}
                            </p>
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="w-full text-xs">
                                    <thead>
                                        <tr className="border-b border-slate-200 text-slate-500">
                                            <th className="py-2 text-start">Service</th>
                                            <th className="py-2 text-start">CPU %</th>
                                            <th className="py-2 text-start">RAM Used / Limit</th>
                                            <th className="py-2 text-start">Network RX / TX</th>
                                            <th className="py-2 text-start">Recorded At</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {liveMetrics.map((m) => (
                                            <tr key={m.id} className="border-b border-slate-100 font-mono">
                                                <td className="py-2 font-bold">{m.service_name}</td>
                                                <td className="py-2">{m.cpu_percent}%</td>
                                                <td className="py-2">{m.ram_used_mb} / {m.ram_limit_mb} MiB</td>
                                                <td className="py-2">{m.network_rx_kb} KB / {m.network_tx_kb} KB</td>
                                                <td className="py-2 text-slate-500">{new Date(m.recorded_at).toLocaleTimeString()}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </div>
                )}

                {/* 9. STORAGE (Persistent Docker Volumes) */}
                {activeTab === 'storage' && (
                    <div className="space-y-6">
                        <form onSubmit={handleCreateVolume} className="dp-surface rounded-xl p-6 space-y-4">
                            <h2 className="text-lg font-bold text-slate-900">
                                {isRtl ? 'وحدات التخزين الدائمة المعزولة (Persistent Storage)' : 'Quota-Bounded Persistent Storage Volumes'}
                            </h2>
                            <div className="grid sm:grid-cols-3 gap-3 text-xs">
                                <input
                                    id="vol-name-input"
                                    type="text"
                                    dir="ltr"
                                    required
                                    value={volName}
                                    onChange={(e) => setVolName(e.target.value.toLowerCase().replace(/[^a-z0-9_-]/g, ''))}
                                    placeholder="uploads"
                                    className="rounded-lg border border-slate-300 px-3 py-2 font-mono"
                                />
                                <input
                                    id="vol-path-input"
                                    type="text"
                                    dir="ltr"
                                    required
                                    value={volMountPath}
                                    onChange={(e) => setVolMountPath(e.target.value)}
                                    placeholder="/app/storage/uploads"
                                    className="rounded-lg border border-slate-300 px-3 py-2 font-mono"
                                />
                                <input
                                    id="vol-quota-input"
                                    type="number"
                                    min={64}
                                    max={project.storage_limit_mb}
                                    value={volQuotaMb}
                                    onChange={(e) => setVolQuotaMb(Number(e.target.value))}
                                    className="rounded-lg border border-slate-300 px-3 py-2 font-mono"
                                />
                            </div>
                            <button id="btn-create-volume" type="submit" disabled={busy} className="px-4 py-2 rounded-lg text-xs font-semibold dp-btn-primary cursor-pointer">
                                {isRtl ? 'إنشاء وربط وحدة التخزين' : 'Create Persistent Volume'}
                            </button>
                        </form>

                        <div className="dp-surface rounded-xl p-6 space-y-2">
                            {(project.persistent_volumes?.length ?? 0) === 0 ? (
                                <p className="text-xs text-slate-500">{isRtl ? 'لا توجد وحدات تخزين دائمة.' : 'No persistent volumes configured.'}</p>
                            ) : (
                                project.persistent_volumes?.map((vol) => (
                                    <div key={vol.id} className="p-3.5 rounded-lg border border-slate-200 text-xs flex justify-between">
                                        <div>
                                            <strong>{vol.name}</strong> → <code className="font-mono">{vol.mount_path}</code> ({vol.size_quota_mb} MiB)
                                        </div>
                                        <code className="text-slate-500">{vol.docker_volume_name}</code>
                                    </div>
                                ))
                            )}
                        </div>
                    </div>
                )}

                {/* 10. BACKUPS */}
                {activeTab === 'backups' && (
                    <div className="space-y-6">
                        <div className="dp-surface rounded-xl p-6 space-y-4">
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <h2 className="text-lg font-bold text-slate-900">
                                    {isRtl ? 'النسخ الاحتياطي المشفر والاستعادة الفعلية' : 'Encrypted Backups & Database Restore'}
                                </h2>
                                <button id="btn-create-backup" type="button" disabled={busy} onClick={handleCreateBackup} className="px-4 py-2 rounded-lg text-xs font-semibold dp-btn-primary cursor-pointer">
                                    {isRtl ? 'أخذ نسخة احتياطية مشفرة الآن' : 'Create Encrypted Backup'}
                                </button>
                            </div>
                            {backups.map((bk) => (
                                <div key={bk.id} className="p-3 rounded-lg border border-slate-200 text-xs flex flex-wrap items-center justify-between gap-2">
                                    <div>
                                        <strong>{bk.scope}</strong> · <code className="font-mono">{bk.checksum_sha256.slice(0, 16)}...</code> ·{' '}
                                        <span className="text-emerald-800 font-semibold">{bk.status}</span>
                                    </div>
                                    <div className="flex gap-2">
                                        <button type="button" onClick={() => handleVerifyBackupRestore(bk.id, false)} className="px-3 py-1 rounded border border-teal-700 text-teal-800 cursor-pointer">
                                            {isRtl ? 'فحص السلامة' : 'Verify Integrity'}
                                        </button>
                                        <button type="button" onClick={() => handleVerifyBackupRestore(bk.id, true)} className="px-3 py-1 rounded bg-amber-800 text-white cursor-pointer">
                                            {isRtl ? 'استعادة لقاعدة البيانات' : 'Restore DB'}
                                        </button>
                                    </div>
                                </div>
                            ))}
                        </div>

                        <div className="dp-surface rounded-xl p-6 space-y-3">
                            <h3 className="text-sm font-bold text-slate-900">
                                {isRtl ? 'الباقة والفواتير (Sandbox)' : 'Workspace Plan & Sandbox Invoices'}
                            </h3>
                            <div className="grid sm:grid-cols-4 gap-3">
                                {plans.map((pl) => (
                                    <div key={pl.id} className="p-3 rounded-lg border border-slate-200 text-xs flex flex-col justify-between">
                                        <div className="font-bold">{isRtl ? pl.name_ar : pl.name_en} ({pl.price_monthly_sar} {pl.currency})</div>
                                        <button type="button" onClick={() => handleSandboxPlanCheckoutAndWebhook(pl.code)} className="mt-2 py-1 rounded bg-slate-900 text-white cursor-pointer">
                                            {isRtl ? 'تفعيل (Sandbox)' : 'Activate'}
                                        </button>
                                    </div>
                                ))}
                            </div>
                            <div className="text-xs text-slate-500">Invoices: {invoices.length}</div>
                        </div>
                    </div>
                )}

                {/* 11. SETTINGS (Resource Quotas + Safe Project Teardown) */}
                {activeTab === 'settings' && (
                    <div className="space-y-6">
                        <form onSubmit={handleSaveProjectSettings} className="dp-surface rounded-xl p-6 space-y-4">
                            <h2 className="text-lg font-bold text-slate-900">{isRtl ? 'إعدادات المشروع وحدود الحاويات' : 'Project Settings & Container Limits'}</h2>
                            <div className="grid sm:grid-cols-3 gap-3 text-xs">
                                <div>
                                    <label className="block font-semibold mb-1">{isRtl ? 'الاسم' : 'Project Name'}</label>
                                    <input
                                        id="settings-project-name"
                                        type="text"
                                        value={settingsName}
                                        onChange={(e) => setSettingsName(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-2"
                                    />
                                </div>
                                <div>
                                    <label className="block font-semibold mb-1">RAM Limit (MiB)</label>
                                    <input
                                        id="settings-ram-input"
                                        type="number"
                                        min={128}
                                        max={4096}
                                        value={settingsRam}
                                        onChange={(e) => setSettingsRam(Number(e.target.value))}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-2 font-mono"
                                    />
                                </div>
                                <div>
                                    <label className="block font-semibold mb-1">CPU (millicores, 1000 = 1 vCPU)</label>
                                    <input
                                        id="settings-cpu-input"
                                        type="number"
                                        min={100}
                                        max={4000}
                                        step={100}
                                        value={settingsCpu}
                                        onChange={(e) => setSettingsCpu(Number(e.target.value))}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-2 font-mono"
                                    />
                                </div>
                            </div>
                            <label className="flex items-center gap-2 text-xs cursor-pointer">
                                <input
                                    type="checkbox"
                                    checked={settingsAutoRollback}
                                    onChange={(e) => setSettingsAutoRollback(e.target.checked)}
                                />
                                <span>{isRtl ? 'الحفاظ التلقائي على الإصدار الحي عند فشل فحص صحة التحديث' : 'Keep live release active automatically on failed candidate health checks'}</span>
                            </label>
                            <button id="btn-save-project-settings" type="submit" disabled={busy} className="px-4 py-2 rounded-lg text-xs font-semibold dp-btn-primary cursor-pointer">
                                {isRtl ? 'حفظ الإعدادات' : 'Save Settings'}
                            </button>
                        </form>

                        <form onSubmit={handleDeleteProject} className="rounded-xl bg-red-50 border border-red-200 p-6 space-y-3">
                            <h3 className="text-sm font-bold text-red-900">
                                {isRtl ? 'حذف المشروع وتنظيف جميع الحاويات والشبكات والـ Volumes بأمان' : 'Delete Project & Safely Clean All Docker Resources'}
                            </h3>
                            <p className="text-xs text-red-800">
                                {isRtl
                                    ? `اكتب (${project.slug}) لتأكيد حذف المشروع وتدمير جميع الحاويات والصور المرتبطة به فقط.`
                                    : `Type '${project.slug}' to permanently delete this project and tear down its isolated containers, DBs, volumes, and network.`}
                            </p>
                            <div className="flex flex-wrap gap-2">
                                <input
                                    id="delete-project-confirm-input"
                                    type="text"
                                    dir="ltr"
                                    placeholder={project.slug}
                                    value={deleteConfirmSlug}
                                    onChange={(e) => setDeleteConfirmSlug(e.target.value)}
                                    className="rounded-lg border border-red-300 bg-white px-3 py-2 text-xs font-mono"
                                />
                                <button
                                    id="btn-delete-project-permanent"
                                    type="submit"
                                    disabled={busy}
                                    className="px-4 py-2 rounded-lg bg-red-700 hover:bg-red-800 text-white text-xs font-semibold cursor-pointer"
                                >
                                    {isRtl ? 'حذف المشروع وتنظيف الموارد' : 'Delete Project & Clean Resources'}
                                </button>
                            </div>
                        </form>
                    </div>
                )}

                {/* 12. AGENT DEPLOY */}
                {activeTab === 'agent' && (
                    <div className="space-y-6">
                        <div className="dp-surface rounded-xl p-6 space-y-4">
                            <div className="flex flex-wrap items-center justify-between gap-4">
                                <div>
                                    <h2 className="text-lg font-bold text-slate-900">Agent Deploy (V2 Autonomous Prompt)</h2>
                                    <p className="text-xs text-slate-600 mt-1">
                                        {isRtl
                                            ? 'تلقينة متكاملة خالية من كلمات مرور السيرفر أو المفاتيح الدائمة، تتيح للوكيل الاقتران بموافقتك وإنشاء الخدمات ورفع الكود وتشخيص الأخطاء والتحقق الحي.'
                                            : 'Self-contained dynamic prompt with zero server passwords or permanent keys.'}
                                    </p>
                                </div>
                                <button
                                    id="btn-generate-agent-session"
                                    type="button"
                                    disabled={busy}
                                    onClick={handleCreateAgentSession}
                                    className="px-4 py-2.5 rounded-lg text-xs font-semibold dp-btn-primary cursor-pointer"
                                >
                                    {isRtl ? 'توليد جلسة وتلقينة V2' : 'Generate Pairing Session & Prompt'}
                                </button>
                            </div>

                            {generatedPrompt && (
                                <div className="rounded-xl bg-slate-900 text-slate-100 p-4 space-y-3">
                                    <div className="flex items-center justify-between">
                                        <span className="text-xs font-semibold text-teal-300">Dynamic V2 Agent Prompt:</span>
                                        <button
                                            id="btn-copy-agent-prompt"
                                            type="button"
                                            onClick={copyPromptText}
                                            className="px-3 py-1 rounded bg-teal-700 text-white text-xs font-medium flex items-center gap-1.5 cursor-pointer"
                                        >
                                            {copiedPrompt ? <Check className="w-3.5 h-3.5" /> : <Copy className="w-3.5 h-3.5" />}
                                            {copiedPrompt ? 'Copied' : 'Copy'}
                                        </button>
                                    </div>
                                    <p className="text-xs leading-relaxed whitespace-pre-wrap font-mono bg-slate-950/60 p-3 rounded-lg border border-slate-800">
                                        {isRtl ? generatedPrompt.ar : generatedPrompt.en}
                                    </p>
                                </div>
                            )}
                        </div>

                        <div className="dp-surface rounded-xl p-6 space-y-2.5">
                            <h3 className="text-sm font-bold text-slate-900">{isRtl ? 'جلسات الاقتران' : 'Pairing Sessions'}</h3>
                            {agentSessions.map((sess) => (
                                <div key={sess.id} className="rounded-lg border border-slate-200 p-3.5 flex flex-wrap items-center justify-between gap-3 text-xs">
                                    <div>
                                        <span className="font-mono font-semibold">{sess.id.slice(0, 8)}...</span> —{' '}
                                        <span className="font-bold">{sess.status}</span>{' '}
                                        {sess.client_metadata?.label && <span className="text-slate-500">({sess.client_metadata.label})</span>}
                                    </div>
                                    <div className="flex gap-2">
                                        {sess.status === 'pending_approval' && (
                                            <button
                                                id={`btn-approve-session-${sess.id}`}
                                                type="button"
                                                onClick={() => handleApproveAgentSession(sess.id)}
                                                className="px-3 py-1.5 rounded dp-btn-primary font-semibold cursor-pointer"
                                            >
                                                {isRtl ? 'موافقة على الاقتران' : 'Approve Pairing'}
                                            </button>
                                        )}
                                        {sess.status !== 'revoked' && sess.status !== 'expired' && (
                                            <button
                                                id={`btn-revoke-session-${sess.id}`}
                                                type="button"
                                                onClick={() => handleRevokeAgentSession(sess.id)}
                                                className="px-3 py-1.5 rounded border border-red-300 text-red-700 cursor-pointer"
                                            >
                                                {isRtl ? 'إلغاء' : 'Revoke'}
                                            </button>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>
                )}

                {/* 13. SECURITY (Container Hardening, Vulnerability Scan & Project Audit Trail) */}
                {activeTab === 'security' && (
                    <div className="space-y-6">
                        <div className="dp-surface rounded-xl p-6 space-y-3">
                            <h2 className="text-lg font-bold text-slate-900">
                                {isRtl ? 'وضع العزل الأمني وفحص الثغرات' : 'Container Isolation Posture & Vulnerability Advisories'}
                            </h2>
                            <div className="grid sm:grid-cols-4 gap-3 text-xs">
                                <div className="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-950">
                                    <strong>Non-Root Execution</strong>
                                    <div className="mt-1">UID 65532 / 101 Enforced</div>
                                </div>
                                <div className="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-950">
                                    <strong>Capabilities</strong>
                                    <div className="mt-1">--cap-drop=ALL · no-new-privileges</div>
                                </div>
                                <div className="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-950">
                                    <strong>Docker Socket</strong>
                                    <div className="mt-1">Never Mounted</div>
                                </div>
                                <div className="p-3 rounded-lg bg-slate-50 border border-slate-200">
                                    <strong>Dependency Advisories</strong>
                                    <div className="mt-1">{latestAnalysis?.vulnerability_findings?.length ?? 0} finding(s)</div>
                                </div>
                            </div>

                            {(latestAnalysis?.vulnerability_findings?.length ?? 0) > 0 && (
                                <div className="space-y-1.5 pt-2">
                                    {latestAnalysis?.vulnerability_findings?.map((vf, idx) => (
                                        <div key={idx} className="p-2.5 rounded bg-amber-50 border border-amber-200 text-xs text-amber-950">
                                            <strong className="uppercase">[{vf.severity}]</strong> <code>{vf.package}</code> — {vf.advisory}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>

                        <div className="dp-surface rounded-xl p-6">
                            <h3 className="text-sm font-bold text-slate-900 mb-3">
                                {isRtl ? 'سجل التدقيق الأمني للمشروع (منقح من الأسرار)' : 'Project Security Audit Trail (Secret-Redacted)'}
                            </h3>
                            <div className="overflow-x-auto max-h-72 overflow-y-auto">
                                <table className="w-full text-xs">
                                    <thead>
                                        <tr className="border-b border-slate-200 text-slate-500">
                                            <th className="py-2 text-start">Action</th>
                                            <th className="py-2 text-start">Actor</th>
                                            <th className="py-2 text-start">Target</th>
                                            <th className="py-2 text-start">Timestamp</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {securityAuditLogs.map((log) => (
                                            <tr key={log.id} className="border-b border-slate-100">
                                                <td className="py-2 font-mono font-semibold text-teal-800">{log.action}</td>
                                                <td className="py-2">{log.actor_type}</td>
                                                <td className="py-2 font-mono">{log.target_type}</td>
                                                <td className="py-2 text-slate-500">{log.created_at}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
