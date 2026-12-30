import { Head, router, useForm, usePage } from '@inertiajs/react';
import { ClipboardCheck, Plus, RotateCcw } from 'lucide-react';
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

type AdjustmentItemRow = {
    id: string;
    part_code: string;
    part_name: string;
    uom: string;
    system_qty: string;
    physical_qty: string;
    variance_qty: string;
    unit_cost: string | null;
    variance_value: string | null;
};

type AdjustmentRow = {
    id: string;
    adjustment_number: string;
    count_date: string;
    status: string;
    store_name: string;
    reason: string;
    remarks: string | null;
    items: AdjustmentItemRow[];
    links: { reverse: string };
};

type Props = {
    company: { id: string; name: string };
    branch: { id: string; name: string };
    today: string;
    permissions: { can_adjust: boolean; can_view_amounts: boolean };
    filters: { store_id: string; status: string };
    adjustments: {
        data: AdjustmentRow[];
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
        system_qty: string;
    }>;
    storeRoute: string;
};

export default function StockAdjustmentsIndex() {
    const { props } = usePage<Props>();
    const {
        branch,
        today,
        permissions,
        filters,
        adjustments,
        stores,
        parts,
        balances,
        storeRoute,
    } = props;

    const [storeFilter, setStoreFilter] = useState(filters.store_id ?? '');
    const [createOpen, setCreateOpen] = useState(false);
    const [reversing, setReversing] = useState<AdjustmentRow | null>(null);

    const form = useForm({
        store_id: stores[0]?.id ?? '',
        count_date: today,
        reason: '',
        remarks: '',
        items: [
            {
                spare_part_id: parts[0]?.id ?? '',
                physical_qty: '0',
                unit_cost: '',
            },
        ],
    });

    const systemQtyFor = (sid: string, pid: string): string => {
        return (
            balances.find((b) => b.store_id === sid && b.spare_part_id === pid)
                ?.system_qty ?? '0.000'
        );
    };

    const submitCreate = (e: FormEvent) => {
        e.preventDefault();
        form.post(storeRoute, {
            preserveScroll: true,
            onSuccess: () => setCreateOpen(false),
        });
    };

    return (
        <AppIndexPage>
            <Head title={`Stock Adjustments · ${branch.name}`} />

            <AppIndexListCard
                title={
                    <span className="flex items-center gap-2">
                        <ClipboardCheck className="size-4" />
                        Stock Adjustments ({adjustments.meta.total})
                    </span>
                }
                toolbar={
                    permissions.can_adjust ? (
                        <Button
                            size="sm"
                            variant="primary"
                            onClick={() => setCreateOpen(true)}
                        >
                            <Plus className="mr-1.5 h-4 w-4" />
                            Post Stock Count
                        </Button>
                    ) : null
                }
            >
                <AppIndexFilters
                    onSubmit={(e) => {
                        e.preventDefault();
                        router.get(
                            '/fleet/stock-adjustments',
                            { store_id: storeFilter || undefined },
                            { preserveState: true, replace: true },
                        );
                    }}
                >
                    <div className="flex w-full flex-wrap items-end gap-3">
                        <div className="w-full space-y-1 sm:w-52">
                            <Label htmlFor="sa-store">Store</Label>
                            <select
                                id="sa-store"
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
                                        '/fleet/stock-adjustments',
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

                {adjustments.data.length === 0 ? (
                    <div className="py-10 text-center text-sm text-muted-foreground">
                        No physical stock adjustments posted yet.
                    </div>
                ) : (
                    <>
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-sm">
                                <thead className="border-b bg-muted/40 text-xs text-muted-foreground uppercase">
                                    <tr>
                                        <th className="px-3 py-2">Adj #</th>
                                        <th className="px-3 py-2">Date</th>
                                        <th className="px-3 py-2">Store</th>
                                        <th className="px-3 py-2">Reason</th>
                                        <th className="px-3 py-2">Variances</th>
                                        <th className="px-3 py-2">Status</th>
                                        <th className="px-3 py-2 text-right">
                                            Actions
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {adjustments.data.map((row) => (
                                        <tr
                                            key={row.id}
                                            className="hover:bg-muted/20"
                                        >
                                            <td className="px-3 py-2 font-mono text-xs font-medium">
                                                {row.adjustment_number}
                                            </td>
                                            <td className="px-3 py-2 text-xs">
                                                {row.count_date}
                                            </td>
                                            <td className="px-3 py-2 text-xs">
                                                {row.store_name}
                                            </td>
                                            <td className="px-3 py-2 text-xs">
                                                {row.reason}
                                            </td>
                                            <td className="px-3 py-2 text-xs">
                                                {row.items.map((item) => (
                                                    <div key={item.id}>
                                                        {item.part_code}: Sys{' '}
                                                        {item.system_qty} → Phys{' '}
                                                        {item.physical_qty} (Var{' '}
                                                        {item.variance_qty})
                                                        {permissions.can_view_amounts &&
                                                        item.variance_value !==
                                                            null
                                                            ? ` · ${formatAmount(item.variance_value)}`
                                                            : ''}
                                                    </div>
                                                ))}
                                            </td>
                                            <td className="px-3 py-2">
                                                <Badge
                                                    variant={
                                                        row.status ===
                                                        'reversed'
                                                            ? 'destructive'
                                                            : 'default'
                                                    }
                                                >
                                                    {row.status}
                                                </Badge>
                                            </td>
                                            <td className="px-3 py-2 text-right">
                                                {permissions.can_adjust &&
                                                row.status !== 'reversed' ? (
                                                    <Button
                                                        size="sm"
                                                        variant="ghost"
                                                        className="text-destructive"
                                                        onClick={() =>
                                                            setReversing(row)
                                                        }
                                                    >
                                                        <RotateCcw className="mr-1 h-3.5 w-3.5" />
                                                        Reverse
                                                    </Button>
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
                            baseUrl="/fleet/stock-adjustments"
                            meta={adjustments.meta}
                            query={filters}
                        />
                    </>
                )}
            </AppIndexListCard>

            <Dialog open={createOpen} onOpenChange={setCreateOpen}>
                <DialogContent className="sm:max-w-2xl">
                    <form onSubmit={submitCreate}>
                        <DialogHeader>
                            <DialogTitle>
                                Post Physical Stock Verification
                            </DialogTitle>
                            <DialogDescription>
                                Variances automatically post auditable stock
                                adjustment movements without overwriting ledger
                                history.
                            </DialogDescription>
                        </DialogHeader>
                        <div className="grid gap-3 py-4">
                            <div className="grid grid-cols-3 gap-3">
                                <div>
                                    <Label htmlFor="sa-c-store" required>
                                        Store
                                    </Label>
                                    <select
                                        id="sa-c-store"
                                        className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                        value={form.data.store_id}
                                        onChange={(e) =>
                                            form.setData(
                                                'store_id',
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
                                        message={form.errors.store_id}
                                    />
                                </div>
                                <div>
                                    <Label htmlFor="sa-c-date">
                                        Count Date
                                    </Label>
                                    <Input
                                        id="sa-c-date"
                                        type="date"
                                        value={form.data.count_date}
                                        onChange={(e) =>
                                            form.setData(
                                                'count_date',
                                                e.target.value,
                                            )
                                        }
                                        required
                                    />
                                </div>
                                <div>
                                    <Label htmlFor="sa-c-reason">
                                        Adjustment Reason
                                    </Label>
                                    <Input
                                        id="sa-c-reason"
                                        value={form.data.reason}
                                        onChange={(e) =>
                                            form.setData(
                                                'reason',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Annual Physical Count"
                                        required
                                    />
                                    <InputError message={form.errors.reason} />
                                </div>
                            </div>

                            <div className="space-y-2 rounded-md border p-3">
                                <div className="flex items-center justify-between text-xs font-semibold">
                                    <span>Count Lines</span>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        onClick={() =>
                                            form.setData('items', [
                                                ...form.data.items,
                                                {
                                                    spare_part_id:
                                                        parts[0]?.id ?? '',
                                                    physical_qty: '0',
                                                    unit_cost: '',
                                                },
                                            ])
                                        }
                                    >
                                        Add Item
                                    </Button>
                                </div>
                                <div className="grid grid-cols-12 gap-2">
                                    <Label
                                        required
                                        className="col-span-5 text-xs"
                                    >
                                        Spare Part
                                    </Label>
                                    <Label
                                        required
                                        className="col-span-3 col-start-8 text-xs"
                                    >
                                        Physical Qty
                                    </Label>
                                </div>
                                {form.data.items.map((line, idx) => {
                                    const sys = systemQtyFor(
                                        form.data.store_id,
                                        line.spare_part_id,
                                    );
                                    const diff = (
                                        Number(line.physical_qty || 0) -
                                        Number(sys)
                                    ).toFixed(3);
                                    return (
                                        <div
                                            key={idx}
                                            className="grid grid-cols-12 items-center gap-2 text-xs"
                                        >
                                            <div className="col-span-5">
                                                <select
                                                    className="flex h-9 w-full rounded-md border border-input bg-background px-2 text-xs"
                                                    aria-label={`Spare part line ${idx + 1}`}
                                                    value={line.spare_part_id}
                                                    onChange={(e) => {
                                                        const next = [
                                                            ...form.data.items,
                                                        ];
                                                        next[
                                                            idx
                                                        ].spare_part_id =
                                                            e.target.value;
                                                        form.setData(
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
                                                            {p.part_code} ·{' '}
                                                            {p.name}
                                                        </option>
                                                    ))}
                                                </select>
                                            </div>
                                            <div className="col-span-2 text-right font-mono text-muted-foreground">
                                                Sys: {sys}
                                            </div>
                                            <div className="col-span-3">
                                                <NumericInput
                                                    decimals={3}
                                                    aria-label={`Physical quantity line ${idx + 1}`}
                                                    required
                                                    value={line.physical_qty}
                                                    onChange={(value) => {
                                                        const next = [
                                                            ...form.data.items,
                                                        ];
                                                        next[idx].physical_qty =
                                                            value;
                                                        form.setData(
                                                            'items',
                                                            next,
                                                        );
                                                    }}
                                                />
                                            </div>
                                            <div className="col-span-2 text-right font-mono font-semibold">
                                                {Number(diff) > 0
                                                    ? `+${diff}`
                                                    : diff}
                                            </div>
                                        </div>
                                    );
                                })}
                                <InputError message={form.errors.items} />
                            </div>
                            <div>
                                <Label htmlFor="sa-c-rem">Remarks</Label>
                                <Input
                                    id="sa-c-rem"
                                    value={form.data.remarks}
                                    onChange={(e) =>
                                        form.setData('remarks', e.target.value)
                                    }
                                />
                            </div>
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setCreateOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button type="submit" disabled={form.processing}>
                                Post Adjustment
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <MasterAuditRemarkDialog
                open={reversing !== null}
                onOpenChange={(open) => !open && setReversing(null)}
                title={`Reverse Adjustment ${reversing?.adjustment_number ?? ''}`}
                description="Posts counter-movements at original valuation and preserves full audit trail."
                tone="cancel"
                onConfirm={(remark) => {
                    if (!reversing) return;
                    router.post(
                        reversing.links.reverse,
                        { remark },
                        {
                            preserveScroll: true,
                            onSuccess: () => setReversing(null),
                        },
                    );
                }}
                confirmLabel="Reverse Adjustment"
            />
        </AppIndexPage>
    );
}
