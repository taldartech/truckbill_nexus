import {
    CartesianGrid,
    Line,
    LineChart,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import { formatAmount } from '@/lib/display-format';

type Point = {
    month: string;
    bilties: number;
    invoiced: string | null;
};

export function DashboardTrendChart({
    points,
    showInvoiced = true,
}: {
    points: Point[];
    showInvoiced?: boolean;
}) {
    const hasActivity = points.some(
        (point) =>
            point.bilties > 0 ||
            (showInvoiced &&
                point.invoiced != null &&
                point.invoiced !== '0.00'),
    );

    if (points.length === 0 || !hasActivity) {
        return (
            <p className="text-sm text-muted-foreground">
                No monthly activity in this range.
            </p>
        );
    }

    const data = points.map((point) => ({
        month: point.month,
        bilties: point.bilties,
        invoiced:
            point.invoiced == null ? null : Number.parseFloat(point.invoiced),
    }));

    return (
        <div className="h-56 w-full">
            <ResponsiveContainer width="100%" height="100%">
                <LineChart data={data}>
                    <CartesianGrid strokeDasharray="3 3" vertical={false} />
                    <XAxis dataKey="month" tick={{ fontSize: 12 }} />
                    <YAxis tick={{ fontSize: 12 }} />
                    <Tooltip
                        formatter={(value, name) => {
                            if (name === 'invoiced') {
                                return formatAmount(String(value ?? 0));
                            }

                            return String(value ?? 0);
                        }}
                    />
                    <Line
                        type="monotone"
                        dataKey="bilties"
                        stroke="#2D8CFF"
                        strokeWidth={2}
                        dot={false}
                    />
                    {showInvoiced ? (
                        <Line
                            type="monotone"
                            dataKey="invoiced"
                            stroke="#2FB36F"
                            strokeWidth={2}
                            dot={false}
                        />
                    ) : null}
                </LineChart>
            </ResponsiveContainer>
        </div>
    );
}
