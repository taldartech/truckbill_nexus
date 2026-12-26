import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { dashboard } from '@/routes';

export type DashboardPeriod = {
    key: string;
    label: string;
    from: string;
    to: string;
};

const PRESETS = [
    { key: 'today', label: 'Today' },
    { key: '7d', label: '7 days' },
    { key: 'this_month', label: 'This month' },
    { key: 'last_month', label: 'Last month' },
] as const;

export function DashboardPeriodFilter({ period }: { period: DashboardPeriod }) {
    const [fromDate, setFromDate] = useState(period.from);
    const [toDate, setToDate] = useState(period.to);

    useEffect(() => {
        setFromDate(period.from);
        setToDate(period.to);
    }, [period.from, period.to]);

    const visit = (query: Record<string, string>) => {
        router.get(dashboard.url(), query, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    return (
        <div className="flex flex-col gap-2">
            <div className="flex flex-wrap items-center gap-2">
                {PRESETS.map((preset) => (
                    <Button
                        key={preset.key}
                        type="button"
                        size="sm"
                        variant={
                            period.key === preset.key ? 'default' : 'outline'
                        }
                        onClick={() => visit({ period: preset.key })}
                    >
                        {preset.label}
                    </Button>
                ))}
                <Button
                    type="button"
                    size="sm"
                    variant={period.key === 'custom' ? 'default' : 'outline'}
                    onClick={() =>
                        visit({
                            period: 'custom',
                            from_date: fromDate,
                            to_date: toDate,
                        })
                    }
                >
                    Custom
                </Button>
            </div>
            {period.key === 'custom' ? (
                <div className="flex flex-wrap items-end gap-2">
                    <label className="grid gap-1 text-xs text-muted-foreground">
                        From
                        <Input
                            type="date"
                            value={fromDate}
                            onChange={(event) =>
                                setFromDate(event.target.value)
                            }
                        />
                    </label>
                    <label className="grid gap-1 text-xs text-muted-foreground">
                        To
                        <Input
                            type="date"
                            value={toDate}
                            onChange={(event) => setToDate(event.target.value)}
                        />
                    </label>
                    <Button
                        type="button"
                        size="sm"
                        onClick={() =>
                            visit({
                                period: 'custom',
                                from_date: fromDate,
                                to_date: toDate,
                            })
                        }
                    >
                        Apply
                    </Button>
                </div>
            ) : (
                <p className="text-xs text-muted-foreground">
                    {period.from} to {period.to}
                </p>
            )}
        </div>
    );
}
