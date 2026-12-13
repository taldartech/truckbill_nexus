import { Link } from '@inertiajs/react';
import { Package } from 'lucide-react';
import type { ReactNode } from 'react';
import { financialToneClass } from '@/lib/financial-tone';
import type { FinancialTone } from '@/lib/financial-tone';
import { cn } from '@/lib/utils';

type StepTone = 'receipt' | 'route' | 'goods' | 'optional';

const headToneClass: Record<StepTone, string> = {
    receipt: '',
    route: 'lrf-section__head--green',
    goods: 'lrf-section__head--summary',
    optional: 'lrf-section__head--plain',
};

const stepToneClass: Record<StepTone, string> = {
    receipt: '',
    route: 'lrf-step-num--green',
    goods: 'lrf-step-num--summary',
    optional: 'lrf-step-num--gray',
};

export function LrfPage({
    title,
    subtitle,
    backHref,
    backLabel = 'Back',
    actions,
    children,
    className,
}: {
    title: string;
    subtitle?: string;
    backHref?: string;
    backLabel?: string;
    actions?: ReactNode;
    children: ReactNode;
    className?: string;
}) {
    return (
        <div className={cn('lrf-page lrf-page--wide', className)}>
            <div className="lrf-page__toolbar">
                <div className="lrf-page__toolbar-left">
                    <div className="flex flex-wrap items-center gap-2">
                        <h1 className="lrf-page__toolbar-title">{title}</h1>
                        {backHref ? (
                            <Link
                                href={backHref}
                                className="lrf-toolbar-back-btn inline-flex items-center rounded-md border border-slate-300 bg-white px-2.5 text-slate-700 hover:bg-slate-50"
                            >
                                ← {backLabel}
                            </Link>
                        ) : null}
                    </div>
                    {subtitle ? (
                        <p className="lrf-page__toolbar-sub">{subtitle}</p>
                    ) : null}
                </div>
                {actions ? (
                    <div className="lrf-page__toolbar-actions">{actions}</div>
                ) : null}
            </div>
            {children}
        </div>
    );
}

export function LrfSection({
    step,
    title,
    description,
    tone,
    headRight,
    children,
    className,
    collapsible,
    defaultOpen = true,
}: {
    step: number;
    title: string;
    description?: string;
    tone: StepTone;
    headRight?: ReactNode;
    children: ReactNode;
    className?: string;
    collapsible?: boolean;
    defaultOpen?: boolean;
}) {
    if (collapsible) {
        return (
            <details
                className={cn(
                    'lrf-section lrf-section--collapsible',
                    className,
                )}
                open={defaultOpen}
            >
                <summary
                    className={cn(
                        'lrf-section__head lrf-section__head--toggle',
                        headToneClass[tone],
                    )}
                >
                    <div className="lrf-section__head-left">
                        <div
                            className={cn('lrf-step-num', stepToneClass[tone])}
                            aria-hidden
                        >
                            {step}
                        </div>
                        <div>
                            <h2 className="lrf-section__title">{title}</h2>
                            {description ? (
                                <p className="lrf-section__desc">
                                    {description}
                                </p>
                            ) : null}
                        </div>
                    </div>
                    {headRight ? (
                        <div className="lrf-section__head-right">
                            {headRight}
                        </div>
                    ) : null}
                </summary>
                <div className="lrf-section__body">{children}</div>
            </details>
        );
    }

    return (
        <section className={cn('lrf-section', className)}>
            <div className={cn('lrf-section__head', headToneClass[tone])}>
                <div className="lrf-section__head-left">
                    <div
                        className={cn('lrf-step-num', stepToneClass[tone])}
                        aria-hidden
                    >
                        {step}
                    </div>
                    <div>
                        <h2 className="lrf-section__title">{title}</h2>
                        {description ? (
                            <p className="lrf-section__desc">{description}</p>
                        ) : null}
                    </div>
                </div>
                {headRight ? (
                    <div className="lrf-section__head-right">{headRight}</div>
                ) : null}
            </div>
            <div className="lrf-section__body">{children}</div>
        </section>
    );
}

export function LrfReceiptCard({
    title,
    children,
    className,
    vehicle,
}: {
    title: string;
    children: ReactNode;
    className?: string;
    vehicle?: boolean;
}) {
    return (
        <div
            className={cn(
                'lrf-receipt-card',
                vehicle && 'lrf-receipt-card--vehicle',
                className,
            )}
        >
            <div className="lrf-receipt-card__title">{title}</div>
            {children}
        </div>
    );
}

export function LrfPartyMetaGrid({
    items,
    columns,
}: {
    items: Array<{ label: string; value: string }>;
    /** Explicit column count; defaults to 2 for 4+ items, otherwise 3. */
    columns?: 2 | 3 | 4;
}) {
    const resolvedColumns =
        columns ?? (items.length >= 4 ? 2 : items.length === 1 ? 1 : 3);

    return (
        <div className="lrf-party-meta" data-cols={resolvedColumns}>
            {items.map((item) => {
                const empty = !item.value || item.value === '—';
                return (
                    <div key={item.label} className="lrf-party-meta__item">
                        <span className="lrf-party-meta__label">
                            {item.label}
                        </span>
                        <span
                            className={cn(
                                'lrf-party-meta__value',
                                empty && 'is-empty',
                            )}
                            title={empty ? undefined : item.value}
                        >
                            {item.value || '—'}
                        </span>
                    </div>
                );
            })}
        </div>
    );
}

export function LrfRouteConnector({
    routeHint,
    ready,
}: {
    routeHint: string;
    ready?: boolean;
}) {
    return (
        <div
            className={cn('lrf-goods-lane', ready ? 'is-ready' : 'is-partial')}
            aria-hidden={false}
        >
            <div className="lrf-goods-lane__track">
                <span className="lrf-goods-lane__dot lrf-goods-lane__dot--start" />
                <span className="lrf-goods-lane__line" />
                <span className="lrf-goods-lane__cargo">
                    <Package className="size-3.5" aria-hidden />
                </span>
                <span className="lrf-goods-lane__line" />
                <span className="lrf-goods-lane__dot lrf-goods-lane__dot--end" />
            </div>
            <p className="lrf-goods-lane__label" id="lrRouteFlowLabel">
                Route
            </p>
            <p className="lrf-goods-lane__sub" id="lrRouteFlowSub">
                {routeHint}
            </p>
        </div>
    );
}

export function LrfPartyCard({
    badge,
    badgeTone = 'from',
    title,
    children,
    footer,
}: {
    /** Optional role chip. Omit when the field label already names the role. */
    badge?: string;
    badgeTone?: 'from' | 'to';
    title?: ReactNode;
    children: ReactNode;
    footer?: ReactNode;
}) {
    return (
        <div
            className={cn(
                'lrf-party-card',
                badgeTone === 'from'
                    ? 'lrf-party-card--from'
                    : 'lrf-party-card--to',
                !badge && 'lrf-party-card--no-badge',
            )}
        >
            {badge ? (
                <div
                    className={cn(
                        'lrf-party-card__badge',
                        badgeTone === 'to' && 'lrf-party-card__badge--to',
                    )}
                >
                    {badge}
                </div>
            ) : null}
            {title ? (
                <div className="lrf-party-card__title">{title}</div>
            ) : null}
            {children}
            {footer}
        </div>
    );
}

export function LrfPayPills({
    value,
    onChange,
    disabled,
    ownerUnavailable = false,
    className,
}: {
    value: 'owner' | 'agency' | '';
    onChange: (next: 'owner' | 'agency') => void;
    disabled?: boolean;
    /** The vehicle has no Truck Owner, so only Agency can be paid. */
    ownerUnavailable?: boolean;
    className?: string;
}) {
    return (
        <div
            className={cn('lrf-pay-pills', className)}
            role="group"
            aria-label="Pay to"
        >
            {(
                [
                    { id: 'owner' as const, label: 'Truck Owner' },
                    { id: 'agency' as const, label: 'Agency' },
                ] as const
            ).map((pill) => (
                <button
                    key={pill.id}
                    type="button"
                    aria-pressed={value === pill.id}
                    disabled={
                        disabled || (pill.id === 'owner' && ownerUnavailable)
                    }
                    onClick={() => onChange(pill.id)}
                    className={cn(
                        'lrf-pay-pill w-1/2',
                        value === pill.id && 'is-active',
                    )}
                >
                    {pill.label}
                </button>
            ))}
        </div>
    );
}

export function LrfInnerPanel({
    title,
    action,
    children,
}: {
    title: string;
    action?: ReactNode;
    children: ReactNode;
}) {
    return (
        <div className="lrf-inner-panel">
            <div className="lrf-inner-panel__head">
                <h3 className="lrf-inner-panel__title">{title}</h3>
                {action}
            </div>
            {children}
        </div>
    );
}

export type PayeeDeclarationMeta = {
    party_id: string;
    declaration_received: boolean | null;
};

/**
 * Pay To Owner with a Party Master declaration that is No / not submitted.
 * Prefers the live Party Master lookup for the current owner; falls back to the
 * flag delivered with the vehicle option until it has loaded.
 */
export function isOwnerDeclarationNotSubmitted({
    payeeType,
    ownerPartyId,
    vehicleFlag,
    meta,
}: {
    payeeType: string;
    ownerPartyId: string | null | undefined;
    vehicleFlag: boolean | undefined;
    meta: PayeeDeclarationMeta | null;
}): boolean {
    if (payeeType !== 'owner' || !ownerPartyId) {
        return false;
    }
    if (meta !== null && meta.party_id === ownerPartyId) {
        return meta.declaration_received !== true;
    }

    return vehicleFlag === true;
}

/** Informational, non-blocking notice shown directly under the Payee selection. */
export function LrfOwnerDeclarationWarning({ visible }: { visible: boolean }) {
    if (!visible) {
        return null;
    }

    return (
        <div
            className="rounded-md border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-xs text-amber-950"
            role="status"
            data-testid="owner-declaration-warning"
        >
            <p className="font-semibold">Declaration Not Submitted</p>
            <p className="mt-0.5">
                The selected Truck Owner has not submitted the TDS declaration.
                Applicable TDS will be deducted as per the configured TDS rules.
            </p>
        </div>
    );
}

/** Applicable TDS percentage for the selected Payee, highlighted in amber. */
export function LrfTdsBadge({
    label,
    className,
}: {
    label: string;
    className?: string;
}) {
    return (
        <div
            className={cn(
                'inline-flex h-9 shrink-0 items-center gap-1.5 rounded-md border border-amber-400/60 bg-amber-100 px-2.5 text-amber-950',
                className,
            )}
            role="status"
            aria-label={`Applicable TDS ${label}`}
            data-testid="payee-tds-badge"
        >
            <span className="text-[0.65rem] font-bold tracking-wide text-amber-800 uppercase">
                TDS
            </span>
            <span className="text-sm font-bold">{label}</span>
        </div>
    );
}

export function LrfDriverTdsSummary({
    driverName,
    tdsLabel,
}: {
    driverName: string | null | undefined;
    tdsLabel: string;
}) {
    return (
        <div
            className="lrf-truck-summary lrf-truck-summary--field"
            role="status"
        >
            {driverName ? (
                <>
                    <span className="lrf-truck-summary__item">
                        <span className="lrf-truck-summary__k">Driver</span>
                        <span className="lrf-truck-summary__v">
                            {driverName}
                        </span>
                    </span>
                    <span className="lrf-truck-summary__sep" aria-hidden>
                        ·
                    </span>
                </>
            ) : null}
            <span className="lrf-truck-summary__item">
                <span className="lrf-truck-summary__k">TDS</span>
                <span className="lrf-truck-summary__v">{tdsLabel}</span>
            </span>
        </div>
    );
}

export function LrfSummaryMetrics({
    items,
    className,
}: {
    items: Array<{
        name: string;
        value: string;
        hero?: boolean;
        tone?: FinancialTone;
        /** Tints the whole card in its tone, not just the value. */
        tinted?: boolean;
        testId?: string;
    }>;
    className?: string;
}) {
    return (
        <div className={cn('lrf-summary-metrics', className)}>
            {items.map((item) => (
                <div
                    key={item.name}
                    data-testid={item.testId}
                    className={cn(
                        'lrf-metric',
                        item.hero && 'lrf-metric--hero',
                        item.tinted &&
                            item.tone &&
                            `lrf-metric--tinted-${item.tone}`,
                    )}
                >
                    <div>
                        <span className="lrf-metric__name">{item.name}</span>
                        <span
                            className={cn(
                                'lrf-metric__val',
                                item.tone && financialToneClass[item.tone],
                            )}
                        >
                            {item.value}
                        </span>
                    </div>
                </div>
            ))}
        </div>
    );
}

export function LrfActions({ children }: { children: ReactNode }) {
    return <div className="lrf-actions">{children}</div>;
}

export function LrfLinkedHero({
    biltyNumber,
    routeFrom,
    routeTo,
    payeeChip,
    kpis,
    parties,
    vehicleRoute,
}: {
    biltyNumber: string;
    routeFrom: string;
    routeTo: string;
    payeeChip?: string | null;
    kpis: Array<{ label: string; value: ReactNode; accent?: boolean }>;
    parties: Array<{ label: string; value: ReactNode }>;
    vehicleRoute: Array<{ label: string; value: ReactNode }>;
}) {
    return (
        <div className="lrf-section lrf-linked">
            <div className="lrf-linked__head">
                <div className="lrf-linked__head-main">
                    <div className="lrf-linked__eyebrow">Linked Bilty</div>
                    <div className="lrf-linked__title-row">
                        <span className="lrf-linked__lr">{biltyNumber}</span>
                        {payeeChip ? (
                            <span className="lrf-chip lrf-chip--info">
                                {payeeChip}
                            </span>
                        ) : null}
                    </div>
                </div>
                <div className="lrf-linked__route-pill" title="Route">
                    <span>{routeFrom}</span>
                    <span aria-hidden>→</span>
                    <span>{routeTo}</span>
                </div>
            </div>
            <div className="lrf-section__body">
                <div className="lrf-linked__kpis">
                    {kpis.map((kpi) => (
                        <div
                            key={kpi.label}
                            className={cn(
                                'lrf-linked__kpi',
                                kpi.accent && 'lrf-linked__kpi--accent',
                            )}
                        >
                            <span className="lrf-linked__kpi-label">
                                {kpi.label}
                            </span>
                            <span className="lrf-linked__kpi-value">
                                {kpi.value}
                            </span>
                        </div>
                    ))}
                </div>
                <div className="lrf-linked__panels">
                    <div className="lrf-linked__panel">
                        <div className="lrf-linked__panel-title">Parties</div>
                        <div className="lrf-linked__facts">
                            {parties.map((fact) => (
                                <div
                                    key={fact.label}
                                    className="lrf-linked__fact"
                                >
                                    <span className="lrf-linked__fact-label">
                                        {fact.label}
                                    </span>
                                    <span className="lrf-linked__fact-value">
                                        {fact.value}
                                    </span>
                                </div>
                            ))}
                        </div>
                    </div>
                    <div className="lrf-linked__panel">
                        <div className="lrf-linked__panel-title">
                            Vehicle &amp; Route
                        </div>
                        <div className="lrf-linked__facts">
                            {vehicleRoute.map((fact) => (
                                <div
                                    key={fact.label}
                                    className="lrf-linked__fact"
                                >
                                    <span className="lrf-linked__fact-label">
                                        {fact.label}
                                    </span>
                                    <span className="lrf-linked__fact-value">
                                        {fact.value}
                                    </span>
                                </div>
                            ))}
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}

/** @deprecated Prefer structural lrf classes; kept for gradual migration. */
export const lrfSectionShell = 'lrf-section';
