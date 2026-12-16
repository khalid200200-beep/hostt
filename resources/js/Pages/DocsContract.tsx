import React from 'react';
import { Head, usePage } from '@inertiajs/react';
import { AppLayout } from '../Layouts/AppLayout';
import { SharedPageProps } from '../types/deploypilot';

interface Props {
    manifestSchemaJson: string;
    openapiPreview: string;
}

export default function DocsContract({ manifestSchemaJson, openapiPreview }: Props) {
    const { props } = usePage<SharedPageProps>();
    const isRtl = (props.locale || 'ar') === 'ar';

    return (
        <AppLayout>
            <Head title={isRtl ? 'توثيق عقد OpenAPI و Manifest Schema' : 'OpenAPI 3.1 & Manifest Schema Contract'} />
            <div className="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-10 space-y-8">
                <div>
                    <h1 className="text-2xl font-bold text-slate-900">
                        {isRtl ? 'عقود API الرسمية ومخطط deploypilot.json' : 'Official API v1 Contract & deploypilot.json Schema'}
                    </h1>
                    <p className="text-sm text-slate-600 mt-1">
                        {isRtl
                            ? 'يستخدم الوكيل البرمجي هذه العقود للاقتران لمرة واحدة، فحص المشروع، ورفع الأرشيف النظيف دون صلاحيات shell أو مفاتيح دائمة.'
                            : 'Coding agents use these machine-readable contracts for one-time pairing, manifest validation, and quarantined uploads.'}
                    </p>
                </div>

                <div className="dp-surface rounded-xl p-6 space-y-3">
                    <div className="flex items-center justify-between">
                        <h2 className="font-bold text-base text-slate-900">contracts/manifest.schema.json</h2>
                        <a href="/contracts/manifest.schema.json" target="_blank" rel="noreferrer" className="text-xs font-medium text-teal-700 underline">
                            Raw JSON
                        </a>
                    </div>
                    <pre dir="ltr" className="bg-slate-900 text-slate-100 rounded-lg p-4 text-xs overflow-x-auto max-h-80">
                        {manifestSchemaJson}
                    </pre>
                </div>

                <div className="dp-surface rounded-xl p-6 space-y-3">
                    <div className="flex items-center justify-between">
                        <h2 className="font-bold text-base text-slate-900">contracts/openapi.yaml (OpenAPI 3.1.0)</h2>
                        <a href="/contracts/openapi.yaml" target="_blank" rel="noreferrer" className="text-xs font-medium text-teal-700 underline">
                            Raw YAML
                        </a>
                    </div>
                    <pre dir="ltr" className="bg-slate-900 text-slate-100 rounded-lg p-4 text-xs overflow-x-auto max-h-96">
                        {openapiPreview}
                    </pre>
                </div>
            </div>
        </AppLayout>
    );
}
