import { Link } from '@inertiajs/react';
import { AlertCircle } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { cn } from '@/lib/utils';

type MetricTone = 'green' | 'blue' | 'amber' | 'teal' | 'purple' | 'neutral' | 'red' | 'muted';

const cardToneClass: Record<MetricTone, string> = {
    green: 'border-emerald-200 bg-emerald-50/75 dark:border-emerald-900/60 dark:bg-emerald-950/35',
    blue: 'border-blue-200 bg-blue-50/75 dark:border-blue-900/60 dark:bg-blue-950/35',
    amber: 'border-amber-200 bg-amber-50/75 dark:border-amber-900/60 dark:bg-amber-950/35',
    teal: 'border-teal-200 bg-teal-50/75 dark:border-teal-900/60 dark:bg-teal-950/35',
    purple: 'border-purple-200 bg-purple-50/75 dark:border-purple-900/60 dark:bg-purple-950/35',
    neutral: 'border-border bg-card',
    red: 'border-red-200 bg-red-50/75 dark:border-red-900/60 dark:bg-red-950/35',
    muted: 'border-slate-200 bg-slate-50/80 dark:border-slate-800 dark:bg-slate-900/50',
};

const valueToneClass: Record<MetricTone, string> = {
    green: 'text-emerald-700 dark:text-emerald-400',
    blue: 'text-blue-700 dark:text-blue-400',
    amber: 'text-amber-700 dark:text-amber-400',
    teal: 'text-teal-700 dark:text-teal-400',
    purple: 'text-purple-700 dark:text-purple-400',
    neutral: 'text-foreground',
    red: 'text-red-700 dark:text-red-400',
    muted: 'text-muted-foreground',
};

const iconToneClass: Record<MetricTone, string> = {
    green: 'bg-emerald-100/90 text-emerald-700 dark:bg-emerald-900/60 dark:text-emerald-300',
    blue: 'bg-blue-100/90 text-blue-700 dark:bg-blue-900/60 dark:text-blue-300',
    amber: 'bg-amber-100/90 text-amber-700 dark:bg-amber-900/60 dark:text-amber-300',
    teal: 'bg-teal-100/90 text-teal-700 dark:bg-teal-900/60 dark:text-teal-300',
    purple: 'bg-purple-100/90 text-purple-700 dark:bg-purple-900/60 dark:text-purple-300',
    neutral: 'bg-muted text-muted-foreground',
    red: 'bg-red-100/90 text-red-700 dark:bg-red-900/60 dark:text-red-300',
    muted: 'bg-slate-200/70 text-slate-600 dark:bg-slate-800 dark:text-slate-400',
};

type MetricCardProps = {
    label: string;
    value: ReactNode;
    hint?: string;
    tooltip?: string;
    icon?: LucideIcon;
    tone?: MetricTone;
    className?: string;
    /** When set, the whole card is an Inertia link. Omit to keep a static card. */
    href?: string;
};

export function MetricCard({
    label,
    value,
    hint,
    tooltip,
    icon: Icon,
    tone = 'neutral',
    className,
    href,
}: MetricCardProps) {
    const cardClass = cn(
        'flex h-full flex-col justify-between rounded-lg border px-3.5 py-2.5 shadow-none',
        cardToneClass[tone],
        href &&
            'cursor-pointer outline-none transition-colors hover:brightness-[0.98] focus-visible:ring-2 focus-visible:ring-ring',
        className,
    );
    const body = (
        <div className="flex items-start justify-between gap-2.5">
            <div className="min-w-0 flex-1 space-y-0.5">
                <p className="flex items-center gap-1 whitespace-nowrap text-xs font-medium text-muted-foreground">
                    <span className="truncate">{label}</span>
                    {tooltip ? (
                        <Tooltip>
                            <TooltipTrigger asChild>
                                <span
                                    tabIndex={0}
                                    aria-label={tooltip}
                                    onClick={(e) => e.preventDefault()}
                                    className="inline-flex shrink-0 cursor-help items-center text-muted-foreground/80 hover:text-foreground focus:outline-none"
                                >
                                    <AlertCircle className="size-3.5" />
                                </span>
                            </TooltipTrigger>
                            <TooltipContent className="max-w-xs border border-border bg-popover px-2.5 py-1.5 text-xs text-popover-foreground shadow-md">
                                {tooltip}
                            </TooltipContent>
                        </Tooltip>
                    ) : null}
                </p>
                <p
                    className={cn(
                        'whitespace-nowrap text-lg leading-7 font-semibold tracking-tight tabular-nums',
                        valueToneClass[tone],
                    )}
                >
                    {value}
                </p>
                {hint ? (
                    <p className="truncate text-[11px] text-muted-foreground">
                        {hint}
                    </p>
                ) : null}
            </div>
            {Icon ? (
                <span
                    className={cn(
                        'inline-flex size-8 shrink-0 items-center justify-center rounded-lg',
                        iconToneClass[tone],
                    )}
                >
                    <Icon className="size-[18px]" aria-hidden />
                </span>
            ) : null}
        </div>
    );

    if (href) {
        return (
            <Link href={href} className={cardClass}>
                {body}
            </Link>
        );
    }

    return <div className={cardClass}>{body}</div>;
}
