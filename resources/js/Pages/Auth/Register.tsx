import React from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { AppLayout } from '../../Layouts/AppLayout';
import { Plan, SharedPageProps } from '../../types/deploypilot';

interface Props {
    plans: Plan[];
}

export default function Register({ plans }: Props) {
    const { props } = usePage<SharedPageProps>();
    const isRtl = (props.locale || 'ar') === 'ar';
    const params = typeof window !== 'undefined' ? new URLSearchParams(window.location.search) : null;

    const { data, setData, post, processing, errors } = useForm({
        name: '',
        email: '',
        workspace_name: '',
        plan_code: params?.get('plan') || 'starter',
        password: '',
        password_confirmation: '',
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        post('/register');
    };

    return (
        <AppLayout>
            <Head title={isRtl ? 'إنشاء حساب — DeployPilot' : 'Create Account — DeployPilot'} />
            <div className="max-w-lg mx-auto px-4 py-12">
                <div className="dp-surface rounded-xl p-6 sm:p-8">
                    <h1 className="text-xl font-bold text-slate-900 mb-1">{isRtl ? 'إنشاء حساب ومساحة عمل' : 'Create Workspace Account'}</h1>
                    <p className="text-xs text-slate-500 mb-6">
                        {isRtl
                            ? 'يبدأ الحساب بوضع التحليل التجريبي المجاني قبل تفعيل الاشتراك في بيئة Sandbox.'
                            : 'Starts with free trial analysis before sandbox subscription activation.'}
                    </p>

                    <form onSubmit={submit} className="space-y-4">
                        <div>
                            <label htmlFor="reg-name" className="block text-xs font-medium text-slate-700 mb-1">
                                {isRtl ? 'الاسم الكامل' : 'Full Name'}
                            </label>
                            <input
                                id="reg-name"
                                type="text"
                                required
                                value={data.name}
                                onChange={(e) => setData('name', e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm dp-focus-ring"
                            />
                            {errors.name && <p className="text-xs text-red-600 mt-1">{errors.name}</p>}
                        </div>

                        <div>
                            <label htmlFor="reg-email" className="block text-xs font-medium text-slate-700 mb-1">
                                {isRtl ? 'البريد الإلكتروني' : 'Email Address'}
                            </label>
                            <input
                                id="reg-email"
                                type="email"
                                required
                                value={data.email}
                                onChange={(e) => setData('email', e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm dp-focus-ring"
                            />
                            {errors.email && <p className="text-xs text-red-600 mt-1">{errors.email}</p>}
                        </div>

                        <div>
                            <label htmlFor="reg-plan" className="block text-xs font-medium text-slate-700 mb-1">
                                {isRtl ? 'الباقة المبدئية (اختبار سوق / Sandbox)' : 'Initial Plan (Market-Test Sandbox)'}
                            </label>
                            <select
                                id="reg-plan"
                                value={data.plan_code}
                                onChange={(e) => setData('plan_code', e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white dp-focus-ring"
                            >
                                {plans.map((p) => (
                                    <option key={p.code} value={p.code}>
                                        {isRtl ? p.name_ar : p.name_en} — {p.price_monthly_sar} {p.currency}
                                    </option>
                                ))}
                            </select>
                        </div>

                        <div className="grid sm:grid-cols-2 gap-3">
                            <div>
                                <label htmlFor="reg-password" className="block text-xs font-medium text-slate-700 mb-1">
                                    {isRtl ? 'كلمة المرور (10 أحرف على الأقل)' : 'Password (min 10 chars)'}
                                </label>
                                <input
                                    id="reg-password"
                                    type="password"
                                    required
                                    minLength={10}
                                    value={data.password}
                                    onChange={(e) => setData('password', e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm dp-focus-ring"
                                />
                                {errors.password && <p className="text-xs text-red-600 mt-1">{errors.password}</p>}
                            </div>
                            <div>
                                <label htmlFor="reg-password-confirm" className="block text-xs font-medium text-slate-700 mb-1">
                                    {isRtl ? 'تأكيد كلمة المرور' : 'Confirm Password'}
                                </label>
                                <input
                                    id="reg-password-confirm"
                                    type="password"
                                    required
                                    minLength={10}
                                    value={data.password_confirmation}
                                    onChange={(e) => setData('password_confirmation', e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm dp-focus-ring"
                                />
                            </div>
                        </div>

                        <button
                            id="btn-register-submit"
                            type="submit"
                            disabled={processing}
                            className="w-full py-2.5 rounded-lg text-sm font-semibold dp-btn-primary disabled:opacity-50 cursor-pointer"
                        >
                            {processing ? '...' : isRtl ? 'إنشاء الحساب والبدء' : 'Create Account'}
                        </button>
                    </form>

                    <p className="text-xs text-slate-600 mt-5 text-center">
                        {isRtl ? 'لديك حساب بالفعل؟ ' : 'Already registered? '}
                        <Link href="/login" className="font-semibold text-teal-700 hover:underline">
                            {isRtl ? 'تسجيل الدخول' : 'Sign In'}
                        </Link>
                    </p>
                </div>
            </div>
        </AppLayout>
    );
}
