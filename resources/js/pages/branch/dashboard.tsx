import { Deferred, Head, Link, router } from '@inertiajs/react';
import {
    Activity,
    AlertTriangle,
    BarChart3,
    BellRing,
    ChevronRight,
    ClipboardList,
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
    metrics: {
        bilties_pending_loading: number | null;
        open_challans: number | null;
        standalone_challans?: number | null;
        open_main_challans?: number | null;
        pending_deliveries: number | null;
    };
    links: {
        bilties: string | null;
        pending_loading: string | null;
        challans: string | null;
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
            challans: number;
        }>;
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
    const [activeTab, setActiveTab] = useState<'operations' | 'financials' | 'assets'>('operations');
    const [financeModel, setFinanceModel] = useState<'ownfleet' | 'broker'>('ownfleet');
    const [attentionFilter, setAttentionFilter] = useState<'all' | 'finance' | 'operations' | 'compliance'>('all');
    const [showAllAttention, setShowAllAttention] = useState(false);
    const [customFrom, setCustomFrom] = useState(dashboard?.period.from ?? '');
    const [customTo, setCustomTo] = useState(dashboard?.period.to ?? '');
    const [showCustom, setShowCustom] = useState(dashboard?.period.key === 'custom');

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

    const applyPeriod = (periodKey: string, fromDate?: string, toDate?: string) => {
        router.get(
            links.dashboard,
            periodKey === 'custom'
                ? { period: 'custom', from_date: fromDate, to_date: toDate }
                : { period: periodKey },
            {
                preserveState: true,
                preserveScroll: true,
                only: ['dashboard'],
            },
        );
    };

    const actionItems = dashboard?.actionCenter ?? [];
    const complianceItems = dashboard?.complianceAlerts.items ?? [];
    const hasAlertsOrActions = actionItems.length > 0 || complianceItems.length > 0;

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
                    const pendingOwn = ownFleet?.entitled ? ownFleet.metrics.trips_pending : 0;
                    const pendingBroker = broker?.entitled && broker.can_view_hires ? (broker.metrics.bilty_awaiting_hire ?? 0) : 0;
                    const pendingPartload = partload?.entitled && partload.can_view_challans ? (partload.metrics.bilties_pending_loading ?? 0) : 0;
                    const totalPendingBilties = pendingOwn + pendingBroker + pendingPartload;

                    const pendingParts: string[] = [];
                    if (ownFleet?.entitled) pendingParts.push(`Own ${pendingOwn}`);
                    if (broker?.entitled && broker.can_view_hires) pendingParts.push(`Market ${pendingBroker}`);
                    if (partload?.entitled && partload.can_view_challans) pendingParts.push(`Partload ${pendingPartload}`);

                    const openHires = broker?.entitled && broker.can_view_hires ? (broker.metrics.open_hires ?? 0) : 0;
                    const openChallans = partload?.entitled && partload.can_view_challans ? (partload.metrics.open_challans ?? 0) : 0;

                    const ownProfit = dashboard?.financials.ownfleet ? Number(dashboard.financials.ownfleet.profit) : 0;
                    const brokerProfit = dashboard?.financials.broker ? Number(dashboard.financials.broker.profit) : 0;
                    const hasPeriodCards = maySeeFreight && (Boolean(dashboard?.financials.ownfleet) || Boolean(dashboard?.financials.broker));
                    const hasFinancialPos = maySeeFreight && Boolean(dashboard?.financials.receivables || dashboard?.financials.broker);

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
                            group: (a.key === 'overdue_invoices' || a.key === 'subscription_readonly' ? 'finance' : 'operations') as 'finance' | 'operations',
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
                            : unifiedAttention.filter((i) => i.group === attentionFilter);
                    const visibleAttention = showAllAttention ? filteredAttention : filteredAttention.slice(0, 6);

                    return (
                        <div className="mb-5 space-y-5">
                            <div className="grid gap-4 lg:grid-cols-5">
                                {/* Left 60%: Business Performance + Financial Position */}
                                <div className="space-y-4 lg:col-span-3">
                                    {hasPeriodCards ? (
                                        <section className="rounded-lg border border-border bg-card p-4">
                                            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                                                <div className="flex items-center gap-2">
                                                    <h2 className="flex items-center gap-1.5 text-[15px] font-semibold text-foreground">
                                                        <TrendingUp className="size-4 text-[#2FB36F]" />
                                                        Business Performance
                                                    </h2>
                                                    <span className="text-xs text-muted-foreground">
                                                        {formatDisplayDate(dashboard?.period.from)} – {formatDisplayDate(dashboard?.period.to)}
                                                    </span>
                                                </div>
                                                <div className="flex flex-wrap items-center gap-1.5">
                                                    <div className="inline-flex items-center rounded-lg border border-border bg-muted/40 p-0.5">
                                                        {PERIOD_OPTIONS.map((opt) => (
                                                            <button
                                                                key={opt.key}
                                                                type="button"
                                                                onClick={() => {
                                                                    setShowCustom(false);
                                                                    applyPeriod(opt.key);
                                                                }}
                                                                className={`rounded-md px-2 py-1 text-xs font-medium transition-colors ${
                                                                    activePeriod === opt.key && !showCustom
                                                                        ? 'bg-[#2FB36F] text-white shadow-xs'
                                                                        : 'text-muted-foreground hover:text-foreground'
                                                                }`}
                                                            >
                                                                {opt.label}
                                                            </button>
                                                        ))}
                                                        <button
                                                            type="button"
                                                            onClick={() => setShowCustom((prev) => !prev)}
                                                            className={`rounded-md px-2 py-1 text-xs font-medium transition-colors ${
                                                                showCustom || activePeriod === 'custom'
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
                                                                applyPeriod('custom', customFrom, customTo);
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
                                                    ) : null}
                                                </div>
                                            </div>

                                            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                                {dashboard?.financials.ownfleet ? (
                                                    <MetricCard
                                                        label="OwnFleet Profit"
                                                        value={formatInrCompact(ownProfit)}
                                                        hint={`${dashboard.financials.ownfleet.trip_count} trips · Freight ${formatInrCompact(dashboard.financials.ownfleet.freight)}`}
                                                        tooltip={`Exact: ${formatInrFull(ownProfit)} | Freight (${formatInrFull(dashboard.financials.ownfleet.freight)}) − Trip Expenses (${formatInrFull(dashboard.financials.ownfleet.expenses)})`}
                                                        icon={TrendingUp}
                                                        tone={profitTone(ownProfit)}
                                                        href={links.ownfleet_reports ?? undefined}
                                                    />
                                                ) : null}

                                                {dashboard?.financials.broker ? (
                                                    <MetricCard
                                                        label="Broker Profit"
                                                        value={formatInrCompact(brokerProfit)}
                                                        hint={`${dashboard.financials.broker.hired_lr_count} hired LRs · Hire ${formatInrCompact(dashboard.financials.broker.lorry_hire_cost)}`}
                                                        tooltip={`Exact: ${formatInrFull(brokerProfit)} | Customer Freight (${formatInrFull(dashboard.financials.broker.customer_freight)}) − Lorry Hire (${formatInrFull(dashboard.financials.broker.lorry_hire_cost)})`}
                                                        icon={TrendingUp}
                                                        tone={profitTone(brokerProfit)}
                                                        href={links.broker_reports ?? undefined}
                                                    />
                                                ) : null}

                                                {dashboard?.financials.ownfleet ? (
                                                    <MetricCard
                                                        label="Avg Mileage"
                                                        value={
                                                            Number(dashboard.financials.ownfleet.diesel_litres) > 0
                                                                ? `${dashboard.financials.ownfleet.avg_mileage} km/L`
                                                                : 'N/A'
                                                        }
                                                        hint={
                                                            Number(dashboard.financials.ownfleet.diesel_litres) > 0
                                                                ? `${dashboard.financials.ownfleet.total_distance_km} km · ${dashboard.financials.ownfleet.diesel_litres} L`
                                                                : 'No diesel entries in period'
                                                        }
                                                        icon={Gauge}
                                                        tone={Number(dashboard.financials.ownfleet.diesel_litres) > 0 ? 'teal' : 'muted'}
                                                        href={links.ownfleet_reports ?? undefined}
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
                                                <span className="text-xs text-muted-foreground">
                                                    Current balances
                                                </span>
                                            </div>
                                            <div className="grid gap-3 sm:grid-cols-2">
                                                {dashboard?.financials.receivables ? (
                                                    <MetricCard
                                                        label="Invoice Outstanding"
                                                        value={formatInrCompact(dashboard.financials.receivables.total_outstanding)}
                                                        hint={`${dashboard.financials.receivables.open_count} unpaid · ${dashboard.financials.receivables.overdue_count} overdue`}
                                                        tooltip={`Exact: ${formatInrFull(dashboard.financials.receivables.total_outstanding)} (${formatInrFull(dashboard.financials.receivables.overdue_amount)} overdue)`}
                                                        icon={IndianRupee}
                                                        tone={dashboard.financials.receivables.overdue_count > 0 ? 'red' : 'blue'}
                                                        href={links.invoices ?? undefined}
                                                    />
                                                ) : null}

                                                {dashboard?.financials.broker ? (
                                                    <MetricCard
                                                        label="Transporter Payable"
                                                        value={formatInrCompact(dashboard.financials.broker.transporter_outstanding)}
                                                        hint="Open lorry hire balance"
                                                        tooltip={`Exact: ${formatInrFull(dashboard.financials.broker.transporter_outstanding)}`}
                                                        icon={Wallet}
                                                        tone="amber"
                                                        href={broker?.links.lorry_hires ?? undefined}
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
                                                <span className="text-xs text-muted-foreground">
                                                    Current status
                                                </span>
                                            </div>
                                            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                                {pendingParts.length > 0 ? (
                                                    <MetricCard
                                                        label="Pending Bilties"
                                                        value={totalPendingBilties}
                                                        hint={pendingParts.join(' · ')}
                                                        icon={Package}
                                                        tone={totalPendingBilties > 0 ? 'amber' : 'neutral'}
                                                        href={links.bilty_register ?? undefined}
                                                    />
                                                ) : null}

                                                {broker?.entitled && broker.can_view_hires ? (
                                                    <MetricCard
                                                        label="Open Lorry Hires"
                                                        value={openHires}
                                                        hint="Pending or active"
                                                        icon={Truck}
                                                        tone={openHires > 0 ? 'blue' : 'neutral'}
                                                        href={broker.links.open_hires ?? broker.links.lorry_hires ?? undefined}
                                                    />
                                                ) : null}

                                                {partload?.entitled && partload.can_view_challans ? (
                                                    <MetricCard
                                                        label="Open Challans"
                                                        value={openChallans}
                                                        hint={`Main Challans ${partload.metrics.open_main_challans ?? 0} · Challans ${partload.metrics.standalone_challans ?? 0}`}
                                                        icon={ClipboardList}
                                                        tone={openChallans > 0 ? 'purple' : 'neutral'}
                                                        href={partload.links.challans ?? undefined}
                                                    />
                                                ) : null}

                                                {ownFleet?.entitled ? (
                                                    <MetricCard
                                                        label="Own Vehicles"
                                                        value={ownFleet.metrics.own_vehicles}
                                                        hint={`${ownFleet.metrics.available_vehicles} available · ${ownFleet.metrics.vehicles_on_trip} on trip`}
                                                        icon={Truck}
                                                        tone={ownFleet.metrics.available_vehicles > 0 ? 'teal' : 'neutral'}
                                                        href={ownFleet.links.own_vehicles ?? ownFleet.links.bilty_register ?? undefined}
                                                    />
                                                ) : null}

                                                {partload?.entitled && partload.can_view_deliveries ? (
                                                    <MetricCard
                                                        label="Pending Deliveries"
                                                        value={partload.metrics.pending_deliveries ?? 0}
                                                        hint="Inward awaiting DR"
                                                        icon={FileText}
                                                        tone={(partload.metrics.pending_deliveries ?? 0) > 0 ? 'amber' : 'neutral'}
                                                        href={partload.links.pending_delivery ?? undefined}
                                                    />
                                                ) : null}
                                            </div>
                                        </section>
                                    ) : null}

                                    {/* Quick Shortcuts */}
                                    {(() => {
                                        const shortcuts: Array<{ label: string; href: string; icon: typeof Truck }> = [
                                            ...(links.bilty_register ? [{ label: 'Bilty Register', href: links.bilty_register, icon: FileText }] : []),
                                            ...(links.invoices ? [{ label: 'Invoices', href: links.invoices, icon: IndianRupee }] : []),
                                            ...(broker?.entitled && broker.links.lorry_hires ? [{ label: 'Lorry Hires', href: broker.links.lorry_hires, icon: Truck }] : []),
                                            ...(partload?.entitled && partload.links.challans ? [{ label: 'Challans', href: partload.links.challans, icon: ClipboardList }] : []),
                                            ...(partload?.entitled && partload.links.pending_delivery ? [{ label: 'Deliveries', href: partload.links.pending_delivery, icon: Package }] : []),
                                            ...(ownFleet?.entitled && ownFleet.links.own_vehicles ? [{ label: 'Own Vehicles', href: ownFleet.links.own_vehicles, icon: Truck }] : []),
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
                                                                <span className="truncate">{s.label}</span>
                                                            </Link>
                                                        );
                                                    })}
                                                </div>
                                            </section>
                                        );
                                    })()}
                                </div>

                                {/* Right 40%: Centralized Needs Attention + Top Overdue Customers */}
                                <div className="space-y-4 lg:col-span-2">
                                <section className="rounded-lg border border-border bg-card p-4">
                                    <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                                        <h2 className="flex items-center gap-1.5 text-[15px] font-semibold text-foreground">
                                            <BellRing className="size-4 text-amber-600" />
                                            Needs Attention
                                        </h2>
                                        <div className="inline-flex items-center rounded-lg border border-border bg-muted/40 p-0.5">
                                            {(['all', 'finance', 'operations', 'compliance'] as const).map((tab) => (
                                                <button
                                                    key={tab}
                                                    type="button"
                                                    onClick={() => setAttentionFilter(tab)}
                                                    className={`rounded-md px-2 py-0.5 text-[11px] font-medium capitalize transition-colors ${
                                                        attentionFilter === tab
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
                                            All clear — no items require attention.
                                        </p>
                                    ) : (
                                        <>
                                            <ul className="divide-y divide-border">
                                                {visibleAttention.map((item) => (
                                                    <li key={item.id}>
                                                        <Link
                                                            href={item.href}
                                                            className={`flex items-center justify-between gap-3 rounded-md px-2 py-2.5 transition-colors hover:brightness-[0.98] ${
                                                                item.severity === 'critical'
                                                                    ? 'bg-red-50/45 dark:bg-red-950/20'
                                                                    : item.severity === 'warning'
                                                                      ? 'bg-amber-50/40 dark:bg-amber-950/20'
                                                                      : 'hover:bg-muted/30'
                                                            }`}
                                                        >
                                                            <div className="flex min-w-0 items-start gap-2.5">
                                                                {item.severity === 'critical' ? (
                                                                    <AlertTriangle className="mt-0.5 size-4 shrink-0 text-red-600" />
                                                                ) : item.severity === 'warning' ? (
                                                                    <AlertTriangle className="mt-0.5 size-4 shrink-0 text-amber-600" />
                                                                ) : (
                                                                    <Info className="mt-0.5 size-4 shrink-0 text-blue-600" />
                                                                )}
                                                                <div className="min-w-0">
                                                                    <p className="truncate text-xs font-medium text-foreground">
                                                                        {item.title}
                                                                    </p>
                                                                    <p className="truncate text-[11px] text-muted-foreground">
                                                                        {item.detail}
                                                                    </p>
                                                                </div>
                                                            </div>
                                                            <ChevronRight className="size-4 shrink-0 text-muted-foreground" />
                                                        </Link>
                                                    </li>
                                                ))}
                                            </ul>
                                            {filteredAttention.length > 6 ? (
                                                <div className="mt-2 border-t border-border pt-2 text-right">
                                                    <button
                                                        type="button"
                                                        onClick={() => setShowAllAttention((prev) => !prev)}
                                                        className="text-xs font-medium text-primary hover:underline"
                                                    >
                                                        {showAllAttention ? 'Show less' : `View all (${filteredAttention.length})`}
                                                    </button>
                                                </div>
                                            ) : null}
                                        </>
                                    )}
                                </section>

                                {analytics?.receivables?.top_overdue_customers && analytics.receivables.top_overdue_customers.length > 0 ? (() => {
                                    const customers = analytics.receivables.top_overdue_customers;
                                    const maxAmt = Math.max(...customers.map((c) => c.amount), 1);
                                    return (
                                        <section className="rounded-lg border border-border bg-card p-4">
                                            <div className="mb-2.5 flex items-center justify-between gap-2">
                                                <h2 className="text-[15px] font-semibold text-foreground">
                                                    Top Overdue Customers
                                                </h2>
                                                {links.invoices ? (
                                                    <Link href={links.invoices} className="text-xs font-medium text-[#2FB36F] hover:underline">
                                                        View invoices →
                                                    </Link>
                                                ) : null}
                                            </div>
                                            <div className="space-y-3">
                                                {customers.map((c) => {
                                                    const pct = Math.max(4, Math.round((c.amount / maxAmt) * 100));
                                                    const oldestDays = (c as { oldest_days?: number }).oldest_days;
                                                    return (
                                                        <div key={c.name} className="space-y-1">
                                                            <div className="flex items-center justify-between gap-2 text-xs">
                                                                <span className="truncate font-medium text-foreground">{c.name}</span>
                                                                <span
                                                                    title={formatInrFull(c.amount)}
                                                                    className="shrink-0 font-semibold text-red-700 tabular-nums dark:text-red-400"
                                                                >
                                                                    {formatInrCompact(c.amount)}
                                                                </span>
                                                            </div>
                                                            <div className="h-1.5 w-full overflow-hidden rounded-full bg-muted">
                                                                <div
                                                                    style={{ width: `${pct}%` }}
                                                                    className="h-full rounded-full bg-red-600"
                                                                />
                                                            </div>
                                                            <p className="text-[11px] text-muted-foreground tabular-nums">
                                                                Overdue{oldestDays !== undefined ? ` · oldest ${oldestDays} days` : ''} · {c.count} invoice{c.count === 1 ? '' : 's'}
                                                            </p>
                                                        </div>
                                                    );
                                                })}
                                            </div>
                                        </section>
                                    );
                                })() : null}
                                </div>
                            </div>
                        </div>
                    );
                })()}

                {/* Deferred Analytics Tabs */}
                {hasOperationalSections || dashboard?.permissions.has_accounting ? (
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
                                    variant={activeTab === 'operations' ? 'default' : 'ghost'}
                                    onClick={() => setActiveTab('operations')}
                                >
                                    Operations
                                </Button>
                                {maySeeFreight && (dashboard?.permissions.has_ownfleet || dashboard?.permissions.has_broker || dashboard?.permissions.has_accounting) ? (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant={activeTab === 'financials' ? 'default' : 'ghost'}
                                        onClick={() => setActiveTab('financials')}
                                    >
                                        Financials
                                    </Button>
                                ) : null}
                                {ownFleet?.entitled ? (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant={activeTab === 'assets' ? 'default' : 'ghost'}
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
                            {activeTab === 'operations' ? (() => {
                                const statusRows: Array<{
                                    label: string;
                                    pending: number;
                                    inProgress: number;
                                    completed: number;
                                    cancelled: number;
                                }> = [];

                                const findVal = (mix: Array<{ name: string; value: number }>, name: string) =>
                                    mix.find((m) => m.name === name)?.value ?? 0;

                                if (analytics?.ownfleet) {
                                    statusRows.push({
                                        label: 'OwnFleet Trips',
                                        pending: findVal(analytics.ownfleet.status_mix, 'Pending'),
                                        inProgress: findVal(analytics.ownfleet.status_mix, 'In Progress'),
                                        completed: findVal(analytics.ownfleet.status_mix, 'Completed'),
                                        cancelled: findVal(analytics.ownfleet.status_mix, 'Cancelled'),
                                    });
                                }
                                if (analytics?.broker) {
                                    statusRows.push({
                                        label: 'Broker Bilties',
                                        pending: findVal(analytics.broker.status_mix, 'Pending'),
                                        inProgress: findVal(analytics.broker.status_mix, 'In Progress'),
                                        completed: findVal(analytics.broker.status_mix, 'Delivered'),
                                        cancelled: findVal(analytics.broker.status_mix, 'Cancelled'),
                                    });
                                }

                                // Merge 6-month operational volume into one grouped bar chart
                                const months =
                                    analytics?.ownfleet?.trend.map((t) => t.month) ??
                                    analytics?.broker?.trend.map((t) => t.month) ??
                                    analytics?.partload?.trend.map((t) => t.month) ??
                                    [];

                                const combinedTrend = months.map((month, idx) => ({
                                    month,
                                    ...(analytics?.ownfleet ? { ownfleet_trips: analytics.ownfleet.trend[idx]?.trips ?? 0 } : {}),
                                    ...(analytics?.broker ? { broker_lrs: analytics.broker.trend[idx]?.lrs ?? 0 } : {}),
                                    ...(analytics?.partload
                                        ? {
                                              partload_bilties: analytics.partload.trend[idx]?.bilties ?? 0,
                                              partload_challans: analytics.partload.trend[idx]?.challans ?? 0,
                                          }
                                        : {}),
                                }));

                                const volumeSeries = [
                                    ...(analytics?.ownfleet ? [{ dataKey: 'ownfleet_trips', name: 'OwnFleet Bilties', color: '#2563eb' }] : []),
                                    ...(analytics?.broker ? [{ dataKey: 'broker_lrs', name: 'Broker Bilties', color: '#16a34a' }] : []),
                                    ...(analytics?.partload
                                        ? [
                                              { dataKey: 'partload_bilties', name: 'Partload Bilties', color: '#7c3aed' },
                                              { dataKey: 'partload_challans', name: 'Partload Challans', color: '#d97706' },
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
                                                    {statusRows.map((row) => {
                                                        const total = row.pending + row.inProgress + row.completed + row.cancelled;
                                                        const pct = (n: number) => (total > 0 ? Math.round((n / total) * 100) : 0);
                                                        return (
                                                            <div key={row.label} className="space-y-1.5">
                                                                <div className="flex items-center justify-between text-xs">
                                                                    <span className="font-medium text-foreground">{row.label}</span>
                                                                    <span className="text-muted-foreground tabular-nums">{total} total</span>
                                                                </div>
                                                                <div className="flex h-2.5 w-full overflow-hidden rounded-full bg-muted">
                                                                    {row.completed > 0 ? (
                                                                        <div
                                                                            style={{ width: `${pct(row.completed)}%` }}
                                                                            className="bg-emerald-600"
                                                                            title={`Completed: ${row.completed} (${pct(row.completed)}%)`}
                                                                        />
                                                                    ) : null}
                                                                    {row.inProgress > 0 ? (
                                                                        <div
                                                                            style={{ width: `${pct(row.inProgress)}%` }}
                                                                            className="bg-blue-600"
                                                                            title={`In Progress: ${row.inProgress} (${pct(row.inProgress)}%)`}
                                                                        />
                                                                    ) : null}
                                                                    {row.pending > 0 ? (
                                                                        <div
                                                                            style={{ width: `${pct(row.pending)}%` }}
                                                                            className="bg-amber-500"
                                                                            title={`Pending: ${row.pending} (${pct(row.pending)}%)`}
                                                                        />
                                                                    ) : null}
                                                                    {row.cancelled > 0 ? (
                                                                        <div
                                                                            style={{ width: `${pct(row.cancelled)}%` }}
                                                                            className="bg-destructive"
                                                                            title={`Cancelled: ${row.cancelled} (${pct(row.cancelled)}%)`}
                                                                        />
                                                                    ) : null}
                                                                </div>
                                                                <div className="flex flex-wrap gap-x-3 gap-y-0.5 text-[11px] text-muted-foreground tabular-nums">
                                                                    <span>Completed {row.completed} ({pct(row.completed)}%)</span>
                                                                    <span>In Progress {row.inProgress}</span>
                                                                    <span>Pending {row.pending}</span>
                                                                    {row.cancelled > 0 ? <span>Cancelled {row.cancelled}</span> : null}
                                                                </div>
                                                            </div>
                                                        );
                                                    })}
                                                </div>
                                                {analytics?.partload?.payment_mix && analytics.partload.payment_mix.length > 0 ? (() => {
                                                    const mix = analytics.partload.payment_mix;
                                                    const total = mix.reduce((s, m) => s + m.value, 0);
                                                    const pct = (n: number) => (total > 0 ? Math.round((n / total) * 100) : 0);
                                                    const colorFor = (name: string) => {
                                                        const key = name.toLowerCase();
                                                        if (key.includes('paid') && !key.includes('to')) return 'bg-emerald-600';
                                                        if (key.includes('to_pay') || key.includes('to pay')) return 'bg-amber-500';
                                                        if (key.includes('tbb')) return 'bg-blue-600';
                                                        return 'bg-slate-400';
                                                    };
                                                    return (
                                                        <div className="space-y-1.5 border-t border-border pt-3">
                                                            <div className="flex items-center justify-between text-xs">
                                                                <span className="font-medium text-foreground">Partload Payment-Type Mix</span>
                                                                <span className="text-muted-foreground tabular-nums">{total} total</span>
                                                            </div>
                                                            <div className="flex h-2.5 w-full overflow-hidden rounded-full bg-muted">
                                                                {mix.map((m) =>
                                                                    m.value > 0 ? (
                                                                        <div
                                                                            key={m.name}
                                                                            style={{ width: `${pct(m.value)}%` }}
                                                                            className={colorFor(m.name)}
                                                                            title={`${m.name.toUpperCase()}: ${m.value} (${pct(m.value)}%)`}
                                                                        />
                                                                    ) : null,
                                                                )}
                                                            </div>
                                                            <div className="flex flex-wrap gap-x-3 gap-y-0.5 text-[11px] text-muted-foreground tabular-nums">
                                                                {mix.map((m) => (
                                                                    <span key={m.name} className="uppercase">
                                                                        {m.name.replaceAll('_', ' ')} {m.value} ({pct(m.value)}%)
                                                                    </span>
                                                                ))}
                                                            </div>
                                                        </div>
                                                    );
                                                })() : null}
                                                <div className="flex flex-wrap gap-3 border-t border-border pt-2 text-[11px] text-muted-foreground">
                                                    <span className="flex items-center gap-1"><span className="size-2 rounded-full bg-emerald-600" />Completed</span>
                                                    <span className="flex items-center gap-1"><span className="size-2 rounded-full bg-blue-600" />In Progress</span>
                                                    <span className="flex items-center gap-1"><span className="size-2 rounded-full bg-amber-500" />Pending</span>
                                                    <span className="flex items-center gap-1"><span className="size-2 rounded-full bg-destructive" />Cancelled</span>
                                                </div>
                                            </div>
                                        ) : null}

                                        {volumeSeries.length > 0 ? (
                                            <div className={statusRows.length > 0 ? 'lg:col-span-3' : 'lg:col-span-5'}>
                                                <div className="mb-2 flex items-center justify-between gap-2">
                                                    <h3 className="text-xs font-semibold text-foreground">
                                                        Monthly Operational Volume
                                                    </h3>
                                                    <span className="text-[11px] text-muted-foreground">
                                                        Last 6 months (independent of period filter)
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
                            })() : null}

                            {activeTab === 'financials' && maySeeFreight ? (() => {
                                const hasOwn = Boolean(analytics?.ownfleet);
                                const hasBroker = Boolean(analytics?.broker);
                                const activeFinModel =
                                    hasOwn && hasBroker
                                        ? financeModel
                                        : hasOwn
                                          ? 'ownfleet'
                                          : 'broker';

                                const ownF = dashboard?.financials.ownfleet;
                                const ownFreight = ownF ? Number(ownF.freight) : 0;
                                const ownExp = ownF ? Number(ownF.expenses) : 0;
                                const ownProf = ownF ? Number(ownF.profit) : 0;
                                const ownMargin = ownFreight > 0 ? ((ownProf / ownFreight) * 100).toFixed(1) : '0.0';

                                const brkF = dashboard?.financials.broker;
                                const brkFreight = brkF ? Number(brkF.customer_freight) : 0;
                                const brkHire = brkF ? Number(brkF.lorry_hire_cost) : 0;
                                const brkProf = brkF ? Number(brkF.profit) : 0;
                                const brkMargin = brkFreight > 0 ? ((brkProf / brkFreight) * 100).toFixed(1) : '0.0';

                                return (
                                    <div className="space-y-5">
                                        {/* Period Profitability Breakdown */}
                                        {(ownF || brkF) ? (
                                            <div className="grid gap-3 md:grid-cols-2">
                                                {ownF ? (
                                                    <div className="rounded-lg border border-border bg-muted/20 p-3">
                                                        <div className="mb-2 flex items-center justify-between text-xs">
                                                            <span className="font-semibold text-foreground">OwnFleet Profitability</span>
                                                            <span className="text-muted-foreground">{dashboard?.period.label}</span>
                                                        </div>
                                                        <div className="grid grid-cols-4 gap-2 text-xs tabular-nums">
                                                            <div>
                                                                <p className="text-[11px] text-muted-foreground">Freight</p>
                                                                <p className="font-semibold text-foreground">{formatInrCompact(ownFreight)}</p>
                                                            </div>
                                                            <div>
                                                                <p className="text-[11px] text-muted-foreground">Expenses</p>
                                                                <p className="font-semibold text-foreground">{formatInrCompact(ownExp)}</p>
                                                            </div>
                                                            <div>
                                                                <p className="text-[11px] text-muted-foreground">Profit</p>
                                                                <p className={`font-semibold ${profitTextClass(ownProf)}`}>
                                                                    {formatInrCompact(ownProf)}
                                                                </p>
                                                            </div>
                                                            <div>
                                                                <p className="text-[11px] text-muted-foreground">Margin</p>
                                                                <p className="font-semibold text-foreground">{ownMargin}%</p>
                                                            </div>
                                                        </div>
                                                    </div>
                                                ) : null}

                                                {brkF ? (
                                                    <div className="rounded-lg border border-border bg-muted/20 p-3">
                                                        <div className="mb-2 flex items-center justify-between text-xs">
                                                            <span className="font-semibold text-foreground">Broker Profitability</span>
                                                            <span className="text-muted-foreground">{dashboard?.period.label}</span>
                                                        </div>
                                                        <div className="grid grid-cols-4 gap-2 text-xs tabular-nums">
                                                            <div>
                                                                <p className="text-[11px] text-muted-foreground">Freight</p>
                                                                <p className="font-semibold text-foreground">{formatInrCompact(brkFreight)}</p>
                                                            </div>
                                                            <div>
                                                                <p className="text-[11px] text-muted-foreground">Lorry Hire</p>
                                                                <p className="font-semibold text-foreground">{formatInrCompact(brkHire)}</p>
                                                            </div>
                                                            <div>
                                                                <p className="text-[11px] text-muted-foreground">Profit</p>
                                                                <p className={`font-semibold ${profitTextClass(brkProf)}`}>
                                                                    {formatInrCompact(brkProf)}
                                                                </p>
                                                            </div>
                                                            <div>
                                                                <p className="text-[11px] text-muted-foreground">Margin</p>
                                                                <p className="font-semibold text-foreground">{brkMargin}%</p>
                                                            </div>
                                                        </div>
                                                    </div>
                                                ) : null}
                                            </div>
                                        ) : null}

                                        {/* Single Reusable Financial Trend Bar Chart with Model Selector */}
                                        {(hasOwn || hasBroker) ? (
                                            <div>
                                                <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                                                    <div className="flex items-center gap-2">
                                                        <h3 className="text-xs font-semibold text-foreground">
                                                            Monthly Financial Trend
                                                        </h3>
                                                        <span className="text-[11px] text-muted-foreground">
                                                            Last 6 months
                                                        </span>
                                                    </div>
                                                    {hasOwn && hasBroker ? (
                                                        <div className="inline-flex items-center rounded-lg border border-border bg-muted/40 p-0.5">
                                                            <button
                                                                type="button"
                                                                onClick={() => setFinanceModel('ownfleet')}
                                                                className={`rounded-md px-2.5 py-0.5 text-xs font-medium transition-colors ${
                                                                    activeFinModel === 'ownfleet'
                                                                        ? 'bg-background text-foreground shadow-xs'
                                                                        : 'text-muted-foreground hover:text-foreground'
                                                                }`}
                                                            >
                                                                OwnFleet
                                                            </button>
                                                            <button
                                                                type="button"
                                                                onClick={() => setFinanceModel('broker')}
                                                                className={`rounded-md px-2.5 py-0.5 text-xs font-medium transition-colors ${
                                                                    activeFinModel === 'broker'
                                                                        ? 'bg-background text-foreground shadow-xs'
                                                                        : 'text-muted-foreground hover:text-foreground'
                                                                }`}
                                                            >
                                                                Broker
                                                            </button>
                                                        </div>
                                                    ) : null}
                                                </div>

                                                {activeFinModel === 'ownfleet' && analytics?.ownfleet ? (
                                                    <DashboardTrendLineChart
                                                        data={analytics.ownfleet.trend}
                                                        currency
                                                        height={200}
                                                        series={[
                                                            { dataKey: 'freight', name: 'Freight', color: '#2563eb' },
                                                            { dataKey: 'expenses', name: 'Expenses', color: '#d97706' },
                                                            { dataKey: 'profit', name: 'Profit', color: '#16a34a' },
                                                        ]}
                                                    />
                                                ) : analytics?.broker ? (
                                                    <DashboardTrendLineChart
                                                        data={analytics.broker.trend}
                                                        currency
                                                        height={200}
                                                        series={[
                                                            { dataKey: 'freight', name: 'Customer Freight', color: '#2563eb' },
                                                            { dataKey: 'hire_cost', name: 'Lorry Hire', color: '#d97706' },
                                                            { dataKey: 'profit', name: 'Profit', color: '#16a34a' },
                                                        ]}
                                                    />
                                                ) : null}
                                            </div>
                                        ) : null}

                                        {/* Invoice vs Collection */}
                                        {analytics?.receivables ? (
                                            <div className="space-y-4 border-t border-border pt-4">
                                                <div>
                                                    <div className="mb-2 flex items-center justify-between gap-2">
                                                        <h3 className="text-xs font-semibold text-foreground">
                                                            Invoice vs Collection
                                                        </h3>
                                                        <span className="text-[11px] text-muted-foreground">
                                                            Last 6 months · Due in 7d: {analytics.receivables.upcoming_collections.count} ({formatInrCompact(analytics.receivables.upcoming_collections.amount)})
                                                        </span>
                                                    </div>
                                                    <DashboardTrendBarChart
                                                        data={analytics.receivables.invoice_vs_collection}
                                                        currency
                                                        height={180}
                                                        series={[
                                                            { dataKey: 'invoiced', name: 'Invoiced', color: '#2563eb' },
                                                            { dataKey: 'collected', name: 'Collected', color: '#16a34a' },
                                                        ]}
                                                    />
                                                </div>
                                            </div>
                                        ) : null}

                                        {/* Compact Grouped Accounting Overview */}
                                        {analytics?.accounting ? (() => {
                                            const findAcc = (k: string) => analytics.accounting?.find((m) => m.key === k);
                                            const cash = findAcc('cash');
                                            const bank = findAcc('bank');
                                            const rev = findAcc('revenue');
                                            const net = findAcc('net_profit');
                                            const netVal = Number(net?.amount ?? 0);

                                            return (
                                                <div className="border-t border-border pt-4">
                                                    <div className="mb-2.5 flex items-center justify-between gap-2">
                                                        <div className="flex items-center gap-2">
                                                            <h3 className="text-xs font-semibold text-foreground">
                                                                Accounting Overview
                                                            </h3>
                                                            <span className="text-[11px] text-muted-foreground">
                                                                Current Financial Year (GL)
                                                            </span>
                                                        </div>
                                                        {links.accounting_workspace ? (
                                                            <Button asChild size="sm" variant="outline" className="h-7 px-2.5 text-xs">
                                                                <Link href={links.accounting_workspace}>
                                                                    Open Accounting
                                                                </Link>
                                                            </Button>
                                                        ) : null}
                                                    </div>
                                                    <div className="grid grid-cols-2 gap-3 rounded-lg border border-border bg-muted/20 p-3 sm:grid-cols-4 tabular-nums">
                                                        <div>
                                                            <p className="text-[11px] text-muted-foreground">Cash Balance</p>
                                                            <p className="text-sm font-semibold text-foreground">
                                                                {formatInrFull(cash?.amount ?? '0.00')}
                                                            </p>
                                                        </div>
                                                        <div>
                                                            <p className="text-[11px] text-muted-foreground">Bank Balance</p>
                                                            <p className="text-sm font-semibold text-foreground">
                                                                {formatInrFull(bank?.amount ?? '0.00')}
                                                            </p>
                                                        </div>
                                                        <div>
                                                            <p className="text-[11px] text-muted-foreground">Accounting Revenue</p>
                                                            <p className="text-sm font-semibold text-foreground">
                                                                {formatInrFull(rev?.amount ?? '0.00')}
                                                            </p>
                                                        </div>
                                                        <div>
                                                            <p className="text-[11px] text-muted-foreground">
                                                                {netVal < 0 ? 'Net Loss' : 'Net Profit'}
                                                            </p>
                                                            <p className={`text-sm font-semibold ${profitTextClass(netVal)}`}>
                                                                {formatInrFull(Math.abs(netVal))}
                                                            </p>
                                                        </div>
                                                    </div>
                                                </div>
                                            );
                                        })() : null}
                                    </div>
                                );
                            })() : null}

                            {activeTab === 'assets' ? (
                                <div className="space-y-4">
                                    {ownFleet?.entitled ? (
                                        <div>
                                            <div className="mb-2 flex items-center justify-between gap-2">
                                                <h3 className="text-xs font-semibold text-foreground">
                                                    Fleet Availability
                                                </h3>
                                                {ownFleet.links.own_vehicles ? (
                                                    <Button asChild size="sm" variant="outline" className="h-7 px-2.5 text-xs">
                                                        <Link href={ownFleet.links.own_vehicles}>
                                                            Manage Vehicles
                                                        </Link>
                                                    </Button>
                                                ) : null}
                                            </div>
                                            <div className="grid gap-3 sm:grid-cols-3">
                                                <MetricCard
                                                    label="Total Own Vehicles"
                                                    value={ownFleet.metrics.own_vehicles}
                                                    icon={Truck}
                                                    tone="teal"
                                                />
                                                <MetricCard
                                                    label="Available"
                                                    value={ownFleet.metrics.available_vehicles}
                                                    icon={Truck}
                                                    tone={ownFleet.metrics.available_vehicles > 0 ? 'green' : 'neutral'}
                                                />
                                                <MetricCard
                                                    label="On Trip"
                                                    value={ownFleet.metrics.vehicles_on_trip}
                                                    icon={Truck}
                                                    tone={ownFleet.metrics.vehicles_on_trip > 0 ? 'blue' : 'neutral'}
                                                />
                                            </div>
                                        </div>
                                    ) : null}

                                    {analytics?.fleet_utilization && analytics.fleet_utilization.cards.length > 0 ? (
                                        <div>
                                            <h3 className="mb-2 text-xs font-semibold text-foreground">
                                                Fleet Utilization (This Month)
                                            </h3>
                                            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                                {analytics.fleet_utilization.cards.slice(0, 4).map((c) => (
                                                    <MetricCard
                                                        key={c.label}
                                                        label={c.label}
                                                        value={c.value ?? '—'}
                                                        icon={Gauge}
                                                        tone="teal"
                                                    />
                                                ))}
                                            </div>
                                        </div>
                                    ) : null}

                                    {analytics?.tyres ? (
                                        <div>
                                            <h3 className="mb-2 text-xs font-semibold text-foreground">
                                                Tyre Inventory
                                            </h3>
                                            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                                <MetricCard label="In Stock" value={analytics.tyres.in_stock} icon={LayoutGrid} tone="blue" />
                                                <MetricCard label="Mounted" value={analytics.tyres.mounted} icon={Truck} tone="green" />
                                                <MetricCard label="Retread / Repair" value={analytics.tyres.retread_repair} icon={Activity} tone="amber" />
                                                <MetricCard label="Scrapped" value={analytics.tyres.scrapped} icon={AlertTriangle} tone="neutral" />
                                            </div>
                                        </div>
                                    ) : null}
                                </div>
                            ) : null}
                        </Deferred>
                    </section>
                ) : null}

                {!hasOperationalSections && !dashboard?.permissions.has_accounting ? (
                    <ShellEmptyState
                        title="No operational shortcuts enabled"
                        description="Your role or company subscription does not expose Branch Panel modules here."
                    />
                ) : null}
            </PageShell>
        </>
    );
}
