import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

type SectionAccent = 'booking' | 'parties' | 'goods' | 'charges' | 'shipment';

const accentClass: Record<SectionAccent, string> = {
    booking: 'border-l-[#2D8CFF]',
    parties: 'border-l-[#2FB36F]',
    goods: 'border-l-border',
    charges: 'border-l-orange-500',
    shipment: 'border-l-muted-foreground/60',
};

const stepClass: Record<SectionAccent, string> = {
    booking: 'bg-[#2D8CFF]/15 text-[#2D8CFF]',
    parties: 'bg-[#2FB36F]/15 text-[#2FB36F]',
    goods: 'bg-muted text-muted-foreground',
    charges: 'bg-orange-500/15 text-orange-700 dark:text-orange-400',
    shipment: 'bg-muted text-muted-foreground',
};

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
        <div className="w-full min-w-0 space-y-4 pb-8">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0 space-y-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <h1 className="text-lg font-semibold tracking-tight sm:text-xl">
                            {title}
                        </h1>
                        {backHref ? (
                            <Button
                                variant="outline"
                                size="sm"
                                className="h-8"
                                asChild
                            >
                                <a href={backHref}>← {backLabel}</a>
                            </Button>
                        ) : null}
                    </div>
                    {subtitle ? (
                        <p className="text-sm text-muted-foreground">
                            {subtitle}
                        </p>
                    ) : null}
                </div>
                {actions ? (
                    <div className="flex flex-wrap items-center gap-2">
                        {actions}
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
                'border-l-4',
                accentClass[accent],
                className,
            )}
        >
            <header className="flex flex-col gap-3 border-b border-border bg-muted/20 px-3 py-3 sm:flex-row sm:items-start sm:justify-between sm:px-4">
                <div className="flex min-w-0 items-start gap-3">
                    <span
                        className={cn(
                            'flex size-8 shrink-0 items-center justify-center rounded-full text-sm font-bold tabular-nums',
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
                {headRight ? (
                    <div className="shrink-0 sm:pt-0.5">{headRight}</div>
                ) : null}
            </header>
            <div className="space-y-3 p-3 sm:p-4">{children}</div>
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
