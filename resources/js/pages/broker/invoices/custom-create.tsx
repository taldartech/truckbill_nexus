import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { CreateFormDraftClearButton } from '@/components/create-form-draft-actions';
import { InvoiceConfirmationDialog } from '@/components/broker/invoice-confirmation-dialog';
import { ConfirmationSummaryCards } from '@/components/form-confirmation/confirmation-financials';
import type { ConfirmationInfoItem } from '@/components/form-confirmation/confirmation-layout';
import InputError from '@/components/input-error';
import { SearchablePartySelect } from '@/components/searchable-party-select';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import {
    LrfPage,
    LrfSection,
} from '@/pages/branch/lorry-receipts/lr-form-sections';
import { formatDisplayDate, todayIsoDate } from '@/lib/dates';
import { CREATE_FORM_KEYS } from '@/lib/create-form-draft';
import { formatRate } from '@/lib/display-format';
import {
    useCreateFormDraftAutosave,
    useRestoredCreateFormDraft,
} from '@/hooks/use-create-form-draft';

type Props = {
    billingCustomers: Array<{ id: string; name: string }>;
    creditDays?: number;
    typeOptions: Array<{ value: string; label: string }>;
    urls: {
        index: string;
        store: string;
        lr_lookup: string;
        parties_options?: string;
    };
};

type CustomInvoiceFormData = {
    custom_invoice_type: string;
    lr_number: string;
    billing_customer_party_id: string;
    amount: string;
    manual_invoice_number: string;
    invoice_date: string;
    due_date: string;
    portal_rate: string;
    diff: string;
    damage_qty: string;
    damage_rate: string;
    shortage_qty: string;
    remark: string;
};

export default function BrokerCustomInvoiceCreate({
    billingCustomers,
    typeOptions,
    urls,
}: Props) {
    const [lookupError, setLookupError] = useState<string | null>(null);
    const [lookupLoading, setLookupLoading] = useState(false);
    const [lrSummary, setLrSummary] = useState<string | null>(null);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);
    const restored = useRestoredCreateFormDraft<CustomInvoiceFormData>(
        true,
        CREATE_FORM_KEYS.customInvoices,
    );

    const form = useForm<CustomInvoiceFormData>({
        custom_invoice_type:
            restored?.custom_invoice_type ??
            typeOptions[0]?.value ??
            'rate_difference',
        lr_number: restored?.lr_number ?? '',
        billing_customer_party_id: restored?.billing_customer_party_id ?? '',
        amount: restored?.amount ?? '',
        manual_invoice_number: restored?.manual_invoice_number ?? '',
        invoice_date: restored?.invoice_date ?? todayIsoDate(),
        due_date: restored?.due_date ?? '',
        portal_rate: restored?.portal_rate ?? '',
        diff: restored?.diff ?? '',
        damage_qty: restored?.damage_qty ?? '',
        damage_rate: restored?.damage_rate ?? '',
        shortage_qty: restored?.shortage_qty ?? '',
        remark: restored?.remark ?? '',
    });
    const draft = useCreateFormDraftAutosave({
        enabled: true,
        formKey: CREATE_FORM_KEYS.customInvoices,
        formId: 'broker-custom-invoice-form',
        watch: form.data,
        getSnapshot: () => form.data,
    });

    const handleLrLookup = async () => {
        const candidate = form.data.lr_number.trim();
        if (!candidate) {
            setLookupError('Enter an LR Number before lookup.');
            setLrSummary(null);

            return;
        }

        setLookupLoading(true);
        setLookupError(null);

        try {
            const response = await fetch(
                `${urls.lr_lookup}?lr_number=${encodeURIComponent(candidate)}`,
                {
                    headers: { Accept: 'application/json' },
                },
            );
            const payload = await response.json();
            if (!response.ok || !payload.success) {
                setLookupError(
                    payload.message ?? 'Lorry Receipt not found in branch.',
                );
                setLrSummary(null);

                return;
            }

            if (payload.lr?.lr_number) {
                form.setData('lr_number', String(payload.lr.lr_number));
            }
            if (payload.customer?.id) {
                form.setData(
                    'billing_customer_party_id',
                    String(payload.customer.id),
                );
            }
            const routeText = [payload.lr?.from_text, payload.lr?.to_text]
                .filter(Boolean)
                .join(' → ');
            setLrSummary(
                `${payload.lr?.lr_number}${routeText ? ` (${routeText})` : ''}${payload.customer?.name ? ` · ${payload.customer.name}` : ''}`,
            );
        } catch {
            setLookupError('Unable to look up LR right now.');
            setLrSummary(null);
        } finally {
            setLookupLoading(false);
        }
    };

    const openConfirmation = (event: React.FormEvent) => {
        event.preventDefault();
        setConfirmErrors([]);
        setConfirmOpen(true);
    };

    const submitInvoice = () => {
        form.post(urls.store, {
            onSuccess: () => {
                draft.markSubmittedSuccessfully();
                setConfirmOpen(false);
            },
            onError: (errors) =>
                setConfirmErrors([...new Set(Object.values(errors))]),
        });
    };

    const isRateDifference =
        form.data.custom_invoice_type === 'rate_difference';
    const typeLabel =
        typeOptions.find((t) => t.value === form.data.custom_invoice_type)
            ?.label ?? null;
    const customerName =
        billingCustomers.find(
            (c) => c.id === form.data.billing_customer_party_id,
        )?.name ?? null;
    const optionalFigure = (value: string): string | null =>
        value.trim() === '' ? null : formatRate(value);
    const customDetails: ConfirmationInfoItem[] = isRateDifference
        ? [
              {
                  label: 'Portal Rate',
                  value: optionalFigure(form.data.portal_rate),
              },
              { label: 'Difference', value: optionalFigure(form.data.diff) },
          ]
        : [
              {
                  label: 'Damage Qty',
                  value: optionalFigure(form.data.damage_qty),
              },
              {
                  label: 'Damage Rate',
                  value: optionalFigure(form.data.damage_rate),
              },
              {
                  label: 'Shortage Qty',
                  value: optionalFigure(form.data.shortage_qty),
              },
          ];

    return (
        <>
            <Head title="Create Custom Invoice" />
            <LrfPage
                title="Create Custom Invoice"
                backHref={urls.index}
                backLabel="Invoices"
            >
                <form
                    id="broker-custom-invoice-form"
                    onSubmit={openConfirmation}
                    className="space-y-4"
                >
                    <LrfSection
                        step={1}
                        tone="receipt"
                        title="Invoice & LR details"
                        description="Lookup an existing LR or select the customer manually."
                    >
                        <div className="grid gap-4 md:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="custom_invoice_type" required>
                                    Custom invoice type
                                </Label>
                                <select
                                    id="custom_invoice_type"
                                    name="custom_invoice_type"
                                    value={form.data.custom_invoice_type}
                                    onChange={(e) =>
                                        form.setData(
                                            'custom_invoice_type',
                                            e.target.value,
                                        )
                                    }
                                    className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    required
                                >
                                    {typeOptions.map((opt) => (
                                        <option
                                            key={opt.value}
                                            value={opt.value}
                                        >
                                            {opt.label}
                                        </option>
                                    ))}
                                </select>
                                <InputError
                                    message={form.errors.custom_invoice_type}
                                />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="lr_number" required>
                                    LR Number
                                </Label>
                                <div className="flex gap-2">
                                    <Input
                                        id="lr_number"
                                        name="lr_number"
                                        value={form.data.lr_number}
                                        onChange={(e) =>
                                            form.setData(
                                                'lr_number',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="e.g. LR-2026-0001"
                                        required
                                    />
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={handleLrLookup}
                                        disabled={lookupLoading}
                                    >
                                        {lookupLoading ? 'Checking…' : 'Lookup'}
                                    </Button>
                                </div>
                                {lrSummary ? (
                                    <p className="text-xs text-emerald-700">
                                        {lrSummary}
                                    </p>
                                ) : null}
                                {lookupError ? (
                                    <p className="text-xs text-destructive">
                                        {lookupError}
                                    </p>
                                ) : null}
                                <InputError message={form.errors.lr_number} />
                            </div>

                            <div className="space-y-2">
                                <SearchablePartySelect
                                    id="billing_customer_party_id"
                                    name="billing_customer_party_id"
                                    label="Billing customer"
                                    required
                                    options={billingCustomers}
                                    searchUrl={urls.parties_options}
                                    role="customer"
                                    value={form.data.billing_customer_party_id}
                                    onValueChange={(value) =>
                                        form.setData(
                                            'billing_customer_party_id',
                                            value,
                                        )
                                    }
                                    emptyMessage="No Customers found in this branch."
                                />
                                <InputError
                                    message={
                                        form.errors.billing_customer_party_id
                                    }
                                />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="amount" required>
                                    Taxable amount
                                </Label>
                                <NumericInput
                                    decimals={2}
                                    min={0.01}
                                    id="amount"
                                    name="amount"
                                    value={form.data.amount}
                                    onChange={(value) =>
                                        form.setData('amount', value)
                                    }
                                    required
                                />
                                <InputError message={form.errors.amount} />
                            </div>
                        </div>
                    </LrfSection>

                    <LrfSection
                        step={2}
                        tone="goods"
                        title={
                            isRateDifference
                                ? 'Rate Difference details'
                                : 'Shortage / Damage details'
                        }
                    >
                        {isRateDifference ? (
                            <div className="grid gap-4 md:grid-cols-2">
                                <div className="space-y-2">
                                    <Label htmlFor="portal_rate">
                                        Portal Rate
                                    </Label>
                                    <NumericInput
                                        decimals={2}
                                        id="portal_rate"
                                        name="portal_rate"
                                        value={form.data.portal_rate}
                                        onChange={(value) =>
                                            form.setData('portal_rate', value)
                                        }
                                    />
                                    <InputError
                                        message={form.errors.portal_rate}
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="diff">Difference</Label>
                                    <NumericInput
                                        decimals={2}
                                        id="diff"
                                        name="diff"
                                        value={form.data.diff}
                                        onChange={(value) =>
                                            form.setData('diff', value)
                                        }
                                    />
                                    <InputError message={form.errors.diff} />
                                </div>
                            </div>
                        ) : (
                            <div className="grid gap-4 md:grid-cols-3">
                                <div className="space-y-2">
                                    <Label htmlFor="damage_qty">
                                        Damage Qty
                                    </Label>
                                    <NumericInput
                                        decimals={2}
                                        id="damage_qty"
                                        name="damage_qty"
                                        value={form.data.damage_qty}
                                        onChange={(value) =>
                                            form.setData('damage_qty', value)
                                        }
                                    />
                                    <InputError
                                        message={form.errors.damage_qty}
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="damage_rate">
                                        Damage Rate
                                    </Label>
                                    <NumericInput
                                        decimals={2}
                                        id="damage_rate"
                                        name="damage_rate"
                                        value={form.data.damage_rate}
                                        onChange={(value) =>
                                            form.setData('damage_rate', value)
                                        }
                                    />
                                    <InputError
                                        message={form.errors.damage_rate}
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="shortage_qty">
                                        Shortage Qty
                                    </Label>
                                    <NumericInput
                                        decimals={2}
                                        id="shortage_qty"
                                        name="shortage_qty"
                                        value={form.data.shortage_qty}
                                        onChange={(value) =>
                                            form.setData('shortage_qty', value)
                                        }
                                    />
                                    <InputError
                                        message={form.errors.shortage_qty}
                                    />
                                </div>
                            </div>
                        )}
                    </LrfSection>

                    <LrfSection
                        step={3}
                        tone="optional"
                        title="Dates, Numbering & Remark"
                    >
                        <div className="grid gap-4 md:grid-cols-3">
                            <div className="space-y-2">
                                <Label htmlFor="manual_invoice_number">
                                    Manual Invoice No.
                                </Label>
                                <Input
                                    id="manual_invoice_number"
                                    name="manual_invoice_number"
                                    value={form.data.manual_invoice_number}
                                    onChange={(e) =>
                                        form.setData(
                                            'manual_invoice_number',
                                            e.target.value,
                                        )
                                    }
                                />
                                <InputError
                                    message={form.errors.manual_invoice_number}
                                />
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="invoice_date">
                                    Invoice date
                                </Label>
                                <Input
                                    id="invoice_date"
                                    name="invoice_date"
                                    type="date"
                                    value={form.data.invoice_date}
                                    onChange={(e) =>
                                        form.setData(
                                            'invoice_date',
                                            e.target.value,
                                        )
                                    }
                                />
                                <InputError
                                    message={form.errors.invoice_date}
                                />
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="due_date">Due date</Label>
                                <Input
                                    id="due_date"
                                    name="due_date"
                                    type="date"
                                    value={form.data.due_date}
                                    onChange={(e) =>
                                        form.setData('due_date', e.target.value)
                                    }
                                />
                                <InputError message={form.errors.due_date} />
                            </div>
                            <div className="space-y-2 md:col-span-3">
                                <Label htmlFor="remark">Remark</Label>
                                <textarea
                                    id="remark"
                                    name="remark"
                                    rows={3}
                                    value={form.data.remark}
                                    onChange={(e) =>
                                        form.setData('remark', e.target.value)
                                    }
                                    className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                                />
                                <InputError message={form.errors.remark} />
                            </div>
                        </div>
                    </LrfSection>

                    <div className="flex items-center justify-end gap-3">
                        <CreateFormDraftClearButton
                            enabled
                            disabled={form.processing}
                            onClear={draft.clearDraftAndReload}
                        />
                        <Button asChild variant="outline">
                            <Link href={urls.index}>Cancel</Link>
                        </Button>
                        <Button
                            type="submit"
                            variant="primary"
                            disabled={form.processing}
                        >
                            Create Custom Invoice
                        </Button>
                    </div>
                </form>

                <InvoiceConfirmationDialog
                    open={confirmOpen}
                    onOpenChange={setConfirmOpen}
                    processing={form.processing}
                    errors={confirmErrors}
                    onConfirm={submitInvoice}
                    review={{
                        mode: 'create',
                        title: 'Confirm Custom Invoice',
                        details: [
                            { label: 'Invoice Type', value: typeLabel },
                            {
                                label: 'Bilty No.',
                                value: form.data.lr_number.trim() || null,
                            },
                            {
                                label: 'Manual Invoice No.',
                                value:
                                    form.data.manual_invoice_number.trim() ||
                                    null,
                            },
                            {
                                label: 'Invoice Date',
                                value: form.data.invoice_date
                                    ? formatDisplayDate(form.data.invoice_date)
                                    : null,
                            },
                            {
                                label: 'Payment Terms',
                                value: form.data.due_date
                                    ? `Due ${formatDisplayDate(form.data.due_date)}`
                                    : 'Default credit period',
                            },
                            ...customDetails,
                            {
                                label: 'Remarks',
                                value: form.data.remark.trim() || null,
                            },
                        ],
                        customer: {
                            name: customerName,
                            gstin: null,
                            address: null,
                            state: null,
                        },
                        totalsNotice:
                            "GST and the invoice total are calculated from the billing customer's GST registration when the invoice is issued.",
                    }}
                >
                    <ConfirmationSummaryCards
                        testId="custom-invoice-summary"
                        items={[
                            {
                                label: 'Taxable Amount',
                                value: form.data.amount,
                                role: 'customerFreight',
                            },
                        ]}
                    />
                </InvoiceConfirmationDialog>
            </LrfPage>
        </>
    );
}
