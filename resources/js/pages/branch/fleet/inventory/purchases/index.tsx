import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    CreditCard,
    Download,
    Paperclip,
    Eye,
    Pencil,
    Plus,
    Printer,
    Receipt,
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
    supplier_invoice_number: string | null;
    supplier_invoice_date: string | null;
    receipt_date: string;
    store_id: string;
    store_name: string;
    asset_categories: string[];
    gst_type: string;
    gst_type_label: string;
    subtotal_amount: string | null;
    discount_amount: string | null;
    gst_amount: string | null;
    taxable_amount: string | null;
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
        show: string;
        edit: string;
        print: string;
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
        asset_category: string;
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
    assetCategories: SelectOption[];
    paymentStatuses: SelectOption[];
    returnSettlementTypes: SelectOption[];
    routes: {
        create: string;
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
        suppliers,
        bankAccounts,
        assetCategories,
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
    const [assetCategory, setAssetCategory] = useState(
        filters.asset_category ?? '',
    );
    const [fromDate, setFromDate] = useState(filters.from_date ?? '');
    const [toDate, setToDate] = useState(filters.to_date ?? '');
    const [payingTarget, setPayingTarget] = useState<PurchaseRow | null>(null);
    const [returnTarget, setReturnTarget] = useState<PurchaseRow | null>(null);
    const [cancelTarget, setCancelTarget] = useState<PurchaseRow | null>(null);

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
                asset_category: assetCategory || undefined,
                from_date: fromDate || undefined,
                to_date: toDate || undefined,
            },
            { preserveState: true, replace: true },
        );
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
        returnForm.post(returnTarget.links.return, {
            preserveScroll: true,
            onSuccess: () => setReturnTarget(null),
        });
    };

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
                            <Button asChild size="sm" variant="primary">
                                <Link href={routes.create}>
                                    <Plus className="mr-1.5 h-4 w-4" />
                                    Create Purchase
                                </Link>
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
                            <Label htmlFor="pur-cat">Asset Category</Label>
                            <select
                                id="pur-cat"
                                className="mt-1 flex h-9 w-52 rounded-md border border-input bg-background px-3 text-sm"
                                value={assetCategory}
                                onChange={(e) =>
                                    setAssetCategory(e.target.value)
                                }
                            >
                                <option value="">All Categories</option>
                                {assetCategories.map((category) => (
                                    <option
                                        key={category.value}
                                        value={category.value}
                                    >
                                        {category.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <Label htmlFor="pur-from">From Date</Label>
                            <Input
                                id="pur-from"
                                type="date"
                                value={fromDate}
                                onChange={(e) => setFromDate(e.target.value)}
                                className="h-9 w-40"
                            />
                        </div>
                        <div>
                            <Label htmlFor="pur-to">To Date</Label>
                            <Input
                                id="pur-to"
                                type="date"
                                value={toDate}
                                onChange={(e) => setToDate(e.target.value)}
                                className="h-9 w-40"
                            />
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
                        <div className="flex items-end gap-2">
                            <Button type="submit" size="sm" variant="secondary">
                                Filter
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                onClick={() =>
                                    router.get(
                                        '/fleet/purchases',
                                        {},
                                        { replace: true },
                                    )
                                }
                            >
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
                                        <th className="px-3 py-2">Category</th>
                                        <th className="px-3 py-2 text-right">
                                            Taxable
                                        </th>
                                        <th className="px-3 py-2 text-right">
                                            GST
                                        </th>
                                        <th className="px-3 py-2 text-right">
                                            Invoice Total
                                        </th>
                                        <th className="px-3 py-2 text-right">
                                            Paid
                                        </th>
                                        <th className="px-3 py-2 text-right">
                                            Outstanding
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
                                                {(row.asset_categories ?? [])
                                                    .join(', ')
                                                    .replaceAll('_', ' ') ||
                                                    '—'}
                                            </td>
                                            <td className="px-3 py-2 text-right font-mono">
                                                {permissions.can_view_amounts &&
                                                row.taxable_amount !== null
                                                    ? formatAmount(
                                                          row.taxable_amount,
                                                      )
                                                    : 'Restricted'}
                                            </td>
                                            <td className="px-3 py-2 text-right font-mono">
                                                {permissions.can_view_amounts &&
                                                row.gst_amount !== null
                                                    ? formatAmount(
                                                          row.gst_amount,
                                                      )
                                                    : 'Restricted'}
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
                                                row.paid_amount !== null
                                                    ? formatAmount(
                                                          row.paid_amount,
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
                                                <div className="flex justify-end gap-1">
                                                    <Button
                                                        asChild
                                                        size="sm"
                                                        variant="ghost"
                                                    >
                                                        <Link
                                                            href={
                                                                row.links.show
                                                            }
                                                            title="View"
                                                        >
                                                            <Eye className="h-3.5 w-3.5" />
                                                        </Link>
                                                    </Button>
                                                    {permissions.can_purchase &&
                                                    row.status ===
                                                        'received' ? (
                                                        <Button
                                                            asChild
                                                            size="sm"
                                                            variant="ghost"
                                                        >
                                                            <Link
                                                                href={
                                                                    row.links
                                                                        .edit
                                                                }
                                                                title="Edit"
                                                            >
                                                                <Pencil className="h-3.5 w-3.5" />
                                                            </Link>
                                                        </Button>
                                                    ) : null}
                                                    <Button
                                                        asChild
                                                        size="sm"
                                                        variant="ghost"
                                                    >
                                                        <Link
                                                            href={
                                                                row.links.print
                                                            }
                                                            title="Print"
                                                        >
                                                            <Printer className="h-3.5 w-3.5" />
                                                        </Link>
                                                    </Button>
                                                    {permissions.can_purchase &&
                                                    row.status ===
                                                        'received' ? (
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
                                                            {row.returns
                                                                .length ===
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
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <div className="p-3">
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
                        </div>
                    </>
                )}
            </AppIndexListCard>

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
                            <Label>Payment Date *</Label>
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
                            <Label>Bank / Cash Account *</Label>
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
                            <Label>Amount *</Label>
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
                                <Label>Return Date *</Label>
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
                                <Label>Refund Bank/Cash Account *</Label>
                                <select
                                    className="mt-1 flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    value={returnForm.data.bank_cash_account_id}
                                    onChange={(e) =>
                                        returnForm.setData(
                                            'bank_cash_account_id',
                                            e.target.value,
                                        )
                                    }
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
                            <Label>Return Reason *</Label>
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
