import React from 'react';
import { Head, Link, usePage } from '@inertiajs/react';
import { AppLayout } from '../Layouts/AppLayout';
import { Plan, SharedPageProps } from '../types/deploypilot';
import { translations } from '../i18n/translations';
import { Bot, FileArchive, Shield, RotateCcw, Check, HelpCircle } from 'lucide-react';

interface Props {
    plans: Plan[];
    frameworks: Record<string, { label: string; runtimes: string[]; requires_dynamic: boolean }>;
}

export default function Landing({ plans, frameworks }: Props) {
    const { props } = usePage<SharedPageProps>();
    const locale = props.locale || 'ar';
    const isRtl = locale === 'ar';
    const t = translations[locale];
    const user = props.auth?.user;

    const faqs = isRtl
        ? [
              {
                  q: 'هل يحصل الوكيل البرمجي (AI Agent) على مفاتيح دائمة أو صلاحية SSH؟',
                  a: 'لا. يولد النظام جلسة اقتران لمرة واحدة تتطلب موافقتك الصريحة في اللوحة، ثم يصدر رمزًا مؤقتًا محدودًا بمشروع واحد فقط ولا يمكنه قراءة الأسرار أو تعديل الفوترة.',
              },
              {
                  q: 'ماذا يحدث إذا فشل التحديث الجديد أثناء النشر؟',
                  a: 'يُختبر الإصدار المرشح بشكل معزول عبر فحص الصحة (Health Check) أولًا؛ وإذا فشل، يظل الإصدار السابق الحي يعمل دون أي انقطاع.',
              },
              {
                  q: 'هل استعادة الإصدار السابق (Rollback) تستعيد قاعدة البيانات تلقائيًا؟',
                  a: 'لا. استعادة الإصدار تعيد صورة التطبيق الموثقة بالـ SHA-256 Digest دون تشغيل down migrations أو حذف بيانات قاعدة البيانات.',
              },
          ]
        : [
              {
                  q: 'Does the AI Coding Agent receive permanent API keys or SSH access?',
                  a: 'Never. Pairing codes are short-lived, single-use, and require your dashboard approval before issuing a project-scoped token that cannot read secrets or touch billing.',
              },
              {
                  q: 'What happens if a new deployment fails its health check?',
                  a: 'Candidate containers start in isolation and are probed first. If build or health checks fail, your previous LIVE release remains active with zero downtime.',
              },
              {
                  q: 'Does rolling back an application release overwrite my database?',
                  a: 'No. Application rollback restores a verified image digest without running destructive down migrations or deleting database records.',
              },
          ];

    return (
        <AppLayout>
            <Head title={isRtl ? 'DeployPilot — منصة النشر الآمنة لمبرمجي الذكاء الاصطناعي' : 'DeployPilot — Secure Deployment for AI Builders'} />

            {/* Hero Section (Clean typography, zero cliché pulsing pills or gradient text) */}
            <section className="bg-white border-b border-slate-200 py-16 sm:py-20 px-4">
                <div className="max-w-5xl mx-auto">
                    <p className="text-xs font-semibold uppercase tracking-widest text-teal-700 mb-3">
                        {isRtl ? 'استضافة مدارة مساندة لمبرمجي الذكاء الاصطناعي' : 'Managed Deployment Control Plane for AI Developers'}
                    </p>
                    <h1 className="text-3xl sm:text-5xl font-bold tracking-tight text-slate-900 leading-tight max-w-4xl">
                        {t.heroTitle}
                    </h1>
                    <p className="mt-5 text-base sm:text-lg text-slate-600 max-w-3xl leading-relaxed">
                        {t.heroSubtitle}
                    </p>
                    <div className="mt-8 flex flex-wrap items-center gap-3">
                        <Link
                            id="hero-cta-start"
                            href={user ? '/dashboard' : '/register'}
                            className="px-6 py-3 rounded-lg text-sm font-semibold dp-btn-primary"
                        >
                            {user ? t.navDashboard : t.ctaStart}
                        </Link>
                        <Link
                            id="hero-cta-docs"
                            href="/docs/openapi"
                            className="px-6 py-3 rounded-lg text-sm font-semibold border border-slate-300 bg-white text-slate-800 hover:bg-slate-50"
                        >
                            {t.ctaDocs}
                        </Link>
                    </div>
                </div>
            </section>

            {/* Two Equal Deployment Paths */}
            <section className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-14">
                <div className="grid md:grid-cols-2 gap-6">
                    <div className="dp-surface rounded-xl p-6 sm:p-8">
                        <div className="w-11 h-11 rounded-lg bg-teal-50 border border-teal-200 text-teal-800 flex items-center justify-center mb-4">
                            <Bot className="w-6 h-6" />
                        </div>
                        <h2 className="text-xl font-bold text-slate-900 mb-2">{t.pathAgentTitle}</h2>
                        <p className="text-sm text-slate-600 leading-relaxed mb-4">{t.pathAgentDesc}</p>
                        <ul className="space-y-2 text-xs text-slate-700">
                            <li className="flex items-center gap-2">
                                <Check className="w-4 h-4 text-teal-700 shrink-0" />
                                <span>{isRtl ? 'اقتران لمرة واحدة بموافقة صريحة من لوحة العميل' : 'One-time pairing exchange gated by customer approval'}</span>
                            </li>
                            <li className="flex items-center gap-2">
                                <Check className="w-4 h-4 text-teal-700 shrink-0" />
                                <span>{isRtl ? 'رموز قصيرة العمر مخزنة كـ SHA-256 Hash ومقيدة بالمشروع' : 'Short-lived SHA-256 hashed tokens locked to single project'}</span>
                            </li>
                        </ul>
                    </div>

                    <div className="dp-surface rounded-xl p-6 sm:p-8">
                        <div className="w-11 h-11 rounded-lg bg-slate-100 border border-slate-200 text-slate-800 flex items-center justify-center mb-4">
                            <FileArchive className="w-6 h-6" />
                        </div>
                        <h2 className="text-xl font-bold text-slate-900 mb-2">{t.pathZipTitle}</h2>
                        <p className="text-sm text-slate-600 leading-relaxed mb-4">{t.pathZipDesc}</p>
                        <ul className="space-y-2 text-xs text-slate-700">
                            <li className="flex items-center gap-2">
                                <Shield className="w-4 h-4 text-teal-700 shrink-0" />
                                <span>{isRtl ? 'منع Zip Slip وSymlinks وZip Bombs وملفات .env المسربة' : 'Blocks Zip Slip, symlinks, zip bombs, and leaked .env files'}</span>
                            </li>
                            <li className="flex items-center gap-2">
                                <RotateCcw className="w-4 h-4 text-teal-700 shrink-0" />
                                <span>{isRtl ? 'المساران ينتجان Artifact موحدًا ويمران بنفس طابور النشر' : 'Produces identical immutable Artifact & unified deployment queue'}</span>
                            </li>
                        </ul>
                    </div>
                </div>
            </section>

            {/* Verified MVP Frameworks */}
            <section className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pb-14">
                <h2 className="text-xl font-bold text-slate-900 mb-4">{t.supportedFrameworks}</h2>
                <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4">
                    {Object.entries(frameworks).map(([key, spec]) => (
                        <div key={key} className="dp-surface rounded-lg p-4">
                            <div className="font-semibold text-sm text-slate-900">{spec.label}</div>
                            <div className="font-mono text-xs text-slate-500 mt-1">{spec.runtimes[0]}</div>
                            <span className="inline-block mt-2 text-[11px] px-2 py-0.5 rounded bg-slate-100 text-slate-700">
                                {spec.requires_dynamic ? (isRtl ? 'تطبيق ديناميكي' : 'Dynamic Runtime') : isRtl ? 'موقع ثابت / SPA' : 'Static / SPA'}
                            </span>
                        </div>
                    ))}
                </div>
            </section>

            {/* Market-Test Plans */}
            <section className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pb-14">
                <div className="mb-6">
                    <h2 className="text-xl font-bold text-slate-900">{t.plansHeading}</h2>
                    <p className="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-md px-3 py-2 mt-2 inline-block">
                        {t.plansDisclaimer}
                    </p>
                </div>
                <div className="grid sm:grid-cols-2 lg:grid-cols-4 gap-5">
                    {plans.map((plan) => (
                        <div key={plan.id} className="dp-surface rounded-xl p-6 flex flex-col justify-between">
                            <div>
                                <div className="text-sm font-bold text-slate-900">{isRtl ? plan.name_ar : plan.name_en}</div>
                                <div className="mt-3 flex items-baseline gap-1">
                                    <span className="text-3xl font-bold text-slate-900">{plan.price_monthly_sar}</span>
                                    <span className="text-xs text-slate-500">{plan.currency} / {isRtl ? 'شهريًا' : 'mo'}</span>
                                </div>
                                <ul className="mt-4 space-y-2 text-xs text-slate-600">
                                    <li>• {isRtl ? `حتى ${plan.max_projects} مشاريع` : `Up to ${plan.max_projects} project(s)`}</li>
                                    <li>• {plan.max_ram_mb} MiB RAM · {Math.round(plan.max_storage_mb / 1024)} GB Storage</li>
                                    <li>• {isRtl ? `قواعد بيانات: ${plan.max_databases}` : `Managed DBs: ${plan.max_databases}`}</li>
                                    <li>
                                        •{' '}
                                        {plan.allows_custom_domains
                                            ? isRtl
                                                ? 'ربط دومين خارجي + HTTPS'
                                                : 'Custom Domain + HTTPS'
                                            : isRtl
                                              ? 'عنوان فرعي مجاني HTTPS فقط'
                                              : 'Platform HTTPS Subdomain'}
                                    </li>
                                </ul>
                            </div>
                            <Link
                                id={`plan-select-${plan.code}`}
                                href={user ? '/projects/create' : `/register?plan=${plan.code}`}
                                className="mt-6 w-full text-center py-2 rounded-lg text-xs font-semibold border border-teal-700 text-teal-800 hover:bg-teal-50"
                            >
                                {isRtl ? 'تجربة الباقة محليًا' : 'Test Plan in Sandbox'}
                            </Link>
                        </div>
                    ))}
                </div>
            </section>

            {/* FAQ */}
            <section className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 pb-12">
                <h2 className="text-xl font-bold text-slate-900 mb-4 flex items-center gap-2">
                    <HelpCircle className="w-5 h-5 text-teal-700" />
                    {t.faqHeading}
                </h2>
                <div className="space-y-3">
                    {faqs.map((item, i) => (
                        <div key={i} className="dp-surface rounded-lg p-5">
                            <h3 className="font-semibold text-sm text-slate-900">{item.q}</h3>
                            <p className="text-xs text-slate-600 mt-1.5 leading-relaxed">{item.a}</p>
                        </div>
                    ))}
                </div>
            </section>
        </AppLayout>
    );
}
