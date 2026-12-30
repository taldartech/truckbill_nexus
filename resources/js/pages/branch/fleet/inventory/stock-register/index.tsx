import { Head, router, useForm, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    CheckCircle2,
    ClipboardList,
    Download,
    Plus,
    RotateCcw,
} from 'lucide-react';
import { useState, type FormEvent } from 'react';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import InputError from '@/components/input-error';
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

type BalanceRow = {
    id: string;
    store_id: string;
    store_name: string;
    spare_part_id: string;
    part_code: string;
    part_name: string;
    category_name: string | null;
    unit_of_measurement: string;
    opening_qty: string;
    received_qty: string;
    issued_qty: string;
    returned_qty: string;
    transferred_net_qty: string;
    physical_qty: string;
    reserved_qty: string;
    available_qty: string;
    closing_qty: string;
    weighted_avg_cost: string | null;
    closing_value: string | null;
    reorder_level: string;
    is_low_stock: boolean;
};

type MovementRow = {
    id: string;
    transaction_date: string;
    transaction_type: string;
    transaction_type_label: string;
    store_name: string;
    part_code: string;
    part_name: string;
    qty_in: string;
    qty_out: string;
    unit_cost: string | null;
    total_value: string | null;
    running_qty: string;
    running_avg_cost: string | null;
    source_document_number: string | null;
    remarks: string | null;
};

type Props = {
    company: { id: string; name: string };
    branch: { id: string; name: string };
    today: string;
    permissions: {
        can_adjust: boolean;
        can_export: boolean;
        can_view_amounts: boolean;
    };
    filters: {
        search: string;
        store_id: string;
        category: string;
        availability: string;
        low_stock: boolean;
        from_date: string;
        to_date: string;
    };
    summary: {
        checked_balances: number;
        reconciled: boolean;
        total_stock_value: string | null;
        low_stock_count: number;
    };
    rows: {
        data: BalanceRow[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page: number;
        };
    };
    movements: MovementRow[];
    stores: Array<{ id: string; store_code: string; name: string }>;
    parts: Array<{
        id: string;
        part_code: string;
        name: string;
        unit_of_measurement: string;
    }>;
    categories: string[];
    routes: {
        openingStock: string;
        reconcile: string;
        exportExcel: string;
        exportCsv: string;
        exportPdf: string;
    };
};

export default function StockRegisterIndex() {
    const { props } = usePage<Props>();
    const {
        branch,
        today,
        permissions,
        filters,
        summary,
        rows,
        movements,
        stores,
        parts,
        categories,
        routes,
    } = props;

    const [search, setSearch] = useState(filters.search ?? '');
    const [storeId, setStoreId] = useState(filters.store_id ?? '');
    const [category, setCategory] = useState(filters.category ?? '');
    const [availability, setAvailability] = useState(
        filters.availability ?? '',
    );
    const [lowStock, setLowStock] = useState(Boolean(filters.low_stock));
    const [fromDate, setFromDate] = useState(filters.from_date ?? '');
    const [toDate, setToDate] = useState(filters.to_date ?? '');
    const [openingOpen, setOpeningOpen] = useState(false);

    const openingForm = useForm({
        store_id: stores[0]?.id ?? '',
        spare_part_id: parts[0]?.id ?? '',
        quantity: '1',
        unit_cost: '0',
        effective_date: today,
        supporting_reference: '',
        remarks: 'Initial opening stock balance',
    });

    const applyFilters = (e?: FormEvent) => {
        e?.preventDefault();
        router.get(
            '/fleet/stock-register',
            {
                search: search || undefined,
                store_id: storeId || undefined,
                category: category || undefined,
                availability: availability || undefined,
                low_stock: lowStock ? '1' : undefined,
                from_date: fromDate || undefined,
                to_date: toDate || undefined,
            },
            { preserveState: true, replace: true },
        );
    };

    const submitOpening = (e: FormEvent) => {
        e.preventDefault();
        openingForm.post(routes.openingStock, {
            preserveScroll: true,
            onSuccess: () => setOpeningOpen(false),
        });
    };

    return (
        <AppIndexPage>
            <Head title={`Stock Register · ${branch.name}`} />

            <div className="mb-3 grid grid-cols-1 gap-3 sm:grid-cols-4">
                <div className="rounded-lg border bg-card p-3">
                    <div className="text-xs text-muted-foreground">
                        Active Stock Lines
                    </div>
                    <div className="mt-1 text-xl font-semibold">
                        {summary.checked_balances}
                    </div>
                </div>
                <div className="rounded-lg border bg-card p-3">
                    <div className="text-xs text-muted-foreground">
                        Stock value
                    </div>
                    <div className="mt-1 text-xl font-semibold">
                        {permissions.can_view_amounts &&
                        summary.total_stock_value !== null
                            ? formatAmount(summary.total_stock_value)
                            : 'Restricted'}
                    </div>
                </div>
                <div className="rounded-lg border bg-card p-3">
                    <div className="text-xs text-muted-foreground">
                        Low Stock Alerts
                    </div>
                    <div className="mt-1 flex items-center gap-1.5 text-xl font-semibold">
                        {summary.low_stock_count > 0 ? (
                            <AlertTriangle className="h-4 w-4 text-amber-600" />
                        ) : null}
                        {summary.low_stock_count}
                    </div>
                </div>
                <div className="rounded-lg border bg-card p-3">
                    <div className="text-xs text-muted-foreground">
                        Ledger Reconciliation
                    </div>
                    <div className="mt-1 flex items-center gap-1.5 text-sm font-semibold">
                        {summary.reconciled ? (
                            <span className="inline-flex items-center gap-1 text-emerald-700">
                                <CheckCircle2 className="h-4 w-4" /> Reconciled
                            </span>
                        ) : (
                            <span className="text-destructive">
                                Variance Detected
                            </span>
                        )}
                    </div>
                </div>
            </div>

            <AppIndexListCard
                title={
                    <span className="flex items-center gap-2">
                        <ClipboardList className="size-4" />
                        Stock Register ({rows.meta.total})
                    </span>
                }
                toolbar={
                    <div className="flex flex-wrap items-center gap-2">
                        {permissions.can_export ? (
                            <>
                                <Button asChild size="sm" variant="outline">
                                    <a href={routes.exportExcel}>
                                        <Download className="mr-1.5 h-3.5 w-3.5" />
                                        Excel
                                    </a>
                                </Button>
                                <Button asChild size="sm" variant="outline">
                                    <a
                                        href={routes.exportPdf}
                                        target="_blank"
                                        rel="noreferrer"
                                    >
                                        <Download className="mr-1.5 h-3.5 w-3.5" />
                                        PDF / Print
                                    </a>
                                </Button>
                            </>
                        ) : null}
                        {permissions.can_adjust ? (
                            <Button
                                size="sm"
                                variant="primary"
                                onClick={() => {
                                    openingForm.setData({
                                        store_id: stores[0]?.id ?? '',
                                        spare_part_id: parts[0]?.id ?? '',
                                        quantity: '1',
                                        unit_cost: '0',
                                        effective_date: today,
                                        supporting_reference: '',
                                        remarks: 'Opening stock balance',
                                    });
                                    setOpeningOpen(true);
                                }}
                            >
                                <Plus className="mr-1.5 h-4 w-4" />
                                Opening Stock
                            </Button>
                        ) : null}
                    </div>
                }
            >
                <AppIndexFilters onSubmit={applyFilters}>
                    <div className="flex w-full flex-wrap items-end gap-3">
                        <div className="w-full space-y-1 sm:w-52">
                            <Label htmlFor="sr-q">Search Part</Label>
                            <Input
                                id="sr-q"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Code, name, MPN"
                                className="h-9 w-52"
                            />
                        </div>
                        <div>
                            <Label htmlFor="sr-store">Store</Label>
                            <select
                                id="sr-store"
                                className="mt-1 flex h-9 w-52 rounded-md border border-input bg-background px-3 text-sm"
                                value={storeId}
                                onChange={(e) => setStoreId(e.target.value)}
                            >
                                <option value="">All Accessible Stores</option>
                                {stores.map((s) => (
                                    <option key={s.id} value={s.id}>
                                        {s.store_code} · {s.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <Label htmlFor="sr-avail">Availability</Label>
                            <select
                                id="sr-avail"
                                className="mt-1 flex h-9 w-52 rounded-md border border-input bg-background px-3 text-sm"
                                value={availability}
                                onChange={(e) =>
                                    setAvailability(e.target.value)
                                }
                            >
                                <option value="">All</option>
                                <option value="in_stock">In Stock</option>
                                <option value="out_of_stock">
                                    Out of Stock
                                </option>
                            </select>
                        </div>
                        <div>
                            <Label htmlFor="sr-cat">Category</Label>
                            <select
                                id="sr-cat"
                                className="mt-1 flex h-9 w-52 rounded-md border border-input bg-background px-3 text-sm"
                                value={category}
                                onChange={(e) => setCategory(e.target.value)}
                            >
                                <option value="">All</option>
                                {categories.map((c) => (
                                    <option key={c} value={c}>
                                        {c}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <Label htmlFor="sr-from">From Date</Label>
                            <Input
                                id="sr-from"
                                type="date"
                                value={fromDate}
                                onChange={(e) => setFromDate(e.target.value)}
                                className="h-9 w-40"
                            />
                        </div>
                        <div>
                            <Label htmlFor="sr-to">To Date</Label>
                            <Input
                                id="sr-to"
                                type="date"
                                value={toDate}
                                onChange={(e) => setToDate(e.target.value)}
                                className="h-9 w-40"
                            />
                        </div>
                        <div className="flex shrink-0 items-center gap-2">
                            <label className="flex h-9 items-center gap-2 text-xs whitespace-nowrap">
                                <input
                                    type="checkbox"
                                    checked={lowStock}
                                    onChange={(e) =>
                                        setLowStock(e.target.checked)
                                    }
                                />
                                Low stock only
                            </label>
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
                                        '/fleet/stock-register',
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

                {rows.data.length === 0 ? (
                    <div className="py-10 text-center text-sm text-muted-foreground">
                        No stock balances recorded yet. Record opening stock or
                        a spare parts purchase.
                    </div>
                ) : (
                    <>
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-xs">
                                <thead className="border-b bg-muted/40 text-muted-foreground uppercase">
                                    <tr>
                                        <th className="px-2.5 py-2">Item</th>
                                        <th className="px-2.5 py-2">Store</th>
                                        <th className="px-2.5 py-2 text-right">
                                            Open
                                        </th>
                                        <th className="px-2.5 py-2 text-right">
                                            Recv
                                        </th>
                                        <th className="px-2.5 py-2 text-right">
                                            Issued
                                        </th>
                                        <th className="px-2.5 py-2 text-right">
                                            Ret
                                        </th>
                                        <th className="px-2.5 py-2 text-right">
                                            Xfer
                                        </th>
                                        <th className="px-2.5 py-2 text-right">
                                            Close
                                        </th>
                                        <th className="px-2.5 py-2 text-right">
                                            Avail / Res
                                        </th>
                                        {permissions.can_view_amounts ? (
                                            <>
                                                <th className="px-2.5 py-2 text-right">
                                                    Avg Cost
                                                </th>
                                                <th className="px-2.5 py-2 text-right">
                                                    Stock Value
                                                </th>
                                            </>
                                        ) : null}
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {rows.data.map((row) => (
                                        <tr
                                            key={row.id}
                                            className="hover:bg-muted/20"
                                        >
                                            <td className="px-2.5 py-2">
                                                <div className="text-sm font-medium">
                                                    {row.part_name}
                                                </div>
                                                <div className="flex items-center gap-1.5 text-muted-foreground">
                                                    <span className="font-mono">
                                                        {row.part_code}
                                                    </span>
                                                    <span>
                                                        (
                                                        {
                                                            row.unit_of_measurement
                                                        }
                                                        )
                                                    </span>
                                                    {row.is_low_stock ? (
                                                        <Badge
                                                            variant="destructive"
                                                            className="px-1.5 py-0 text-[10px]"
                                                        >
                                                            Low Stock
                                                        </Badge>
                                                    ) : null}
                                                </div>
                                            </td>
                                            <td className="px-2.5 py-2">
                                                {row.store_name}
                                            </td>
                                            <td className="px-2.5 py-2 text-right font-mono">
                                                {row.opening_qty}
                                            </td>
                                            <td className="px-2.5 py-2 text-right font-mono">
                                                {row.received_qty}
                                            </td>
                                            <td className="px-2.5 py-2 text-right font-mono">
                                                {row.issued_qty}
                                            </td>
                                            <td className="px-2.5 py-2 text-right font-mono">
                                                {row.returned_qty}
                                            </td>
                                            <td className="px-2.5 py-2 text-right font-mono">
                                                {row.transferred_net_qty}
                                            </td>
                                            <td className="px-2.5 py-2 text-right font-mono font-semibold">
                                                {row.closing_qty}
                                            </td>
                                            <td className="px-2.5 py-2 text-right font-mono">
                                                {row.available_qty} /{' '}
                                                {row.reserved_qty}
                                            </td>
                                            {permissions.can_view_amounts ? (
                                                <>
                                                    <td className="px-2.5 py-2 text-right font-mono">
                                                        {row.weighted_avg_cost !==
                                                        null
                                                            ? formatAmount(
                                                                  row.weighted_avg_cost,
                                                              )
                                                            : '—'}
                                                    </td>
                                                    <td className="px-2.5 py-2 text-right font-mono font-semibold">
                                                        {row.closing_value !==
                                                        null
                                                            ? formatAmount(
                                                                  row.closing_value,
                                                              )
                                                            : '—'}
                                                    </td>
                                                </>
                                            ) : null}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <TablePagination
                            baseUrl="/fleet/stock-register"
                            meta={rows.meta}
                            query={{
                                search: filters.search,
                                store_id: filters.store_id,
                                category: filters.category,
                                availability: filters.availability,
                                low_stock: filters.low_stock ? '1' : undefined,
                                from_date: filters.from_date,
                                to_date: filters.to_date,
                            }}
                        />
                    </>
                )}
            </AppIndexListCard>

            <div className="mt-4">
                <AppIndexListCard
                    title={`Recent movements (${movements.length})`}
                >
                    {movements.length === 0 ? (
                        <div className="py-6 text-center text-sm text-muted-foreground">
                            No stock ledger movements recorded yet.
                        </div>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-xs">
                                <thead className="border-b bg-muted/40 text-muted-foreground uppercase">
                                    <tr>
                                        <th className="px-2.5 py-2">Date</th>
                                        <th className="px-2.5 py-2">Type</th>
                                        <th className="px-2.5 py-2">Store</th>
                                        <th className="px-2.5 py-2">Item</th>
                                        <th className="px-2.5 py-2 text-right">
                                            In
                                        </th>
                                        <th className="px-2.5 py-2 text-right">
                                            Out
                                        </th>
                                        {permissions.can_view_amounts ? (
                                            <>
                                                <th className="px-2.5 py-2 text-right">
                                                    Rate
                                                </th>
                                                <th className="px-2.5 py-2 text-right">
                                                    Value
                                                </th>
                                            </>
                                        ) : null}
                                        <th className="px-2.5 py-2 text-right">
                                            Run Qty
                                        </th>
                                        <th className="px-2.5 py-2">
                                            Ref / Remarks
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {movements.map((m) => (
                                        <tr
                                            key={m.id}
                                            className="hover:bg-muted/20"
                                        >
                                            <td className="px-2.5 py-2 font-mono">
                                                {m.transaction_date}
                                            </td>
                                            <td className="px-2.5 py-2">
                                                {m.transaction_type_label}
                                            </td>
                                            <td className="px-2.5 py-2">
                                                {m.store_name}
                                            </td>
                                            <td className="px-2.5 py-2">
                                                {m.part_code} · {m.part_name}
                                            </td>
                                            <td className="px-2.5 py-2 text-right font-mono text-emerald-700">
                                                {Number(m.qty_in) > 0
                                                    ? `+${m.qty_in}`
                                                    : '—'}
                                            </td>
                                            <td className="px-2.5 py-2 text-right font-mono text-amber-700">
                                                {Number(m.qty_out) > 0
                                                    ? `-${m.qty_out}`
                                                    : '—'}
                                            </td>
                                            {permissions.can_view_amounts ? (
                                                <>
                                                    <td className="px-2.5 py-2 text-right font-mono">
                                                        {m.unit_cost !== null
                                                            ? formatAmount(
                                                                  m.unit_cost,
                                                              )
                                                            : '—'}
                                                    </td>
                                                    <td className="px-2.5 py-2 text-right font-mono">
                                                        {m.total_value !== null
                                                            ? formatAmount(
                                                                  m.total_value,
                                                              )
                                                            : '—'}
                                                    </td>
                                                </>
                                            ) : null}
                                            <td className="px-2.5 py-2 text-right font-mono">
                                                {m.running_qty}
                                            </td>
                                            <td className="px-2.5 py-2 text-muted-foreground">
                                                {[
                                                    m.source_document_number,
                                                    m.remarks,
                                                ]
                                                    .filter(Boolean)
                                                    .join(' · ') || '—'}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </AppIndexListCard>
            </div>

            <Dialog open={openingOpen} onOpenChange={setOpeningOpen}>
                <DialogContent className="sm:max-w-lg">
                    <form onSubmit={submitOpening}>
                        <DialogHeader>
                            <DialogTitle>Record Opening Stock</DialogTitle>
                            <DialogDescription>
                                Post an initial store stock balance into the
                                append-only ledger.
                            </DialogDescription>
                        </DialogHeader>
                        <div className="grid gap-3 py-4">
                            <div>
                                <Label htmlFor="op-store">Store</Label>
                                <select
                                    id="op-store"
                                    className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    value={openingForm.data.store_id}
                                    onChange={(e) =>
                                        openingForm.setData(
                                            'store_id',
                                            e.target.value,
                                        )
                                    }
                                    required
                                >
                                    <option value="">Select Store</option>
                                    {stores.map((s) => (
                                        <option key={s.id} value={s.id}>
                                            {s.store_code} · {s.name}
                                        </option>
                                    ))}
                                </select>
                                <InputError
                                    message={openingForm.errors.store_id}
                                />
                            </div>
                            <div>
                                <Label htmlFor="op-part">Spare Part</Label>
                                <select
                                    id="op-part"
                                    className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    value={openingForm.data.spare_part_id}
                                    onChange={(e) =>
                                        openingForm.setData(
                                            'spare_part_id',
                                            e.target.value,
                                        )
                                    }
                                    required
                                >
                                    <option value="">Select Part</option>
                                    {parts.map((p) => (
                                        <option key={p.id} value={p.id}>
                                            {p.part_code} · {p.name} (
                                            {p.unit_of_measurement})
                                        </option>
                                    ))}
                                </select>
                                <InputError
                                    message={openingForm.errors.spare_part_id}
                                />
                            </div>
                            <div className="grid grid-cols-3 gap-3">
                                <div>
                                    <Label htmlFor="op-qty">Quantity</Label>
                                    <NumericInput
                                        decimals={3}
                                        id="op-qty"
                                        value={openingForm.data.quantity}
                                        onChange={(value) =>
                                            openingForm.setData(
                                                'quantity',
                                                value,
                                            )
                                        }
                                        required
                                    />
                                    <InputError
                                        message={openingForm.errors.quantity}
                                    />
                                </div>
                                <div>
                                    <Label htmlFor="op-cost">Unit Value</Label>
                                    <NumericInput
                                        decimals={2}
                                        id="op-cost"
                                        value={openingForm.data.unit_cost}
                                        onChange={(value) =>
                                            openingForm.setData(
                                                'unit_cost',
                                                value,
                                            )
                                        }
                                        required
                                    />
                                    <InputError
                                        message={openingForm.errors.unit_cost}
                                    />
                                </div>
                                <div>
                                    <Label htmlFor="op-date">
                                        Effective Date
                                    </Label>
                                    <Input
                                        id="op-date"
                                        type="date"
                                        value={openingForm.data.effective_date}
                                        onChange={(e) =>
                                            openingForm.setData(
                                                'effective_date',
                                                e.target.value,
                                            )
                                        }
                                        required
                                    />
                                    <InputError
                                        message={
                                            openingForm.errors.effective_date
                                        }
                                    />
                                </div>
                            </div>
                            <div>
                                <Label htmlFor="op-ref">
                                    Supporting Reference
                                </Label>
                                <Input
                                    id="op-ref"
                                    value={
                                        openingForm.data.supporting_reference
                                    }
                                    onChange={(e) =>
                                        openingForm.setData(
                                            'supporting_reference',
                                            e.target.value,
                                        )
                                    }
                                    placeholder="OPEN-2026-01"
                                />
                            </div>
                            <div>
                                <Label htmlFor="op-rem">Remarks</Label>
                                <Input
                                    id="op-rem"
                                    value={openingForm.data.remarks}
                                    onChange={(e) =>
                                        openingForm.setData(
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
                                onClick={() => setOpeningOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                disabled={openingForm.processing}
                            >
                                Post Opening Stock
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </AppIndexPage>
    );
}
