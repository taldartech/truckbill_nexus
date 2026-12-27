import { MetricCard } from '@/components/ui/metric-card';
import {
    formatAmount,
    formatPercent,
    formatWeightMt,
} from '@/lib/display-format';
import { DashboardCharts } from '@/components/dashboard/dashboard-charts';
import {
    DashboardModuleSummaries,
    type DashboardModules,
} from '@/components/dashboard/dashboard-module-summaries';

export type DashboardInsightsView = {
    as_of: string;
    can_view_freight?: boolean;
    performance: {
        booked_freight: string | null;
        direct_expenses: string | null;
        operating_contribution: string | null;
        contribution_margin: string | null;
        bilties: number | null;
        goods_transported_mt: string | null;
    };
    financial: {
        booked_freight: string | null;
        invoiced_amount: string | null;
        payments_received: string | null;
        receivables: string | null;
        payables: string | null;
        transporter_outstanding: string | null;
        vendor_outstanding: string | null;
        general_expenses: string | null;
        cash_balance: string | null;
        bank_balance: string | null;
        accounting_revenue: string | null;
        gross_profit: string | null;
        net_profit: string | null;
        profit_margin: string | null;
        as_of: string;
        profit_basis: string;
    };
    fleet: {
        own_vehicles: number;
        available_vehicles: number;
        vehicles_on_trip: number;
        maintenance_vehicles: number;
        completed_trips: number;
        active_trip_ratio: string | null;
        distance_km?: string;
        fuel_litres?: string;
    } | null;
    charts: {
        revenue_expense_profit: Array<{ name: string; amount: string }>;
        revenue_trend: Array<{ month: string; amount: string | null }>;
        revenue_by_product: Array<{ name: string; amount: string }>;
        expense_breakdown: Array<{ name: string; amount: string }>;
        fleet_status: Array<{ name: string; value: number }>;
        monthly_trips: Array<{ month: string; trips: number }>;
        customer_revenue: Array<{ name: string; amount: string }>;
        branch_performance: Array<{ name: string; amount: string }>;
        receivables_ageing: Array<{ name: string; amount: string }>;
        profitability_trend: Array<{ month: string; amount: string }>;
        vehicle_profitability: Array<{ name: string; amount: string }>;
    };
    modules: DashboardModules;
    asset_alerts: Array<{
        key: string;
        label: string;
        count: number | string;
        href: string | null;
    }>;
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
    const { performance, financial, fleet } = insights;

    return (
        <div className="space-y-4">
            <section className="space-y-2">
                <h2 className="text-sm font-semibold">Business performance</h2>
                <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                    {showMoney ? (
                        <>
                            <MetricCard
                                label="Booked freight"
                                value={money(performance.booked_freight)}
                                tone="green"
                            />
                            <MetricCard
                                label="Direct expenses"
                                value={money(performance.direct_expenses)}
                                tone="amber"
                            />
                            <MetricCard
                                label="Operating contribution"
                                value={money(
                                    performance.operating_contribution,
                                )}
                                tone={profitTone(
                                    performance.operating_contribution,
                                )}
                            />
                            <MetricCard
                                label="Contribution margin"
                                value={
                                    performance.contribution_margin == null
                                        ? '—'
                                        : formatPercent(
                                              performance.contribution_margin,
                                          )
                                }
                                tone={profitTone(
                                    performance.operating_contribution,
                                )}
                            />
                        </>
                    ) : null}
                    {performance.bilties != null ? (
                        <MetricCard
                            label="Total bilties"
                            value={performance.bilties}
                            tone="blue"
                        />
                    ) : null}
                    {performance.goods_transported_mt != null ? (
                        <MetricCard
                            label="Goods transported"
                            value={formatWeightMt(
                                performance.goods_transported_mt,
                            )}
                            tone="blue"
                        />
                    ) : null}
                </div>
            </section>

            {showMoney ? (
                <section className="space-y-2">
                    <h2 className="text-sm font-semibold">
                        Financial position
                    </h2>
                    <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                        <MetricCard
                            label="Booked freight"
                            value={money(financial.booked_freight)}
                            hint="Operational booking value"
                            tone="green"
                        />
                        <MetricCard
                            label="Invoiced amount"
                            value={money(financial.invoiced_amount)}
                            hint="Includes GST where charged"
                            tone="green"
                        />
                        <MetricCard
                            label="Payments received"
                            value={money(financial.payments_received)}
                            hint="Cash, TDS and deductions"
                            tone="blue"
                        />
                        <MetricCard
                            label="Customer outstanding"
                            value={money(financial.receivables)}
                            hint={`As of ${financial.as_of}`}
                            tone="amber"
                        />
                        <MetricCard
                            label="Transporter outstanding"
                            value={money(financial.transporter_outstanding)}
                            hint={`As of ${financial.as_of}`}
                            tone="amber"
                        />
                        <MetricCard
                            label="Accounting revenue"
                            value={money(financial.accounting_revenue)}
                            hint="Excludes GST"
                            tone="green"
                        />
                        <MetricCard
                            label="Gross profit"
                            value={money(financial.gross_profit)}
                            hint={
                                financial.profit_basis === 'accounting'
                                    ? 'Accounting statements'
                                    : 'Operating contribution'
                            }
                            tone={profitTone(financial.gross_profit)}
                        />
                        <MetricCard
                            label="Net profit"
                            value={money(financial.net_profit)}
                            tone={profitTone(financial.net_profit)}
                        />
                        <MetricCard
                            label="Profit margin"
                            value={
                                financial.profit_margin == null
                                    ? '—'
                                    : formatPercent(financial.profit_margin)
                            }
                            tone={profitTone(financial.net_profit)}
                        />
                        <MetricCard
                            label="Cash balance"
                            value={money(financial.cash_balance)}
                            hint={`As of ${financial.as_of}`}
                        />
                        <MetricCard
                            label="Bank balance"
                            value={money(financial.bank_balance)}
                            hint={`As of ${financial.as_of}`}
                        />
                        <MetricCard
                            label="General expenses"
                            value={money(financial.general_expenses)}
                            tone="amber"
                        />
                        <MetricCard
                            label="Vendor outstanding"
                            value={money(financial.vendor_outstanding)}
                            hint={`As of ${financial.as_of}`}
                            tone="amber"
                        />
                    </div>
                </section>
            ) : null}

            {fleet ? (
                <section className="space-y-2">
                    <h2 className="text-sm font-semibold">Fleet overview</h2>
                    <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
                        <MetricCard
                            label="On trip"
                            value={fleet.vehicles_on_trip}
                            tone="blue"
                        />
                        <MetricCard
                            label="Available"
                            value={fleet.available_vehicles}
                            tone="green"
                        />
                        <MetricCard
                            label="Maintenance"
                            value={fleet.maintenance_vehicles}
                            tone="amber"
                        />
                        <MetricCard
                            label="Completed trips"
                            value={fleet.completed_trips}
                        />
                        <MetricCard
                            label="Active-trip ratio"
                            value={
                                fleet.active_trip_ratio == null
                                    ? '—'
                                    : formatPercent(fleet.active_trip_ratio)
                            }
                        />
                    </div>
                </section>
            ) : null}

            <DashboardModuleSummaries
                modules={insights.modules}
                showMoney={showMoney}
            />

            <DashboardCharts charts={insights.charts} showMoney={showMoney} />

            {insights.asset_alerts.length > 0 ? (
                <section className="space-y-2">
                    <h2 className="text-sm font-semibold">Fleet and assets</h2>
                    <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                        {insights.asset_alerts.map((alert) => (
                            <MetricCard
                                key={alert.key}
                                label={alert.label}
                                value={
                                    alert.key === 'maintenance_expenses'
                                        ? money(String(alert.count))
                                        : alert.count
                                }
                                href={alert.href ?? undefined}
                                tone="amber"
                            />
                        ))}
                    </div>
                </section>
            ) : null}
        </div>
    );
}
