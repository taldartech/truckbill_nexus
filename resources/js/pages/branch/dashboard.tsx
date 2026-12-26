import { Head, Link } from '@inertiajs/react';
import { Fuel, LayoutGrid, Settings, Truck, Wallet } from 'lucide-react';
import { AppIconAction } from '@/components/app-icon-action';
import {
    DashboardPeriodFilter,
    type DashboardPeriod,
} from '@/components/dashboard/dashboard-period-filter';
import { DashboardTrendChart } from '@/components/dashboard/dashboard-trend-chart';
import { PageShell } from '@/components/page-shell';
import ShellEmptyState from '@/components/shell-empty-state';
import { MetricCard } from '@/components/ui/metric-card';
import { formatAmount } from '@/lib/display-format';

type Insights = {
    period: DashboardPeriod;
    can_view_freight: boolean;
    common: {
        bilties: number;
        pending_invoices: number | null;
        outstanding_receivables: string | null;
        outstanding_payables: string | null;
        booked_freight: string | null;
        invoiced_revenue: string | null;
        collected: string | null;
        freight_expenses: string | null;
        gross_profit: string | null;
    };
    ownFleet: {
        entitled: boolean;
        metrics: {
            own_vehicles: number;
            available_vehicles: number;
            vehicles_on_trip: number;
            trips_pending: number;
            trips_in_progress: number;
            trips_completed: number;
        };
        financials: {
            freight_revenue: string;
            trip_expenses: string | null;
            trip_profitability: string | null;
        } | null;
        alerts: { document_expiries: number; maintenance_alerts: number };
        links: Record<string, string | null>;
    } | null;
    broker: {
        entitled: boolean;
        can_view_hires: boolean;
        metrics: {
            bilty_awaiting_hire: number | null;
            open_hires: number | null;
            pending_memo: number;
            pending_invoices: number | null;
        };
        financials: {
            freight_revenue: string;
            lorry_hire_expenses: string | null;
            transporter_outstanding: string | null;
            gross_profitability: string | null;
        } | null;
        links: Record<string, string | null>;
    } | null;
    partload: {
        entitled: boolean;
        can_view_deliveries: boolean;
        metrics: {
            total_bilties: number;
            bilties_pending_loading: number | null;
            open_challans: number | null;
            in_transit: number;
            pending_forward: number | null;
            pending_deliveries: number | null;
            delivery_receipts: number | null;
        };
        financials: { freight_collection: string } | null;
        links: Record<string, string | null>;
    } | null;
    recent: Array<{
        id: string;
        lr_number: string;
        lr_date: string | null;
        status: string;
        freight_total: string | null;
        href: string;
    }>;
    trend: Array<{ month: string; bilties: number; invoiced: string | null }>;
    alerts: Array<{ label: string; count: number; href: string | null }>;
};

type BranchDashboardProps = {
    branch: { id: string; name: string; status: string };
    insights: Insights;
    dashboardDescription?: string;
    links: {
        settings: string;
        create_bilty?: string | null;
    };
};

function money(value: string | null | undefined): string {
    return value == null ? '—' : formatAmount(value);
}

export default function BranchDashboard({
    branch,
    insights,
    dashboardDescription,
    links,
}: BranchDashboardProps) {
    const { common, ownFleet, broker, partload } = insights;

    return (
        <>
            <Head title="Dashboard" />
            {branch.status === 'Deactivated' ? (
                <p
                    role="status"
                    className="rounded-xl border border-border bg-muted/40 px-4 py-3 text-sm"
                >
                    This branch is deactivated. Existing work can be completed,
                    cancelled, or deleted. New bilties cannot be created until
                    the branch is reactivated.
                </p>
            ) : null}
            <PageShell
                title="Dashboard"
                description={
                    dashboardDescription ??
                    `${branch.name} — what needs attention in this branch.`
                }
                actions={
                    <>
                        {links.create_bilty ? (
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
                        ) : null}
                        <AppIconAction
                            icon={Settings}
                            label="Branch settings"
                            href={links.settings}
                            variant="outline"
                            size="default"
                            className="gap-2 px-3"
                        >
                            <span className="text-sm font-medium">
                                Settings
                            </span>
                        </AppIconAction>
                    </>
                }
            >
                <div className="mb-4">
                    <DashboardPeriodFilter period={insights.period} />
                </div>

                {insights.alerts.length > 0 ? (
                    <section className="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        {insights.alerts.map((alert) => (
                            <MetricCard
                                key={alert.label}
                                label={alert.label}
                                value={alert.count}
                                tone="amber"
                                href={alert.href ?? undefined}
                            />
                        ))}
                    </section>
                ) : null}

                <section className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <MetricCard
                        label="Bilties"
                        value={common.bilties}
                        icon={LayoutGrid}
                        tone="blue"
                    />
                    {common.pending_invoices != null ? (
                        <MetricCard
                            label="Pending invoices"
                            value={common.pending_invoices}
                            icon={Wallet}
                            tone="amber"
                        />
                    ) : null}
                    {insights.can_view_freight ? (
                        <MetricCard
                            label="Receivables"
                            value={money(common.outstanding_receivables)}
                            tone="amber"
                        />
                    ) : null}
                    {common.outstanding_payables != null ? (
                        <MetricCard
                            label="Payables"
                            value={money(common.outstanding_payables)}
                            tone="amber"
                        />
                    ) : null}
                    {insights.can_view_freight ? (
                        <>
                            <MetricCard
                                label="Booked freight"
                                value={money(common.booked_freight)}
                                tone="green"
                            />
                            <MetricCard
                                label="Invoiced revenue"
                                value={money(common.invoiced_revenue)}
                                tone="green"
                            />
                            <MetricCard
                                label="Collected"
                                value={money(common.collected)}
                                tone="blue"
                            />
                            <MetricCard
                                label="Gross profit"
                                value={money(common.gross_profit)}
                                tone="green"
                            />
                        </>
                    ) : null}
                </section>

                {ownFleet?.entitled ? (
                    <section className="mb-4 space-y-2.5">
                        <h2 className="text-sm font-semibold">OwnFleet</h2>
                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            <MetricCard
                                label="Vehicles"
                                value={ownFleet.metrics.own_vehicles}
                                icon={Truck}
                                tone="green"
                                href={ownFleet.links.own_vehicles ?? undefined}
                            />
                            <MetricCard
                                label="Available vehicles"
                                value={ownFleet.metrics.available_vehicles}
                                tone="green"
                            />
                            <MetricCard
                                label="Vehicles on trip"
                                value={ownFleet.metrics.vehicles_on_trip}
                                tone="blue"
                            />
                            <MetricCard
                                label="Pending trips"
                                value={ownFleet.metrics.trips_pending}
                                tone="blue"
                                href={
                                    ownFleet.links.pending_bilties ?? undefined
                                }
                            />
                            <MetricCard
                                label="Completed trips"
                                value={ownFleet.metrics.trips_completed}
                                tone="neutral"
                            />
                            <MetricCard
                                label="Document expiries"
                                value={ownFleet.alerts.document_expiries}
                                icon={Fuel}
                                tone="amber"
                            />
                            <MetricCard
                                label="Maintenance alerts"
                                value={ownFleet.alerts.maintenance_alerts}
                                tone="amber"
                            />
                            {ownFleet.financials ? (
                                <>
                                    <MetricCard
                                        label="Freight revenue"
                                        value={money(
                                            ownFleet.financials.freight_revenue,
                                        )}
                                        tone="green"
                                    />
                                    <MetricCard
                                        label="Trip expenses"
                                        value={money(
                                            ownFleet.financials.trip_expenses,
                                        )}
                                        tone="amber"
                                    />
                                    <MetricCard
                                        label="Trip profitability"
                                        value={money(
                                            ownFleet.financials
                                                .trip_profitability,
                                        )}
                                        tone="green"
                                    />
                                </>
                            ) : null}
                        </div>
                    </section>
                ) : null}

                {broker?.entitled ? (
                    <section className="mb-4 space-y-2.5">
                        <h2 className="text-sm font-semibold">Broker</h2>
                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            {broker.can_view_hires ? (
                                <>
                                    <MetricCard
                                        label="Pending Lorry Hire"
                                        value={
                                            broker.metrics
                                                .bilty_awaiting_hire ?? 0
                                        }
                                        href={
                                            broker.links.awaiting_hire ??
                                            undefined
                                        }
                                        tone="blue"
                                    />
                                    <MetricCard
                                        label="Active consignments"
                                        value={broker.metrics.open_hires ?? 0}
                                        href={
                                            broker.links.open_hires ?? undefined
                                        }
                                        tone="green"
                                    />
                                </>
                            ) : null}
                            <MetricCard
                                label="Pending Memo/POD"
                                value={broker.metrics.pending_memo}
                                tone="amber"
                            />
                            {broker.metrics.pending_invoices != null ? (
                                <MetricCard
                                    label="Pending invoices"
                                    value={broker.metrics.pending_invoices}
                                    tone="amber"
                                />
                            ) : null}
                            {broker.financials ? (
                                <>
                                    <MetricCard
                                        label="Freight revenue"
                                        value={money(
                                            broker.financials.freight_revenue,
                                        )}
                                        tone="green"
                                    />
                                    <MetricCard
                                        label="Lorry Hire expenses"
                                        value={money(
                                            broker.financials
                                                .lorry_hire_expenses,
                                        )}
                                        tone="amber"
                                    />
                                    <MetricCard
                                        label="Transporter outstanding"
                                        value={money(
                                            broker.financials
                                                .transporter_outstanding,
                                        )}
                                        tone="amber"
                                    />
                                    <MetricCard
                                        label="Gross profitability"
                                        value={money(
                                            broker.financials
                                                .gross_profitability,
                                        )}
                                        tone="green"
                                    />
                                </>
                            ) : null}
                        </div>
                    </section>
                ) : null}

                {partload?.entitled ? (
                    <section className="mb-4 space-y-2.5">
                        <h2 className="text-sm font-semibold">Partload</h2>
                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            <MetricCard
                                label="Bilties"
                                value={partload.metrics.total_bilties}
                                href={partload.links.bilties ?? undefined}
                                tone="blue"
                            />
                            <MetricCard
                                label="Pending loading"
                                value={
                                    partload.metrics.bilties_pending_loading ??
                                    '—'
                                }
                                href={
                                    partload.links.pending_loading ?? undefined
                                }
                                tone="amber"
                            />
                            <MetricCard
                                label="Outgoing challans"
                                value={partload.metrics.open_challans ?? '—'}
                                href={partload.links.challans ?? undefined}
                                tone="blue"
                            />
                            <MetricCard
                                label="In transit"
                                value={partload.metrics.in_transit}
                                tone="blue"
                            />
                            <MetricCard
                                label="Pending forwarding"
                                value={partload.metrics.pending_forward ?? '—'}
                                href={partload.links.inwards ?? undefined}
                                tone="amber"
                            />
                            <MetricCard
                                label="Pending deliveries"
                                value={
                                    partload.metrics.pending_deliveries ?? '—'
                                }
                                href={
                                    partload.links.pending_delivery ?? undefined
                                }
                                tone="amber"
                            />
                            {partload.metrics.delivery_receipts != null ? (
                                <MetricCard
                                    label="Delivery receipts"
                                    value={partload.metrics.delivery_receipts}
                                    tone="green"
                                />
                            ) : null}
                            {partload.financials ? (
                                <MetricCard
                                    label="Freight collection"
                                    value={money(
                                        partload.financials.freight_collection,
                                    )}
                                    tone="green"
                                />
                            ) : null}
                        </div>
                    </section>
                ) : null}

                <section className="mb-4 space-y-2">
                    <h2 className="text-sm font-semibold">Monthly trend</h2>
                    <DashboardTrendChart
                        points={insights.trend}
                        showInvoiced={insights.can_view_freight}
                    />
                </section>

                <section className="space-y-2">
                    <h2 className="text-sm font-semibold">Recent bilties</h2>
                    {insights.recent.length === 0 ? (
                        <ShellEmptyState
                            title="No recent bilties"
                            description="Create a bilty or open the register from the sidebar."
                        />
                    ) : (
                        <ul className="divide-y divide-border rounded-lg border border-border">
                            {insights.recent.map((row) => (
                                <li
                                    key={row.id}
                                    className="flex items-center justify-between gap-3 px-3 py-2 text-sm"
                                >
                                    <Link
                                        href={row.href}
                                        className="font-medium text-[#2D8CFF] hover:underline"
                                    >
                                        {row.lr_number}
                                    </Link>
                                    <span className="text-muted-foreground">
                                        {row.lr_date ?? '—'}
                                    </span>
                                    {insights.can_view_freight ? (
                                        <span>{money(row.freight_total)}</span>
                                    ) : null}
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </PageShell>
        </>
    );
}
