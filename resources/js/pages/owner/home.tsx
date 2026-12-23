import { Head, Link, router } from '@inertiajs/react';
import {
    Activity,
    AlertTriangle,
    Ban,
    BarChart3,
    Building2,
    Calendar,
    CheckCircle2,
    Clock,
    CreditCard,
    FileText,
    Gauge,
    GitBranch,
    IndianRupee,
    LayoutDashboard,
    Plus,
    Settings,
    TrendingUp,
    TriangleAlert,
    Truck,
    Users,
    Wallet,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import {
    DashboardTrendBarChart,
    DashboardTrendLineChart,
} from '@/components/charts/dashboard-charts';
import OwnerCompanyDashboard from './company-dashboard';
import type { CompanyDashboardProps } from './company-dashboard';
import {
    ConsolidatedKpiTile,
    DashboardPeriodFilterBar,
    EntitySummaryTable,
    LiveDot,
    ModelBreakdownPanel,
    ReceivablesAgeingCard,
    computeDeltaPct,
    formatNullableInrCompact,
    formatNullableInrFull,
    isPresent,
    toNumber,
} from '@/components/dashboard/unified-dashboard-widgets';
import type {
    BranchBreakdownRow,
    BrokerSnapshot,
    DashboardKpis,
    DashboardPeriod,
    EntitySummaryRow,
    OwnFleetSnapshot,
    PartloadSnapshot,
    ReceivablesData,
} from '@/components/dashboard/unified-dashboard-widgets';
import { OwnerPageHeader } from '@/components/owner/owner-page-header';
import { Button } from '@/components/ui/button';
import { MetricCard } from '@/components/ui/metric-card';
import { WorkspaceContextAction } from '@/components/workspace-context-action';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { cn } from '@/lib/utils';

type CompanyCard = {
    id: string;
    name: string;
    status: string;
    subscription_status: string;
    branch_count: number;
    can_manage: boolean;
    urls: {
        context: string;
        dashboard?: string;
        settings: string;
        branches: string;
        subscription: string;
        create_branch: string | null;
    };
};

type AttentionItem = {
    tone: string;
    title: string;
    detail: string;
    href: string | null;
};

type PortfolioCompany = {
    id: string;
    name: string;
    status: string;
    subscription_status: string;
    modules: string[];
    has_invoices?: boolean;
    has_lorry_hire?: boolean;
    has_partload_challans?: boolean;
    dashboard_url?: string | null;
    capacity: {
        branches_used: number;
        branches_limit: number | null;
        seats_used: number;
        seats_limit: number | null;
    } | null;
    metrics: {
        lrs_in_period: number;
        ownfleet_trips: number | null;
        broker_hires: number | null;
        partload_bilties?: number | null;
        partload_challans: number | null;
        invoiced?: string | number | null;
        collected?: string | number | null;
        customer_outstanding: string | number | null;
        overdue_count?: number;
        overdue_amount?: string | number | null;
        ownfleet_trip_margin?: string | number | null;
        broker_hired_margin?: string | number | null;
        partload_profit?: null;
    };
    branches: BranchBreakdownRow[];
    unallocated?: BranchBreakdownRow | null;
};

type Props = {
    owner_name: string;
    period_label?: string;
    period?: DashboardPeriod;
    totals: {
        companies: number;
        active_companies: number;
        branches: number;
        active_subscriptions: number;
        trial_or_attention: number;
    };
    kpis?: DashboardKpis;
    module_breakdown?: {
        ownfleet?: OwnFleetSnapshot | null;
        broker?: BrokerSnapshot | null;
        partload?: PartloadSnapshot | null;
    } | null;
    receivables?: ReceivablesData | null;
    analytics?: {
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
    } | null;
    companies: CompanyCard[];
    portfolio?: PortfolioCompany[];
    selectedCompanyDashboard?: CompanyDashboardProps | null;
    attention: AttentionItem[];
    links: {
        home?: string;
        companies: string;
        branches: string;
        users: string;
        subscriptions: string;
        audit: string;
        create_company: string;
    };
};

export default function OwnerHome({
    owner_name,
    period_label = 'This Month',
    period,
    totals,
    kpis,
    module_breakdown,
    receivables = null,
    analytics = null,
    companies,
    portfolio = [],
    selectedCompanyDashboard = null,
    attention,
    links,
}: Props) {
    const [analyticsTab, setAnalyticsTab] = useState<'financials' | 'operations' | 'fleet'>('financials');
    const selectedCompanyId = selectedCompanyDashboard?.company.id ?? '';

    const activePeriodParams = () => {
        if (!period) return {};
        return {
            period: period.key,
            ...(period.key === 'custom'
                ? { from_date: period.from, to_date: period.to }
                : {}),
        };
    };

    const selectCompanyScope = (companyId: string) => {
        const params: Record<string, string> = activePeriodParams();
        if (!companyId) {
            router.get(links.home ?? window.location.pathname, params, {
                preserveState: true,
                preserveScroll: true,
            });
            return;
        }
        const portfolioMatch = portfolio.find((p) => p.id === companyId);
        const target =
            portfolioMatch?.dashboard_url ?? `/management/companies/${companyId}/dashboard`;
        router.get(target, params, {
            preserveScroll: true,
        });
    };

    const companySwitcher = (
        <div className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border bg-muted/40 px-2.5">
            <Building2 className="size-3.5 shrink-0 text-muted-foreground" />
            <label htmlFor="owner-dashboard-company-scope" className="sr-only">
                Dashboard company scope
            </label>
            <select
                id="owner-dashboard-company-scope"
                value={selectedCompanyId}
                onChange={(e) => selectCompanyScope(e.target.value)}
                className="h-full cursor-pointer bg-transparent pr-1 text-xs leading-none font-medium text-foreground focus:outline-none"
            >
                <option value="">All Companies ({companies.length})</option>
                {companies.map((c) => (
                    <option key={c.id} value={c.id}>
                        {c.name}
                    </option>
                ))}
            </select>
        </div>
    );

    const hour = new Date().getHours();
    const greeting =
        hour < 12
            ? 'Good morning'
            : hour < 18
              ? 'Good afternoon'
              : 'Good evening';

    const applyPeriod = (params: { period: string; from_date?: string; to_date?: string }) => {
        const query: Record<string, string> = {
            ...params,
            ...(selectedCompanyId ? { company_id: selectedCompanyId } : {}),
        };
        router.get(links.home ?? window.location.pathname, query, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const portfolioKpiCards = useMemo(() => {
        if (!kpis) return [];
        const cards: Array<{
            key: string;
            label: string;
            value: string | number;
            hint?: string;
            tooltip?: string;
            deltaPct?: number | null;
            live?: boolean;
            icon: typeof FileText;
            tone: 'green' | 'blue' | 'amber' | 'teal' | 'purple' | 'neutral' | 'red' | 'slate';
        }> = [
            {
                key: 'lrs',
                label: 'LRs / Bilties',
                value: kpis.lrs_in_period,
                hint: period?.label ?? period_label,
                deltaPct: computeDeltaPct(kpis.lrs_in_period, kpis.lrs_previous),
                icon: FileText,
                tone: 'blue',
            },
        ];

        if (isPresent(kpis.invoiced)) {
            cards.push({
                key: 'invoiced',
                label: 'Invoiced',
                value: formatNullableInrCompact(kpis.invoiced),
                hint: 'Finalized invoices',
                tooltip: `Exact: ${formatNullableInrFull(kpis.invoiced)} (draft & cancelled excluded)`,
                deltaPct: computeDeltaPct(kpis.invoiced, kpis.invoiced_previous),
                icon: IndianRupee,
                tone: 'teal',
            });
        }

        if (isPresent(kpis.collected)) {
            cards.push({
                key: 'collected',
                label: 'Collected',
                value: formatNullableInrCompact(kpis.collected),
                hint: isPresent(kpis.collection_rate)
                    ? `${Number(kpis.collection_rate).toFixed(1)}% collection rate`
                    : 'By payment date',
                tooltip: `Exact: ${formatNullableInrFull(kpis.collected)} (includes TDS & deductions)`,
                deltaPct: computeDeltaPct(kpis.collected, kpis.collected_previous),
                icon: TrendingUp,
                tone: 'green',
            });
        }

        if (isPresent(kpis.customer_outstanding)) {
            cards.push({
                key: 'outstanding',
                label: 'Customer Outstanding',
                value: formatNullableInrCompact(kpis.customer_outstanding),
                hint: `${kpis.open_invoices ?? 0} unpaid`,
                tooltip: `Exact: ${formatNullableInrFull(kpis.customer_outstanding)}`,
                live: true,
                icon: Wallet,
                tone: (kpis.overdue_count ?? 0) > 0 ? 'amber' : 'neutral',
            });
        }

        if (isPresent(kpis.overdue_amount) || (kpis.overdue_count ?? 0) > 0) {
            const cnt = kpis.overdue_count ?? 0;
            cards.push({
                key: 'overdue',
                label: 'Overdue',
                value: formatNullableInrCompact(kpis.overdue_amount),
                hint: `${cnt} invoice${cnt === 1 ? '' : 's'} past due`,
                tooltip: `Exact: ${formatNullableInrFull(kpis.overdue_amount)} (effective due date)`,
                live: true,
                icon: AlertTriangle,
                tone: cnt > 0 ? 'red' : 'neutral',
            });
        }

        if (isPresent(kpis.transporter_outstanding)) {
            cards.push({
                key: 'payable',
                label: 'Transporter Payable',
                value: formatNullableInrCompact(kpis.transporter_outstanding),
                hint: 'Open lorry hire balance',
                tooltip: `Exact: ${formatNullableInrFull(kpis.transporter_outstanding)}`,
                live: true,
                icon: Wallet,
                tone: toNumber(kpis.transporter_outstanding) > 0 ? 'amber' : 'neutral',
            });
        }

        return cards;
    }, [kpis, period?.label, period_label]);

    const portfolioRows: EntitySummaryRow[] = useMemo(
        () =>
            portfolio.map((item) => {
                const cap = item.capacity
                    ? `${item.capacity.branches_used}${item.capacity.branches_limit !== null ? `/${item.capacity.branches_limit}` : ''} br · ${item.capacity.seats_used}${item.capacity.seats_limit !== null ? `/${item.capacity.seats_limit}` : ''} seats`
                    : undefined;
                const unalloc = item.unallocated;
                const hasUnallocChild = Boolean(
                    unalloc &&
                        (unalloc.lrs_in_period > 0 ||
                            toNumber(unalloc.customer_outstanding) > 0 ||
                            toNumber(unalloc.invoiced) > 0 ||
                            toNumber(unalloc.collected) > 0),
                );
                return {
                    id: item.id,
                    name: item.name,
                    subtitle: item.status !== 'Active' ? item.status : undefined,
                    modules: item.modules,
                    capacityLabel: cap,
                    lrsInPeriod: item.metrics.lrs_in_period,
                    invoiced: item.metrics.invoiced ?? null,
                    collected: item.metrics.collected ?? null,
                    customerOutstanding: item.metrics.customer_outstanding ?? null,
                    overdueCount: item.metrics.overdue_count ?? null,
                    overdueAmount: item.metrics.overdue_amount ?? null,
                    ownfleetTrips: item.metrics.ownfleet_trips ?? null,
                    ownfleetTripMargin: item.metrics.ownfleet_trip_margin ?? null,
                    brokerHires: item.metrics.broker_hires ?? null,
                    brokerHiredMargin: item.metrics.broker_hired_margin ?? null,
                    partloadBilties: item.metrics.partload_bilties ?? null,
                    partloadChallans: item.metrics.partload_challans ?? null,
                    dashboardUrl: item.dashboard_url ?? null,
                    children: item.branches,
                    hasUnallocatedChild: hasUnallocChild,
                    unallocatedChild: unalloc ?? null,
                };
            }),
        [portfolio],
    );

    const kpiGridClass =
        portfolioKpiCards.length <= 2
            ? 'grid-cols-2'
            : portfolioKpiCards.length === 3
              ? 'grid-cols-2 sm:grid-cols-3'
              : portfolioKpiCards.length === 4
                ? 'grid-cols-2 xl:grid-cols-4'
                : portfolioKpiCards.length === 5
                  ? 'grid-cols-2 lg:grid-cols-3 xl:grid-cols-5'
                  : 'grid-cols-2 lg:grid-cols-3 xl:grid-cols-6';

    if (selectedCompanyDashboard) {
        return (
            <OwnerCompanyDashboard
                {...selectedCompanyDashboard}
                companySwitcher={companySwitcher}
                onPeriodApply={applyPeriod}
            />
        );
    }

    return (
        <>
            <Head title="Owner · Dashboard" />
            <OwnerPageHeader
                title={`${greeting}, ${owner_name}`}
                actions={
                    <>
                        <Button asChild variant="outline">
                            <Link href={links.companies}>All companies</Link>
                        </Button>
                        <Button asChild>
                            <Link
                                href={links.create_company}
                                aria-label="Create a new company"
                            >
                                Create company
                            </Link>
                        </Button>
                    </>
                }
            >
                <section
                    aria-label="Summary"
                    className="grid grid-cols-2 gap-2.5 sm:gap-3 xl:grid-cols-4"
                >
                    <MetricCard
                        label="Companies"
                        value={totals.companies}
                        hint={`${totals.active_companies} active`}
                        icon={Building2}
                        tone="blue"
                    />
                    <MetricCard
                        label="Branches"
                        value={totals.branches}
                        icon={GitBranch}
                        tone="green"
                    />
                    <MetricCard
                        label="Active subscriptions"
                        value={totals.active_subscriptions}
                        icon={CreditCard}
                        tone="green"
                    />
                    <MetricCard
                        label="Needs attention"
                        value={totals.trial_or_attention}
                        icon={TriangleAlert}
                        tone={
                            totals.trial_or_attention > 0 ? 'amber' : 'neutral'
                        }
                    />
                </section>

                {/* Period Filter & Consolidated Portfolio KPIs */}
                {period ? (
                    <div className="space-y-3">
                        <div className="flex flex-wrap items-center justify-between gap-2.5 rounded-xl border border-border bg-card px-3.5 py-2.5 shadow-xs">
                            <div className="shrink-0">{companySwitcher}</div>
                            <DashboardPeriodFilterBar period={period} onApply={applyPeriod} />
                        </div>

                        {portfolioKpiCards.length > 0 ? (
                            <section
                                aria-label="Portfolio performance"
                                className={cn('grid gap-3', kpiGridClass)}
                            >
                                {portfolioKpiCards.map((card) => (
                                    <ConsolidatedKpiTile
                                        key={card.key}
                                        label={card.label}
                                        value={card.value}
                                        hint={card.hint}
                                        tooltip={card.tooltip}
                                        deltaPct={card.deltaPct}
                                        live={card.live}
                                        icon={card.icon}
                                        tone={card.tone}
                                    />
                                ))}
                            </section>
                        ) : null}
                    </div>
                ) : null}

                {/* Side-by-side Receivables Ageing + Model Margin Scope */}
                {receivables || module_breakdown ? (
                    <div
                        className={cn(
                            'grid gap-4',
                            receivables && module_breakdown
                                ? 'xl:grid-cols-5'
                                : 'grid-cols-1',
                        )}
                    >
                        {receivables ? (
                            <ReceivablesAgeingCard
                                receivables={receivables}
                                title="Portfolio Receivables"
                                showCompanyColumn
                                className={module_breakdown ? 'xl:col-span-3' : ''}
                            />
                        ) : null}
                        {module_breakdown ? (
                            <div className={receivables ? 'xl:col-span-2' : ''}>
                                <ModelBreakdownPanel
                                    ownfleet={module_breakdown.ownfleet}
                                    broker={module_breakdown.broker}
                                    partload={module_breakdown.partload}
                                    periodLabel={period?.label ?? period_label}
                                    lrsInPeriod={kpis?.lrs_in_period ?? null}
                                    defaultExpanded
                                />
                            </div>
                        ) : null}
                    </div>
                ) : null}

                {/* Portfolio Analytics (Financials, Operations, Fleet) */}
                {analytics ? (
                    <section className="min-w-0 rounded-xl border border-border bg-card p-3.5 shadow-xs sm:p-4">
                        <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                            <h2 className="flex items-center gap-1.5 text-[15px] font-semibold text-foreground">
                                <BarChart3 className="size-4 text-[#2FB36F]" />
                                Portfolio Analytics
                            </h2>
                            <div className="inline-flex max-w-full flex-nowrap items-center overflow-x-auto rounded-lg border border-border bg-muted/40 p-0.5">
                                {([
                                    { key: 'financials', label: 'Financials' },
                                    { key: 'operations', label: 'Operations' },
                                    ...(analytics.fleet ? [{ key: 'fleet', label: 'Fleet' }] : []),
                                ] as Array<{ key: 'financials' | 'operations' | 'fleet'; label: string }>).map((tab) => (
                                    <button
                                        key={tab.key}
                                        type="button"
                                        onClick={() => setAnalyticsTab(tab.key)}
                                        className={cn(
                                            'shrink-0 whitespace-nowrap rounded-md px-2.5 py-1 text-xs font-medium transition-colors',
                                            analyticsTab === tab.key
                                                ? 'bg-[#2FB36F] text-white shadow-xs'
                                                : 'text-muted-foreground hover:text-foreground',
                                        )}
                                    >
                                        {tab.label}
                                    </button>
                                ))}
                            </div>
                        </div>

                        {analyticsTab === 'financials' ? (
                            <div className={cn('grid gap-4', analytics.financials.has_financial_trend && analytics.financials.has_invoices ? 'lg:grid-cols-2' : 'grid-cols-1')}>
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

                        {analyticsTab === 'operations' ? (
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

                        {analyticsTab === 'fleet' && analytics.fleet ? (() => {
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
                                                <p className="text-[11px] text-muted-foreground">Current deployment across companies</p>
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
                        })() : null}
                    </section>
                ) : null}

                <div className="grid gap-4 xl:grid-cols-5">
                    <section
                        aria-label="Company quick access"
                        className="space-y-4 xl:col-span-3"
                    >
                        <div className="flex items-center justify-between gap-3">
                            <h2 className="text-sm font-semibold tracking-wide text-muted-foreground uppercase">
                                Company register
                            </h2>
                            <Button asChild variant="link" size="sm">
                                <Link href={links.companies}>Manage all</Link>
                            </Button>
                        </div>
                        <div className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
                            {companies.map((company) => (
                                <div
                                    key={company.id}
                                    className="flex flex-col justify-between rounded-xl border border-border bg-card p-4 shadow-xs"
                                >
                                    <div className="min-w-0 space-y-1">
                                        <p className="truncate font-semibold">
                                            {company.name}
                                        </p>
                                        <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                                            <WorkspaceStatusBadge
                                                status={company.status}
                                            />
                                            <span className="capitalize">
                                                {company.subscription_status.replaceAll(
                                                    '_',
                                                    ' ',
                                                )}
                                            </span>
                                            <span>
                                                {company.branch_count} branch
                                                {company.branch_count === 1
                                                    ? ''
                                                    : 'es'}
                                            </span>
                                        </div>
                                    </div>
                                    <div className="mt-4 flex flex-nowrap items-center gap-1.5 overflow-x-auto">
                                        {company.urls.dashboard ? (
                                            <Button
                                                asChild
                                                size="sm"
                                                variant="outline"
                                                title="Company dashboard"
                                                className="h-8 shrink-0 gap-1 px-2 text-xs"
                                            >
                                                <Link href={company.urls.dashboard}>
                                                    <LayoutDashboard className="size-3.5" aria-hidden />
                                                    <span className="sr-only">Dashboard</span>
                                                </Link>
                                            </Button>
                                        ) : null}
                                        <WorkspaceContextAction
                                            contextUrl={company.urls.context}
                                            redirect={company.urls.settings}
                                            icon={Settings}
                                            label="Manage company"
                                            variant="info"
                                            disabled={!company.can_manage}
                                        />
                                        {company.urls.create_branch ? (
                                            <Button
                                                asChild
                                                size="sm"
                                                title="Create branch"
                                                className="h-8 shrink-0 gap-1 bg-[#2FB36F] px-2.5 text-xs text-white hover:bg-[#279960]"
                                            >
                                                <Link
                                                    href={
                                                        company.urls
                                                            .create_branch
                                                    }
                                                >
                                                    <Plus
                                                        className="size-3.5"
                                                        aria-hidden
                                                    />
                                                    Branch
                                                </Link>
                                            </Button>
                                        ) : null}
                                        <WorkspaceContextAction
                                            contextUrl={company.urls.context}
                                            redirect={company.urls.branches}
                                            icon={GitBranch}
                                            label="Branches"
                                            variant="outline"
                                        />
                                        <WorkspaceContextAction
                                            contextUrl={company.urls.context}
                                            redirect={company.urls.subscription}
                                            icon={CreditCard}
                                            label="Subscription"
                                            variant="outline"
                                        />
                                    </div>
                                </div>
                            ))}
                        </div>
                    </section>

                    <section
                        aria-label="Attention"
                        className="space-y-4 xl:col-span-2"
                    >
                        <div className="flex items-center justify-between gap-3">
                            <h2 className="text-sm font-semibold tracking-wide text-muted-foreground uppercase">
                                Subscription alerts
                            </h2>
                            <Button asChild variant="link" size="sm">
                                <Link href={links.subscriptions}>
                                    Subscriptions
                                </Link>
                            </Button>
                        </div>
                        <div className="rounded-xl border border-border bg-card shadow-xs">
                            {attention.length === 0 ? (
                                <p className="p-4 text-sm text-muted-foreground">
                                    No subscription or lifecycle items need
                                    attention right now.
                                </p>
                            ) : (
                                <ul className="divide-y divide-border">
                                    {attention.map((item, index) => (
                                        <li
                                            key={`${item.title}-${index}`}
                                            className="space-y-1 p-4"
                                        >
                                            <p className="text-sm font-medium">
                                                {item.title}
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                {item.detail}
                                            </p>
                                            {item.href ? (
                                                <Button
                                                    asChild
                                                    variant="link"
                                                    size="sm"
                                                    className="h-auto p-0 text-xs"
                                                >
                                                    <Link href={item.href}>
                                                        Review
                                                    </Link>
                                                </Button>
                                            ) : null}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                        <div className="flex flex-wrap gap-2">
                            <Button asChild variant="outline" size="sm">
                                <Link href={links.users}>
                                    <Users className="size-4" />
                                    Users
                                </Link>
                            </Button>
                            <Button asChild variant="outline" size="sm">
                                <Link href={links.branches}>Branches</Link>
                            </Button>
                            <Button asChild variant="outline" size="sm">
                                <Link href={links.audit}>Audit</Link>
                            </Button>
                        </div>
                    </section>
                </div>

                {portfolioRows.length > 0 && (totals.companies > 1 || totals.branches > 1) ? (
                    <EntitySummaryTable
                        title={`Business & Branch Comparison (${period?.label ?? period_label})`}
                        entityLabel="Company"
                        rows={portfolioRows}
                        showCapacity
                        showEnterButton={false}
                    />
                ) : null}
            </OwnerPageHeader>
        </>
    );
}
