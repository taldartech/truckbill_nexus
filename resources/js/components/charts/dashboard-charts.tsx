import {
    Bar,
    BarChart,
    CartesianGrid,
    Legend,
    Line,
    LineChart,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';

const DEFAULT_COLORS = [
    '#2563eb',
    '#16a34a',
    '#d97706',
    '#dc2626',
    '#7c3aed',
    '#0891b2',
];

export type ChartSeries = {
    dataKey: string;
    name: string;
    color?: string;
};

export function formatInrCompact(value: number | string | null | undefined): string {
    const num = typeof value === 'string' ? Number.parseFloat(value) : (value ?? 0);
    if (!Number.isFinite(num)) {
        return '₹0';
    }

    const abs = Math.abs(num);
    const sign = num < 0 ? '-' : '';

    if (abs >= 10_000_000) {
        return `${sign}₹${(abs / 10_000_000).toFixed(abs % 10_000_000 === 0 ? 0 : 1)}Cr`;
    }
    if (abs >= 100_000) {
        return `${sign}₹${(abs / 100_000).toFixed(abs % 100_000 === 0 ? 0 : 1)}L`;
    }
    if (abs >= 1_000) {
        return `${sign}₹${(abs / 1_000).toFixed(abs % 1_000 === 0 ? 0 : 1)}K`;
    }

    return new Intl.NumberFormat('en-IN', {
        style: 'currency',
        currency: 'INR',
        maximumFractionDigits: 0,
    }).format(num);
}

export function formatInrFull(value: number | string | null | undefined): string {
    const num = typeof value === 'string' ? Number.parseFloat(value) : (value ?? 0);
    if (!Number.isFinite(num)) {
        return '₹0.00';
    }

    return new Intl.NumberFormat('en-IN', {
        style: 'currency',
        currency: 'INR',
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(num);
}

export function DashboardTrendBarChart({
    data,
    xKey = 'month',
    series,
    currency = false,
    height = 240,
}: {
    data: Array<Record<string, string | number | null>>;
    xKey?: string;
    series: ChartSeries[];
    currency?: boolean;
    height?: number;
}) {
    if (data.length === 0) {
        return (
            <p className="py-10 text-center text-xs text-muted-foreground">
                No data available for this period.
            </p>
        );
    }

    return (
        <div style={{ width: '100%', height }}>
            <ResponsiveContainer width="100%" height="100%">
                <BarChart data={data} margin={{ top: 8, right: 8, left: 0, bottom: 0 }}>
                    <CartesianGrid strokeDasharray="3 3" vertical={false} className="stroke-border/50" />
                    <XAxis dataKey={xKey} tick={{ fontSize: 11 }} axisLine={false} tickLine={false} />
                    <YAxis
                        tick={{ fontSize: 11 }}
                        axisLine={false}
                        tickLine={false}
                        allowDecimals={currency}
                        tickFormatter={(val: number) =>
                            currency ? formatInrCompact(val) : String(val)
                        }
                        width={currency ? 58 : 34}
                    />
                    <Tooltip
                        cursor={{ fill: 'rgba(148, 163, 184, 0.12)' }}
                        contentStyle={{
                            fontSize: '12px',
                            borderRadius: '8px',
                            borderColor: 'var(--border, #e2e8f0)',
                            backgroundColor: 'var(--card, #ffffff)',
                            boxShadow: '0 4px 12px rgba(0, 0, 0, 0.08)',
                        }}
                        formatter={(val: unknown, name: unknown) => [
                            currency
                                ? formatInrFull(typeof val === 'number' || typeof val === 'string' ? val : 0)
                                : String(val ?? 0),
                            String(name ?? ''),
                        ]}
                    />
                    <Legend wrapperStyle={{ fontSize: 12 }} />
                    {series.map((s, idx) => (
                        <Bar
                            key={s.dataKey}
                            dataKey={s.dataKey}
                            name={s.name}
                            fill={s.color ?? DEFAULT_COLORS[idx % DEFAULT_COLORS.length]}
                            maxBarSize={28}
                            radius={[4, 4, 0, 0]}
                        />
                    ))}
                </BarChart>
            </ResponsiveContainer>
        </div>
    );
}

export function DashboardTrendLineChart({
    data,
    xKey = 'month',
    series,
    currency = false,
    height = 240,
}: {
    data: Array<Record<string, string | number | null>>;
    xKey?: string;
    series: ChartSeries[];
    currency?: boolean;
    height?: number;
}) {
    if (data.length === 0) {
        return (
            <p className="py-10 text-center text-xs text-muted-foreground">
                No data available for this period.
            </p>
        );
    }

    return (
        <div style={{ width: '100%', height }}>
            <ResponsiveContainer width="100%" height="100%">
                <LineChart data={data} margin={{ top: 8, right: 8, left: 0, bottom: 0 }}>
                    <CartesianGrid strokeDasharray="3 3" vertical={false} className="stroke-border/50" />
                    <XAxis dataKey={xKey} tick={{ fontSize: 11 }} axisLine={false} tickLine={false} />
                    <YAxis
                        tick={{ fontSize: 11 }}
                        axisLine={false}
                        tickLine={false}
                        allowDecimals={currency}
                        tickFormatter={(val: number) =>
                            currency ? formatInrCompact(val) : String(val)
                        }
                        width={currency ? 58 : 34}
                    />
                    <Tooltip
                        contentStyle={{
                            fontSize: '12px',
                            borderRadius: '8px',
                            borderColor: 'var(--border, #e2e8f0)',
                            backgroundColor: 'var(--card, #ffffff)',
                            boxShadow: '0 4px 12px rgba(0, 0, 0, 0.08)',
                        }}
                        formatter={(val: unknown, name: unknown) => [
                            currency
                                ? formatInrFull(typeof val === 'number' || typeof val === 'string' ? val : 0)
                                : String(val ?? 0),
                            String(name ?? ''),
                        ]}
                    />
                    <Legend wrapperStyle={{ fontSize: 12 }} />
                    {series.map((s, idx) => (
                        <Line
                            key={s.dataKey}
                            type="monotone"
                            dataKey={s.dataKey}
                            name={s.name}
                            stroke={s.color ?? DEFAULT_COLORS[idx % DEFAULT_COLORS.length]}
                            strokeWidth={2}
                            dot={{ r: 3 }}
                        />
                    ))}
                </LineChart>
            </ResponsiveContainer>
        </div>
    );
}
