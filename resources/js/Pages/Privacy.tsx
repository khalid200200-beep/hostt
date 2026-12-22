import React from 'react';
import { Head, usePage } from '@inertiajs/react';
import { AppLayout } from '../Layouts/AppLayout';
import { SharedPageProps } from '../types/deploypilot';

export default function Privacy() {
    const { props } = usePage<SharedPageProps>();
    const isRtl = (props.locale || 'ar') === 'ar';

    return (
        <AppLayout>
            <Head title={isRtl ? 'سياسة الخصوصية — DeployPilot' : 'Privacy Policy — DeployPilot'} />
            <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-12">
                <div className="dp-surface rounded-2xl p-8 space-y-6 text-sm text-slate-700 leading-relaxed">
                    <h1 className="text-2xl font-bold text-slate-900">
                        {isRtl ? 'سياسة الخصوصية وحماية البيانات' : 'Privacy & Data Protection Policy'}
                    </h1>
                    <section className="space-y-2">
                        <h2 className="text-base font-bold text-slate-900">{isRtl ? '1. البيانات التي نجمعها' : '1. Data We Collect'}</h2>
                        <p>
                            {isRtl
                                ? 'نجمع فقط البيانات اللازمة لتشغيل حسابك ومشاريعك: الاسم، البريد الإلكتروني، سجلات النشر المنقحة من الأسرار، وبيانات الفواتير دون تخزين أرقام البطاقات البنكية.'
                                : 'We collect only data needed to operate your account and deployments: name, email, secret-redacted deployment logs, and billing records without storing raw payment card numbers.'}
                        </p>
                    </section>
                    <section className="space-y-2">
                        <h2 className="text-base font-bold text-slate-900">{isRtl ? '2. تشفير الأسرار والنسخ الاحتياطية' : '2. Secret & Backup Encryption'}</h2>
                        <p>
                            {isRtl
                                ? 'تُشفّر متغيرات البيئة والنسخ الاحتياطية باستخدام AES-256 ولا تُعرض قيم الأسرار في السجلات أو لوحة الإدارة أو تلقينات الذكاء الاصطناعي.'
                                : 'Environment variables and backups are encrypted with AES-256, and secret values are never exposed in logs, admin views, or AI prompts.'}
                        </p>
                    </section>
                    <section className="space-y-2">
                        <h2 className="text-base font-bold text-slate-900">{isRtl ? '3. حقوق المستخدم' : '3. Your Rights'}</h2>
                        <p>
                            {isRtl
                                ? 'يحق لك في أي وقت حذف مشاريعك وتنظيف مواردها بالكامل أو طلب حذف حسابك وبياناتك الشخصية.'
                                : 'You may delete your projects and tear down all associated resources at any time, or request deletion of your account and personal data.'}
                        </p>
                    </section>
                </div>
            </div>
        </AppLayout>
    );
}
