import React from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { AppLayout } from '../../Layouts/AppLayout';
import { SharedPageProps } from '../../types/deploypilot';

export default function ForgotPassword() {
    const { props } = usePage<SharedPageProps>();
    const isRtl = (props.locale || 'ar') === 'ar';
    const { data, setData, post, processing } = useForm({ email: '' });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        post('/forgot-password');
    };

    return (
        <AppLayout>
            <Head title={isRtl ? 'استعادة الحساب — DeployPilot' : 'Account Recovery — DeployPilot'} />
            <div className="max-w-md mx-auto px-4 py-14">
                <div className="dp-surface rounded-xl p-6 sm:p-8">
                    <h1 className="text-xl font-bold text-slate-900 mb-2">{isRtl ? 'استعادة الحساب' : 'Reset Password'}</h1>
                    <p className="text-xs text-slate-600 mb-5">
                        {isRtl
                            ? 'أدخل بريدك الإلكتروني لإرسال رابط استعادة كلمة المرور (يسجل محليًا في بيئة التطوير).'
                            : 'Enter your email address to issue a password recovery token (logged to local mail log in dev).'}
                    </p>
                    <form onSubmit={submit} className="space-y-4">
                        <div>
                            <label htmlFor="forgot-email" className="block text-xs font-medium text-slate-700 mb-1">
                                {isRtl ? 'البريد الإلكتروني' : 'Email'}
                            </label>
                            <input
                                id="forgot-email"
                                type="email"
                                required
                                value={data.email}
                                onChange={(e) => setData('email', e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm dp-focus-ring"
                            />
                        </div>
                        <button
                            id="btn-forgot-submit"
                            type="submit"
                            disabled={processing}
                            className="w-full py-2.5 rounded-lg text-sm font-semibold dp-btn-primary cursor-pointer"
                        >
                            {isRtl ? 'إرسال رابط الاستعادة' : 'Send Recovery Link'}
                        </button>
                    </form>
                    <div className="mt-4 text-center">
                        <Link href="/login" className="text-xs text-teal-700 hover:underline">
                            {isRtl ? 'العودة لتسجيل الدخول' : 'Back to Sign In'}
                        </Link>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
