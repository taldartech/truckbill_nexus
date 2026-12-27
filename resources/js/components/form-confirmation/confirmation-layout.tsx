import { ArrowRight, TriangleAlert, type LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';
import {
    CONFIRMATION_SECTION_TONE_CLASS,
    type ConfirmationSectionTone,
} from './confirmation-theme';

/** Titled review panel; place panels in a responsive grid to avoid scrolling. */
export function ConfirmationSection({
    title,
    icon: Icon,
    tone = 'neutral',
    aside,
    className,
    children,
}: {
    title: string;
    icon?: LucideIcon;
    tone?: ConfirmationSectionTone;
    /** Right-aligned header content, e.g. a status badge. */
    aside?: ReactNode;
    className?: string;
    children: ReactNode;
}) {
    return (
        <section
            aria-label={title}
            className={cn(
                'min-w-0 space-y-2 rounded-lg border p-3',
                CONFIRMATION_SECTION_TONE_CLASS[tone],
                className,
            )}
        >
            <header className="flex flex-wrap items-center justify-between gap-2">
                <h3 className="flex items-center gap-1.5 text-xs font-semibold tracking-wide text-foreground uppercase">
                    {Icon ? (
                        <Icon
                            className="size-3.5 text-muted-foreground"
                            aria-hidden
                        />
                    ) : null}
                    {title}
                </h3>
                {aside}
            </header>
            {children}
        </section>
    );
}

export type ConfirmationInfoItem = {
    label: string;
    /** `null` / `undefined` omits the item; blank text renders an em dash. */
    value: ReactNode;
    span?: 'full';
};

const INFO_GRID_COLUMNS: Record<1 | 2 | 3 | 4, string> = {
    1: 'grid-cols-1',
    2: 'grid-cols-1 min-[420px]:grid-cols-2',
    3: 'grid-cols-1 min-[420px]:grid-cols-2 sm:grid-cols-3',
    4: 'grid-cols-1 min-[420px]:grid-cols-2 sm:grid-cols-4',
};

/** Compact multi-column label / value grid. Values wrap; critical text is never truncated. */
export function ConfirmationInfoGrid({
    items,
    columns = 2,
    compact = false,
}: {
    items: ConfirmationInfoItem[];
    columns?: 1 | 2 | 3 | 4;
    compact?: boolean;
}) {
    const visible = items.filter(
        (item) => item.value !== null && item.value !== undefined,
    );

    return (
        <dl
            className={cn(
                'grid',
                compact ? 'gap-x-3 gap-y-1' : 'gap-x-4 gap-y-2',
                INFO_GRID_COLUMNS[columns],
            )}
        >
            {visible.map((item) => (
                <div
                    key={item.label}
                    className={cn('min-w-0', item.span && 'col-span-full')}
                >
                    <dt className="text-xs text-muted-foreground">
                        {item.label}
                    </dt>
                    <dd className="text-sm font-medium break-words text-foreground">
                        {typeof item.value === 'string' &&
                        item.value.trim() === ''
                            ? '—'
                            : item.value}
                    </dd>
                </div>
            ))}
        </dl>
    );
}

/** Source → destination display for routes and stations. */
export function ConfirmationRoute({
    from,
    to,
    fromLabel = 'From',
    toLabel = 'To',
}: {
    from: string;
    to: string;
    fromLabel?: string;
    toLabel?: string;
}) {
    return (
        <div
            className="grid grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] items-center gap-2 rounded-md border border-teal-500/25 bg-teal-500/5 px-3 py-2"
            data-testid="confirmation-route"
        >
            <div className="min-w-0">
                <p className="text-xs text-muted-foreground">{fromLabel}</p>
                <p className="text-sm font-semibold break-words">
                    {from.trim() || '—'}
                </p>
            </div>
            <ArrowRight className="size-4 text-teal-600" aria-label="to" />
            <div className="min-w-0 text-right">
                <p className="text-xs text-muted-foreground">{toLabel}</p>
                <p className="text-sm font-semibold break-words">
                    {to.trim() || '—'}
                </p>
            </div>
        </div>
    );
}

const NOTICE_CLASS: Record<'info' | 'warning' | 'danger', string> = {
    info: 'border-sky-300 bg-sky-50 text-sky-950 dark:border-sky-900 dark:bg-sky-950/40 dark:text-sky-100',
    warning:
        'border-amber-500/40 bg-amber-50 text-amber-950 dark:bg-amber-950/40 dark:text-amber-100',
    danger: 'border-destructive/30 bg-destructive/5 text-foreground',
};

const NOTICE_ICON_CLASS: Record<'info' | 'warning' | 'danger', string> = {
    info: 'text-sky-600',
    warning: 'text-amber-600',
    danger: 'text-destructive',
};

/** Warnings (non-blocking), consequences (destructive) and informational notes. */
export function ConfirmationNotice({
    tone,
    title,
    items = [],
    children,
    testId,
}: {
    tone: 'info' | 'warning' | 'danger';
    title?: string;
    items?: string[];
    children?: ReactNode;
    testId?: string;
}) {
    return (
        <div
            className={cn(
                'flex gap-2.5 rounded-md border p-3 text-sm',
                NOTICE_CLASS[tone],
            )}
            role={tone === 'danger' ? 'alert' : 'status'}
            data-testid={testId}
        >
            <TriangleAlert
                className={cn(
                    'mt-0.5 size-4 shrink-0',
                    NOTICE_ICON_CLASS[tone],
                )}
                aria-hidden
            />
            <div className="min-w-0 space-y-1">
                {title ? <p className="font-semibold">{title}</p> : null}
                {items.length > 0 ? (
                    <ul className="list-disc space-y-1 pl-4">
                        {items.map((item) => (
                            <li key={item}>{item}</li>
                        ))}
                    </ul>
                ) : null}
                {children}
            </div>
        </div>
    );
}

/** Current → new status with optional effective date for status-change confirmations. */
export function ConfirmationStatusChange({
    current,
    next,
    effectiveDate,
}: {
    current: ReactNode;
    next: ReactNode;
    effectiveDate?: string;
}) {
    return (
        <div
            className="flex flex-wrap items-center gap-x-3 gap-y-2 rounded-md border border-border bg-muted/30 px-3 py-2 text-sm"
            data-testid="confirmation-status-change"
        >
            <span className="text-xs text-muted-foreground">Current</span>
            {current}
            <ArrowRight
                className="size-4 text-muted-foreground"
                aria-label="to"
            />
            <span className="text-xs text-muted-foreground">New</span>
            {next}
            {effectiveDate ? (
                <span className="ml-auto text-xs text-muted-foreground">
                    Effective{' '}
                    <span className="font-semibold text-foreground">
                        {effectiveDate}
                    </span>
                </span>
            ) : null}
        </div>
    );
}

/** Server rejection shown in the dialog's error slot; the form keeps every entered value. */
export function ConfirmationErrorSummary({
    subject,
    errors,
    outcome = 'saved',
    hint = 'Go back to edit to correct the highlighted fields.',
}: {
    /** e.g. "The Bilty" */
    subject: string;
    errors: string[];
    /** Completes "{subject} could not be …", e.g. "deleted" or "deactivated". */
    outcome?: string;
    /** Next step for the user; `null` hides it (e.g. when there is no form to edit). */
    hint?: string | null;
}) {
    return (
        <>
            <p className="font-semibold">
                {subject} could not be {outcome}.
            </p>
            {errors.length > 0 ? (
                <ul className="list-disc space-y-0.5 pl-4">
                    {errors.map((message) => (
                        <li key={message}>{message}</li>
                    ))}
                </ul>
            ) : null}
            {hint ? <p className="text-muted-foreground">{hint}</p> : null}
        </>
    );
}

/** Mandatory edit remark entered on the form, echoed in the edit confirmation. */
export function ConfirmationEditRemark({ remark }: { remark: string }) {
    return (
        <dl
            className="rounded-md border border-sky-200 bg-sky-50/60 px-3 py-2 text-sm dark:border-sky-900 dark:bg-sky-950/30"
            data-testid="confirmation-edit-remark"
        >
            <dt className="text-xs font-semibold tracking-wide text-sky-900 uppercase dark:text-sky-200">
                Edit Remark
            </dt>
            <dd className="mt-0.5 break-words text-foreground">
                {remark.trim() === '' ? '—' : remark}
            </dd>
        </dl>
    );
}
