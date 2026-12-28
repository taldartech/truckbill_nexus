import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { TripDetailCard } from '@/components/trip-detail';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatAmount } from '@/lib/display-format';
import { useUlipFeature } from '@/lib/ulip-availability';
import { assign, fetch as fetchTolls } from '@/routes/branch/trips/tolls';

type TollStatus = 'review' | 'pending' | 'recorded';

type TollRow = {
    id: string;
    crossed_at: string;
    toll_plaza_name: string;
    vehicle_class: string | null;
    estimated_charge: string | null;
    actual_expense: string | null;
    status: TollStatus;
};

export type TripTollTransactionsPayload = {
    rows: TollRow[];
    summary: {
        total_crossings: number;
        estimated_total: string | null;
        recorded_total: string | null;
        last_fetched: string | null;
    };
    history_incomplete: boolean;
    can_view_amounts: boolean;
    can_fetch: boolean;
};

const STATUS_LABELS: Record<TollStatus, string> = {
    review: 'Needs review',
    pending: 'Pending',
    recorded: 'Recorded',
};

export function TripTollTransactions({
    tripId,
    tolls,
}: {
    tripId: string;
    tolls: TripTollTransactionsPayload | null | undefined;
}) {
    const available = useUlipFeature('fastag_crossings');
    const { errors } = usePage<{ errors?: Record<string, string> }>().props;
    const [busy, setBusy] = useState(false);

    if (!available || !tolls) {
        return null;
    }

    const submit = (url: string) => {
        router.post(
            url,
            {},
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
            },
        );
    };

    const summary = [
        ['Total Toll Crossings', String(tolls.summary.total_crossings)],
        ...(tolls.can_view_amounts
            ? [
                  [
                      'Estimated Toll Charges',
                      formatAmount(tolls.summary.estimated_total),
                  ],
                  [
                      'Recorded Toll Expenses',
                      formatAmount(tolls.summary.recorded_total),
                  ],
              ]
            : []),
        ['Last Fetched', tolls.summary.last_fetched ?? 'Never'],
    ];
    const headings = [
        'Date & Time',
        'Toll Plaza',
        'Vehicle Class',
        ...(tolls.can_view_amounts
            ? ['Estimated Charge', 'Actual Expense']
            : []),
        'Status',
    ];

    return (
        <TripDetailCard
            id="trip-toll-transactions"
            title="Toll Transactions"
            actions={
                tolls.can_fetch ? (
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        disabled={busy}
                        onClick={() => submit(fetchTolls.url(tripId))}
                    >
                        {busy ? 'Please wait…' : 'Fetch Toll Transactions'}
                    </Button>
                ) : null
            }
        >
            <div className="space-y-3 p-4">
                <InputError message={errors?.toll} />
                <dl className="grid grid-cols-2 gap-2 lg:grid-cols-4">
                    {summary.map(([label, value]) => (
                        <div
                            key={label}
                            className="rounded-md border border-border px-3 py-2"
                        >
                            <dt className="text-xs text-muted-foreground">
                                {label}
                            </dt>
                            <dd className="text-sm font-semibold">{value}</dd>
                        </div>
                    ))}
                </dl>
                {tolls.history_incomplete ? (
                    <p
                        role="status"
                        className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800"
                    >
                        Toll history for this trip may be incomplete. FASTag
                        provides only the last 72 hours of crossings.
                    </p>
                ) : null}
                {tolls.rows.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No toll crossings recorded for this trip yet.
                    </p>
                ) : (
                    <div className="overflow-x-auto rounded-md border border-border">
                        <table className="w-full min-w-[44rem] text-left text-sm">
                            <thead className="bg-muted/40 text-xs text-muted-foreground">
                                <tr>
                                    {headings.map((heading) => (
                                        <th
                                            key={heading}
                                            className="px-3 py-2 font-medium"
                                        >
                                            {heading}
                                        </th>
                                    ))}
                                    <th className="px-3 py-2">
                                        <span className="sr-only">Actions</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {tolls.rows.map((row) => (
                                    <tr
                                        key={row.id}
                                        className="border-t border-border"
                                    >
                                        <td className="px-3 py-2 whitespace-nowrap">
                                            {row.crossed_at}
                                        </td>
                                        <td className="px-3 py-2">
                                            {row.toll_plaza_name}
                                        </td>
                                        <td className="px-3 py-2">
                                            {row.vehicle_class ?? '—'}
                                        </td>
                                        {tolls.can_view_amounts ? (
                                            <>
                                                <td className="px-3 py-2">
                                                    {formatAmount(
                                                        row.estimated_charge,
                                                    )}
                                                </td>
                                                <td className="px-3 py-2">
                                                    {formatAmount(
                                                        row.actual_expense,
                                                    )}
                                                </td>
                                            </>
                                        ) : null}
                                        <td className="px-3 py-2">
                                            <Badge
                                                variant={
                                                    row.status === 'recorded'
                                                        ? 'secondary'
                                                        : 'outline'
                                                }
                                            >
                                                {STATUS_LABELS[row.status]}
                                            </Badge>
                                        </td>
                                        <td className="px-3 py-2 text-right">
                                            {row.status === 'review' &&
                                            tolls.can_fetch ? (
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    disabled={busy}
                                                    onClick={() =>
                                                        submit(
                                                            assign.url({
                                                                trip: tripId,
                                                                transaction:
                                                                    row.id,
                                                            }),
                                                        )
                                                    }
                                                >
                                                    Assign to this trip
                                                </Button>
                                            ) : null}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </TripDetailCard>
    );
}
