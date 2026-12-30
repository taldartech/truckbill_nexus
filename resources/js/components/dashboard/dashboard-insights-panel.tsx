import { Link } from '@inertiajs/react';
import {
    DashboardAlerts,
    type DashboardAlert,
} from '@/components/dashboard/dashboard-alerts';
import { DashboardPerformanceChart } from '@/components/dashboard/dashboard-performance-chart';
import { formatAmount, formatPercent } from '@/lib/display-format';
import { cn } from '@/lib/utils';

type Comparison = {
    previous: string | null;
    change_percent: string | null;
    direction: string | null;
    tone: string;
};

export type DashboardInsightsView = {
    as_of: string;
    can_view_freight?: boolean;
    chart_grain?: string;
    filters?: { period: { label: string } };
    summary: {
        revenue: string | null;
        expenses: string | null;
        profit: string | null;
        profit_margin: string | null;
        profit_basis: string;
        profit_complete?: boolean;
        bilties: number | null;
        receivables: string | null;
        payables: string | null;
        comparison?: {
            revenue: Comparison;
            expenses: Comparison;
            profit: Comparison;
            bilties: Comparison;
        };
    };
    financial?: {
        receivables: string | null;
        payables: string | null;
        ageing: {
            current: string;
            overdue_1_30: string;
            overdue_30_plus: string;
        } | null;
        outstanding_href: string | null;
    };
    fleet: {
        own_vehicles: number;
        available_vehicles: number;
        vehicles_on_trip: number;
        maintenance_vehicles: number;
        unavailable_vehicles?: number;
        available_percent?: string;
        on_trip_percent?: string;
        maintenance_percent?: string;
        unavailable_percent?: string;
        active_trip_ratio?: string;
    } | null;
    chart: Array<{
        month: string;
        revenue: string;
        expenses: string;
        profit?: string | null;
        margin?: string | null;
    }>;
    alerts: DashboardAlert[];
};

function money(value: string | null | undefined): string {
    return value == null ? '—' : formatAmount(value);
}

function comparisonLabel(comparison: Comparison | undefined): {
    text: string;
    className: string;
} {
    if (comparison?.change_percent == null) {
        return {
            text: 'No prior comparison',
            className: 'text-muted-foreground',
        };
    }

    const value = Number.parseFloat(comparison.change_percent);
    const signed = `${value > 0 ? '+' : ''}${formatPercent(comparison.change_percent)}`;
    const className =
        comparison.tone === 'positive'
            ? 'text-emerald-700 dark:text-emerald-400'
            : comparison.tone === 'negative'
              ? 'text-destructive'
              : 'text-muted-foreground';

    return { text: signed, className };
}

function KpiCard({
    label,
    value,
    comparison,
}: {
    label: string;
    value: string | number;
    comparison?: Comparison;
}) {
    const delta = comparisonLabel(comparison);

    return (
        <div className="rounded-lg border border-border bg-card px-3 py-2">
            <p className="text-[11px] font-medium tracking-wide text-muted-foreground uppercase">
                {label}
            </p>
            <p className="text-lg font-semibold tracking-tight tabular-nums">
                {value}
            </p>
            <p className={cn('text-xs tabular-nums', delta.className)}>
                {delta.text}
            </p>
        </div>
    );
}

function SegmentedBar({
    segments,
}: {
    segments: Array<{ key: string; amount: number; className: string }>;
}) {
    const total = segments.reduce((sum, segment) => sum + segment.amount, 0);

    return (
        <div
            className="flex h-2.5 overflow-hidden rounded-full bg-muted"
            role="img"
            aria-hidden={total === 0}
        >
            {total === 0
                ? null
                : segments
                      .filter((segment) => segment.amount > 0)
                      .map((segment) => (
                          <div
                              key={segment.key}
                              className={segment.className}
                              style={{
                                  width: `${(segment.amount / total) * 100}%`,
                              }}
                          />
                      ))}
        </div>
    );
}

export function DashboardInsightsPanel({
    insights,
    showMoney,
}: {
    insights: DashboardInsightsView;
    showMoney: boolean;
}) {
    const { summary, fleet } = insights;
    const profitComplete = summary.profit_complete !== false;
    const comparison = summary.comparison;
    const ageing = insights.financial?.ageing ?? null;
    const periodLabel = insights.filters?.period.label ?? 'Selected period';

    return (
        <div className="space-y-3">
            <section
                aria-label="Business summary"
                className="grid gap-2 sm:grid-cols-2 xl:grid-cols-4"
            >
                {showMoney ? (
                    <>
                        <KpiCard
                            label="Revenue"
                            value={money(summary.revenue)}
                            comparison={comparison?.revenue}
                        />
                        <KpiCard
                            label="Expenses"
                            value={money(summary.expenses)}
                            comparison={comparison?.expenses}
                        />
                        <KpiCard
                            label="Gross profit"
                            value={profitComplete ? money(summary.profit) : '—'}
                            comparison={
                                profitComplete ? comparison?.profit : undefined
                            }
                        />
                    </>
                ) : null}
                {summary.bilties != null ? (
                    <KpiCard
                        label="Total bilties"
                        value={summary.bilties}
                        comparison={comparison?.bilties}
                    />
                ) : null}
            </section>

            <div className="grid gap-3 lg:grid-cols-2">
                {showMoney ? (
                    <DashboardPerformanceChart
                        points={insights.chart}
                        grain={insights.chart_grain}
                        periodLabel={periodLabel}
                        profit={summary.profit}
                        margin={summary.profit_margin}
                        profitBasis={summary.profit_basis}
                        profitComplete={profitComplete}
                    />
                ) : (
                    <div />
                )}
                <DashboardAlerts alerts={insights.alerts} />
            </div>

            <div className="grid gap-3 lg:grid-cols-2">
                {showMoney ? (
                    <section
                        aria-label="Outstanding balances"
                        className="rounded-lg border border-border bg-card p-3"
                    >
                        <div className="mb-2 flex items-baseline justify-between gap-2">
                            <h2 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                Outstanding balances
                            </h2>
                            {insights.financial?.outstanding_href ? (
                                <Link
                                    href={insights.financial.outstanding_href}
                                    className="text-xs font-medium text-primary hover:underline"
                                >
                                    Outstanding report
                                </Link>
                            ) : null}
                        </div>
                        <div className="mb-3 grid grid-cols-2 gap-2">
                            <div>
                                <p className="text-[11px] text-muted-foreground">
                                    Receivables
                                </p>
                                <p className="text-base font-semibold tabular-nums">
                                    {money(summary.receivables)}
                                </p>
                            </div>
                            <div>
                                <p className="text-[11px] text-muted-foreground">
                                    Payables
                                </p>
                                <p className="text-base font-semibold tabular-nums">
                                    {money(summary.payables)}
                                </p>
                            </div>
                        </div>
                        {ageing ? (
                            <div className="space-y-2">
                                <p className="text-[11px] text-muted-foreground">
                                    Receivables ageing
                                </p>
                                <SegmentedBar
                                    segments={[
                                        {
                                            key: 'current',
                                            amount: Number.parseFloat(
                                                ageing.current,
                                            ),
                                            className: 'bg-[#2FB36F]',
                                        },
                                        {
                                            key: '1-30',
                                            amount: Number.parseFloat(
                                                ageing.overdue_1_30,
                                            ),
                                            className: 'bg-[#F59E0B]',
                                        },
                                        {
                                            key: '30-plus',
                                            amount: Number.parseFloat(
                                                ageing.overdue_30_plus,
                                            ),
                                            className: 'bg-destructive',
                                        },
                                    ]}
                                />
                                <ul className="flex flex-wrap gap-x-3 gap-y-1 text-[11px] text-muted-foreground">
                                    <li>
                                        <span className="mr-1 inline-block size-2 rounded-full bg-[#2FB36F]" />
                                        Current {money(ageing.current)}
                                    </li>
                                    <li>
                                        <span className="mr-1 inline-block size-2 rounded-full bg-[#F59E0B]" />
                                        1–30 days overdue{' '}
                                        {money(ageing.overdue_1_30)}
                                    </li>
                                    <li>
                                        <span className="mr-1 inline-block size-2 rounded-full bg-destructive" />
                                        30+ days overdue{' '}
                                        {money(ageing.overdue_30_plus)}
                                    </li>
                                </ul>
                            </div>
                        ) : null}
                    </section>
                ) : null}

                {fleet ? (
                    <section
                        aria-label="Fleet status"
                        className="rounded-lg border border-border bg-card p-3"
                    >
                        <div className="mb-2 flex items-baseline justify-between gap-2">
                            <h2 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                Fleet status
                            </h2>
                            <p className="text-xs text-muted-foreground">
                                {fleet.own_vehicles} vehicles
                            </p>
                        </div>
                        <SegmentedBar
                            segments={[
                                {
                                    key: 'on-trip',
                                    amount: fleet.vehicles_on_trip,
                                    className: 'bg-[#2D8CFF]',
                                },
                                {
                                    key: 'available',
                                    amount: fleet.available_vehicles,
                                    className: 'bg-[#2FB36F]',
                                },
                                {
                                    key: 'maintenance',
                                    amount: fleet.maintenance_vehicles,
                                    className: 'bg-[#F59E0B]',
                                },
                                {
                                    key: 'unavailable',
                                    amount: fleet.unavailable_vehicles ?? 0,
                                    className: 'bg-muted-foreground/50',
                                },
                            ]}
                        />
                        <ul className="mt-2 grid grid-cols-2 gap-1.5 text-sm">
                            <FleetStatusRow
                                label="On trip"
                                count={fleet.vehicles_on_trip}
                                percent={fleet.on_trip_percent}
                                swatch="bg-[#2D8CFF]"
                            />
                            <FleetStatusRow
                                label="Available"
                                count={fleet.available_vehicles}
                                percent={fleet.available_percent}
                                swatch="bg-[#2FB36F]"
                            />
                            <FleetStatusRow
                                label="Maintenance"
                                count={fleet.maintenance_vehicles}
                                percent={fleet.maintenance_percent}
                                swatch="bg-[#F59E0B]"
                            />
                            {(fleet.unavailable_vehicles ?? 0) > 0 ? (
                                <FleetStatusRow
                                    label="Unavailable"
                                    count={fleet.unavailable_vehicles ?? 0}
                                    percent={fleet.unavailable_percent}
                                    swatch="bg-muted-foreground/50"
                                />
                            ) : null}
                        </ul>
                        <p className="mt-2 text-xs text-muted-foreground">
                            Current active-trip ratio{' '}
                            {formatPercent(fleet.active_trip_ratio ?? '0')}
                        </p>
                    </section>
                ) : null}
            </div>
        </div>
    );
}

function FleetStatusRow({
    label,
    count,
    percent,
    swatch,
}: {
    label: string;
    count: number;
    percent?: string;
    swatch: string;
}) {
    return (
        <li className="flex items-center justify-between gap-2">
            <span className="flex items-center gap-1.5 text-muted-foreground">
                <span className={cn('size-2 rounded-full', swatch)} />
                {label}
            </span>
            <span className="font-medium tabular-nums">
                {count}
                {percent != null ? ` · ${formatPercent(percent)}` : ''}
            </span>
        </li>
    );
}
