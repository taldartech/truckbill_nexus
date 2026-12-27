import {
    DashboardAlerts,
    type DashboardAlert,
} from '@/components/dashboard/dashboard-alerts';
import {
    DashboardModuleSummaries,
    type DashboardModules,
} from '@/components/dashboard/dashboard-module-summaries';
import { DashboardPerformanceChart } from '@/components/dashboard/dashboard-performance-chart';
import { MetricCard } from '@/components/ui/metric-card';
import { formatAmount, formatPercent } from '@/lib/display-format';

export type DashboardInsightsView = {
    as_of: string;
    can_view_freight?: boolean;
    summary: {
        revenue: string | null;
        expenses: string | null;
        profit: string | null;
        profit_margin: string | null;
        profit_basis: string;
        bilties: number | null;
        receivables: string | null;
        payables: string | null;
    };
    fleet: {
        own_vehicles: number;
        available_vehicles: number;
        vehicles_on_trip: number;
        maintenance_vehicles: number;
    } | null;
    chart: Array<{ month: string; revenue: string; expenses: string }>;
    modules: DashboardModules;
    alerts: DashboardAlert[];
};

function money(value: string | null | undefined): string {
    return value == null ? '—' : formatAmount(value);
}

function profitTone(
    value: string | null | undefined,
): 'green' | 'red' | 'neutral' {
    if (value == null) {
        return 'neutral';
    }

    return Number.parseFloat(value) < 0 ? 'red' : 'green';
}

export function DashboardInsightsPanel({
    insights,
    showMoney,
}: {
    insights: DashboardInsightsView;
    showMoney: boolean;
}) {
    const { summary, fleet } = insights;
    const profitHint =
        summary.profit_basis === 'accounting'
            ? 'Accounting profit'
            : 'Operating contribution';
    const marginHint =
        summary.profit_margin == null
            ? profitHint
            : `${profitHint} · ${formatPercent(summary.profit_margin)}`;

    return (
        <div className="space-y-3">
            <section aria-label="Business summary" className="space-y-2">
                <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
                    {showMoney ? (
                        <>
                            <MetricCard
                                label="Revenue"
                                value={money(summary.revenue)}
                                tone="green"
                                className="p-2.5"
                            />
                            <MetricCard
                                label="Expenses"
                                value={money(summary.expenses)}
                                tone="amber"
                                className="p-2.5"
                            />
                            <MetricCard
                                label="Profit"
                                value={money(summary.profit)}
                                hint={marginHint}
                                tone={profitTone(summary.profit)}
                                className="p-2.5"
                            />
                        </>
                    ) : null}
                    {summary.bilties != null ? (
                        <MetricCard
                            label="Bilties"
                            value={summary.bilties}
                            tone="blue"
                            className="p-2.5"
                        />
                    ) : null}
                    {showMoney ? (
                        <>
                            <MetricCard
                                label="Receivables"
                                value={money(summary.receivables)}
                                hint={`As of ${insights.as_of}`}
                                tone="amber"
                                className="p-2.5"
                            />
                            <MetricCard
                                label="Payables"
                                value={money(summary.payables)}
                                hint={`As of ${insights.as_of}`}
                                tone="amber"
                                className="p-2.5"
                            />
                        </>
                    ) : null}
                </div>
            </section>

            {showMoney ? (
                <DashboardPerformanceChart points={insights.chart} />
            ) : null}

            {fleet ? (
                <section
                    aria-label="Fleet summary"
                    className="rounded-lg border border-border bg-card p-3"
                >
                    <h2 className="mb-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                        Fleet summary
                    </h2>
                    <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                        <FleetStat label="Total" value={fleet.own_vehicles} />
                        <FleetStat
                            label="Available"
                            value={fleet.available_vehicles}
                        />
                        <FleetStat
                            label="On trip"
                            value={fleet.vehicles_on_trip}
                        />
                        <FleetStat
                            label="Maintenance"
                            value={fleet.maintenance_vehicles}
                        />
                    </div>
                </section>
            ) : null}

            <DashboardModuleSummaries modules={insights.modules} />
            <DashboardAlerts alerts={insights.alerts} />
        </div>
    );
}

function FleetStat({ label, value }: { label: string; value: number }) {
    return (
        <div>
            <p className="text-[11px] text-muted-foreground">{label}</p>
            <p className="text-lg font-semibold tabular-nums">{value}</p>
        </div>
    );
}
