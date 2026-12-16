import React, { useState } from 'react';
import { Head, router, usePage } from '@inertiajs/react';
import { AppLayout } from '../Layouts/AppLayout';
import { Plan, SharedPageProps } from '../types/deploypilot';
import { createApiClient, extractApiError } from '../lib/apiClient';
import { Bot, FileArchive, AlertCircle } from 'lucide-react';

interface Props {
    plans: Plan[];
    frameworks: Record<string, { label: string; runtimes: string[]; requires_dynamic: boolean }>;
}

export default function ProjectCreate({ frameworks }: Props) {
    const { props } = usePage<SharedPageProps>();
    const isRtl = (props.locale || 'ar') === 'ar';
    const api = createApiClient(props.auth?.api_token);
    const activePlan = props.auth?.subscription?.plan;

    const [name, setName] = useState('');
    const [subdomainPrefix, setSubdomainPrefix] = useState('');
    const [framework, setFramework] = useState('auto');
    const [deployMethod, setDeployMethod] = useState<'agent' | 'zip'>('agent');
    const [confirmCost, setConfirmCost] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!confirmCost) {
            setError(isRtl ? 'يرجى تأكيد حدود الباقة والتكلفة التجريبية للمتابعة.' : 'Please confirm the plan quota and sandbox terms.');
            return;
        }

        setSubmitting(true);
        setError(null);
        try {
            const resp = await api.post('/projects', {
                name,
                subdomain_prefix: subdomainPrefix || undefined,
                framework: framework === 'auto' ? null : framework,
                deploy_method: deployMethod,
            });
            const createdId = resp.data.data.id;
            router.visit(`/projects/${createdId}?tab=${deployMethod}`);
        } catch (err) {
            setError(extractApiError(err));
            setSubmitting(false);
        }
    };

    const previewSlug = (subdomainPrefix || name || 'my-app')
        .toLowerCase()
        .replace(/[^a-z0-9-]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 32) || 'my-app';

    return (
        <AppLayout>
            <Head title={isRtl ? 'معالج إنشاء مشروع جديد — DeployPilot' : 'Create Project Wizard — DeployPilot'} />

            <div className="max-w-3xl mx-auto px-4 sm:px-6 py-10">
                <div className="dp-surface rounded-xl p-6 sm:p-8">
                    <h1 className="text-2xl font-bold text-slate-900">
                        {isRtl ? 'إنشاء مشروع جديد' : 'Create a New Project'}
                    </h1>
                    <p className="text-xs text-slate-600 mt-1 mb-6">
                        {isRtl
                            ? 'حدد اسم المشروع وطريقة النشر (وكيل الذكاء الاصطناعي أو رفع ZIP). يمكنك إجراء التحليل التجريبي قبل أي تشغيل مدفوع.'
                            : 'Choose project name, stack detection, and deployment path (AI Agent or ZIP Upload).'}
                    </p>

                    {error && (
                        <div role="alert" className="mb-5 rounded-lg bg-red-50 border border-red-200 p-3 text-xs text-red-900 flex items-center gap-2">
                            <AlertCircle className="w-4 h-4 shrink-0" />
                            <span>{error}</span>
                        </div>
                    )}

                    <form onSubmit={handleSubmit} className="space-y-6">
                        <div className="grid sm:grid-cols-2 gap-4">
                            <div>
                                <label htmlFor="wizard-project-name" className="block text-xs font-semibold text-slate-700 mb-1">
                                    {isRtl ? 'اسم المشروع' : 'Project Name'}
                                </label>
                                <input
                                    id="wizard-project-name"
                                    type="text"
                                    required
                                    minLength={2}
                                    maxLength={100}
                                    placeholder={isRtl ? 'مثال: متجر الذكاء الاصطناعي' : 'e.g. AI Invoice Portal'}
                                    value={name}
                                    onChange={(e) => setName(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm dp-focus-ring"
                                />
                            </div>
                            <div>
                                <label htmlFor="wizard-subdomain" className="block text-xs font-semibold text-slate-700 mb-1">
                                    {isRtl ? 'بادئة العنوان الفرعي (اختياري)' : 'Subdomain Prefix (Optional)'}
                                </label>
                                <input
                                    id="wizard-subdomain"
                                    type="text"
                                    dir="ltr"
                                    maxLength={40}
                                    placeholder="ai-portal"
                                    value={subdomainPrefix}
                                    onChange={(e) => setSubdomainPrefix(e.target.value.replace(/[^a-zA-Z0-9-]/g, ''))}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono dp-focus-ring"
                                />
                                <p dir="ltr" className="text-[11px] font-mono text-teal-700 mt-1">
                                    https://{previewSlug}-xxxxx.{props.platform?.apps_domain}
                                </p>
                            </div>
                        </div>

                        {/* Deployment Method Selection */}
                        <div>
                            <span className="block text-xs font-semibold text-slate-700 mb-2">
                                {isRtl ? 'اختر مسار النشر المبدئي (يمكنك استخدام كليهما لاحقًا)' : 'Select Initial Deployment Path (Both remain available)'}
                            </span>
                            <div className="grid sm:grid-cols-2 gap-3">
                                <button
                                    id="wizard-method-agent"
                                    type="button"
                                    onClick={() => setDeployMethod('agent')}
                                    className={`p-4 rounded-xl border text-start cursor-pointer transition-all ${
                                        deployMethod === 'agent'
                                            ? 'border-teal-600 bg-teal-50/60 ring-1 ring-teal-600'
                                            : 'border-slate-200 bg-white hover:bg-slate-50'
                                    }`}
                                >
                                    <div className="flex items-center gap-2 font-bold text-sm text-slate-900">
                                        <Bot className="w-4 h-4 text-teal-700" />
                                        <span>Agent Deploy</span>
                                    </div>
                                    <p className="text-xs text-slate-600 mt-1">
                                        {isRtl
                                            ? 'توليد تلقينة ديناميكية لوكيلك البرمجي مع اقتران آمن لمرة واحدة.'
                                            : 'Generate dynamic prompt for your AI coding agent with one-time pairing.'}
                                    </p>
                                </button>

                                <button
                                    id="wizard-method-zip"
                                    type="button"
                                    onClick={() => setDeployMethod('zip')}
                                    className={`p-4 rounded-xl border text-start cursor-pointer transition-all ${
                                        deployMethod === 'zip'
                                            ? 'border-teal-600 bg-teal-50/60 ring-1 ring-teal-600'
                                            : 'border-slate-200 bg-white hover:bg-slate-50'
                                    }`}
                                >
                                    <div className="flex items-center gap-2 font-bold text-sm text-slate-900">
                                        <FileArchive className="w-4 h-4 text-teal-700" />
                                        <span>ZIP Deploy</span>
                                    </div>
                                    <p className="text-xs text-slate-600 mt-1">
                                        {isRtl
                                            ? 'رفع ملف ZIP مباشرة عبر المتصفح مع فحص الحجر الأمني واكتشاف الإطار.'
                                            : 'Upload clean project ZIP directly with quarantine scan & auto-detector.'}
                                    </p>
                                </button>
                            </div>
                        </div>

                        {/* Framework Selection */}
                        <div>
                            <label htmlFor="wizard-framework" className="block text-xs font-semibold text-slate-700 mb-1">
                                {isRtl ? 'التقنية / الإطار' : 'Framework Detection'}
                            </label>
                            <select
                                id="wizard-framework"
                                value={framework}
                                onChange={(e) => setFramework(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white dp-focus-ring"
                            >
                                <option value="auto">
                                    {isRtl ? 'كشف تلقائي حتمي من ملفات المشروع أو deploypilot.json (موصى به)' : 'Deterministic Auto-Detect from Project / deploypilot.json (Recommended)'}
                                </option>
                                {Object.entries(frameworks).map(([key, spec]) => (
                                    <option key={key} value={key}>
                                        {spec.label} ({spec.runtimes[0]})
                                    </option>
                                ))}
                            </select>
                        </div>

                        {/* Plan Quota & Cost Confirmation */}
                        <div className="rounded-lg bg-slate-50 border border-slate-200 p-4 space-y-2 text-xs">
                            <div className="flex items-center justify-between">
                                <span className="font-semibold text-slate-800">
                                    {isRtl ? 'ملخص الباقة الحالية (Sandbox):' : 'Current Workspace Plan Summary (Sandbox):'}
                                </span>
                                <span className="font-bold text-teal-800">
                                    {activePlan ? `${isRtl ? activePlan.name_ar : activePlan.name_en} (${activePlan.price_monthly_sar} ${activePlan.currency})` : 'Starter'}
                                </span>
                            </div>
                            <label htmlFor="wizard-confirm-cost" className="flex items-start gap-2 cursor-pointer pt-1 text-slate-700">
                                <input
                                    id="wizard-confirm-cost"
                                    type="checkbox"
                                    checked={confirmCost}
                                    onChange={(e) => setConfirmCost(e.target.checked)}
                                    className="mt-0.5 rounded border-slate-300 text-teal-700"
                                />
                                <span>
                                    {isRtl
                                        ? 'أوافق على إنشاء المشروع ضمن حدود الموارد المحددة للباقة، وأتفهم أن الفوترة الحالية في وضع Sandbox التجريبي.'
                                        : 'I confirm creating this project within plan resource limits and understand billing is in local Sandbox mode.'}
                                </span>
                            </label>
                        </div>

                        <div className="flex items-center justify-end gap-3">
                            <button
                                id="wizard-submit-btn"
                                type="submit"
                                disabled={submitting}
                                className="px-6 py-2.5 rounded-lg text-sm font-semibold dp-btn-primary disabled:opacity-50 cursor-pointer"
                            >
                                {submitting ? '...' : isRtl ? 'إنشاء المشروع والمتابعة' : 'Create Project & Continue'}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </AppLayout>
    );
}
