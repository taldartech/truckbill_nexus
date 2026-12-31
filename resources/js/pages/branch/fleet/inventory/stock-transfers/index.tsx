import { Head, router, useForm, usePage } from '@inertiajs/react';
import {
    ArrowRightLeft,
    CheckCircle2,
    Plus,
    RotateCcw,
    XCircle,
} from 'lucide-react';
import { useState, type FormEvent } from 'react';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import InputError from '@/components/input-error';
import { MasterAuditRemarkDialog } from '@/components/masters/master-audit-remark-dialog';
import { TablePagination } from '@/components/table-pagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import { formatAmount } from '@/lib/display-format';

type TransferItemRow = {
    id: string;
    part_code: string;
    part_name: string;
    uom: string;
    quantity: string;
    received_quantity: string;
    unit_cost: string | null;
    total_value: string | null;
};

type TransferRow = {
    id: string;
    transfer_number: string;
    transfer_date: string;
    status: string;
    status_label: string;
    source_store_name: string;
    destination_store_name: string;
    dispatch_remarks: string | null;
    receipt_remarks: string | null;
    items: TransferItemRow[];
    links: { receive: string; cancel: string };
};

type Props = {
    company: { id: string; name: string };
    branch: { id: string; name: string };
    today: string;
    permissions: { can_transfer: boolean; can_view_amounts: boolean };
    filters: { status: string; store_id: string };
    transfers: {
        data: TransferRow[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page: number;
        };
    };
    stores: Array<{ id: string; store_code: string; name: string }>;
    parts: Array<{
        id: string;
        part_code: string;
        name: string;
        unit_of_measurement: string;
    }>;
    balances: Array<{
        store_id: string;
        spare_part_id: string;
        available_qty: string;
    }>;
    statusOptions: Array<{ value: string; label: string }>;
    storeRoute: string;
};

export default function StockTransfersIndex() {
    const { props } = usePage<Props>();
    const {
        branch,
        today,
        permissions,
        filters,
        transfers,
        stores,
        parts,
        balances,
        statusOptions,
        storeRoute,
    } = props;

    const [statusFilter, setStatusFilter] = useState(filters.status ?? '');
    const [storeFilter, setStoreFilter] = useState(filters.store_id ?? '');
    const [dispatchOpen, setDispatchOpen] = useState(false);
    const [receiving, setReceiving] = useState<TransferRow | null>(null);
    const [cancelling, setCancelling] = useState<TransferRow | null>(null);

    const dispatchForm = useForm({
        source_store_id: stores[0]?.id ?? '',
        destination_store_id: stores[1]?.id ?? '',
        transfer_date: today,
        dispatch_remarks: '',
        items: [{ spare_part_id: parts[0]?.id ?? '', quantity: '1' }],
    });

    const receiveForm = useForm({
        receipt_date: today,
        remarks: 'Received in full at destination store',
    });

    const availableFor = (sid: string, pid: string): string => {
        return (
            balances.find((b) => b.store_id === sid && b.spare_part_id === pid)
                ?.available_qty ?? '0.000'
        );
    };

    const submitDispatch = (e: FormEvent) => {
        e.preventDefault();
        dispatchForm.post(storeRoute, {
            preserveScroll: true,
            onSuccess: () => setDispatchOpen(false),
        });
    };

    const submitReceive = (e: FormEvent) => {
        e.preventDefault();
        if (!receiving) return;
        receiveForm.post(receiving.links.receive, {
            preserveScroll: true,
            onSuccess: () => setReceiving(null),
        });
    };

    return (
        <AppIndexPage>
            <Head title={`Stock Transfers · ${branch.name}`} />

            <AppIndexListCard
                title={
                    <span className="flex items-center gap-2">
                        <ArrowRightLeft className="size-4" />
                        Stock Transfers ({transfers.meta.total})
                    </span>
                }
                toolbar={
                    permissions.can_transfer ? (
                        <Button
                            size="sm"
                            variant="primary"
                            onClick={() => setDispatchOpen(true)}
                        >
                            <Plus className="mr-1.5 h-4 w-4" />
                            Dispatch Transfer
                        </Button>
                    ) : null
                }
            >
                <AppIndexFilters
                    onSubmit={(e) => {
                        e.preventDefault();
                        router.get(
                            '/fleet/stock-transfers',
                            {
                                status: statusFilter || undefined,
                                store_id: storeFilter || undefined,
                            },
                            { preserveState: true, replace: true },
                        );
                    }}
                >
                    <div className="flex w-full flex-wrap items-end gap-3">
                        <div className="w-full space-y-1 sm:w-52">
                            <Label htmlFor="st-status">Status</Label>
                            <select
                                id="st-status"
                                className="mt-1 flex h-9 w-52 rounded-md border border-input bg-background px-3 text-sm"
                                value={statusFilter}
                                onChange={(e) =>
                                    setStatusFilter(e.target.value)
                                }
                            >
                                <option value="">All Statuses</option>
                                {statusOptions.map((s) => (
                                    <option key={s.value} value={s.value}>
                                        {s.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <Label htmlFor="st-store">Store</Label>
                            <select
                                id="st-store"
                                className="mt-1 flex h-9 w-52 rounded-md border border-input bg-background px-3 text-sm"
                                value={storeFilter}
                                onChange={(e) => setStoreFilter(e.target.value)}
                            >
                                <option value="">All Stores</option>
                                {stores.map((s) => (
                                    <option key={s.id} value={s.id}>
                                        {s.store_code} · {s.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="flex shrink-0 items-center gap-2">
                            <Button
                                type="submit"
                                size="sm"
                                variant="primary"
                                className="h-9"
                            >
                                Apply
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                className="h-9"
                                onClick={() =>
                                    router.get(
                                        '/fleet/stock-transfers',
                                        {},
                                        { replace: true },
                                    )
                                }
                            >
                                <RotateCcw className="size-3.5" />
                                Reset
                            </Button>
                        </div>
                    </div>
                </AppIndexFilters>

                {transfers.data.length === 0 ? (
                    <div className="py-10 text-center text-sm text-muted-foreground">
                        No store transfers recorded yet.
                    </div>
                ) : (
                    <>
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-sm">
                                <thead className="border-b bg-muted/40 text-xs text-muted-foreground uppercase">
                                    <tr>
                                        <th className="px-3 py-2">
                                            Transfer #
                                        </th>
                                        <th className="px-3 py-2">Date</th>
                                        <th className="px-3 py-2">Route</th>
                                        <th className="px-3 py-2">Items</th>
                                        <th className="px-3 py-2">Status</th>
                                        <th className="px-3 py-2 text-right">
                                            Actions
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {transfers.data.map((row) => (
                                        <tr
                                            key={row.id}
                                            className="hover:bg-muted/20"
                                        >
                                            <td className="px-3 py-2 font-mono text-xs font-medium">
                                                {row.transfer_number}
                                            </td>
                                            <td className="px-3 py-2 text-xs">
                                                {row.transfer_date}
                                            </td>
                                            <td className="px-3 py-2 text-xs">
                                                {row.source_store_name} →{' '}
                                                {row.destination_store_name}
                                            </td>
                                            <td className="px-3 py-2 text-xs">
                                                {row.items.map((item) => (
                                                    <div key={item.id}>
                                                        {item.part_code} (
                                                        {item.quantity}{' '}
                                                        {item.uom})
                                                        {permissions.can_view_amounts &&
                                                        item.total_value !==
                                                            null
                                                            ? ` · ${formatAmount(item.total_value)}`
                                                            : ''}
                                                    </div>
                                                ))}
                                            </td>
                                            <td className="px-3 py-2">
                                                <Badge
                                                    variant={
                                                        row.status ===
                                                        'received'
                                                            ? 'default'
                                                            : row.status ===
                                                                'cancelled'
                                                              ? 'destructive'
                                                              : 'secondary'
                                                    }
                                                >
                                                    {row.status_label}
                                                </Badge>
                                            </td>
                                            <td className="px-3 py-2 text-right">
                                                {permissions.can_transfer &&
                                                row.status === 'dispatched' ? (
                                                    <div className="inline-flex gap-1">
                                                        <Button
                                                            size="sm"
                                                            variant="outline"
                                                            onClick={() => {
                                                                receiveForm.setData(
                                                                    'receipt_date',
                                                                    today,
                                                                );
                                                                setReceiving(
                                                                    row,
                                                                );
                                                            }}
                                                        >
                                                            <CheckCircle2 className="mr-1 h-3.5 w-3.5" />
                                                            Receive
                                                        </Button>
                                                        <Button
                                                            size="sm"
                                                            variant="ghost"
                                                            className="text-destructive"
                                                            onClick={() =>
                                                                setCancelling(
                                                                    row,
                                                                )
                                                            }
                                                        >
                                                            <XCircle className="h-3.5 w-3.5" />
                                                        </Button>
                                                    </div>
                                                ) : (
                                                    <span className="text-xs text-muted-foreground">
                                                        —
                                                    </span>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <TablePagination
                            baseUrl="/fleet/stock-transfers"
                            meta={transfers.meta}
                            query={filters}
                        />
                    </>
                )}
            </AppIndexListCard>

            <Dialog open={dispatchOpen} onOpenChange={setDispatchOpen}>
                <DialogContent className="sm:max-w-xl">
                    <form onSubmit={submitDispatch}>
                        <DialogHeader>
                            <DialogTitle>Dispatch Stock Transfer</DialogTitle>
                            <DialogDescription>
                                Moves stock from source store into in-transit
                                status at current weighted-average cost.
                            </DialogDescription>
                        </DialogHeader>
                        <div className="grid gap-3 py-4">
                            <div className="grid grid-cols-3 gap-3">
                                <div>
                                    <Label htmlFor="dt-src" required>
                                        Source Store
                                    </Label>
                                    <select
                                        id="dt-src"
                                        className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                        value={
                                            dispatchForm.data.source_store_id
                                        }
                                        onChange={(e) =>
                                            dispatchForm.setData(
                                                'source_store_id',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        {stores.map((s) => (
                                            <option key={s.id} value={s.id}>
                                                {s.name}
                                            </option>
                                        ))}
                                    </select>
                                    <InputError
                                        message={
                                            dispatchForm.errors.source_store_id
                                        }
                                    />
                                </div>
                                <div>
                                    <Label htmlFor="dt-dst" required>
                                        Destination Store
                                    </Label>
                                    <select
                                        id="dt-dst"
                                        className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                        value={
                                            dispatchForm.data
                                                .destination_store_id
                                        }
                                        onChange={(e) =>
                                            dispatchForm.setData(
                                                'destination_store_id',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        {stores.map((s) => (
                                            <option key={s.id} value={s.id}>
                                                {s.name}
                                            </option>
                                        ))}
                                    </select>
                                    <InputError
                                        message={
                                            dispatchForm.errors
                                                .destination_store_id
                                        }
                                    />
                                </div>
                                <div>
                                    <Label htmlFor="dt-date" required>
                                        Transfer Date
                                    </Label>
                                    <Input
                                        id="dt-date"
                                        type="date"
                                        value={dispatchForm.data.transfer_date}
                                        onChange={(e) =>
                                            dispatchForm.setData(
                                                'transfer_date',
                                                e.target.value,
                                            )
                                        }
                                        required
                                    />
                                </div>
                            </div>
                            <div className="space-y-2 rounded-md border p-3">
                                <div className="flex items-center justify-between text-xs font-semibold">
                                    <span>Items</span>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        onClick={() =>
                                            dispatchForm.setData('items', [
                                                ...dispatchForm.data.items,
                                                {
                                                    spare_part_id:
                                                        parts[0]?.id ?? '',
                                                    quantity: '1',
                                                },
                                            ])
                                        }
                                    >
                                        Add Line
                                    </Button>
                                </div>
                                <div className="grid grid-cols-12 gap-2">
                                    <Label
                                        required
                                        className="col-span-7 text-xs"
                                    >
                                        Spare Part
                                    </Label>
                                    <Label
                                        required
                                        className="col-span-3 text-xs"
                                    >
                                        Quantity
                                    </Label>
                                </div>
                                {dispatchForm.data.items.map((line, idx) => (
                                    <div
                                        key={idx}
                                        className="grid grid-cols-12 gap-2"
                                    >
                                        <div className="col-span-7">
                                            <select
                                                className="flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                                aria-label={`Spare part line ${idx + 1}`}
                                                value={line.spare_part_id}
                                                onChange={(e) => {
                                                    const next = [
                                                        ...dispatchForm.data
                                                            .items,
                                                    ];
                                                    next[idx].spare_part_id =
                                                        e.target.value;
                                                    dispatchForm.setData(
                                                        'items',
                                                        next,
                                                    );
                                                }}
                                            >
                                                {parts.map((p) => (
                                                    <option
                                                        key={p.id}
                                                        value={p.id}
                                                    >
                                                        {p.part_code} · {p.name}{' '}
                                                        (Avail:{' '}
                                                        {availableFor(
                                                            dispatchForm.data
                                                                .source_store_id,
                                                            p.id,
                                                        )}
                                                        )
                                                    </option>
                                                ))}
                                            </select>
                                        </div>
                                        <div className="col-span-3">
                                            <NumericInput
                                                decimals={3}
                                                aria-label={`Quantity line ${idx + 1}`}
                                                required
                                                value={line.quantity}
                                                onChange={(value) => {
                                                    const next = [
                                                        ...dispatchForm.data
                                                            .items,
                                                    ];
                                                    next[idx].quantity = value;
                                                    dispatchForm.setData(
                                                        'items',
                                                        next,
                                                    );
                                                }}
                                            />
                                        </div>
                                        <div className="col-span-2 flex items-center justify-end">
                                            {dispatchForm.data.items.length >
                                            1 ? (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="ghost"
                                                    onClick={() => {
                                                        const next =
                                                            dispatchForm.data.items.filter(
                                                                (_, i) =>
                                                                    i !== idx,
                                                            );
                                                        dispatchForm.setData(
                                                            'items',
                                                            next,
                                                        );
                                                    }}
                                                >
                                                    Remove
                                                </Button>
                                            ) : null}
                                        </div>
                                    </div>
                                ))}
                                <InputError
                                    message={dispatchForm.errors.items}
                                />
                            </div>
                            <div>
                                <Label htmlFor="dt-rem">Dispatch Remarks</Label>
                                <Input
                                    id="dt-rem"
                                    value={dispatchForm.data.dispatch_remarks}
                                    onChange={(e) =>
                                        dispatchForm.setData(
                                            'dispatch_remarks',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setDispatchOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                disabled={dispatchForm.processing}
                            >
                                Dispatch Stock
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={receiving !== null}
                onOpenChange={(open) => !open && setReceiving(null)}
            >
                <DialogContent className="sm:max-w-md">
                    <form onSubmit={submitReceive}>
                        <DialogHeader>
                            <DialogTitle>
                                Receive Transfer {receiving?.transfer_number}
                            </DialogTitle>
                            <DialogDescription>
                                Credits stock into{' '}
                                {receiving?.destination_store_name} preserving
                                original valuation.
                            </DialogDescription>
                        </DialogHeader>
                        <div className="grid gap-3 py-4">
                            <div>
                                <Label htmlFor="rc-date" required>
                                    Receipt Date
                                </Label>
                                <Input
                                    id="rc-date"
                                    type="date"
                                    value={receiveForm.data.receipt_date}
                                    onChange={(e) =>
                                        receiveForm.setData(
                                            'receipt_date',
                                            e.target.value,
                                        )
                                    }
                                    required
                                />
                            </div>
                            <div>
                                <Label htmlFor="rc-rem">Receipt Remarks</Label>
                                <Input
                                    id="rc-rem"
                                    value={receiveForm.data.remarks}
                                    onChange={(e) =>
                                        receiveForm.setData(
                                            'remarks',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setReceiving(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                disabled={receiveForm.processing}
                            >
                                Confirm Receipt
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <MasterAuditRemarkDialog
                open={cancelling !== null}
                onOpenChange={(open) => !open && setCancelling(null)}
                title={`Cancel Transfer ${cancelling?.transfer_number ?? ''}`}
                description="Reverses the outbound movement and restores stock back into the source store."
                tone="cancel"
                onConfirm={(remark) => {
                    if (!cancelling) return;
                    router.post(
                        cancelling.links.cancel,
                        { remark },
                        {
                            preserveScroll: true,
                            onSuccess: () => setCancelling(null),
                        },
                    );
                }}
                confirmLabel="Cancel & Restore Stock"
            />
        </AppIndexPage>
    );
}
