import React, { useEffect, useMemo, useState } from 'react';
import { Head, usePage } from '@inertiajs/react';
import { AppLayout } from '../Layouts/AppLayout';
import { SharedPageProps } from '../types/deploypilot';
import { createApiClient, extractApiError } from '../lib/apiClient';
import {
    Shield,
    Server as ServerIcon,
    AlertTriangle,
    Check,
    BrainCircuit,
    Lock,
    Users,
    CreditCard,
    Layers,
    FolderKanban,
    Activity,
    UserPlus,
    RefreshCw,
} from 'lucide-react';

interface AdminUser {
    id: number;
    name: string;
    email: string;
    status: 'active' | 'suspended';
    is_super_admin: boolean;
    locale: string;
    email_verified_at: string | null;
    current_tenant_id: string | null;
    created_at: string;
    current_tenant?: { id: string; name: string; slug: string; status: string } | null;
}

interface AdminPlan {
    id: string;
    code: string;
    name_ar: string;
    name_en: string;
    price_monthly_sar: number;
    currency: string;
    max_projects: number;
    max_ram_mb: number;
    max_storage_mb: number;
    max_databases: number;
    allows_dynamic_runtime: boolean;
    allows_custom_domains: boolean;
    is_active: boolean;
}

interface AdminOverviewData {
    summary: {
        users_total: number;
        users_active: number;
        users_super_admins: number;
        tenants_total: number;
        projects_total: number;
        projects_live: number;
        subscriptions_active: number;
        invoices_total: number;
        invoices_paid: number;
        revenue_live_sar: number;
        revenue_sandbox_sar: number;
    };
    users: AdminUser[];
    tenants: Array<{
        id: string;
        name: string;
        slug: string;
        status: string;
        projects_count: number;
        owner?: { id: number; name: string; email: string } | null;
        active_subscription?: { status: string; plan?: { code: string; name_ar: string; name_en: string } | null } | null;
    }>;
    projects: Array<{
        id: string;
        name: string;
        subdomain: string;
        framework?: string | null;
        status: string;
        tenant?: { name: string } | null;
    }>;
    plans: AdminPlan[];
    subscriptions: Array<{
        id: string;
        status: string;
        provider: string;
        current_period_end: string | null;
        tenant?: { name: string } | null;
        plan?: { code: string; name_ar: string; name_en: string; price_monthly_sar: number } | null;
    }>;
    invoices: Array<{
        id: string;
        number: string;
        amount_sar: number;
        currency: string;
        status: string;
        is_sandbox: boolean;
        issued_at: string | null;
        tenant?: { name: string } | null;
        metadata?: { tax_breakdown?: { net_amount?: number; vat_rate?: number; vat_amount?: number; gross_amount?: number } } | null;
    }>;
    payments: Array<{
        id: string;
        provider: string;
        provider_payment_id: string;
        amount_sar: number;
        currency: string;
        status: string;
        is_sandbox: boolean;
        paid_at: string | null;
        tenant?: { name: string } | null;
        invoice?: { number: string } | null;
    }>;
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
    billing_settings: {
        mode: 'sandbox' | 'paylink' | 'stripe';
        vat_rate: number;
        paylink_environment: 'test' | 'production';
        paylink_base_url: string;
        paylink_api_id: string;
        has_paylink_secret_key: boolean;
        has_paylink_webhook_secret: boolean;
        webhook_url: string;
    };
    mail_settings: {
        mailer: 'log' | 'smtp';
        host: string;
        port: number;
        scheme: string;
        username: string;
        from_address: string;
        from_name: string;
        has_password: boolean;
    };
    platform_settings: {
        platform_name: string;
        apps_domain: string;
        dns_mode: 'sandbox' | 'native_dns';
        acme_mode: 'sandbox' | 'webhook';
        acme_email: string;
        acme_webhook_url: string;
        show_sandbox_banner: boolean;
        has_acme_webhook_secret: boolean;
    };
    deployment_queue: Array<{ id: string; state: string; provider: string; created_at: string; project?: { name: string } }>;
    audit_logs: Array<{ id: number; action: string; actor_type: string; target_type: string; created_at: string; metadata: Record<string, unknown> }>;
}

type AdminTab = 'overview' | 'users' | 'workspaces' | 'billing' | 'plans' | 'settings';

export default function AdminConsole() {
    const { props } = usePage<SharedPageProps>();
    const isRtl = (props.locale || 'ar') === 'ar';
    const currentUserId = props.auth?.user?.id;
    const api = createApiClient(props.auth?.api_token);

    const [activeTab, setActiveTab] = useState<AdminTab>('overview');
    const [data, setData] = useState<AdminOverviewData | null>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);

    // Search users
    const [userQuery, setUserQuery] = useState('');

    // Create user form
    const [newUserName, setNewUserName] = useState('');
    const [newUserEmail, setNewUserEmail] = useState('');
    const [newUserPassword, setNewUserPassword] = useState('');
    const [newUserWorkspace, setNewUserWorkspace] = useState('');
    const [newUserPlan, setNewUserPlan] = useState('starter');
    const [newUserIsAdmin, setNewUserIsAdmin] = useState(false);
    const [newUserActivateSub, setNewUserActivateSub] = useState(true);
    const [creatingUser, setCreatingUser] = useState(false);

    // Plan edits
    const [planDrafts, setPlanDrafts] = useState<Record<string, Partial<AdminPlan>>>({});

    // AI Config State
    const [aiProvider, setAiProvider] = useState('mock');
    const [aiBaseUrl, setAiBaseUrl] = useState('https://api.deepseek.com/v1');
    const [aiModel, setAiModel] = useState('deepseek-chat');
    const [aiApiKey, setAiApiKey] = useState('');

    // Registration Policy State
    const [regMode, setRegMode] = useState<'public' | 'operator_only'>('operator_only');

    // Billing / Paylink State
    const [billMode, setBillMode] = useState<'sandbox' | 'paylink' | 'stripe'>('sandbox');
    const [billVatRate, setBillVatRate] = useState('0.15');
    const [plEnv, setPlEnv] = useState<'test' | 'production'>('test');
    const [plBaseUrl, setPlBaseUrl] = useState('');
    const [plApiId, setPlApiId] = useState('');
    const [plSecretKey, setPlSecretKey] = useState('');
    const [plWebhookSecret, setPlWebhookSecret] = useState('');

    // Mail / Resend SMTP State
    const [mailMailer, setMailMailer] = useState<'log' | 'smtp'>('log');
    const [mailHost, setMailHost] = useState('smtp.resend.com');
    const [mailPort, setMailPort] = useState('465');
    const [mailScheme, setMailScheme] = useState('smtps');
    const [mailUsername, setMailUsername] = useState('resend');
    const [mailPassword, setMailPassword] = useState('');
    const [mailFromAddress, setMailFromAddress] = useState('noreply@app5.autobrowser.si');
    const [mailFromName, setMailFromName] = useState('DeployPilot');

    // Platform / Domains / ACME State
    const [platName, setPlatName] = useState('DeployPilot');
    const [platAppsDomain, setPlatAppsDomain] = useState('apps.app5.autobrowser.si');
    const [platDnsMode, setPlatDnsMode] = useState<'sandbox' | 'native_dns'>('native_dns');
    const [platAcmeMode, setPlatAcmeMode] = useState<'sandbox' | 'webhook'>('sandbox');
    const [platAcmeEmail, setPlatAcmeEmail] = useState('');
    const [platAcmeWebhookUrl, setPlatAcmeWebhookUrl] = useState('');
    const [platAcmeWebhookSecret, setPlatAcmeWebhookSecret] = useState('');
    const [platShowBanner, setPlatShowBanner] = useState(true);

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
            if (d.billing_settings) {
                setBillMode(d.billing_settings.mode || 'sandbox');
                setBillVatRate(String(d.billing_settings.vat_rate ?? 0.15));
                setPlEnv(d.billing_settings.paylink_environment || 'test');
                setPlBaseUrl(d.billing_settings.paylink_base_url || '');
                setPlApiId(d.billing_settings.paylink_api_id || '');
            }
            if (d.mail_settings) {
                setMailMailer(d.mail_settings.mailer || 'log');
                setMailHost(d.mail_settings.host || 'smtp.resend.com');
                setMailPort(String(d.mail_settings.port || 465));
                setMailScheme(d.mail_settings.scheme || 'smtps');
                setMailUsername(d.mail_settings.username || 'resend');
                setMailFromAddress(d.mail_settings.from_address || 'noreply@app5.autobrowser.si');
                setMailFromName(d.mail_settings.from_name || 'DeployPilot');
            }
            if (d.platform_settings) {
                setPlatName(d.platform_settings.platform_name || 'DeployPilot');
                setPlatAppsDomain(d.platform_settings.apps_domain || 'apps.app5.autobrowser.si');
                setPlatDnsMode(d.platform_settings.dns_mode || 'native_dns');
                setPlatAcmeMode(d.platform_settings.acme_mode || 'sandbox');
                setPlatAcmeEmail(d.platform_settings.acme_email || '');
                setPlatAcmeWebhookUrl(d.platform_settings.acme_webhook_url || '');
                setPlatShowBanner(Boolean(d.platform_settings.show_sandbox_banner ?? true));
            }
            const drafts: Record<string, Partial<AdminPlan>> = {};
            for (const p of d.plans || []) {
                drafts[p.id] = {
                    price_monthly_sar: p.price_monthly_sar,
                    max_projects: p.max_projects,
                    max_ram_mb: p.max_ram_mb,
                    max_storage_mb: p.max_storage_mb,
                    max_databases: p.max_databases,
                    is_active: p.is_active,
                };
            }
            setPlanDrafts(drafts);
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

    const filteredUsers = useMemo(() => {
        if (!data?.users) return [];
        const q = userQuery.trim().toLowerCase();
        if (!q) return data.users;
        return data.users.filter(
            (u) =>
                u.name.toLowerCase().includes(q) ||
                u.email.toLowerCase().includes(q) ||
                (u.current_tenant?.name || '').toLowerCase().includes(q)
        );
    }, [data?.users, userQuery]);

    const flashSuccess = (msg: string) => {
        setError(null);
        setNotice(msg);
    };

    const createUser = async (e: React.FormEvent) => {
        e.preventDefault();
        setCreatingUser(true);
        try {
            await api.post('/admin/users', {
                name: newUserName,
                email: newUserEmail,
                password: newUserPassword,
                workspace_name: newUserWorkspace || undefined,
                plan_code: newUserPlan,
                is_super_admin: newUserIsAdmin,
                activate_subscription: newUserActivateSub,
                locale: isRtl ? 'ar' : 'en',
            });
            setNewUserName('');
            setNewUserEmail('');
            setNewUserPassword('');
            setNewUserWorkspace('');
            setNewUserIsAdmin(false);
            flashSuccess(isRtl ? 'تم إنشاء المستخدم ومساحة عمله بنجاح.' : 'User and workspace created successfully.');
            await loadOverview();
        } catch (err) {
            setError(extractApiError(err));
        } finally {
            setCreatingUser(false);
        }
    };

    const updateUser = async (userId: number, payload: { status?: 'active' | 'suspended'; is_super_admin?: boolean }) => {
        try {
            await api.put(`/admin/users/${userId}`, payload);
            flashSuccess(isRtl ? 'تم تحديث بيانات وصلاحيات المستخدم.' : 'User status/role updated.');
            await loadOverview();
        } catch (err) {
            setError(extractApiError(err));
        }
    };

    const savePlan = async (planId: string) => {
        const draft = planDrafts[planId];
        if (!draft) return;
        try {
            await api.put(`/admin/plans/${planId}`, draft);
            flashSuccess(isRtl ? 'تم حفظ تعديلات الباقة.' : 'Plan updated successfully.');
            await loadOverview();
        } catch (err) {
            setError(extractApiError(err));
        }
    };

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
            flashSuccess(isRtl ? 'تم حفظ مزود ونموذج الذكاء الاصطناعي.' : 'Saved AI provider and model configuration.');
            await loadOverview();
        } catch (err) {
            setError(extractApiError(err));
        }
    };

    const saveSecurityPolicy = async (mode: 'public' | 'operator_only') => {
        try {
            await api.put('/admin/security-settings', { registration_mode: mode });
            setRegMode(mode);
            flashSuccess(isRtl ? 'تم تحديث سياسة التسجيل للمنصة.' : 'Updated platform registration lock policy.');
            await loadOverview();
        } catch (err) {
            setError(extractApiError(err));
        }
    };

    const saveBillingSettings = async (e: React.FormEvent) => {
        e.preventDefault();
        try {
            await api.put('/admin/billing-settings', {
                mode: billMode,
                vat_rate: Number(billVatRate),
                paylink_environment: plEnv,
                paylink_base_url: plBaseUrl || undefined,
                paylink_api_id: plApiId || undefined,
                paylink_secret_key: plSecretKey || undefined,
                paylink_webhook_secret: plWebhookSecret || undefined,
            });
            setPlSecretKey('');
            setPlWebhookSecret('');
            flashSuccess(isRtl ? 'تم حفظ إعدادات بوابة الدفع بايلينك والضريبة.' : 'Saved Paylink billing & VAT settings.');
            await loadOverview();
        } catch (err) {
            setError(extractApiError(err));
        }
    };

    const saveMailSettings = async (e: React.FormEvent) => {
        e.preventDefault();
        try {
            await api.put('/admin/mail-settings', {
                mailer: mailMailer,
                host: mailHost,
                port: Number(mailPort),
                scheme: mailScheme,
                username: mailUsername || undefined,
                password: mailPassword || undefined,
                from_address: mailFromAddress,
                from_name: mailFromName,
            });
            setMailPassword('');
            flashSuccess(isRtl ? 'تم حفظ إعدادات البريد الإلكتروني (SMTP / Resend).' : 'Saved email SMTP / Resend settings.');
            await loadOverview();
        } catch (err) {
            setError(extractApiError(err));
        }
    };

    const savePlatformSettings = async (e: React.FormEvent) => {
        e.preventDefault();
        try {
            await api.put('/admin/platform-settings', {
                platform_name: platName,
                apps_domain: platAppsDomain,
                dns_mode: platDnsMode,
                acme_mode: platAcmeMode,
                acme_email: platAcmeEmail || undefined,
                acme_webhook_url: platAcmeWebhookUrl || undefined,
                acme_webhook_secret: platAcmeWebhookSecret || undefined,
                show_sandbox_banner: platShowBanner,
            });
            setPlatAcmeWebhookSecret('');
            flashSuccess(isRtl ? 'تم حفظ إعدادات المنصة والنطاقات وSSL.' : 'Saved platform, domain & ACME SSL settings.');
            await loadOverview();
        } catch (err) {
            setError(extractApiError(err));
        }
    };

    const toggleTenantSuspension = async (tenantId: string, suspend: boolean) => {
        try {
            await api.post(`/admin/tenants/${tenantId}/suspension`, { suspend });
            flashSuccess(isRtl ? 'تم تحديث حالة العميل.' : 'Updated tenant suspension status.');
            await loadOverview();
        } catch (err) {
            setError(extractApiError(err));
        }
    };

    const stopProjectDeployments = async (projectId: string) => {
        try {
            await api.post(`/admin/projects/${projectId}/stop-deployments`, { suspend_project: false });
            flashSuccess(isRtl ? 'تم إيقاف عمليات النشر الجارية للمشروع.' : 'Stopped active project deployments.');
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
            flashSuccess(isRtl ? 'تم تحديث حالة قبول أعمال البناء للسيرفر.' : 'Updated server build admission toggle.');
            await loadOverview();
        } catch (err) {
            setError(extractApiError(err));
        }
    };

    const pruneServerBuildCache = async (serverId: string) => {
        try {
            await api.post(`/admin/servers/${serverId}/prune-cache`);
            flashSuccess(
                isRtl
                    ? 'تم تنظيف صور البناء المؤقتة الموسومة بـ DeployPilot بأمان دون لمس الحاويات الأخرى.'
                    : 'Safely pruned DeployPilot-labeled dangling build images.'
            );
            await loadOverview();
        } catch (err) {
            setError(extractApiError(err));
        }
    };

    const tabs: Array<{ key: AdminTab; label: string; icon: React.ReactNode }> = [
        { key: 'overview', label: isRtl ? 'نظرة عامة والسيرفرات' : 'Overview & Servers', icon: <Activity className="w-4 h-4" /> },
        { key: 'users', label: isRtl ? `المستخدمون (${data?.summary?.users_total ?? 0})` : `Users (${data?.summary?.users_total ?? 0})`, icon: <Users className="w-4 h-4" /> },
        {
            key: 'workspaces',
            label: isRtl ? `العملاء والمشاريع (${data?.summary?.projects_total ?? 0})` : `Workspaces & Projects (${data?.summary?.projects_total ?? 0})`,
            icon: <FolderKanban className="w-4 h-4" />,
        },
        { key: 'billing', label: isRtl ? 'المدفوعات والفواتير' : 'Payments & Invoices', icon: <CreditCard className="w-4 h-4" /> },
        { key: 'plans', label: isRtl ? `الباقات (${data?.plans?.length ?? 0})` : `Plans (${data?.plans?.length ?? 0})`, icon: <Layers className="w-4 h-4" /> },
        { key: 'settings', label: isRtl ? 'الإعدادات والسجل الأمني' : 'Settings & Audit', icon: <Lock className="w-4 h-4" /> },
    ];

    return (
        <AppLayout>
            <Head title={isRtl ? 'لوحة إدارة المنصة الكاملة — DeployPilot' : 'Platform Admin Console — DeployPilot'} />

            <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-bold text-slate-900 flex items-center gap-2">
                            <Shield className="w-6 h-6 text-teal-700" />
                            <span>{isRtl ? 'لوحة تحكم مدير المنصة الكاملة (Super Admin)' : 'Full Platform Super Admin Console'}</span>
                        </h1>
                        <p className="text-xs text-slate-600 mt-1">
                            {isRtl
                                ? 'إدارة جميع المستخدمين، العملاء، المشاريع، الباقات، الاشتراكات، الفواتير، المدفوعات، السيرفرات، وإعدادات المنصة (بدون كشف قيم الأسرار).'
                                : 'Manage users, workspaces, projects, plans, subscriptions, invoices, payments, servers, and platform settings.'}
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={loadOverview}
                        className="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 text-xs font-semibold text-slate-700 cursor-pointer"
                    >
                        <RefreshCw className="w-3.5 h-3.5" />
                        <span>{isRtl ? 'تحديث البيانات' : 'Refresh'}</span>
                    </button>
                </div>

                {error && (
                    <div role="alert" className="rounded-lg bg-red-50 border border-red-200 p-3 text-xs text-red-900 flex items-center gap-2">
                        <AlertTriangle className="w-4 h-4 shrink-0" />
                        <span>{error}</span>
                    </div>
                )}
                {notice && (
                    <div className="rounded-lg bg-emerald-50 border border-emerald-200 p-3 text-xs text-emerald-900 flex items-center gap-2">
                        <Check className="w-4 h-4 shrink-0" />
                        <span>{notice}</span>
                    </div>
                )}

                {loading && !data ? (
                    <div className="dp-surface rounded-xl p-8 text-center text-xs text-slate-500">
                        {isRtl ? 'جاري تحميل بيانات المنصة...' : 'Loading platform data...'}
                    </div>
                ) : (
                    data && (
                        <>
                            {/* KPI Summary Row */}
                            <div className="grid grid-cols-2 md:grid-cols-5 gap-4">
                                <div className="dp-surface rounded-xl p-4">
                                    <div className="text-[11px] font-semibold text-slate-500">{isRtl ? 'إجمالي المستخدمين' : 'Total Users'}</div>
                                    <div className="text-2xl font-bold text-slate-900 mt-1">{data.summary.users_total}</div>
                                    <div className="text-[11px] text-teal-700 mt-1">
                                        {isRtl ? `${data.summary.users_super_admins} مشرف · ${data.summary.users_active} نشط` : `${data.summary.users_super_admins} admin · ${data.summary.users_active} active`}
                                    </div>
                                </div>
                                <div className="dp-surface rounded-xl p-4">
                                    <div className="text-[11px] font-semibold text-slate-500">{isRtl ? 'مساحات العملاء' : 'Workspaces'}</div>
                                    <div className="text-2xl font-bold text-slate-900 mt-1">{data.summary.tenants_total}</div>
                                    <div className="text-[11px] text-slate-600 mt-1">
                                        {isRtl ? `${data.summary.subscriptions_active} اشتراك نشط` : `${data.summary.subscriptions_active} active subs`}
                                    </div>
                                </div>
                                <div className="dp-surface rounded-xl p-4">
                                    <div className="text-[11px] font-semibold text-slate-500">{isRtl ? 'المشاريع' : 'Projects'}</div>
                                    <div className="text-2xl font-bold text-slate-900 mt-1">{data.summary.projects_total}</div>
                                    <div className="text-[11px] text-emerald-700 mt-1">
                                        {isRtl ? `${data.summary.projects_live} مشروع حي (LIVE)` : `${data.summary.projects_live} LIVE`}
                                    </div>
                                </div>
                                <div className="dp-surface rounded-xl p-4">
                                    <div className="text-[11px] font-semibold text-slate-500">{isRtl ? 'الفواتير' : 'Invoices'}</div>
                                    <div className="text-2xl font-bold text-slate-900 mt-1">{data.summary.invoices_total}</div>
                                    <div className="text-[11px] text-slate-600 mt-1">
                                        {isRtl ? `${data.summary.invoices_paid} مدفوعة` : `${data.summary.invoices_paid} paid`}
                                    </div>
                                </div>
                                <div className="dp-surface rounded-xl p-4">
                                    <div className="text-[11px] font-semibold text-slate-500">{isRtl ? 'الإيرادات (SAR)' : 'Revenue (SAR)'}</div>
                                    <div className="text-2xl font-bold text-emerald-800 mt-1">{data.summary.revenue_live_sar}</div>
                                    <div className="text-[11px] text-amber-700 mt-1">
                                        {isRtl ? `تجريبي: ${data.summary.revenue_sandbox_sar} SAR` : `Sandbox: ${data.summary.revenue_sandbox_sar} SAR`}
                                    </div>
                                </div>
                            </div>

                            {/* Tab Navigation */}
                            <div className="flex flex-wrap gap-2 border-b border-slate-200 pb-3">
                                {tabs.map((tab) => (
                                    <button
                                        key={tab.key}
                                        type="button"
                                        onClick={() => setActiveTab(tab.key)}
                                        className={`inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg text-xs font-semibold cursor-pointer transition ${
                                            activeTab === tab.key
                                                ? 'bg-teal-700 text-white shadow-sm'
                                                : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-50'
                                        }`}
                                    >
                                        {tab.icon}
                                        <span>{tab.label}</span>
                                    </button>
                                ))}
                            </div>

                            {/* TAB 1: OVERVIEW & SERVERS */}
                            {activeTab === 'overview' && (
                                <div className="space-y-6">
                                    <div className="dp-surface rounded-xl p-6 space-y-4">
                                        <h2 className="text-base font-bold text-slate-900 flex items-center gap-2">
                                            <ServerIcon className="w-4 h-4 text-teal-700" />
                                            <span>{isRtl ? 'السيرفرات وحدود البناء المتزامن وتنظيف الملفات المؤقتة' : 'Servers, Concurrent Build Limiter & Safe Cache Cleanup'}</span>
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
                                                        {srv.admission.allowed ? (isRtl ? 'القبول مفتوح' : 'Admission Open') : (isRtl ? 'القبول متوقف' : 'Admission Paused')}
                                                    </span>
                                                    <button
                                                        type="button"
                                                        onClick={() => pruneServerBuildCache(srv.id)}
                                                        className="px-3 py-1.5 rounded border border-teal-700 text-teal-800 hover:bg-teal-50 font-medium cursor-pointer"
                                                    >
                                                        {isRtl ? 'تنظيف صور البناء المؤقتة' : 'Safe Prune Build Cache'}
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

                                    <div className="dp-surface rounded-xl p-6">
                                        <h2 className="text-base font-bold text-slate-900 mb-3">{isRtl ? 'آخر عمليات النشر (Deployment Queue)' : 'Recent Deployments'}</h2>
                                        {data.deployment_queue.length === 0 ? (
                                            <div className="text-xs text-slate-500 py-4 text-center">{isRtl ? 'لا توجد عمليات نشر بعد.' : 'No deployments yet.'}</div>
                                        ) : (
                                            <div className="overflow-x-auto">
                                                <table className="w-full text-xs">
                                                    <thead>
                                                        <tr className="border-b border-slate-200 text-slate-500">
                                                            <th className="py-2 text-start">{isRtl ? 'المشروع' : 'Project'}</th>
                                                            <th className="py-2 text-start">{isRtl ? 'الحالة' : 'State'}</th>
                                                            <th className="py-2 text-start">{isRtl ? 'المحرك' : 'Provider'}</th>
                                                            <th className="py-2 text-start">{isRtl ? 'الوقت' : 'Time'}</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        {data.deployment_queue.slice(0, 15).map((dep) => (
                                                            <tr key={dep.id} className="border-b border-slate-100">
                                                                <td className="py-2 font-semibold">{dep.project?.name || dep.id}</td>
                                                                <td className="py-2 font-mono">{dep.state}</td>
                                                                <td className="py-2 font-mono text-slate-600">{dep.provider}</td>
                                                                <td className="py-2 text-slate-500" dir="ltr">{dep.created_at}</td>
                                                            </tr>
                                                        ))}
                                                    </tbody>
                                                </table>
                                            </div>
                                        )}
                                    </div>
                                </div>
                            )}

                            {/* TAB 2: USERS MANAGEMENT */}
                            {activeTab === 'users' && (
                                <div className="space-y-6">
                                    <form onSubmit={createUser} className="dp-surface rounded-xl p-6 space-y-4 text-xs">
                                        <h2 className="text-base font-bold text-slate-900 flex items-center gap-2">
                                            <UserPlus className="w-4 h-4 text-teal-700" />
                                            <span>{isRtl ? 'إنشاء مستخدم أو مشرف جديد (يعمل حتى مع قفل التسجيل العام)' : 'Create New User / Admin Account'}</span>
                                        </h2>
                                        <div className="grid sm:grid-cols-2 lg:grid-cols-5 gap-3">
                                            <input
                                                type="text"
                                                required
                                                placeholder={isRtl ? 'الاسم الكامل' : 'Full name'}
                                                value={newUserName}
                                                onChange={(e) => setNewUserName(e.target.value)}
                                                className="rounded border border-slate-300 px-2.5 py-2"
                                            />
                                            <input
                                                type="email"
                                                required
                                                dir="ltr"
                                                placeholder="user@domain.com"
                                                value={newUserEmail}
                                                onChange={(e) => setNewUserEmail(e.target.value)}
                                                className="rounded border border-slate-300 px-2.5 py-2"
                                            />
                                            <input
                                                type="password"
                                                required
                                                minLength={8}
                                                dir="ltr"
                                                placeholder={isRtl ? 'كلمة المرور (8+ أحرف)' : 'Password (8+ chars)'}
                                                value={newUserPassword}
                                                onChange={(e) => setNewUserPassword(e.target.value)}
                                                className="rounded border border-slate-300 px-2.5 py-2"
                                            />
                                            <input
                                                type="text"
                                                placeholder={isRtl ? 'اسم مساحة العمل (اختياري)' : 'Workspace name (optional)'}
                                                value={newUserWorkspace}
                                                onChange={(e) => setNewUserWorkspace(e.target.value)}
                                                className="rounded border border-slate-300 px-2.5 py-2"
                                            />
                                            <select
                                                value={newUserPlan}
                                                onChange={(e) => setNewUserPlan(e.target.value)}
                                                className="rounded border border-slate-300 px-2.5 py-2 bg-white"
                                            >
                                                {data.plans.map((p) => (
                                                    <option key={p.id} value={p.code}>
                                                        {isRtl ? p.name_ar : p.name_en} ({p.price_monthly_sar} {p.currency})
                                                    </option>
                                                ))}
                                            </select>
                                        </div>
                                        <div className="flex flex-wrap items-center gap-4">
                                            <label className="inline-flex items-center gap-2 cursor-pointer">
                                                <input
                                                    type="checkbox"
                                                    checked={newUserIsAdmin}
                                                    onChange={(e) => setNewUserIsAdmin(e.target.checked)}
                                                />
                                                <span className="font-semibold text-amber-800">{isRtl ? 'منح صلاحية Super Admin' : 'Grant Super Admin'}</span>
                                            </label>
                                            <label className="inline-flex items-center gap-2 cursor-pointer">
                                                <input
                                                    type="checkbox"
                                                    checked={newUserActivateSub}
                                                    onChange={(e) => setNewUserActivateSub(e.target.checked)}
                                                />
                                                <span>{isRtl ? 'تفعيل الاشتراك مباشرة (شهر)' : 'Activate 1-month subscription immediately'}</span>
                                            </label>
                                            <button
                                                type="submit"
                                                disabled={creatingUser}
                                                className="px-4 py-2 rounded-lg dp-btn-primary font-semibold cursor-pointer disabled:opacity-60"
                                            >
                                                {creatingUser ? (isRtl ? 'جاري الإنشاء...' : 'Creating...') : isRtl ? 'إنشاء المستخدم' : 'Create User'}
                                            </button>
                                        </div>
                                    </form>

                                    <div className="dp-surface rounded-xl p-6 space-y-4">
                                        <div className="flex flex-wrap items-center justify-between gap-3">
                                            <h2 className="text-base font-bold text-slate-900">{isRtl ? 'جميع المستخدمين المسجلين' : 'All Registered Users'}</h2>
                                            <input
                                                type="search"
                                                placeholder={isRtl ? 'ابحث بالاسم أو البريد أو المساحة...' : 'Search name, email, or workspace...'}
                                                value={userQuery}
                                                onChange={(e) => setUserQuery(e.target.value)}
                                                className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs w-64"
                                            />
                                        </div>
                                        <div className="overflow-x-auto">
                                            <table className="w-full text-xs">
                                                <thead>
                                                    <tr className="border-b border-slate-200 text-slate-500">
                                                        <th className="py-2 text-start">#</th>
                                                        <th className="py-2 text-start">{isRtl ? 'الاسم' : 'Name'}</th>
                                                        <th className="py-2 text-start">{isRtl ? 'البريد الإلكتروني' : 'Email'}</th>
                                                        <th className="py-2 text-start">{isRtl ? 'مساحة العمل' : 'Workspace'}</th>
                                                        <th className="py-2 text-start">{isRtl ? 'الدور' : 'Role'}</th>
                                                        <th className="py-2 text-start">{isRtl ? 'الحالة' : 'Status'}</th>
                                                        <th className="py-2 text-start">{isRtl ? 'إجراءات' : 'Actions'}</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    {filteredUsers.map((u) => {
                                                        const isSelf = currentUserId === u.id;
                                                        return (
                                                            <tr key={u.id} className="border-b border-slate-100">
                                                                <td className="py-2.5 font-mono text-slate-500">{u.id}</td>
                                                                <td className="py-2.5 font-semibold text-slate-900">
                                                                    {u.name} {isSelf && <span className="text-[10px] text-teal-700">({isRtl ? 'أنت' : 'you'})</span>}
                                                                </td>
                                                                <td className="py-2.5 font-mono" dir="ltr">{u.email}</td>
                                                                <td className="py-2.5 text-slate-700">{u.current_tenant?.name || '—'}</td>
                                                                <td className="py-2.5">
                                                                    {u.is_super_admin ? (
                                                                        <span className="px-2 py-0.5 rounded bg-amber-100 text-amber-900 font-semibold">Super Admin</span>
                                                                    ) : (
                                                                        <span className="px-2 py-0.5 rounded bg-slate-100 text-slate-700">{isRtl ? 'عميل' : 'Customer'}</span>
                                                                    )}
                                                                </td>
                                                                <td className="py-2.5">
                                                                    <span
                                                                        className={`px-2 py-0.5 rounded font-semibold ${
                                                                            u.status === 'active'
                                                                                ? 'bg-emerald-100 text-emerald-800'
                                                                                : 'bg-red-100 text-red-800'
                                                                        }`}
                                                                    >
                                                                        {u.status}
                                                                    </span>
                                                                </td>
                                                                <td className="py-2.5">
                                                                    <div className="flex flex-wrap gap-1.5">
                                                                        <button
                                                                            type="button"
                                                                            disabled={isSelf}
                                                                            onClick={() => updateUser(u.id, { status: u.status === 'active' ? 'suspended' : 'active' })}
                                                                            className="px-2 py-1 rounded border border-amber-300 text-amber-900 hover:bg-amber-50 disabled:opacity-40 cursor-pointer"
                                                                        >
                                                                            {u.status === 'active' ? (isRtl ? 'تعليق' : 'Suspend') : isRtl ? 'تفعيل' : 'Activate'}
                                                                        </button>
                                                                        <button
                                                                            type="button"
                                                                            disabled={isSelf}
                                                                            onClick={() => updateUser(u.id, { is_super_admin: !u.is_super_admin })}
                                                                            className="px-2 py-1 rounded border border-slate-300 text-slate-700 hover:bg-slate-50 disabled:opacity-40 cursor-pointer"
                                                                        >
                                                                            {u.is_super_admin ? (isRtl ? 'إزالة أدمن' : 'Demote') : isRtl ? 'ترقية أدمن' : 'Make Admin'}
                                                                        </button>
                                                                    </div>
                                                                </td>
                                                            </tr>
                                                        );
                                                    })}
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            )}

                            {/* TAB 3: WORKSPACES & PROJECTS */}
                            {activeTab === 'workspaces' && (
                                <div className="grid lg:grid-cols-2 gap-6">
                                    <div className="dp-surface rounded-xl p-6 space-y-3">
                                        <h2 className="text-base font-bold text-slate-900">{isRtl ? 'مساحات العملاء' : 'Client Workspaces'}</h2>
                                        <div className="space-y-2 text-xs">
                                            {data.tenants.map((ten) => (
                                                <div key={ten.id} className="p-3 rounded-lg border border-slate-200 flex items-center justify-between gap-2">
                                                    <div>
                                                        <div className="font-bold text-slate-900">{ten.name}</div>
                                                        <div className="text-slate-600">
                                                            {ten.owner?.email ? <span dir="ltr">{ten.owner.email} · </span> : null}
                                                            {ten.projects_count} {isRtl ? 'مشاريع' : 'projects'} ·{' '}
                                                            {ten.active_subscription?.plan ? (isRtl ? ten.active_subscription.plan.name_ar : ten.active_subscription.plan.name_en) : '—'} ·{' '}
                                                            <span className="font-mono">{ten.status}</span>
                                                        </div>
                                                    </div>
                                                    <button
                                                        type="button"
                                                        onClick={() => toggleTenantSuspension(ten.id, ten.status !== 'suspended')}
                                                        className="px-2.5 py-1 rounded border border-amber-300 text-amber-900 hover:bg-amber-50 cursor-pointer shrink-0"
                                                    >
                                                        {ten.status === 'suspended' ? (isRtl ? 'تفعيل' : 'Unsuspend') : isRtl ? 'تعليق' : 'Suspend'}
                                                    </button>
                                                </div>
                                            ))}
                                        </div>
                                    </div>

                                    <div className="dp-surface rounded-xl p-6 space-y-3">
                                        <h2 className="text-base font-bold text-slate-900">{isRtl ? 'المشاريع وإيقاف الطوارئ' : 'Projects & Emergency Stop'}</h2>
                                        {data.projects.length === 0 ? (
                                            <div className="text-xs text-slate-500 py-4 text-center">{isRtl ? 'لا توجد مشاريع بعد.' : 'No projects yet.'}</div>
                                        ) : (
                                            <div className="space-y-2 text-xs">
                                                {data.projects.map((prj) => (
                                                    <div key={prj.id} className="p-3 rounded-lg border border-slate-200 flex items-center justify-between gap-2">
                                                        <div className="min-w-0">
                                                            <div className="font-bold text-slate-900 truncate">
                                                                <a href={`/projects/${prj.id}`} className="hover:text-teal-700 underline decoration-dotted">
                                                                    {prj.name}
                                                                </a>
                                                            </div>
                                                            <div className="text-slate-600 truncate" dir="ltr">
                                                                {prj.subdomain} · {prj.framework || 'auto'} · {prj.status}
                                                            </div>
                                                        </div>
                                                        <button
                                                            type="button"
                                                            onClick={() => stopProjectDeployments(prj.id)}
                                                            className="px-2.5 py-1 rounded border border-red-300 text-red-700 hover:bg-red-50 cursor-pointer shrink-0"
                                                        >
                                                            {isRtl ? 'إيقاف النشر' : 'Stop Deploy'}
                                                        </button>
                                                    </div>
                                                ))}
                                            </div>
                                        )}
                                    </div>
                                </div>
                            )}

                            {/* TAB 4: BILLING, SUBSCRIPTIONS, INVOICES & PAYMENTS */}
                            {activeTab === 'billing' && (
                                <div className="space-y-6">
                                    <div className="dp-surface rounded-xl p-6">
                                        <h2 className="text-base font-bold text-slate-900 mb-3">{isRtl ? 'المدفوعات' : 'Payments'}</h2>
                                        {data.payments.length === 0 ? (
                                            <div className="text-xs text-slate-500 py-4 text-center">
                                                {isRtl ? 'لا توجد مدفوعات مسجلة حتى الآن.' : 'No payments recorded yet.'}
                                            </div>
                                        ) : (
                                            <div className="overflow-x-auto">
                                                <table className="w-full text-xs">
                                                    <thead>
                                                        <tr className="border-b border-slate-200 text-slate-500">
                                                            <th className="py-2 text-start">{isRtl ? 'العميل' : 'Workspace'}</th>
                                                            <th className="py-2 text-start">{isRtl ? 'رقم الفاتورة' : 'Invoice'}</th>
                                                            <th className="py-2 text-start">{isRtl ? 'المبلغ' : 'Amount'}</th>
                                                            <th className="py-2 text-start">{isRtl ? 'المزود' : 'Provider'}</th>
                                                            <th className="py-2 text-start">{isRtl ? 'الحالة' : 'Status'}</th>
                                                            <th className="py-2 text-start">{isRtl ? 'الوضع' : 'Mode'}</th>
                                                            <th className="py-2 text-start">{isRtl ? 'التاريخ' : 'Paid At'}</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        {data.payments.map((pay) => (
                                                            <tr key={pay.id} className="border-b border-slate-100">
                                                                <td className="py-2 font-semibold">{pay.tenant?.name || '—'}</td>
                                                                <td className="py-2 font-mono">{pay.invoice?.number || '—'}</td>
                                                                <td className="py-2 font-bold">{pay.amount_sar} {pay.currency}</td>
                                                                <td className="py-2 font-mono">{pay.provider}</td>
                                                                <td className="py-2 font-semibold text-emerald-700">{pay.status}</td>
                                                                <td className="py-2">{pay.is_sandbox ? 'Sandbox' : 'LIVE'}</td>
                                                                <td className="py-2 text-slate-500" dir="ltr">{pay.paid_at || '—'}</td>
                                                            </tr>
                                                        ))}
                                                    </tbody>
                                                </table>
                                            </div>
                                        )}
                                    </div>

                                    <div className="grid lg:grid-cols-2 gap-6">
                                        <div className="dp-surface rounded-xl p-6">
                                            <h2 className="text-base font-bold text-slate-900 mb-3">{isRtl ? 'الاشتراكات' : 'Subscriptions'}</h2>
                                            {data.subscriptions.length === 0 ? (
                                                <div className="text-xs text-slate-500 py-4 text-center">{isRtl ? 'لا توجد اشتراكات.' : 'No subscriptions.'}</div>
                                            ) : (
                                                <div className="overflow-x-auto">
                                                    <table className="w-full text-xs">
                                                        <thead>
                                                            <tr className="border-b border-slate-200 text-slate-500">
                                                                <th className="py-2 text-start">{isRtl ? 'العميل' : 'Workspace'}</th>
                                                                <th className="py-2 text-start">{isRtl ? 'الباقة' : 'Plan'}</th>
                                                                <th className="py-2 text-start">{isRtl ? 'الحالة' : 'Status'}</th>
                                                                <th className="py-2 text-start">{isRtl ? 'الانتهاء' : 'Period End'}</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody>
                                                            {data.subscriptions.map((sub) => (
                                                                <tr key={sub.id} className="border-b border-slate-100">
                                                                    <td className="py-2 font-semibold">{sub.tenant?.name || '—'}</td>
                                                                    <td className="py-2">{sub.plan ? (isRtl ? sub.plan.name_ar : sub.plan.name_en) : '—'}</td>
                                                                    <td className="py-2 font-mono">{sub.status}</td>
                                                                    <td className="py-2 text-slate-500" dir="ltr">{sub.current_period_end?.slice(0, 10) || '—'}</td>
                                                                </tr>
                                                            ))}
                                                        </tbody>
                                                    </table>
                                                </div>
                                            )}
                                        </div>

                                        <div className="dp-surface rounded-xl p-6">
                                            <h2 className="text-base font-bold text-slate-900 mb-3">{isRtl ? 'الفواتير (شاملة تفاصيل الضريبة 15%)' : 'Invoices (with 15% VAT breakdown)'}</h2>
                                            {data.invoices.length === 0 ? (
                                                <div className="text-xs text-slate-500 py-4 text-center">{isRtl ? 'لا توجد فواتير.' : 'No invoices.'}</div>
                                            ) : (
                                                <div className="overflow-x-auto">
                                                    <table className="w-full text-xs">
                                                        <thead>
                                                            <tr className="border-b border-slate-200 text-slate-500">
                                                                <th className="py-2 text-start">{isRtl ? 'رقم الفاتورة' : 'Number'}</th>
                                                                <th className="py-2 text-start">{isRtl ? 'العميل' : 'Workspace'}</th>
                                                                <th className="py-2 text-start">{isRtl ? 'المبلغ / الضريبة' : 'Amount / VAT'}</th>
                                                                <th className="py-2 text-start">{isRtl ? 'الحالة' : 'Status'}</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody>
                                                            {data.invoices.map((inv) => {
                                                                const tb = inv.metadata?.tax_breakdown;
                                                                return (
                                                                    <tr key={inv.id} className="border-b border-slate-100">
                                                                        <td className="py-2 font-mono">{inv.number}</td>
                                                                        <td className="py-2 font-semibold">{inv.tenant?.name || '—'}</td>
                                                                        <td className="py-2">
                                                                            <strong>{inv.amount_sar} {inv.currency}</strong>
                                                                            {tb?.vat_amount != null && (
                                                                                <div className="text-[10px] text-slate-500">
                                                                                    VAT: {tb.vat_amount} · Gross: {tb.gross_amount}
                                                                                </div>
                                                                            )}
                                                                        </td>
                                                                        <td className="py-2 font-mono">
                                                                            {inv.status} {inv.is_sandbox ? '(sandbox)' : ''}
                                                                        </td>
                                                                    </tr>
                                                                );
                                                            })}
                                                        </tbody>
                                                    </table>
                                                </div>
                                            )}
                                        </div>
                                    </div>
                                </div>
                            )}

                            {/* TAB 5: PLANS MANAGEMENT */}
                            {activeTab === 'plans' && (
                                <div className="dp-surface rounded-xl p-6 space-y-4">
                                    <h2 className="text-base font-bold text-slate-900">{isRtl ? 'إدارة الباقات والأسعار والحدود' : 'Manage Plans, Pricing & Quotas'}</h2>
                                    <div className="overflow-x-auto">
                                        <table className="w-full text-xs">
                                            <thead>
                                                <tr className="border-b border-slate-200 text-slate-500">
                                                    <th className="py-2 text-start">{isRtl ? 'الباقة' : 'Plan'}</th>
                                                    <th className="py-2 text-start">{isRtl ? 'السعر (SAR)' : 'Price (SAR)'}</th>
                                                    <th className="py-2 text-start">{isRtl ? 'مشاريع' : 'Projects'}</th>
                                                    <th className="py-2 text-start">RAM (MB)</th>
                                                    <th className="py-2 text-start">{isRtl ? 'التخزين (MB)' : 'Storage (MB)'}</th>
                                                    <th className="py-2 text-start">{isRtl ? 'قواعد بيانات' : 'DBs'}</th>
                                                    <th className="py-2 text-start">{isRtl ? 'مفعّلة' : 'Active'}</th>
                                                    <th className="py-2 text-start"></th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {data.plans.map((p) => {
                                                    const d = planDrafts[p.id] || {};
                                                    const setField = (k: keyof AdminPlan, v: number | boolean) =>
                                                        setPlanDrafts((prev) => ({ ...prev, [p.id]: { ...prev[p.id], [k]: v } }));
                                                    return (
                                                        <tr key={p.id} className="border-b border-slate-100">
                                                            <td className="py-2.5 font-semibold">
                                                                {isRtl ? p.name_ar : p.name_en}
                                                                <div className="text-[10px] font-mono text-slate-500">{p.code}</div>
                                                            </td>
                                                            <td className="py-2.5">
                                                                <input
                                                                    type="number"
                                                                    value={d.price_monthly_sar ?? p.price_monthly_sar}
                                                                    onChange={(e) => setField('price_monthly_sar', Number(e.target.value))}
                                                                    className="w-20 rounded border border-slate-300 px-2 py-1"
                                                                />
                                                            </td>
                                                            <td className="py-2.5">
                                                                <input
                                                                    type="number"
                                                                    value={d.max_projects ?? p.max_projects}
                                                                    onChange={(e) => setField('max_projects', Number(e.target.value))}
                                                                    className="w-16 rounded border border-slate-300 px-2 py-1"
                                                                />
                                                            </td>
                                                            <td className="py-2.5">
                                                                <input
                                                                    type="number"
                                                                    value={d.max_ram_mb ?? p.max_ram_mb}
                                                                    onChange={(e) => setField('max_ram_mb', Number(e.target.value))}
                                                                    className="w-20 rounded border border-slate-300 px-2 py-1"
                                                                />
                                                            </td>
                                                            <td className="py-2.5">
                                                                <input
                                                                    type="number"
                                                                    value={d.max_storage_mb ?? p.max_storage_mb}
                                                                    onChange={(e) => setField('max_storage_mb', Number(e.target.value))}
                                                                    className="w-24 rounded border border-slate-300 px-2 py-1"
                                                                />
                                                            </td>
                                                            <td className="py-2.5">
                                                                <input
                                                                    type="number"
                                                                    value={d.max_databases ?? p.max_databases}
                                                                    onChange={(e) => setField('max_databases', Number(e.target.value))}
                                                                    className="w-16 rounded border border-slate-300 px-2 py-1"
                                                                />
                                                            </td>
                                                            <td className="py-2.5">
                                                                <input
                                                                    type="checkbox"
                                                                    checked={Boolean(d.is_active ?? p.is_active)}
                                                                    onChange={(e) => setField('is_active', e.target.checked)}
                                                                />
                                                            </td>
                                                            <td className="py-2.5">
                                                                <button
                                                                    type="button"
                                                                    onClick={() => savePlan(p.id)}
                                                                    className="px-3 py-1 rounded bg-teal-700 text-white font-semibold hover:bg-teal-800 cursor-pointer"
                                                                >
                                                                    {isRtl ? 'حفظ' : 'Save'}
                                                                </button>
                                                            </td>
                                                        </tr>
                                                    );
                                                })}
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            )}

                            {/* TAB 6: SETTINGS & AUDIT LOG */}
                            {activeTab === 'settings' && (
                                <div className="space-y-6">
                                    {/* Paylink Payment Gateway & VAT */}
                                    <form onSubmit={saveBillingSettings} className="dp-surface rounded-xl p-6 space-y-4 text-xs">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <h2 className="text-base font-bold text-slate-900 flex items-center gap-2">
                                                <CreditCard className="w-4 h-4 text-teal-700" />
                                                <span>{isRtl ? 'إعدادات بوابة الدفع بايلينك (Paylink.sa) والضريبة' : 'Paylink.sa Payment Gateway & VAT Settings'}</span>
                                            </h2>
                                            <span className="px-2.5 py-1 rounded bg-slate-100 text-slate-700 font-mono text-[11px]" dir="ltr">
                                                Webhook: {data.billing_settings?.webhook_url}
                                            </span>
                                        </div>
                                        <div className="grid sm:grid-cols-2 lg:grid-cols-4 gap-3">
                                            <div>
                                                <label className="block font-semibold mb-1">{isRtl ? 'وضع الفوترة' : 'Billing Mode'}</label>
                                                <select
                                                    value={billMode}
                                                    onChange={(e) => setBillMode(e.target.value as 'sandbox' | 'paylink' | 'stripe')}
                                                    className="w-full rounded border border-slate-300 px-2.5 py-1.5 bg-white"
                                                >
                                                    <option value="sandbox">{isRtl ? 'تجريبي (Sandbox)' : 'Sandbox'}</option>
                                                    <option value="paylink">{isRtl ? 'بايلينك (Paylink.sa)' : 'Paylink.sa'}</option>
                                                    <option value="stripe">Stripe</option>
                                                </select>
                                            </div>
                                            <div>
                                                <label className="block font-semibold mb-1">{isRtl ? 'بيئة Paylink' : 'Paylink Environment'}</label>
                                                <select
                                                    value={plEnv}
                                                    onChange={(e) => setPlEnv(e.target.value as 'test' | 'production')}
                                                    className="w-full rounded border border-slate-300 px-2.5 py-1.5 bg-white"
                                                >
                                                    <option value="test">{isRtl ? 'اختبار (restpilot.paylink.sa)' : 'Test (restpilot)'}</option>
                                                    <option value="production">{isRtl ? 'إنتاج حي (restapi.paylink.sa)' : 'Production (restapi)'}</option>
                                                </select>
                                            </div>
                                            <div>
                                                <label className="block font-semibold mb-1">{isRtl ? 'نسبة الضريبة (0.15 = 15%)' : 'VAT Rate (0.15 = 15%)'}</label>
                                                <input
                                                    type="number"
                                                    step="0.01"
                                                    min="0"
                                                    max="1"
                                                    dir="ltr"
                                                    value={billVatRate}
                                                    onChange={(e) => setBillVatRate(e.target.value)}
                                                    className="w-full rounded border border-slate-300 px-2.5 py-1.5 font-mono"
                                                />
                                            </div>
                                            <div>
                                                <label className="block font-semibold mb-1">Paylink API ID</label>
                                                <input
                                                    type="text"
                                                    dir="ltr"
                                                    placeholder="APP_ID_..."
                                                    value={plApiId}
                                                    onChange={(e) => setPlApiId(e.target.value)}
                                                    className="w-full rounded border border-slate-300 px-2.5 py-1.5 font-mono"
                                                />
                                            </div>
                                        </div>
                                        <div className="grid sm:grid-cols-3 gap-3">
                                            <div>
                                                <label className="block font-semibold mb-1">
                                                    Paylink Secret Key {data.billing_settings?.has_paylink_secret_key ? '· Stored' : ''}
                                                </label>
                                                <input
                                                    type="password"
                                                    dir="ltr"
                                                    placeholder="••••••••"
                                                    value={plSecretKey}
                                                    onChange={(e) => setPlSecretKey(e.target.value)}
                                                    className="w-full rounded border border-slate-300 px-2.5 py-1.5 font-mono"
                                                />
                                            </div>
                                            <div>
                                                <label className="block font-semibold mb-1">
                                                    Webhook Token / Secret {data.billing_settings?.has_paylink_webhook_secret ? '· Stored' : ''}
                                                </label>
                                                <input
                                                    type="password"
                                                    dir="ltr"
                                                    placeholder="••••••••"
                                                    value={plWebhookSecret}
                                                    onChange={(e) => setPlWebhookSecret(e.target.value)}
                                                    className="w-full rounded border border-slate-300 px-2.5 py-1.5 font-mono"
                                                />
                                            </div>
                                            <div>
                                                <label className="block font-semibold mb-1">{isRtl ? 'رابط API مخصص (اختياري)' : 'Custom Base URL (optional)'}</label>
                                                <input
                                                    type="url"
                                                    dir="ltr"
                                                    placeholder="https://restapi.paylink.sa"
                                                    value={plBaseUrl}
                                                    onChange={(e) => setPlBaseUrl(e.target.value)}
                                                    className="w-full rounded border border-slate-300 px-2.5 py-1.5 font-mono"
                                                />
                                            </div>
                                        </div>
                                        <button type="submit" className="px-4 py-2 rounded-lg dp-btn-primary font-semibold cursor-pointer">
                                            {isRtl ? 'حفظ إعدادات بايلينك والضريبة' : 'Save Paylink & VAT Settings'}
                                        </button>
                                    </form>

                                    {/* Email (Resend SMTP) & Platform / Domains / ACME */}
                                    <div className="grid md:grid-cols-2 gap-6">
                                        <form onSubmit={saveMailSettings} className="dp-surface rounded-xl p-6 space-y-3 text-xs">
                                            <h2 className="text-base font-bold text-slate-900">
                                                {isRtl ? 'إعدادات البريد الإلكتروني (Resend / SMTP)' : 'Email Settings (Resend / SMTP)'}
                                            </h2>
                                            <div className="grid sm:grid-cols-2 gap-2.5">
                                                <div>
                                                    <label className="block font-semibold mb-1">{isRtl ? 'الوضع' : 'Mailer'}</label>
                                                    <select
                                                        value={mailMailer}
                                                        onChange={(e) => setMailMailer(e.target.value as 'log' | 'smtp')}
                                                        className="w-full rounded border border-slate-300 px-2.5 py-1.5 bg-white"
                                                    >
                                                        <option value="log">Log Only</option>
                                                        <option value="smtp">SMTP (Resend / Custom)</option>
                                                    </select>
                                                </div>
                                                <div>
                                                    <label className="block font-semibold mb-1">Host</label>
                                                    <input
                                                        type="text"
                                                        dir="ltr"
                                                        value={mailHost}
                                                        onChange={(e) => setMailHost(e.target.value)}
                                                        className="w-full rounded border border-slate-300 px-2.5 py-1.5 font-mono"
                                                    />
                                                </div>
                                                <div>
                                                    <label className="block font-semibold mb-1">Port</label>
                                                    <input
                                                        type="number"
                                                        dir="ltr"
                                                        value={mailPort}
                                                        onChange={(e) => setMailPort(e.target.value)}
                                                        className="w-full rounded border border-slate-300 px-2.5 py-1.5 font-mono"
                                                    />
                                                </div>
                                                <div>
                                                    <label className="block font-semibold mb-1">Username</label>
                                                    <input
                                                        type="text"
                                                        dir="ltr"
                                                        value={mailUsername}
                                                        onChange={(e) => setMailUsername(e.target.value)}
                                                        className="w-full rounded border border-slate-300 px-2.5 py-1.5 font-mono"
                                                    />
                                                </div>
                                                <div>
                                                    <label className="block font-semibold mb-1">
                                                        API Key / Password {data.mail_settings?.has_password ? '· Stored' : ''}
                                                    </label>
                                                    <input
                                                        type="password"
                                                        dir="ltr"
                                                        placeholder="re_••••••••"
                                                        value={mailPassword}
                                                        onChange={(e) => setMailPassword(e.target.value)}
                                                        className="w-full rounded border border-slate-300 px-2.5 py-1.5 font-mono"
                                                    />
                                                </div>
                                                <div>
                                                    <label className="block font-semibold mb-1">From Address</label>
                                                    <input
                                                        type="email"
                                                        dir="ltr"
                                                        value={mailFromAddress}
                                                        onChange={(e) => setMailFromAddress(e.target.value)}
                                                        className="w-full rounded border border-slate-300 px-2.5 py-1.5 font-mono"
                                                    />
                                                </div>
                                            </div>
                                            <div>
                                                <label className="block font-semibold mb-1">From Name</label>
                                                <input
                                                    type="text"
                                                    value={mailFromName}
                                                    onChange={(e) => setMailFromName(e.target.value)}
                                                    className="w-full rounded border border-slate-300 px-2.5 py-1.5"
                                                />
                                            </div>
                                            <button type="submit" className="px-4 py-2 rounded-lg dp-btn-primary font-semibold cursor-pointer">
                                                {isRtl ? 'حفظ إعدادات البريد' : 'Save Email Settings'}
                                            </button>
                                        </form>

                                        <form onSubmit={savePlatformSettings} className="dp-surface rounded-xl p-6 space-y-3 text-xs">
                                            <h2 className="text-base font-bold text-slate-900">
                                                {isRtl ? 'إعدادات المنصة والنطاقات وشهادات SSL' : 'Platform Identity, Domains & ACME SSL'}
                                            </h2>
                                            <div className="grid sm:grid-cols-2 gap-2.5">
                                                <div>
                                                    <label className="block font-semibold mb-1">{isRtl ? 'اسم المنصة' : 'Platform Name'}</label>
                                                    <input
                                                        type="text"
                                                        value={platName}
                                                        onChange={(e) => setPlatName(e.target.value)}
                                                        className="w-full rounded border border-slate-300 px-2.5 py-1.5"
                                                    />
                                                </div>
                                                <div>
                                                    <label className="block font-semibold mb-1">{isRtl ? 'نطاق التطبيقات' : 'Apps Base Domain'}</label>
                                                    <input
                                                        type="text"
                                                        dir="ltr"
                                                        value={platAppsDomain}
                                                        onChange={(e) => setPlatAppsDomain(e.target.value)}
                                                        className="w-full rounded border border-slate-300 px-2.5 py-1.5 font-mono"
                                                    />
                                                </div>
                                                <div>
                                                    <label className="block font-semibold mb-1">DNS Mode</label>
                                                    <select
                                                        value={platDnsMode}
                                                        onChange={(e) => setPlatDnsMode(e.target.value as 'sandbox' | 'native_dns')}
                                                        className="w-full rounded border border-slate-300 px-2.5 py-1.5 bg-white"
                                                    >
                                                        <option value="sandbox">Sandbox</option>
                                                        <option value="native_dns">Native DNS</option>
                                                    </select>
                                                </div>
                                                <div>
                                                    <label className="block font-semibold mb-1">ACME SSL Mode</label>
                                                    <select
                                                        value={platAcmeMode}
                                                        onChange={(e) => setPlatAcmeMode(e.target.value as 'sandbox' | 'webhook')}
                                                        className="w-full rounded border border-slate-300 px-2.5 py-1.5 bg-white"
                                                    >
                                                        <option value="sandbox">Sandbox</option>
                                                        <option value="webhook">Webhook</option>
                                                    </select>
                                                </div>
                                                <div>
                                                    <label className="block font-semibold mb-1">ACME Email</label>
                                                    <input
                                                        type="email"
                                                        dir="ltr"
                                                        value={platAcmeEmail}
                                                        onChange={(e) => setPlatAcmeEmail(e.target.value)}
                                                        className="w-full rounded border border-slate-300 px-2.5 py-1.5 font-mono"
                                                    />
                                                </div>
                                                <div>
                                                    <label className="block font-semibold mb-1">
                                                        ACME Secret {data.platform_settings?.has_acme_webhook_secret ? '· Stored' : ''}
                                                    </label>
                                                    <input
                                                        type="password"
                                                        dir="ltr"
                                                        placeholder="••••••••"
                                                        value={platAcmeWebhookSecret}
                                                        onChange={(e) => setPlatAcmeWebhookSecret(e.target.value)}
                                                        className="w-full rounded border border-slate-300 px-2.5 py-1.5 font-mono"
                                                    />
                                                </div>
                                            </div>
                                            <div>
                                                <label className="block font-semibold mb-1">ACME Webhook URL</label>
                                                <input
                                                    type="url"
                                                    dir="ltr"
                                                    value={platAcmeWebhookUrl}
                                                    onChange={(e) => setPlatAcmeWebhookUrl(e.target.value)}
                                                    className="w-full rounded border border-slate-300 px-2.5 py-1.5 font-mono"
                                                />
                                            </div>
                                            <label className="inline-flex items-center gap-2 cursor-pointer">
                                                <input
                                                    type="checkbox"
                                                    checked={platShowBanner}
                                                    onChange={(e) => setPlatShowBanner(e.target.checked)}
                                                />
                                                <span>{isRtl ? 'إظهار شريط الحالة العلوي (Sandbox Banner)' : 'Show top environment banner'}</span>
                                            </label>
                                            <div>
                                                <button type="submit" className="px-4 py-2 rounded-lg dp-btn-primary font-semibold cursor-pointer">
                                                    {isRtl ? 'حفظ إعدادات المنصة' : 'Save Platform Settings'}
                                                </button>
                                            </div>
                                        </form>
                                    </div>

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
                                            <div className="flex flex-wrap gap-2 pt-2">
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
                                                    {isRtl ? 'خاص بالمشغل فقط (موصى به)' : 'Operator-Only (Locked)'}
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
                                                    {isRtl ? 'تسجيل مفتوح (SaaS / تطوير)' : 'Public Registration'}
                                                </button>
                                            </div>
                                        </div>
                                    </div>

                                    <div className="dp-surface rounded-xl p-6">
                                        <h2 className="text-base font-bold text-slate-900 mb-3">{isRtl ? 'سجل التدقيق الأمني المنقح' : 'Redacted Security Audit Trail'}</h2>
                                        <div className="overflow-x-auto max-h-96 overflow-y-auto">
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
                                                            <td className="py-2 text-slate-500" dir="ltr">{log.created_at}</td>
                                                        </tr>
                                                    ))}
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            )}
                        </>
                    )
                )}
            </div>
        </AppLayout>
    );
}
