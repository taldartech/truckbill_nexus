import { Link } from '@inertiajs/react';
import { useState } from 'react';

export type DashboardAlert = {
    key: string;
    label: string;
    count: number;
    href: string | null;
    tone: string;
    group: string;
};

const INITIAL_LIMIT = 6;

export function DashboardAlerts({ alerts }: { alerts: DashboardAlert[] }) {
    const [expanded, setExpanded] = useState(false);
    const visible = expanded ? alerts : alerts.slice(0, INITIAL_LIMIT);

    return (
        <section
            aria-label="Needs attention"
            className="rounded-lg border border-border bg-card p-3"
        >
            <div className="mb-2 flex items-baseline justify-between gap-2">
                <h2 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                    Needs attention
                </h2>
                {alerts.length > INITIAL_LIMIT ? (
                    <button
                        type="button"
                        className="text-xs font-medium text-primary hover:underline"
                        onClick={() => setExpanded((value) => !value)}
                    >
                        {expanded ? 'Show fewer' : 'View all alerts'}
                    </button>
                ) : null}
            </div>
            {alerts.length === 0 ? (
                <p className="py-6 text-center text-sm text-muted-foreground">
                    All clear
                </p>
            ) : (
                <ul className="divide-y divide-border">
                    {visible.map((alert) => {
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
            )}
        </section>
    );
}
