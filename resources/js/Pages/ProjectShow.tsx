import React, { useEffect, useState } from 'react';
import { Head, router, usePage } from '@inertiajs/react';
import axios from 'axios';
import { AppLayout } from '../Layouts/AppLayout';
import { DeploymentPipelineBar } from '../Components/DeploymentPipelineBar';
import { createApiClient, extractApiError } from '../lib/apiClient';
import { formatDeploymentState } from '../i18n/translations';
import {
    AgentSession,
    Analysis,
    BackupRecord,
    Deployment,
    DeploymentLogEvent,
    EnvironmentVarSummary,
    Invoice,
    Plan,
    Project,
    Release,
    SharedPageProps,
} from '../types/deploypilot';
import {
    Activity,
    AlertTriangle,
    Bot,
    Check,
    Copy,
    Database,
    ExternalLink,
    FileArchive,
    Globe,
    History,
    KeyRound,
    Play,
    RefreshCw,
    RotateCcw,
    ShieldAlert,
    Square,
    Trash2,
} from 'lucide-react';

interface Props {
    project: Project;
    environmentVariables: EnvironmentVarSummary[];
    agentSessions: AgentSession[];
    analyses: Analysis[];
    deployments: Deployment[];
    releases: Release[];
    backups: BackupRecord[];
    plans: Plan[];
    invoices: Invoice[];
    initialTab: string;
    initialSessionId?: string | null;
}

type TabKey =
    | 'overview'
    | 'agent'
    | 'zip'
    | 'deployments'
    | 'releases'
    | 'environment'
    | 'databases'
    | 'domains'
    | 'backups_billing';

export default function ProjectShow({
    project,
    environmentVariables,
    agentSessions,
    analyses,
    deployments,
    releases,
    backups,
    plans,
    invoices,
    initialTab,
}: Props) {
    const { props } = usePage<SharedPageProps>();
    const locale = props.locale || 'ar';
    const uiMode = props.uiMode || 'beginner';
    const isRtl = locale === 'ar';
    const api = createApiClient(props.auth?.api_token);

    const validTabs: TabKey[] = [
        'overview',
        'agent',
        'zip',
        'deployments',
        'releases',
        'environment',
        'databases',
        'domains',
        'backups_billing',
    ];
    const [activeTab, setActiveTab] = useState<TabKey>(
        validTabs.includes(initialTab as TabKey) ? (initialTab as TabKey) : 'overview'
    );

    const [busy, setBusy] = useState(false);
    const [bannerError, setBannerError] = useState<string | null>(null);
    const [bannerSuccess, setBannerSuccess] = useState<string | null>(null);

    // Agent Deploy State
    const [generatedPrompt, setGeneratedPrompt] = useState<{ ar: string; en: string; sessionId: string } | null>(null);
    const [copiedPrompt, setCopiedPrompt] = useState(false);

    // ZIP Deploy State
    const [selectedZip, setSelectedZip] = useState<File | null>(null);
    const [uploadProgress, setUploadProgress] = useState<number>(0);
    const [latestAnalysis, setLatestAnalysis] = useState<Analysis | null>(analyses[0] ?? null);
    const [approveMigrations, setApproveMigrations] = useState(false);

    // Deployments & Redacted Cursor Logs State
    const [selectedDeployment, setSelectedDeployment] = useState<Deployment | null>(deployments[0] ?? null);
    const [logs, setLogs] = useState<DeploymentLogEvent[]>([]);

    // Rollback State
    const [rollbackTargetId, setRollbackTargetId] = useState<string>(releases[1]?.id ?? releases[0]?.id ?? '');
    const [ackDbNotRolledBack, setAckDbNotRolledBack] = useState(false);

    // Environment State
    const [envKey, setEnvKey] = useState('');
    const [envVal, setEnvVal] = useState('');

    // Database State
    const [dbEngine, setDbEngine] = useState<'postgresql' | 'mysql'>('postgresql');
    const [dbName, setDbName] = useState('main');

    // Domain State
    const [customHostname, setCustomHostname] = useState('');

    const reloadPage = () => router.reload();

    useEffect(() => {
        if (selectedDeployment) {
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

    // 1. Overview Runtime Controls
    const handleRuntimeControl = (action: 'start' | 'stop' | 'restart') =>
        runAction(async () => {
            await api.post(`/projects/${project.id}/${action}`);
            reloadPage();
        }, isRtl ? `تم تنفيذ أمر (${action}) بنجاح.` : `Runtime ${action} completed.`);

    // 2. Agent Deploy Handlers
    const handleCreateAgentSession = () =>
        runAction(async () => {
            const resp = await api.post(`/projects/${project.id}/agent-sessions`, { label: 'Dashboard Pairing' });
            const d = resp.data.data;
            setGeneratedPrompt({
                ar: d.prompt_ar,
                en: d.prompt_en,
                sessionId: d.session.id,
            });
            reloadPage();
        }, isRtl ? 'تم توليد جلسة اقتران مؤقتة وتلقينة ديناميكية خالية من المفاتيح الدائمة.' : 'Generated short-lived pairing session and dynamic prompt.');

    const handleApproveAgentSession = (sessionId: string) =>
        runAction(async () => {
            await api.post(`/agent-sessions/${sessionId}/approve`);
            reloadPage();
        }, isRtl ? 'تمت الموافقة على جلسة الوكيل؛ يمكن للوكيل الآن تبادل الرمز لمرة واحدة.' : 'Session approved for one-time token exchange.');

    const handleRevokeAgentSession = (sessionId: string) =>
        runAction(async () => {
            await api.delete(`/agent-sessions/${sessionId}`);
            reloadPage();
        }, isRtl ? 'تم إلغاء جلسة الوكيل وإبطال أي رموز مرتبطة بها فورًا.' : 'Agent session and associated tokens revoked immediately.');

    const copyPromptText = async () => {
        if (!generatedPrompt) return;
        const text = isRtl ? generatedPrompt.ar : generatedPrompt.en;
        await navigator.clipboard.writeText(text);
        setCopiedPrompt(true);
        setTimeout(() => setCopiedPrompt(false), 2000);
    };

    // 3. ZIP Deploy Handlers
    const handleUploadAndAnalyzeZip = (e: React.FormEvent) => {
        e.preventDefault();
        if (!selectedZip) return;

        runAction(async () => {
            setUploadProgress(10);
            const authResp = await api.post(`/projects/${project.id}/uploads`, {
                size_bytes: selectedZip.size,
            });
            const { upload_id: uploadId, upload_url: uploadUrl } = authResp.data.data;

            await axios.put(uploadUrl, selectedZip, {
                headers: { 'Content-Type': 'application/zip' },
                onUploadProgress: (ev) => {
                    if (ev.total) {
                        setUploadProgress(Math.min(85, Math.round((ev.loaded / ev.total) * 85)));
                    }
                },
            });

            setUploadProgress(90);
            const compResp = await api.post(`/uploads/${uploadId}/complete`);
            const artifactId = compResp.data.data.artifact.id;

            const anResp = await api.post(`/projects/${project.id}/analyses`, {
                artifact_id: artifactId,
            });
            setUploadProgress(100);
            setLatestAnalysis(anResp.data.data);
            reloadPage();
        }, isRtl ? 'اجتاز الأرشيف الحجر الأمني واكتمل التحليل الحتمي.' : 'Archive passed security quarantine and deterministic analysis completed.');
    };

    const handleStartDeploymentFromAnalysis = (analysis: Analysis) =>
        runAction(async () => {
            if (!analysis.artifact_id) return;
            const depResp = await api.post(`/projects/${project.id}/deployments`, {
                artifact_id: analysis.artifact_id,
                analysis_id: analysis.id,
                idempotency_key: `ui-deploy-${analysis.id}-${Date.now()}`,
                approve_db_migrations: approveMigrations,
            });
            setSelectedDeployment(depResp.data.data);
            setActiveTab('deployments');
            await fetchDeploymentLogs(depResp.data.data.id);
            reloadPage();
        }, isRtl ? 'تمت جدولة وتنفيذ عملية النشر.' : 'Deployment scheduled and executed.');

    // 4. Cancel & Rollback Handlers
    const handleCancelDeployment = (deploymentId: string) =>
        runAction(async () => {
            await api.post(`/deployments/${deploymentId}/cancel`);
            reloadPage();
        }, isRtl ? 'تم إلغاء عملية النشر بأمان.' : 'Deployment cancelled safely.');

    const handleRollback = (e: React.FormEvent) => {
        e.preventDefault();
        runAction(async () => {
            const resp = await api.post(`/projects/${project.id}/rollback`, {
                target_release_id: rollbackTargetId,
                acknowledge_db_not_rolled_back: ackDbNotRolledBack,
            });
            setSelectedDeployment(resp.data.data);
            setActiveTab('deployments');
            reloadPage();
        }, isRtl ? 'تمت استعادة الإصدار الموثق بالـ Digest بنجاح دون المساس بقاعدة البيانات.' : 'Rolled back to verified release digest without altering database tables.');
    };

    // 5. Environment Secret Handlers (Write-Only, Never Echoed)
    const handleSaveSecret = (e: React.FormEvent) => {
        e.preventDefault();
        runAction(async () => {
            const cleanKey = envKey.trim().toUpperCase();
            await api.put(`/projects/${project.id}/environment/${cleanKey}`, {
                value: envVal,
                is_secret: true,
            });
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

    // 6. Database Handlers
    const handleCreateDatabase = (e: React.FormEvent) => {
        e.preventDefault();
        runAction(async () => {
            await api.post(`/projects/${project.id}/databases`, {
                engine: dbEngine,
                name: dbName,
                inject_env: true,
            });
            reloadPage();
        }, isRtl ? 'تم إنشاء قاعدة البيانات وحقن متغيرات الاتصال المشفرة.' : 'Provisioned database and injected encrypted connection variables.');
    };

    // 7. Domain Handlers
    const handleRegisterDomain = (e: React.FormEvent) => {
        e.preventDefault();
        runAction(async () => {
            await api.post(`/projects/${project.id}/domains`, { hostname: customHostname });
            setCustomHostname('');
            reloadPage();
        }, isRtl ? 'تم تسجيل طلب الدومين؛ أضف سجل TXT لإثبات الملكية.' : 'Registered domain challenge; add DNS TXT record to verify ownership.');
    };

    const handleVerifyDomain = (domainId: string, simulateSandboxTxt: boolean) =>
        runAction(async () => {
            await api.post(`/domains/${domainId}/verify`, { simulate_sandbox_txt: simulateSandboxTxt });
            reloadPage();
        }, isRtl ? 'تم التحقق من ملكية الدومين وتفعيل حالة الشهادة.' : 'Verified domain TXT ownership and activated SSL status.');

    const handleRemoveDomain = (domainId: string) =>
        runAction(async () => {
            await api.delete(`/domains/${domainId}`);
            reloadPage();
        }, isRtl ? 'تمت إزالة ربط الدومين.' : 'Unlinked custom domain.');

    // 8. Backup & Billing Sandbox Handlers
    const handleCreateBackup = () =>
        runAction(async () => {
            await api.post(`/projects/${project.id}/backups`, { scope: 'project_db' });
            reloadPage();
        }, isRtl ? 'تم إنشاء نسخة احتياطية مشفرة مع بصمة SHA-256.' : 'Created encrypted backup with SHA-256 checksum.');

    const handleVerifyBackupRestore = (backupId: string) =>
        runAction(async () => {
            await api.post(`/backups/${backupId}/verify-restore`);
            reloadPage();
        }, isRtl ? 'نجح تمرين فك التشفير والتحقق من سلامة النسخة الاحتياطية.' : 'Encrypted backup integrity & restore verification drill passed.');

    const handleSandboxPlanCheckoutAndWebhook = (planCode: string) =>
        runAction(async () => {
            const checkout = await api.post('/billing/checkout', { plan_code: planCode });
            const invoiceId = checkout.data.data.invoice.id;
            await api.post(`/billing/invoices/${invoiceId}/simulate-sandbox-webhook`);
            reloadPage();
        }, isRtl ? 'تم إصدار فاتورة Sandbox وتفعيلها عبر Webhook موقع.' : 'Created sandbox invoice and activated via signed webhook.');

    const tabs: Array<{ key: TabKey; labelAr: string; labelEn: string; icon: React.ReactNode }> = [
        { key: 'overview', labelAr: 'نظرة عامة', labelEn: 'Overview', icon: <Activity className="w-4 h-4" /> },
        { key: 'agent', labelAr: 'Agent Deploy', labelEn: 'Agent Deploy', icon: <Bot className="w-4 h-4" /> },
        { key: 'zip', labelAr: 'ZIP Deploy', labelEn: 'ZIP Deploy', icon: <FileArchive className="w-4 h-4" /> },
        { key: 'deployments', labelAr: 'النشر والسجلات', labelEn: 'Deployments & Logs', icon: <RefreshCw className="w-4 h-4" /> },
        { key: 'releases', labelAr: 'الإصدارات والاستعادة', labelEn: 'Releases & Rollback', icon: <History className="w-4 h-4" /> },
        { key: 'environment', labelAr: 'الأسرار والمتغيرات', labelEn: 'Environment Secrets', icon: <KeyRound className="w-4 h-4" /> },
        { key: 'databases', labelAr: 'قواعد البيانات', labelEn: 'Databases', icon: <Database className="w-4 h-4" /> },
        { key: 'domains', labelAr: 'الدومينات و HTTPS', labelEn: 'Domains & SSL', icon: <Globe className="w-4 h-4" /> },
        { key: 'backups_billing', labelAr: 'النسخ الاحتياطي والفوترة', labelEn: 'Backups & Billing', icon: <RotateCcw className="w-4 h-4" /> },
    ];

    return (
        <AppLayout>
            <Head title={`${project.name} — DeployPilot`} />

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
                            <span>•</span>
                            <span>
                                {isRtl ? 'الإطار:' : 'Framework:'}{' '}
                                <strong>{project.framework || (isRtl ? 'تلقائي' : 'Auto')}</strong>
                            </span>
                            {uiMode === 'advanced' && (
                                <>
                                    <span>•</span>
                                    <span className="font-mono">ID: {project.id}</span>
                                </>
                            )}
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

                {/* Feedback Banners */}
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

                {/* Navigation Tabs */}
                <div role="tablist" className="flex flex-wrap gap-1.5 border-b border-slate-200 pb-2">
                    {tabs.map((tab) => (
                        <button
                            key={tab.key}
                            id={`tab-btn-${tab.key}`}
                            role="tab"
                            aria-selected={activeTab === tab.key}
                            type="button"
                            onClick={() => setActiveTab(tab.key)}
                            className={`px-3 py-2 rounded-lg text-xs font-semibold flex items-center gap-1.5 cursor-pointer transition-colors ${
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

                {/* TAB 1: OVERVIEW */}
                {activeTab === 'overview' && (
                    <div className="space-y-6">
                        <div className="grid sm:grid-cols-3 gap-4">
                            <div className="dp-surface rounded-xl p-5">
                                <span className="text-xs text-slate-500">{isRtl ? 'الإصدار الحي الحالي' : 'Current Live Release'}</span>
                                <div className="text-lg font-bold text-slate-900 mt-1">
                                    {project.current_release
                                        ? `v${project.current_release.version_number}`
                                        : isRtl
                                          ? 'لا يوجد إصدار حي بعد'
                                          : 'No live release yet'}
                                </div>
                                {project.current_release && uiMode === 'advanced' && (
                                    <div dir="ltr" className="font-mono text-[11px] text-slate-500 truncate mt-1">
                                        {project.current_release.image_digest}
                                    </div>
                                )}
                            </div>
                            <div className="dp-surface rounded-xl p-5">
                                <span className="text-xs text-slate-500">{isRtl ? 'موارد المشروع المحجوزة' : 'Allocated Quotas'}</span>
                                <div className="text-lg font-bold text-slate-900 mt-1">
                                    {project.ram_limit_mb} MiB RAM · {Math.round(project.storage_limit_mb / 1024)} GB
                                </div>
                            </div>
                            <div className="dp-surface rounded-xl p-5">
                                <span className="text-xs text-slate-500">{isRtl ? 'الأسرار المشفرة / قواعد البيانات' : 'Encrypted Secrets / DBs'}</span>
                                <div className="text-lg font-bold text-slate-900 mt-1">
                                    {environmentVariables.length} Secrets · {project.database_resources?.length || 0} DB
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

                {/* TAB 2: AGENT DEPLOY */}
                {activeTab === 'agent' && (
                    <div className="space-y-6">
                        <div className="dp-surface rounded-xl p-6 space-y-4">
                            <div className="flex flex-wrap items-center justify-between gap-4">
                                <div>
                                    <h2 className="text-lg font-bold text-slate-900">
                                        {isRtl ? 'النشر عبر تلقينة الوكيل البرمجي (Agent Deploy)' : 'AI Coding Agent Deploy'}
                                    </h2>
                                    <p className="text-xs text-slate-600 mt-1">
                                        {isRtl
                                            ? 'تولد المنصة جلسة اقتران قصيرة العمر لمرة واحدة فقط دون مفاتيح دائمة. بعد إرسال التلقينة لوكيلك، وافق على الجلسة أدناه.'
                                            : 'Generates a single-use short-lived pairing session with zero permanent keys. Approve the session below when your agent requests pairing.'}
                                    </p>
                                </div>
                                <button
                                    id="btn-generate-agent-session"
                                    type="button"
                                    disabled={busy}
                                    onClick={handleCreateAgentSession}
                                    className="px-4 py-2.5 rounded-lg text-xs font-semibold dp-btn-primary cursor-pointer"
                                >
                                    {isRtl ? 'توليد جلسة نشر وتلقينة جديدة' : 'Generate Pairing Session & Prompt'}
                                </button>
                            </div>

                            {generatedPrompt && (
                                <div className="rounded-xl bg-slate-900 text-slate-100 p-4 space-y-3">
                                    <div className="flex items-center justify-between">
                                        <span className="text-xs font-semibold text-teal-300">
                                            {isRtl ? 'التلقينة الديناميكية الجاهزة للنسخ (بدون مفاتيح دائمة):' : 'Dynamic Agent Prompt (Zero Permanent Keys):'}
                                        </span>
                                        <button
                                            id="btn-copy-agent-prompt"
                                            type="button"
                                            onClick={copyPromptText}
                                            className="px-3 py-1 rounded bg-teal-700 hover:bg-teal-600 text-white text-xs font-medium flex items-center gap-1.5 cursor-pointer"
                                        >
                                            {copiedPrompt ? <Check className="w-3.5 h-3.5" /> : <Copy className="w-3.5 h-3.5" />}
                                            {copiedPrompt ? (isRtl ? 'تم النسخ' : 'Copied') : isRtl ? 'نسخ التلقينة' : 'Copy Prompt'}
                                        </button>
                                    </div>
                                    <p className="text-xs leading-relaxed whitespace-pre-wrap font-mono bg-slate-950/60 p-3 rounded-lg border border-slate-800">
                                        {isRtl ? generatedPrompt.ar : generatedPrompt.en}
                                    </p>
                                </div>
                            )}
                        </div>

                        <div className="dp-surface rounded-xl p-6">
                            <h3 className="text-sm font-bold text-slate-900 mb-3">
                                {isRtl ? 'جلسات الاقتران والرموز المؤقتة' : 'Pairing Sessions & Scoped Tokens'}
                            </h3>
                            {agentSessions.length === 0 ? (
                                <p className="text-xs text-slate-500">
                                    {isRtl ? 'لا توجد جلسات اقتران بعد.' : 'No pairing sessions created yet.'}
                                </p>
                            ) : (
                                <div className="space-y-2.5">
                                    {agentSessions.map((sess) => (
                                        <div
                                            key={sess.id}
                                            className="rounded-lg border border-slate-200 p-3.5 flex flex-wrap items-center justify-between gap-3 text-xs"
                                        >
                                            <div>
                                                <div className="font-semibold text-slate-900 flex items-center gap-2">
                                                    <span className="font-mono">{sess.id.slice(0, 8)}...</span>
                                                    <span
                                                        className={`px-2 py-0.5 rounded font-semibold ${
                                                            sess.status === 'approved' || sess.status === 'exchanged'
                                                                ? 'bg-emerald-100 text-emerald-800'
                                                                : sess.status === 'revoked' || sess.status === 'expired'
                                                                  ? 'bg-red-100 text-red-800'
                                                                  : 'bg-amber-100 text-amber-900'
                                                        }`}
                                                    >
                                                        {sess.status}
                                                    </span>
                                                </div>
                                                <div className="text-slate-500 mt-0.5">
                                                    {isRtl ? 'ينتهي في:' : 'Expires:'} {new Date(sess.expires_at).toLocaleString()}
                                                </div>
                                            </div>
                                            <div className="flex items-center gap-2">
                                                {sess.status === 'pending_approval' && (
                                                    <button
                                                        id={`btn-approve-session-${sess.id}`}
                                                        type="button"
                                                        disabled={busy}
                                                        onClick={() => handleApproveAgentSession(sess.id)}
                                                        className="px-3 py-1.5 rounded-md dp-btn-primary font-semibold cursor-pointer"
                                                    >
                                                        {isRtl ? 'موافقة على الاقتران' : 'Approve Pairing'}
                                                    </button>
                                                )}
                                                {sess.status !== 'revoked' && sess.status !== 'expired' && (
                                                    <button
                                                        id={`btn-revoke-session-${sess.id}`}
                                                        type="button"
                                                        disabled={busy}
                                                        onClick={() => handleRevokeAgentSession(sess.id)}
                                                        className="px-3 py-1.5 rounded-md border border-red-300 text-red-700 hover:bg-red-50 font-medium cursor-pointer"
                                                    >
                                                        {isRtl ? 'إلغاء الجلسة' : 'Revoke'}
                                                    </button>
                                                )}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    </div>
                )}

                {/* TAB 3: ZIP DEPLOY */}
                {activeTab === 'zip' && (
                    <div className="space-y-6">
                        <div className="dp-surface rounded-xl p-6">
                            <h2 className="text-lg font-bold text-slate-900 mb-1">
                                {isRtl ? 'رفع أرشيف ZIP المؤمّن (Quarantine & Auto-Detector)' : 'Quarantined ZIP Upload & Plan Approval'}
                            </h2>
                            <p className="text-xs text-slate-600 mb-4">
                                {isRtl
                                    ? 'لا تضمّن ملف .env أو الأسرار أو مجلد .git أو node_modules داخل الأرشيف. الحد الأقصى 50MB.'
                                    : 'Exclude .env, secrets, .git, and node_modules from your archive. Max 50MB compressed.'}
                            </p>

                            <form onSubmit={handleUploadAndAnalyzeZip} className="space-y-4">
                                <div>
                                    <label htmlFor="zip-file-input" className="block text-xs font-semibold text-slate-700 mb-1.5">
                                        {isRtl ? 'ملف أرشيف المشروع (.zip)' : 'Project Archive (.zip)'}
                                    </label>
                                    <input
                                        id="zip-file-input"
                                        type="file"
                                        accept=".zip,application/zip"
                                        required
                                        onChange={(e) => setSelectedZip(e.target.files?.[0] ?? null)}
                                        className="block w-full text-xs text-slate-700 file:me-3 file:py-2 file:px-4 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-teal-50 file:text-teal-800 hover:file:bg-teal-100"
                                    />
                                </div>

                                {uploadProgress > 0 && uploadProgress < 100 && (
                                    <div className="w-full bg-slate-200 rounded-full h-2">
                                        <div className="bg-teal-700 h-2 rounded-full transition-all" style={{ width: `${uploadProgress}%` }} />
                                    </div>
                                )}

                                <button
                                    id="btn-upload-analyze-zip"
                                    type="submit"
                                    disabled={busy || !selectedZip}
                                    className="px-5 py-2.5 rounded-lg text-xs font-semibold dp-btn-primary disabled:opacity-50 cursor-pointer"
                                >
                                    {busy ? '...' : isRtl ? 'رفع وفحص الحجر الأمني والتحليل' : 'Upload, Quarantine Scan & Analyze'}
                                </button>
                            </form>
                        </div>

                        {latestAnalysis && (
                            <div className="dp-surface rounded-xl p-6 space-y-4">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <h3 className="text-base font-bold text-slate-900">
                                        {isRtl ? 'خطة البناء المكتشفة ومتطلبات التشغيل' : 'Detected Build Plan & Requirements'}
                                    </h3>
                                    <span
                                        className={`px-2.5 py-0.5 rounded text-xs font-semibold ${
                                            latestAnalysis.status === 'ready'
                                                ? 'bg-emerald-100 text-emerald-800'
                                                : 'bg-amber-100 text-amber-900'
                                        }`}
                                    >
                                        {latestAnalysis.status.toUpperCase()}
                                    </span>
                                </div>

                                <div className="grid sm:grid-cols-3 gap-3 text-xs">
                                    <div className="p-3 rounded-lg bg-slate-50 border border-slate-200">
                                        <span className="text-slate-500 block">{isRtl ? 'الإطار المكتشف' : 'Detected Framework'}</span>
                                        <strong className="text-slate-900">{latestAnalysis.detected_framework}</strong>
                                    </div>
                                    <div className="p-3 rounded-lg bg-slate-50 border border-slate-200">
                                        <span className="text-slate-500 block">{isRtl ? 'بيئة التشغيل' : 'Runtime'}</span>
                                        <strong className="font-mono text-slate-900">{latestAnalysis.detected_runtime}</strong>
                                    </div>
                                    <div className="p-3 rounded-lg bg-slate-50 border border-slate-200">
                                        <span className="text-slate-500 block">{isRtl ? 'القالب المعزول' : 'Approved Template'}</span>
                                        <strong className="font-mono text-slate-900">
                                            {String(latestAnalysis.build_plan?.template ?? '')}
                                        </strong>
                                    </div>
                                </div>

                                {(latestAnalysis.missing_env_keys?.length ?? 0) > 0 && (
                                    <div className="rounded-lg bg-amber-50 border border-amber-200 p-4 text-xs text-amber-950 space-y-2">
                                        <div className="font-bold">
                                            {isRtl
                                                ? 'متغيرات بيئة مطلوبة ناقصة (يجب إضافتها قبل بدء النشر):'
                                                : 'Missing Required Environment Secrets (Configure before deploying):'}
                                        </div>
                                        <div className="flex flex-wrap gap-1.5">
                                            {latestAnalysis.missing_env_keys?.map((k) => (
                                                <code key={k} className="px-2 py-0.5 rounded bg-white border border-amber-300 font-mono">
                                                    {k}
                                                </code>
                                            ))}
                                        </div>
                                        <button
                                            id="btn-jump-to-env"
                                            type="button"
                                            onClick={() => setActiveTab('environment')}
                                            className="px-3 py-1.5 rounded bg-amber-800 text-white font-semibold cursor-pointer"
                                        >
                                            {isRtl ? 'إدخال الأسرار المشفرة الآن' : 'Configure Encrypted Secrets Now'}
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
                                                ? 'تم اكتشاف Laravel Migrations: أوافق صراحة على تطبيق الترحيلات (يتطلب وجود نسخة احتياطية حديثة عند تحديث إصدار حي، ولن يتم تشغيل down migrations تلقائيًا).'
                                                : 'Laravel DB migrations detected: I explicitly approve running forward migrations (requires recent backup when updating live apps; never runs down migrations).'}
                                        </span>
                                    </label>
                                )}

                                {uiMode === 'advanced' && latestAnalysis.manifest && (
                                    <pre dir="ltr" className="bg-slate-900 text-slate-100 rounded-lg p-3 text-xs overflow-x-auto">
                                        {JSON.stringify(latestAnalysis.manifest, null, 2)}
                                    </pre>
                                )}

                                <button
                                    id="btn-approve-deploy-plan"
                                    type="button"
                                    disabled={busy || latestAnalysis.status !== 'ready'}
                                    onClick={() => handleStartDeploymentFromAnalysis(latestAnalysis)}
                                    className="px-5 py-2.5 rounded-lg text-xs font-semibold dp-btn-primary disabled:opacity-50 cursor-pointer"
                                >
                                    {isRtl ? 'الموافقة على خطة البناء وبدء النشر' : 'Approve Build Plan & Start Deployment'}
                                </button>
                            </div>
                        )}
                    </div>
                )}

                {/* TAB 4: DEPLOYMENTS & REDACTED LOGS */}
                {activeTab === 'deployments' && (
                    <div className="space-y-6">
                        {selectedDeployment ? (
                            <div className="dp-surface rounded-xl p-6 space-y-5">
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <div>
                                        <h2 className="text-base font-bold text-slate-900">
                                            {isRtl ? 'تفاصيل عملية النشر' : 'Deployment Execution'}{' '}
                                            <span className="font-mono text-xs text-slate-500">({selectedDeployment.id.slice(0, 8)})</span>
                                        </h2>
                                        <p className="text-xs text-slate-500">
                                            Provider: <code>{selectedDeployment.provider}</code> · Trigger: <code>{selectedDeployment.triggered_by_type}</code>
                                        </p>
                                    </div>
                                    {!['LIVE', 'FAILED', 'CANCELLED', 'SUSPENDED'].includes(selectedDeployment.state) && (
                                        <button
                                            id="btn-cancel-deployment"
                                            type="button"
                                            disabled={busy}
                                            onClick={() => handleCancelDeployment(selectedDeployment.id)}
                                            className="px-3 py-1.5 rounded-lg border border-red-300 text-red-700 hover:bg-red-50 text-xs font-semibold cursor-pointer"
                                        >
                                            {isRtl ? 'إلغاء النشر بأمان' : 'Cancel Deployment'}
                                        </button>
                                    )}
                                </div>

                                <DeploymentPipelineBar
                                    currentState={selectedDeployment.state}
                                    locale={locale}
                                    uiMode={uiMode}
                                    errorMessage={selectedDeployment.error_message}
                                />

                                <div>
                                    <div className="flex items-center justify-between mb-2">
                                        <span className="text-xs font-bold text-slate-800">
                                            {isRtl ? 'سجلات البناء والتشغيل (منقحة تلقائيًا من الأسرار)' : 'Build & Runtime Logs (Secret-Redacted)'}
                                        </span>
                                        <button
                                            id="btn-refresh-logs"
                                            type="button"
                                            onClick={() => fetchDeploymentLogs(selectedDeployment.id)}
                                            className="text-xs text-teal-700 hover:underline cursor-pointer"
                                        >
                                            {isRtl ? 'تحديث السجلات' : 'Refresh Logs'}
                                        </button>
                                    </div>
                                    <div dir="ltr" className="bg-slate-950 text-slate-100 rounded-xl p-4 font-mono text-xs space-y-1.5 max-h-80 overflow-y-auto">
                                        {logs.length === 0 ? (
                                            <div className="text-slate-500">No log events recorded yet.</div>
                                        ) : (
                                            logs.map((ev) => (
                                                <div key={ev.cursor} className="flex items-start gap-2">
                                                    <span className="text-slate-500 shrink-0">#{ev.cursor}</span>
                                                    <span
                                                        className={`uppercase shrink-0 ${
                                                            ev.level === 'error'
                                                                ? 'text-red-400'
                                                                : ev.level === 'warning'
                                                                  ? 'text-amber-300'
                                                                  : 'text-teal-400'
                                                        }`}
                                                    >
                                                        [{ev.phase}]
                                                    </span>
                                                    <span className="break-all">{ev.message}</span>
                                                </div>
                                            ))
                                        )}
                                    </div>
                                </div>
                            </div>
                        ) : (
                            <div className="dp-surface rounded-xl p-8 text-center text-xs text-slate-500">
                                {isRtl ? 'لم تبدأ أي عملية نشر لهذا المشروع بعد.' : 'No deployments have been triggered yet.'}
                            </div>
                        )}

                        {deployments.length > 1 && (
                            <div className="dp-surface rounded-xl p-5">
                                <h3 className="text-xs font-bold text-slate-700 mb-3">
                                    {isRtl ? 'سجل عمليات النشر السابقة' : 'Deployment History'}
                                </h3>
                                <div className="space-y-2">
                                    {deployments.map((d) => (
                                        <button
                                            key={d.id}
                                            type="button"
                                            onClick={() => setSelectedDeployment(d)}
                                            className={`w-full text-start p-3 rounded-lg border text-xs flex items-center justify-between cursor-pointer ${
                                                selectedDeployment?.id === d.id
                                                    ? 'border-teal-600 bg-teal-50/40'
                                                    : 'border-slate-200 hover:bg-slate-50'
                                            }`}
                                        >
                                            <span className="font-mono">{d.id.slice(0, 8)}</span>
                                            <span className="font-semibold">{formatDeploymentState(d.state, locale, uiMode)}</span>
                                            <span className="text-slate-500">{new Date(d.created_at).toLocaleString()}</span>
                                        </button>
                                    ))}
                                </div>
                            </div>
                        )}
                    </div>
                )}

                {/* TAB 5: RELEASES & ROLLBACK */}
                {activeTab === 'releases' && (
                    <div className="space-y-6">
                        <div className="dp-surface rounded-xl p-6">
                            <h2 className="text-lg font-bold text-slate-900 mb-3">
                                {isRtl ? 'سجل الإصدارات الموثقة بالـ SHA-256 Digest' : 'Digest-Pinned Releases'}
                            </h2>
                            {releases.length === 0 ? (
                                <p className="text-xs text-slate-500">{isRtl ? 'لا توجد إصدارات بعد.' : 'No releases deployed yet.'}</p>
                            ) : (
                                <div className="overflow-x-auto">
                                    <table className="w-full text-xs">
                                        <thead>
                                            <tr className="border-b border-slate-200 text-slate-500">
                                                <th className="py-2 text-start">{isRtl ? 'الإصدار' : 'Version'}</th>
                                                <th className="py-2 text-start">Image Digest</th>
                                                <th className="py-2 text-start">{isRtl ? 'الحالة' : 'Status'}</th>
                                                <th className="py-2 text-start">{isRtl ? 'فحص الصحة' : 'Health Probe'}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {releases.map((rel) => (
                                                <tr key={rel.id} className="border-b border-slate-100">
                                                    <td className="py-2.5 font-bold">v{rel.version_number}</td>
                                                    <td dir="ltr" className="py-2.5 font-mono text-slate-600">
                                                        {rel.image_digest.slice(0, 26)}...
                                                    </td>
                                                    <td className="py-2.5">
                                                        <span
                                                            className={`px-2 py-0.5 rounded font-semibold ${
                                                                rel.status === 'live'
                                                                    ? 'bg-emerald-100 text-emerald-800'
                                                                    : rel.status === 'failed_health'
                                                                      ? 'bg-red-100 text-red-800'
                                                                      : 'bg-slate-100 text-slate-700'
                                                            }`}
                                                        >
                                                            {rel.status}
                                                        </span>
                                                    </td>
                                                    <td className="py-2.5 font-mono">
                                                        HTTP {String(rel.health_result?.status_code ?? '—')}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </div>

                        {releases.filter((r) => r.status !== 'failed_health').length > 0 && (
                            <form onSubmit={handleRollback} className="dp-surface rounded-xl p-6 space-y-4">
                                <div className="flex items-center gap-2 text-amber-900 font-bold text-sm">
                                    <ShieldAlert className="w-5 h-5 text-amber-700" />
                                    <span>{isRtl ? 'استعادة إصدار سابق معروف (Rollback)' : 'Rollback to Verified Release'}</span>
                                </div>

                                <div>
                                    <label htmlFor="rollback-select" className="block text-xs font-semibold text-slate-700 mb-1">
                                        {isRtl ? 'اختر الإصدار المستهدف' : 'Select Target Verified Release'}
                                    </label>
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
                                                    v{r.version_number} — {r.image_digest.slice(0, 24)}... ({r.status})
                                                </option>
                                            ))}
                                    </select>
                                </div>

                                <label
                                    htmlFor="chk-rollback-db-warning"
                                    className="flex items-start gap-2 rounded-lg bg-amber-50 border border-amber-200 p-3 text-xs text-amber-950 cursor-pointer"
                                >
                                    <input
                                        id="chk-rollback-db-warning"
                                        type="checkbox"
                                        checked={ackDbNotRolledBack}
                                        onChange={(e) => setAckDbNotRolledBack(e.target.checked)}
                                        className="mt-0.5"
                                    />
                                    <span>
                                        {isRtl
                                            ? 'تحذير إلزامي: أقر بأن استعادة صورة التطبيق لا تستعيد قاعدة البيانات ولا تشغل down migrations أو تحذف بيانات.'
                                            : 'Mandatory Warning: I understand rolling back the application container does NOT roll back database schema or data.'}
                                    </span>
                                </label>

                                <button
                                    id="btn-execute-rollback"
                                    type="submit"
                                    disabled={busy || !ackDbNotRolledBack || !rollbackTargetId}
                                    className="px-5 py-2 rounded-lg text-xs font-semibold bg-amber-800 hover:bg-amber-900 text-white disabled:opacity-50 cursor-pointer"
                                >
                                    {isRtl ? 'تنفيذ استعادة الإصدار' : 'Execute Application Rollback'}
                                </button>
                            </form>
                        )}
                    </div>
                )}

                {/* TAB 6: ENCRYPTED ENVIRONMENT SECRETS */}
                {activeTab === 'environment' && (
                    <div className="space-y-6">
                        <form onSubmit={handleSaveSecret} className="dp-surface rounded-xl p-6 space-y-4">
                            <h2 className="text-lg font-bold text-slate-900">
                                {isRtl ? 'متغيرات البيئة المشفرة (Write-Only — لا تُطبع قيمها أبدًا)' : 'Encrypted Environment Secrets (Write-Only, Zero Echo)'}
                            </h2>
                            <div className="grid sm:grid-cols-2 gap-3">
                                <div>
                                    <label htmlFor="env-key-input" className="block text-xs font-semibold text-slate-700 mb-1">
                                        Key (A-Z0-9_)
                                    </label>
                                    <input
                                        id="env-key-input"
                                        type="text"
                                        dir="ltr"
                                        required
                                        placeholder="DATABASE_URL"
                                        value={envKey}
                                        onChange={(e) => setEnvKey(e.target.value.toUpperCase())}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs font-mono"
                                    />
                                </div>
                                <div>
                                    <label htmlFor="env-val-input" className="block text-xs font-semibold text-slate-700 mb-1">
                                        {isRtl ? 'القيمة السرية (تُشفر خارج قاعدة البيانات)' : 'Secret Value (Encrypted with APP_KEY)'}
                                    </label>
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
                            </div>
                            <button
                                id="btn-save-secret"
                                type="submit"
                                disabled={busy}
                                className="px-4 py-2 rounded-lg text-xs font-semibold dp-btn-primary cursor-pointer"
                            >
                                {isRtl ? 'تشفير وحفظ السر' : 'Encrypt & Save Secret'}
                            </button>
                        </form>

                        <div className="dp-surface rounded-xl p-6">
                            <h3 className="text-sm font-bold text-slate-900 mb-3">
                                {isRtl ? 'المفاتيح المخزنة (تُعرض البصمة فقط)' : 'Configured Keys (HMAC Fingerprints Only)'}
                            </h3>
                            {environmentVariables.length === 0 ? (
                                <p className="text-xs text-slate-500">{isRtl ? 'لا توجد متغيرات مضافة بعد.' : 'No variables configured yet.'}</p>
                            ) : (
                                <div className="space-y-2">
                                    {environmentVariables.map((ev) => (
                                        <div key={ev.id} className="flex items-center justify-between p-3 rounded-lg border border-slate-200 text-xs">
                                            <div>
                                                <code className="font-bold text-slate-900">{ev.key}</code>
                                                <span dir="ltr" className="ms-3 font-mono text-slate-400">
                                                    {ev.value_fingerprint}
                                                </span>
                                            </div>
                                            <button
                                                id={`btn-del-env-${ev.key}`}
                                                type="button"
                                                disabled={busy}
                                                onClick={() => handleDeleteSecret(ev.key)}
                                                className="text-red-600 hover:text-red-800 p-1 cursor-pointer"
                                            >
                                                <Trash2 className="w-4 h-4" />
                                            </button>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    </div>
                )}

                {/* TAB 7: DATABASES */}
                {activeTab === 'databases' && (
                    <div className="space-y-6">
                        <form onSubmit={handleCreateDatabase} className="dp-surface rounded-xl p-6 space-y-4">
                            <h2 className="text-lg font-bold text-slate-900">
                                {isRtl ? 'إنشاء قاعدة بيانات مدارة وفق حصة الباقة' : 'Provision Quota-Managed Template Database'}
                            </h2>
                            <div className="grid sm:grid-cols-2 gap-3">
                                <div>
                                    <label htmlFor="db-engine-select" className="block text-xs font-semibold text-slate-700 mb-1">
                                        {isRtl ? 'المحرك المعتمد' : 'Approved Engine'}
                                    </label>
                                    <select
                                        id="db-engine-select"
                                        value={dbEngine}
                                        onChange={(e) => setDbEngine(e.target.value as 'postgresql' | 'mysql')}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs bg-white"
                                    >
                                        <option value="postgresql">PostgreSQL 16</option>
                                        <option value="mysql">MySQL 8.0</option>
                                    </select>
                                </div>
                                <div>
                                    <label htmlFor="db-name-input" className="block text-xs font-semibold text-slate-700 mb-1">
                                        {isRtl ? 'الاسم المنطقي' : 'Resource Name'}
                                    </label>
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
                            </div>
                            <button
                                id="btn-create-database"
                                type="submit"
                                disabled={busy}
                                className="px-4 py-2 rounded-lg text-xs font-semibold dp-btn-primary cursor-pointer"
                            >
                                {isRtl ? 'إنشاء وحقن أسرار الاتصال تلقائيًا' : 'Provision & Auto-Inject Encrypted Secrets'}
                            </button>
                        </form>

                        <div className="dp-surface rounded-xl p-6">
                            <h3 className="text-sm font-bold text-slate-900 mb-3">
                                {isRtl ? 'قواعد البيانات الحالية' : 'Provisioned Databases'}
                            </h3>
                            {(project.database_resources?.length ?? 0) === 0 ? (
                                <p className="text-xs text-slate-500">{isRtl ? 'لا توجد قواعد بيانات منشأة.' : 'No databases provisioned yet.'}</p>
                            ) : (
                                <div className="space-y-2">
                                    {project.database_resources?.map((db) => (
                                        <div key={db.id} className="p-3.5 rounded-lg border border-slate-200 text-xs flex flex-wrap justify-between gap-2">
                                            <div>
                                                <strong>{db.name}</strong> ({db.engine}) — <code className="font-mono">{db.database_name}</code>
                                            </div>
                                            <span className="px-2 py-0.5 rounded bg-emerald-100 text-emerald-800 font-semibold">{db.status}</span>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    </div>
                )}

                {/* TAB 8: DOMAINS & SSL */}
                {activeTab === 'domains' && (
                    <div className="space-y-6">
                        <form onSubmit={handleRegisterDomain} className="dp-surface rounded-xl p-6 space-y-4">
                            <h2 className="text-lg font-bold text-slate-900">
                                {isRtl ? 'ربط دومين خارجي وإثبات الملكية عبر DNS TXT' : 'Custom Domain & DNS TXT Ownership Verification'}
                            </h2>
                            <p className="text-xs text-slate-500">
                                {isRtl
                                    ? 'ملاحظة: شراء الدومينات الجديدة عبر موزع خارجي مرحلة لاحقة تتطلب تفعيل حساب موزع وتسعير منفصل.'
                                    : 'Note: Direct domain purchasing via registrar reseller API is a subsequent phase requiring reseller account activation.'}
                            </p>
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
                                    {isRtl ? 'تسجيل طلب الربط' : 'Add Custom Domain'}
                                </button>
                            </div>
                        </form>

                        <div className="dp-surface rounded-xl p-6 space-y-3">
                            <h3 className="text-sm font-bold text-slate-900">{isRtl ? 'الدومينات المرتبطة' : 'Configured Domains'}</h3>
                            {project.domains?.map((dom) => (
                                <div key={dom.id} className="p-4 rounded-lg border border-slate-200 text-xs space-y-2">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <div dir="ltr" className="font-mono font-bold text-slate-900">
                                            https://{dom.hostname}
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <span className="px-2 py-0.5 rounded bg-slate-100 font-medium">
                                                DNS: {dom.verification_status}
                                            </span>
                                            <span
                                                className={`px-2 py-0.5 rounded font-semibold ${
                                                    dom.ssl_status === 'active'
                                                        ? 'bg-emerald-100 text-emerald-800'
                                                        : 'bg-amber-100 text-amber-900'
                                                }`}
                                            >
                                                SSL: {dom.ssl_status}
                                            </span>
                                            {dom.type === 'custom_domain' && (
                                                <button
                                                    type="button"
                                                    onClick={() => handleRemoveDomain(dom.id)}
                                                    className="text-red-600 hover:underline ms-2 cursor-pointer"
                                                >
                                                    {isRtl ? 'إزالة' : 'Remove'}
                                                </button>
                                            )}
                                        </div>
                                    </div>

                                    {dom.type === 'custom_domain' && dom.verification_status !== 'verified' && (
                                        <div className="rounded bg-slate-50 border border-slate-200 p-3 space-y-2">
                                            <div dir="ltr" className="font-mono text-[11px] text-slate-700">
                                                TXT Host: <strong>{dom.txt_record_name}</strong>
                                                <br />
                                                TXT Value: <strong>{dom.verification_token}</strong>
                                            </div>
                                            <div className="flex flex-wrap gap-2">
                                                <button
                                                    type="button"
                                                    disabled={busy}
                                                    onClick={() => handleVerifyDomain(dom.id, false)}
                                                    className="px-3 py-1 rounded dp-btn-primary font-semibold cursor-pointer"
                                                >
                                                    {isRtl ? 'تحقق من DNS الآن' : 'Verify DNS TXT'}
                                                </button>
                                                {props.platform?.dns_mode === 'sandbox' && (
                                                    <button
                                                        type="button"
                                                        disabled={busy}
                                                        onClick={() => handleVerifyDomain(dom.id, true)}
                                                        className="px-3 py-1 rounded bg-amber-700 text-white font-semibold cursor-pointer"
                                                    >
                                                        {isRtl ? '[Sandbox] محاكاة نشر سجل TXT والتحقق' : '[Sandbox] Simulate TXT Record & Verify'}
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

                {/* TAB 9: BACKUPS & SANDBOX BILLING */}
                {activeTab === 'backups_billing' && (
                    <div className="space-y-6">
                        <div className="dp-surface rounded-xl p-6 space-y-4">
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <div>
                                    <h2 className="text-lg font-bold text-slate-900">
                                        {isRtl ? 'النسخ الاحتياطي المشفر واختبار الاستعادة' : 'Encrypted Backups & Restore Verification'}
                                    </h2>
                                    <p className="text-xs text-slate-500">
                                        {isRtl
                                            ? 'تُشفر النسخ الاحتياطية بـ AES-256 مع تحقق SHA-256 قبل اعتماد أي تحديث يتضمن ترحيلات.'
                                            : 'Backups are AES-256 encrypted and checksum-verified via non-destructive restore drills.'}
                                    </p>
                                </div>
                                <button
                                    id="btn-create-backup"
                                    type="button"
                                    disabled={busy}
                                    onClick={handleCreateBackup}
                                    className="px-4 py-2 rounded-lg text-xs font-semibold dp-btn-primary cursor-pointer"
                                >
                                    {isRtl ? 'إنشاء نسخة احتياطية مشفرة' : 'Create Encrypted Backup'}
                                </button>
                            </div>

                            {backups.length > 0 && (
                                <div className="space-y-2">
                                    {backups.map((bk) => (
                                        <div key={bk.id} className="p-3 rounded-lg border border-slate-200 text-xs flex flex-wrap items-center justify-between gap-2">
                                            <div>
                                                <span className="font-semibold">{bk.scope}</span> ·{' '}
                                                <code className="font-mono text-slate-500">{bk.checksum_sha256.slice(0, 16)}...</code> ·{' '}
                                                <span className="text-emerald-800 font-semibold">{bk.status}</span>
                                            </div>
                                            <button
                                                type="button"
                                                disabled={busy}
                                                onClick={() => handleVerifyBackupRestore(bk.id)}
                                                className="px-3 py-1 rounded border border-teal-700 text-teal-800 hover:bg-teal-50 font-medium cursor-pointer"
                                            >
                                                {isRtl ? 'اختبار فك التشفير والاستعادة' : 'Run Restore Verification Drill'}
                                            </button>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>

                        <div className="dp-surface rounded-xl p-6 space-y-4">
                            <h2 className="text-lg font-bold text-slate-900">
                                {isRtl ? 'ترقية الباقة (وضع Sandbox بـ Webhook موقع)' : 'Upgrade Plan (Sandbox Signed Webhook Flow)'}
                            </h2>
                            <div className="grid sm:grid-cols-4 gap-3">
                                {plans.map((pl) => (
                                    <div key={pl.id} className="p-4 rounded-lg border border-slate-200 text-xs flex flex-col justify-between">
                                        <div>
                                            <div className="font-bold text-slate-900">{isRtl ? pl.name_ar : pl.name_en}</div>
                                            <div className="text-base font-bold mt-1">
                                                {pl.price_monthly_sar} {pl.currency}
                                            </div>
                                        </div>
                                        <button
                                            type="button"
                                            disabled={busy}
                                            onClick={() => handleSandboxPlanCheckoutAndWebhook(pl.code)}
                                            className="mt-3 py-1.5 px-2 rounded bg-slate-900 text-white hover:bg-slate-800 font-semibold cursor-pointer"
                                        >
                                            {isRtl ? 'تفعيل (Sandbox)' : 'Activate (Sandbox)'}
                                        </button>
                                    </div>
                                ))}
                            </div>
                            {invoices.length > 0 && (
                                <div className="text-xs text-slate-500">
                                    {isRtl ? `عدد الفواتير المسجلة: ${invoices.length}` : `Recorded Sandbox Invoices: ${invoices.length}`}
                                </div>
                            )}
                        </div>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
