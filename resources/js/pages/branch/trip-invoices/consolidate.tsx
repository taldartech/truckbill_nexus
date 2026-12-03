import { Head, Link, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import {
    errorMessages,
    useConfirmationVisit,
} from '@/components/form-confirmation/use-confirmation-visit';
import { TripInvoiceConfirmationDialog } from '@/components/invoices/trip/trip-invoice-confirmation-dialog';
import type { TripInvoiceCharge } from '@/components/invoices/trip/use-trip-invoice-preview';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatAmount } from '@/lib/display-format';

type Eligible = {
    id: string;
    lr_number: string;
    lr_date?: string | null;
    freight_total: string | null;
    billing_customer_name: string | null;
    billing_customer_party_id?: string | null;
};

type Props = {
    preselectedLrIds?: string[];
    customerOptions?: Array<{ id: string; name: string }>;
    eligibleReceipts: Eligible[];
    chargeTypeOptions?: Array<{ value: string; label: string }>;
    particularsOptions: Array<{ value: string; label: string }>;
    previewUrl: string;
    filters?: { billing_customer_party_id?: string | null };
    permissions?: { can_view_freight?: boolean };
    sampleBanner?: string | null;
};

function todayIsoLocal(): string {
    const now = new Date();
    const y = now.getFullYear();
    const m = String(now.getMonth() + 1).padStart(2, '0');
    const d = String(now.getDate()).padStart(2, '0');

    return `${y}-${m}-${d}`;
}

export default function TripInvoiceConsolidate({
    preselectedLrIds = [],
    customerOptions = [],
    eligibleReceipts,
    chargeTypeOptions = [],
    particularsOptions,
    previewUrl,
    filters,
    permissions,
    sampleBanner,
}: Props) {
    const mayViewFreight = permissions?.can_view_freight !== false;
    const visit = useConfirmationVisit();
    const [customerId, setCustomerId] = useState(
        filters?.billing_customer_party_id ?? '',
    );
    const [selected, setSelected] = useState<string[]>(() =>
        preselectedLrIds.filter((id) =>
            eligibleReceipts.some((lr) => lr.id === id),
        ),
    );
    const [invoiceDate, setInvoiceDate] = useState(todayIsoLocal());
    const [particularsMode, setParticularsMode] = useState(
        particularsOptions.find((option) => option.value === 'combined_freight')
            ?.value ??
            particularsOptions[0]?.value ??
            'combined_freight',
    );
    const [charges, setCharges] = useState<TripInvoiceCharge[]>([]);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [clientErrors, setClientErrors] = useState<Record<string, string>>(
        {},
    );

    const visibleReceipts = useMemo(() => {
        if (!customerId) {
            return eligibleReceipts;
        }

        return eligibleReceipts.filter(
            (lr) => lr.billing_customer_party_id === customerId,
        );
    }, [eligibleReceipts, customerId]);

    const selectedTotal = useMemo(() => {
        const selectedSet = new Set(selected);

        return visibleReceipts
            .filter((lr) => selectedSet.has(lr.id))
            .reduce((sum, lr) => sum + Number(lr.freight_total ?? 0), 0)
            .toFixed(2);
    }, [visibleReceipts, selected]);

    const particularsLabel =
        particularsOptions.find((option) => option.value === particularsMode)
            ?.label ?? particularsMode;
    const errors = { ...visit.errors, ...clientErrors };
    const chargeRows = charges.filter(
        (charge) =>
            charge.charge_type !== '' &&
            charge.description.trim() !== '' &&
            charge.amount !== '',
    );

    const toggle = (id: string) => {
        setSelected((prev) =>
            prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id],
        );
    };

    const allVisibleSelected =
        visibleReceipts.length > 0 &&
        visibleReceipts.every((lr) => selected.includes(lr.id));

    const review = () => {
        const missing: Record<string, string> = {};
        if (selected.length < 2) {
            missing.lorry_receipt_ids =
                'Select at least two Lorry Receipts for a consolidated invoice.';
        }
        if (invoiceDate === '') {
            missing.invoice_date = 'Enter the Invoice Date.';
        }
        setClientErrors(missing);
        if (Object.keys(missing).length > 0) {
            return;
        }
        visit.clearErrors();
        setConfirmOpen(true);
    };

    const confirm = () => {
        visit.submit(
            'post',
            '/trip-invoices/consolidated',
            {
                lorry_receipt_ids: selected,
                invoice_date: invoiceDate,
                particulars_mode: particularsMode,
                charges: chargeRows,
            },
            { onSuccess: () => setConfirmOpen(false) },
        );
    };

    return (
        <>
            <Head title="Consolidated Invoice" />
            <PageShell width="form" title="Consolidated OwnFleet Invoice">
                {sampleBanner ? (
                    <p className="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                        {sampleBanner}
                    </p>
                ) : null}
                <div className="flex w-full flex-col gap-4">
                    {errorMessages(errors).length > 0 && !confirmOpen ? (
                        <ul className="list-disc space-y-1 rounded-md border border-destructive/40 bg-destructive/5 px-3 py-2 text-sm text-destructive">
                            {errorMessages(errors).map((message) => (
                                <li key={message}>{message}</li>
                            ))}
                        </ul>
                    ) : null}

                    {customerOptions.length > 0 ? (
                        <div className="flex flex-col gap-1.5">
                            <Label htmlFor="consolidate_customer_filter">
                                Filter by Customer
                            </Label>
                            <select
                                id="consolidate_customer_filter"
                                className="h-9 rounded-md border px-2 py-1 text-sm"
                                value={customerId}
                                onChange={(e) => {
                                    const nextCustomer = e.target.value;
                                    setCustomerId(nextCustomer);
                                    router.get(
                                        '/trip-invoices/consolidate',
                                        nextCustomer
                                            ? {
                                                  billing_customer_party_id:
                                                      nextCustomer,
                                              }
                                            : {},
                                        {
                                            preserveState: true,
                                            preserveScroll: true,
                                            replace: true,
                                        },
                                    );
                                    if (nextCustomer) {
                                        setSelected((prev) =>
                                            prev.filter((id) =>
                                                eligibleReceipts.some(
                                                    (lr) =>
                                                        lr.id === id &&
                                                        lr.billing_customer_party_id ===
                                                            nextCustomer,
                                                ),
                                            ),
                                        );
                                    }
                                }}
                            >
                                <option value="">
                                    All customers with eligible Bilties
                                </option>
                                {customerOptions.map((cust) => (
                                    <option key={cust.id} value={cust.id}>
                                        {cust.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                    ) : null}

                    <div className="space-y-2 rounded-lg border p-3">
                        <div className="flex flex-wrap items-center justify-between gap-2 border-b pb-2 text-xs text-slate-600">
                            <span>
                                {selected.length} selected
                                {mayViewFreight && selected.length > 0
                                    ? ` · Freight ${formatAmount(selectedTotal)}`
                                    : ''}
                            </span>
                            {visibleReceipts.length > 0 ? (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    onClick={() =>
                                        setSelected(
                                            allVisibleSelected
                                                ? []
                                                : visibleReceipts.map(
                                                      (lr) => lr.id,
                                                  ),
                                        )
                                    }
                                >
                                    {allVisibleSelected
                                        ? 'Clear all'
                                        : 'Select all'}
                                </Button>
                            ) : null}
                        </div>
                        {visibleReceipts.length === 0 ? (
                            <p className="py-3 text-center text-sm text-muted-foreground">
                                No unbilled completed OwnFleet Bilties found.
                            </p>
                        ) : (
                            visibleReceipts.map((lr) => (
                                <label
                                    key={lr.id}
                                    className="flex cursor-pointer items-center gap-2 text-sm"
                                >
                                    <input
                                        type="checkbox"
                                        checked={selected.includes(lr.id)}
                                        onChange={() => toggle(lr.id)}
                                    />
                                    <span>
                                        {lr.lr_number} —{' '}
                                        {lr.billing_customer_name ?? '—'}
                                        {lr.lr_date ? ` (${lr.lr_date})` : ''}
                                        {mayViewFreight && lr.freight_total
                                            ? ` · ${formatAmount(lr.freight_total)}`
                                            : ''}
                                    </span>
                                </label>
                            ))
                        )}
                        {errors.lorry_receipt_ids ? (
                            <p className="text-xs text-destructive">
                                {errors.lorry_receipt_ids}
                            </p>
                        ) : null}
                    </div>

                    <div className="grid gap-4 md:grid-cols-2">
                        <div className="flex flex-col gap-1.5">
                            <Label htmlFor="consolidate_invoice_date">
                                Invoice date
                            </Label>
                            <Input
                                id="consolidate_invoice_date"
                                type="date"
                                name="invoice_date"
                                value={invoiceDate}
                                onChange={(e) => setInvoiceDate(e.target.value)}
                            />
                        </div>
                        <div className="flex flex-col gap-1.5">
                            <Label htmlFor="particulars_mode">
                                Particulars
                            </Label>
                            <select
                                id="particulars_mode"
                                name="particulars_mode"
                                className="rounded-md border px-2 py-1 text-sm"
                                value={particularsMode}
                                onChange={(e) =>
                                    setParticularsMode(e.target.value)
                                }
                            >
                                {particularsOptions.map((opt) => (
                                    <option key={opt.value} value={opt.value}>
                                        {opt.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </div>

                    {charges.map((charge, index) => (
                        <div
                            key={index}
                            className="grid gap-2 rounded border p-3 md:grid-cols-[1fr_1.5fr_1fr_auto]"
                        >
                            <select
                                value={charge.charge_type}
                                onChange={(e) =>
                                    setCharges((prev) =>
                                        prev.map((row, idx) =>
                                            idx === index
                                                ? {
                                                      ...row,
                                                      charge_type:
                                                          e.target.value,
                                                  }
                                                : row,
                                        ),
                                    )
                                }
                                className="rounded-md border px-2 py-1 text-sm"
                            >
                                {chargeTypeOptions.map((opt) => (
                                    <option key={opt.value} value={opt.value}>
                                        {opt.label}
                                    </option>
                                ))}
                            </select>
                            <input
                                placeholder="Description"
                                value={charge.description}
                                onChange={(e) =>
                                    setCharges((prev) =>
                                        prev.map((row, idx) =>
                                            idx === index
                                                ? {
                                                      ...row,
                                                      description:
                                                          e.target.value,
                                                  }
                                                : row,
                                        ),
                                    )
                                }
                                className="rounded-md border px-2 py-1 text-sm"
                            />
                            <input
                                type="number"
                                step="0.01"
                                min="0.01"
                                placeholder="Amount"
                                value={charge.amount}
                                onChange={(e) =>
                                    setCharges((prev) =>
                                        prev.map((row, idx) =>
                                            idx === index
                                                ? {
                                                      ...row,
                                                      amount: e.target.value,
                                                  }
                                                : row,
                                        ),
                                    )
                                }
                                className="rounded-md border px-2 py-1 text-sm"
                            />
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                onClick={() =>
                                    setCharges((prev) =>
                                        prev.filter((_, idx) => idx !== index),
                                    )
                                }
                            >
                                Remove
                            </Button>
                        </div>
                    ))}

                    {chargeTypeOptions.length > 0 ? (
                        <div>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() =>
                                    setCharges((prev) => [
                                        ...prev,
                                        {
                                            charge_type:
                                                chargeTypeOptions[0]?.value ??
                                                'other',
                                            description: '',
                                            amount: '',
                                        },
                                    ])
                                }
                            >
                                Add charge
                            </Button>
                        </div>
                    ) : null}

                    <div className="flex gap-2">
                        <Button
                            type="button"
                            disabled={selected.length < 2}
                            onClick={review}
                        >
                            Review consolidated invoice
                        </Button>
                        <Button asChild variant="ghost">
                            <Link href="/trip-invoices">Back</Link>
                        </Button>
                    </div>
                </div>
            </PageShell>

            {confirmOpen ? (
                <TripInvoiceConfirmationDialog
                    open={confirmOpen}
                    onOpenChange={setConfirmOpen}
                    previewUrl={previewUrl}
                    request={{
                        lorry_receipt_ids: selected,
                        charges: chargeRows,
                    }}
                    invoiceType="consolidated"
                    invoiceDate={invoiceDate}
                    particularsLabel={particularsLabel}
                    canViewFreight={mayViewFreight}
                    processing={visit.processing}
                    errors={visit.errors}
                    onConfirm={confirm}
                />
            ) : null}
        </>
    );
}
