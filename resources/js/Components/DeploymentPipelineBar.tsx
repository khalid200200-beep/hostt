import React from 'react';
import { Locale, UiMode } from '../types/deploypilot';
import { formatDeploymentState } from '../i18n/translations';
import { CheckCircle2, XCircle, Loader2, CircleDot } from 'lucide-react';

const ORDERED_STAGES = [
    'CREATED',
    'UPLOADING',
    'QUARANTINED',
    'VALIDATING',
    'ANALYZING',
    'READY',
    'QUEUED',
    'BUILDING',
    'SCANNING',
    'STARTING',
    'HEALTH_CHECK',
    'LIVE',
] as const;

interface Props {
    currentState: string;
    locale: Locale;
    uiMode: UiMode;
    errorMessage?: string | null;
}

export function DeploymentPipelineBar({ currentState, locale, uiMode, errorMessage }: Props) {
    const isFailed = currentState === 'FAILED';
    const isCancelled = currentState === 'CANCELLED';
    const currentIdx = ORDERED_STAGES.indexOf(currentState as (typeof ORDERED_STAGES)[number]);

    return (
        <div aria-live="polite" className="space-y-3">
            <div className="flex items-center justify-between flex-wrap gap-2">
                <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">
                    {locale === 'ar' ? 'مسار حالة النشر الحقيقية' : 'Real Deployment State Pipeline'}
                </span>
                <span
                    className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md text-xs font-semibold ${
                        currentState === 'LIVE'
                            ? 'bg-emerald-100 text-emerald-900'
                            : isFailed
                              ? 'bg-red-100 text-red-900'
                              : isCancelled
                                ? 'bg-slate-200 text-slate-800'
                                : 'bg-amber-100 text-amber-900'
                    }`}
                >
                    {currentState === 'LIVE' ? (
                        <CheckCircle2 className="w-3.5 h-3.5" />
                    ) : isFailed ? (
                        <XCircle className="w-3.5 h-3.5" />
                    ) : (
                        <Loader2 className="w-3.5 h-3.5 animate-spin" />
                    )}
                    {formatDeploymentState(currentState, locale, uiMode)}
                </span>
            </div>

            <div className="grid grid-cols-3 sm:grid-cols-6 lg:grid-cols-12 gap-1.5">
                {ORDERED_STAGES.map((stage, idx) => {
                    const reached = currentState === 'LIVE' || (currentIdx >= 0 && idx <= currentIdx);
                    const isCurrent = stage === currentState;
                    return (
                        <div
                            key={stage}
                            className={`rounded-md px-2 py-1.5 border text-[11px] leading-tight flex flex-col justify-between ${
                                isCurrent && currentState !== 'LIVE'
                                    ? 'bg-teal-50 border-teal-500 text-teal-900 font-semibold'
                                    : reached
                                      ? 'bg-emerald-50/70 border-emerald-200 text-emerald-900'
                                      : 'bg-slate-50 border-slate-200 text-slate-400'
                            }`}
                        >
                            <div className="flex items-center justify-between gap-1 mb-1">
                                <span className="font-mono text-[10px]">{idx + 1}</span>
                                {reached ? <CheckCircle2 className="w-3 h-3 text-emerald-600" /> : <CircleDot className="w-3 h-3 opacity-40" />}
                            </div>
                            <span className="truncate" title={formatDeploymentState(stage, locale, uiMode)}>
                                {formatDeploymentState(stage, locale, uiMode)}
                            </span>
                        </div>
                    );
                })}
            </div>

            {isFailed && errorMessage && (
                <div role="alert" className="rounded-lg bg-red-50 border border-red-200 p-3 text-xs text-red-900">
                    <strong className="block mb-0.5">
                        {locale === 'ar'
                            ? 'تفسير الفشل (بقي الإصدار السابق الحي يعمل دون تأثر إن وجد):'
                            : 'Failure Explanation (Previous live release kept active if present):'}
                    </strong>
                    <span>{errorMessage}</span>
                </div>
            )}
        </div>
    );
}
