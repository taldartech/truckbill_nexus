import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { TripDetailCard } from '@/components/trip-detail';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    TOLL_SELECT_CLASS,
    type TollCategoryOption,
} from '@/components/ulip/fastag-details';
import {
    TollExpenseDialog,
    type LinkableTollExpense,
    type TollPaymentOptions,
} from '@/components/ulip/toll-expense-dialog';
import { formatAmount } from '@/lib/display-format';
import { useUlipFeature } from '@/lib/ulip-availability';
import {
    assign,
    category as confirmCategory,
    fetch as fetchTolls,
    plaza as confirmPlaza,
    plazaSearch,
    rates as refreshRates,
} from '@/routes/branch/trips/tolls';

type TollStatus = 'review' | 'pending' | 'recorded';

type TollRow = {
    id: string;
    crossed_at: string;
    toll_plaza_name: string;
    matched_plaza: string | null;
    is_matched: boolean;
    vehicle_class: string | null;
    estimated_charge: string | null;
    rate_effective_from: string | null;
    rate_unavailable_reason: string | null;
    candidates: Array<{ id: string; label: string }>;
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
    rates_enabled: boolean;
    can_manage_rates: boolean;
    toll_categories: TollCategoryOption[];
    can_record_expenses: boolean;
    expense_category: string | null;
    linkable_expenses: LinkableTollExpense[];
};

type Submit = (
    url: string,
    data?: Record<string, string>,
    onSuccess?: () => void,
) => void;

const STATUS_LABELS: Record<TollStatus, string> = {
    review: 'Needs review',
    pending: 'Pending',
    recorded: 'Recorded',
};

export function TripTollTransactions({
    tripId,
    tolls,
    paymentOptions,
}: {
    tripId: string;
    tolls: TripTollTransactionsPayload | null | undefined;
    paymentOptions: TollPaymentOptions;
}) {
    const available = useUlipFeature('fastag_crossings');
    const ratesAvailable = useUlipFeature('toll_rates');
    const { errors } = usePage<{ errors?: Record<string, string> }>().props;
    const [busy, setBusy] = useState(false);
    const [reviewId, setReviewId] = useState<string | null>(null);
    const [selected, setSelected] = useState<string[]>([]);
    const [recording, setRecording] = useState<string[]>([]);

    if (!available || !tolls) {
        return null;
    }

    const submit: Submit = (url, data = {}, onSuccess) => {
        router.post(url, data, {
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
            onSuccess: () => onSuccess?.(),
        });
    };

    const showRates = ratesAvailable && tolls.rates_enabled;
    const manageRates = showRates && tolls.can_manage_rates;
    const pendingRows = tolls.rows.filter((row) => row.status === 'pending');
    const hasPending = pendingRows.length > 0;
    const unmatchedRow = pendingRows.find((row) => !row.is_matched);
    const canRecord = tolls.can_record_expenses && hasPending;
    const selectedRows = pendingRows.filter((row) => selected.includes(row.id));
    const recordingRows = pendingRows.filter((row) =>
        recording.includes(row.id),
    );
    const reviewRow = tolls.rows.find((row) => row.id === reviewId);
    const error = errors?.toll ?? errors?.toll_category;

    const summary = [
        ['Total Toll Crossings', String(tolls.summary.total_crossings)],
        ...(showRates
            ? [
                  [
                      'Estimated Toll Charges',
                      formatAmount(tolls.summary.estimated_total),
                  ],
              ]
            : []),
        ...(tolls.can_view_amounts
            ? [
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
        ...(showRates ? ['Estimated Charge'] : []),
        ...(tolls.can_view_amounts ? ['Actual Expense'] : []),
        'Status',
    ];

    return (
        <TripDetailCard
            id="trip-toll-transactions"
            title="Toll Transactions"
            actions={
                <div className="flex flex-wrap gap-2">
                    {tolls.can_fetch ? (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={busy}
                            onClick={() => submit(fetchTolls.url(tripId))}
                        >
                            {busy ? 'Please wait…' : 'Fetch Toll Transactions'}
                        </Button>
                    ) : null}
                    {manageRates && hasPending ? (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={busy}
                            onClick={() => submit(refreshRates.url(tripId))}
                        >
                            Refresh Toll Rates
                        </Button>
                    ) : null}
                    {manageRates && unmatchedRow ? (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={busy}
                            onClick={() => setReviewId(unmatchedRow.id)}
                        >
                            Review Unmatched Toll Plaza
                        </Button>
                    ) : null}
                    {canRecord ? (
                        <Button
                            type="button"
                            size="sm"
                            disabled={busy}
                            onClick={() =>
                                setRecording(
                                    (selectedRows.length > 0
                                        ? selectedRows
                                        : pendingRows
                                    ).map((row) => row.id),
                                )
                            }
                        >
                            Record Toll Expense
                            {selectedRows.length > 0
                                ? ` (${selectedRows.length})`
                                : ''}
                        </Button>
                    ) : null}
                </div>
            }
        >
            <div className="space-y-3 p-4">
                <InputError message={error} />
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
                {manageRates && hasPending ? (
                    <div className="grid gap-1 sm:max-w-xs">
                        <Label htmlFor="trip_toll_category">
                            Toll category for pending crossings
                        </Label>
                        <select
                            id="trip_toll_category"
                            className={TOLL_SELECT_CLASS}
                            value=""
                            disabled={busy}
                            onChange={(event) =>
                                submit(confirmCategory.url(tripId), {
                                    toll_category: event.target.value,
                                })
                            }
                        >
                            <option value="" disabled>
                                Select toll category
                            </option>
                            {tolls.toll_categories.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </select>
                    </div>
                ) : null}
                {tolls.rows.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No toll crossings recorded for this trip yet.
                    </p>
                ) : (
                    <div className="overflow-x-auto rounded-md border border-border">
                        <table className="w-full min-w-[48rem] text-left text-sm">
                            <thead className="bg-muted/40 text-xs text-muted-foreground">
                                <tr>
                                    {canRecord ? (
                                        <th className="px-3 py-2">
                                            <input
                                                type="checkbox"
                                                aria-label="Select all pending crossings"
                                                checked={
                                                    selectedRows.length ===
                                                    pendingRows.length
                                                }
                                                onChange={(event) =>
                                                    setSelected(
                                                        event.target.checked
                                                            ? pendingRows.map(
                                                                  (row) =>
                                                                      row.id,
                                                              )
                                                            : [],
                                                    )
                                                }
                                            />
                                        </th>
                                    ) : null}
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
                                        className="border-t border-border align-top"
                                    >
                                        {canRecord ? (
                                            <td className="px-3 py-2">
                                                {row.status === 'pending' ? (
                                                    <input
                                                        type="checkbox"
                                                        aria-label={`Select ${row.toll_plaza_name} ${row.crossed_at}`}
                                                        checked={selected.includes(
                                                            row.id,
                                                        )}
                                                        onChange={(event) =>
                                                            setSelected(
                                                                (current) =>
                                                                    event.target
                                                                        .checked
                                                                        ? [
                                                                              ...current,
                                                                              row.id,
                                                                          ]
                                                                        : current.filter(
                                                                              (
                                                                                  id,
                                                                              ) =>
                                                                                  id !==
                                                                                  row.id,
                                                                          ),
                                                            )
                                                        }
                                                    />
                                                ) : null}
                                            </td>
                                        ) : null}
                                        <td className="px-3 py-2 whitespace-nowrap">
                                            {row.crossed_at}
                                        </td>
                                        <td className="min-w-40 px-3 py-2">
                                            {row.toll_plaza_name}
                                            {showRates && row.matched_plaza ? (
                                                <p className="text-xs text-muted-foreground">
                                                    {row.matched_plaza}
                                                </p>
                                            ) : null}
                                        </td>
                                        <td className="px-3 py-2">
                                            {row.vehicle_class ?? '—'}
                                        </td>
                                        {showRates ? (
                                            <td className="px-3 py-2">
                                                {formatAmount(
                                                    row.estimated_charge,
                                                )}
                                                {row.rate_unavailable_reason ? (
                                                    <p className="text-xs text-amber-700">
                                                        {
                                                            row.rate_unavailable_reason
                                                        }
                                                    </p>
                                                ) : row.estimated_charge &&
                                                  row.rate_effective_from ? (
                                                    <p className="text-xs text-muted-foreground">
                                                        Tariff from{' '}
                                                        {
                                                            row.rate_effective_from
                                                        }
                                                    </p>
                                                ) : null}
                                            </td>
                                        ) : null}
                                        {tolls.can_view_amounts ? (
                                            <td className="px-3 py-2">
                                                {formatAmount(
                                                    row.actual_expense,
                                                )}
                                            </td>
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
                                        <td className="px-3 py-2">
                                            <div className="flex flex-col items-end gap-1">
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
                                                {manageRates &&
                                                row.status === 'pending' ? (
                                                    <Button
                                                        type="button"
                                                        variant={
                                                            row.is_matched
                                                                ? 'ghost'
                                                                : 'outline'
                                                        }
                                                        size="sm"
                                                        disabled={busy}
                                                        onClick={() =>
                                                            setReviewId(row.id)
                                                        }
                                                    >
                                                        {row.is_matched
                                                            ? 'Change plaza'
                                                            : 'Review plaza'}
                                                    </Button>
                                                ) : null}
                                                {canRecord &&
                                                row.status === 'pending' ? (
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        disabled={busy}
                                                        onClick={() =>
                                                            setRecording([
                                                                row.id,
                                                            ])
                                                        }
                                                    >
                                                        Record expense
                                                    </Button>
                                                ) : null}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                {showRates && tolls.rows.length > 0 ? (
                    <p className="text-xs text-muted-foreground">
                        Estimated charges use the published single journey
                        tariff and do not confirm actual FASTag deductions.
                    </p>
                ) : null}
            </div>
            {canRecord && recordingRows.length > 0 ? (
                <TollExpenseDialog
                    tripId={tripId}
                    crossings={recordingRows.map((row) => ({
                        ...row,
                        estimated_charge: showRates
                            ? row.estimated_charge
                            : null,
                    }))}
                    category={tolls.expense_category}
                    linkable={tolls.linkable_expenses}
                    options={paymentOptions}
                    onClose={() => setRecording([])}
                />
            ) : null}
            {manageRates && reviewRow ? (
                <PlazaReviewDialog
                    key={reviewRow.id}
                    tripId={tripId}
                    row={reviewRow}
                    busy={busy}
                    error={error ?? errors?.term}
                    submit={submit}
                    onClose={() => setReviewId(null)}
                />
            ) : null}
        </TripDetailCard>
    );
}

function PlazaReviewDialog({
    tripId,
    row,
    busy,
    error,
    submit,
    onClose,
}: {
    tripId: string;
    row: TollRow;
    busy: boolean;
    error: string | undefined;
    submit: Submit;
    onClose: () => void;
}) {
    const [field, setField] = useState('toll_name');
    const [term, setTerm] = useState('');
    const target = { trip: tripId, transaction: row.id };

    return (
        <Dialog open onOpenChange={(open) => (open ? null : onClose())}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Review Toll Plaza</DialogTitle>
                    <DialogDescription>
                        Confirm the toll plaza for {row.toll_plaza_name}. This
                        mapping is reused for future crossings.
                    </DialogDescription>
                </DialogHeader>
                <form
                    className="flex flex-col gap-2 sm:flex-row"
                    onSubmit={(event) => {
                        event.preventDefault();
                        submit(plazaSearch.url(target), { field, term });
                    }}
                >
                    <select
                        aria-label="Search by"
                        className={`${TOLL_SELECT_CLASS} sm:w-36`}
                        value={field}
                        onChange={(event) => setField(event.target.value)}
                    >
                        <option value="toll_name">Toll name</option>
                        <option value="toll_code">Toll code</option>
                        <option value="state_name">State</option>
                    </select>
                    <Input
                        aria-label="Search term"
                        value={term}
                        required
                        maxLength={200}
                        onChange={(event) => setTerm(event.target.value)}
                    />
                    <Button type="submit" variant="outline" disabled={busy}>
                        Search
                    </Button>
                </form>
                <InputError message={error} />
                {row.candidates.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No matching plazas yet. Search by name, code or state.
                    </p>
                ) : (
                    <ul className="max-h-72 divide-y divide-border overflow-y-auto rounded-md border border-border">
                        {row.candidates.map((candidate) => (
                            <li
                                key={candidate.id}
                                className="flex items-center justify-between gap-2 px-3 py-2 text-sm"
                            >
                                <span>{candidate.label}</span>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    disabled={busy}
                                    onClick={() =>
                                        submit(
                                            confirmPlaza.url(target),
                                            { toll_plaza_id: candidate.id },
                                            onClose,
                                        )
                                    }
                                >
                                    Confirm
                                </Button>
                            </li>
                        ))}
                    </ul>
                )}
            </DialogContent>
        </Dialog>
    );
}
