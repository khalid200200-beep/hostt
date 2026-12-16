import React, { useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { AppLayout } from '../Layouts/AppLayout';
import { Invoice, Plan, Project, SharedPageProps } from '../types/deploypilot';
import { translations } from '../i18n/translations';
import { createApiClient, extractApiError } from '../lib/apiClient';
import { Plus, ExternalLink, Cpu, HardDrive, CheckCircle2, AlertTriangle } from 'lucide-react';

interface Props {
    projects: Project[];
    plans: Plan[];
    invoices: Invoice[];
}

export default function Dashboard({ projects, plans, invoices }: Props) {
    const { props } = usePage<SharedPageProps>();
    const locale = props.locale || 'ar';
    const isRtl = locale === 'ar';
    const t = translations[locale];
    const subscription = props.auth?.subscription;
    const api = createApiClient(props.auth?.api_token);

    const [busyBilling, setBusyBilling] = useState(false);
    const [errorMsg, setErrorMsg] = useState<string | null>(null);

    const activateSandboxSubscription = async () => {
        setBusyBilling(true);
        setErrorMsg(null);
        try {
            const planCode = subscription?.plan?.code || plans[1]?.code || 'starter';
            const checkout = await api.post('/billing/checkout', { plan_code: planCode });
            const invoiceId = checkout.data.data.invoice.id;
            await api.post(`/billing/invoices/${invoiceId}/simulate-sandbox-webhook`);
            router.reload();
        } catch (err) {
            setErrorMsg(extractApiError(err));
        } finally {
            setBusyBilling(false);
        }
    };

    return (
        <AppLayout>
            <Head title={isRtl ? 'مشاريعي — DeployPilot' : 'Workspace Dashboard — DeployPilot'} />

            <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">
                {/* Workspace & Subscription Status Header */}
                <div className="dp-surface rounded-xl p-6 flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-bold text-slate-900">
                            {props.auth?.tenant?.name || (isRtl ? 'مساحة العمل' : 'Workspace')}
                        </h1>
                        <div className="mt-1 flex flex-wrap items-center gap-2 text-xs text-slate-600">
                            <span>
                                {isRtl ? 'الباقة:' : 'Plan:'}{' '}
                                <strong>{isRtl ? subscription?.plan?.name_ar : subscription?.plan?.name_en}</strong>
                            </span>
                            <span>•</span>
                            <span
                                className={`px-2 py-0.5 rounded font-semibold ${
                                    subscription?.status === 'active'
                                        ? 'bg-emerald-100 text-emerald-800'
                                        : 'bg-amber-100 text-amber-900'
                                }`}
                            >
                                {subscription?.status === 'active'
                                    ? isRtl
                                        ? 'اشتراك نشط (Sandbox)'
                                        : 'Active Subscription (Sandbox)'
                                    : isRtl
                                      ? 'وضع التحليل التجريبي (يتطلب تفعيل Sandbox قبل التشغيل الحي)'
                                      : 'Trial Analysis Mode (Activate Sandbox before live runtime)'}
                            </span>
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center gap-2.5">
                        {subscription?.status !== 'active' && (
                            <button
                                id="btn-activate-sandbox-plan"
                                type="button"
                                disabled={busyBilling}
                                onClick={activateSandboxSubscription}
                                className="px-4 py-2 rounded-lg text-xs font-semibold bg-amber-700 hover:bg-amber-800 text-white cursor-pointer disabled:opacity-50"
                            >
                                {busyBilling
                                    ? '...'
                                    : isRtl
                                      ? 'تفعيل الاشتراك التجريبي (Signed Sandbox Webhook)'
                                      : 'Activate Sandbox Plan (Signed Webhook)'}
                            </button>
                        )}
                        <Link
                            id="btn-dashboard-new-project"
                            href="/projects/create"
                            className="px-4 py-2 rounded-lg text-xs font-semibold dp-btn-primary flex items-center gap-1.5"
                        >
                            <Plus className="w-4 h-4" />
                            {t.navNewProject}
                        </Link>
                    </div>
                </div>

                {errorMsg && (
                    <div role="alert" className="rounded-lg bg-red-50 border border-red-200 p-3 text-xs text-red-900 flex items-center gap-2">
                        <AlertTriangle className="w-4 h-4 shrink-0" />
                        <span>{errorMsg}</span>
                    </div>
                )}

                {/* Projects Grid or Honest Empty State */}
                {projects.length === 0 ? (
                    <div className="dp-surface rounded-xl p-12 text-center">
                        <h2 className="text-base font-bold text-slate-900 mb-2">
                            {isRtl ? 'لا توجد مشاريع بعد' : 'No Projects Yet'}
                        </h2>
                        <p className="text-xs text-slate-500 max-w-md mx-auto mb-6">{t.emptyProjects}</p>
                        <Link
                            id="btn-empty-create-project"
                            href="/projects/create"
                            className="inline-flex items-center gap-1.5 px-5 py-2.5 rounded-lg text-xs font-semibold dp-btn-primary"
                        >
                            <Plus className="w-4 h-4" />
                            {t.navNewProject}
                        </Link>
                    </div>
                ) : (
                    <div className="grid md:grid-cols-2 lg:grid-cols-3 gap-5">
                        {projects.map((proj) => (
                            <Link
                                key={proj.id}
                                id={`project-card-${proj.id}`}
                                href={`/projects/${proj.id}`}
                                className="dp-surface rounded-xl p-5 hover:border-teal-500 transition-colors flex flex-col justify-between"
                            >
                                <div>
                                    <div className="flex items-center justify-between gap-2">
                                        <h2 className="font-bold text-base text-slate-900 truncate">{proj.name}</h2>
                                        <span
                                            className={`px-2 py-0.5 rounded text-[11px] font-semibold ${
                                                proj.status === 'active'
                                                    ? 'bg-emerald-100 text-emerald-800'
                                                    : proj.status === 'suspended'
                                                      ? 'bg-red-100 text-red-800'
                                                      : 'bg-slate-100 text-slate-700'
                                            }`}
                                        >
                                            {proj.status.toUpperCase()}
                                        </span>
                                    </div>
                                    <div className="mt-1.5 font-mono text-xs text-teal-700 flex items-center gap-1 truncate">
                                        <ExternalLink className="w-3 h-3 shrink-0" />
                                        <span className="truncate">https://{proj.subdomain}</span>
                                    </div>
                                    <div className="mt-3 flex flex-wrap gap-2 text-[11px] text-slate-600">
                                        <span className="px-2 py-0.5 rounded bg-slate-100">
                                            {proj.framework || (isRtl ? 'كشف تلقائي' : 'Auto-detect')}
                                        </span>
                                        <span className="px-2 py-0.5 rounded bg-slate-100">
                                            {proj.deploy_method === 'agent' ? 'Agent Deploy' : 'ZIP Deploy'}
                                        </span>
                                    </div>
                                </div>

                                <div className="mt-4 pt-3 border-t border-slate-100 flex items-center justify-between text-xs text-slate-500">
                                    <div className="flex items-center gap-3">
                                        <span className="flex items-center gap-1">
                                            <Cpu className="w-3.5 h-3.5" />
                                            {proj.ram_limit_mb} MiB
                                        </span>
                                        <span className="flex items-center gap-1">
                                            <HardDrive className="w-3.5 h-3.5" />
                                            {Math.round(proj.storage_limit_mb / 1024)} GB
                                        </span>
                                    </div>
                                    {proj.current_release ? (
                                        <span className="text-emerald-700 font-medium flex items-center gap-1">
                                            <CheckCircle2 className="w-3.5 h-3.5" />
                                            v{proj.current_release.version_number}
                                        </span>
                                    ) : (
                                        <span>{isRtl ? 'لم يُنشر بعد' : 'Not deployed'}</span>
                                    )}
                                </div>
                            </Link>
                        ))}
                    </div>
                )}

                {/* Recent Sandbox Invoices */}
                {invoices.length > 0 && (
                    <div className="dp-surface rounded-xl p-5">
                        <h3 className="text-sm font-bold text-slate-900 mb-3">
                            {isRtl ? 'سجل فواتير Sandbox' : 'Sandbox Invoices Log'}
                        </h3>
                        <div className="overflow-x-auto">
                            <table className="w-full text-xs text-start">
                                <thead>
                                    <tr className="border-b border-slate-200 text-slate-500">
                                        <th className="py-2 text-start">{isRtl ? 'رقم الفاتورة' : 'Number'}</th>
                                        <th className="py-2 text-start">{isRtl ? 'المبلغ' : 'Amount'}</th>
                                        <th className="py-2 text-start">{isRtl ? 'الحالة' : 'Status'}</th>
                                        <th className="py-2 text-start">{isRtl ? 'النوع' : 'Mode'}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {invoices.map((inv) => (
                                        <tr key={inv.id} className="border-b border-slate-100">
                                            <td className="py-2 font-mono">{inv.number}</td>
                                            <td className="py-2">{inv.amount_sar} {inv.currency}</td>
                                            <td className="py-2 font-semibold">{inv.status}</td>
                                            <td className="py-2 text-amber-800">{inv.is_sandbox ? 'SANDBOX' : 'LIVE'}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
