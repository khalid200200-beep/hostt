import React, { useEffect, useState } from 'react';
import { Head, usePage } from '@inertiajs/react';
import { AppLayout } from '../Layouts/AppLayout';
import { SharedPageProps } from '../types/deploypilot';
import { createApiClient, extractApiError } from '../lib/apiClient';
import { Shield, Server as ServerIcon, AlertTriangle, Check } from 'lucide-react';

interface AdminOverviewData {
    tenants: Array<{ id: string; name: string; slug: string; status: string; projects_count: number }>;
    projects: Array<{ id: string; name: string; subdomain: string; status: string }>;
    servers: Array<{
        id: string;
        name: string;
        mem_available_mb: number;
        disk_free_gb: number;
        load_average: number;
        min_mem_available_mb: number;
        min_disk_free_gb: number;
        max_load_threshold: number;
        accepting_builds: boolean;
        admission: { allowed: boolean; reasons: string[] };
    }>;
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

    const loadOverview = async () => {
        setLoading(true);
        try {
            const resp = await api.get('/admin/overview');
            setData(resp.data.data);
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
                accepting_builds: !srv.accepting_builds,
            });
            setNotice(isRtl ? 'تم تحديث حالة قبول أعمال البناء للسيرفر.' : 'Updated server build admission toggle.');
            await loadOverview();
        } catch (err) {
            setError(extractApiError(err));
        }
    };

    return (
        <AppLayout>
            <Head title={isRtl ? 'لوحة إدارة المنصة — DeployPilot' : 'Platform Admin Console — DeployPilot'} />

            <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">
                <div className="flex items-center justify-between">
                    <div>
                        <h1 className="text-2xl font-bold text-slate-900 flex items-center gap-2">
                            <Shield className="w-6 h-6 text-teal-700" />
                            <span>{isRtl ? 'لوحة تحكم مدير المنصة (بدون عرض قيم الأسرار)' : 'Platform Administrator Console (Zero Secret Exposure)'}</span>
                        </h1>
                        <p className="text-xs text-slate-500 mt-1">
                            {isRtl
                                ? 'مراقبة موارد السيرفر، طابور النشر، العملاء، وسجل التدقيق المنقح.'
                                : 'Monitor server resource guardrails, deployment queue, tenants, and redacted audit logs.'}
                        </p>
                    </div>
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
                            {/* Server Capacity & Admission Guardrails */}
                            <div className="dp-surface rounded-xl p-6 space-y-4">
                                <h2 className="text-base font-bold text-slate-900 flex items-center gap-2">
                                    <ServerIcon className="w-4 h-4 text-teal-700" />
                                    <span>{isRtl ? 'موارد السيرفر وحواجز حماية قبول البناء' : 'Server Resource Guardrails'}</span>
                                </h2>
                                {data.servers.map((srv) => (
                                    <div key={srv.id} className="p-4 rounded-lg border border-slate-200 text-xs flex flex-wrap items-center justify-between gap-4">
                                        <div className="space-y-1">
                                            <div className="font-bold text-slate-900">{srv.name}</div>
                                            <div className="text-slate-600">
                                                MemAvailable: <strong>{srv.mem_available_mb} MiB</strong> (Floor: {srv.min_mem_available_mb} MiB) ·
                                                DiskFree: <strong>{srv.disk_free_gb} GB</strong> (Floor: {srv.min_disk_free_gb} GB) · Load:{' '}
                                                <strong>{srv.load_average}</strong>
                                            </div>
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <span
                                                className={`px-2.5 py-1 rounded font-semibold ${
                                                    srv.admission.allowed ? 'bg-emerald-100 text-emerald-800' : 'bg-red-100 text-red-800'
                                                }`}
                                            >
                                                {srv.admission.allowed
                                                    ? isRtl
                                                        ? 'يقبل البناء'
                                                        : 'Admission Open'
                                                    : isRtl
                                                      ? 'متوقف لحماية الموارد'
                                                      : 'Admission Paused'}
                                            </span>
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
                                    <h2 className="text-base font-bold text-slate-900 mb-3">
                                        {isRtl ? 'مساحات العملاء (Tenants)' : 'Customer Workspaces'}
                                    </h2>
                                    <div className="space-y-2 text-xs">
                                        {data.tenants.map((ten) => (
                                            <div key={ten.id} className="p-3 rounded-lg border border-slate-200 flex items-center justify-between">
                                                <div>
                                                    <strong>{ten.name}</strong> ({ten.projects_count} projects) —{' '}
                                                    <span className="font-mono">{ten.status}</span>
                                                </div>
                                                <button
                                                    type="button"
                                                    onClick={() => toggleTenantSuspension(ten.id, ten.status !== 'suspended')}
                                                    className="px-2.5 py-1 rounded border border-amber-300 text-amber-900 hover:bg-amber-50 cursor-pointer"
                                                >
                                                    {ten.status === 'suspended' ? (isRtl ? 'رفع التعليق' : 'Unsuspend') : isRtl ? 'تعليق' : 'Suspend'}
                                                </button>
                                            </div>
                                        ))}
                                    </div>
                                </div>

                                <div className="dp-surface rounded-xl p-6">
                                    <h2 className="text-base font-bold text-slate-900 mb-3">
                                        {isRtl ? 'المشاريع وطابور النشر' : 'Projects & Emergency Stop'}
                                    </h2>
                                    <div className="space-y-2 text-xs">
                                        {data.projects.map((prj) => (
                                            <div key={prj.id} className="p-3 rounded-lg border border-slate-200 flex items-center justify-between">
                                                <div>
                                                    <strong>{prj.name}</strong> — <span className="font-mono">{prj.subdomain}</span>
                                                </div>
                                                <button
                                                    type="button"
                                                    onClick={() => stopProjectDeployments(prj.id)}
                                                    className="px-2.5 py-1 rounded border border-red-300 text-red-700 hover:bg-red-50 cursor-pointer"
                                                >
                                                    {isRtl ? 'إيقاف النشر' : 'Stop Deploy'}
                                                </button>
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            </div>

                            {/* Redacted Audit Logs */}
                            <div className="dp-surface rounded-xl p-6">
                                <h2 className="text-base font-bold text-slate-900 mb-3">
                                    {isRtl ? 'سجل التدقيق الأمني (منقح من الأسرار)' : 'Redacted Security Audit Trail'}
                                </h2>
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
