import {
    Bar,
    BarChart,
    CartesianGrid,
    Legend,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import { formatAmount, formatPercent } from '@/lib/display-format';

type Point = {
    month: string;
    revenue: string;
    expenses: string;
    profit?: string | null;
    margin?: string | null;
};

function bucketLabel(bucket: string, grain: string): string {
    if (grain === 'day' || bucket.length === 10) {
        const date = new Date(`${bucket}T00:00:00`);

        return date.toLocaleString('en-IN', {
            day: 'numeric',
            month: 'short',
        });
    }

    const [year, monthNumber] = bucket.split('-');
    const date = new Date(Number(year), Number(monthNumber) - 1, 1);

    return date.toLocaleString('en-IN', { month: 'short' });
}

export function DashboardPerformanceChart({
    points,
    grain = 'month',
    periodLabel,
    profit,
    margin,
    profitBasis,
    profitComplete,
}: {
    points: Point[];
    grain?: string;
    periodLabel: string;
    profit: string | null;
    margin: string | null;
    profitBasis: string;
    profitComplete: boolean;
}) {
    const data = points.map((point) => ({
        label: bucketLabel(point.month, grain),
        revenue: Number.parseFloat(point.revenue),
        expenses: Number.parseFloat(point.expenses),
        profit: point.profit == null ? null : Number.parseFloat(point.profit),
        margin: point.margin,
    }));
    const empty = data.every(
        (point) => point.revenue === 0 && point.expenses === 0,
    );
    const basisLabel =
        profitBasis === 'accounting'
            ? 'Accounting profit'
            : 'Operating contribution';

    return (
        <section
            aria-label="Profitability"
            className="rounded-lg border border-border bg-card p-3"
        >
            <div className="mb-2 flex flex-wrap items-baseline justify-between gap-2">
                <h2 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                    Profitability
                </h2>
                <p className="text-xs text-muted-foreground">{periodLabel}</p>
            </div>
            {empty ? (
                <p className="py-8 text-center text-sm text-muted-foreground">
                    No revenue or expense activity in this period.
                </p>
            ) : (
                <div className="h-48 w-full min-w-0">
                    <ResponsiveContainer width="100%" height="100%">
                        <BarChart data={data} barGap={2} barCategoryGap="18%">
                            <CartesianGrid
                                strokeDasharray="3 3"
                                vertical={false}
                            />
                            <XAxis dataKey="label" tick={{ fontSize: 11 }} />
                            <YAxis
                                tick={{ fontSize: 11 }}
                                tickFormatter={(value: number) =>
                                    formatAmount(String(value))
                                }
                                width={72}
                            />
                            <Tooltip
                                formatter={(value, name) => {
                                    if (
                                        name === 'Revenue' ||
                                        name === 'Expenses'
                                    ) {
                                        return formatAmount(String(value ?? 0));
                                    }

                                    return String(value ?? '');
                                }}
                                labelFormatter={(label, payload) => {
                                    const point = payload?.[0]?.payload as
                                        | {
                                              profit: number | null;
                                              margin: string | null;
                                          }
                                        | undefined;
                                    const heading =
                                        typeof label === 'string' ||
                                        typeof label === 'number'
                                            ? String(label)
                                            : '';
                                    if (!point) {
                                        return heading;
                                    }
                                    const profitText =
                                        point.profit == null
                                            ? '—'
                                            : formatAmount(
                                                  String(point.profit),
                                              );
                                    const marginText =
                                        point.margin == null
                                            ? ''
                                            : ` · ${formatPercent(point.margin)}`;

                                    return `${heading} · Profit ${profitText}${marginText}`;
                                }}
                            />
                            <Legend />
                            <Bar
                                dataKey="revenue"
                                name="Revenue"
                                fill="#2FB36F"
                                radius={[2, 2, 0, 0]}
                            />
                            <Bar
                                dataKey="expenses"
                                name="Expenses"
                                fill="#F59E0B"
                                radius={[2, 2, 0, 0]}
                            />
                        </BarChart>
                    </ResponsiveContainer>
                </div>
            )}
            <div className="mt-2 grid grid-cols-2 gap-2 border-t border-border pt-2">
                <div>
                    <p className="text-[11px] text-muted-foreground">
                        {profitComplete ? 'Gross profit' : basisLabel}
                    </p>
                    <p className="text-sm font-semibold tabular-nums">
                        {profitComplete && profit != null
                            ? formatAmount(profit)
                            : '—'}
                    </p>
                    <p className="text-[11px] text-muted-foreground">
                        {profitComplete
                            ? basisLabel
                            : 'Recorded costs incomplete'}
                    </p>
                </div>
                <div>
                    <p className="text-[11px] text-muted-foreground">Margin</p>
                    <p className="text-sm font-semibold tabular-nums">
                        {profitComplete && margin != null
                            ? formatPercent(margin)
                            : '—'}
                    </p>
                </div>
            </div>
        </section>
    );
}
