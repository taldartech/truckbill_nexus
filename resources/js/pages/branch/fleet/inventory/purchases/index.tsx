import { Head, router, useForm, usePage } from '@inertiajs/react';
import {
    CreditCard,
    Download,
    Paperclip,
    Plus,
    Receipt,
    RotateCcw,
    Trash2,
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
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';

type AttachmentRow = {
    id: string;
    original_name: string | null;
    is_downloadable: boolean;
    download_url: string | null;
};

type PurchaseItemRow = {
    id: string;
    spare_part_id: string;
    part_code: string;
    part_name: string;
    uom: string;
    quantity: string;
    returned_quantity: string;
    returnable_quantity: string;
    unit_rate: string | null;
    gst_rate_percent: string;
    effective_unit_cost: string | null;
    line_total: string | null;
    warranty_months: number | null;
    warranty_expiry_date: string | null;
};

type PurchaseReturnRow = {
    id: string;
    return_number: string;
    return_date: string;
    settlement_type_label: string;
    total_amount: string | null;
    reason: string;
};

type PurchaseRow = {
    id: string;
    purchase_number: string;
    supplier_party_id: string;
    supplier_name: string;
    supplier_invoice_number: string;
    supplier_invoice_date: string;
    receipt_date: string;
    store_id: string;
    store_name: string;
    gst_type: string;
    gst_type_label: string;
    subtotal_amount: string | null;
    discount_amount: string | null;
    gst_amount: string | null;
    additional_charges: string | null;
    total_amount: string | null;
    paid_amount: string | null;
    returned_amount: string | null;
    remaining_payable: string | null;
    raw_remaining_payable: string | null;
    payment_status: string;
    payment_status_label: string;
    status: string;
    remarks: string | null;
    attachments: AttachmentRow[];
    items: PurchaseItemRow[];
    returns: PurchaseReturnRow[];
    links: {
        pay: string;
        return: string;
        cancel: string;
    };
};

type VendorOutstandingRow = {
    vendor_party_id: string;
    vendor_name: string;
    total_purchased: string | null;
    vendor_credits: string | null;
    total_paid: string | null;
    balance_due: string | null;
};

type StoreOption = { id: string; store_code: string; name: string };
type PartOption = {
    id: string;
    part_code: string;
    name: string;
    unit_of_measurement: string;
    allows_fractional_qty: boolean;
    gst_rate_percent: string;
};
type SupplierOption = { id: string; name: string };
type BankOption = { id: string; name: string; account_kind: string };
type SelectOption = { value: string; label: string };

type Props = {
    branch: { id: string; name: string };
    today: string;
    permissions: {
        can_purchase: boolean;
        can_view_amounts: boolean;
        can_export: boolean;
    };
    filters: {
        search: string;
        store_id: string;
        supplier_party_id: string;
        payment_status: string;
        status: string;
        from_date: string;
        to_date: string;
    };
    purchases: {
        data: PurchaseRow[];
        meta: {
            current_page: number;
            last_page: number;
            per_page: number;
            total: number;
            from: number | null;
            to: number | null;
        };
    };
    vendorOutstanding: {
        vendors: VendorOutstandingRow[];
        total_balance_due: string | null;
    };
    stores: StoreOption[];
    parts: PartOption[];
    suppliers: SupplierOption[];
    bankAccounts: BankOption[];
    gstTypes: SelectOption[];
    paymentStatuses: SelectOption[];
    returnSettlementTypes: SelectOption[];
    routes: {
        store: string;
        exportExcel: string;
        exportPdf: string;
    };
};

const statusBadgeVariant = (
    status: string,
): 'default' | 'secondary' | 'destructive' => {
    if (status === 'cancelled') return 'destructive';
    if (status === 'received') return 'default';
    return 'secondary';
};

export default function InventoryPurchasesIndex() {
    const { props } = usePage<Props>();
    const {
        branch,
        today,
        permissions,
        filters,
        purchases,
        vendorOutstanding,
        stores,
        parts,
        suppliers,
        bankAccounts,
        gstTypes,
        paymentStatuses,
        returnSettlementTypes,
        routes,
    } = props;

    const [search, setSearch] = useState(filters.search ?? '');
    const [storeId, setStoreId] = useState(filters.store_id ?? '');
    const [supplierId, setSupplierId] = useState(
        filters.supplier_party_id ?? '',
    );
    const [payStatus, setPayStatus] = useState(filters.payment_status ?? '');
    const [createOpen, setCreateOpen] = useState(false);
    const [payingTarget, setPayingTarget] = useState<PurchaseRow | null>(null);
    const [returnTarget, setReturnTarget] = useState<PurchaseRow | null>(null);
    const [cancelTarget, setCancelTarget] = useState<PurchaseRow | null>(null);

    const createForm = useForm<{
        store_id: string;
        supplier_party_id: string;
        supplier_invoice_number: string;
        supplier_invoice_date: string;
        receipt_date: string;
        gst_type: string;
        discount_amount: string;
        additional_charges: string;
        payment_status: string;
        paid_amount: string;
        bank_cash_account_id: string;
        remarks: string;
        invoice_file: File | null;
        items: Array<{
            spare_part_id: string;
            quantity: string;
            unit_rate: string;
            discount_amount: string;
            gst_rate_percent: string;
            warranty_months: string;
            remarks: string;
        }>;
    }>({
        store_id: stores[0]?.id ?? '',
        supplier_party_id: suppliers[0]?.id ?? '',
        supplier_invoice_number: '',
        supplier_invoice_date: today,
        receipt_date: today,
        gst_type: 'intra_state',
        discount_amount: '0',
        additional_charges: '0',
        payment_status: 'credit',
        paid_amount: '0',
        bank_cash_account_id: bankAccounts[0]?.id ?? '',
        remarks: '',
        invoice_file: null,
        items: [
            {
                spare_part_id: parts[0]?.id ?? '',
                quantity: '1',
                unit_rate: '0',
                discount_amount: '0',
                gst_rate_percent: parts[0]?.gst_rate_percent ?? '18',
                warranty_months: '',
                remarks: '',
            },
        ],
    });

    const payForm = useForm({
        amount: '',
        payment_date: today,
        bank_cash_account_id: bankAccounts[0]?.id ?? '',
        reference: '',
        remark: '',
    });

    const returnForm = useForm<{
        return_date: string;
        settlement_type: string;
        bank_cash_account_id: string;
        reason: string;
        remarks: string;
        items: Array<{ inventory_purchase_item_id: string; quantity: string }>;
    }>({
        return_date: today,
        settlement_type: 'vendor_credit',
        bank_cash_account_id: bankAccounts[0]?.id ?? '',
        reason: '',
        remarks: '',
        items: [],
    });

    const applyFilters = (e?: FormEvent) => {
        e?.preventDefault();
        router.get(
            '/fleet/purchases',
            {
                search: search || undefined,
                store_id: storeId || undefined,
                supplier_party_id: supplierId || undefined,
                payment_status: payStatus || undefined,
            },
            { preserveState: true, replace: true },
        );
    };

    const submitCreate = (e: FormEvent) => {
        e.preventDefault();
        createForm.post(routes.store, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                setCreateOpen(false);
                createForm.reset();
            },
        });
    };

    const openPayDialog = (row: PurchaseRow) => {
        setPayingTarget(row);
        payForm.reset();
        payForm.clearErrors();
        payForm.setData({
            amount: row.raw_remaining_payable ?? '',
            payment_date: today,
            bank_cash_account_id: bankAccounts[0]?.id ?? '',
            reference: row.purchase_number,
            remark: `Vendor settlement for ${row.supplier_invoice_number}`,
        });
    };

    const submitPay = (e: FormEvent) => {
        e.preventDefault();
        if (!payingTarget) return;
        payForm.post(payingTarget.links.pay, {
            preserveScroll: true,
            onSuccess: () => setPayingTarget(null),
        });
    };

    const openReturnDialog = (row: PurchaseRow) => {
        const returnableLines = row.items.filter(
            (i) => Number.parseFloat(i.returnable_quantity) > 0,
        );
        setReturnTarget(row);
        returnForm.reset();
        returnForm.clearErrors();
        returnForm.setData({
            return_date: today,
            settlement_type: 'vendor_credit',
            bank_cash_account_id: bankAccounts[0]?.id ?? '',
            reason: '',
            remarks: '',
            items: returnableLines.map((it) => ({
                inventory_purchase_item_id: it.id,
                quantity: it.returnable_quantity,
            })),
        });
    };

    const submitReturn = (e: FormEvent) => {
        e.preventDefault();
        if (!returnTarget) return;

        const hasReturnQuantity = (item: { quantity: string }) =>
            Number.parseFloat(item.quantity) > 0;

        if (!returnForm.data.items.some(hasReturnQuantity)) {
            returnForm.setError(
                'items',
                'Enter a return quantity for at least one item.',
            );
            return;
        }

        returnForm.transform((data) => ({
            ...data,
            items: data.items.filter(hasReturnQuantity),
        }));
        returnForm.post(returnTarget.links.return, {
            preserveScroll: true,
            onSuccess: () => setReturnTarget(null),
        });
    };

    const previewSubtotal = createForm.data.items.reduce((acc, it) => {
        const q = Number.parseFloat(it.quantity) || 0;
        const r = Number.parseFloat(it.unit_rate) || 0;
        const d = Number.parseFloat(it.discount_amount) || 0;
        return acc + Math.max(0, q * r - d);
    }, 0);
    const headerDiscount =
        Number.parseFloat(createForm.data.discount_amount) || 0;
    const extraCharge =
        Number.parseFloat(createForm.data.additional_charges) || 0;
    const netTaxablePreview = Math.max(0, previewSubtotal - headerDiscount);
    const previewGst =
        createForm.data.gst_type === 'none'
            ? 0
            : createForm.data.items.reduce((acc, it) => {
                  const q = Number.parseFloat(it.quantity) || 0;
                  const r = Number.parseFloat(it.unit_rate) || 0;
                  const d = Number.parseFloat(it.discount_amount) || 0;
                  const lineNet = Math.max(0, q * r - d);
                  const ratio =
                      previewSubtotal > 0
                          ? netTaxablePreview / previewSubtotal
                          : 1;
                  const g = Number.parseFloat(it.gst_rate_percent) || 0;
                  return acc + (lineNet * ratio * g) / 100;
              }, 0);
    const previewTotal = netTaxablePreview + previewGst + extraCharge;

    return (
        <AppIndexPage>
            <Head title={`Purchases · ${branch.name}`} />

            {permissions.can_view_amounts &&
            vendorOutstanding.vendors.length > 0 ? (
                <div className="mb-3 grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <div className="rounded-lg border bg-card p-3">
                        <div className="text-xs text-muted-foreground">
                            Total Vendor Outstanding
                        </div>
                        <div className="mt-1 text-xl font-semibold">
                            {vendorOutstanding.total_balance_due !== null
                                ? formatAmount(
                                      vendorOutstanding.total_balance_due,
                                  )
                                : '—'}
                        </div>
                    </div>
                    <div className="rounded-lg border bg-card p-3 sm:col-span-2">
                        <div className="mb-1 text-xs font-medium text-muted-foreground">
                            Active Vendor Balances
                        </div>
                        <div className="flex flex-wrap gap-3 text-xs">
                            {vendorOutstanding.vendors.slice(0, 4).map((v) => (
                                <div
                                    key={v.vendor_party_id}
                                    className="rounded border bg-muted/30 px-2.5 py-1"
                                >
                                    <span className="font-medium">
                                        {v.vendor_name}
                                    </span>
                                    :{' '}
                                    <span className="font-mono font-semibold">
                                        {v.balance_due !== null
                                            ? formatAmount(v.balance_due)
                                            : '—'}
                                    </span>
                                </div>
                            ))}
                        </div>
                    </div>
                </div>
            ) : null}

            <AppIndexListCard
                title={
                    <span className="flex items-center gap-2">
                        <Receipt className="size-4" />
                        Purchases ({purchases.meta.total})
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
                        {permissions.can_purchase ? (
                            <Button
                                size="sm"
                                variant="primary"
                                onClick={() => setCreateOpen(true)}
                            >
                                <Plus className="mr-1.5 h-4 w-4" />
                                Record Purchase
                            </Button>
                        ) : null}
                    </div>
                }
            >
                <AppIndexFilters onSubmit={applyFilters}>
                    <div className="flex w-full flex-wrap items-end gap-3">
                        <div className="w-full space-y-1 sm:w-52">
                            <Label htmlFor="pur-q">Search</Label>
                            <Input
                                id="pur-q"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="PUR #, invoice #, vendor"
                                className="h-9 w-52"
                            />
                        </div>
                        <div>
                            <Label htmlFor="pur-store">Store</Label>
                            <select
                                id="pur-store"
                                className="mt-1 flex h-9 w-52 rounded-md border border-input bg-background px-3 text-sm"
                                value={storeId}
                                onChange={(e) => setStoreId(e.target.value)}
                            >
                                <option value="">All Stores</option>
                                {stores.map((s) => (
                                    <option key={s.id} value={s.id}>
                                        {s.store_code} · {s.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <Label htmlFor="pur-sup">Supplier</Label>
                            <select
                                id="pur-sup"
                                className="mt-1 flex h-9 w-52 rounded-md border border-input bg-background px-3 text-sm"
                                value={supplierId}
                                onChange={(e) => setSupplierId(e.target.value)}
                            >
                                <option value="">All Suppliers</option>
                                {suppliers.map((sup) => (
                                    <option key={sup.id} value={sup.id}>
                                        {sup.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <Label htmlFor="pur-pay">Payment Status</Label>
                            <select
                                id="pur-pay"
                                className="mt-1 flex h-9 w-52 rounded-md border border-input bg-background px-3 text-sm"
                                value={payStatus}
                                onChange={(e) => setPayStatus(e.target.value)}
                            >
                                <option value="">All</option>
                                {paymentStatuses.map((ps) => (
                                    <option key={ps.value} value={ps.value}>
                                        {ps.label}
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
                                        '/fleet/purchases',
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

                {purchases.data.length === 0 ? (
                    <div className="py-10 text-center text-sm text-muted-foreground">
                        No spare part purchases recorded yet.
                    </div>
                ) : (
                    <>
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-xs">
                                <thead className="border-b bg-muted/40 text-muted-foreground uppercase">
                                    <tr>
                                        <th className="px-3 py-2">
                                            Purchase / Date
                                        </th>
                                        <th className="px-3 py-2">
                                            Supplier / Invoice
                                        </th>
                                        <th className="px-3 py-2">Store</th>
                                        <th className="px-3 py-2">Items</th>
                                        <th className="px-3 py-2 text-right">
                                            Invoice Total
                                        </th>
                                        <th className="px-3 py-2 text-right">
                                            Balance Due
                                        </th>
                                        <th className="px-3 py-2">Status</th>
                                        <th className="px-3 py-2 text-right">
                                            Actions
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {purchases.data.map((row) => (
                                        <tr
                                            key={row.id}
                                            className="align-top hover:bg-muted/20"
                                        >
                                            <td className="px-3 py-2">
                                                <div className="font-mono font-semibold">
                                                    {row.purchase_number}
                                                </div>
                                                <div className="text-muted-foreground">
                                                    {formatDisplayDate(
                                                        row.receipt_date,
                                                    )}
                                                </div>
                                            </td>
                                            <td className="px-3 py-2">
                                                <div className="font-medium">
                                                    {row.supplier_name}
                                                </div>
                                                <div className="text-muted-foreground">
                                                    Inv:{' '}
                                                    {
                                                        row.supplier_invoice_number
                                                    }{' '}
                                                    (
                                                    {formatDisplayDate(
                                                        row.supplier_invoice_date,
                                                    )}
                                                    )
                                                </div>
                                                {row.attachments.map((att) =>
                                                    att.is_downloadable &&
                                                    att.download_url ? (
                                                        <a
                                                            key={att.id}
                                                            href={
                                                                att.download_url
                                                            }
                                                            className="mt-1 inline-flex items-center gap-1 text-[11px] text-primary hover:underline"
                                                        >
                                                            <Paperclip className="size-3" />
                                                            {att.original_name ??
                                                                'Invoice File'}
                                                        </a>
                                                    ) : null,
                                                )}
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.store_name}
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.items.map((it) => (
                                                    <div key={it.id}>
                                                        {it.part_code} ×{' '}
                                                        {it.quantity} {it.uom}
                                                        {Number.parseFloat(
                                                            it.returned_quantity,
                                                        ) > 0
                                                            ? ` (Ret ${it.returned_quantity})`
                                                            : ''}
                                                    </div>
                                                ))}
                                                {row.returns.length > 0 ? (
                                                    <div className="mt-1 text-[11px] text-amber-700">
                                                        {row.returns.length}{' '}
                                                        return(s) posted
                                                    </div>
                                                ) : null}
                                            </td>
                                            <td className="px-3 py-2 text-right font-mono">
                                                {permissions.can_view_amounts &&
                                                row.total_amount !== null
                                                    ? formatAmount(
                                                          row.total_amount,
                                                      )
                                                    : 'Restricted'}
                                            </td>
                                            <td className="px-3 py-2 text-right font-mono">
                                                {permissions.can_view_amounts &&
                                                row.remaining_payable !== null
                                                    ? formatAmount(
                                                          row.remaining_payable,
                                                      )
                                                    : 'Restricted'}
                                            </td>
                                            <td className="px-3 py-2">
                                                <div className="flex flex-col gap-1">
                                                    <Badge
                                                        variant={statusBadgeVariant(
                                                            row.status,
                                                        )}
                                                    >
                                                        {row.status}
                                                    </Badge>
                                                    <Badge variant="outline">
                                                        {
                                                            row.payment_status_label
                                                        }
                                                    </Badge>
                                                </div>
                                            </td>
                                            <td className="px-3 py-2 text-right">
                                                {permissions.can_purchase &&
                                                row.status === 'received' ? (
                                                    <div className="flex justify-end gap-1">
                                                        {row.raw_remaining_payable !==
                                                            null &&
                                                        Number.parseFloat(
                                                            row.raw_remaining_payable,
                                                        ) > 0 ? (
                                                            <Button
                                                                size="sm"
                                                                variant="outline"
                                                                onClick={() =>
                                                                    openPayDialog(
                                                                        row,
                                                                    )
                                                                }
                                                                title="Record Vendor Payment"
                                                            >
                                                                <CreditCard className="h-3.5 w-3.5" />
                                                            </Button>
                                                        ) : null}
                                                        <Button
                                                            size="sm"
                                                            variant="outline"
                                                            onClick={() =>
                                                                openReturnDialog(
                                                                    row,
                                                                )
                                                            }
                                                            title="Purchase Return"
                                                        >
                                                            <RotateCcw className="h-3.5 w-3.5" />
                                                        </Button>
                                                        {row.returns.length ===
                                                        0 ? (
                                                            <Button
                                                                size="sm"
                                                                variant="ghost"
                                                                onClick={() =>
                                                                    setCancelTarget(
                                                                        row,
                                                                    )
                                                                }
                                                                title="Cancel Purchase"
                                                            >
                                                                <XCircle className="h-3.5 w-3.5 text-destructive" />
                                                            </Button>
                                                        ) : null}
                                                    </div>
                                                ) : null}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <TablePagination
                            meta={purchases.meta}
                            baseUrl="/fleet/purchases"
                            query={{
                                search: filters.search || undefined,
                                store_id: filters.store_id || undefined,
                                supplier_party_id:
                                    filters.supplier_party_id || undefined,
                                payment_status:
                                    filters.payment_status || undefined,
                            }}
                        />
                    </>
                )}
            </AppIndexListCard>

            <Dialog open={createOpen} onOpenChange={setCreateOpen}>
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-3xl">
                    <DialogHeader>
                        <DialogTitle>Record Spare Parts Purchase</DialogTitle>
                        <DialogDescription>
                            Updates store stock ledger, weighted-average cost,
                            and vendor outstanding atomically.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitCreate} className="space-y-4">
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                            <div>
                                <Label required>Receiving Store</Label>
                                <select
                                    className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    value={createForm.data.store_id}
                                    onChange={(e) =>
                                        createForm.setData(
                                            'store_id',
                                            e.target.value,
                                        )
                                    }
                                    required
                                >
                                    {stores.map((s) => (
                                        <option key={s.id} value={s.id}>
                                            {s.store_code} · {s.name}
                                        </option>
                                    ))}
                                </select>
                                <InputError
                                    message={createForm.errors.store_id}
                                />
                            </div>
                            <div>
                                <Label required>Supplier</Label>
                                <select
                                    className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    value={createForm.data.supplier_party_id}
                                    onChange={(e) =>
                                        createForm.setData(
                                            'supplier_party_id',
                                            e.target.value,
                                        )
                                    }
                                    required
                                >
                                    {suppliers.map((sup) => (
                                        <option key={sup.id} value={sup.id}>
                                            {sup.name}
                                        </option>
                                    ))}
                                </select>
                                <InputError
                                    message={
                                        createForm.errors.supplier_party_id
                                    }
                                />
                            </div>
                            <div>
                                <Label required>Supplier Invoice #</Label>
                                <Input
                                    value={
                                        createForm.data.supplier_invoice_number
                                    }
                                    onChange={(e) =>
                                        createForm.setData(
                                            'supplier_invoice_number',
                                            e.target.value,
                                        )
                                    }
                                    required
                                />
                                <InputError
                                    message={
                                        createForm.errors
                                            .supplier_invoice_number
                                    }
                                />
                            </div>
                            <div>
                                <Label required>Invoice Date</Label>
                                <Input
                                    type="date"
                                    value={
                                        createForm.data.supplier_invoice_date
                                    }
                                    onChange={(e) =>
                                        createForm.setData(
                                            'supplier_invoice_date',
                                            e.target.value,
                                        )
                                    }
                                    required
                                />
                            </div>
                            <div>
                                <Label required>Store Receipt Date</Label>
                                <Input
                                    type="date"
                                    value={createForm.data.receipt_date}
                                    onChange={(e) =>
                                        createForm.setData(
                                            'receipt_date',
                                            e.target.value,
                                        )
                                    }
                                    required
                                />
                            </div>
                            <div>
                                <Label>GST Treatment</Label>
                                <select
                                    className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    value={createForm.data.gst_type}
                                    onChange={(e) =>
                                        createForm.setData(
                                            'gst_type',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {gstTypes.map((gt) => (
                                        <option key={gt.value} value={gt.value}>
                                            {gt.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>

                        <div className="space-y-2 rounded-md border p-3">
                            <div className="flex items-center justify-between">
                                <Label required>Line Items</Label>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        createForm.setData('items', [
                                            ...createForm.data.items,
                                            {
                                                spare_part_id:
                                                    parts[0]?.id ?? '',
                                                quantity: '1',
                                                unit_rate: '0',
                                                discount_amount: '0',
                                                gst_rate_percent:
                                                    parts[0]
                                                        ?.gst_rate_percent ??
                                                    '18',
                                                warranty_months: '',
                                                remarks: '',
                                            },
                                        ])
                                    }
                                >
                                    <Plus className="mr-1 h-3.5 w-3.5" /> Add
                                    Line
                                </Button>
                            </div>
                            {createForm.data.items.map((item, idx) => (
                                <div
                                    key={idx}
                                    className="grid grid-cols-12 items-end gap-2"
                                >
                                    <div className="col-span-4">
                                        <Label required className="text-xs">
                                            Part
                                        </Label>
                                        <select
                                            className="flex h-8 w-full rounded-md border border-input bg-background px-2 text-xs"
                                            value={item.spare_part_id}
                                            onChange={(e) => {
                                                const part = parts.find(
                                                    (p) =>
                                                        p.id === e.target.value,
                                                );
                                                const next = [
                                                    ...createForm.data.items,
                                                ];
                                                next[idx] = {
                                                    ...next[idx],
                                                    spare_part_id:
                                                        e.target.value,
                                                    gst_rate_percent:
                                                        part?.gst_rate_percent ??
                                                        next[idx]
                                                            .gst_rate_percent,
                                                };
                                                createForm.setData(
                                                    'items',
                                                    next,
                                                );
                                            }}
                                        >
                                            {parts.map((p) => (
                                                <option key={p.id} value={p.id}>
                                                    {p.part_code} · {p.name}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <div className="col-span-2">
                                        <Label
                                            className="text-xs"
                                            htmlFor={`purchase-qty-${idx}`}
                                        >
                                            Qty
                                        </Label>
                                        <NumericInput
                                            id={`purchase-qty-${idx}`}
                                            decimals={3}
                                            className="h-8 text-xs"
                                            value={item.quantity}
                                            onChange={(value) => {
                                                const next = [
                                                    ...createForm.data.items,
                                                ];
                                                next[idx] = {
                                                    ...next[idx],
                                                    quantity: value,
                                                };
                                                createForm.setData(
                                                    'items',
                                                    next,
                                                );
                                            }}
                                            required
                                            data-testid={
                                                idx === 0
                                                    ? 'purchase-line-qty'
                                                    : undefined
                                            }
                                            aria-label={`Purchase quantity line ${idx + 1}`}
                                        />
                                    </div>
                                    <div className="col-span-2">
                                        <Label
                                            className="text-xs"
                                            htmlFor={`purchase-rate-${idx}`}
                                        >
                                            Rate
                                        </Label>
                                        <NumericInput
                                            id={`purchase-rate-${idx}`}
                                            decimals={2}
                                            className="h-8 text-xs"
                                            value={item.unit_rate}
                                            onChange={(value) => {
                                                const next = [
                                                    ...createForm.data.items,
                                                ];
                                                next[idx] = {
                                                    ...next[idx],
                                                    unit_rate: value,
                                                };
                                                createForm.setData(
                                                    'items',
                                                    next,
                                                );
                                            }}
                                            required
                                            data-testid={
                                                idx === 0
                                                    ? 'purchase-line-rate'
                                                    : undefined
                                            }
                                            aria-label={`Purchase rate line ${idx + 1}`}
                                        />
                                    </div>
                                    <div className="col-span-2">
                                        <Label className="text-xs">GST %</Label>
                                        <NumericInput
                                            decimals={2}
                                            className="h-8 text-xs"
                                            value={item.gst_rate_percent}
                                            onChange={(value) => {
                                                const next = [
                                                    ...createForm.data.items,
                                                ];
                                                next[idx] = {
                                                    ...next[idx],
                                                    gst_rate_percent: value,
                                                };
                                                createForm.setData(
                                                    'items',
                                                    next,
                                                );
                                            }}
                                        />
                                    </div>
                                    <div className="col-span-1">
                                        <Label className="text-xs">
                                            Warr(m)
                                        </Label>
                                        <NumericInput
                                            integer
                                            min={0}
                                            className="h-8 text-xs"
                                            value={item.warranty_months}
                                            onChange={(value) => {
                                                const next = [
                                                    ...createForm.data.items,
                                                ];
                                                next[idx] = {
                                                    ...next[idx],
                                                    warranty_months: value,
                                                };
                                                createForm.setData(
                                                    'items',
                                                    next,
                                                );
                                            }}
                                        />
                                    </div>
                                    <div className="col-span-1 text-right">
                                        {createForm.data.items.length > 1 ? (
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="ghost"
                                                onClick={() =>
                                                    createForm.setData(
                                                        'items',
                                                        createForm.data.items.filter(
                                                            (_, i) => i !== idx,
                                                        ),
                                                    )
                                                }
                                            >
                                                <Trash2 className="h-3.5 w-3.5 text-destructive" />
                                            </Button>
                                        ) : null}
                                    </div>
                                </div>
                            ))}
                        </div>

                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-4">
                            <div>
                                <Label>Header Discount</Label>
                                <NumericInput
                                    decimals={2}
                                    value={createForm.data.discount_amount}
                                    onChange={(value) =>
                                        createForm.setData(
                                            'discount_amount',
                                            value,
                                        )
                                    }
                                />
                            </div>
                            <div>
                                <Label>Freight / Extra Charges</Label>
                                <NumericInput
                                    decimals={2}
                                    value={createForm.data.additional_charges}
                                    onChange={(value) =>
                                        createForm.setData(
                                            'additional_charges',
                                            value,
                                        )
                                    }
                                />
                            </div>
                            <div>
                                <Label>Payment Status</Label>
                                <select
                                    className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    value={createForm.data.payment_status}
                                    onChange={(e) =>
                                        createForm.setData(
                                            'payment_status',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {paymentStatuses.map((ps) => (
                                        <option key={ps.value} value={ps.value}>
                                            {ps.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            {createForm.data.payment_status !== 'credit' ? (
                                <div>
                                    <Label required>Bank / Cash Account</Label>
                                    <select
                                        className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                        value={
                                            createForm.data.bank_cash_account_id
                                        }
                                        onChange={(e) =>
                                            createForm.setData(
                                                'bank_cash_account_id',
                                                e.target.value,
                                            )
                                        }
                                        required
                                    >
                                        {bankAccounts.map((b) => (
                                            <option key={b.id} value={b.id}>
                                                {b.name} ({b.account_kind})
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            ) : (
                                <div className="flex flex-col justify-end rounded bg-muted/40 p-2 text-xs">
                                    <span>Estimated Invoice Total</span>
                                    <span className="font-mono text-sm font-semibold">
                                        {formatAmount(previewTotal.toFixed(2))}
                                    </span>
                                </div>
                            )}
                            {createForm.data.payment_status === 'partial' ? (
                                <div>
                                    <Label required>Paid Amount</Label>
                                    <NumericInput
                                        decimals={2}
                                        value={createForm.data.paid_amount}
                                        onChange={(value) =>
                                            createForm.setData(
                                                'paid_amount',
                                                value,
                                            )
                                        }
                                        required
                                    />
                                    <InputError
                                        message={createForm.errors.paid_amount}
                                    />
                                </div>
                            ) : null}
                            <div className="sm:col-span-2">
                                <Label>
                                    Supporting Supplier Invoice (PDF/Image)
                                </Label>
                                <Input
                                    type="file"
                                    accept=".pdf,.jpg,.jpeg,.png,.webp"
                                    onChange={(e) =>
                                        createForm.setData(
                                            'invoice_file',
                                            e.target.files?.[0] ?? null,
                                        )
                                    }
                                />
                            </div>
                            <div className="sm:col-span-2">
                                <Label>Remarks</Label>
                                <Input
                                    value={createForm.data.remarks}
                                    onChange={(e) =>
                                        createForm.setData(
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
                                onClick={() => setCreateOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                disabled={createForm.processing}
                            >
                                Receive Into Stock
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={payingTarget !== null}
                onOpenChange={(o) => !o && setPayingTarget(null)}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            Vendor Payment · {payingTarget?.purchase_number}
                        </DialogTitle>
                        <DialogDescription>
                            Supplier: {payingTarget?.supplier_name} · Inv{' '}
                            {payingTarget?.supplier_invoice_number}
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitPay} className="space-y-3">
                        <div>
                            <Label required>Payment Date</Label>
                            <Input
                                type="date"
                                value={payForm.data.payment_date}
                                onChange={(e) =>
                                    payForm.setData(
                                        'payment_date',
                                        e.target.value,
                                    )
                                }
                                required
                            />
                        </div>
                        <div>
                            <Label required>Bank / Cash Account</Label>
                            <select
                                className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                value={payForm.data.bank_cash_account_id}
                                onChange={(e) =>
                                    payForm.setData(
                                        'bank_cash_account_id',
                                        e.target.value,
                                    )
                                }
                                required
                            >
                                {bankAccounts.map((b) => (
                                    <option key={b.id} value={b.id}>
                                        {b.name} ({b.account_kind})
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <Label required>Amount</Label>
                            <NumericInput
                                decimals={2}
                                value={payForm.data.amount}
                                onChange={(value) =>
                                    payForm.setData('amount', value)
                                }
                                required
                            />
                            <InputError message={payForm.errors.amount} />
                        </div>
                        <div>
                            <Label>Remark</Label>
                            <Input
                                value={payForm.data.remark}
                                onChange={(e) =>
                                    payForm.setData('remark', e.target.value)
                                }
                            />
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setPayingTarget(null)}
                            >
                                Cancel
                            </Button>
                            <Button type="submit" disabled={payForm.processing}>
                                Record Payment
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={returnTarget !== null}
                onOpenChange={(o) => !o && setReturnTarget(null)}
            >
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>
                            Purchase Return · {returnTarget?.purchase_number}
                        </DialogTitle>
                        <DialogDescription>
                            Deducts returned stock at original acquisition cost
                            and adjusts GST/vendor balance.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitReturn} className="space-y-3">
                        <div className="grid grid-cols-2 gap-3">
                            <div>
                                <Label required>Return Date</Label>
                                <Input
                                    type="date"
                                    value={returnForm.data.return_date}
                                    onChange={(e) =>
                                        returnForm.setData(
                                            'return_date',
                                            e.target.value,
                                        )
                                    }
                                    required
                                />
                            </div>
                            <div>
                                <Label>Settlement Type</Label>
                                <select
                                    className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    value={returnForm.data.settlement_type}
                                    onChange={(e) =>
                                        returnForm.setData(
                                            'settlement_type',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {returnSettlementTypes.map((st) => (
                                        <option key={st.value} value={st.value}>
                                            {st.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>
                        {returnForm.data.settlement_type !== 'vendor_credit' ? (
                            <div>
                                <Label required>Refund Bank/Cash Account</Label>
                                <select
                                    className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    value={returnForm.data.bank_cash_account_id}
                                    onChange={(e) =>
                                        returnForm.setData(
                                            'bank_cash_account_id',
                                            e.target.value,
                                        )
                                    }
                                    required
                                >
                                    {bankAccounts.map((b) => (
                                        <option key={b.id} value={b.id}>
                                            {b.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        ) : null}
                        <div>
                            <Label required>Return Reason</Label>
                            <Input
                                value={returnForm.data.reason}
                                onChange={(e) =>
                                    returnForm.setData('reason', e.target.value)
                                }
                                placeholder="e.g., Damaged items / wrong part"
                                required
                            />
                            <InputError message={returnForm.errors.reason} />
                        </div>
                        <div className="space-y-2 rounded border p-2.5">
                            <Label required>Return Quantity</Label>
                            <p className="text-xs text-muted-foreground">
                                Set 0 for items you are not returning.
                            </p>
                            {returnTarget?.items.map((it) => {
                                const formIdx = returnForm.data.items.findIndex(
                                    (x) =>
                                        x.inventory_purchase_item_id === it.id,
                                );
                                if (formIdx === -1) return null;
                                return (
                                    <div
                                        key={it.id}
                                        className="flex items-center justify-between gap-2 text-xs"
                                    >
                                        <div>
                                            <span className="font-medium">
                                                {it.part_code}
                                            </span>{' '}
                                            (Returnable:{' '}
                                            {it.returnable_quantity})
                                        </div>
                                        <NumericInput
                                            decimals={3}
                                            min={0}
                                            max={Number(it.returnable_quantity)}
                                            className="h-8 w-28 text-xs"
                                            value={
                                                returnForm.data.items[formIdx]
                                                    ?.quantity ?? '0'
                                            }
                                            onChange={(value) => {
                                                const next = [
                                                    ...returnForm.data.items,
                                                ];
                                                next[formIdx] = {
                                                    ...next[formIdx],
                                                    quantity: value,
                                                };
                                                returnForm.setData(
                                                    'items',
                                                    next,
                                                );
                                            }}
                                        />
                                    </div>
                                );
                            })}
                            <InputError message={returnForm.errors.items} />
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setReturnTarget(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                disabled={returnForm.processing}
                            >
                                Post Return
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <MasterAuditRemarkDialog
                open={cancelTarget !== null}
                onOpenChange={(o) => !o && setCancelTarget(null)}
                title={`Cancel Purchase ${cancelTarget?.purchase_number ?? ''}`}
                description="Reverses received stock movements and clears linked initial payments."
                tone="cancel"
                onConfirm={(remark) => {
                    if (!cancelTarget) return;
                    router.post(
                        cancelTarget.links.cancel,
                        { remark },
                        {
                            preserveScroll: true,
                            onSuccess: () => setCancelTarget(null),
                        },
                    );
                }}
                confirmLabel="Cancel Purchase"
            />
        </AppIndexPage>
    );
}
