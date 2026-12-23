import { Deferred, Head, Link, router } from '@inertiajs/react';
import {
    Activity,
    AlertTriangle,
    Ban,
    BarChart3,
    BellRing,
    Calendar,
    CheckCircle2,
    ChevronRight,
    ClipboardList,
    Clock,
    FileText,
    Gauge,
    IndianRupee,
    Info,
    LayoutGrid,
    Package,
    TrendingUp,
    Truck,
    Wallet,
} from 'lucide-react';
import { useState } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import {
    DashboardTrendBarChart,
    DashboardTrendLineChart,
    formatInrCompact,
    formatInrFull,
} from '@/components/charts/dashboard-charts';
import { LiveDot } from '@/components/dashboard/unified-dashboard-widgets';
import { PageShell } from '@/components/page-shell';
import ShellEmptyState from '@/components/shell-empty-state';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { MetricCard } from '@/components/ui/metric-card';
import type { WorkspaceBranch } from '@/types/workspace';

type ModuleShortcut = {
    key: string;
    label: string;
    href: string;
    description?: string;
};

type OwnFleetOverview = {
    entitled: boolean;
    can_view_trips: boolean;
    can_view_freight?: boolean;
    metrics: {
        own_vehicles: number;
        available_vehicles: number;
        vehicles_on_trip: number;
        trips_pending: number;
        trips_in_progress: number;
        trips_completed: number;
        expenses_recorded: number;
    };
    links: {
        bilty_register: string | null;
        create_bilty: string | null;
        own_vehicles?: string | null;
        pending_bilties?: string | null;
        in_progress_bilties?: string | null;
        expenses?: string | null;
    };
};

type BrokerOverview = {
    entitled: boolean;
    can_view_hires: boolean;
    can_view_vouchers?: boolean;
    metrics: {
        bilty_awaiting_hire: number | null;
        open_hires: number | null;
    };
    links: {
        bilty_register: string | null;
        awaiting_hire?: string | null;
        open_hires?: string | null;
        lorry_hires: string | null;
        vouchers: string | null;
    };
};

type PartloadOverview = {
    entitled: boolean;
    can_view_bilties: boolean;
    can_view_challans: boolean;
    can_view_deliveries: boolean;
    can_view_inwards?: boolean;
    metrics: {
        bilties_pending_loading: number | null;
        open_challans: number | null;
        standalone_challans?: number | null;
        open_main_challans?: number | null;
        pending_deliveries: number | null;
        pending_forward?: number | null;
        inward_pending?: number | null;
    };
    links: {
        bilties: string | null;
        pending_loading: string | null;
        challans: string | null;
        inwards?: string | null;
        pending_delivery: string | null;
        reports: string | null;
    };
};

type ActionItem = {
    key: string;
    title: string;
    detail: string;
    count: number | null;
    severity: 'critical' | 'warning' | 'info' | string;
    href: string;
};

type ComplianceItem = {
    category: string;
    title: string;
    detail: string;
    severity: 'critical' | 'warning' | string;
    href: string;
};

type DashboardData = {
    period: { key: string; label: string; from: string; to: string };
    permissions: {
        may_see_freight: boolean;
        can_mutate: boolean;
        subscription_status: string;
        has_ownfleet: boolean;
        has_broker: boolean;
        has_partload: boolean;
        has_accounting: boolean;
    };
    financials: {
        ownfleet: {
            trip_count: number;
            freight: string;
            expenses: string;
            profit: string;
            diesel_litres: string;
            total_distance_km: string;
            avg_mileage: string;
        } | null;
        broker: {
            lr_count: number;
            hired_lr_count: number;
            customer_freight: string;
            lorry_hire_cost: string;
            profit: string;
            transporter_outstanding: string;
        } | null;
        receivables: {
            total_outstanding: string;
            open_count: number;
            overdue_count: number;
            overdue_amount: string;
            due_today_count?: number;
            due_today_amount?: string;
        } | null;
    };
    actionCenter: ActionItem[];
    complianceAlerts: {
        summary: { total: number; critical: number; warning: number };
        items: ComplianceItem[];
    };
};

type AnalyticsData = {
    ownfleet: {
        status_mix: Array<{ name: string; value: number }>;
        trend: Array<{
            month: string;
            trips: number;
            freight: number | null;
            expenses: number | null;
            profit: number | null;
        }>;
    } | null;
    broker: {
        status_mix: Array<{ name: string; value: number }>;
        trend: Array<{
            month: string;
            lrs: number;
            freight: number | null;
            hire_cost: number | null;
            profit: number | null;
        }>;
    } | null;
    partload: {
        trend: Array<{
            month: string;
            bilties: number;
            inwards: number;
        }>;
        payment_mix?: Array<{ name: string; value: number }>;
    } | null;
    tyres: {
        in_stock: number;
        mounted: number;
        retread_repair: number;
        scrapped: number;
    } | null;
    accounting: Array<{
        key: string;
        label: string;
        amount: string;
        href: string | null;
    }> | null;
    receivables?: {
        ageing: Array<{ bucket: string; amount: number }>;
        top_overdue_customers: Array<{
            name: string;
            amount: number;
            count: number;
            oldest_days?: number;
        }>;
        upcoming_collections: { count: number; amount: number };
        invoice_vs_collection: Array<{
            month: string;
            invoiced: number;
            collected: number;
        }>;
    } | null;
    fleet_utilization?: {
        idle_since_label?: string;
        fleet_status?: {
            total_trucks: number;
            on_trip: number;
            available: number;
            idle: number;
            unavailable: number;
        };
        cards: Array<{
            label: string;
            value: string | null;
            numeric?: boolean;
        }>;
        utilization: {
            rate: number;
            total_fleet: number;
            period_days: number;
            available_days: number;
            running_days: number;
            idle_days: number;
            unavailable_days?: number;
            period_idle_label?: string;
            from: string;
            to: string;
        };
        rows: Array<{
            truck_no: string;
            status: string;
            trip_count: number | string;
            running_days: number | string;
            idle_days: number | string;
            util_pct: string;
            total_km?: string;
        }>;
        idle_trucks: Array<{
            id: string;
            registration_number: string;
            last_trip_end: string | null;
            idle_days: number;
        }>;
        idle_thresholds: {
            normal_max: number;
            attention_max: number;
            prolonged_max: number;
            default_filter_days: number;
        };
    } | null;
};

type BranchDashboardProps = {
    company: { id: string; name: string; status: string };
    branch: { id: string; name: string; status: string };
    isOwner: boolean;
    modules: ModuleShortcut[];
    ownFleet?: OwnFleetOverview | null;
    broker?: BrokerOverview | null;
    partload?: PartloadOverview | null;
    dashboard?: DashboardData | null;
    analytics?: AnalyticsData;
    siblingBranches: WorkspaceBranch[];
    dashboardDescription?: string;
    links: {
        dashboard: string;
        settings: string;
        owner_panel: string | null;
        select_branch: string | null;
        bilty_register?: string | null;
        create_bilty?: string | null;
        invoices?: string | null;
        ownfleet_reports?: string | null;
        broker_reports?: string | null;
        partload_reports?: string | null;
        accounting_workspace?: string | null;
    };
};

const PERIOD_OPTIONS = [
    { key: 'today', label: 'Today' },
    { key: '7d', label: '7D' },
    { key: 'this_month', label: 'This Month' },
    { key: 'last_month', label: 'Last Month' },
] as const;

function formatDisplayDate(isoDate: string | undefined): string {
    if (!isoDate) return '';
    const parts = isoDate.split('-');
    if (parts.length !== 3) return isoDate;
    return `${parts[2]}/${parts[1]}/${parts[0]}`;
}

function profitTone(value: number): 'green' | 'red' | 'neutral' {
    if (value > 0) return 'green';
    if (value < 0) return 'red';
    return 'neutral';
}

function profitTextClass(value: number): string {
    if (value > 0) return 'text-emerald-600 dark:text-emerald-400';
    if (value < 0) return 'text-destructive';
    return 'text-foreground';
}

export default function BranchDashboard({
    branch,
    modules,
    ownFleet = null,
    broker = null,
    partload = null,
    dashboard = null,
    analytics,
    dashboardDescription,
    links,
}: BranchDashboardProps) {
    const [activeTab, setActiveTab] = useState<
        'operations' | 'financials' | 'assets'
    >('operations');
    const [attentionFilter, setAttentionFilter] = useState<
        'all' | 'finance' | 'operations' | 'compliance'
    >('all');
    const [idleFilter, setIdleFilter] = useState<
        'default' | 'attention' | 'prolonged' | 'critical' | 'all'
    >('default');
    const [idleSearch, setIdleSearch] = useState('');
    const [customFrom, setCustomFrom] = useState(dashboard?.period.from ?? '');
    const [customTo, setCustomTo] = useState(dashboard?.period.to ?? '');
    const [showCustom, setShowCustom] = useState(
        dashboard?.period.key === 'custom',
    );

    const activePeriod = dashboard?.period.key ?? 'this_month';
    const maySeeFreight = dashboard?.permissions.may_see_freight ?? false;
    const canMutate = dashboard?.permissions.can_mutate ?? true;

    const hasOperationalSections =
        Boolean(ownFleet?.entitled) ||
        Boolean(
            broker?.entitled &&
            (broker.can_view_hires ||
                broker.can_view_vouchers ||
                broker.links.lorry_hires ||
                broker.links.vouchers),
        ) ||
        Boolean(partload?.entitled);

    const applyPeriod = (
        periodKey: string,
        fromDate?: string,
        toDate?: string,
    ) => {
        router.get(
            links.dashboard,
            periodKey === 'custom'
                ? { period: 'custom', from_date: fromDate, to_date: toDate }
                : { period: periodKey },
            {
                preserveState: true,
                preserveScroll: true,
                only: ['dashboard', 'analytics'],
            },
        );
    };

    const actionItems = dashboard?.actionCenter ?? [];
    const complianceItems = dashboard?.complianceAlerts.items ?? [];
    const hasAlertsOrActions =
        actionItems.length > 0 || complianceItems.length > 0;

    return (
        <>
            <Head title="Operations" />
            <PageShell
                title="Dashboard"
                description={branch.name}
                actions={
                    links.create_bilty && canMutate ? (
                        <AppIconAction
                            icon={Truck}
                            label="Create Bilty"
                            href={links.create_bilty}
                            variant="default"
                            size="default"
                            className="gap-2 px-3"
                        >
                            <span className="text-sm font-medium">
                                Create Bilty
                            </span>
                        </AppIconAction>
                    ) : null
                }
            >
                {/* Primary 60:40 Overview: Business Performance & Financial Position (Left) + Needs Attention (Right) */}
                {(() => {
                    const pendingOwn = ownFleet?.entitled
                        ? ownFleet.metrics.trips_pending
                        : 0;
                    const pendingBroker =
                        broker?.entitled && broker.can_view_hires
                            ? (broker.metrics.bilty_awaiting_hire ?? 0)
                            : 0;
                    const pendingPartload =
                        partload?.entitled && partload.can_view_challans
                            ? (partload.metrics.bilties_pending_loading ?? 0)
                            : 0;
                    const totalPendingBilties =
                        pendingOwn + pendingBroker + pendingPartload;

                    const pendingParts: string[] = [];
                    if (pendingOwn > 0)
                        pendingParts.push(`${pendingOwn} awaiting dispatch`);
                    if (pendingBroker > 0)
                        pendingParts.push(`${pendingBroker} awaiting hire`);
                    if (pendingPartload > 0)
                        pendingParts.push(`${pendingPartload} awaiting loading`);

                    const openHires =
                        broker?.entitled && broker.can_view_hires
                            ? (broker.metrics.open_hires ?? 0)
                            : 0;
                    const openChallans =
                        partload?.entitled && partload.can_view_challans
                            ? (partload.metrics.open_challans ?? 0)
                            : 0;

                    const ownProfit = dashboard?.financials.ownfleet
                        ? Number(dashboard.financials.ownfleet.profit)
                        : 0;
                    const brokerProfit = dashboard?.financials.broker
                        ? Number(dashboard.financials.broker.profit)
                        : 0;
                    const hasPeriodCards =
                        maySeeFreight &&
                        (Boolean(dashboard?.financials.ownfleet) ||
                            Boolean(dashboard?.financials.broker));
                    const hasFinancialPos =
                        maySeeFreight &&
                        Boolean(
                            dashboard?.financials.receivables ||
                            dashboard?.financials.broker,
                        );

                    // Merge Action Center & Compliance Alerts into unified Needs Attention list
                    const unifiedAttention: Array<{
                        id: string;
                        group: 'finance' | 'operations' | 'compliance';
                        title: string;
                        detail: string;
                        severity: string;
                        href: string;
                    }> = [
                        ...actionItems.map((a) => ({
                            id: `act-${a.key}`,
                            group: (a.key === 'overdue_invoices' ||
                            a.key === 'subscription_readonly'
                                ? 'finance'
                                : 'operations') as 'finance' | 'operations',
                            title: a.title,
                            detail: a.detail,
                            severity: a.severity,
                            href: a.href,
                        })),
                        ...complianceItems.map((c, idx) => ({
                            id: `comp-${idx}`,
                            group: 'compliance' as const,
                            title: c.title,
                            detail: `${c.category} · ${c.detail}`,
                            severity: c.severity,
                            href: c.href,
                        })),
                    ];

                    const filteredAttention =
                        attentionFilter === 'all'
                            ? unifiedAttention
                            : unifiedAttention.filter(
                                  (i) => i.group === attentionFilter,
                              );
                    const visibleAttention = filteredAttention;

                    return (
                        <div className="mb-5 min-w-0 space-y-5">
                            <div className="grid min-w-0 gap-4 lg:grid-cols-5">
                                {/* Left 60%: Business Performance + Financial Position */}
                                <div className="min-w-0 space-y-4 lg:col-span-3">
                                    {hasPeriodCards ? (
                                        <section className="min-w-0 overflow-hidden rounded-lg border border-border bg-card p-3 sm:p-4">
                                            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                                                <div className="flex items-center gap-2">
                                                    <h2 className="flex items-center gap-1.5 text-[15px] font-semibold text-foreground">
                                                        <TrendingUp className="size-4 text-[#2FB36F]" />
                                                        Business Performance
                                                    </h2>
                                                    <span className="hidden text-xs text-muted-foreground sm:inline">
                                                        {formatDisplayDate(
                                                            dashboard?.period
                                                                .from,
                                                        )}{' '}
                                                        –{' '}
                                                        {formatDisplayDate(
                                                            dashboard?.period
                                                                .to,
                                                        )}
                                                    </span>
                                                </div>
                                                <div className="flex max-w-full flex-wrap items-center gap-1.5">
                                                    <div className="inline-flex max-w-full flex-nowrap items-center overflow-x-auto rounded-lg border border-border bg-muted/40 p-0.5">
                                                        {PERIOD_OPTIONS.map(
                                                            (opt) => (
                                                                <button
                                                                    key={
                                                                        opt.key
                                                                    }
                                                                    type="button"
                                                                    onClick={() => {
                                                                        setShowCustom(
                                                                            false,
                                                                        );
                                                                        applyPeriod(
                                                                            opt.key,
                                                                        );
                                                                    }}
                                                                    className={`rounded-md px-2 py-1 text-xs font-medium transition-colors ${
                                                                        activePeriod ===
                                                                            opt.key &&
                                                                        !showCustom
                                                                            ? 'bg-[#2FB36F] text-white shadow-xs'
                                                                            : 'text-muted-foreground hover:text-foreground'
                                                                    }`}
                                                                >
                                                                    {opt.label}
                                                                </button>
                                                            ),
                                                        )}
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                setShowCustom(
                                                                    (prev) =>
                                                                        !prev,
                                                                )
                                                            }
                                                            className={`rounded-md px-2 py-1 text-xs font-medium transition-colors ${
                                                                showCustom ||
                                                                activePeriod ===
                                                                    'custom'
                                                                    ? 'bg-[#2FB36F] text-white shadow-xs'
                                                                    : 'text-muted-foreground hover:text-foreground'
                                                            }`}
                                                        >
                                                            Custom
                                                        </button>
                                                    </div>
                                                    {showCustom ? (
                                                        <form
                                                            className="flex flex-nowrap items-center gap-1.5"
                                                            onSubmit={(e) => {
                                                                e.preventDefault();
                                                                applyPeriod(
                                                                    'custom',
                                                                    customFrom,
                                                                    customTo,
                                                                );
                                                            }}
                                                        >
                                                            <input
                                                                type="date"
                                                                value={
                                                                    customFrom
                                                                }
                                                                onChange={(e) =>
                                                                    setCustomFrom(
                                                                        e.target
                                                                            .value,
                                                                    )
                                                                }
                                                                className="h-7 w-32 rounded-md border border-input bg-background px-2 text-xs"
                                                                aria-label="From date"
                                                            />
                                                            <span className="text-xs text-muted-foreground">
                                                                –
                                                            </span>
                                                            <input
                                                                type="date"
                                                                value={customTo}
                                                                onChange={(e) =>
                                                                    setCustomTo(
                                                                        e.target
                                                                            .value,
                                                                    )
                                                                }
                                                                className="h-7 w-32 rounded-md border border-input bg-background px-2 text-xs"
                                                                aria-label="To date"
                                                            />
                                                            <Button
                                                                type="submit"
                                                                size="sm"
                                                                variant="secondary"
                                                                className="h-7 px-2.5 text-xs"
                                                            >
                                                                Apply
                                                            </Button>
                                                        </form>
                                                    ) : null}
                                                </div>
                                            </div>

                                            <div className="grid gap-3 sm:grid-cols-2">
                                                {(() => {
                                                    const ownF =
                                                        dashboard?.financials
                                                            .ownfleet;
                                                    const brkF =
                                                        dashboard?.financials
                                                            .broker;
                                                    const combinedFreight =
                                                        (ownF
                                                            ? Number(
                                                                  ownF.freight,
                                                              )
                                                            : 0) +
                                                        (brkF
                                                            ? Number(
                                                                  brkF.customer_freight,
                                                              )
                                                            : 0);
                                                    const combinedCosts =
                                                        (ownF
                                                            ? Number(
                                                                  ownF.expenses,
                                                              )
                                                            : 0) +
                                                        (brkF
                                                            ? Number(
                                                                  brkF.lorry_hire_cost,
                                                              )
                                                            : 0);
                                                    const combinedMargin =
                                                        ownProfit +
                                                        brokerProfit;
                                                    const scopeNote =
                                                        dashboard?.permissions
                                                            .has_partload
                                                            ? ' | Partial scope: excludes uncosted shipments & overheads'
                                                            : ' | Direct operating costs only (excludes overheads)';
                                                    return (
                                                        <MetricCard
                                                            label="Operating Margin"
                                                            value={formatInrCompact(
                                                                combinedMargin,
                                                            )}
                                                            hint={`Freight ${formatInrCompact(combinedFreight)} · Direct Costs ${formatInrCompact(combinedCosts)}`}
                                                            tooltip={`Exact: ${formatInrFull(combinedMargin)} | Freight (${formatInrFull(combinedFreight)}) − Direct Costs (${formatInrFull(combinedCosts)})${scopeNote}`}
                                                            icon={TrendingUp}
                                                            tone={profitTone(
                                                                combinedMargin,
                                                            )}
                                                            href={
                                                                links.ownfleet_reports ??
                                                                links.broker_reports ??
                                                                undefined
                                                            }
                                                        />
                                                    );
                                                })()}

                                                {dashboard?.financials
                                                    .ownfleet ? (
                                                    <MetricCard
                                                        label="Avg Mileage"
                                                        value={
                                                            Number(
                                                                dashboard
                                                                    .financials
                                                                    .ownfleet
                                                                    .diesel_litres,
                                                            ) > 0
                                                                ? `${dashboard.financials.ownfleet.avg_mileage} km/L`
                                                                : 'N/A'
                                                        }
                                                        hint={
                                                            Number(
                                                                dashboard
                                                                    .financials
                                                                    .ownfleet
                                                                    .diesel_litres,
                                                            ) > 0
                                                                ? `${dashboard.financials.ownfleet.total_distance_km} km · ${dashboard.financials.ownfleet.diesel_litres} L`
                                                                : 'No diesel entries in period'
                                                        }
                                                        icon={Gauge}
                                                        tone={
                                                            Number(
                                                                dashboard
                                                                    .financials
                                                                    .ownfleet
                                                                    .diesel_litres,
                                                            ) > 0
                                                                ? 'teal'
                                                                : 'muted'
                                                        }
                                                        href={
                                                            links.ownfleet_reports ??
                                                            undefined
                                                        }
                                                    />
                                                ) : null}
                                            </div>
                                        </section>
                                    ) : null}

                                    {hasFinancialPos ? (
                                        <section className="rounded-lg border border-border bg-card p-4">
                                            <div className="mb-3 flex items-center justify-between gap-2">
                                                <h2 className="flex items-center gap-1.5 text-[15px] font-semibold text-foreground">
                                                    <Wallet className="size-4 text-blue-600" />
                                                    Financial Position
                                                </h2>
                                                <LiveDot />
                                            </div>
                                            <div className="grid gap-3 sm:grid-cols-2">
                                                {dashboard?.financials
                                                    .receivables ? (
                                                    <MetricCard
                                                        label="Invoice Outstanding"
                                                        value={formatInrCompact(
                                                            dashboard.financials
                                                                .receivables
                                                                .total_outstanding,
                                                        )}
                                                        hint={`${dashboard.financials.receivables.open_count} unpaid · ${dashboard.financials.receivables.overdue_count} overdue`}
                                                        tooltip={`Exact: ${formatInrFull(dashboard.financials.receivables.total_outstanding)} (${formatInrFull(dashboard.financials.receivables.overdue_amount)} overdue)`}
                                                        icon={IndianRupee}
                                                        tone={
                                                            dashboard.financials
                                                                .receivables
                                                                .overdue_count >
                                                            0
                                                                ? 'red'
                                                                : 'blue'
                                                        }
                                                        href={
                                                            links.invoices ??
                                                            undefined
                                                        }
                                                    />
                                                ) : null}

                                                {dashboard?.financials
                                                    .broker ? (
                                                    <MetricCard
                                                        label="Transporter Payable"
                                                        value={formatInrCompact(
                                                            dashboard.financials
                                                                .broker
                                                                .transporter_outstanding,
                                                        )}
                                                        hint="Open lorry hire balance"
                                                        tooltip={`Exact: ${formatInrFull(dashboard.financials.broker.transporter_outstanding)}`}
                                                        icon={Wallet}
                                                        tone="amber"
                                                        href={
                                                            broker?.links
                                                                .lorry_hires ??
                                                            undefined
                                                        }
                                                    />
                                                ) : null}
                                            </div>
                                        </section>
                                    ) : null}

                                    {/* Live Operations */}
                                    {hasOperationalSections ? (
                                        <section className="rounded-lg border border-border bg-card p-4">
                                            <div className="mb-3 flex items-center justify-between gap-2">
                                                <h2 className="flex items-center gap-1.5 text-[15px] font-semibold text-foreground">
                                                    <Activity className="size-4 text-blue-600" />
                                                    Live Operations
                                                </h2>
                                                <LiveDot />
                                            </div>
                                            {(() => {
                                                const liveCount =
                                                    (pendingParts.length > 0 ? 1 : 0) +
                                                    (broker?.entitled && broker.can_view_hires ? 1 : 0) +
                                                    (partload?.entitled && partload.can_view_challans ? 1 : 0) +
                                                    (ownFleet?.entitled ? 1 : 0) +
                                                    (partload?.entitled &&
                                                    (partload.can_view_inwards || partload.can_view_deliveries) &&
                                                    partload.metrics.inward_pending !== null
                                                        ? 1
                                                        : 0);
                                                const showInward =
                                                    partload?.entitled &&
                                                    (partload.can_view_inwards || partload.can_view_deliveries);
                                                const inwardVal = partload?.metrics.inward_pending;
                                                const inwardPresent =
                                                    inwardVal !== null && inwardVal !== undefined;
                                                const effectiveLiveCount = showInward && !inwardPresent
                                                    ? liveCount + 1
                                                    : liveCount;
                                                const spanFirst = effectiveLiveCount === 5;
                                                return (
                                            <div className={effectiveLiveCount === 3 ? 'grid gap-3 sm:grid-cols-3' : 'grid gap-3 sm:grid-cols-2'}>
                                                {pendingParts.length > 0 ? (
                                                    <MetricCard
                                                        className={spanFirst ? 'sm:col-span-2' : undefined}
                                                        label="Pending Bilties"
                                                        value={
                                                            totalPendingBilties
                                                        }
                                                        hint={pendingParts.join(
                                                            ' · ',
                                                        )}
                                                        icon={Package}
                                                        tone={
                                                            totalPendingBilties >
                                                            0
                                                                ? 'amber'
                                                                : 'neutral'
                                                        }
                                                        href={
                                                            links.bilty_register ??
                                                            undefined
                                                        }
                                                    />
                                                ) : null}

                                                {broker?.entitled &&
                                                broker.can_view_hires ? (
                                                    <MetricCard
                                                        label="Open Lorry Hires"
                                                        value={openHires}
                                                        hint="Pending or active"
                                                        icon={Truck}
                                                        tone={
                                                            openHires > 0
                                                                ? 'blue'
                                                                : 'neutral'
                                                        }
                                                        href={
                                                            broker.links
                                                                .open_hires ??
                                                            broker.links
                                                                .lorry_hires ??
                                                            undefined
                                                        }
                                                    />
                                                ) : null}

                                                {partload?.entitled &&
                                                partload.can_view_challans ? (
                                                    <MetricCard
                                                        label="Open Challans"
                                                        value={openChallans}
                                                        hint={`Main Challans ${partload.metrics.open_main_challans ?? 0} · Challans ${partload.metrics.standalone_challans ?? 0}`}
                                                        icon={ClipboardList}
                                                        tone={
                                                            openChallans > 0
                                                                ? 'purple'
                                                                : 'neutral'
                                                        }
                                                        href={
                                                            partload.links
                                                                .challans ??
                                                            undefined
                                                        }
                                                    />
                                                ) : null}

                                                {ownFleet?.entitled ? (
                                                    <MetricCard
                                                        label="Own Vehicles"
                                                        value={
                                                            ownFleet.metrics
                                                                .own_vehicles
                                                        }
                                                        hint={`${ownFleet.metrics.available_vehicles} available · ${ownFleet.metrics.vehicles_on_trip} on trip`}
                                                        icon={Truck}
                                                        tone={
                                                            ownFleet.metrics
                                                                .available_vehicles >
                                                            0
                                                                ? 'teal'
                                                                : 'neutral'
                                                        }
                                                        href={
                                                            ownFleet.links
                                                                .own_vehicles ??
                                                            ownFleet.links
                                                                .bilty_register ??
                                                            undefined
                                                        }
                                                    />
                                                ) : null}

                                                {showInward ? (
                                                    <MetricCard
                                                        label="Inward Pending"
                                                        value={inwardPresent ? inwardVal : '—'}
                                                        hint={
                                                            inwardPresent
                                                                ? `Pending forward ${partload?.metrics.pending_forward ?? '—'} · Deliveries ${partload?.metrics.pending_deliveries ?? '—'}`
                                                                : 'Restricted by permission'
                                                        }
                                                        icon={FileText}
                                                        tone={
                                                            inwardPresent && inwardVal > 0
                                                                ? 'amber'
                                                                : 'neutral'
                                                        }
                                                        href={
                                                            partload?.links
                                                                .inwards ??
                                                            partload?.links
                                                                .pending_delivery ??
                                                            undefined
                                                        }
                                                    />
                                                ) : null}
                                            </div>
                                                );
                                            })()}
                                        </section>
                                    ) : null}

                                    {/* Quick Shortcuts */}
                                    {(() => {
                                        const shortcuts: Array<{
                                            label: string;
                                            href: string;
                                            icon: typeof Truck;
                                        }> = [
                                            ...(links.bilty_register
                                                ? [
                                                      {
                                                          label: 'Bilty Register',
                                                          href: links.bilty_register,
                                                          icon: FileText,
                                                      },
                                                  ]
                                                : []),
                                            ...(links.invoices
                                                ? [
                                                      {
                                                          label: 'Invoices',
                                                          href: links.invoices,
                                                          icon: IndianRupee,
                                                      },
                                                  ]
                                                : []),
                                            ...(broker?.entitled &&
                                            broker.links.lorry_hires
                                                ? [
                                                      {
                                                          label: 'Lorry Hires',
                                                          href: broker.links
                                                              .lorry_hires,
                                                          icon: Truck,
                                                      },
                                                  ]
                                                : []),
                                            ...(partload?.entitled &&
                                            partload.links.challans
                                                ? [
                                                      {
                                                          label: 'Challans',
                                                          href: partload.links
                                                              .challans,
                                                          icon: ClipboardList,
                                                      },
                                                  ]
                                                : []),
                                            ...(partload?.entitled &&
                                            partload.links.pending_delivery
                                                ? [
                                                      {
                                                          label: 'Deliveries',
                                                          href: partload.links
                                                              .pending_delivery,
                                                          icon: Package,
                                                      },
                                                  ]
                                                : []),
                                            ...(ownFleet?.entitled &&
                                            ownFleet.links.own_vehicles
                                                ? [
                                                      {
                                                          label: 'Own Vehicles',
                                                          href: ownFleet.links
                                                              .own_vehicles,
                                                          icon: Truck,
                                                      },
                                                  ]
                                                : []),
                                        ];
                                        if (shortcuts.length === 0) return null;
                                        return (
                                            <section className="rounded-lg border border-border bg-card p-3">
                                                <h2 className="mb-2 text-[13px] font-semibold text-foreground">
                                                    Quick Shortcuts
                                                </h2>
                                                <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-4">
                                                    {shortcuts.map((s) => {
                                                        const Icon = s.icon;
                                                        return (
                                                            <Link
                                                                key={s.label}
                                                                href={s.href}
                                                                className="flex items-center gap-2 rounded-md border border-border/80 bg-muted/30 px-2.5 py-1.5 text-xs font-medium text-foreground transition-colors hover:border-[#2FB36F]/50 hover:bg-muted/60"
                                                            >
                                                                <Icon className="size-3.5 shrink-0 text-[#2FB36F]" />
                                                                <span className="truncate">
                                                                    {s.label}
                                                                </span>
                                                            </Link>
                                                        );
                                                    })}
                                                </div>
                                            </section>
                                        );
                                    })()}
                                </div>

                                {/* Right 40%: Centralized Needs Attention + Top Overdue Customers */}
                                <div className="min-w-0 lg:relative lg:col-span-2">
                                    <div className="flex min-w-0 flex-col gap-4 lg:absolute lg:inset-0">
                                        <section className="flex max-h-[26rem] min-h-0 min-w-0 flex-col overflow-hidden rounded-lg border border-border bg-card p-3 sm:p-4 lg:max-h-none lg:flex-[3]">
                                        <div className="mb-3 shrink-0 space-y-2">
                                            <div className="flex items-center justify-between gap-2">
                                                <h2 className="flex items-center gap-1.5 text-[15px] font-semibold text-foreground">
                                                    <BellRing className="size-4 text-amber-600" />
                                                    Needs Attention
                                                </h2>
                                                <LiveDot />
                                            </div>
                                            <div className="inline-flex items-center rounded-lg border border-border bg-muted/40 p-0.5">
                                                {(
                                                    [
                                                        'all',
                                                        'finance',
                                                        'operations',
                                                        'compliance',
                                                    ] as const
                                                ).map((tab) => (
                                                    <button
                                                        key={tab}
                                                        type="button"
                                                        onClick={() =>
                                                            setAttentionFilter(
                                                                tab,
                                                            )
                                                        }
                                                        className={`rounded-md px-2 py-0.5 text-[11px] font-medium capitalize transition-colors ${
                                                            attentionFilter ===
                                                            tab
                                                                ? 'bg-[#2FB36F] text-white shadow-xs'
                                                                : 'text-muted-foreground hover:text-foreground'
                                                        }`}
                                                    >
                                                            {tab}
                                                        </button>
                                                    ))}
                                                </div>
                                        </div>

                                        {visibleAttention.length === 0 ? (
                                            <p className="py-8 text-center text-xs text-muted-foreground">
                                                All clear — no items require
                                                attention.
                                            </p>
                                        ) : (
                                            <div className="min-h-0 flex-1 overflow-y-auto pr-1">
                                                <ul className="divide-y divide-border">
                                                    {visibleAttention.map(
                                                        (item) => (
                                                            <li key={item.id}>
                                                                <Link
                                                                    href={
                                                                        item.href
                                                                    }
                                                                    className={`flex items-center justify-between gap-3 rounded-md px-2 py-2.5 transition-colors hover:brightness-[0.98] ${
                                                                        item.severity ===
                                                                        'critical'
                                                                            ? 'bg-red-50/45 dark:bg-red-950/20'
                                                                            : item.severity ===
                                                                                'warning'
                                                                              ? 'bg-amber-50/40 dark:bg-amber-950/20'
                                                                              : 'hover:bg-muted/30'
                                                                    }`}
                                                                >
                                                                    <div className="flex min-w-0 items-start gap-2.5">
                                                                        {item.severity ===
                                                                        'critical' ? (
                                                                            <AlertTriangle className="mt-0.5 size-4 shrink-0 text-red-600" />
                                                                        ) : item.severity ===
                                                                          'warning' ? (
                                                                            <AlertTriangle className="mt-0.5 size-4 shrink-0 text-amber-600" />
                                                                        ) : (
                                                                            <Info className="mt-0.5 size-4 shrink-0 text-blue-600" />
                                                                        )}
                                                                        <div className="min-w-0">
                                                                            <p className="truncate text-xs font-medium text-foreground">
                                                                                {
                                                                                    item.title
                                                                                }
                                                                            </p>
                                                                            <p className="truncate text-[11px] text-muted-foreground">
                                                                                {
                                                                                    item.detail
                                                                                }
                                                                            </p>
                                                                        </div>
                                                                    </div>
                                                                    <ChevronRight className="size-4 shrink-0 text-muted-foreground" />
                                                                </Link>
                                                            </li>
                                                        ),
                                                    )}
                                                </ul>
                                            </div>
                                        )}
                                    </section>

                                    {analytics?.receivables
                                        ?.top_overdue_customers &&
                                    analytics.receivables.top_overdue_customers
                                        .length > 0
                                        ? (() => {
                                              const customers =
                                                  analytics.receivables
                                                      .top_overdue_customers;
                                              const maxAmt = Math.max(
                                                  ...customers.map(
                                                      (c) => c.amount,
                                                  ),
                                                  1,
                                              );
                                              return (
                                                  <section className="flex max-h-[22rem] min-h-0 min-w-0 flex-col overflow-hidden rounded-lg border border-border bg-card p-3 sm:p-4 lg:max-h-none lg:flex-[2]">
                                                      <div className="mb-2.5 flex shrink-0 items-center justify-between gap-2">
                                                          <h2 className="text-[15px] font-semibold text-foreground">
                                                              Top Overdue
                                                              Customers
                                                          </h2>
                                                          <div className="flex items-center gap-2.5">
                                                              <LiveDot />
                                                              {links.invoices ? (
                                                                  <Link
                                                                      href={`${links.invoices}${links.invoices.includes('?') ? '&' : '?'}payment_status=overdue`}
                                                                      className="text-xs font-medium text-[#2FB36F] hover:underline"
                                                                  >
                                                                      View overdue
                                                                      →
                                                                  </Link>
                                                              ) : null}
                                                          </div>
                                                      </div>
                                                      <div className="min-h-0 flex-1 space-y-3 overflow-y-auto pr-1">
                                                          {customers.map(
                                                              (c) => {
                                                                  const pct =
                                                                      Math.max(
                                                                          4,
                                                                          Math.round(
                                                                              (c.amount /
                                                                                  maxAmt) *
                                                                                  100,
                                                                          ),
                                                                      );
                                                                  const oldestDays =
                                                                      (
                                                                          c as {
                                                                              oldest_days?: number;
                                                                          }
                                                                      )
                                                                          .oldest_days;
                                                                  return (
                                                                      <div
                                                                          key={
                                                                              c.name
                                                                          }
                                                                          className="space-y-1"
                                                                      >
                                                                          <div className="flex items-center justify-between gap-2 text-xs">
                                                                              <span className="truncate font-medium text-foreground">
                                                                                  {
                                                                                      c.name
                                                                                  }
                                                                              </span>
                                                                              <span
                                                                                  title={formatInrFull(
                                                                                      c.amount,
                                                                                  )}
                                                                                  className="shrink-0 font-semibold text-red-700 tabular-nums dark:text-red-400"
                                                                              >
                                                                                  {formatInrCompact(
                                                                                      c.amount,
                                                                                  )}
                                                                              </span>
                                                                          </div>
                                                                          <div className="h-1.5 w-full overflow-hidden rounded-full bg-muted">
                                                                              <div
                                                                                  style={{
                                                                                      width: `${pct}%`,
                                                                                  }}
                                                                                  className="h-full rounded-full bg-red-600"
                                                                              />
                                                                          </div>
                                                                          <p className="text-[11px] text-muted-foreground tabular-nums">
                                                                              Overdue
                                                                              {oldestDays !==
                                                                              undefined
                                                                                  ? ` · oldest ${oldestDays} days`
                                                                                  : ''}{' '}
                                                                              ·{' '}
                                                                              {
                                                                                  c.count
                                                                              }{' '}
                                                                              invoice
                                                                              {c.count ===
                                                                              1
                                                                                  ? ''
                                                                                  : 's'}
                                                                          </p>
                                                                      </div>
                                                                  );
                                                              },
                                                          )}
                                                      </div>
                                                  </section>
                                              );
                                            })()
                                          : null}
                                    </div>
                                </div>
                            </div>
                        </div>
                    );
                })()}

                {/* Deferred Analytics Tabs */}
                {hasOperationalSections ||
                dashboard?.permissions.has_accounting ? (
                    <section className="mb-5 rounded-xl border border-border bg-card p-4 shadow-xs">
                        <div className="mb-4 flex flex-wrap items-center justify-between gap-2 border-b border-border pb-3">
                            <h2 className="flex items-center gap-2 text-sm font-semibold text-foreground">
                                <BarChart3 className="size-4 text-primary" />
                                Analytics
                            </h2>
                            <div className="flex flex-wrap gap-1.5">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant={
                                        activeTab === 'operations'
                                            ? 'default'
                                            : 'ghost'
                                    }
                                    onClick={() => setActiveTab('operations')}
                                >
                                    Operations
                                </Button>
                                {maySeeFreight &&
                                (dashboard?.permissions.has_ownfleet ||
                                    dashboard?.permissions.has_broker ||
                                    dashboard?.permissions.has_accounting) ? (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant={
                                            activeTab === 'financials'
                                                ? 'default'
                                                : 'ghost'
                                        }
                                        onClick={() =>
                                            setActiveTab('financials')
                                        }
                                    >
                                        Financials
                                    </Button>
                                ) : null}
                                {ownFleet?.entitled ? (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant={
                                            activeTab === 'assets'
                                                ? 'default'
                                                : 'ghost'
                                        }
                                        onClick={() => setActiveTab('assets')}
                                    >
                                        Fleet & Assets
                                    </Button>
                                ) : null}
                            </div>
                        </div>

                        <Deferred
                            data="analytics"
                            fallback={
                                <div className="grid gap-4 lg:grid-cols-2">
                                    <div className="h-52 animate-pulse rounded-lg bg-muted/50" />
                                    <div className="h-52 animate-pulse rounded-lg bg-muted/50" />
                                </div>
                            }
                        >
                            {activeTab === 'operations'
                                ? (() => {
                                      const statusRows: Array<{
                                          label: string;
                                          pending: number;
                                          inProgress: number;
                                          completed: number;
                                          cancelled: number;
                                      }> = [];

                                      const findVal = (
                                          mix: Array<{
                                              name: string;
                                              value: number;
                                          }>,
                                          name: string,
                                      ) =>
                                          mix.find((m) => m.name === name)
                                              ?.value ?? 0;

                                      if (
                                          analytics?.ownfleet ||
                                          analytics?.broker
                                      ) {
                                          statusRows.push({
                                              label: 'Bilty Status',
                                              pending:
                                                  (analytics?.ownfleet
                                                      ? findVal(
                                                            analytics.ownfleet
                                                                .status_mix,
                                                            'Pending',
                                                        )
                                                      : 0) +
                                                  (analytics?.broker
                                                      ? findVal(
                                                            analytics.broker
                                                                .status_mix,
                                                            'Pending',
                                                        )
                                                      : 0),
                                              inProgress:
                                                  (analytics?.ownfleet
                                                      ? findVal(
                                                            analytics.ownfleet
                                                                .status_mix,
                                                            'In Progress',
                                                        )
                                                      : 0) +
                                                  (analytics?.broker
                                                      ? findVal(
                                                            analytics.broker
                                                                .status_mix,
                                                            'In Progress',
                                                        )
                                                      : 0),
                                              completed:
                                                  (analytics?.ownfleet
                                                      ? findVal(
                                                            analytics.ownfleet
                                                                .status_mix,
                                                            'Completed',
                                                        )
                                                      : 0) +
                                                  (analytics?.broker
                                                      ? findVal(
                                                            analytics.broker
                                                                .status_mix,
                                                            'Delivered',
                                                        )
                                                      : 0),
                                              cancelled:
                                                  (analytics?.ownfleet
                                                      ? findVal(
                                                            analytics.ownfleet
                                                                .status_mix,
                                                            'Cancelled',
                                                        )
                                                      : 0) +
                                                  (analytics?.broker
                                                      ? findVal(
                                                            analytics.broker
                                                                .status_mix,
                                                            'Cancelled',
                                                        )
                                                      : 0),
                                          });
                                      }

                                      // Merge 6-month operational volume into consolidated purpose-based series
                                      const months =
                                          analytics?.ownfleet?.trend.map(
                                              (t) => t.month,
                                          ) ??
                                          analytics?.broker?.trend.map(
                                              (t) => t.month,
                                          ) ??
                                          analytics?.partload?.trend.map(
                                              (t) => t.month,
                                          ) ??
                                          [];

                                      const combinedTrend = months.map(
                                          (month, idx) => ({
                                              month,
                                              total_bilties:
                                                  (analytics?.ownfleet?.trend[
                                                      idx
                                                  ]?.trips ?? 0) +
                                                  (analytics?.broker?.trend[idx]
                                                      ?.lrs ?? 0) +
                                                  (analytics?.partload?.trend[
                                                      idx
                                                  ]?.bilties ?? 0),
                                              ...(analytics?.partload
                                                  ? {
                                                        inward_receipts:
                                                            analytics.partload
                                                                .trend[idx]
                                                                ?.inwards ?? 0,
                                                    }
                                                  : {}),
                                          }),
                                      );

                                      const volumeSeries = [
                                          {
                                              dataKey: 'total_bilties',
                                              name: 'Total Bilties / LRs',
                                              color: '#2563eb',
                                          },
                                          ...(analytics?.partload
                                              ? [
                                                    {
                                                        dataKey:
                                                            'inward_receipts',
                                                        name: 'Inward Receipts',
                                                        color: '#d97706',
                                                    },
                                                ]
                                              : []),
                                      ];

                                      return (
                                          <div className="grid gap-5 lg:grid-cols-5">
                                              {statusRows.length > 0 ? (
                                                  <div className="space-y-3 lg:col-span-2">
                                                      <div className="flex items-center justify-between gap-2">
                                                          <h3 className="text-xs font-semibold text-foreground">
                                                              Status Breakdown
                                                          </h3>
                                                          <span className="text-[11px] text-muted-foreground">
                                                              All-time
                                                          </span>
                                                      </div>
                                                      <div className="space-y-3">
                                                          {statusRows.map(
                                                              (row) => {
                                                                  const total =
                                                                      row.pending +
                                                                      row.inProgress +
                                                                      row.completed +
                                                                      row.cancelled;
                                                                  const pct = (
                                                                      n: number,
                                                                  ) =>
                                                                      total > 0
                                                                          ? Math.round(
                                                                                (n /
                                                                                    total) *
                                                                                    100,
                                                                            )
                                                                          : 0;
                                                                  return (
                                                                      <div
                                                                          key={
                                                                              row.label
                                                                          }
                                                                          className="space-y-1.5"
                                                                      >
                                                                          <div className="flex items-center justify-between text-xs">
                                                                              <span className="font-medium text-foreground">
                                                                                  {
                                                                                      row.label
                                                                                  }
                                                                              </span>
                                                                              <span className="text-muted-foreground tabular-nums">
                                                                                  {
                                                                                      total
                                                                                  }{' '}
                                                                                  total
                                                                              </span>
                                                                          </div>
                                                                          <div className="flex h-2.5 w-full overflow-hidden rounded-full bg-muted">
                                                                              {row.completed >
                                                                              0 ? (
                                                                                  <div
                                                                                      style={{
                                                                                          width: `${pct(row.completed)}%`,
                                                                                      }}
                                                                                      className="bg-emerald-600"
                                                                                      title={`Completed: ${row.completed} (${pct(row.completed)}%)`}
                                                                                  />
                                                                              ) : null}
                                                                              {row.inProgress >
                                                                              0 ? (
                                                                                  <div
                                                                                      style={{
                                                                                          width: `${pct(row.inProgress)}%`,
                                                                                      }}
                                                                                      className="bg-blue-600"
                                                                                      title={`In Progress: ${row.inProgress} (${pct(row.inProgress)}%)`}
                                                                                  />
                                                                              ) : null}
                                                                              {row.pending >
                                                                              0 ? (
                                                                                  <div
                                                                                      style={{
                                                                                          width: `${pct(row.pending)}%`,
                                                                                      }}
                                                                                      className="bg-amber-500"
                                                                                      title={`Pending: ${row.pending} (${pct(row.pending)}%)`}
                                                                                  />
                                                                              ) : null}
                                                                              {row.cancelled >
                                                                              0 ? (
                                                                                  <div
                                                                                      style={{
                                                                                          width: `${pct(row.cancelled)}%`,
                                                                                      }}
                                                                                      className="bg-destructive"
                                                                                      title={`Cancelled: ${row.cancelled} (${pct(row.cancelled)}%)`}
                                                                                  />
                                                                              ) : null}
                                                                          </div>
                                                                          <div className="flex flex-wrap gap-x-3 gap-y-0.5 text-[11px] text-muted-foreground tabular-nums">
                                                                              <span>
                                                                                  Completed{' '}
                                                                                  {
                                                                                      row.completed
                                                                                  }{' '}
                                                                                  (
                                                                                  {pct(
                                                                                      row.completed,
                                                                                  )}
                                                                                  %)
                                                                              </span>
                                                                              <span>
                                                                                  In
                                                                                  Progress{' '}
                                                                                  {
                                                                                      row.inProgress
                                                                                  }
                                                                              </span>
                                                                              <span>
                                                                                  Pending{' '}
                                                                                  {
                                                                                      row.pending
                                                                                  }
                                                                              </span>
                                                                              {row.cancelled >
                                                                              0 ? (
                                                                                  <span>
                                                                                      Cancelled{' '}
                                                                                      {
                                                                                          row.cancelled
                                                                                      }
                                                                                  </span>
                                                                              ) : null}
                                                                          </div>
                                                                      </div>
                                                                  );
                                                              },
                                                          )}
                                                      </div>
                                                      <div className="flex flex-wrap gap-3 border-t border-border pt-2 text-[11px] text-muted-foreground">
                                                          <span className="flex items-center gap-1">
                                                              <span className="size-2 rounded-full bg-emerald-600" />
                                                              Completed
                                                          </span>
                                                          <span className="flex items-center gap-1">
                                                              <span className="size-2 rounded-full bg-blue-600" />
                                                              In Progress
                                                          </span>
                                                          <span className="flex items-center gap-1">
                                                              <span className="size-2 rounded-full bg-amber-500" />
                                                              Pending
                                                          </span>
                                                          <span className="flex items-center gap-1">
                                                              <span className="size-2 rounded-full bg-destructive" />
                                                              Cancelled
                                                          </span>
                                                      </div>
                                                  </div>
                                              ) : null}

                                              {volumeSeries.length > 0 ? (
                                                  <div
                                                      className={
                                                          statusRows.length > 0
                                                              ? 'lg:col-span-3'
                                                              : 'lg:col-span-5'
                                                      }
                                                  >
                                                      <div className="mb-2 flex items-center justify-between gap-2">
                                                          <h3 className="text-xs font-semibold text-foreground">
                                                              Monthly
                                                              Operational Volume
                                                          </h3>
                                                          <span className="text-[11px] text-muted-foreground">
                                                              Last 6 months
                                                              (independent of
                                                              period filter)
                                                          </span>
                                                      </div>
                                                      <DashboardTrendBarChart
                                                          data={combinedTrend}
                                                          series={volumeSeries}
                                                          height={200}
                                                      />
                                                  </div>
                                              ) : null}
                                          </div>
                                      );
                                  })()
                                : null}

                            {activeTab === 'financials' && maySeeFreight
                                ? (() => {
                                      const hasOwn = Boolean(
                                          analytics?.ownfleet,
                                      );
                                      const hasBroker = Boolean(
                                          analytics?.broker,
                                      );

                                      const ownF =
                                          dashboard?.financials.ownfleet;
                                      const brkF = dashboard?.financials.broker;
                                      const totalFreight =
                                          (ownF ? Number(ownF.freight) : 0) +
                                          (brkF
                                              ? Number(brkF.customer_freight)
                                              : 0);
                                      const totalDirectCosts =
                                          (ownF ? Number(ownF.expenses) : 0) +
                                          (brkF
                                              ? Number(brkF.lorry_hire_cost)
                                              : 0);
                                      const totalMargin =
                                          (ownF ? Number(ownF.profit) : 0) +
                                          (brkF ? Number(brkF.profit) : 0);
                                      const marginPct =
                                          totalFreight > 0
                                              ? (
                                                    (totalMargin /
                                                        totalFreight) *
                                                    100
                                                ).toFixed(1)
                                              : '0.0';

                                      const trendMonths =
                                          analytics?.ownfleet?.trend.map(
                                              (t) => t.month,
                                          ) ??
                                          analytics?.broker?.trend.map(
                                              (t) => t.month,
                                          ) ??
                                          [];
                                      const consolidatedFinTrend =
                                          trendMonths.map((month, idx) => {
                                              const o =
                                                  analytics?.ownfleet?.trend[
                                                      idx
                                                  ];
                                              const b =
                                                  analytics?.broker?.trend[idx];
                                              return {
                                                  month,
                                                  freight:
                                                      (o?.freight ?? 0) +
                                                      (b?.freight ?? 0),
                                                  direct_costs:
                                                      (o?.expenses ?? 0) +
                                                      (b?.hire_cost ?? 0),
                                                  margin:
                                                      (o?.profit ?? 0) +
                                                      (b?.profit ?? 0),
                                              };
                                          });

                                      return (
                                          <div className="space-y-5">
                                              {/* Consolidated Revenue & Direct Cost Summary */}
                                              {ownF || brkF ? (
                                                  <div className="rounded-lg border border-border bg-muted/20 p-3.5">
                                                      <div className="mb-2.5 flex flex-wrap items-center justify-between gap-2 text-xs">
                                                          <span className="font-semibold text-foreground">
                                                              Revenue &amp;
                                                              Direct Cost
                                                              Summary
                                                          </span>
                                                          <span className="text-muted-foreground">
                                                              {
                                                                  dashboard
                                                                      ?.period
                                                                      .label
                                                              }
                                                          </span>
                                                      </div>
                                                      <div className="grid grid-cols-2 gap-3 text-xs tabular-nums sm:grid-cols-4">
                                                          <div>
                                                              <p className="whitespace-nowrap text-[11px] text-muted-foreground">
                                                                  Operational
                                                                  Freight
                                                              </p>
                                                              <p className="font-semibold text-foreground">
                                                                  {formatInrCompact(
                                                                      totalFreight,
                                                                  )}
                                                              </p>
                                                          </div>
                                                          <div>
                                                              <p className="whitespace-nowrap text-[11px] text-muted-foreground">
                                                                  Direct Costs
                                                              </p>
                                                              <p className="font-semibold text-foreground">
                                                                  {formatInrCompact(
                                                                      totalDirectCosts,
                                                                  )}
                                                              </p>
                                                          </div>
                                                          <div>
                                                              <p className="whitespace-nowrap text-[11px] text-muted-foreground">
                                                                  Calculated
                                                                  Margin
                                                              </p>
                                                              <p
                                                                  className={`font-semibold ${profitTextClass(totalMargin)}`}
                                                              >
                                                                  {formatInrCompact(
                                                                      totalMargin,
                                                                  )}
                                                              </p>
                                                          </div>
                                                          <div>
                                                              <p className="whitespace-nowrap text-[11px] text-muted-foreground">
                                                                  Margin %
                                                              </p>
                                                              <p className="font-semibold text-foreground">
                                                                  {marginPct}%
                                                              </p>
                                                          </div>
                                                      </div>
                                                      <p className="mt-2 text-[11px] text-muted-foreground">
                                                          {dashboard?.permissions
                                                              .has_partload
                                                              ? 'Calculation scope: includes trips and hired dispatches with recorded direct costs only. Shipments without a cost ledger and overheads are excluded — not total net profit.'
                                                              : 'Calculation scope: freight minus recorded direct operating costs (trip expenses and lorry hire). Overheads are excluded — not total net profit.'}
                                                      </p>
                                                  </div>
                                              ) : dashboard?.permissions
                                                    .has_partload ? (
                                                  <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50/80 px-3 py-2 text-xs dark:border-slate-800 dark:bg-slate-900/50">
                                                      <span className="font-medium text-slate-700 dark:text-slate-300">
                                                          Operating Profit
                                                      </span>
                                                      <span className="text-muted-foreground">
                                                          Not available — no
                                                          direct cost ledger for
                                                          current activity
                                                      </span>
                                                  </div>
                                              ) : null}

                                              {/* Consolidated Monthly Financial Trend */}
                                              {hasOwn || hasBroker ? (
                                                  <div>
                                                      <div className="mb-2 flex items-center gap-2">
                                                          <h3 className="text-xs font-semibold text-foreground">
                                                              Monthly Financial
                                                              Trend
                                                          </h3>
                                                          <span className="text-[11px] text-muted-foreground">
                                                              Last 6 months
                                                          </span>
                                                      </div>

                                                      <DashboardTrendLineChart
                                                          data={
                                                              consolidatedFinTrend
                                                          }
                                                          currency
                                                          height={200}
                                                          series={[
                                                              {
                                                                  dataKey:
                                                                      'freight',
                                                                  name: 'Freight',
                                                                  color: '#2563eb',
                                                              },
                                                              {
                                                                  dataKey:
                                                                      'direct_costs',
                                                                  name: 'Direct Costs',
                                                                  color: '#d97706',
                                                              },
                                                              {
                                                                  dataKey:
                                                                      'margin',
                                                                  name: 'Calculated Margin',
                                                                  color: '#16a34a',
                                                              },
                                                          ]}
                                                      />
                                                  </div>
                                              ) : null}

                                              {/* Invoice vs Collection */}
                                              {analytics?.receivables ? (
                                                  <div className="space-y-4 border-t border-border pt-4">
                                                      <div>
                                                          <div className="mb-2 flex items-center justify-between gap-2">
                                                              <h3 className="text-xs font-semibold text-foreground">
                                                                  Invoice vs
                                                                  Collection
                                                              </h3>
                                                              <span className="text-[11px] text-muted-foreground">
                                                                  Last 6 months
                                                                  · Due in 7d:{' '}
                                                                  {
                                                                      analytics
                                                                          .receivables
                                                                          .upcoming_collections
                                                                          .count
                                                                  }{' '}
                                                                  (
                                                                  {formatInrCompact(
                                                                      analytics
                                                                          .receivables
                                                                          .upcoming_collections
                                                                          .amount,
                                                                  )}
                                                                  )
                                                              </span>
                                                          </div>
                                                          <DashboardTrendBarChart
                                                              data={
                                                                  analytics
                                                                      .receivables
                                                                      .invoice_vs_collection
                                                              }
                                                              currency
                                                              height={180}
                                                              series={[
                                                                  {
                                                                      dataKey:
                                                                          'invoiced',
                                                                      name: 'Invoiced',
                                                                      color: '#2563eb',
                                                                  },
                                                                  {
                                                                      dataKey:
                                                                          'collected',
                                                                      name: 'Collected',
                                                                      color: '#16a34a',
                                                                  },
                                                              ]}
                                                          />
                                                      </div>
                                                  </div>
                                              ) : null}

                                              {/* Compact Grouped Accounting Overview */}
                                              {analytics?.accounting
                                                  ? (() => {
                                                        const findAcc = (
                                                            k: string,
                                                        ) =>
                                                            analytics.accounting?.find(
                                                                (m) =>
                                                                    m.key === k,
                                                            );
                                                        const cash =
                                                            findAcc('cash');
                                                        const bank =
                                                            findAcc('bank');
                                                        const rev =
                                                            findAcc('revenue');
                                                        const net =
                                                            findAcc(
                                                                'net_profit',
                                                            );
                                                        const netVal = Number(
                                                            net?.amount ?? 0,
                                                        );

                                                        return (
                                                            <div className="border-t border-border pt-4">
                                                                <div className="mb-2.5 flex items-center justify-between gap-2">
                                                                    <div className="flex items-center gap-2">
                                                                        <h3 className="text-xs font-semibold text-foreground">
                                                                            Accounting
                                                                            Overview
                                                                        </h3>
                                                                        <span className="text-[11px] text-muted-foreground">
                                                                            Current
                                                                            Financial
                                                                            Year
                                                                            (GL)
                                                                        </span>
                                                                    </div>
                                                                    {links.accounting_workspace ? (
                                                                        <Button
                                                                            asChild
                                                                            size="sm"
                                                                            variant="outline"
                                                                            className="h-7 px-2.5 text-xs"
                                                                        >
                                                                            <Link
                                                                                href={
                                                                                    links.accounting_workspace
                                                                                }
                                                                            >
                                                                                Open
                                                                                Accounting
                                                                            </Link>
                                                                        </Button>
                                                                    ) : null}
                                                                </div>
                                                                <div className="grid grid-cols-2 gap-3 rounded-lg border border-border bg-muted/20 p-3 tabular-nums sm:grid-cols-4">
                                                                    <div>
                                                                        <p className="text-[11px] text-muted-foreground">
                                                                            Cash
                                                                            Balance
                                                                        </p>
                                                                        <p className="text-sm font-semibold text-foreground">
                                                                            {formatInrFull(
                                                                                cash?.amount ??
                                                                                    '0.00',
                                                                            )}
                                                                        </p>
                                                                    </div>
                                                                    <div>
                                                                        <p className="text-[11px] text-muted-foreground">
                                                                            Bank
                                                                            Balance
                                                                        </p>
                                                                        <p className="text-sm font-semibold text-foreground">
                                                                            {formatInrFull(
                                                                                bank?.amount ??
                                                                                    '0.00',
                                                                            )}
                                                                        </p>
                                                                    </div>
                                                                    <div>
                                                                        <p className="whitespace-nowrap text-[11px] text-muted-foreground">
                                                                            Accounting Revenue
                                                                        </p>
                                                                        <p className="text-sm font-semibold text-foreground">
                                                                            {formatInrFull(
                                                                                rev?.amount ??
                                                                                    '0.00',
                                                                            )}
                                                                        </p>
                                                                    </div>
                                                                    <div>
                                                                        <p className="text-[11px] text-muted-foreground">
                                                                            {netVal <
                                                                            0
                                                                                ? 'Net Loss'
                                                                                : 'Net Profit'}
                                                                        </p>
                                                                        <p
                                                                            className={`text-sm font-semibold ${profitTextClass(netVal)}`}
                                                                        >
                                                                            {formatInrFull(
                                                                                Math.abs(
                                                                                    netVal,
                                                                                ),
                                                                            )}
                                                                        </p>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        );
                                                    })()
                                                  : null}
                                          </div>
                                      );
                                  })()
                                : null}

                            {activeTab === 'assets' ? (
                                <div className="space-y-4">
                                    {(() => {
                                        const fs = analytics?.fleet_utilization?.fleet_status;
                                        const hasFleetStatus = Boolean(ownFleet?.entitled);
                                        const totalTrucks = fs?.total_trucks ?? ownFleet?.metrics.own_vehicles ?? 0;
                                        const onTripTrucks = fs?.on_trip ?? ownFleet?.metrics.vehicles_on_trip ?? 0;
                                        const availableTrucks = fs?.available ?? ownFleet?.metrics.available_vehicles ?? 0;
                                        const idleTrucksCount = fs?.idle ?? 0;
                                        const unavailableTrucks = fs?.unavailable ?? 0;

                                        const util = analytics?.fleet_utilization?.utilization ?? null;
                                        const availableDays = Math.max(util?.available_days ?? 0, 1);
                                        const runningPct = util
                                            ? Math.min(100, Math.round((util.running_days / availableDays) * 1000) / 10)
                                            : 0;
                                        const idlePct = util
                                            ? Math.min(100, Math.round((util.idle_days / availableDays) * 1000) / 10)
                                            : 0;
                                        const unavailableDays = util?.unavailable_days ?? 0;
                                        const totalWindowDays = Math.max((util?.available_days ?? 0) + unavailableDays, 1);
                                        const inactivePct = util
                                            ? Math.min(100, Math.round((unavailableDays / totalWindowDays) * 1000) / 10)
                                            : 0;
                                        const formatUtilPeriodDate = (iso: string) => {
                                            const d = new Date(`${iso}T00:00:00`);
                                            if (Number.isNaN(d.getTime())) return iso;
                                            const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
                                            return `${d.getDate()}/${months[d.getMonth()]}/${d.getFullYear()}`;
                                        };
                                        const gaugeRadius = 40;
                                        const gaugeCircumference = 2 * Math.PI * gaugeRadius;
                                        const gaugePct = Math.max(0, Math.min(100, util?.rate ?? 0));
                                        const gaugeDashOffset =
                                            gaugeCircumference - (gaugePct / 100) * gaugeCircumference;
                                        const displayTotalFleet = fs?.total_trucks ?? util?.total_fleet ?? 0;
                                        const reportHref =
                                            util && links.ownfleet_reports
                                                ? `${links.ownfleet_reports}?report=vehicle_utilization&from_date=${util.from}&to_date=${util.to}`
                                                : null;

                                        if (!hasFleetStatus && !util) return null;

                                        return (
                                            <div className={`grid gap-4 ${hasFleetStatus && util ? 'lg:grid-cols-2' : 'grid-cols-1'}`}>
                                                {hasFleetStatus ? (
                                                    <div className="flex flex-col rounded-lg border border-border bg-card p-3.5">
                                                        <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                                                            <div>
                                                                <h3 className="flex items-center gap-1.5 text-sm font-semibold text-foreground">
                                                                    <Truck className="size-4 text-[#2FB36F]" />
                                                                    Fleet Status
                                                                </h3>
                                                                <p className="text-[11px] text-muted-foreground">
                                                                    Current deployment of fleet
                                                                </p>
                                                            </div>
                                                            <div className="flex items-center gap-2">
                                                                <LiveDot />
                                                                {ownFleet?.links.own_vehicles ? (
                                                                    <Link
                                                                        href={ownFleet.links.own_vehicles}
                                                                        className="text-xs font-medium text-[#2FB36F] hover:underline"
                                                                    >
                                                                        Manage →
                                                                    </Link>
                                                                ) : null}
                                                            </div>
                                                        </div>

                                                        <div className="grid grid-cols-2 gap-2.5">
                                                            <MetricCard
                                                                label="Total Trucks"
                                                                value={totalTrucks}
                                                                icon={Truck}
                                                                tone="neutral"
                                                                className="col-span-2"
                                                            />
                                                            <MetricCard
                                                                label="On Trip"
                                                                value={onTripTrucks}
                                                                icon={Activity}
                                                                tone="blue"
                                                            />
                                                            <MetricCard
                                                                label="Available"
                                                                value={availableTrucks}
                                                                icon={CheckCircle2}
                                                                tone="green"
                                                            />
                                                            <MetricCard
                                                                label="Idle"
                                                                value={idleTrucksCount}
                                                                icon={Clock}
                                                                tone="amber"
                                                            />
                                                            <MetricCard
                                                                label="Unavailable"
                                                                value={unavailableTrucks}
                                                                hint="Inactive"
                                                                icon={Ban}
                                                                tone="neutral"
                                                            />
                                                        </div>
                                                    </div>
                                                ) : null}

                                                {util ? (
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
                                                            <div className="flex items-center gap-2">
                                                                <span className="rounded-md border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-800 tabular-nums dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-300">
                                                                    {Number(util.rate).toFixed(1)}%
                                                                </span>
                                                                {reportHref ? (
                                                                    <Link
                                                                        href={reportHref}
                                                                        className="text-xs font-medium text-[#2FB36F] hover:underline"
                                                                    >
                                                                        Full report →
                                                                    </Link>
                                                                ) : null}
                                                            </div>
                                                        </div>

                                                        <div className="grid flex-1 items-center gap-4 sm:grid-cols-[110px_1fr]">
                                                            {/* Radial Donut Gauge */}
                                                            <div className="mx-auto flex flex-col items-center">
                                                                <div className="relative size-24">
                                                                    <svg className="size-24 -rotate-90" viewBox="0 0 100 100">
                                                                        <circle
                                                                            cx="50"
                                                                            cy="50"
                                                                            r={gaugeRadius}
                                                                            fill="none"
                                                                            stroke="currentColor"
                                                                            strokeWidth="10"
                                                                            className="text-muted/60"
                                                                        />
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
                                                                            className={
                                                                                gaugePct >= 70
                                                                                    ? 'text-emerald-500'
                                                                                    : gaugePct >= 40
                                                                                      ? 'text-amber-500'
                                                                                      : 'text-orange-500'
                                                                            }
                                                                        />
                                                                    </svg>
                                                                    <div className="absolute inset-0 flex flex-col items-center justify-center">
                                                                        <span className="text-lg font-bold leading-none text-foreground tabular-nums">
                                                                            {Math.round(gaugePct)}%
                                                                        </span>
                                                                        <span className="mt-0.5 text-[10px] text-muted-foreground">
                                                                            Utilization
                                                                        </span>
                                                                    </div>
                                                                </div>
                                                            </div>

                                                            {/* Simple Text Rows (No Inner Cards) */}
                                                            <dl className="divide-y divide-border text-xs tabular-nums">
                                                                <div className="flex items-center justify-between py-1.5">
                                                                    <dt className="flex items-center gap-2 text-muted-foreground">
                                                                        <Truck className="size-3.5 text-slate-500" />
                                                                        Total Fleet
                                                                    </dt>
                                                                    <dd className="font-semibold text-foreground">
                                                                        {displayTotalFleet}
                                                                    </dd>
                                                                </div>
                                                                <div className="flex items-center justify-between py-1.5">
                                                                    <dt className="flex items-center gap-2 text-muted-foreground">
                                                                        <Calendar className="size-3.5 text-blue-600 dark:text-blue-400" />
                                                                        Available Days
                                                                    </dt>
                                                                    <dd className="font-semibold text-foreground">
                                                                        {util.available_days}
                                                                    </dd>
                                                                </div>
                                                                <div className="flex items-center justify-between py-1.5">
                                                                    <dt className="flex items-center gap-2 text-muted-foreground">
                                                                        <Activity className="size-3.5 text-emerald-600 dark:text-emerald-400" />
                                                                        Running Days
                                                                    </dt>
                                                                    <dd className="font-semibold text-emerald-700 dark:text-emerald-400">
                                                                        {util.running_days}
                                                                    </dd>
                                                                </div>
                                                                <div className="flex items-center justify-between py-1.5">
                                                                    <dt className="flex items-center gap-2 text-muted-foreground">
                                                                        <Clock className="size-3.5 text-amber-600 dark:text-amber-400" />
                                                                        Idle Days
                                                                    </dt>
                                                                    <dd className="font-semibold text-amber-700 dark:text-amber-400">
                                                                        {util.idle_days}
                                                                    </dd>
                                                                </div>
                                                                <div className="flex items-center justify-between py-1.5">
                                                                    <dt className="flex items-center gap-2 text-muted-foreground">
                                                                        <Ban className="size-3.5 text-slate-500" />
                                                                        Unavailable Days
                                                                    </dt>
                                                                    <dd className="font-semibold text-slate-600 dark:text-slate-300">
                                                                        {unavailableDays}
                                                                    </dd>
                                                                </div>
                                                            </dl>
                                                        </div>

                                                        {/* Horizontal Breakdown Bar */}
                                                        <div className="mt-3 space-y-1.5 border-t border-border pt-2.5">
                                                            <div className="flex h-2 w-full overflow-hidden rounded-full bg-muted">
                                                                <div
                                                                    className="bg-emerald-500"
                                                                    style={{ width: `${Math.min(100, Math.round((util.running_days / totalWindowDays) * 1000) / 10)}%` }}
                                                                    title={`Running ${util.running_days} days`}
                                                                />
                                                                <div
                                                                    className="bg-amber-400"
                                                                    style={{ width: `${Math.min(100, Math.round((util.idle_days / totalWindowDays) * 1000) / 10)}%` }}
                                                                    title={`Idle ${util.idle_days} days`}
                                                                />
                                                                {unavailableDays > 0 ? (
                                                                    <div
                                                                        className="bg-slate-400"
                                                                        style={{ width: `${inactivePct}%` }}
                                                                        title={`Inactive ${unavailableDays} days`}
                                                                    />
                                                                ) : null}
                                                            </div>
                                                            <div className="flex flex-wrap gap-4 text-[11px] text-muted-foreground tabular-nums">
                                                                <span className="inline-flex items-center gap-1.5">
                                                                    <span className="size-2 rounded-full bg-emerald-500" />
                                                                    Running {runningPct}%
                                                                </span>
                                                                <span className="inline-flex items-center gap-1.5">
                                                                    <span className="size-2 rounded-full bg-amber-400" />
                                                                    Idle {idlePct}%
                                                                </span>
                                                                <span className="inline-flex items-center gap-1.5">
                                                                    <span className="size-2 rounded-full bg-slate-400" />
                                                                    Inactive {inactivePct}%
                                                                </span>
                                                            </div>
                                                        </div>
                                                    </div>
                                                ) : null}
                                            </div>
                                        );
                                    })()}

                                    {analytics?.fleet_utilization
                                        ? (() => {
                                              const thresholds =
                                                  analytics.fleet_utilization
                                                      .idle_thresholds;
                                              const idleTrucks =
                                                  analytics.fleet_utilization
                                                      .idle_trucks;
                                              const filteredIdle = idleTrucks
                                                  .filter((truck) => {
                                                      if (
                                                          idleFilter ===
                                                          'default'
                                                      )
                                                          return (
                                                              truck.idle_days >=
                                                              thresholds.default_filter_days
                                                          );
                                                      if (
                                                          idleFilter ===
                                                          'attention'
                                                      ) {
                                                          return (
                                                              truck.idle_days >
                                                                  thresholds.normal_max &&
                                                              truck.idle_days <=
                                                                  thresholds.attention_max
                                                          );
                                                      }
                                                      if (
                                                          idleFilter ===
                                                          'prolonged'
                                                      ) {
                                                          return (
                                                              truck.idle_days >
                                                                  thresholds.attention_max &&
                                                              truck.idle_days <=
                                                                  thresholds.prolonged_max
                                                          );
                                                      }
                                                      if (
                                                          idleFilter ===
                                                          'critical'
                                                      )
                                                          return (
                                                              truck.idle_days >
                                                              thresholds.prolonged_max
                                                          );
                                                      return (
                                                          truck.idle_days >= 1
                                                      );
                                                  })
                                                  .filter((truck) => {
                                                      const q = idleSearch
                                                          .trim()
                                                          .toLowerCase();
                                                      if (q === '') return true;
                                                      return truck.registration_number
                                                          .toLowerCase()
                                                          .includes(q);
                                                  });

                                              return (
                                                  <div className="space-y-4">

                                                      <div>
                                                          <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                                                              <div>
                                                                  <h3 className="text-xs font-semibold text-foreground">
                                                                      Idle
                                                                      Trucks
                                                                  </h3>
                                                                  <p className="text-[11px] text-muted-foreground">
                                                                      Active own
                                                                      vehicles
                                                                      not
                                                                      currently
                                                                      on trip
                                                                  </p>
                                                              </div>
                                                              <input
                                                                  type="search"
                                                                  value={
                                                                      idleSearch
                                                                  }
                                                                  onChange={(
                                                                      e,
                                                                  ) =>
                                                                      setIdleSearch(
                                                                          e
                                                                              .target
                                                                              .value,
                                                                      )
                                                                  }
                                                                  placeholder="Search truck"
                                                                  className="h-7 w-36 rounded-md border border-border bg-background px-2 text-xs"
                                                              />
                                                          </div>
                                                          <div className="mb-2 inline-flex max-w-full flex-nowrap items-center gap-1 overflow-x-auto rounded-lg border border-border bg-muted/40 p-0.5">
                                                              {(
                                                                  [
                                                                      {
                                                                          key: 'default',
                                                                          label: `Not used ${thresholds.default_filter_days}+ d`,
                                                                      },
                                                                      {
                                                                          key: 'attention',
                                                                          label: `Attention ${thresholds.normal_max + 1}–${thresholds.attention_max} d`,
                                                                      },
                                                                      {
                                                                          key: 'prolonged',
                                                                          label: `Prolonged ${thresholds.attention_max + 1}–${thresholds.prolonged_max} d`,
                                                                      },
                                                                      {
                                                                          key: 'critical',
                                                                          label: `Critical ${thresholds.prolonged_max + 1}+ d`,
                                                                      },
                                                                      {
                                                                          key: 'all',
                                                                          label: 'All idle',
                                                                      },
                                                                  ] as const
                                                              ).map((opt) => (
                                                                  <button
                                                                      key={
                                                                          opt.key
                                                                      }
                                                                      type="button"
                                                                      onClick={() =>
                                                                          setIdleFilter(
                                                                              opt.key,
                                                                          )
                                                                      }
                                                                      className={`shrink-0 whitespace-nowrap rounded-md px-2 py-0.5 text-[11px] font-medium transition-colors ${
                                                                          idleFilter ===
                                                                          opt.key
                                                                              ? 'bg-[#2FB36F] text-white shadow-xs'
                                                                              : 'text-muted-foreground hover:text-foreground'
                                                                      }`}
                                                                  >
                                                                      {
                                                                          opt.label
                                                                      }
                                                                  </button>
                                                              ))}
                                                          </div>
                                                          {/* Mobile Idle Trucks List (zero horizontal scroll) */}
                                                          <div className="space-y-2 sm:hidden">
                                                              {filteredIdle.length === 0 ? (
                                                                  <p className="rounded-lg border border-border py-6 text-center text-xs text-muted-foreground">
                                                                      No trucks match this idle filter.
                                                                  </p>
                                                              ) : (
                                                                  filteredIdle.map((truck) => {
                                                                      const statusMeta =
                                                                          truck.idle_days > thresholds.prolonged_max
                                                                              ? {
                                                                                    label: 'Critical',
                                                                                    badge: 'border-red-200 bg-red-50 text-red-700 dark:border-red-900/60 dark:bg-red-950/40 dark:text-red-400',
                                                                                    text: 'text-red-700 dark:text-red-400',
                                                                                }
                                                                              : truck.idle_days > thresholds.attention_max
                                                                                ? {
                                                                                      label: 'Prolonged',
                                                                                      badge: 'border-orange-200 bg-orange-50 text-orange-700 dark:border-orange-900/60 dark:bg-orange-950/40 dark:text-orange-400',
                                                                                      text: 'text-orange-700 dark:text-orange-400',
                                                                                  }
                                                                                : truck.idle_days > thresholds.normal_max
                                                                                  ? {
                                                                                        label: 'Attention',
                                                                                        badge: 'border-amber-200 bg-amber-50 text-amber-700 dark:border-amber-900/60 dark:bg-amber-950/40 dark:text-amber-400',
                                                                                        text: 'text-amber-700 dark:text-amber-400',
                                                                                    }
                                                                                  : {
                                                                                        label: 'Normal',
                                                                                        badge: 'border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-900/60 dark:bg-emerald-950/40 dark:text-emerald-400',
                                                                                        text: 'text-emerald-700 dark:text-emerald-400',
                                                                                    };
                                                                      return (
                                                                          <div
                                                                              key={`m-${truck.id}`}
                                                                              className="flex items-center justify-between gap-2 rounded-lg border border-border bg-card px-3 py-2 text-xs tabular-nums"
                                                                          >
                                                                              <div className="min-w-0">
                                                                                  <p className="truncate font-semibold text-foreground">
                                                                                      {truck.registration_number}
                                                                                  </p>
                                                                                  <p className="text-[11px] text-muted-foreground">
                                                                                      Last:{' '}
                                                                                      {truck.last_trip_end
                                                                                          ? formatDisplayDate(truck.last_trip_end)
                                                                                          : '—'}
                                                                                  </p>
                                                                              </div>
                                                                              <div className="flex shrink-0 items-center gap-2">
                                                                                  <span
                                                                                      className={`inline-flex items-center rounded-md border px-2 py-0.5 text-[10px] font-medium ${statusMeta.badge}`}
                                                                                  >
                                                                                      {statusMeta.label}
                                                                                  </span>
                                                                                  <span className={`font-semibold ${statusMeta.text}`}>
                                                                                      {truck.idle_days} d
                                                                                  </span>
                                                                              </div>
                                                                          </div>
                                                                      );
                                                                  })
                                                              )}
                                                          </div>

                                                          <div className="hidden max-h-56 overflow-auto rounded-lg border border-border sm:block">
                                                              <table className="w-full text-left text-xs">
                                                                  <thead className="sticky top-0 bg-muted/80 text-muted-foreground">
                                                                      <tr>
                                                                          <th className="px-3 py-2 font-medium">
                                                                              Truck
                                                                          </th>
                                                                          <th className="px-3 py-2 font-medium">
                                                                              Last trip end
                                                                          </th>
                                                                          <th className="px-3 py-2 font-medium">
                                                                              Status
                                                                          </th>
                                                                          <th className="px-3 py-2 text-right font-medium">
                                                                              Idle Days
                                                                          </th>
                                                                      </tr>
                                                                  </thead>
                                                                  <tbody className="divide-y divide-border tabular-nums">
                                                                      {filteredIdle.length ===
                                                                      0 ? (
                                                                          <tr>
                                                                              <td
                                                                                  colSpan={
                                                                                      4
                                                                                  }
                                                                                  className="px-3 py-6 text-center text-muted-foreground"
                                                                              >
                                                                                  No
                                                                                  trucks
                                                                                  match
                                                                                  this
                                                                                  idle
                                                                                  filter.
                                                                              </td>
                                                                          </tr>
                                                                      ) : (
                                                                          filteredIdle.map(
                                                                              (
                                                                                  truck,
                                                                              ) => {
                                                                                  const statusMeta =
                                                                                      truck.idle_days >
                                                                                      thresholds.prolonged_max
                                                                                          ? {
                                                                                                label: 'Critical',
                                                                                                badge: 'border-red-200 bg-red-50 text-red-700 dark:border-red-900/60 dark:bg-red-950/40 dark:text-red-400',
                                                                                                text: 'text-red-700 dark:text-red-400',
                                                                                            }
                                                                                          : truck.idle_days >
                                                                                              thresholds.attention_max
                                                                                            ? {
                                                                                                  label: 'Prolonged',
                                                                                                  badge: 'border-orange-200 bg-orange-50 text-orange-700 dark:border-orange-900/60 dark:bg-orange-950/40 dark:text-orange-400',
                                                                                                  text: 'text-orange-700 dark:text-orange-400',
                                                                                              }
                                                                                            : truck.idle_days >
                                                                                                thresholds.normal_max
                                                                                              ? {
                                                                                                    label: 'Attention',
                                                                                                    badge: 'border-amber-200 bg-amber-50 text-amber-700 dark:border-amber-900/60 dark:bg-amber-950/40 dark:text-amber-400',
                                                                                                    text: 'text-amber-700 dark:text-amber-400',
                                                                                                }
                                                                                              : {
                                                                                                    label: 'Normal',
                                                                                                    badge: 'border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-900/60 dark:bg-emerald-950/40 dark:text-emerald-400',
                                                                                                    text: 'text-emerald-700 dark:text-emerald-400',
                                                                                                };
                                                                                  return (
                                                                                      <tr
                                                                                          key={
                                                                                              truck.id
                                                                                          }
                                                                                      >
                                                                                          <td className="px-3 py-2 font-medium text-foreground">
                                                                                              {
                                                                                                  truck.registration_number
                                                                                              }
                                                                                          </td>
                                                                                          <td className="px-3 py-2">
                                                                                              {truck.last_trip_end
                                                                                                  ? formatDisplayDate(
                                                                                                        truck.last_trip_end,
                                                                                                    )
                                                                                                  : '—'}
                                                                                          </td>
                                                                                          <td className="px-3 py-2">
                                                                                              <span
                                                                                                  className={`inline-flex items-center rounded-md border px-2 py-0.5 text-[11px] font-medium ${statusMeta.badge}`}
                                                                                              >
                                                                                                  {
                                                                                                      statusMeta.label
                                                                                                  }
                                                                                              </span>
                                                                                          </td>
                                                                                          <td
                                                                                              className={`px-3 py-2 text-right font-semibold ${statusMeta.text}`}
                                                                                          >
                                                                                              {
                                                                                                  truck.idle_days
                                                                                              }{' '}
                                                                                              d
                                                                                          </td>
                                                                                      </tr>
                                                                                  );
                                                                              },
                                                                          )
                                                                      )}
                                                                  </tbody>
                                                              </table>
                                                          </div>
                                                      </div>
                                                  </div>
                                              );
                                          })()
                                        : null}

                                    {analytics?.tyres ? (
                                        <div>
                                            <h3 className="mb-2 text-xs font-semibold text-foreground">
                                                Tyre Inventory
                                            </h3>
                                            <div className="grid grid-cols-2 gap-2.5 sm:gap-3 lg:grid-cols-4">
                                                <MetricCard
                                                    label="In Stock"
                                                    value={
                                                        analytics.tyres.in_stock
                                                    }
                                                    icon={LayoutGrid}
                                                    tone="blue"
                                                />
                                                <MetricCard
                                                    label="Mounted"
                                                    value={
                                                        analytics.tyres.mounted
                                                    }
                                                    icon={Truck}
                                                    tone="green"
                                                />
                                                <MetricCard
                                                    label="Retread / Repair"
                                                    value={
                                                        analytics.tyres
                                                            .retread_repair
                                                    }
                                                    icon={Activity}
                                                    tone="amber"
                                                />
                                                <MetricCard
                                                    label="Scrapped"
                                                    value={
                                                        analytics.tyres.scrapped
                                                    }
                                                    icon={AlertTriangle}
                                                    tone="neutral"
                                                />
                                            </div>
                                        </div>
                                    ) : null}
                                </div>
                            ) : null}
                        </Deferred>
                    </section>
                ) : null}

                {!hasOperationalSections &&
                !dashboard?.permissions.has_accounting ? (
                    <ShellEmptyState
                        title="No operational shortcuts enabled"
                        description="Your role or company subscription does not expose Branch Panel modules here."
                    />
                ) : null}
            </PageShell>
        </>
    );
}
