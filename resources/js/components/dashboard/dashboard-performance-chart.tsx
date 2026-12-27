import {
    CartesianGrid,
    Legend,
    Line,
    LineChart,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import { formatAmount } from '@/lib/display-format';

type Point = { month: string; revenue: string; expenses: string };

function monthLabel(month: string): string {
    const [year, monthNumber] = month.split('-');
    const date = new Date(Number(year), Number(monthNumber) - 1, 1);

    return date.toLocaleString('en-IN', { month: 'short' });
}

export function DashboardPerformanceChart({ points }: { points: Point[] }) {
    const data = points.map((point) => ({
        month: monthLabel(point.month),
        revenue: Number.parseFloat(point.revenue),
        expenses: Number.parseFloat(point.expenses),
    }));
    const empty = data.every(
        (point) => point.revenue === 0 && point.expenses === 0,
    );

    if (empty) {
        return null;
    }

    return (
        <section
            aria-label="Business performance"
            className="rounded-lg border border-border bg-card p-3"
        >
            <h2 className="mb-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                Business performance
            </h2>
            <div className="h-44 w-full">
                <ResponsiveContainer width="100%" height="100%">
                    <LineChart data={data}>
                        <CartesianGrid strokeDasharray="3 3" vertical={false} />
                        <XAxis dataKey="month" tick={{ fontSize: 11 }} />
                        <YAxis
                            tick={{ fontSize: 11 }}
                            tickFormatter={(value: number) =>
                                formatAmount(String(value))
                            }
                            width={72}
                        />
                        <Tooltip
                            formatter={(value) =>
                                formatAmount(String(value ?? 0))
                            }
                        />
                        <Legend />
                        <Line
                            type="monotone"
                            dataKey="revenue"
                            name="Revenue"
                            stroke="#2FB36F"
                            strokeWidth={2}
                            dot={false}
                        />
                        <Line
                            type="monotone"
                            dataKey="expenses"
                            name="Expenses"
                            stroke="#F59E0B"
                            strokeWidth={2}
                            dot={false}
                        />
                    </LineChart>
                </ResponsiveContainer>
            </div>
        </section>
    );
}
