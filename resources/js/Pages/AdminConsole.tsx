import React, { useEffect, useState } from 'react';
import { Head, usePage } from '@inertiajs/react';
import { AppLayout } from '../Layouts/AppLayout';
import { SharedPageProps } from '../types/deploypilot';
import { createApiClient, extractApiError } from '../lib/apiClient';
import { Shield, Server as ServerIcon, AlertTriangle, Check, BrainCircuit, Lock } from 'lucide-react';

interface AdminOverviewData {
    tenants: Array<{ id: string; name: string; slug: string; status: string; projects_count: number }>;
    projects: Array<{ id: string; name: string; subdomain: string; status: string }>;
    servers: Array<{
        id: string;
        name: string;
        role: string;
        mem_available_mb: number;
        disk_free_gb: number;
        load_average: number;
        min_mem_available_mb: number;
        min_disk_free_gb: number;
        max_load_threshold: number;
        max_concurrent_builds: number;
        active_builds: number;
        accepting_builds: boolean;
        admission: { allowed: boolean; reasons: string[] };
    }>;
    ai_settings: {
        provider: 'mock' | 'deepseek' | 'openai_compatible' | 'disabled';
        base_url: string;
        model: string;
        has_api_key: boolean;
    };
    security_settings: {
        registration_mode: 'public' | 'operator_only';
    };
    deployment_queue: Array<{ id: string; state: string; provider: string; created_at: string; project?: { name: string } }>;
    audit_logs: Array<{ id: number; action: string; actor_type: string; target_type: string; created_at: string; metadata: Record<string, unknown> }>;
}

export default function AdminConsole() {
    const { props } = usePage<SharedPageProps>();
    const isRtl = (props.locale || 'ar') === 'ar';
    const api = createApiClient(props.auth?.api_token);

    const [data, setData] = useState<AdminOverviewData | null>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);

    // AI Config State
    const [aiProvider, setAiProvider] = useState('mock');
    const [aiBaseUrl, setAiBaseUrl] = useState('https://api.deepseek.com/v1');
    const [aiModel, setAiModel] = useState('deepseek-chat');
    const [aiApiKey, setAiApiKey] = useState('');

    // Registration Policy State
    const [regMode, setRegMode] = useState<'public' | 'operator_only'>('public');

    const loadOverview = async () => {
        setLoading(true);
        try {
            const resp = await api.get('/admin/overview');
            const d: AdminOverviewData = resp.data.data;
            setData(d);
            if (d.ai_settings) {
                setAiProvider(d.ai_settings.provider);
                setAiBaseUrl(d.ai_settings.base_url || 'https://api.deepseek.com/v1');
                setAiModel(d.ai_settings.model || 'deepseek-chat');
            }
            if (d.security_settings) {
                setRegMode(d.security_settings.registration_mode || 'public');
            }
            setError(null);
        } catch (err) {
            setError(extractApiError(err));
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        loadOverview();
    }, []);

    const saveAiSettings = async (e: React.FormEvent) => {
        e.preventDefault();
        try {
            await api.put('/admin/ai-settings', {
                provider: aiProvider,
                base_url: aiBaseUrl || undefined,
                model: aiModel,
                api_key: aiApiKey || undefined,
            });
            setAiApiKey('');
            setNotice(isRtl ? 'تم حفظ مزود ونموذج الذكاء الاصطناعي.' : 'Saved AI provider and model configuration.');
            await loadOverview();
        } catch (err) {
            setError(extractApiError(err));
        }
    };

    const saveSecurityPolicy = async (mode: 'public' | 'operator_only') => {
        try {
            await api.put('/admin/security-settings', { registration_mode: mode });
            setRegMode(mode);
            setNotice(isRtl ? 'تم تحديث سياسة التسجيل للمنصة.' : 'Updated platform registration lock policy.');
            await loadOverview();
        } catch (err) {
            setError(extractApiError(err));
        }
    };

    const toggleTenantSuspension = async (tenantId: string, suspend: boolean) => {
        try {
            await api.post(`/admin/tenants/${tenantId}/suspension`, { suspend });
            setNotice(isRtl ? 'تم تحديث حالة العميل.' : 'Updated tenant suspension status.');
            await loadOverview();
        } catch (err) {
            setError(extractApiError(err));
        }
    };

    const stopProjectDeployments = async (projectId: string) => {
        try {
            await api.post(`/admin/projects/${projectId}/stop-deployments`, { suspend_project: false });
            setNotice(isRtl ? 'تم إيقاف عمليات النشر الجارية للمشروع.' : 'Stopped active project deployments.');
            await loadOverview();
        } catch (err) {
            setError(extractApiError(err));
        }
    };

    const toggleServerBuilds = async (srv: AdminOverviewData['servers'][number]) => {
        try {
            await api.put(`/admin/servers/${srv.id}/thresholds`, {
                min_mem_available_mb: srv.min_mem_available_mb,
                min_disk_free_gb: srv.min_disk_free_gb,
                max_load_threshold: srv.max_load_threshold,
                max_concurrent_builds: srv.max_concurrent_builds || 1,
                accepting_builds: !srv.accepting_builds,
            });
            setNotice(isRtl ? 'تم تحديث حالة قبول أعمال البناء للسيرفر.' : 'Updated server build admission toggle.');
            await loadOverview();
        } catch (err) {
            setError(extractApiError(err));
        }
    };

    const pruneServerBuildCache = async (serverId: string) => {
        try {
            await api.post(`/admin/servers/${serverId}/prune-cache`);
            setNotice(isRtl ? 'تم تنظيف صور البناء المؤقتة الموسومة بـ DeployPilot بأمان دون لمس الحاويات الأخرى.' : 'Safely pruned DeployPilot-labeled dangling build images.');
            await loadOverview();
        } catch (err) {
            setError(extractApiError(err));
        }
    };

    return (
        <AppLayout>
            <Head title={isRtl ? 'لوحة إدارة المنصة V2 — DeployPilot' : 'Platform Admin Console V2 — DeployPilot'} />

            <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">
                <div>
                    <h1 className="text-2xl font-bold text-slate-900 flex items-center gap-2">
                        <Shield className="w-6 h-6 text-teal-700" />
                        <span>{isRtl ? 'لوحة تحكم مدير المنصة V2 (بدون عرض قيم الأسرار)' : 'Platform Administrator Console V2 (Zero Secret Exposure)'}</span>
                    </h1>
                </div>

                {error && (
                    <div role="alert" className="rounded-lg bg-red-50 border border-red-200 p-3 text-xs text-red-900 flex items-center gap-2">
                        <AlertTriangle className="w-4 h-4" />
                        <span>{error}</span>
                    </div>
                )}
                {notice && (
                    <div className="rounded-lg bg-emerald-50 border border-emerald-200 p-3 text-xs text-emerald-900 flex items-center gap-2">
                        <Check className="w-4 h-4" />
                        <span>{notice}</span>
                    </div>
                )}

                {loading ? (
                    <div className="dp-surface rounded-xl p-8 text-center text-xs text-slate-500">Loading telemetry...</div>
                ) : (
                    data && (
                        <>
                            {/* AI Provider & Model Selector + Operator Registration Lock */}
                            <div className="grid md:grid-cols-2 gap-6">
                                <form onSubmit={saveAiSettings} className="dp-surface rounded-xl p-6 space-y-3 text-xs">
                                    <h2 className="text-base font-bold text-slate-900 flex items-center gap-2">
                                        <BrainCircuit className="w-4 h-4 text-teal-700" />
                                        <span>{isRtl ? 'إعدادات الذكاء الاصطناعي (DeepSeek & OpenAI-Compatible)' : 'Unified AI Provider & Model Selector'}</span>
                                    </h2>
                                    <div className="grid sm:grid-cols-2 gap-2.5">
                                        <div>
                                            <label className="block font-semibold mb-1">Provider</label>
                                            <select
                                                id="admin-ai-provider"
                                                value={aiProvider}
                                                onChange={(e) => setAiProvider(e.target.value)}
                                                className="w-full rounded border border-slate-300 px-2.5 py-1.5 bg-white"
                                            >
                                                <option value="mock">Deterministic Local Fallback (Mock)</option>
                                                <option value="deepseek">DeepSeek API</option>
                                                <option value="openai_compatible">OpenAI-Compatible Endpoint</option>
                                                <option value="disabled">Disabled</option>
                                            </select>
                                        </div>
                                        <div>
                                            <label className="block font-semibold mb-1">Model Name</label>
                                            <input
                                                id="admin-ai-model"
                                                type="text"
                                                dir="ltr"
                                                value={aiModel}
                                                onChange={(e) => setAiModel(e.target.value)}
                                                className="w-full rounded border border-slate-300 px-2.5 py-1.5 font-mono"
                                            />
                                        </div>
                                    </div>
                                    <div className="grid sm:grid-cols-2 gap-2.5">
                                        <div>
                                            <label className="block font-semibold mb-1">Base URL</label>
                                            <input
                                                id="admin-ai-baseurl"
                                                type="url"
                                                dir="ltr"
                                                value={aiBaseUrl}
                                                onChange={(e) => setAiBaseUrl(e.target.value)}
                                                className="w-full rounded border border-slate-300 px-2.5 py-1.5 font-mono"
                                            />
                                        </div>
                                        <div>
                                            <label className="block font-semibold mb-1">
                                                API Key (Write-Only {data.ai_settings?.has_api_key ? '· Stored' : ''})
                                            </label>
                                            <input
                                                id="admin-ai-apikey"
                                                type="password"
                                                dir="ltr"
                                                placeholder="sk-••••••••"
                                                value={aiApiKey}
                                                onChange={(e) => setAiApiKey(e.target.value)}
                                                className="w-full rounded border border-slate-300 px-2.5 py-1.5 font-mono"
                                            />
                                        </div>
                                    </div>
                                    <button id="btn-save-ai-settings" type="submit" className="px-4 py-2 rounded-lg dp-btn-primary font-semibold cursor-pointer">
                                        {isRtl ? 'حفظ إعدادات النموذج' : 'Save AI Model Settings'}
                                    </button>
                                </form>

                                <div className="dp-surface rounded-xl p-6 space-y-3 text-xs">
                                    <h2 className="text-base font-bold text-slate-900 flex items-center gap-2">
                                        <Lock className="w-4 h-4 text-amber-700" />
                                        <span>{isRtl ? 'حماية النسخة الخاصة بالمشغل (قفل التسجيل العام)' : 'Operator Instance Protection (Registration Lock)'}</span>
                                    </h2>
                                    <p className="text-slate-600 leading-relaxed">
                                        {isRtl
                                            ? 'على السيرفرات المشتركة يجب تفعيل وضع (خاص بالمشغل فقط) لمنع التسجيل العام أو رفع أكواد غرباء غير موثوقة.'
                                            : 'Lock public registration on shared servers so only the authenticated operator can create projects.'}
                                    </p>
                                    <div className="flex gap-2 pt-2">
                                        <button
                                            id="btn-regmode-operator"
                                            type="button"
                                            onClick={() => saveSecurityPolicy('operator_only')}
                                            className={`px-4 py-2 rounded-lg font-semibold cursor-pointer ${
                                                regMode === 'operator_only'
                                                    ? 'bg-amber-800 text-white'
                                                    : 'border border-slate-300 bg-white text-slate-700'
                                            }`}
                                        >
                                            {isRtl ? 'خاص بالمشغل فقط (موصى به للسيرفر المشترك)' : 'Operator-Only (Locked)'}
                                        </button>
                                        <button
                                            id="btn-regmode-public"
                                            type="button"
                                            onClick={() => saveSecurityPolicy('public')}
                                            className={`px-4 py-2 rounded-lg font-semibold cursor-pointer ${
                                                regMode === 'public'
                                                    ? 'bg-teal-700 text-white'
                                                    : 'border border-slate-300 bg-white text-slate-700'
                                            }`}
                                        >
                                            {isRtl ? 'تسجيل مفتوح (بيئة تطوير)' : 'Public Registration (Dev)'}
                                        </button>
                                    </div>
                                </div>
                            </div>

                            {/* Server Capacity, Concurrent Build Limiter & Safe Cache Prune */}
                            <div className="dp-surface rounded-xl p-6 space-y-4">
                                <h2 className="text-base font-bold text-slate-900 flex items-center gap-2">
                                    <ServerIcon className="w-4 h-4 text-teal-700" />
                                    <span>{isRtl ? 'السيرفرات وحدود البناء المتزامن وتنظيف الملفات المؤقتة' : 'Servers, Concurrent Build Scheduler & Safe Cache Cleanup'}</span>
                                </h2>
                                {data.servers.map((srv) => (
                                    <div key={srv.id} className="p-4 rounded-lg border border-slate-200 text-xs flex flex-wrap items-center justify-between gap-4">
                                        <div className="space-y-1">
                                            <div className="font-bold text-slate-900">
                                                {srv.name} <span className="font-mono text-slate-500">[{srv.role}]</span>
                                            </div>
                                            <div className="text-slate-600">
                                                MemAvailable: <strong>{srv.mem_available_mb} MiB</strong> (Floor: {srv.min_mem_available_mb} MiB) ·
                                                DiskFree: <strong>{srv.disk_free_gb} GB</strong> (Floor: {srv.min_disk_free_gb} GB) ·
                                                Active Builds: <strong>{srv.active_builds}/{srv.max_concurrent_builds}</strong>
                                            </div>
                                        </div>
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className={`px-2.5 py-1 rounded font-semibold ${srv.admission.allowed ? 'bg-emerald-100 text-emerald-800' : 'bg-red-100 text-red-800'}`}>
                                                {srv.admission.allowed ? 'Admission Open' : 'Admission Paused'}
                                            </span>
                                            <button
                                                type="button"
                                                onClick={() => pruneServerBuildCache(srv.id)}
                                                className="px-3 py-1.5 rounded border border-teal-700 text-teal-800 hover:bg-teal-50 font-medium cursor-pointer"
                                            >
                                                {isRtl ? 'تنظيف صور البناء المؤقتة بأمان' : 'Safe Prune Build Cache'}
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => toggleServerBuilds(srv)}
                                                className="px-3 py-1.5 rounded border border-slate-300 hover:bg-slate-50 font-medium cursor-pointer"
                                            >
                                                {srv.accepting_builds ? (isRtl ? 'إيقاف القبول' : 'Pause Builds') : isRtl ? 'استئناف القبول' : 'Resume Builds'}
                                            </button>
                                        </div>
                                    </div>
                                ))}
                            </div>

                            {/* Tenants & Projects Management */}
                            <div className="grid md:grid-cols-2 gap-6">
                                <div className="dp-surface rounded-xl p-6">
                                    <h2 className="text-base font-bold text-slate-900 mb-3">{isRtl ? 'مساحات العملاء' : 'Workspaces'}</h2>
                                    <div className="space-y-2 text-xs">
                                        {data.tenants.map((ten) => (
                                            <div key={ten.id} className="p-3 rounded-lg border border-slate-200 flex items-center justify-between">
                                                <div>
                                                    <strong>{ten.name}</strong> ({ten.projects_count} projects) — <span className="font-mono">{ten.status}</span>
                                                </div>
                                                <button
                                                    type="button"
                                                    onClick={() => toggleTenantSuspension(ten.id, ten.status !== 'suspended')}
                                                    className="px-2.5 py-1 rounded border border-amber-300 text-amber-900 cursor-pointer"
                                                >
                                                    {ten.status === 'suspended' ? 'Unsuspend' : 'Suspend'}
                                                </button>
                                            </div>
                                        ))}
                                    </div>
                                </div>

                                <div className="dp-surface rounded-xl p-6">
                                    <h2 className="text-base font-bold text-slate-900 mb-3">{isRtl ? 'المشاريع وإيقاف الطوارئ' : 'Projects & Emergency Stop'}</h2>
                                    <div className="space-y-2 text-xs">
                                        {data.projects.map((prj) => (
                                            <div key={prj.id} className="p-3 rounded-lg border border-slate-200 flex items-center justify-between">
                                                <div>
                                                    <strong>{prj.name}</strong> — <span className="font-mono">{prj.subdomain}</span>
                                                </div>
                                                <button
                                                    type="button"
                                                    onClick={() => stopProjectDeployments(prj.id)}
                                                    className="px-2.5 py-1 rounded border border-red-300 text-red-700 cursor-pointer"
                                                >
                                                    Stop Deploy
                                                </button>
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            </div>

                            {/* Redacted Audit Logs */}
                            <div className="dp-surface rounded-xl p-6">
                                <h2 className="text-base font-bold text-slate-900 mb-3">{isRtl ? 'سجل التدقيق الأمني المنقح' : 'Redacted Security Audit Trail'}</h2>
                                <div className="overflow-x-auto max-h-72 overflow-y-auto">
                                    <table className="w-full text-xs">
                                        <thead>
                                            <tr className="border-b border-slate-200 text-slate-500">
                                                <th className="py-2 text-start">Action</th>
                                                <th className="py-2 text-start">Actor</th>
                                                <th className="py-2 text-start">Target</th>
                                                <th className="py-2 text-start">Time</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {data.audit_logs.map((log) => (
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
                        </>
                    )
                )}
            </div>
        </AppLayout>
    );
}
