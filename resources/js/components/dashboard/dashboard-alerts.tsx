import { Link } from '@inertiajs/react';

export type DashboardAlert = {
    key: string;
    label: string;
    count: number;
    href: string | null;
    tone: string;
    group: string;
};

export function DashboardAlerts({ alerts }: { alerts: DashboardAlert[] }) {
    if (alerts.length === 0) {
        return null;
    }

    const pending = alerts.reduce((total, alert) => total + alert.count, 0);

    return (
        <section
            aria-label="Alerts"
            className="rounded-lg border border-border bg-card p-3"
        >
            <div className="mb-2 flex items-baseline justify-between gap-2">
                <h2 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                    Alerts
                </h2>
                <p className="text-xs text-muted-foreground">
                    {pending} pending
                </p>
            </div>
            <ul className="divide-y divide-border">
                {alerts.map((alert) => {
                    const toneClass =
                        alert.tone === 'critical'
                            ? 'text-destructive'
                            : 'text-amber-800 dark:text-amber-300';
                    const body = (
                        <>
                            <span className="text-sm">{alert.label}</span>
                            <span
                                className={`text-sm font-semibold tabular-nums ${toneClass}`}
                            >
                                {alert.count}
                            </span>
                        </>
                    );

                    return (
                        <li key={alert.key}>
                            {alert.href ? (
                                <Link
                                    href={alert.href}
                                    className="flex items-center justify-between gap-3 py-1.5 hover:underline"
                                >
                                    {body}
                                </Link>
                            ) : (
                                <div className="flex items-center justify-between gap-3 py-1.5">
                                    {body}
                                </div>
                            )}
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}
