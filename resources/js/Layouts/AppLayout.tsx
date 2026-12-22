import React, { useEffect } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { SharedPageProps } from '../types/deploypilot';
import { translations } from '../i18n/translations';
import { ShieldCheck, Globe, SlidersHorizontal, LogOut, PlusCircle, FileCode2, LayoutGrid, Lock } from 'lucide-react';

interface AppLayoutProps {
    children: React.ReactNode;
    title?: string;
}

export function AppLayout({ children }: AppLayoutProps) {
    const { props } = usePage<SharedPageProps>();
    const locale = props.locale || 'ar';
    const uiMode = props.uiMode || 'beginner';
    const t = translations[locale];
    const isRtl = locale === 'ar';
    const user = props.auth?.user;

    useEffect(() => {
        document.documentElement.lang = locale;
        document.documentElement.dir = isRtl ? 'rtl' : 'ltr';
    }, [locale, isRtl]);

    const toggleLocale = () => {
        const next = locale === 'ar' ? 'en' : 'ar';
        router.patch('/preferences', { locale: next }, { preserveScroll: true });
    };

    const toggleUiMode = () => {
        const next = uiMode === 'beginner' ? 'advanced' : 'beginner';
        router.patch('/preferences', { ui_mode: next }, { preserveScroll: true });
    };

    const handleLogout = (e: React.FormEvent) => {
        e.preventDefault();
        router.post('/logout');
    };

    const handleVerifySandboxEmail = () => {
        router.post('/email/verify-sandbox', {}, { preserveScroll: true });
    };

    return (
        <div dir={isRtl ? 'rtl' : 'ltr'} className="min-h-screen flex flex-col bg-slate-50 text-slate-900">
            {/* Honest Sandbox / Non-Production Disclosure Strip */}
            <div className="bg-slate-900 text-slate-200 text-xs py-1.5 px-4 border-b border-slate-800">
                <div className="max-w-7xl mx-auto flex flex-wrap items-center justify-between gap-2">
                    <div className="flex items-center gap-2">
                        <Lock className="w-3.5 h-3.5 text-teal-400 shrink-0" />
                        <span>
                            {t.sandboxBadge} — Provider: <code className="text-teal-300">{props.platform?.provider}</code> | Billing:{' '}
                            <code className="text-amber-300">{props.platform?.billing_mode}</code> | DNS:{' '}
                            <code className="text-amber-300">{props.platform?.dns_mode}</code>
                        </span>
                    </div>
                    <span className="text-slate-400">
                        {isRtl
                            ? 'لا يتم تنفيذ أوامر shell من الذكاء الاصطناعي أو كشف مفاتيح دائمة.'
                            : 'Zero AI shell execution · Zero permanent keys in prompts.'}
                    </span>
                </div>
            </div>

            {/* Primary Navigation */}
            <header className="bg-white border-b border-slate-200 sticky top-0 z-30">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between gap-4">
                    <div className="flex items-center gap-6">
                        <Link id="nav-brand-link" href="/" className="flex items-center gap-2.5 font-bold text-lg text-slate-900 dp-focus-ring rounded-md">
                            <span className="w-9 h-9 rounded-lg bg-teal-700 text-white flex items-center justify-center shadow-xs">
                                <ShieldCheck className="w-5 h-5" />
                            </span>
                            <span>{t.brand}</span>
                        </Link>

                        <nav aria-label="Main Navigation" className="hidden md:flex items-center gap-1">
                            {user && (
                                <>
                                    <Link
                                        id="nav-dashboard-link"
                                        href="/dashboard"
                                        className="px-3 py-2 rounded-md text-sm font-medium text-slate-700 hover:bg-slate-100 hover:text-slate-900 flex items-center gap-1.5"
                                    >
                                        <LayoutGrid className="w-4 h-4 text-slate-500" />
                                        {t.navDashboard}
                                    </Link>
                                    <Link
                                        id="nav-create-project-link"
                                        href="/projects/create"
                                        className="px-3 py-2 rounded-md text-sm font-medium text-slate-700 hover:bg-slate-100 hover:text-slate-900 flex items-center gap-1.5"
                                    >
                                        <PlusCircle className="w-4 h-4 text-teal-700" />
                                        {t.navNewProject}
                                    </Link>
                                </>
                            )}
                            <Link
                                id="nav-docs-link"
                                href="/docs/openapi"
                                className="px-3 py-2 rounded-md text-sm font-medium text-slate-700 hover:bg-slate-100 hover:text-slate-900 flex items-center gap-1.5"
                            >
                                <FileCode2 className="w-4 h-4 text-slate-500" />
                                {t.navDocs}
                            </Link>
                            {user?.is_super_admin && (
                                <Link
                                    id="nav-admin-link"
                                    href="/admin"
                                    className="px-3 py-2 rounded-md text-sm font-semibold text-amber-800 bg-amber-50 hover:bg-amber-100 border border-amber-200"
                                >
                                    {t.navAdmin}
                                </Link>
                            )}
                        </nav>
                    </div>

                    <div className="flex items-center gap-2">
                        <button
                            id="btn-toggle-uimode"
                            type="button"
                            onClick={toggleUiMode}
                            className="px-2.5 py-1.5 rounded-md text-xs font-medium border border-slate-200 bg-slate-50 hover:bg-slate-100 text-slate-700 flex items-center gap-1.5 dp-focus-ring cursor-pointer"
                            title={isRtl ? 'التبديل بين الوضع المبسط والوضع التقني المتقدم' : 'Toggle Simple vs Advanced Technical View'}
                        >
                            <SlidersHorizontal className="w-3.5 h-3.5 text-teal-700" />
                            <span>{uiMode === 'beginner' ? t.modeBeginner : t.modeAdvanced}</span>
                        </button>

                        <button
                            id="btn-toggle-locale"
                            type="button"
                            onClick={toggleLocale}
                            className="px-2.5 py-1.5 rounded-md text-xs font-medium border border-slate-200 bg-white hover:bg-slate-100 text-slate-700 flex items-center gap-1.5 dp-focus-ring cursor-pointer"
                        >
                            <Globe className="w-3.5 h-3.5 text-slate-500" />
                            <span>{t.switchLang}</span>
                        </button>

                        {user ? (
                            <form onSubmit={handleLogout}>
                                <button
                                    id="btn-logout"
                                    type="submit"
                                    className="px-3 py-1.5 rounded-md text-xs font-medium text-slate-700 hover:bg-red-50 hover:text-red-700 border border-slate-200 flex items-center gap-1.5 dp-focus-ring cursor-pointer"
                                >
                                    <LogOut className="w-3.5 h-3.5" />
                                    <span className="hidden sm:inline">{t.navLogout}</span>
                                </button>
                            </form>
                        ) : (
                            <div className="flex items-center gap-2">
                                <Link
                                    id="nav-login-btn"
                                    href="/login"
                                    className="px-3 py-1.5 rounded-md text-sm font-medium text-slate-700 hover:bg-slate-100"
                                >
                                    {t.navLogin}
                                </Link>
                                <Link
                                    id="nav-register-btn"
                                    href="/register"
                                    className="px-3.5 py-1.5 rounded-md text-sm font-medium dp-btn-primary"
                                >
                                    {t.navRegister}
                                </Link>
                            </div>
                        )}
                    </div>
                </div>
            </header>

            {/* Email Verification Notice */}
            {user && !user.email_verified_at && (
                <div className="bg-amber-50 border-b border-amber-200 px-4 py-2 text-xs text-amber-900">
                    <div className="max-w-7xl mx-auto flex items-center justify-between gap-3">
                        <span>{t.verifyEmailBanner}</span>
                        <button
                            id="btn-verify-sandbox-email"
                            type="button"
                            onClick={handleVerifySandboxEmail}
                            className="px-2.5 py-1 rounded bg-amber-800 text-white font-medium hover:bg-amber-900 cursor-pointer"
                        >
                            {t.verifyEmailBtn}
                        </button>
                    </div>
                </div>
            )}

            {/* Flash Alerts */}
            {(props.flash?.success || props.flash?.error) && (
                <div aria-live="polite" className="max-w-7xl mx-auto w-full px-4 sm:px-6 lg:px-8 pt-4">
                    {props.flash?.success && (
                        <div className="rounded-lg bg-emerald-50 border border-emerald-200 px-4 py-3 text-sm text-emerald-900">
                            {props.flash.success}
                        </div>
                    )}
                    {props.flash?.error && (
                        <div className="rounded-lg bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-900">
                            {props.flash.error}
                        </div>
                    )}
                </div>
            )}

            <main className="flex-1">{children}</main>

            <footer className="bg-white border-t border-slate-200 py-6 px-4 text-xs text-slate-500 mt-12">
                <div className="max-w-7xl mx-auto flex flex-wrap items-center justify-between gap-4">
                    <span>
                        © 2026 DeployPilot — {isRtl ? 'منصة الاستضافة الذكية لمبرمجي الذكاء الاصطناعي' : 'Smart Hosting Platform for AI Developers'}
                    </span>
                    <div className="flex flex-wrap items-center gap-4">
                        <Link href="/terms" className="hover:text-teal-700 underline">
                            {isRtl ? 'الشروط والأحكام' : 'Terms'}
                        </Link>
                        <Link href="/privacy" className="hover:text-teal-700 underline">
                            {isRtl ? 'سياسة الخصوصية' : 'Privacy'}
                        </Link>
                        <a href="/contracts/openapi.yaml" target="_blank" rel="noreferrer" className="hover:text-teal-700 underline">
                            OpenAPI 3.1 YAML
                        </a>
                        <a href="/contracts/manifest.schema.json" target="_blank" rel="noreferrer" className="hover:text-teal-700 underline">
                            manifest.schema.json
                        </a>
                    </div>
                </div>
            </footer>
        </div>
    );
}
