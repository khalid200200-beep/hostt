import React from 'react';
import { Head, usePage } from '@inertiajs/react';
import { AppLayout } from '../Layouts/AppLayout';
import { SharedPageProps } from '../types/deploypilot';

export default function Terms() {
    const { props } = usePage<SharedPageProps>();
    const isRtl = (props.locale || 'ar') === 'ar';

    return (
        <AppLayout>
            <Head title={isRtl ? 'الشروط والأحكام — DeployPilot' : 'Terms of Service — DeployPilot'} />
            <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-12">
                <div className="dp-surface rounded-2xl p-8 space-y-6 text-sm text-slate-700 leading-relaxed">
                    <h1 className="text-2xl font-bold text-slate-900">
                        {isRtl ? 'الشروط والأحكام وسياسة الاستخدام المقبول' : 'Terms of Service & Acceptable Use'}
                    </h1>
                    <section className="space-y-2">
                        <h2 className="text-base font-bold text-slate-900">{isRtl ? '1. نطاق الخدمة' : '1. Service Scope'}</h2>
                        <p>
                            {isRtl
                                ? 'توفّر منصة DeployPilot بيئة استضافة ونشر مدارة للمشاريع البرمجية عبر حاويات معزولة مع فحص أمني آلي للحزم المرفوعة.'
                                : 'DeployPilot provides managed application hosting and deployment inside isolated containers with automated security scanning.'}
                        </p>
                    </section>
                    <section className="space-y-2">
                        <h2 className="text-base font-bold text-slate-900">{isRtl ? '2. الاستخدام المقبول' : '2. Acceptable Use'}</h2>
                        <p>
                            {isRtl
                                ? 'يُمنع رفع أو تشغيل أي برمجيات ضارة، تعدين عملات رقمية، هجمات حجب خدمة، تصيد، أو محتوى يخالف الأنظمة المعمول بها في المملكة العربية السعودية.'
                                : 'Hosting malware, cryptominers, DoS tooling, phishing pages, or content violating applicable laws is strictly prohibited.'}
                        </p>
                    </section>
                    <section className="space-y-2">
                        <h2 className="text-base font-bold text-slate-900">{isRtl ? '3. الاشتراكات والدفع والضريبة' : '3. Billing, Subscriptions & VAT'}</h2>
                        <p>
                            {isRtl
                                ? 'تُعرض أسعار الباقات بالريال السعودي (SAR) وتخضع لضريبة القيمة المضافة المطبقة (15% VAT). يتم تفعيل الاشتراك فقط بعد تأكيد الدفع من بوابة الدفع المعتمدة.'
                                : 'Plan pricing is billed in Saudi Riyals (SAR) and subject to applicable 15% VAT. Subscriptions activate strictly upon verified payment webhook confirmation.'}
                        </p>
                    </section>
                    <section className="space-y-2">
                        <h2 className="text-base font-bold text-slate-900">{isRtl ? '4. الإلغاء والاسترداد' : '4. Cancellation & Refunds'}</h2>
                        <p>
                            {isRtl
                                ? 'يمكن إلغاء الاشتراك في أي وقت قبل موعد التجديد التالي، وتبقى بيانات المشروع قابلة للتصدير خلال فترة السماح قبل الحذف النهائي.'
                                : 'Subscriptions may be cancelled prior to the next renewal cycle. Project data remains exportable during the grace period prior to permanent deletion.'}
                        </p>
                    </section>
                </div>
            </div>
        </AppLayout>
    );
}
