import type { ReactNode } from 'react';
import { PageHeaderBackActions } from '@/components/app-back-button';
import { cn } from '@/lib/utils';

type SectionAccent = 'booking' | 'parties' | 'goods' | 'charges' | 'shipment';

const headClass: Record<SectionAccent, string> = {
    booking: 'bg-[#2D8CFF]/8',
    parties: 'bg-[#2FB36F]/8',
    goods: 'bg-muted/40',
    charges: 'bg-orange-500/8',
    shipment: 'bg-muted/40',
};

const stepClass: Record<SectionAccent, string> = {
    booking: 'bg-[#2D8CFF]',
    parties: 'bg-[#2FB36F]',
    goods: 'bg-slate-500',
    charges: 'bg-orange-500',
    shipment: 'bg-slate-500',
};

/** Gives plain labels the same height and gap as a searchable select's label row. */
const FIELD_LABEL_CLASS =
    '[&_.space-y-1>[data-slot=label]]:mb-2 [&_.space-y-1>[data-slot=label]]:block [&_.space-y-1>[data-slot=label]]:leading-5';

export function PartloadBiltyFormPage({
    title,
    subtitle,
    backHref,
    backLabel = 'Back',
    actions,
    children,
}: {
    title: string;
    subtitle?: string;
    backHref?: string;
    backLabel?: string;
    actions?: ReactNode;
    children: ReactNode;
}) {
    return (
        <div className="mx-auto w-full max-w-[1600px] min-w-0 space-y-3 px-3 pt-3 pb-6 sm:px-4">
            <div className="app-page-header items-center!">
                <div className="min-w-0 space-y-1">
                    <h1 className="text-lg font-semibold tracking-tight sm:text-xl">
                        {title}
                    </h1>
                    {subtitle ? (
                        <p className="text-sm text-muted-foreground">
                            {subtitle}
                        </p>
                    ) : null}
                </div>
                {actions || backHref ? (
                    <div className="app-page-header__actions">
                        <PageHeaderBackActions
                            actions={actions}
                            backHref={backHref}
                            backLabel={backLabel}
                            nativeBack
                        />
                    </div>
                ) : null}
            </div>
            {children}
        </div>
    );
}

export function PartloadBiltyFormSection({
    step,
    title,
    description,
    accent,
    headRight,
    children,
    className,
}: {
    step: number;
    title: string;
    description?: string;
    accent: SectionAccent;
    headRight?: ReactNode;
    children: ReactNode;
    className?: string;
}) {
    return (
        <section
            className={cn(
                'overflow-hidden rounded-xl border border-border bg-card shadow-xs',
                className,
            )}
        >
            <header
                className={cn(
                    'flex min-h-12 flex-col gap-3 border-b border-border px-3 py-2 sm:flex-row sm:items-center sm:justify-between sm:px-4',
                    headClass[accent],
                )}
            >
                <div className="flex min-w-0 items-center gap-3">
                    <span
                        className={cn(
                            'flex size-7 shrink-0 items-center justify-center rounded-full text-xs font-bold text-white tabular-nums',
                            stepClass[accent],
                        )}
                        aria-hidden
                    >
                        {step}
                    </span>
                    <div>
                        <h2 className="text-sm font-semibold tracking-tight">
                            {title}
                        </h2>
                        {description ? (
                            <p className="mt-0.5 text-xs text-muted-foreground">
                                {description}
                            </p>
                        ) : null}
                    </div>
                </div>
                {headRight ? <div className="shrink-0">{headRight}</div> : null}
            </header>
            <div className={cn('space-y-3 p-3 sm:p-4', FIELD_LABEL_CLASS)}>
                {children}
            </div>
        </section>
    );
}

export function PartloadBiltySubPanel({
    title,
    description,
    action,
    children,
}: {
    title: string;
    description?: string;
    action?: ReactNode;
    children: ReactNode;
}) {
    return (
        <div className="rounded-lg border border-border/80 bg-muted/10">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border/60 px-3 py-2">
                <div>
                    <div className="text-xs font-semibold text-foreground">
                        {title}
                    </div>
                    {description ? (
                        <p className="text-[11px] text-muted-foreground">
                            {description}
                        </p>
                    ) : null}
                </div>
                {action}
            </div>
            <div className="p-3">{children}</div>
        </div>
    );
}

export function PartloadPartyMeta({
    items,
}: {
    items: Array<{ label: string; value: string }>;
}) {
    return (
        <dl className="mt-2 grid grid-cols-2 gap-x-3 gap-y-1.5 rounded-md border border-dashed border-border/70 bg-muted/20 px-2.5 py-2 text-[11px]">
            {items.map((item) => (
                <div key={item.label} className="min-w-0">
                    <dt className="text-muted-foreground">{item.label}</dt>
                    <dd className="truncate font-medium text-foreground">
                        {item.value || '—'}
                    </dd>
                </div>
            ))}
        </dl>
    );
}

export function PartloadBiltyFormActions({
    children,
}: {
    children: ReactNode;
}) {
    return (
        <div className="flex flex-wrap items-center justify-end gap-2 border-t border-border pt-4">
            {children}
        </div>
    );
}
