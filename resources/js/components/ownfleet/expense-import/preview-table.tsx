import { Pencil } from 'lucide-react';
import { memo, useMemo, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount, formatQuantity, formatRate } from '@/lib/display-format';
import { cn } from '@/lib/utils';
import { NativeSelect } from './native-select';
import {
    isEditable,
    isSelectable,
    STATUS_LABEL,
    type ImportKind,
    type ImportRow,
    type RowStatus,
} from './types';

const PAGE_SIZE = 50;
const SEARCH_AFTER = 10;

const STATUS_TONE: Record<RowStatus, string> = {
    valid: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
    imported: 'bg-sky-50 text-sky-700 ring-sky-200',
    invalid: 'bg-red-50 text-red-700 ring-red-200',
    failed: 'bg-red-50 text-red-700 ring-red-200',
    unmatched: 'bg-amber-50 text-amber-800 ring-amber-200',
    potential_duplicate: 'bg-amber-50 text-amber-800 ring-amber-200',
    duplicate: 'bg-slate-100 text-slate-600 ring-slate-200',
};

const FILTERS: RowStatus[] = [
    'valid',
    'invalid',
    'unmatched',
    'duplicate',
    'potential_duplicate',
    'failed',
    'imported',
];

type Props = {
    kind: ImportKind;
    rows: ImportRow[];
    selected: ReadonlySet<string>;
    editable: boolean;
    onSelect: (ids: string[], checked: boolean) => void;
    onEdit: (row: ImportRow) => void;
    onAssignTrip: (row: ImportRow, tripId: string) => void;
};

export function PreviewTable({
    kind,
    rows,
    selected,
    editable,
    onSelect,
    onEdit,
    onAssignTrip,
}: Props) {
    const [filter, setFilter] = useState<RowStatus | 'all'>('all');
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);

    const counts = useMemo(() => {
        const next = new Map<RowStatus, number>();
        for (const row of rows) {
            next.set(row.status, (next.get(row.status) ?? 0) + 1);
        }
        return next;
    }, [rows]);

    const activeFilter =
        filter !== 'all' && !counts.has(filter) ? 'all' : filter;

    const filtered = useMemo(() => {
        const term = search.trim().toLowerCase();
        return rows.filter(
            (row) =>
                (activeFilter === 'all' || row.status === activeFilter) &&
                (term === '' ||
                    [
                        row.vehicle_number,
                        row.reference,
                        row.location,
                        row.vendor_name ?? '',
                        row.trip_label ?? '',
                    ].some((value) => value.toLowerCase().includes(term))),
        );
    }, [rows, activeFilter, search]);

    const pages = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
    const current = Math.min(page, pages);
    const visible = filtered.slice(
        (current - 1) * PAGE_SIZE,
        current * PAGE_SIZE,
    );
    const ready = filtered
        .filter((row) => row.status === 'valid')
        .map((row) => row.id);
    const allReady = ready.length > 0 && ready.every((id) => selected.has(id));

    return (
        <div className="flex flex-col gap-3">
            <div className="flex flex-wrap items-center gap-2">
                <div
                    role="group"
                    aria-label="Filter by status"
                    className="flex flex-wrap gap-1.5"
                >
                    {(['all', ...FILTERS] as const)
                        .filter(
                            (status) => status === 'all' || counts.has(status),
                        )
                        .map((status) => (
                            <button
                                key={status}
                                type="button"
                                aria-pressed={activeFilter === status}
                                onClick={() => {
                                    setFilter(status);
                                    setPage(1);
                                }}
                                className={cn(
                                    'rounded-full border px-3 py-1 text-xs font-medium whitespace-nowrap transition-colors',
                                    activeFilter === status
                                        ? 'border-primary bg-primary text-primary-foreground'
                                        : 'bg-background hover:bg-muted',
                                )}
                            >
                                {status === 'all'
                                    ? `All ${rows.length}`
                                    : `${STATUS_LABEL[status]} ${counts.get(status)}`}
                            </button>
                        ))}
                </div>
                {rows.length > SEARCH_AFTER ? (
                    <Input
                        type="search"
                        aria-label="Search rows"
                        placeholder="Search vehicle, trip or ID"
                        className="h-8 w-full sm:ml-auto sm:w-60"
                        value={search}
                        onChange={(event) => {
                            setSearch(event.target.value);
                            setPage(1);
                        }}
                    />
                ) : null}
            </div>

            <div className="overflow-x-auto rounded-lg border">
                <table className="w-full min-w-[800px] text-left text-sm">
                    <thead className="border-b bg-muted/50 text-xs text-muted-foreground">
                        <tr className="whitespace-nowrap">
                            <th className="w-10 p-2">
                                <Checkbox
                                    aria-label="Select all ready rows"
                                    checked={allReady}
                                    disabled={!editable || ready.length === 0}
                                    onCheckedChange={(checked) =>
                                        onSelect(ready, checked === true)
                                    }
                                />
                            </th>
                            <th className="p-2">Date & Time</th>
                            <th className="p-2">Vehicle</th>
                            <th className="p-2">Trip</th>
                            <th className="p-2">
                                {kind === 'fuel'
                                    ? 'Fuel Station'
                                    : 'Toll Plaza'}
                            </th>
                            <th className="p-2 text-right">Amount</th>
                            <th className="p-2">Status</th>
                            <th className="w-10 p-2">
                                <span className="sr-only">Actions</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {visible.map((row) => (
                            <PreviewRow
                                key={row.id}
                                kind={kind}
                                row={row}
                                checked={selected.has(row.id)}
                                editable={editable}
                                onSelect={onSelect}
                                onEdit={onEdit}
                                onAssignTrip={onAssignTrip}
                            />
                        ))}
                        {visible.length === 0 ? (
                            <tr>
                                <td
                                    colSpan={8}
                                    className="p-8 text-center text-muted-foreground"
                                >
                                    No rows match this filter.
                                </td>
                            </tr>
                        ) : null}
                    </tbody>
                </table>
            </div>

            {pages > 1 ? (
                <div className="flex items-center justify-end gap-2 text-sm">
                    <span className="text-muted-foreground">
                        Page {current} of {pages}
                    </span>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        disabled={current === 1}
                        onClick={() => setPage(current - 1)}
                    >
                        Previous
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        disabled={current === pages}
                        onClick={() => setPage(current + 1)}
                    >
                        Next
                    </Button>
                </div>
            ) : null}
        </div>
    );
}

type RowProps = Omit<Props, 'rows' | 'selected'> & {
    row: ImportRow;
    checked: boolean;
};

const PreviewRow = memo(function PreviewRow({
    kind,
    row,
    checked,
    editable,
    onSelect,
    onEdit,
    onAssignTrip,
}: RowProps) {
    const time = row.transacted_at?.slice(11, 16) ?? '';
    const fuel =
        kind === 'fuel' && row.litres && row.rate
            ? `${formatQuantity(row.litres)} L × ${formatRate(row.rate)}`
            : '';
    const badge =
        row.status === 'imported' || row.status === 'valid'
            ? row.later_change
            : null;
    const needsTrip =
        editable && row.status === 'unmatched' && row.trip_options.length > 0;

    return (
        <tr
            className={cn(
                'border-b align-top last:border-0',
                row.status === 'imported' &&
                    !isSelectable(row) &&
                    'bg-muted/30 text-muted-foreground',
            )}
        >
            <td className="p-2">
                <Checkbox
                    aria-label={`Select row ${row.row_number}`}
                    checked={checked}
                    disabled={!editable || !isSelectable(row)}
                    onCheckedChange={(next) =>
                        onSelect([row.id], next === true)
                    }
                />
            </td>
            <td className="p-2 whitespace-nowrap">
                {row.transacted_at
                    ? formatDisplayDate(row.transacted_at.slice(0, 10))
                    : (row.source.transaction_date ?? '—')}
                {time ? (
                    <span className="ml-1.5 text-xs text-muted-foreground">
                        {time}
                    </span>
                ) : null}
            </td>
            <td className="p-2 whitespace-nowrap">
                {row.vehicle_number || '—'}
            </td>
            <td className="max-w-64 p-2">
                {needsTrip ? (
                    <NativeSelect
                        aria-label={`Trip for row ${row.row_number}`}
                        className="h-8"
                        value=""
                        onChange={(event) =>
                            onAssignTrip(row, event.target.value)
                        }
                    >
                        <option value="" disabled>
                            Choose trip
                        </option>
                        {row.trip_options.map((trip) => (
                            <option key={trip.id} value={trip.id}>
                                {trip.label}
                            </option>
                        ))}
                    </NativeSelect>
                ) : (
                    <span className="line-clamp-1" title={row.trip_label ?? ''}>
                        {row.trip_label ?? '—'}
                    </span>
                )}
            </td>
            <td className="max-w-52 p-2">
                <span className="line-clamp-1" title={row.location}>
                    {row.location || '—'}
                </span>
                {row.vendor_name &&
                row.vendor_name.trim().toLowerCase() !==
                    row.location.toLowerCase() ? (
                    <span
                        className="block truncate text-xs text-muted-foreground"
                        title={row.vendor_name}
                    >
                        Vendor: {row.vendor_name}
                    </span>
                ) : null}
                {row.reference ? (
                    <span
                        className="block truncate text-xs text-muted-foreground"
                        title={`Transaction ID ${row.reference}`}
                    >
                        Txn {row.reference}
                    </span>
                ) : null}
            </td>
            <td className="p-2 text-right whitespace-nowrap tabular-nums">
                {formatAmount(row.amount)}
                {fuel ? (
                    <span className="block text-xs text-muted-foreground">
                        {fuel}
                    </span>
                ) : null}
                {row.vendor_due ? (
                    <span className="mt-0.5 block">
                        <span className="inline-flex rounded-md bg-violet-50 px-1.5 py-0.5 text-xs font-medium text-violet-700 ring-1 ring-violet-200 ring-inset">
                            Vendor due
                        </span>
                    </span>
                ) : null}
            </td>
            <td className="max-w-72 p-2">
                <span
                    className={cn(
                        'inline-flex rounded-md px-2 py-0.5 text-xs font-medium whitespace-nowrap ring-1 ring-inset',
                        badge
                            ? STATUS_TONE[
                                  badge === 'deleted' ? 'invalid' : 'unmatched'
                              ]
                            : STATUS_TONE[row.status],
                    )}
                >
                    {badge
                        ? badge === 'deleted'
                            ? 'Deleted'
                            : 'Edited'
                        : STATUS_LABEL[row.status]}
                </span>
                {row.later_change ? (
                    <p className="mt-1 text-xs text-muted-foreground">
                        {row.later_change === 'deleted'
                            ? editable && isSelectable(row)
                                ? 'Removed from the trip after import. Select to import again.'
                                : 'Removed from the trip after import.'
                            : 'Changed on the trip after import.'}
                    </p>
                ) : null}
                {row.errors.map((error, index) => (
                    <p
                        key={error}
                        className={cn(
                            'mt-1 text-xs',
                            row.status === 'invalid' || row.status === 'failed'
                                ? 'text-destructive'
                                : 'text-muted-foreground',
                        )}
                    >
                        {index === 0
                            ? `Row ${row.row_number}: ${error}`
                            : error}
                    </p>
                ))}
            </td>
            <td className="p-2">
                {editable && isEditable(row) ? (
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        className="size-7"
                        aria-label={`Edit row ${row.row_number}`}
                        onClick={() => onEdit(row)}
                    >
                        <Pencil className="size-3.5" />
                    </Button>
                ) : null}
            </td>
        </tr>
    );
});
