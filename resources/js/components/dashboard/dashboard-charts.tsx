import {
    Bar,
    BarChart,
    CartesianGrid,
    Cell,
    Line,
    LineChart,
    Pie,
    PieChart,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import type { ReactNode } from 'react';
import { formatAmount } from '@/lib/display-format';

const COLORS = [
    '#2FB36F',
    '#2D8CFF',
    '#F59E0B',
    '#EF4444',
    '#6366F1',
    '#14B8A6',
];

type NamedAmount = { name: string; amount: string };
type NamedValue = { name: string; value: number };
type MonthAmount = { month: string; amount: string | null };

function moneyTick(value: number): string {
    return formatAmount(String(value));
}

function ChartFrame({
    title,
    empty,
    children,
}: {
    title: string;
    empty: boolean;
    children: ReactNode;
}) {
    if (empty) {
        return null;
    }

    return (
        <section className="space-y-2 rounded-lg border border-border bg-card p-3">
            <h3 className="text-sm font-semibold">{title}</h3>
            <div className="h-52 w-full">{children}</div>
        </section>
    );
}

export function DashboardCharts({
    charts,
    showMoney,
}: {
    charts: {
        revenue_expense_profit: NamedAmount[];
        revenue_trend: MonthAmount[];
        revenue_by_product: NamedAmount[];
        expense_breakdown: NamedAmount[];
        fleet_status: NamedValue[];
        monthly_trips: Array<{ month: string; trips: number }>;
        customer_revenue: NamedAmount[];
        branch_performance: NamedAmount[];
        receivables_ageing: NamedAmount[];
        profitability_trend: Array<{ month: string; amount: string }>;
        vehicle_profitability: NamedAmount[];
    };
    showMoney: boolean;
}) {
    const money = (rows: NamedAmount[]) =>
        rows.map((row) => ({
            name: row.name,
            amount: Number.parseFloat(row.amount),
        }));
    const hasAmount = (rows: NamedAmount[]) =>
        rows.some((row) => row.amount !== '0.00');

    return (
        <div className="grid gap-3 lg:grid-cols-2">
            <ChartFrame
                title="Revenue vs expenses vs profit"
                empty={!showMoney || !hasAmount(charts.revenue_expense_profit)}
            >
                <ResponsiveContainer width="100%" height="100%">
                    <BarChart data={money(charts.revenue_expense_profit)}>
                        <CartesianGrid strokeDasharray="3 3" vertical={false} />
                        <XAxis dataKey="name" tick={{ fontSize: 12 }} />
                        <YAxis
                            width={92}
                            tick={{ fontSize: 11 }}
                            tickFormatter={moneyTick}
                        />
                        <Tooltip
                            formatter={(value) => formatAmount(String(value))}
                        />
                        <Bar dataKey="amount" fill="#2D8CFF" />
                    </BarChart>
                </ResponsiveContainer>
            </ChartFrame>
            <ChartFrame
                title="Revenue trend"
                empty={
                    !showMoney ||
                    !charts.revenue_trend.some(
                        (point) =>
                            point.amount != null && point.amount !== '0.00',
                    )
                }
            >
                <ResponsiveContainer width="100%" height="100%">
                    <LineChart
                        data={charts.revenue_trend.map((point) => ({
                            month: point.month,
                            amount:
                                point.amount == null
                                    ? 0
                                    : Number.parseFloat(point.amount),
                        }))}
                    >
                        <CartesianGrid strokeDasharray="3 3" vertical={false} />
                        <XAxis dataKey="month" tick={{ fontSize: 12 }} />
                        <YAxis
                            width={92}
                            tick={{ fontSize: 11 }}
                            tickFormatter={moneyTick}
                        />
                        <Tooltip
                            formatter={(value) => formatAmount(String(value))}
                        />
                        <Line
                            type="monotone"
                            dataKey="amount"
                            stroke="#2FB36F"
                            strokeWidth={2}
                            dot={false}
                        />
                    </LineChart>
                </ResponsiveContainer>
            </ChartFrame>
            <ChartFrame
                title="Profitability trend"
                empty={
                    !showMoney ||
                    !charts.profitability_trend.some(
                        (point) => point.amount !== '0.00',
                    )
                }
            >
                <ResponsiveContainer width="100%" height="100%">
                    <LineChart
                        data={charts.profitability_trend.map((point) => ({
                            month: point.month,
                            amount: Number.parseFloat(point.amount),
                        }))}
                    >
                        <CartesianGrid strokeDasharray="3 3" vertical={false} />
                        <XAxis dataKey="month" tick={{ fontSize: 12 }} />
                        <YAxis
                            width={92}
                            tick={{ fontSize: 11 }}
                            tickFormatter={moneyTick}
                        />
                        <Tooltip
                            formatter={(value) => formatAmount(String(value))}
                        />
                        <Line
                            type="monotone"
                            dataKey="amount"
                            stroke="#2D8CFF"
                            strokeWidth={2}
                            dot={false}
                        />
                    </LineChart>
                </ResponsiveContainer>
            </ChartFrame>
            <ChartFrame
                title="Revenue by product"
                empty={!showMoney || charts.revenue_by_product.length < 2}
            >
                <ResponsiveContainer width="100%" height="100%">
                    <PieChart>
                        <Pie
                            data={money(charts.revenue_by_product)}
                            dataKey="amount"
                            nameKey="name"
                            innerRadius={48}
                            outerRadius={72}
                        >
                            {charts.revenue_by_product.map((row, index) => (
                                <Cell
                                    key={row.name}
                                    fill={COLORS[index % COLORS.length]}
                                />
                            ))}
                        </Pie>
                        <Tooltip
                            formatter={(value) => formatAmount(String(value))}
                        />
                    </PieChart>
                </ResponsiveContainer>
            </ChartFrame>
            <ChartFrame
                title="Expense breakdown"
                empty={!showMoney || !hasAmount(charts.expense_breakdown)}
            >
                <ResponsiveContainer width="100%" height="100%">
                    <PieChart>
                        <Pie
                            data={money(charts.expense_breakdown)}
                            dataKey="amount"
                            nameKey="name"
                            innerRadius={48}
                            outerRadius={72}
                        >
                            {charts.expense_breakdown.map((row, index) => (
                                <Cell
                                    key={row.name}
                                    fill={COLORS[index % COLORS.length]}
                                />
                            ))}
                        </Pie>
                        <Tooltip
                            formatter={(value) => formatAmount(String(value))}
                        />
                    </PieChart>
                </ResponsiveContainer>
            </ChartFrame>
            <ChartFrame
                title="Fleet status"
                empty={!charts.fleet_status.some((row) => row.value > 0)}
            >
                <ResponsiveContainer width="100%" height="100%">
                    <PieChart>
                        <Pie
                            data={charts.fleet_status}
                            dataKey="value"
                            nameKey="name"
                            innerRadius={48}
                            outerRadius={72}
                        >
                            {charts.fleet_status.map((row, index) => (
                                <Cell
                                    key={row.name}
                                    fill={COLORS[index % COLORS.length]}
                                />
                            ))}
                        </Pie>
                        <Tooltip />
                    </PieChart>
                </ResponsiveContainer>
            </ChartFrame>
            <ChartFrame
                title="Monthly trip performance"
                empty={!charts.monthly_trips.some((row) => row.trips > 0)}
            >
                <ResponsiveContainer width="100%" height="100%">
                    <BarChart data={charts.monthly_trips}>
                        <CartesianGrid strokeDasharray="3 3" vertical={false} />
                        <XAxis dataKey="month" tick={{ fontSize: 12 }} />
                        <YAxis tick={{ fontSize: 12 }} />
                        <Tooltip />
                        <Bar dataKey="trips" fill="#2FB36F" />
                    </BarChart>
                </ResponsiveContainer>
            </ChartFrame>
            <ChartFrame
                title="Customer-wise revenue"
                empty={!showMoney || !hasAmount(charts.customer_revenue)}
            >
                <ResponsiveContainer width="100%" height="100%">
                    <BarChart
                        data={money(charts.customer_revenue)}
                        layout="vertical"
                    >
                        <CartesianGrid
                            strokeDasharray="3 3"
                            horizontal={false}
                        />
                        <XAxis
                            type="number"
                            tick={{ fontSize: 11 }}
                            tickFormatter={moneyTick}
                        />
                        <YAxis
                            type="category"
                            dataKey="name"
                            width={96}
                            tick={{ fontSize: 11 }}
                        />
                        <Tooltip
                            formatter={(value) => formatAmount(String(value))}
                        />
                        <Bar dataKey="amount" fill="#2D8CFF" />
                    </BarChart>
                </ResponsiveContainer>
            </ChartFrame>
            <ChartFrame
                title="Vehicle-wise profitability"
                empty={!showMoney || !hasAmount(charts.vehicle_profitability)}
            >
                <ResponsiveContainer width="100%" height="100%">
                    <BarChart
                        data={money(charts.vehicle_profitability)}
                        layout="vertical"
                    >
                        <CartesianGrid
                            strokeDasharray="3 3"
                            horizontal={false}
                        />
                        <XAxis
                            type="number"
                            tick={{ fontSize: 11 }}
                            tickFormatter={moneyTick}
                        />
                        <YAxis
                            type="category"
                            dataKey="name"
                            width={96}
                            tick={{ fontSize: 11 }}
                        />
                        <Tooltip
                            formatter={(value) => formatAmount(String(value))}
                        />
                        <Bar dataKey="amount" fill="#2FB36F" />
                    </BarChart>
                </ResponsiveContainer>
            </ChartFrame>
            <ChartFrame
                title="Branch-wise performance"
                empty={!showMoney || !hasAmount(charts.branch_performance)}
            >
                <ResponsiveContainer width="100%" height="100%">
                    <BarChart data={money(charts.branch_performance)}>
                        <CartesianGrid strokeDasharray="3 3" vertical={false} />
                        <XAxis dataKey="name" tick={{ fontSize: 12 }} />
                        <YAxis
                            width={92}
                            tick={{ fontSize: 11 }}
                            tickFormatter={moneyTick}
                        />
                        <Tooltip
                            formatter={(value) => formatAmount(String(value))}
                        />
                        <Bar dataKey="amount" fill="#2FB36F" />
                    </BarChart>
                </ResponsiveContainer>
            </ChartFrame>
            <ChartFrame
                title="Receivables ageing"
                empty={
                    !showMoney ||
                    !charts.receivables_ageing.some(
                        (row) => row.amount !== '0.00',
                    )
                }
            >
                <ResponsiveContainer width="100%" height="100%">
                    <BarChart data={money(charts.receivables_ageing)}>
                        <CartesianGrid strokeDasharray="3 3" vertical={false} />
                        <XAxis dataKey="name" tick={{ fontSize: 12 }} />
                        <YAxis
                            width={92}
                            tick={{ fontSize: 11 }}
                            tickFormatter={moneyTick}
                        />
                        <Tooltip
                            formatter={(value) => formatAmount(String(value))}
                        />
                        <Bar dataKey="amount" fill="#F59E0B" />
                    </BarChart>
                </ResponsiveContainer>
            </ChartFrame>
        </div>
    );
}
