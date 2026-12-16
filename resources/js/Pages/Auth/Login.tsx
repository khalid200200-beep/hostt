import React from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { AppLayout } from '../../Layouts/AppLayout';
import { SharedPageProps } from '../../types/deploypilot';

export default function Login() {
    const { props } = usePage<SharedPageProps>();
    const isRtl = (props.locale || 'ar') === 'ar';
    const { data, setData, post, processing, errors } = useForm({
        email: '',
        password: '',
        remember: false,
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        post('/login');
    };

    return (
        <AppLayout>
            <Head title={isRtl ? 'تسجيل الدخول — DeployPilot' : 'Sign In — DeployPilot'} />
            <div className="max-w-md mx-auto px-4 py-14">
                <div className="dp-surface rounded-xl p-6 sm:p-8">
                    <h1 className="text-xl font-bold text-slate-900 mb-1">{isRtl ? 'تسجيل الدخول' : 'Sign In'}</h1>
                    <p className="text-xs text-slate-500 mb-6">
                        {isRtl ? 'ادخل إلى لوحة مشاريعك وإصداراتك' : 'Access your projects and deployments'}
                    </p>

                    <form onSubmit={submit} className="space-y-4">
                        <div>
                            <label htmlFor="login-email" className="block text-xs font-medium text-slate-700 mb-1">
                                {isRtl ? 'البريد الإلكتروني' : 'Email Address'}
                            </label>
                            <input
                                id="login-email"
                                type="email"
                                required
                                value={data.email}
                                onChange={(e) => setData('email', e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm dp-focus-ring"
                            />
                            {errors.email && <p className="text-xs text-red-600 mt-1">{errors.email}</p>}
                        </div>

                        <div>
                            <div className="flex items-center justify-between mb-1">
                                <label htmlFor="login-password" className="block text-xs font-medium text-slate-700">
                                    {isRtl ? 'كلمة المرور' : 'Password'}
                                </label>
                                <Link href="/forgot-password" className="text-xs text-teal-700 hover:underline">
                                    {isRtl ? 'نسيت كلمة المرور؟' : 'Forgot password?'}
                                </Link>
                            </div>
                            <input
                                id="login-password"
                                type="password"
                                required
                                value={data.password}
                                onChange={(e) => setData('password', e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm dp-focus-ring"
                            />
                        </div>

                        <button
                            id="btn-login-submit"
                            type="submit"
                            disabled={processing}
                            className="w-full py-2.5 rounded-lg text-sm font-semibold dp-btn-primary disabled:opacity-50 cursor-pointer"
                        >
                            {processing ? '...' : isRtl ? 'دخول' : 'Sign In'}
                        </button>
                    </form>

                    <p className="text-xs text-slate-600 mt-5 text-center">
                        {isRtl ? 'ليس لديك حساب؟ ' : "Don't have an account? "}
                        <Link href="/register" className="font-semibold text-teal-700 hover:underline">
                            {isRtl ? 'أنشئ حسابًا جديدًا' : 'Create an account'}
                        </Link>
                    </p>
                </div>
            </div>
        </AppLayout>
    );
}
