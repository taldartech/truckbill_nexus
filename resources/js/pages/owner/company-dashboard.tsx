import { Head, Link, router } from '@inertiajs/react';
import {
    AlertTriangle,
    Building2,
    CreditCard,
    FileText,
    GitBranch,
    History,
    IndianRupee,
    Settings,
    TrendingUp,
    Users,
    Wallet,
} from 'lucide-react';
import { useMemo } from 'react';
import type { ReactNode } from 'react';
import { DashboardTrendBarChart } from '@/components/charts/dashboard-charts';
import {
    ConsolidatedKpiTile,
    DashboardPeriodFilterBar,
    EntitySummaryTable,
    ModelBreakdownPanel,
    PortfolioAnalyticsPanel,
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
    DashboardAnalyticsData,
    DashboardKpis,
    DashboardPeriod,
    EntitySummaryRow,
    OwnFleetSnapshot,
    PartloadSnapshot,
    ProfitAvailability,
    ReceivablesData,
} from '@/components/dashboard/unified-dashboard-widgets';
import { OwnerPageHeader } from '@/components/owner/owner-page-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { cn } from '@/lib/utils';

export type CompanyDashboardProps = {
    scope: 'company';
    period: DashboardPeriod;
    company: {
        id: string;
        name: string;
        status: string;
        subscription_status: string;
        modules: string[];
        has_invoices: boolean;
        has_lorry_hire: boolean;
        has_partload_challans: boolean;
        capacity: {
            branches_used: number;
            branches_limit: number | null;
            seats_used: number;
            seats_limit: number | null;
        } | null;
    };
    kpis: DashboardKpis;
    modules: {
        ownfleet: { current: OwnFleetSnapshot | null; previous: OwnFleetSnapshot | null } | null;
        broker: { current: BrokerSnapshot | null; previous: BrokerSnapshot | null } | null;
        partload: { current: PartloadSnapshot | null; previous: PartloadSnapshot | null } | null;
    };
    profit_availability: ProfitAvailability;
    receivables: ReceivablesData | null;
    analytics?: DashboardAnalyticsData | null;
    branches: BranchBreakdownRow[];
    unallocated: BranchBreakdownRow | null;
    has_unallocated: boolean;
    links: {
        owner_home: string;
        settings: string;
        branches: string;
        users: string;
        subscription: string;
        audit: string;
    };
    company_options?: Array<{ id: string; name: string; dashboard_url?: string }>;
    companySwitcher?: ReactNode;
    onPeriodApply?: (params: { period: string; from_date?: string; to_date?: string }) => void;
};

export default function OwnerCompanyDashboard({
    period,
    company,
    kpis,
    modules,
    profit_availability,
    receivables,
    analytics = null,
    branches,
    unallocated,
    has_unallocated,
    links,
    company_options,
    companySwitcher,
    onPeriodApply,
}: CompanyDashboardProps) {
    const activePeriodParams = () => ({
        period: period.key,
        ...(period.key === 'custom' ? { from_date: period.from, to_date: period.to } : {}),
    });

    const handleCompanySwitch = (companyId: string) => {
        const params = activePeriodParams();
        if (!companyId) {
            router.get(links.owner_home, params, { preserveScroll: true });
            return;
        }
        const match = company_options?.find((c) => c.id === companyId);
        const target = match?.dashboard_url ?? `/management/companies/${companyId}/dashboard`;
        router.get(target, params, { preserveScroll: true });
    };

    const resolvedSwitcher =
        companySwitcher ??
        (company_options && company_options.length > 0 ? (
            <div className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border bg-muted/40 px-2.5">
                <Building2 className="size-3.5 shrink-0 text-muted-foreground" />
                <label htmlFor="company-dashboard-scope-select" className="sr-only">
                    Dashboard company scope
                </label>
                <select
                    id="company-dashboard-scope-select"
                    value={company.id}
                    onChange={(e) => handleCompanySwitch(e.target.value)}
                    className="h-full cursor-pointer bg-transparent pr-1 text-xs leading-none font-medium text-foreground focus:outline-none"
                >
                    <option value="">All Companies ({company_options.length})</option>
                    {company_options.map((c) => (
                        <option key={c.id} value={c.id}>
                            {c.name}
                        </option>
                    ))}
                </select>
            </div>
        ) : null);
    const applyPeriod = (params: { period: string; from_date?: string; to_date?: string }) => {
        if (onPeriodApply) {
            onPeriodApply(params);
            return;
        }
        router.get(window.location.pathname, params, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const kpiCards = useMemo(() => {
        const cards: Array<{
            key: string;
            label: string;
            value: string | number;
            hint?: string;
            tooltip?: string;
            deltaPct?: number | null;
            invertDelta?: boolean;
            live?: boolean;
            icon: typeof FileText;
            tone: 'green' | 'blue' | 'amber' | 'teal' | 'purple' | 'neutral' | 'red' | 'slate';
        }> = [
            {
                key: 'lrs',
                label: 'LRs / Bilties',
                value: kpis.lrs_in_period,
                hint: period.label,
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
                hint: 'Finalized invoices in period',
                tooltip: `Exact: ${formatNullableInrFull(kpis.invoiced)} (draft & cancelled excluded)`,
                deltaPct: computeDeltaPct(kpis.invoiced, kpis.invoiced_previous),
                icon: IndianRupee,
                tone: 'teal',
            });
        }

        if (isPresent(kpis.collected)) {
            const rateLabel = isPresent(kpis.collection_rate)
                ? `${Number(kpis.collection_rate).toFixed(1)}% collection rate`
                : 'Payments by payment date';
            cards.push({
                key: 'collected',
                label: 'Collected',
                value: formatNullableInrCompact(kpis.collected),
                hint: rateLabel,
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
                hint: `${kpis.open_invoices ?? 0} unpaid invoice${kpis.open_invoices === 1 ? '' : 's'}`,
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
                hint: `${cnt} invoice${cnt === 1 ? '' : 's'} past due date`,
                tooltip: `Exact: ${formatNullableInrFull(kpis.overdue_amount)} (using effective due date)`,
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
    }, [kpis, period.label]);

    const branchRows: EntitySummaryRow[] = useMemo(() => {
        const mapped: EntitySummaryRow[] = branches.map((b) => ({
            id: b.id,
            name: b.name,
            subtitle: b.is_active === false ? 'Inactive' : undefined,
            lrsInPeriod: b.lrs_in_period,
            invoiced: b.invoiced ?? null,
            collected: b.collected ?? null,
            collectionRate: b.collection_rate ?? null,
            customerOutstanding: b.customer_outstanding ?? null,
            overdueCount: b.overdue_count ?? null,
            overdueAmount: b.overdue_amount ?? null,
            ownfleetTrips: b.ownfleet_trips ?? null,
            ownfleetTripMargin: b.ownfleet_trip_margin ?? null,
            brokerHires: b.broker_hires ?? null,
            brokerHiredMargin: b.broker_hired_margin ?? null,
            partloadBilties: b.partload_bilties ?? null,
            partloadChallans: b.partload_challans ?? null,
            enterUrl: b.enter_url ?? null,
        }));

        if (has_unallocated && unallocated) {
            mapped.push({
                id: 'unallocated',
                name: 'Unallocated / Company-level',
                subtitle: 'Records without an assigned branch',
                isUnallocated: true,
                lrsInPeriod: unallocated.lrs_in_period,
                invoiced: unallocated.invoiced ?? null,
                collected: unallocated.collected ?? null,
                collectionRate: unallocated.collection_rate ?? null,
                customerOutstanding: unallocated.customer_outstanding ?? null,
                overdueCount: unallocated.overdue_count ?? null,
                overdueAmount: unallocated.overdue_amount ?? null,
                ownfleetTrips: unallocated.ownfleet_trips ?? null,
                ownfleetTripMargin: unallocated.ownfleet_trip_margin ?? null,
                brokerHires: unallocated.broker_hires ?? null,
                brokerHiredMargin: unallocated.broker_hired_margin ?? null,
                partloadBilties: unallocated.partload_bilties ?? null,
                partloadChallans: unallocated.partload_challans ?? null,
                enterUrl: null,
            });
        }

        return mapped;
    }, [branches, has_unallocated, unallocated]);

    const kpiGridClass =
        kpiCards.length <= 2
            ? 'grid-cols-2'
            : kpiCards.length === 3
              ? 'grid-cols-2 sm:grid-cols-3'
              : kpiCards.length === 4
                ? 'grid-cols-2 xl:grid-cols-4'
                : kpiCards.length === 5
                  ? 'grid-cols-2 lg:grid-cols-3 xl:grid-cols-5'
                  : 'grid-cols-2 lg:grid-cols-3 xl:grid-cols-6';

    const invoiceTrend = receivables?.invoice_vs_collection ?? [];

    return (
        <>
            <Head title={`${company.name} · Dashboard`} />
            <OwnerPageHeader
                title={company.name}
                description="Company performance & branch breakdown"
                breadcrumbs={[
                    { label: 'All Companies', href: links.owner_home },
                    { label: company.name },
                ]}
                badges={
                    <div className="flex flex-wrap items-center gap-1.5">
                        <WorkspaceStatusBadge status={company.status} />
                        <Badge variant="outline" className="text-[11px] font-normal capitalize">
                            Plan: {company.subscription_status.replaceAll('_', ' ')}
                        </Badge>
                        {company.capacity ? (
                            <Badge variant="secondary" className="text-[11px] font-normal tabular-nums">
                                {company.capacity.branches_used}
                                {company.capacity.branches_limit !== null
                                    ? `/${company.capacity.branches_limit}`
                                    : ''}{' '}
                                br · {company.capacity.seats_used}
                                {company.capacity.seats_limit !== null
                                    ? `/${company.capacity.seats_limit}`
                                    : ''}{' '}
                                seats
                            </Badge>
                        ) : null}
                    </div>
                }
                actions={
                    <div className="flex flex-wrap items-center gap-1.5">
                        <Button asChild variant="outline" size="sm">
                            <Link href={links.branches}>
                                <GitBranch className="size-3.5" />
                                Branches
                            </Link>
                        </Button>
                        <Button asChild variant="outline" size="sm">
                            <Link href={links.users}>
                                <Users className="size-3.5" />
                                Users
                            </Link>
                        </Button>
                        <Button asChild variant="outline" size="sm">
                            <Link href={links.subscription}>
                                <CreditCard className="size-3.5" />
                                Subscription
                            </Link>
                        </Button>
                        <Button asChild variant="outline" size="sm">
                            <Link href={links.settings}>
                                <Settings className="size-3.5" />
                                Settings
                            </Link>
                        </Button>
                        <Button asChild variant="outline" size="sm">
                            <Link href={links.audit}>
                                <History className="size-3.5" />
                                Audit
                            </Link>
                        </Button>
                    </div>
                }
            >
                {/* Period Filter + Company Scope Switcher */}
                <div className="flex flex-wrap items-center justify-between gap-2.5 rounded-xl border border-border bg-card px-3.5 py-2.5 shadow-xs">
                    {resolvedSwitcher ? <div className="shrink-0">{resolvedSwitcher}</div> : null}
                    <DashboardPeriodFilterBar period={period} onApply={applyPeriod} />
                </div>

                {/* Consolidated KPI Strip */}
                <section aria-label="Company KPIs" className={cn('grid gap-3', kpiGridClass)}>
                    {kpiCards.map((card) => (
                        <ConsolidatedKpiTile
                            key={card.key}
                            label={card.label}
                            value={card.value}
                            hint={card.hint}
                            tooltip={card.tooltip}
                            deltaPct={card.deltaPct}
                            invertDelta={card.invertDelta}
                            live={card.live}
                            icon={card.icon}
                            tone={card.tone}
                        />
                    ))}
                </section>

                {/* Model Margin Breakdown (Honest scope — never fakes consolidated net profit) */}
                <ModelBreakdownPanel
                    ownfleet={modules.ownfleet?.current}
                    broker={modules.broker?.current}
                    partload={modules.partload?.current}
                    profitAvailability={profit_availability}
                    periodLabel={period.label}
                    lrsInPeriod={kpis.lrs_in_period}
                />

                {/* Company Analytics (Financials, Operations, Fleet) */}
                <PortfolioAnalyticsPanel
                    analytics={analytics}
                    title="Company Analytics"
                    fleetSubtitle="Current deployment of company fleet"
                />

                {/* Side-by-side Receivables & Ageing + Invoice vs Collection */}
                {receivables ? (
                    <div className="grid gap-4 lg:grid-cols-2">
                        <ReceivablesAgeingCard receivables={receivables} />

                        <section className="flex flex-col rounded-xl border border-border bg-card p-4 shadow-xs">
                            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                                <h2 className="text-[15px] font-semibold text-foreground">
                                    Invoice vs Collection
                                </h2>
                                <span className="text-xs text-muted-foreground">
                                    Last 6 months (by payment date)
                                </span>
                            </div>
                            <div className="flex-1">
                                <DashboardTrendBarChart
                                    data={invoiceTrend}
                                    currency
                                    height={240}
                                    series={[
                                        { dataKey: 'invoiced', name: 'Invoiced', color: '#2563eb' },
                                        { dataKey: 'collected', name: 'Collected', color: '#16a34a' },
                                    ]}
                                />
                            </div>
                        </section>
                    </div>
                ) : null}

                {/* Compact Expandable Branch-wise Performance Table */}
                <EntitySummaryTable
                    title={`Branch Performance (${period.label})`}
                    entityLabel="Branch"
                    rows={branchRows}
                    showEnterButton
                    emptyMessage="No branches found for this company."
                />
            </OwnerPageHeader>
        </>
    );
}
