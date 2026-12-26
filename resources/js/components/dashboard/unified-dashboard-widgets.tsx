import { Link, router } from '@inertiajs/react';
import {
    Activity,
    AlertCircle,
    ArrowDown,
    ArrowUp,
    ArrowUpDown,
    Ban,
    BarChart3,
    Calendar,
    CheckCircle2,
    ChevronDown,
    ChevronRight,
    Clock,
    Gauge,
    Info,
    TrendingDown,
    TrendingUp,
    Truck,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { Fragment, useMemo, useState } from 'react';
import {
    DashboardTrendBarChart,
    DashboardTrendLineChart,
    formatInrCompact,
    formatInrFull,
} from '@/components/charts/dashboard-charts';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { MetricCard } from '@/components/ui/metric-card';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { cn } from '@/lib/utils';

// ---------------------------------------------------------------------------
// Shared types matching UnifiedDashboardService Inertia contracts
// ---------------------------------------------------------------------------

export type DashboardPeriod = {
    key: string;
    label: string;
    from: string;
    to: string;
    previous_from?: string;
    previous_to?: string;
};

export type DashboardKpis = {
    lrs_in_period: number;
    lrs_previous?: number | null;
    invoiced: string | number | null;
    invoiced_previous?: string | number | null;
    collected: string | number | null;
    collected_previous?: string | number | null;
    collection_rate: number | string | null;
    customer_outstanding: string | number | null;
    open_invoices: number | null;
    overdue_count: number | null;
    overdue_amount: string | number | null;
    due_today_count: number | null;
    due_today_amount: string | number | null;
    transporter_outstanding: string | number | null;
};

export type AgeingBucket = {
    bucket: string;
    amount: number;
};

export type OverdueCustomer = {
    name: string;
    amount: number;
    count: number;
    oldest_days?: number;
    company_name?: string;
};

export type ReceivablesData = {
    total_outstanding: string | number;
    open_count: number;
    overdue_count: number;
    overdue_amount: string | number;
    due_today_count: number;
    due_today_amount: string | number;
    upcoming_collections: { count: number; amount: number };
    ageing: AgeingBucket[];
    top_overdue_customers: OverdueCustomer[];
    invoice_vs_collection?: Array<{
        month: string;
        invoiced: number;
        collected: number;
    }>;
};

export type ProfitAvailability = {
    ownfleet_trip_margin: string | number | null;
    broker_hired_margin: string | number | null;
    partload_profit: null;
    consolidated_net_profit: null;
};

export type OwnFleetSnapshot = {
    trip_count?: number;
    freight?: string | number | null;
    expenses?: string | number | null;
    trip_margin?: string | number | null;
    profit?: string | number | null;
    diesel_litres?: string | number | null;
    total_distance_km?: string | number | null;
    avg_mileage?: string | number | null;
    margin_pct?: number | string | null;
};

export type BrokerSnapshot = {
    lr_count?: number;
    hired_lr_count?: number | null;
    customer_freight?: string | number | null;
    hired_customer_freight?: string | number | null;
    lorry_hire_cost?: string | number | null;
    hired_margin?: string | number | null;
    profit?: string | number | null;
    transporter_outstanding?: string | number | null;
    margin_pct?: number | string | null;
};

export type PartloadSnapshot = {
    bilty_count?: number;
    challan_count?: number | null;
    inward_count?: number | null;
    inward_forward_count?: number | null;
    inward_delivery_count?: number | null;
    freight?: string | number | null;
    profit?: null;
};

export type BranchBreakdownRow = {
    id: string;
    name: string;
    is_unallocated?: boolean;
    is_active?: boolean;
    lrs_in_period: number;
    ownfleet_trips?: number | null;
    ownfleet_freight?: string | number | null;
    ownfleet_expenses?: string | number | null;
    ownfleet_trip_margin?: string | number | null;
    broker_lrs?: number | null;
    broker_hires?: number | null;
    broker_hired_margin?: string | number | null;
    partload_bilties?: number | null;
    partload_challans?: number | null;
    partload_profit?: null;
    invoiced?: string | number | null;
    collected?: string | number | null;
    collection_rate?: number | string | null;
    customer_outstanding?: string | number | null;
    overdue_count?: number | null;
    overdue_amount?: string | number | null;
    enter_url?: string | null;
};

export type EntitySummaryRow = {
    id: string;
    name: string;
    subtitle?: string;
    status?: string;
    isUnallocated?: boolean;
    modules?: string[];
    capacityLabel?: string;
    lrsInPeriod: number;
    invoiced: string | number | null;
    collected: string | number | null;
    collectionRate?: number | string | null;
    customerOutstanding: string | number | null;
    overdueCount: number | null;
    overdueAmount: string | number | null;
    ownfleetTrips?: number | null;
    ownfleetTripMargin?: string | number | null;
    brokerHires?: number | null;
    brokerHiredMargin?: string | number | null;
    partloadChallans?: number | null;
    partloadBilties?: number | null;
    dashboardUrl?: string | null;
    enterUrl?: string | null;
    children?: BranchBreakdownRow[];
    hasUnallocatedChild?: boolean;
    unallocatedChild?: BranchBreakdownRow | null;
};

// ---------------------------------------------------------------------------
// Formatting helpers — NEVER render null/undefined as ₹0
// ---------------------------------------------------------------------------

export function isPresent(value: string | number | null | undefined): value is string | number {
    if (value === null || value === undefined || value === '') return false;
    const num = typeof value === 'string' ? Number.parseFloat(value) : value;
    return Number.isFinite(num);
}

export function formatNullableInrCompact(value: string | number | null | undefined): string {
    if (!isPresent(value)) return '—';
    return formatInrCompact(value);
}

export function formatNullableInrFull(value: string | number | null | undefined): string {
    if (!isPresent(value)) return '—';
    return formatInrFull(value);
}

export function formatDisplayDate(isoDate: string | undefined | null): string {
    if (!isoDate) return '';
    const parts = isoDate.split('-');
    if (parts.length !== 3) return isoDate;
    return `${parts[2]}/${parts[1]}/${parts[0]}`;
}

export function toNumber(value: string | number | null | undefined): number {
    if (!isPresent(value)) return 0;
    const num = typeof value === 'string' ? Number.parseFloat(value) : value;
    return Number.isFinite(num) ? num : 0;
}

export function computeDeltaPct(
    current: string | number | null | undefined,
    previous: string | number | null | undefined,
): number | null {
    if (!isPresent(current) || !isPresent(previous)) return null;
    const curr = toNumber(current);
    const prev = toNumber(previous);
    if (prev === 0) return null;
    return Math.round(((curr - prev) / Math.abs(prev)) * 1000) / 10;
}

export function profitTone(value: number): 'green' | 'red' | 'neutral' {
    if (value > 0) return 'green';
    if (value < 0) return 'red';
    return 'neutral';
}

export function moduleBadgeLabel(mod: string): string {
    const key = mod.toLowerCase();
    if (key === 'ownfleet' || key === 'own_fleet') return 'OwnFleet';
    if (key === 'broker') return 'Broker';
    if (key === 'partload' || key === 'part_load') return 'Partload';
    return mod.replaceAll('_', ' ');
}

export function moduleBadgeClass(mod: string): string {
    const key = mod.toLowerCase();
    if (key === 'ownfleet' || key === 'own_fleet') {
        return 'border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-900/60 dark:bg-emerald-950/40 dark:text-emerald-300';
    }
    if (key === 'broker') {
        return 'border-blue-200 bg-blue-50 text-blue-700 dark:border-blue-900/60 dark:bg-blue-950/40 dark:text-blue-300';
    }
    if (key === 'partload' || key === 'part_load') {
        return 'border-purple-200 bg-purple-50 text-purple-700 dark:border-purple-900/60 dark:bg-purple-950/40 dark:text-purple-300';
    }
    return 'border-slate-200 bg-slate-50 text-slate-700 dark:border-slate-800 dark:bg-slate-900/50 dark:text-slate-300';
}

// ---------------------------------------------------------------------------
// Period Filter Bar
// ---------------------------------------------------------------------------

function isoLocal(date: Date): string {
    const y = date.getFullYear();
    const m = String(date.getMonth() + 1).padStart(2, '0');
    const d = String(date.getDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
}

function getQuarterBounds(now: Date): { from: string; to: string } {
    const qStartMonth = Math.floor(now.getMonth() / 3) * 3;
    return {
        from: isoLocal(new Date(now.getFullYear(), qStartMonth, 1)),
        to: isoLocal(now),
    };
}

function getIndianFyBounds(now: Date): { from: string; to: string } {
    const fyStartYear = now.getMonth() >= 3 ? now.getFullYear() : now.getFullYear() - 1;
    return {
        from: isoLocal(new Date(fyStartYear, 3, 1)),
        to: isoLocal(now),
    };
}

type PeriodFilterBarProps = {
    period: DashboardPeriod;
    onApply: (params: { period: string; from_date?: string; to_date?: string }) => void;
    compact?: boolean;
};

export function DashboardPeriodFilterBar({
    period,
    onApply,
    compact = false,
}: PeriodFilterBarProps) {
    const [showCustom, setShowCustom] = useState(false);
    const [customFrom, setCustomFrom] = useState(period.from);
    const [customTo, setCustomTo] = useState(period.to);

    const now = useMemo(() => new Date(), []);
    const quarter = useMemo(() => getQuarterBounds(now), [now]);
    const fy = useMemo(() => getIndianFyBounds(now), [now]);

    const isQuarterActive =
        !showCustom &&
        period.key === 'custom' &&
        period.from === quarter.from &&
        period.to === quarter.to;
    const isFyActive =
        !showCustom &&
        period.key === 'custom' &&
        period.from === fy.from &&
        period.to === fy.to;
    const isCustomActive =
        showCustom || (period.key === 'custom' && !isQuarterActive && !isFyActive);

    const presetBtn = (active: boolean) =>
        cn(
            'shrink-0 whitespace-nowrap rounded-md px-2 py-1 text-[11px] font-medium transition-colors sm:px-2.5 sm:text-xs',
            active
                ? 'bg-[#2FB36F] text-white shadow-xs'
                : 'text-muted-foreground hover:text-foreground',
        );

    return (
        <div className={cn('flex max-w-full flex-wrap items-center gap-2', compact ? '' : 'justify-between')}>
            <div className="inline-flex max-w-full flex-nowrap items-center overflow-x-auto rounded-lg border border-border bg-muted/40 p-0.5">
                <button
                    type="button"
                    className={presetBtn(!showCustom && period.key === 'this_month')}
                    onClick={() => {
                        setShowCustom(false);
                        onApply({ period: 'this_month' });
                    }}
                >
                    This Month
                </button>
                <button
                    type="button"
                    className={presetBtn(!showCustom && period.key === 'last_month')}
                    onClick={() => {
                        setShowCustom(false);
                        onApply({ period: 'last_month' });
                    }}
                >
                    Last Month
                </button>
                <button
                    type="button"
                    className={presetBtn(isQuarterActive)}
                    onClick={() => {
                        setShowCustom(false);
                        onApply({ period: 'custom', from_date: quarter.from, to_date: quarter.to });
                    }}
                >
                    This Quarter
                </button>
                <button
                    type="button"
                    className={presetBtn(isFyActive)}
                    onClick={() => {
                        setShowCustom(false);
                        onApply({ period: 'custom', from_date: fy.from, to_date: fy.to });
                    }}
                >
                    This FY
                </button>
                <button
                    type="button"
                    className={presetBtn(isCustomActive)}
                    onClick={() => {
                        setCustomFrom(period.from);
                        setCustomTo(period.to);
                        setShowCustom((prev) => !prev);
                    }}
                >
                    Custom
                </button>
            </div>

            {showCustom ? (
                <form
                    className="flex flex-wrap items-center gap-1.5"
                    onSubmit={(e) => {
                        e.preventDefault();
                        onApply({
                            period: 'custom',
                            from_date: customFrom,
                            to_date: customTo,
                        });
                    }}
                >
                    <input
                        type="date"
                        value={customFrom}
                        onChange={(e) => setCustomFrom(e.target.value)}
                        className="h-7 w-32 rounded-md border border-input bg-background px-2 text-xs"
                        aria-label="From date"
                    />
                    <span className="text-xs text-muted-foreground">–</span>
                    <input
                        type="date"
                        value={customTo}
                        onChange={(e) => setCustomTo(e.target.value)}
                        className="h-7 w-32 rounded-md border border-input bg-background px-2 text-xs"
                        aria-label="To date"
                    />
                    <Button type="submit" size="sm" variant="secondary" className="h-7 px-2.5 text-xs">
                        Apply
                    </Button>
                </form>
            ) : (
                <span className="whitespace-nowrap text-xs text-muted-foreground tabular-nums">
                    {formatDisplayDate(period.from)} – {formatDisplayDate(period.to)}
                </span>
            )}
        </div>
    );
}

// ---------------------------------------------------------------------------
// Consolidated KPI Tile (single-line aligned label + value + delta + tooltip)
// ---------------------------------------------------------------------------

type TileTone = 'green' | 'blue' | 'amber' | 'teal' | 'purple' | 'neutral' | 'red' | 'slate';

const tileCardTone: Record<TileTone, string> = {
    green: 'border-emerald-200 bg-emerald-50/75 dark:border-emerald-900/60 dark:bg-emerald-950/35',
    blue: 'border-blue-200 bg-blue-50/75 dark:border-blue-900/60 dark:bg-blue-950/35',
    amber: 'border-amber-200 bg-amber-50/75 dark:border-amber-900/60 dark:bg-amber-950/35',
    teal: 'border-teal-200 bg-teal-50/75 dark:border-teal-900/60 dark:bg-teal-950/35',
    purple: 'border-purple-200 bg-purple-50/75 dark:border-purple-900/60 dark:bg-purple-950/35',
    neutral: 'border-border bg-card',
    red: 'border-red-200 bg-red-50/75 dark:border-red-900/60 dark:bg-red-950/35',
    slate: 'border-slate-200 bg-slate-50/80 dark:border-slate-800 dark:bg-slate-900/50',
};

const tileValueTone: Record<TileTone, string> = {
    green: 'text-emerald-700 dark:text-emerald-400',
    blue: 'text-blue-700 dark:text-blue-400',
    amber: 'text-amber-700 dark:text-amber-400',
    teal: 'text-teal-700 dark:text-teal-400',
    purple: 'text-purple-700 dark:text-purple-400',
    neutral: 'text-foreground',
    red: 'text-red-700 dark:text-red-400',
    slate: 'text-slate-700 dark:text-slate-300',
};

const tileIconTone: Record<TileTone, string> = {
    green: 'bg-emerald-100/90 text-emerald-700 dark:bg-emerald-900/60 dark:text-emerald-300',
    blue: 'bg-blue-100/90 text-blue-700 dark:bg-blue-900/60 dark:text-blue-300',
    amber: 'bg-amber-100/90 text-amber-700 dark:bg-amber-900/60 dark:text-amber-300',
    teal: 'bg-teal-100/90 text-teal-700 dark:bg-teal-900/60 dark:text-teal-300',
    purple: 'bg-purple-100/90 text-purple-700 dark:bg-purple-900/60 dark:text-purple-300',
    neutral: 'bg-muted text-muted-foreground',
    red: 'bg-red-100/90 text-red-700 dark:bg-red-900/60 dark:text-red-300',
    slate: 'bg-slate-200/70 text-slate-600 dark:bg-slate-800 dark:text-slate-400',
};

export function LiveDot({
    label = 'Live',
    title = 'Live / as-of-now data — not filtered by period',
    className,
}: {
    label?: string;
    title?: string;
    className?: string;
}) {
    return (
        <span
            title={title}
            className={cn(
                'inline-flex shrink-0 items-center gap-1.5 whitespace-nowrap text-[11px] font-medium text-emerald-700 dark:text-emerald-400',
                className,
            )}
        >
            <span className="relative flex size-2 shrink-0" aria-hidden="true">
                <span className="absolute inline-flex h-full w-full animate-ping rounded-full bg-emerald-400 opacity-75" />
                <span className="relative inline-flex size-2 rounded-full bg-emerald-500" />
            </span>
            {label ? <span>{label}</span> : null}
        </span>
    );
}

export type ConsolidatedKpiTileProps = {
    label: string;
    value: string | number;
    hint?: string;
    tooltip?: string;
    deltaPct?: number | null;
    invertDelta?: boolean;
    live?: boolean;
    icon?: LucideIcon;
    tone?: TileTone;
    href?: string;
    className?: string;
};

export function ConsolidatedKpiTile({
    label,
    value,
    hint,
    tooltip,
    deltaPct = null,
    invertDelta = false,
    live = false,
    icon: Icon,
    tone = 'neutral',
    href,
    className,
}: ConsolidatedKpiTileProps) {
    const isPositiveDelta = deltaPct !== null && deltaPct > 0;
    const isNegativeDelta = deltaPct !== null && deltaPct < 0;
    const isGoodDelta = invertDelta ? isNegativeDelta : isPositiveDelta;
    const isBadDelta = invertDelta ? isPositiveDelta : isNegativeDelta;

    const cardClass = cn(
        'flex h-full flex-col justify-between rounded-lg border px-3.5 py-2.5 shadow-none',
        tileCardTone[tone],
        href &&
            'cursor-pointer outline-none transition-colors hover:brightness-[0.98] focus-visible:ring-2 focus-visible:ring-ring',
        className,
    );

    const content = (
        <div className="flex items-start justify-between gap-2.5">
            <div className="min-w-0 flex-1 space-y-0.5">
                <p className="flex items-center gap-1 whitespace-nowrap text-xs font-medium text-muted-foreground">
                    <span className="truncate">{label}</span>
                    {live ? <LiveDot label="" className="ml-0.5" /> : null}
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
                <div className="flex items-baseline gap-1.5">
                    <p
                        className={cn(
                            'whitespace-nowrap text-lg leading-7 font-semibold tracking-tight tabular-nums',
                            tileValueTone[tone],
                        )}
                    >
                        {value}
                    </p>
                    {deltaPct !== null ? (
                        <span
                            className={cn(
                                'inline-flex shrink-0 items-center gap-0.5 rounded px-1 py-0.5 text-[10px] font-medium tabular-nums',
                                isGoodDelta
                                    ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-400'
                                    : isBadDelta
                                      ? 'bg-red-100 text-red-700 dark:bg-red-950/60 dark:text-red-400'
                                      : 'bg-muted text-muted-foreground',
                            )}
                            title="Change vs previous equivalent period"
                        >
                            {isPositiveDelta ? (
                                <TrendingUp className="size-2.5" />
                            ) : isNegativeDelta ? (
                                <TrendingDown className="size-2.5" />
                            ) : null}
                            {deltaPct > 0 ? '+' : ''}
                            {deltaPct}%
                        </span>
                    ) : null}
                </div>
                {hint ? (
                    <p className="truncate text-[11px] text-muted-foreground">{hint}</p>
                ) : null}
            </div>
            {Icon ? (
                <span
                    className={cn(
                        'inline-flex size-8 shrink-0 items-center justify-center rounded-lg',
                        tileIconTone[tone],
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
                {content}
            </Link>
        );
    }

    return <div className={cardClass}>{content}</div>;
}

// ---------------------------------------------------------------------------
// Compact Receivables & Top Overdue Customers Card
// ---------------------------------------------------------------------------

export function ReceivablesAgeingCard({
    receivables,
    title = 'Receivables',
    showCompanyColumn = false,
    invoicesHref,
    className,
}: {
    receivables: ReceivablesData;
    title?: string;
    showCompanyColumn?: boolean;
    invoicesHref?: string | null;
    className?: string;
}) {
    const maxOverdueAmt = Math.max(
        ...receivables.top_overdue_customers.map((c) => Math.max(0, c.amount)),
        1,
    );

    return (
        <section
            className={cn(
                'flex flex-col rounded-xl border border-border bg-card p-4 shadow-xs',
                className,
            )}
        >
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <div className="flex items-center gap-2">
                    <h2 className="text-[15px] font-semibold text-foreground">{title}</h2>
                    <Badge variant="outline" className="text-[10px] font-normal tabular-nums">
                        {receivables.open_count} open
                    </Badge>
                </div>
                <div className="flex items-center gap-3">
                    <LiveDot />
                    {invoicesHref ? (
                        <Link
                            href={invoicesHref}
                            className="text-xs font-medium text-[#2FB36F] hover:underline"
                        >
                            View invoices →
                        </Link>
                    ) : null}
                </div>
            </div>

            {/* Summary Strip */}
            <div className="mb-3 grid grid-cols-3 gap-2 rounded-lg border border-border bg-muted/25 p-2.5 text-xs tabular-nums">
                <div>
                    <p className="whitespace-nowrap text-[11px] text-muted-foreground">Outstanding</p>
                    <p
                        className="font-semibold text-foreground"
                        title={formatInrFull(receivables.total_outstanding)}
                    >
                        {formatInrCompact(receivables.total_outstanding)}
                    </p>
                </div>
                <div>
                    <p className="whitespace-nowrap text-[11px] text-muted-foreground">Due Today</p>
                    <p
                        className={cn(
                            'font-semibold',
                            receivables.due_today_count > 0
                                ? 'text-amber-700 dark:text-amber-400'
                                : 'text-foreground',
                        )}
                        title={formatInrFull(receivables.due_today_amount)}
                    >
                        {formatInrCompact(receivables.due_today_amount)}
                        <span className="ml-1 text-[10px] font-normal text-muted-foreground">
                            ({receivables.due_today_count})
                        </span>
                    </p>
                </div>
                <div>
                    <p className="whitespace-nowrap text-[11px] text-muted-foreground">Overdue</p>
                    <p
                        className={cn(
                            'font-semibold',
                            receivables.overdue_count > 0
                                ? 'text-red-700 dark:text-red-400'
                                : 'text-foreground',
                        )}
                        title={formatInrFull(receivables.overdue_amount)}
                    >
                        {formatInrCompact(receivables.overdue_amount)}
                        <span className="ml-1 text-[10px] font-normal text-muted-foreground">
                            ({receivables.overdue_count})
                        </span>
                    </p>
                </div>
            </div>

            {/* Top Overdue Customers (amount + red progress bar) */}
            {receivables.top_overdue_customers.length > 0 ? (
                <div className="border-t border-border pt-3">
                    <div className="mb-2.5 flex items-center justify-between gap-2">
                        <h3 className="text-xs font-semibold text-foreground">
                            Top Overdue Customers
                        </h3>
                        <span className="text-[11px] text-muted-foreground tabular-nums">
                            Due in 7d: {receivables.upcoming_collections.count} (
                            {formatInrCompact(receivables.upcoming_collections.amount)})
                        </span>
                    </div>
                    <div className="max-h-56 space-y-3 overflow-y-auto pr-1">
                        {receivables.top_overdue_customers.map((cust, idx) => {
                            const pct = Math.max(
                                4,
                                Math.round((Math.max(0, cust.amount) / maxOverdueAmt) * 100),
                            );
                            return (
                                <div
                                    key={`${cust.company_name ?? ''}-${cust.name}-${idx}`}
                                    className="space-y-1"
                                >
                                    <div className="flex items-center justify-between gap-2 text-xs">
                                        <span className="truncate font-medium text-foreground">
                                            {cust.name}
                                            {showCompanyColumn && cust.company_name ? (
                                                <span className="ml-1.5 font-normal text-muted-foreground">
                                                    · {cust.company_name}
                                                </span>
                                            ) : null}
                                        </span>
                                        <span
                                            title={formatInrFull(cust.amount)}
                                            className="shrink-0 font-semibold text-red-700 tabular-nums dark:text-red-400"
                                        >
                                            {formatInrCompact(cust.amount)}
                                        </span>
                                    </div>
                                    <div className="h-1.5 w-full overflow-hidden rounded-full bg-muted">
                                        <div
                                            style={{ width: `${pct}%` }}
                                            className="h-full rounded-full bg-red-600"
                                        />
                                    </div>
                                    <p className="text-[11px] text-muted-foreground tabular-nums">
                                        Overdue
                                        {cust.oldest_days !== undefined
                                            ? ` · oldest ${cust.oldest_days} days`
                                            : ''}{' '}
                                        · {cust.count} invoice{cust.count === 1 ? '' : 's'}
                                    </p>
                                </div>
                            );
                        })}
                    </div>
                </div>
            ) : (
                <p className="mt-3 border-t border-border pt-3 text-xs text-muted-foreground">
                    No overdue customer invoices right now.
                </p>
            )}
        </section>
    );
}

// ---------------------------------------------------------------------------
// Model Breakdown (Honest margins — NEVER fakes consolidated net profit or ₹0)
// ---------------------------------------------------------------------------

export function ModelBreakdownPanel({
    ownfleet,
    broker,
    partload,
    profitAvailability,
    periodLabel,
    lrsInPeriod,
    defaultExpanded = false,
}: {
    ownfleet: OwnFleetSnapshot | null | undefined;
    broker: BrokerSnapshot | null | undefined;
    partload: PartloadSnapshot | null | undefined;
    profitAvailability?: ProfitAvailability | null;
    periodLabel?: string;
    lrsInPeriod?: number | null;
    defaultExpanded?: boolean;
}) {
    const [expanded, setExpanded] = useState(defaultExpanded);

    const hasAny = Boolean(ownfleet) || Boolean(broker) || Boolean(partload);
    if (!hasAny) return null;

    const ownMargin = ownfleet
        ? (ownfleet.trip_margin ?? ownfleet.profit ?? profitAvailability?.ownfleet_trip_margin ?? null)
        : null;
    const brokerMargin = broker
        ? (broker.hired_margin ?? broker.profit ?? profitAvailability?.broker_hired_margin ?? null)
        : null;

    const hasOwnMargin = ownfleet !== null && isPresent(ownMargin);
    const hasBrokerMargin = broker !== null && isPresent(brokerMargin);
    const hasCalculatedMargin = hasOwnMargin || hasBrokerMargin;
    const hasUncostedShipments = Boolean(partload && (partload.bilty_count ?? 0) > 0);

    const totalFreight =
        (ownfleet ? toNumber(ownfleet.freight) : 0) +
        (broker ? toNumber(broker.hired_customer_freight ?? broker.customer_freight) : 0) +
        (partload ? toNumber(partload.freight) : 0);
    const totalDirectCosts =
        (ownfleet ? toNumber(ownfleet.expenses) : 0) +
        (broker ? toNumber(broker.lorry_hire_cost) : 0);
    const calculatedMargin =
        (hasOwnMargin ? toNumber(ownMargin) : 0) +
        (hasBrokerMargin ? toNumber(brokerMargin) : 0);
    const marginBaseFreight =
        (ownfleet ? toNumber(ownfleet.freight) : 0) +
        (broker ? toNumber(broker.hired_customer_freight ?? broker.customer_freight) : 0);
    const marginPct =
        hasCalculatedMargin && marginBaseFreight > 0
            ? (calculatedMargin / marginBaseFreight) * 100
            : null;

    const hireCount = broker?.hired_lr_count ?? null;
    const biltyCount = isPresent(lrsInPeriod)
        ? lrsInPeriod
        : (broker?.lr_count ?? 0) + (partload?.bilty_count ?? 0) > 0
          ? (broker?.lr_count ?? 0) + (partload?.bilty_count ?? 0)
          : null;
    const challanCount = partload?.challan_count ?? null;
    const inwardForwardCount = partload?.inward_forward_count ?? null;
    const inwardDeliveryCount = partload?.inward_delivery_count ?? null;
    const transporterPayable = broker?.transporter_outstanding ?? null;

    return (
        <section className="rounded-xl border border-border bg-card p-4 shadow-xs">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex flex-wrap items-center gap-2">
                    <h2 className="text-[15px] font-semibold text-foreground">
                        Revenue &amp; Margin Overview
                    </h2>
                    {periodLabel ? (
                        <span className="text-xs text-muted-foreground">({periodLabel})</span>
                    ) : null}
                    <Tooltip>
                        <TooltipTrigger asChild>
                            <span
                                tabIndex={0}
                                className="inline-flex cursor-help items-center gap-1 rounded-md border border-border bg-muted/40 px-1.5 py-0.5 text-[11px] text-muted-foreground"
                            >
                                <Info className="size-3" />
                                Calculation scope
                            </span>
                        </TooltipTrigger>
                        <TooltipContent className="max-w-xs border border-border bg-popover px-2.5 py-1.5 text-xs text-popover-foreground shadow-md">
                            {hasCalculatedMargin
                                ? 'Direct Margin covers trips and hired dispatches with recorded direct costs only (freight minus trip expenses and lorry hire). Uncosted shipments and overheads are excluded — not total net profit.'
                                : 'No recorded direct cost ledger is available for the current operational activity, so profit is not calculated.'}
                        </TooltipContent>
                    </Tooltip>
                </div>

                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    className="h-7 gap-1 px-2 text-xs"
                    onClick={() => setExpanded((prev) => !prev)}
                >
                    {expanded ? 'Hide details' : 'Show details'}
                    {expanded ? <ChevronDown className="size-3.5" /> : <ChevronRight className="size-3.5" />}
                </Button>
            </div>

            {/* Consolidated Purpose-Based Summary Strip */}
            <div className="mt-3 grid gap-2 sm:grid-cols-3">
                <div className="rounded-lg border border-border bg-muted/25 px-3 py-2 text-xs">
                    <p className="text-[11px] text-muted-foreground">Operational Freight</p>
                    <p
                        className="mt-0.5 text-sm font-semibold text-foreground tabular-nums"
                        title={formatNullableInrFull(totalFreight)}
                    >
                        {formatNullableInrCompact(totalFreight)}
                    </p>
                </div>

                <div className="rounded-lg border border-border bg-muted/25 px-3 py-2 text-xs">
                    <p className="text-[11px] text-muted-foreground">Direct Operating Costs</p>
                    <p
                        className="mt-0.5 text-sm font-semibold text-foreground tabular-nums"
                        title={hasCalculatedMargin ? formatNullableInrFull(totalDirectCosts) : 'Not recorded'}
                    >
                        {hasCalculatedMargin ? formatNullableInrCompact(totalDirectCosts) : 'N/A'}
                    </p>
                </div>

                <div
                    className={cn(
                        'rounded-lg border px-3 py-2 text-xs',
                        !hasCalculatedMargin
                            ? 'border-slate-200 bg-slate-50/80 dark:border-slate-800 dark:bg-slate-900/50'
                            : calculatedMargin < 0
                              ? 'border-red-200 bg-red-50/70 dark:border-red-900/60 dark:bg-red-950/35'
                              : 'border-emerald-200 bg-emerald-50/70 dark:border-emerald-900/60 dark:bg-emerald-950/35',
                    )}
                >
                    <p className="text-[11px] text-muted-foreground">
                        {hasCalculatedMargin ? 'Calculated Margin' : 'Operating Profit'}
                    </p>
                    <p
                        className={cn(
                            'mt-0.5 text-sm font-semibold tabular-nums',
                            !hasCalculatedMargin
                                ? 'text-muted-foreground'
                                : calculatedMargin < 0
                                  ? 'text-red-700 dark:text-red-400'
                                  : 'text-emerald-700 dark:text-emerald-400',
                        )}
                        title={
                            hasCalculatedMargin
                                ? `${formatNullableInrFull(calculatedMargin)} (recorded direct costs only)`
                                : 'No cost ledger available'
                        }
                    >
                        {hasCalculatedMargin ? formatNullableInrCompact(calculatedMargin) : 'N/A'}
                        {marginPct !== null ? (
                            <span className="ml-1.5 text-[11px] font-medium opacity-80">
                                ({marginPct.toFixed(1)}%)
                            </span>
                        ) : null}
                    </p>
                </div>
            </div>

            {hasUncostedShipments ? (
                <p className="mt-2 text-[11px] text-muted-foreground">
                    Partial scope: excludes overheads and shipments without recorded direct costs.
                </p>
            ) : null}

            {expanded ? (
                <div className="mt-3 grid gap-3 border-t border-border pt-3 sm:grid-cols-2">
                    <div className="rounded-lg border border-border bg-muted/20 p-3 text-xs tabular-nums">
                        <p className="mb-2 font-semibold text-foreground">Financial Breakdown</p>
                        <dl className="grid grid-cols-2 gap-y-1.5">
                            <dt className="text-muted-foreground">Total Freight</dt>
                            <dd className="text-right font-medium">
                                {formatNullableInrCompact(totalFreight)}
                            </dd>
                            <dt className="text-muted-foreground">Direct Costs</dt>
                            <dd className="text-right font-medium">
                                {hasCalculatedMargin ? formatNullableInrCompact(totalDirectCosts) : 'N/A'}
                            </dd>
                            <dt className="text-muted-foreground">Calculated Margin</dt>
                            <dd
                                className={cn(
                                    'text-right font-semibold',
                                    !hasCalculatedMargin
                                        ? 'text-muted-foreground'
                                        : calculatedMargin < 0
                                          ? 'text-red-700 dark:text-red-400'
                                          : 'text-emerald-700 dark:text-emerald-400',
                                )}
                            >
                                {hasCalculatedMargin ? formatNullableInrCompact(calculatedMargin) : 'N/A'}
                            </dd>
                            {isPresent(transporterPayable) ? (
                                <>
                                    <dt className="text-muted-foreground">Transporter Payable</dt>
                                    <dd className="text-right font-medium text-amber-700 dark:text-amber-400">
                                        {formatNullableInrCompact(transporterPayable)}
                                    </dd>
                                </>
                            ) : null}
                            {ownfleet && isPresent(ownfleet.avg_mileage) ? (
                                <>
                                    <dt className="text-muted-foreground">Avg Fleet Mileage</dt>
                                    <dd className="text-right font-medium">
                                        {toNumber(ownfleet.diesel_litres) > 0
                                            ? `${ownfleet.avg_mileage} km/L`
                                            : 'N/A'}
                                    </dd>
                                </>
                            ) : null}
                        </dl>
                    </div>

                    <div className="rounded-lg border border-border bg-muted/20 p-3 text-xs tabular-nums">
                        <p className="mb-2 font-semibold text-foreground">Activity by Transaction Type</p>
                        <dl className="grid grid-cols-2 gap-y-1.5">
                            {isPresent(biltyCount) ? (
                                <>
                                    <dt className="text-muted-foreground">Bilties / LRs</dt>
                                    <dd className="text-right font-medium">{biltyCount}</dd>
                                </>
                            ) : null}
                            {isPresent(hireCount) ? (
                                <>
                                    <dt className="text-muted-foreground">Hired Dispatches</dt>
                                    <dd className="text-right font-medium">{hireCount}</dd>
                                </>
                            ) : null}
                            {isPresent(challanCount) ? (
                                <>
                                    <dt className="text-muted-foreground">Challans</dt>
                                    <dd className="text-right font-medium">{challanCount}</dd>
                                </>
                            ) : null}
                            {isPresent(inwardForwardCount) ? (
                                <>
                                    <dt className="text-muted-foreground">Inward Forward</dt>
                                    <dd className="text-right font-medium">{inwardForwardCount}</dd>
                                </>
                            ) : null}
                            {isPresent(inwardDeliveryCount) ? (
                                <>
                                    <dt className="text-muted-foreground">Inward Delivery</dt>
                                    <dd className="text-right font-medium">{inwardDeliveryCount}</dd>
                                </>
                            ) : null}
                        </dl>
                    </div>
                </div>
            ) : null}
        </section>
    );
}

// ---------------------------------------------------------------------------
// Compact Sortable / Expandable Entity Summary Table
// ---------------------------------------------------------------------------

type SortKey = 'name' | 'lrs' | 'invoiced' | 'collected' | 'outstanding' | 'overdue';

export function EntitySummaryTable({
    title,
    entityLabel = 'Entity',
    rows,
    showModules = false,
    showCapacity = false,
    showDashboardLink = false,
    showEnterButton = true,
    emptyMessage = 'No data found for the selected period.',
}: {
    title: string;
    entityLabel?: string;
    rows: EntitySummaryRow[];
    showModules?: boolean;
    showCapacity?: boolean;
    showDashboardLink?: boolean;
    showEnterButton?: boolean;
    emptyMessage?: string;
}) {
    const [sortKey, setSortKey] = useState<SortKey>('name');
    const [sortDir, setSortDir] = useState<'asc' | 'desc'>('asc');
    const [expandedIds, setExpandedIds] = useState<Record<string, boolean>>({});

    const toggleSort = (key: SortKey) => {
        if (sortKey === key) {
            setSortDir((d) => (d === 'asc' ? 'desc' : 'asc'));
        } else {
            setSortKey(key);
            setSortDir(key === 'name' ? 'asc' : 'desc');
        }
    };

    const toggleExpand = (id: string) => {
        setExpandedIds((prev) => ({ ...prev, [id]: !prev[id] }));
    };

    const sortedRows = useMemo(() => {
        const regular = rows.filter((r) => !r.isUnallocated);
        const unallocated = rows.filter((r) => r.isUnallocated);

        const cmp = (a: EntitySummaryRow, b: EntitySummaryRow) => {
            let res = 0;
            if (sortKey === 'name') {
                res = a.name.localeCompare(b.name);
            } else if (sortKey === 'lrs') {
                res = a.lrsInPeriod - b.lrsInPeriod;
            } else if (sortKey === 'invoiced') {
                res = toNumber(a.invoiced) - toNumber(b.invoiced);
            } else if (sortKey === 'collected') {
                res = toNumber(a.collected) - toNumber(b.collected);
            } else if (sortKey === 'outstanding') {
                res = toNumber(a.customerOutstanding) - toNumber(b.customerOutstanding);
            } else if (sortKey === 'overdue') {
                res = toNumber(a.overdueAmount) - toNumber(b.overdueAmount);
            }
            return sortDir === 'asc' ? res : -res;
        };

        return [...regular.sort(cmp), ...unallocated];
    }, [rows, sortKey, sortDir]);

    const sortIcon = (key: SortKey) => {
        if (sortKey !== key) return <ArrowUpDown className="size-3 opacity-45" />;
        return sortDir === 'asc' ? (
            <ArrowUp className="size-3 text-foreground" />
        ) : (
            <ArrowDown className="size-3 text-foreground" />
        );
    };

    const colCount =
        6 + (showModules ? 1 : 0) + (showCapacity ? 1 : 0) + (showDashboardLink || showEnterButton ? 1 : 0);

    return (
        <section className="space-y-2.5">
            <h2 className="text-[15px] font-semibold text-foreground">{title}</h2>

            {/* Mobile / Tablet Card List (zero horizontal scroll) */}
            <div className="space-y-2.5 lg:hidden">
                {sortedRows.length === 0 ? (
                    <div className="rounded-xl border border-border bg-card px-3 py-6 text-center text-xs text-muted-foreground">
                        {emptyMessage}
                    </div>
                ) : (
                    sortedRows.map((row) => {
                        const hasChildren = (row.children?.length ?? 0) > 0;
                        const isExpanded = Boolean(expandedIds[row.id]);
                        const hasModelDetails =
                            isPresent(row.ownfleetTripMargin) ||
                            isPresent(row.brokerHiredMargin) ||
                            isPresent(row.partloadChallans) ||
                            isPresent(row.partloadBilties);
                        const canExpand = hasChildren || hasModelDetails;
                        const hasOverdue = (row.overdueCount ?? 0) > 0;

                        return (
                            <div
                                key={`m-${row.id}`}
                                className={cn(
                                    'rounded-xl border border-border bg-card p-3 shadow-xs',
                                    row.isUnallocated && 'bg-amber-50/35 dark:bg-amber-950/15',
                                )}
                            >
                                <div className="flex items-start justify-between gap-2">
                                    <div className="flex min-w-0 items-center gap-1.5">
                                        {canExpand ? (
                                            <button
                                                type="button"
                                                onClick={() => toggleExpand(row.id)}
                                                aria-label={isExpanded ? 'Collapse row' : 'Expand row'}
                                                className="inline-flex size-5 shrink-0 items-center justify-center rounded text-muted-foreground hover:bg-muted hover:text-foreground"
                                            >
                                                {isExpanded ? (
                                                    <ChevronDown className="size-3.5" />
                                                ) : (
                                                    <ChevronRight className="size-3.5" />
                                                )}
                                            </button>
                                        ) : null}
                                        <div className="min-w-0">
                                            <p className="truncate text-xs font-semibold text-foreground">
                                                {row.name}
                                            </p>
                                            {showCapacity && row.capacityLabel ? (
                                                <p className="text-[10px] text-muted-foreground">
                                                    {row.capacityLabel}
                                                </p>
                                            ) : null}
                                        </div>
                                    </div>
                                    {showEnterButton && row.enterUrl ? (
                                        <Button
                                            type="button"
                                            size="sm"
                                            className="h-6 shrink-0 whitespace-nowrap bg-[#2FB36F] px-2 text-[11px] text-white hover:bg-[#279960]"
                                            onClick={() => router.post(row.enterUrl!)}
                                        >
                                            Enter
                                        </Button>
                                    ) : showDashboardLink && row.dashboardUrl ? (
                                        <Button
                                            asChild
                                            size="sm"
                                            variant="outline"
                                            className="h-6 shrink-0 whitespace-nowrap px-2 text-[11px]"
                                        >
                                            <Link href={row.dashboardUrl}>View</Link>
                                        </Button>
                                    ) : null}
                                </div>

                                <div className="mt-2.5 grid grid-cols-2 gap-x-3 gap-y-2 border-t border-border pt-2.5 text-xs tabular-nums">
                                    <div>
                                        <p className="text-[10px] text-muted-foreground">Bilties</p>
                                        <p className="font-semibold text-foreground">{row.lrsInPeriod}</p>
                                    </div>
                                    <div>
                                        <p className="text-[10px] text-muted-foreground">Invoiced</p>
                                        <p className="font-semibold text-foreground">
                                            {formatNullableInrCompact(row.invoiced)}
                                        </p>
                                    </div>
                                    <div>
                                        <p className="text-[10px] text-muted-foreground">Collected</p>
                                        <p className="font-semibold text-emerald-700 dark:text-emerald-400">
                                            {formatNullableInrCompact(row.collected)}
                                        </p>
                                    </div>
                                    <div>
                                        <p className="text-[10px] text-muted-foreground">Outstanding</p>
                                        <p className="font-semibold text-foreground">
                                            {formatNullableInrCompact(row.customerOutstanding)}
                                            {hasOverdue ? (
                                                <span className="ml-1 text-[10px] font-medium text-red-700 dark:text-red-400">
                                                    ({formatNullableInrCompact(row.overdueAmount)} due)
                                                </span>
                                            ) : null}
                                        </p>
                                    </div>
                                </div>

                                {isExpanded ? (
                                    <div className="mt-2.5 space-y-2 border-t border-border pt-2.5 text-[11px] text-muted-foreground">
                                        {hasModelDetails ? (
                                            <div className="flex flex-wrap gap-x-3 gap-y-1">
                                                {isPresent(row.ownfleetTripMargin) ||
                                                isPresent(row.brokerHiredMargin) ? (
                                                    <span>
                                                        Margin:{' '}
                                                        <strong className="text-foreground">
                                                            {formatNullableInrCompact(
                                                                (isPresent(row.ownfleetTripMargin)
                                                                    ? toNumber(row.ownfleetTripMargin)
                                                                    : 0) +
                                                                    (isPresent(row.brokerHiredMargin)
                                                                        ? toNumber(row.brokerHiredMargin)
                                                                        : 0),
                                                            )}
                                                        </strong>
                                                    </span>
                                                ) : null}
                                                {isPresent(row.brokerHires) ? (
                                                    <span>
                                                        Hired:{' '}
                                                        <strong className="text-foreground">{row.brokerHires}</strong>
                                                    </span>
                                                ) : null}
                                                {isPresent(row.partloadChallans) ? (
                                                    <span>
                                                        Challans:{' '}
                                                        <strong className="text-foreground">
                                                            {row.partloadChallans}
                                                        </strong>
                                                    </span>
                                                ) : null}
                                            </div>
                                        ) : null}
                                        {hasChildren ? (
                                            <div className="space-y-1.5">
                                                {row.children!.map((child) => (
                                                    <div
                                                        key={child.id}
                                                        className="flex items-center justify-between gap-2 rounded-lg border border-border bg-muted/25 px-2.5 py-1.5"
                                                    >
                                                        <div className="min-w-0">
                                                            <p className="truncate font-medium text-foreground">
                                                                {child.name}
                                                            </p>
                                                            <p className="text-[10px] tabular-nums">
                                                                {child.lrs_in_period} bilties ·{' '}
                                                                {formatNullableInrCompact(child.customer_outstanding)} out
                                                            </p>
                                                        </div>
                                                        {child.enter_url ? (
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                className="h-6 shrink-0 bg-[#2FB36F] px-2 text-[10px] text-white hover:bg-[#279960]"
                                                                onClick={() => router.post(child.enter_url!)}
                                                            >
                                                                Enter
                                                            </Button>
                                                        ) : null}
                                                    </div>
                                                ))}
                                            </div>
                                        ) : null}
                                    </div>
                                ) : null}
                            </div>
                        );
                    })
                )}
            </div>

            {/* Desktop Table */}
            <div className="hidden overflow-x-auto rounded-xl border border-border bg-card shadow-xs lg:block">
                <table className="w-full text-left text-xs">
                    <thead className="border-b border-border bg-muted/40 text-muted-foreground">
                        <tr>
                            <th className="px-3 py-2.5 font-medium">
                                <button
                                    type="button"
                                    onClick={() => toggleSort('name')}
                                    className="inline-flex items-center gap-1 hover:text-foreground"
                                >
                                    {entityLabel} {sortIcon('name')}
                                </button>
                            </th>
                            {showModules ? (
                                <th className="px-3 py-2.5 font-medium">Models</th>
                            ) : null}
                            {showCapacity ? (
                                <th className="px-3 py-2.5 font-medium">Capacity</th>
                            ) : null}
                            <th className="px-3 py-2.5 text-right font-medium">
                                <button
                                    type="button"
                                    onClick={() => toggleSort('lrs')}
                                    className="inline-flex items-center gap-1 hover:text-foreground"
                                >
                                    LRs {sortIcon('lrs')}
                                </button>
                            </th>
                            <th className="px-3 py-2.5 text-right font-medium">
                                <button
                                    type="button"
                                    onClick={() => toggleSort('invoiced')}
                                    className="inline-flex items-center gap-1 hover:text-foreground"
                                >
                                    Invoiced {sortIcon('invoiced')}
                                </button>
                            </th>
                            <th className="px-3 py-2.5 text-right font-medium">
                                <button
                                    type="button"
                                    onClick={() => toggleSort('collected')}
                                    className="inline-flex items-center gap-1 hover:text-foreground"
                                >
                                    Collected {sortIcon('collected')}
                                </button>
                            </th>
                            <th className="px-3 py-2.5 text-right font-medium">
                                <button
                                    type="button"
                                    onClick={() => toggleSort('outstanding')}
                                    className="inline-flex items-center gap-1 hover:text-foreground"
                                >
                                    Outstanding {sortIcon('outstanding')}
                                </button>
                            </th>
                            <th className="px-3 py-2.5 text-right font-medium">
                                <button
                                    type="button"
                                    onClick={() => toggleSort('overdue')}
                                    className="inline-flex items-center gap-1 hover:text-foreground"
                                >
                                    Overdue {sortIcon('overdue')}
                                </button>
                            </th>
                            {showDashboardLink || showEnterButton ? (
                                <th className="px-3 py-2.5 text-right font-medium">Actions</th>
                            ) : null}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-border tabular-nums">
                        {sortedRows.length === 0 ? (
                            <tr>
                                <td
                                    colSpan={colCount}
                                    className="px-3 py-6 text-center text-muted-foreground"
                                >
                                    {emptyMessage}
                                </td>
                            </tr>
                        ) : (
                            sortedRows.map((row) => {
                                const hasChildren = (row.children?.length ?? 0) > 0;
                                const isExpanded = Boolean(expandedIds[row.id]);
                                const hasModelDetails =
                                    isPresent(row.ownfleetTripMargin) ||
                                    isPresent(row.brokerHiredMargin) ||
                                    isPresent(row.partloadChallans) ||
                                    isPresent(row.partloadBilties);
                                const canExpand = hasChildren || hasModelDetails;

                                return (
                                    <Fragment key={row.id}>
                                        <tr
                                            className={cn(
                                                'hover:bg-muted/20',
                                                row.isUnallocated && 'bg-amber-50/35 dark:bg-amber-950/15',
                                            )}
                                        >
                                            <td className="px-3 py-2.5">
                                                <div className="flex items-center gap-1.5">
                                                    {canExpand ? (
                                                        <button
                                                            type="button"
                                                            onClick={() => toggleExpand(row.id)}
                                                            aria-label={isExpanded ? 'Collapse row' : 'Expand row'}
                                                            className="inline-flex size-5 shrink-0 items-center justify-center rounded hover:bg-muted"
                                                        >
                                                            {isExpanded ? (
                                                                <ChevronDown className="size-3.5 text-muted-foreground" />
                                                            ) : (
                                                                <ChevronRight className="size-3.5 text-muted-foreground" />
                                                            )}
                                                        </button>
                                                    ) : (
                                                        <span className="inline-block size-5 shrink-0" />
                                                    )}
                                                    <div className="min-w-0">
                                                        <p className="truncate font-medium text-foreground">
                                                            {row.name}
                                                        </p>
                                                        {row.subtitle ? (
                                                            <p className="truncate text-[11px] text-muted-foreground">
                                                                {row.subtitle}
                                                            </p>
                                                        ) : null}
                                                    </div>
                                                </div>
                                            </td>
                                            {showModules ? (
                                                <td className="px-3 py-2.5">
                                                    <div className="flex flex-wrap gap-1">
                                                        {(row.modules ?? []).map((mod) => (
                                                            <Badge
                                                                key={mod}
                                                                variant="outline"
                                                                className={cn(
                                                                    'px-1.5 py-0 text-[10px] font-medium',
                                                                    moduleBadgeClass(mod),
                                                                )}
                                                            >
                                                                {moduleBadgeLabel(mod)}
                                                            </Badge>
                                                        ))}
                                                    </div>
                                                </td>
                                            ) : null}
                                            {showCapacity ? (
                                                <td className="whitespace-nowrap px-3 py-2.5 text-muted-foreground">
                                                    {row.capacityLabel ?? '—'}
                                                </td>
                                            ) : null}
                                            <td className="px-3 py-2.5 text-right font-medium text-foreground">
                                                {row.lrsInPeriod}
                                            </td>
                                            <td
                                                className="px-3 py-2.5 text-right font-medium text-foreground"
                                                title={formatNullableInrFull(row.invoiced)}
                                            >
                                                {formatNullableInrCompact(row.invoiced)}
                                            </td>
                                            <td
                                                className="px-3 py-2.5 text-right text-emerald-700 dark:text-emerald-400"
                                                title={formatNullableInrFull(row.collected)}
                                            >
                                                {formatNullableInrCompact(row.collected)}
                                            </td>
                                            <td
                                                className="px-3 py-2.5 text-right font-medium text-foreground"
                                                title={formatNullableInrFull(row.customerOutstanding)}
                                            >
                                                {formatNullableInrCompact(row.customerOutstanding)}
                                            </td>
                                            <td
                                                className={cn(
                                                    'px-3 py-2.5 text-right font-medium',
                                                    (row.overdueCount ?? 0) > 0
                                                        ? 'text-red-700 dark:text-red-400'
                                                        : 'text-muted-foreground',
                                                )}
                                                title={formatNullableInrFull(row.overdueAmount)}
                                            >
                                                {row.overdueCount !== null && row.overdueCount > 0
                                                    ? `${formatNullableInrCompact(row.overdueAmount)} (${row.overdueCount})`
                                                    : isPresent(row.overdueAmount)
                                                      ? '—'
                                                      : '—'}
                                            </td>
                                            {showDashboardLink || showEnterButton ? (
                                                <td className="px-3 py-2.5 text-right">
                                                    <div className="inline-flex flex-nowrap items-center justify-end gap-1.5">
                                                        {showDashboardLink && row.dashboardUrl ? (
                                                            <Button
                                                                asChild
                                                                size="sm"
                                                                variant="outline"
                                                                className="h-6 whitespace-nowrap px-2 text-[11px]"
                                                            >
                                                                <Link href={row.dashboardUrl}>
                                                                    View Dashboard
                                                                </Link>
                                                            </Button>
                                                        ) : null}
                                                        {showEnterButton && row.enterUrl ? (
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                className="h-6 whitespace-nowrap bg-[#2FB36F] px-2 text-[11px] text-white hover:bg-[#279960]"
                                                                onClick={() => {
                                                                    router.post(row.enterUrl!);
                                                                }}
                                                            >
                                                                Enter Branch
                                                            </Button>
                                                        ) : null}
                                                    </div>
                                                </td>
                                            ) : null}
                                        </tr>

                                        {isExpanded ? (
                                            <tr className="bg-muted/20">
                                                <td colSpan={colCount} className="px-4 py-3">
                                                    <div className="space-y-2.5">
                                                        {hasModelDetails ? (
                                                            <div className="flex flex-wrap gap-3 text-[11px] text-muted-foreground">
                                                                {isPresent(row.ownfleetTripMargin) ||
                                                                isPresent(row.brokerHiredMargin) ? (
                                                                    <span>
                                                                        Calculated Margin (recorded costs):{' '}
                                                                        <strong className="text-foreground">
                                                                            {formatNullableInrCompact(
                                                                                (isPresent(row.ownfleetTripMargin)
                                                                                    ? toNumber(row.ownfleetTripMargin)
                                                                                    : 0) +
                                                                                    (isPresent(row.brokerHiredMargin)
                                                                                        ? toNumber(row.brokerHiredMargin)
                                                                                        : 0),
                                                                            )}
                                                                        </strong>
                                                                    </span>
                                                                ) : null}
                                                                <span>
                                                                    Bilties:{' '}
                                                                    <strong className="text-foreground">
                                                                        {row.lrsInPeriod}
                                                                    </strong>
                                                                </span>
                                                                {isPresent(row.brokerHires) ? (
                                                                    <span>
                                                                        Hired Dispatches:{' '}
                                                                        <strong className="text-foreground">
                                                                            {row.brokerHires}
                                                                        </strong>
                                                                    </span>
                                                                ) : null}
                                                                {isPresent(row.partloadChallans) ? (
                                                                    <span>
                                                                        Challans:{' '}
                                                                        <strong className="text-foreground">
                                                                            {row.partloadChallans}
                                                                        </strong>
                                                                    </span>
                                                                ) : null}
                                                            </div>
                                                        ) : null}

                                                        {hasChildren ? (
                                                            <div className="overflow-x-auto rounded-lg border border-border bg-card">
                                                                <table className="w-full text-left text-[11px]">
                                                                    <thead className="border-b border-border bg-muted/40 text-muted-foreground">
                                                                        <tr>
                                                                            <th className="px-2.5 py-1.5 font-medium">
                                                                                Branch
                                                                            </th>
                                                                            <th className="px-2.5 py-1.5 text-right font-medium">
                                                                                LRs
                                                                            </th>
                                                                            <th className="px-2.5 py-1.5 text-right font-medium">
                                                                                Invoiced
                                                                            </th>
                                                                            <th className="px-2.5 py-1.5 text-right font-medium">
                                                                                Outstanding
                                                                            </th>
                                                                            <th className="px-2.5 py-1.5 text-right font-medium">
                                                                                Action
                                                                            </th>
                                                                        </tr>
                                                                    </thead>
                                                                    <tbody className="divide-y divide-border tabular-nums">
                                                                        {row.children!.map((br) => (
                                                                            <tr key={br.id}>
                                                                                <td className="px-2.5 py-1.5 font-medium text-foreground">
                                                                                    {br.name}
                                                                                </td>
                                                                                <td className="px-2.5 py-1.5 text-right">
                                                                                    {br.lrs_in_period}
                                                                                </td>
                                                                                <td className="px-2.5 py-1.5 text-right">
                                                                                    {formatNullableInrCompact(
                                                                                        br.invoiced,
                                                                                    )}
                                                                                </td>
                                                                                <td className="px-2.5 py-1.5 text-right">
                                                                                    {formatNullableInrCompact(
                                                                                        br.customer_outstanding,
                                                                                    )}
                                                                                </td>
                                                                                <td className="px-2.5 py-1.5 text-right">
                                                                                    {br.enter_url ? (
                                                                                        <Button
                                                                                            type="button"
                                                                                            size="sm"
                                                                                            variant="outline"
                                                                                            className="h-5 px-2 text-[10px]"
                                                                                            onClick={() => {
                                                                                                router.post(
                                                                                                    br.enter_url!,
                                                                                                );
                                                                                            }}
                                                                                        >
                                                                                            Enter
                                                                                        </Button>
                                                                                    ) : (
                                                                                        '—'
                                                                                    )}
                                                                                </td>
                                                                            </tr>
                                                                        ))}
                                                                        {row.hasUnallocatedChild &&
                                                                        row.unallocatedChild ? (
                                                                            <tr className="bg-amber-50/40 dark:bg-amber-950/20">
                                                                                <td className="px-2.5 py-1.5 font-medium text-foreground">
                                                                                    Unallocated / Company-level
                                                                                </td>
                                                                                <td className="px-2.5 py-1.5 text-right">
                                                                                    {
                                                                                        row
                                                                                            .unallocatedChild
                                                                                            .lrs_in_period
                                                                                    }
                                                                                </td>
                                                                                <td className="px-2.5 py-1.5 text-right">
                                                                                    {formatNullableInrCompact(
                                                                                        row
                                                                                            .unallocatedChild
                                                                                            .invoiced,
                                                                                    )}
                                                                                </td>
                                                                                <td className="px-2.5 py-1.5 text-right">
                                                                                    {formatNullableInrCompact(
                                                                                        row
                                                                                            .unallocatedChild
                                                                                            .customer_outstanding,
                                                                                    )}
                                                                                </td>
                                                                                <td className="px-2.5 py-1.5 text-right text-muted-foreground">
                                                                                    —
                                                                                </td>
                                                                            </tr>
                                                                        ) : null}
                                                                    </tbody>
                                                                </table>
                                                            </div>
                                                        ) : null}
                                                    </div>
                                                </td>
                                            </tr>
                                        ) : null}
                                    </Fragment>
                                );
                            })
                        )}
                    </tbody>
                </table>
            </div>
        </section>
    );
}

// ---------------------------------------------------------------------------
// Shared Tabbed Analytics Panel (Financials, Operations, Fleet)
// ---------------------------------------------------------------------------

export type DashboardAnalyticsData = {
    operations: {
        volume_trend: Array<{ month: string; total_bilties: number; inward_receipts: number }>;
        has_inwards: boolean;
    };
    financials: {
        monthly_trend: Array<{ month: string; freight: number; direct_costs: number; margin: number }>;
        invoice_vs_collection: Array<{ month: string; invoiced: number; collected: number }>;
        has_financial_trend: boolean;
        has_invoices: boolean;
    };
    fleet: {
        fleet_status: {
            total_trucks: number;
            on_trip: number;
            available: number;
            idle: number;
            unavailable: number;
        };
        utilization: {
            rate: number;
            total_fleet: number;
            period_days: number;
            available_days: number;
            running_days: number;
            idle_days: number;
            unavailable_days: number;
            from: string;
            to: string;
        };
    } | null;
};

export function PortfolioAnalyticsPanel({
    analytics,
    title = 'Analytics',
    fleetSubtitle = 'Current deployment of fleet',
}: {
    analytics: DashboardAnalyticsData | null | undefined;
    title?: string;
    fleetSubtitle?: string;
}) {
    const [activeTab, setActiveTab] = useState<'financials' | 'operations' | 'fleet'>('financials');
    if (!analytics) return null;

    const tabs: Array<{ key: 'financials' | 'operations' | 'fleet'; label: string }> = [
        { key: 'financials', label: 'Financials' },
        { key: 'operations', label: 'Operations' },
        ...(analytics.fleet ? [{ key: 'fleet' as const, label: 'Fleet' }] : []),
    ];

    return (
        <section className="min-w-0 rounded-xl border border-border bg-card p-3.5 shadow-xs sm:p-4">
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <h2 className="flex items-center gap-1.5 text-[15px] font-semibold text-foreground">
                    <BarChart3 className="size-4 text-[#2FB36F]" />
                    {title}
                </h2>
                <div className="inline-flex max-w-full flex-nowrap items-center overflow-x-auto rounded-lg border border-border bg-muted/40 p-0.5">
                    {tabs.map((tab) => (
                        <button
                            key={tab.key}
                            type="button"
                            onClick={() => setActiveTab(tab.key)}
                            className={cn(
                                'shrink-0 whitespace-nowrap rounded-md px-2.5 py-1 text-xs font-medium transition-colors',
                                activeTab === tab.key
                                    ? 'bg-[#2FB36F] text-white shadow-xs'
                                    : 'text-muted-foreground hover:text-foreground',
                            )}
                        >
                            {tab.label}
                        </button>
                    ))}
                </div>
            </div>

            {activeTab === 'financials' ? (
                <div
                    className={cn(
                        'grid gap-4',
                        analytics.financials.has_financial_trend && analytics.financials.has_invoices
                            ? 'lg:grid-cols-2'
                            : 'grid-cols-1',
                    )}
                >
                    {analytics.financials.has_financial_trend ? (
                        <div className="min-w-0">
                            <div className="mb-2 flex items-center gap-2">
                                <h3 className="text-xs font-semibold text-foreground">Monthly Financial Trend</h3>
                                <span className="text-[11px] text-muted-foreground">Last 6 months</span>
                            </div>
                            <DashboardTrendLineChart
                                data={analytics.financials.monthly_trend}
                                currency
                                height={220}
                                series={[
                                    { dataKey: 'freight', name: 'Freight', color: '#2563eb' },
                                    { dataKey: 'direct_costs', name: 'Direct Costs', color: '#d97706' },
                                    { dataKey: 'margin', name: 'Calculated Margin', color: '#16a34a' },
                                ]}
                            />
                        </div>
                    ) : null}
                    {analytics.financials.has_invoices ? (
                        <div className="min-w-0">
                            <div className="mb-2 flex items-center gap-2">
                                <h3 className="text-xs font-semibold text-foreground">Invoice vs Collection</h3>
                                <span className="text-[11px] text-muted-foreground">Last 6 months</span>
                            </div>
                            <DashboardTrendBarChart
                                data={analytics.financials.invoice_vs_collection}
                                currency
                                height={220}
                                series={[
                                    { dataKey: 'invoiced', name: 'Invoiced', color: '#2563eb' },
                                    { dataKey: 'collected', name: 'Collected', color: '#16a34a' },
                                ]}
                            />
                        </div>
                    ) : null}
                </div>
            ) : null}

            {activeTab === 'operations' ? (
                <div className="min-w-0">
                    <div className="mb-2 flex items-center gap-2">
                        <h3 className="text-xs font-semibold text-foreground">Monthly Operational Volume</h3>
                        <span className="text-[11px] text-muted-foreground">Last 6 months</span>
                    </div>
                    <DashboardTrendBarChart
                        data={analytics.operations.volume_trend}
                        height={230}
                        series={[
                            { dataKey: 'total_bilties', name: 'Total Bilties / LRs', color: '#2563eb' },
                            ...(analytics.operations.has_inwards
                                ? [{ dataKey: 'inward_receipts', name: 'Inward Receipts', color: '#d97706' }]
                                : []),
                        ]}
                    />
                </div>
            ) : null}

            {activeTab === 'fleet' && analytics.fleet
                ? (() => {
                      const fs = analytics.fleet.fleet_status;
                      const util = analytics.fleet.utilization;
                      const availableDays = Math.max(util.available_days, 1);
                      const runningPct = Math.min(100, Math.round((util.running_days / availableDays) * 1000) / 10);
                      const idlePct = Math.min(100, Math.round((util.idle_days / availableDays) * 1000) / 10);
                      const totalWindowDays = Math.max(util.available_days + util.unavailable_days, 1);
                      const inactivePct = Math.min(100, Math.round((util.unavailable_days / totalWindowDays) * 1000) / 10);
                      const formatUtilPeriodDate = (iso: string) => {
                          const d = new Date(`${iso}T00:00:00`);
                          if (Number.isNaN(d.getTime())) return iso;
                          const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
                          return `${d.getDate()}/${months[d.getMonth()]}/${d.getFullYear()}`;
                      };
                      const gaugeRadius = 40;
                      const gaugeCircumference = 2 * Math.PI * gaugeRadius;
                      const gaugePct = Math.max(0, Math.min(100, util.rate));
                      const gaugeDashOffset = gaugeCircumference - (gaugePct / 100) * gaugeCircumference;

                      return (
                          <div className="grid gap-4 lg:grid-cols-2">
                              <div className="flex flex-col rounded-lg border border-border bg-card p-3.5">
                                  <div className="mb-3 flex items-center justify-between gap-2">
                                      <div>
                                          <h3 className="flex items-center gap-1.5 text-sm font-semibold text-foreground">
                                              <Truck className="size-4 text-[#2FB36F]" />
                                              Fleet Status
                                          </h3>
                                          <p className="text-[11px] text-muted-foreground">{fleetSubtitle}</p>
                                      </div>
                                      <LiveDot />
                                  </div>
                                  <div className="grid grid-cols-2 gap-2.5">
                                      <MetricCard label="Total Trucks" value={fs.total_trucks} icon={Truck} tone="neutral" className="col-span-2" />
                                      <MetricCard label="On Trip" value={fs.on_trip} icon={Activity} tone="blue" />
                                      <MetricCard label="Available" value={fs.available} icon={CheckCircle2} tone="green" />
                                      <MetricCard label="Idle" value={fs.idle} icon={Clock} tone="amber" />
                                      <MetricCard label="Unavailable" value={fs.unavailable} hint="Inactive" icon={Ban} tone="neutral" />
                                  </div>
                              </div>

                              <div className="flex flex-col rounded-lg border border-border bg-card p-3.5">
                                  <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                                      <div>
                                          <h3 className="flex items-center gap-1.5 text-sm font-semibold text-foreground">
                                              <Gauge className="size-4 text-[#2FB36F]" />
                                              Fleet Utilization Report
                                          </h3>
                                          <p className="text-[11px] text-muted-foreground">
                                              Period: {formatUtilPeriodDate(util.from)} - {formatUtilPeriodDate(util.to)}
                                          </p>
                                      </div>
                                      <span className="rounded-md border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-800 tabular-nums dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-300">
                                          {Number(util.rate).toFixed(1)}%
                                      </span>
                                  </div>

                                  <div className="grid flex-1 items-center gap-4 sm:grid-cols-[110px_1fr]">
                                      <div className="mx-auto flex flex-col items-center">
                                          <div className="relative size-24">
                                              <svg className="size-24 -rotate-90" viewBox="0 0 100 100">
                                                  <circle cx="50" cy="50" r={gaugeRadius} fill="none" stroke="currentColor" strokeWidth="10" className="text-muted/60" />
                                                  <circle
                                                      cx="50"
                                                      cy="50"
                                                      r={gaugeRadius}
                                                      fill="none"
                                                      stroke="currentColor"
                                                      strokeWidth="10"
                                                      strokeLinecap="round"
                                                      strokeDasharray={gaugeCircumference}
                                                      strokeDashoffset={gaugeDashOffset}
                                                      className={gaugePct >= 70 ? 'text-emerald-500' : gaugePct >= 40 ? 'text-amber-500' : 'text-orange-500'}
                                                  />
                                              </svg>
                                              <div className="absolute inset-0 flex flex-col items-center justify-center">
                                                  <span className="text-lg font-bold leading-none text-foreground tabular-nums">{Math.round(gaugePct)}%</span>
                                                  <span className="mt-0.5 text-[10px] text-muted-foreground">Utilization</span>
                                              </div>
                                          </div>
                                      </div>
                                      <dl className="divide-y divide-border text-xs tabular-nums">
                                          <div className="flex items-center justify-between py-1.5">
                                              <dt className="flex items-center gap-2 text-muted-foreground"><Truck className="size-3.5 text-slate-500" />Total Fleet</dt>
                                              <dd className="font-semibold text-foreground">{util.total_fleet}</dd>
                                          </div>
                                          <div className="flex items-center justify-between py-1.5">
                                              <dt className="flex items-center gap-2 text-muted-foreground"><Calendar className="size-3.5 text-blue-600 dark:text-blue-400" />Available Days</dt>
                                              <dd className="font-semibold text-foreground">{util.available_days}</dd>
                                          </div>
                                          <div className="flex items-center justify-between py-1.5">
                                              <dt className="flex items-center gap-2 text-muted-foreground"><Activity className="size-3.5 text-emerald-600 dark:text-emerald-400" />Running Days</dt>
                                              <dd className="font-semibold text-emerald-700 dark:text-emerald-400">{util.running_days}</dd>
                                          </div>
                                          <div className="flex items-center justify-between py-1.5">
                                              <dt className="flex items-center gap-2 text-muted-foreground"><Clock className="size-3.5 text-amber-600 dark:text-amber-400" />Idle Days</dt>
                                              <dd className="font-semibold text-amber-700 dark:text-amber-400">{util.idle_days}</dd>
                                          </div>
                                          <div className="flex items-center justify-between py-1.5">
                                              <dt className="flex items-center gap-2 text-muted-foreground"><Ban className="size-3.5 text-slate-500" />Unavailable Days</dt>
                                              <dd className="font-semibold text-slate-600 dark:text-slate-300">{util.unavailable_days}</dd>
                                          </div>
                                      </dl>
                                  </div>

                                  <div className="mt-3 space-y-1.5 border-t border-border pt-2.5">
                                      <div className="flex h-2 w-full overflow-hidden rounded-full bg-muted">
                                          <div className="bg-emerald-500" style={{ width: `${Math.min(100, Math.round((util.running_days / totalWindowDays) * 1000) / 10)}%` }} />
                                          <div className="bg-amber-400" style={{ width: `${Math.min(100, Math.round((util.idle_days / totalWindowDays) * 1000) / 10)}%` }} />
                                          {util.unavailable_days > 0 ? <div className="bg-slate-400" style={{ width: `${inactivePct}%` }} /> : null}
                                      </div>
                                      <div className="flex flex-wrap gap-4 text-[11px] text-muted-foreground tabular-nums">
                                          <span className="inline-flex items-center gap-1.5"><span className="size-2 rounded-full bg-emerald-500" />Running {runningPct}%</span>
                                          <span className="inline-flex items-center gap-1.5"><span className="size-2 rounded-full bg-amber-400" />Idle {idlePct}%</span>
                                          <span className="inline-flex items-center gap-1.5"><span className="size-2 rounded-full bg-slate-400" />Inactive {inactivePct}%</span>
                                      </div>
                                  </div>
                              </div>
                          </div>
                      );
                  })()
                : null}
        </section>
    );
}
