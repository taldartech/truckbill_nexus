import { Head, router, usePage } from '@inertiajs/react';
import { ArrowLeft, Download, Fuel, RadioTower, Upload } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';
import AlertError from '@/components/alert-error';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    ColumnMapping,
    type MappingInput,
} from '@/components/ownfleet/expense-import/column-mapping';
import {
    ComboboxField,
    Field,
} from '@/components/ownfleet/expense-import/field';
import { NativeSelect } from '@/components/ownfleet/expense-import/native-select';
import { PreviewTable } from '@/components/ownfleet/expense-import/preview-table';
import { RowEditDialog } from '@/components/ownfleet/expense-import/row-edit-dialog';
import {
    changedTotal,
    errorMessages,
    importRequest,
    isSelectable,
    type ImportBatch,
    type ImportKind,
    type ImportPreview,
    type ImportRow,
    type KindOption,
    type Option,
    type RowChanges,
} from '@/components/ownfleet/expense-import/types';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';
import type { WorkspaceShare } from '@/types/workspace';

type HistoryItem = {
    id: string;
    kind: ImportKind;
    status: ImportBatch['status'];
    filename: string;
    total_records: number;
    imported_records: number;
    imported_amount: string | null;
    current_amount: string | null;
    created_at: string | null;
};

type Props = {
    branch: { id: string; name: string };
    kinds: KindOption[];
    can_import: boolean;
    history: HistoryItem[];
    vehicles: Option[];
    accounts: Option[];
    vendors: Option[];
    base_url: string;
    today: string;
};

const ACCEPT = '.xlsx,.xls,.csv,.txt';

export default function BulkExpenseUpload({
    branch,
    kinds,
    can_import,
    history,
    vehicles,
    accounts,
    vendors,
    base_url,
    today,
}: Props) {
    const contextVersion = usePage<{ workspace?: WorkspaceShare }>().props
        .workspace?.context_version;
    const [preview, setPreview] = useState<ImportPreview | null>(null);
    const [selected, setSelected] = useState<ReadonlySet<string>>(new Set());
    const [accountId, setAccountId] = useState('');
    const [busy, setBusy] = useState(false);
    const [uploading, setUploading] = useState<ImportKind | null>(null);
    const [errors, setErrors] = useState<string[]>([]);
    const [mappingOpen, setMappingOpen] = useState(false);
    const [editing, setEditing] = useState<ImportRow | null>(null);
    const [editErrors, setEditErrors] = useState<string[]>([]);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [confirmError, setConfirmError] = useState<string | null>(null);

    const batch = preview?.batch ?? null;
    const rows = useMemo(() => preview?.rows ?? [], [preview]);
    const processing = batch?.status === 'processing';
    const batchUrl = batch ? `${base_url}/${batch.id}` : '';
    const kindLabel = (kind: ImportKind) =>
        kinds.find((option) => option.value === kind)?.label ?? kind;

    const request = useCallback(
        (
            url: string,
            method?: 'GET' | 'POST' | 'PATCH',
            body?: FormData | Record<string, unknown>,
        ) => importRequest(url, contextVersion, method, body),
        [contextVersion],
    );

    const show = useCallback((next: ImportPreview) => {
        setPreview(next);
        setSelected(
            new Set(
                next.rows
                    .filter(
                        (row) => row.status === 'valid' && !row.later_change,
                    )
                    .map((row) => row.id),
            ),
        );
        setAccountId(next.batch.paid_from_bank_cash_account_id ?? '');
        setMappingOpen(next.batch.status === 'uploaded');
    }, []);

    const run = async (action: () => Promise<void>) => {
        setBusy(true);
        setErrors([]);
        try {
            await action();
        } catch (error) {
            setErrors(errorMessages(error));
        } finally {
            setBusy(false);
        }
    };

    const upload = (kind: ImportKind, file: File | undefined) => {
        if (!file || busy) {
            return;
        }
        const body = new FormData();
        body.append('kind', kind);
        body.append('file', file);
        setUploading(kind);
        void run(async () => {
            show(await request(base_url, 'POST', body));
            router.reload({ only: ['history'] });
        }).finally(() => setUploading(null));
    };

    const open = (id: string) =>
        void run(async () => show(await request(`${base_url}/${id}`)));

    const applyMapping = (input: MappingInput) => {
        if (batch && batch.status !== 'uploaded' && sameMapping(batch, input)) {
            setErrors([]);
            setMappingOpen(false);
            return;
        }
        void run(async () => {
            show(await request(`${batchUrl}/preview`, 'POST', input));
            router.reload({ only: ['history'] });
        });
    };

    const goBack = () => {
        setErrors([]);
        if (
            batch &&
            can_import &&
            !mappingOpen &&
            !processing &&
            batch.summary.imported === 0 &&
            !rows.some((row) => row.later_change) &&
            batch.headers.length > 0
        ) {
            setMappingOpen(true);
            return;
        }
        setPreview(null);
    };

    const merge = (next: ImportPreview) => {
        const previous = new Map(rows.map((row) => [row.id, row.status]));
        setSelected((current) => {
            const kept = new Set<string>();
            for (const row of next.rows) {
                const wasSelected = current.has(row.id) && isSelectable(row);
                const becameReady =
                    row.status === 'valid' && previous.get(row.id) !== 'valid';
                if (wasSelected || becameReady) {
                    kept.add(row.id);
                }
            }
            return kept;
        });
        setPreview(next);
    };

    const saveRow = async (row: ImportRow, changes: RowChanges) => {
        setBusy(true);
        setEditErrors([]);
        try {
            const next = await request(
                `${batchUrl}/rows/${row.id}`,
                'PATCH',
                changes,
            );
            merge(next);
            const updated = next.rows.find((item) => item.id === row.id);
            if (updated?.status === 'valid') {
                toast.success(`Row ${row.row_number} is ready to import.`);
            }
            setEditing(null);
        } catch (error) {
            setEditErrors(errorMessages(error));
        } finally {
            setBusy(false);
        }
    };

    const assignTrip = (row: ImportRow, tripId: string) =>
        void run(async () =>
            merge(
                await request(`${batchUrl}/rows/${row.id}`, 'PATCH', {
                    trip_id: tripId,
                }),
            ),
        );

    const setDefaultVendor = (vendorId: string) => {
        if (vendorId === (batch?.vendor_party_id ?? '')) {
            return;
        }
        void run(async () =>
            merge(
                await request(batchUrl, 'PATCH', {
                    vendor_party_id: vendorId || null,
                }),
            ),
        );
    };

    const select = useCallback((ids: string[], checked: boolean) => {
        setSelected((current) => {
            const next = new Set(current);
            for (const id of ids) {
                if (checked) {
                    next.add(id);
                } else {
                    next.delete(id);
                }
            }
            return next;
        });
    }, []);

    const edit = useCallback((row: ImportRow) => {
        setEditErrors([]);
        setEditing(row);
    }, []);

    const selectedRows = useMemo(
        () => rows.filter((row) => selected.has(row.id) && isSelectable(row)),
        [rows, selected],
    );
    const selectedTotal = selectedRows.reduce(
        (sum, row) => sum + Math.round(Number(row.amount ?? 0) * 100),
        0,
    );
    const amountsVisible = batch?.summary.total_amount !== null;
    const currentTotal = batch
        ? changedTotal(
              batch.summary.imported_amount,
              batch.summary.current_amount,
          )
        : null;
    const vendorDueCount = selectedRows.filter((row) => row.vendor_due).length;
    const possibleDuplicates = selectedRows.filter(
        (row) => row.status === 'potential_duplicate',
    ).length;

    const commit = async () => {
        setBusy(true);
        setConfirmError(null);
        try {
            const next = await request(`${batchUrl}/commit`, 'POST', {
                row_ids: selectedRows.map((row) => row.id),
                paid_from_bank_cash_account_id: accountId || null,
            });
            show(next);
            setConfirmOpen(false);
            if (next.batch.status !== 'processing') {
                announce(next, rows);
            }
            router.reload({ only: ['history'] });
        } catch (error) {
            setConfirmError(errorMessages(error).join(' '));
        } finally {
            setBusy(false);
        }
    };

    useEffect(() => {
        if (!processing || !batch) {
            return;
        }

        const timer = window.setInterval(() => {
            request(`${base_url}/${batch.id}`)
                .then((next) => {
                    if (next.batch.status !== 'processing') {
                        show(next);
                        announce(next, rows);
                        router.reload({ only: ['history'] });
                    }
                })
                .catch(() => undefined);
        }, 3000);
        return () => window.clearInterval(timer);
    }, [processing, batch, rows, base_url, request, show]);

    const editable = can_import && !busy && !processing;

    return (
        <>
            <Head title={`Bulk Expense Upload · ${branch.name}`} />
            <AppIndexPage>
                <AppIndexListCard
                    title="Bulk Expense Upload"
                    titleAs="h1"
                    toolbar={
                        batch ? (
                            <Button
                                type="button"
                                size="sm"
                                disabled={busy}
                                onClick={goBack}
                                className="border border-white/70 bg-white/15 text-white hover:bg-white/25 hover:text-white"
                            >
                                <ArrowLeft className="size-4" />
                                Back
                            </Button>
                        ) : null
                    }
                >
                    <div className="flex flex-col gap-3 p-3 sm:p-4">
                        {errors.length > 0 ? (
                            <AlertError errors={errors} />
                        ) : null}

                        {!batch ? (
                            <>
                                <div className="flex flex-col gap-2">
                                    <p className="text-xs text-muted-foreground">
                                        Excel or CSV
                                    </p>
                                    <div className="grid gap-3 md:grid-cols-2">
                                        {kinds.map((kind) => (
                                            <UploadOption
                                                key={kind.value}
                                                kind={kind}
                                                disabled={!can_import || busy}
                                                loading={
                                                    uploading === kind.value
                                                }
                                                onFile={(file) =>
                                                    upload(kind.value, file)
                                                }
                                            />
                                        ))}
                                    </div>
                                </div>
                                {!can_import ? (
                                    <p className="text-sm text-muted-foreground">
                                        You can view past uploads but do not
                                        have permission to import expenses.
                                    </p>
                                ) : null}
                                <History
                                    items={history}
                                    kindLabel={kindLabel}
                                    busy={busy}
                                    onOpen={open}
                                />
                            </>
                        ) : (
                            <>
                                <div className="flex items-center gap-2">
                                    <div className="min-w-0 flex-1">
                                        <h2 className="truncate text-sm font-semibold">
                                            {kindLabel(batch.kind)} ·{' '}
                                            {batch.filename}
                                        </h2>
                                        {batch.status === 'uploaded' ? null : (
                                            <p className="text-xs text-muted-foreground">
                                                {`${batch.summary.total} transaction${batch.summary.total === 1 ? '' : 's'}`}
                                                {batch.summary.skipped > 0
                                                    ? ` · ${batch.summary.skipped} non-expense row${batch.summary.skipped === 1 ? '' : 's'} ignored`
                                                    : ''}
                                                {batch.summary.other_dates > 0
                                                    ? ` · ${batch.summary.other_dates} row${batch.summary.other_dates === 1 ? '' : 's'} on other dates`
                                                    : ''}
                                                {batch.summary.imported > 0
                                                    ? ` · ${batch.summary.imported} imported${amountsVisible ? ` (${formatAmount(batch.summary.imported_amount)})` : ''}`
                                                    : ''}
                                                {currentTotal !== null
                                                    ? ` · now ${formatAmount(currentTotal)} on trips`
                                                    : ''}
                                            </p>
                                        )}
                                    </div>
                                </div>

                                {processing ? (
                                    <p
                                        role="status"
                                        className="flex items-center gap-2 rounded-md border bg-muted/40 px-3 py-2 text-sm"
                                    >
                                        <Spinner />
                                        Importing expenses. This page updates
                                        when it finishes.
                                    </p>
                                ) : null}

                                {mappingOpen && can_import ? (
                                    <ColumnMapping
                                        key={`${batch.id}-${batch.header_row}`}
                                        batch={batch}
                                        vehicles={vehicles}
                                        today={today}
                                        busy={busy}
                                        onApply={applyMapping}
                                    />
                                ) : null}

                                {!mappingOpen && rows.length > 0 ? (
                                    <>
                                        {can_import ? (
                                            <div className="flex flex-wrap items-end gap-3 rounded-lg border bg-muted/30 px-3 py-2">
                                                <Field
                                                    id="paid-from"
                                                    label="Paid from"
                                                    className="w-full sm:w-56"
                                                >
                                                    <NativeSelect
                                                        id="paid-from"
                                                        value={accountId}
                                                        disabled={!editable}
                                                        onChange={(event) =>
                                                            setAccountId(
                                                                event.target
                                                                    .value,
                                                            )
                                                        }
                                                    >
                                                        <option value="">
                                                            Default cash
                                                        </option>
                                                        {accounts.map(
                                                            (account) => (
                                                                <option
                                                                    key={
                                                                        account.id
                                                                    }
                                                                    value={
                                                                        account.id
                                                                    }
                                                                >
                                                                    {
                                                                        account.label
                                                                    }
                                                                </option>
                                                            ),
                                                        )}
                                                    </NativeSelect>
                                                </Field>
                                                {batch.kind === 'fuel' ? (
                                                    <ComboboxField
                                                        className="w-full sm:w-64"
                                                        id="default-vendor"
                                                        name="default_vendor"
                                                        label="Default fuel pump"
                                                        options={vendors}
                                                        value={
                                                            batch.vendor_party_id ??
                                                            ''
                                                        }
                                                        disabled={!editable}
                                                        placeholder="None"
                                                        onValueChange={
                                                            setDefaultVendor
                                                        }
                                                    />
                                                ) : null}
                                                <div className="ml-auto flex flex-wrap items-center gap-3">
                                                    <p className="text-sm whitespace-nowrap">
                                                        <span className="font-semibold">
                                                            {
                                                                selectedRows.length
                                                            }
                                                        </span>{' '}
                                                        selected
                                                        {amountsVisible ? (
                                                            <span className="ml-2 font-semibold tabular-nums">
                                                                {formatAmount(
                                                                    selectedTotal /
                                                                        100,
                                                                )}
                                                            </span>
                                                        ) : null}
                                                    </p>
                                                    <Button
                                                        type="button"
                                                        disabled={
                                                            !editable ||
                                                            selectedRows.length ===
                                                                0
                                                        }
                                                        onClick={() => {
                                                            setConfirmError(
                                                                null,
                                                            );
                                                            setConfirmOpen(
                                                                true,
                                                            );
                                                        }}
                                                    >
                                                        Import expenses
                                                    </Button>
                                                </div>
                                            </div>
                                        ) : null}
                                        <PreviewTable
                                            key={batch.id}
                                            kind={batch.kind}
                                            rows={rows}
                                            selected={selected}
                                            editable={editable}
                                            onSelect={select}
                                            onEdit={edit}
                                            onAssignTrip={assignTrip}
                                        />
                                    </>
                                ) : null}

                                {!mappingOpen && rows.length === 0 ? (
                                    <p className="rounded-lg border p-6 text-center text-sm text-muted-foreground">
                                        No expense transactions were found in
                                        this file.
                                    </p>
                                ) : null}
                            </>
                        )}
                    </div>
                </AppIndexListCard>
            </AppIndexPage>

            {editing && batch ? (
                <RowEditDialog
                    key={editing.id}
                    row={editing}
                    kind={batch.kind}
                    vehicles={vehicles}
                    vendors={vendors}
                    busy={busy}
                    errors={editErrors}
                    onSave={(changes) => void saveRow(editing, changes)}
                    onClose={() => setEditing(null)}
                />
            ) : null}

            {confirmOpen && batch ? (
                <ConfirmationDialog
                    open
                    tone="create"
                    title={`Import ${selectedRows.length} ${kindLabel(batch.kind)} expense${selectedRows.length === 1 ? '' : 's'}?`}
                    description={`${amountsVisible ? `${formatAmount(selectedTotal / 100)} will be recorded` : 'These expenses will be recorded'} on the matched trips and posted to accounts.${vendorDueCount > 0 ? ` ${vendorDueCount} will be recorded as vendor due.` : ''}${possibleDuplicates > 0 ? ` This includes ${possibleDuplicates} possible duplicate${possibleDuplicates === 1 ? '' : 's'} you selected.` : ''}`}
                    confirmLabel="Import now"
                    processing={busy}
                    error={confirmError}
                    onConfirm={() => void commit()}
                    onOpenChange={setConfirmOpen}
                />
            ) : null}
        </>
    );
}

function sameMapping(batch: ImportBatch, input: MappingInput): boolean {
    const next = input.column_map;
    if (
        next === null ||
        input.header_row !== batch.header_row ||
        input.date_format !== batch.date_format ||
        input.vehicle_id !== batch.vehicle_id ||
        input.statement_date !== batch.statement_date ||
        input.statement_date_to !== batch.statement_date_to
    ) {
        return false;
    }

    return batch.fields.every(
        (field) => next[field.key] === batch.column_map[field.key],
    );
}

function isLiveImport(row: ImportRow): boolean {
    return row.status === 'imported' && row.later_change !== 'deleted';
}

function announce(next: ImportPreview, before: ImportRow[]) {
    const { batch } = next;
    const previous = new Set(before.filter(isLiveImport).map((row) => row.id));
    const imported = next.rows.filter(
        (row) => isLiveImport(row) && !previous.has(row.id),
    ).length;
    if (batch.status === 'failed') {
        toast.error('The import stopped. Review the rows and try again.');
    } else if (batch.summary.failed > 0) {
        toast.warning(
            `${imported} imported, ${batch.summary.failed} failed. Check the failed rows.`,
        );
    } else {
        toast.success(
            `${imported} expense${imported === 1 ? '' : 's'} imported.`,
        );
    }
}

function UploadOption({
    kind,
    disabled,
    loading,
    onFile,
}: {
    kind: KindOption;
    disabled: boolean;
    loading: boolean;
    onFile: (file: File | undefined) => void;
}) {
    const input = useRef<HTMLInputElement>(null);
    const Icon = kind.value === 'fuel' ? Fuel : RadioTower;

    return (
        <section
            aria-label={`${kind.label} upload`}
            className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border px-3 py-2.5"
        >
            <div className="flex items-center gap-2">
                <Icon className="size-4 text-primary" aria-hidden />
                <h2 className="text-sm font-semibold">{kind.label}</h2>
            </div>
            <div className="flex items-center gap-1">
                <Button
                    type="button"
                    size="sm"
                    disabled={disabled}
                    aria-label={
                        loading
                            ? `Reading ${kind.label} file`
                            : `Upload file for ${kind.label}`
                    }
                    onClick={() => input.current?.click()}
                >
                    {loading ? <Spinner /> : <Upload className="size-4" />}
                    {loading ? 'Reading file…' : 'Upload file'}
                </Button>
                <Button asChild variant="ghost" size="sm">
                    <a
                        href={kind.template}
                        aria-label={`Template for ${kind.label}`}
                    >
                        <Download className="size-4" />
                        Template
                    </a>
                </Button>
                <input
                    ref={input}
                    type="file"
                    accept={ACCEPT}
                    hidden
                    disabled={disabled}
                    onChange={(event) => {
                        onFile(event.target.files?.[0]);
                        event.target.value = '';
                    }}
                />
            </div>
        </section>
    );
}

function History({
    items,
    kindLabel,
    busy,
    onOpen,
}: {
    items: HistoryItem[];
    kindLabel: (kind: ImportKind) => string;
    busy: boolean;
    onOpen: (id: string) => void;
}) {
    if (items.length === 0) {
        return null;
    }

    return (
        <section
            aria-labelledby="history-title"
            className="flex flex-col gap-2"
        >
            <h2 id="history-title" className="text-sm font-semibold">
                Recent uploads
            </h2>
            <ul className="divide-y rounded-lg border">
                {items.map((item) => (
                    <li key={item.id}>
                        <button
                            type="button"
                            disabled={busy}
                            onClick={() => onOpen(item.id)}
                            className="flex w-full flex-wrap items-center gap-x-4 gap-y-1 px-3 py-2.5 text-left text-sm hover:bg-muted/50 disabled:opacity-60"
                        >
                            <span className="w-16 font-medium">
                                {kindLabel(item.kind)}
                            </span>
                            <span className="min-w-0 flex-1 truncate">
                                {item.filename}
                            </span>
                            <span className="text-muted-foreground">
                                {item.status === 'processing'
                                    ? 'Importing…'
                                    : item.status === 'uploaded'
                                      ? 'Awaiting column review'
                                      : `${item.imported_records} of ${item.total_records} imported`}
                            </span>
                            {item.imported_amount !== null &&
                            item.imported_records > 0 ? (
                                <span className="tabular-nums">
                                    {formatAmount(item.imported_amount)}
                                    {changedTotal(
                                        item.imported_amount,
                                        item.current_amount,
                                    ) !== null ? (
                                        <span className="ml-1.5 text-muted-foreground">
                                            {`(now ${formatAmount(item.current_amount)})`}
                                        </span>
                                    ) : null}
                                </span>
                            ) : null}
                            <span className="text-xs text-muted-foreground">
                                {formatDisplayDate(
                                    item.created_at?.slice(0, 10),
                                )}
                            </span>
                        </button>
                    </li>
                ))}
            </ul>
        </section>
    );
}
