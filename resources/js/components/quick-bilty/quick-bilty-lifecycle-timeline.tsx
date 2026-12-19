import { Ban, Check, Circle, Loader2 } from 'lucide-react';
import { cn } from '@/lib/utils';
import type { LifecycleStage } from '@/components/quick-bilty/types';

const nodeRing: Record<string, string> = {
    completed: 'border-primary bg-primary text-primary-foreground',
    in_progress:
        'border-brand-blue bg-brand-blue text-white shadow-[0_0_0_3px_color-mix(in_srgb,var(--brand-blue)_25%,transparent)]',
    pending: 'border-border bg-card text-muted-foreground',
    partial: 'border-amber-500 bg-amber-500 text-white',
    cancelled: 'border-destructive bg-destructive text-destructive-foreground',
};

const labelTone: Record<string, string> = {
    completed: 'text-foreground',
    in_progress: 'text-brand-blue',
    pending: 'text-muted-foreground',
    partial: 'text-amber-700',
    cancelled: 'text-destructive',
};

const lineTone: Record<string, string> = {
    completed: 'bg-primary',
    in_progress: 'bg-brand-blue',
    pending: 'bg-border',
    partial: 'bg-amber-400',
    cancelled: 'bg-destructive/50',
};

function StageIcon({ status }: { status: string }) {
    if (status === 'completed') {
        return <Check className="size-3.5" strokeWidth={2.5} aria-hidden />;
    }
    if (status === 'in_progress') {
        return <Loader2 className="size-3.5 animate-spin" aria-hidden />;
    }
    if (status === 'cancelled') {
        return <Ban className="size-3.5" aria-hidden />;
    }
    if (status === 'partial') {
        return (
            <Check
                className="size-3.5 opacity-80"
                strokeWidth={2.5}
                aria-hidden
            />
        );
    }

    return <Circle className="size-2.5 fill-current" aria-hidden />;
}

export function QuickBiltyLifecycleTimeline({
    stages,
}: {
    stages: LifecycleStage[];
}) {
    return (
        <section
            className="overflow-hidden rounded-xl border border-border bg-card shadow-sm"
            data-testid="quick-bilty-lifecycle"
        >
            <div className="bg-brand-gradient px-3 py-2 text-base font-semibold text-white">
                Lifecycle
            </div>

            {stages.length === 0 ? (
                <p className="px-3 py-4 text-base text-muted-foreground">
                    No applicable stages.
                </p>
            ) : (
                <div className="relative overflow-x-auto p-3 pb-2">
                    {/* Single continuous rail — each span colored by that stage */}
                    <div
                        className="pointer-events-none absolute top-[calc(0.75rem+0.875rem)] flex h-0.5 overflow-hidden rounded-full"
                        style={{
                            left: `calc(${50 / stages.length}% + 0.75rem)`,
                            right: `calc(${50 / stages.length}% + 0.75rem)`,
                        }}
                        aria-hidden
                    >
                        {stages.slice(0, -1).map((stage) => (
                            <span
                                key={`line-${stage.key}`}
                                className={cn(
                                    'h-full min-w-0 flex-1',
                                    lineTone[stage.status] ?? lineTone.pending,
                                )}
                            />
                        ))}
                    </div>

                    <ol className="relative z-10 flex min-w-0 items-start">
                        {stages.map((stage) => {
                            const status = stage.status;

                            return (
                                <li
                                    key={stage.key}
                                    className="flex min-w-[5.5rem] flex-1 flex-col items-center text-center"
                                >
                                    <span
                                        className={cn(
                                            'flex size-7 shrink-0 items-center justify-center rounded-full border-2',
                                            nodeRing[status] ??
                                                nodeRing.pending,
                                        )}
                                        title={stage.status_label}
                                    >
                                        <StageIcon status={status} />
                                        <span className="sr-only">
                                            {stage.status_label}
                                        </span>
                                    </span>

                                    <p
                                        className={cn(
                                            'mt-2 text-sm leading-tight font-semibold',
                                            labelTone[status] ??
                                                labelTone.pending,
                                        )}
                                    >
                                        {stage.label}
                                    </p>
                                    <p className="mt-0.5 text-sm text-muted-foreground">
                                        {stage.status_label}
                                    </p>
                                </li>
                            );
                        })}
                    </ol>
                </div>
            )}
        </section>
    );
}
