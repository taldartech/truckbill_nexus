import { Head, Link, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { CreateFormDraftClearButton } from '@/components/create-form-draft-actions';
import { useConfirmationVisit } from '@/components/form-confirmation/use-confirmation-visit';
import InputError from '@/components/input-error';
import { FtlBiltyGroups } from '@/components/invoices/ftl/ftl-bilty-groups';
import { FtlInvoiceConfirmationDialog } from '@/components/invoices/ftl/ftl-invoice-confirmation-dialog';
import { FtlInvoiceSummary } from '@/components/invoices/ftl/ftl-invoice-summary';
import type {
    FtlBiltyGroup,
    FtlCharge,
    FtlCustomer,
    FtlDeduction,
    FtlInvoiceDetails,
    FtlPreviousState,
} from '@/components/invoices/ftl/types';
import { useFtlInvoicePreview } from '@/components/invoices/ftl/use-ftl-invoice-preview';
import {
    SearchablePartySelect,
    type PartyOption,
} from '@/components/searchable-party-select';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import {
    LrfPage,
    LrfSection,
} from '@/pages/branch/lorry-receipts/lr-form-sections';
import {
    CREATE_FORM_KEYS,
    mergeCreateFormDraft,
} from '@/lib/create-form-draft';
import {
    useCreateFormDraftAutosave,
    useRestoredCreateFormDraft,
} from '@/hooks/use-create-form-draft';

type Props = {
    mode: 'create' | 'edit';
    invoice: {
        id: string;
        invoice_number: string;
        invoice_date: string | null;
        due_date: string | null;
        remark: string | null;
        particulars_mode?: string | null;
    } | null;
    customer: FtlCustomer | null;
    customerOptions: PartyOption[];
    groups: FtlBiltyGroup[];
    eligibleLegs?: Array<{
        id: string;
        lorry_receipt_id: string | null;
        lr_number: string | null;
        sequence_no: number;
        from_station_name: string | null;
        to_station_name: string | null;
        freight_amount: string | null;
        charged_weight: string;
        goods_description: string | null;
    }>;
    selectedLorryReceiptIds: string[];
    selectedTripRouteLegIds?: string[];
    previous: FtlPreviousState | null;
    defaults: {
        invoice_date: string | null;
        invoice_number: string;
        credit_days: number;
    };
    permissions: { can_view_freight: boolean };
    particularsOptions: Array<{ value: string; label: string }>;
    chargeTypeOptions: Array<{ value: string; label: string }>;
    chargeDefaults: FtlCharge[];
    deductionDefaults?: FtlDeduction[];
    urls: {
        index: string;
        create: string;
        preview: string;
        store: string;
        parties_options: string;
        update?: string;
        show?: string;
    };
    entryCopy?: 'ftl' | 'partload';
};

type FtlInvoiceCreateDraft = {
    selected: string[];
    selectedLegs: string[];
    details: FtlInvoiceDetails;
    charges: FtlCharge[];
    deductions: FtlDeduction[];
};

/**
 * Unified FTL customer invoice (Broker + OwnFleet): Customer first, then Delivered Bilties grouped
 * by Memo / POD, invoice details and the server-calculated summary, confirmed before saving.
 */
export default function FtlInvoiceForm(props: Props) {
    const { mode, customer, customerOptions, urls } = props;
    const isEdit = mode === 'edit';

    const selectCustomer = (customerId: string) => {
        router.get(urls.create, customerId ? { customer_id: customerId } : {}, {
            preserveScroll: true,
            replace: true,
        });
    };

    return (
        <>
            <Head title={isEdit ? 'Edit Invoice' : 'Create Invoice'} />
            <LrfPage
                title={
                    isEdit
                        ? `Edit Invoice ${props.invoice?.invoice_number ?? ''}`
                        : 'Create Invoice'
                }
                backHref={isEdit ? urls.show : urls.index}
                backLabel={isEdit ? 'Invoice' : 'Invoices'}
            >
                <LrfSection step={1} title="Customer" tone="receipt">
                    {isEdit && customer ? (
                        <CustomerCard customer={customer} />
                    ) : (
                        <div className="grid gap-3 lg:grid-cols-[minmax(0,28rem)_minmax(0,1fr)]">
                            <SearchablePartySelect
                                id="billing_customer_party_id"
                                name="billing_customer_party_id"
                                label="Customer"
                                options={customerOptions}
                                searchUrl={urls.parties_options}
                                role="customer"
                                purpose="ftl_invoice"
                                required
                                value={customer?.id ?? ''}
                                onValueChange={selectCustomer}
                                emptyMessage="No Customers in this branch."
                            />
                            {customer ? (
                                <CustomerCard customer={customer} />
                            ) : null}
                        </div>
                    )}
                </LrfSection>

                {customer ? (
                    <InvoiceWorkspace
                        key={customer.id}
                        {...props}
                        customer={customer}
                    />
                ) : null}
            </LrfPage>
        </>
    );
}

function CustomerCard({ customer }: { customer: FtlCustomer }) {
    const location = [customer.city, customer.state].filter(Boolean).join(', ');

    return (
        <dl
            className="grid grid-cols-2 gap-x-4 gap-y-1 rounded-md border border-[#2D8CFF]/20 bg-[#2D8CFF]/5 px-3 py-2 text-sm sm:grid-cols-4"
            data-testid="ftl-customer-card"
        >
            <div className="min-w-0">
                <dt className="text-xs text-muted-foreground">Customer</dt>
                <dd className="font-semibold break-words">{customer.name}</dd>
            </div>
            <div className="min-w-0">
                <dt className="text-xs text-muted-foreground">City</dt>
                <dd className="break-words">{location || '—'}</dd>
            </div>
            <div className="min-w-0">
                <dt className="text-xs text-muted-foreground">GSTIN</dt>
                <dd className="break-words">{customer.gstin || '—'}</dd>
            </div>
            <div className="min-w-0">
                <dt className="text-xs text-muted-foreground">Phone</dt>
                <dd className="break-words">
                    {customer.contact_number || '—'}
                </dd>
            </div>
        </dl>
    );
}

function InvoiceWorkspace({
    mode,
    invoice,
    customer,
    groups,
    eligibleLegs = [],
    selectedLorryReceiptIds,
    selectedTripRouteLegIds = [],
    previous,
    defaults,
    permissions,
    particularsOptions,
    chargeTypeOptions,
    chargeDefaults,
    deductionDefaults = [],
    urls,
    entryCopy,
}: Props & { customer: FtlCustomer }) {
    const isEdit = mode === 'edit';
    const canViewFreight = permissions.can_view_freight;
    const weightDisplay = entryCopy === 'partload' ? 'kg' : 'mt';
    const restored = useRestoredCreateFormDraft<FtlInvoiceCreateDraft>(
        !isEdit,
        CREATE_FORM_KEYS.ftlInvoices,
        customer.id,
    );
    const [selected, setSelected] = useState<Set<string>>(() =>
        restored?.selected
            ? new Set(restored.selected)
            : new Set(selectedLorryReceiptIds),
    );
    const [selectedLegs, setSelectedLegs] = useState<Set<string>>(() =>
        restored?.selectedLegs
            ? new Set(restored.selectedLegs)
            : new Set(selectedTripRouteLegIds),
    );
    const [details, setDetails] = useState<FtlInvoiceDetails>(() => {
        const merged = mergeCreateFormDraft(
            {
                invoice_date: defaults.invoice_date ?? '',
                due_date: invoice?.due_date ?? '',
                invoice_number: defaults.invoice_number,
                remark: invoice?.remark ?? '',
                particulars_mode:
                    invoice?.particulars_mode ??
                    particularsOptions[0]?.value ??
                    'separate_lines',
            },
            restored?.details,
        );

        if (!isEdit) {
            merged.invoice_number = defaults.invoice_number;
        }

        return merged;
    });
    const [charges, setCharges] = useState<FtlCharge[]>(() =>
        mergeCreateFormDraft(
            chargeDefaults.map((charge) => ({ ...charge })),
            restored?.charges,
        ),
    );
    const [deductions, setDeductions] = useState<FtlDeduction[]>(() =>
        mergeCreateFormDraft(
            deductionDefaults.map((deduction) => ({ ...deduction })),
            restored?.deductions,
        ),
    );
    const [clientErrors, setClientErrors] = useState<Record<string, string>>(
        {},
    );
    const [confirmOpen, setConfirmOpen] = useState(false);
    const visit = useConfirmationVisit();

    const selectedIds = useMemo(() => [...selected], [selected]);
    const selectedLegIds = useMemo(() => [...selectedLegs], [selectedLegs]);
    const draft = useCreateFormDraftAutosave({
        enabled: !isEdit,
        formKey: CREATE_FORM_KEYS.ftlInvoices,
        contextId: customer.id,
        formId: 'ftl-invoice-form',
        watch: {
            selected: selectedIds,
            selectedLegs: selectedLegIds,
            details,
            charges,
            deductions,
        },
        getSnapshot: () =>
            ({
                selected: selectedIds,
                selectedLegs: selectedLegIds,
                details,
                charges,
                deductions,
            }) satisfies FtlInvoiceCreateDraft,
    });
    const chargeRows = useMemo(
        () =>
            charges.filter(
                (charge) =>
                    charge.charge_type !== '' &&
                    charge.description.trim() !== '' &&
                    charge.amount !== '',
            ),
        [charges],
    );
    const deductionRows = useMemo(
        () =>
            deductions.filter(
                (deduction) =>
                    deduction.description.trim() !== '' &&
                    deduction.amount !== '',
            ),
        [deductions],
    );
    const preview = useFtlInvoicePreview({
        url: urls.preview,
        customerId: customer.id,
        lorryReceiptIds: selectedIds,
        tripRouteLegIds: selectedLegIds,
        invoiceId: invoice?.id ?? null,
        charges: chargeRows,
        deductions: deductionRows,
    });

    const toggle = (id: string) => {
        setSelected((current) => {
            const next = new Set(current);
            if (next.has(id)) {
                next.delete(id);
            } else {
                next.add(id);
            }

            return next;
        });
    };
    const toggleMany = (ids: string[], checked: boolean) => {
        setSelected((current) => {
            const next = new Set(current);
            ids.forEach((id) => (checked ? next.add(id) : next.delete(id)));

            return next;
        });
    };
    const updateDetail = (field: keyof FtlInvoiceDetails, value: string) => {
        setDetails((current) => ({ ...current, [field]: value }));
        setClientErrors((current) => ({ ...current, [field]: '' }));
    };

    const errors = { ...visit.errors, ...clientErrors };
    const totalCount =
        groups.reduce((count, group) => count + group.bilties.length, 0) +
        eligibleLegs.length;
    const reviewReady =
        (selected.size > 0 || selectedLegs.size > 0) &&
        preview.totals !== null &&
        !preview.loading;

    const review = () => {
        const missing: Record<string, string> = {};
        if (details.invoice_date === '') {
            missing.invoice_date = 'Enter the Invoice Date.';
        }
        if (details.invoice_number.trim() === '') {
            missing.invoice_number = 'Enter the Invoice Number.';
        }
        setClientErrors(missing);
        if (Object.keys(missing).length > 0 || !reviewReady) {
            return;
        }
        visit.clearErrors();
        setConfirmOpen(true);
    };

    const confirm = (editRemark?: string) => {
        const shared = {
            lorry_receipt_ids: selectedIds,
            trip_route_leg_ids: selectedLegIds,
            invoice_date: details.invoice_date,
            due_date: details.due_date || null,
            remark: details.remark.trim() || null,
            particulars_mode: details.particulars_mode,
            charges: chargeRows,
            deductions: deductionRows,
        };
        const close = {
            onSuccess: () => {
                draft.markSubmittedSuccessfully();
                setConfirmOpen(false);
            },
        };

        if (isEdit && urls.update) {
            visit.submit(
                'put',
                urls.update,
                { ...shared, edit_remark: editRemark ?? '' },
                close,
            );

            return;
        }
        visit.submit(
            'post',
            urls.store,
            {
                ...shared,
                billing_customer_party_id: customer.id,
                invoice_number: details.invoice_number.trim(),
                suggested_invoice_number: defaults.invoice_number,
            },
            close,
        );
    };

    return (
        <div id="ftl-invoice-form">
            <LrfSection step={2} title="Delivered Bilties" tone="route">
                {totalCount === 0 ? (
                    <p
                        className="rounded-md border border-dashed border-border px-4 py-6 text-center text-sm text-muted-foreground"
                        data-testid="ftl-no-bilties"
                    >
                        No Delivered Bilties are awaiting invoice for{' '}
                        {customer.name}.
                    </p>
                ) : (
                    <FtlBiltyGroups
                        groups={groups}
                        selected={selected}
                        onToggle={toggle}
                        onToggleMany={toggleMany}
                        canViewFreight={canViewFreight}
                        weightDisplay={weightDisplay}
                    />
                )}
                {eligibleLegs.length > 0 && (
                    <div className="mt-4 space-y-2">
                        <p className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                            Stop-wise / Leg-wise Bilties
                        </p>
                        {Object.values(
                            eligibleLegs.reduce<
                                Record<
                                    string,
                                    {
                                        lrId: string;
                                        lrNumber: string;
                                        legs: typeof eligibleLegs;
                                    }
                                >
                            >((acc, leg) => {
                                const lrId = leg.lorry_receipt_id ?? leg.id;
                                if (!acc[lrId]) {
                                    acc[lrId] = {
                                        lrId,
                                        lrNumber: leg.lr_number ?? lrId,
                                        legs: [],
                                    };
                                }
                                acc[lrId].legs.push(leg);
                                return acc;
                            }, {}),
                        ).map((group) => {
                            const legIdsInGroup = group.legs.map((l) => l.id);
                            const allSelected = legIdsInGroup.every((id) =>
                                selectedLegs.has(id),
                            );
                            return (
                                <label
                                    key={group.lrId}
                                    data-testid="ftl-leg-bilty"
                                    data-bilty-number={group.lrNumber}
                                    className="flex cursor-pointer items-start gap-3 rounded-md border border-border p-3 hover:bg-muted/40"
                                >
                                    <input
                                        type="checkbox"
                                        className="mt-1"
                                        checked={allSelected}
                                        onChange={(e) => {
                                            const checked = e.target.checked;
                                            setSelectedLegs((cur) => {
                                                const next = new Set(cur);
                                                legIdsInGroup.forEach((id) =>
                                                    checked
                                                        ? next.add(id)
                                                        : next.delete(id),
                                                );
                                                return next;
                                            });
                                        }}
                                    />
                                    <div className="flex-1 text-sm">
                                        <div className="font-semibold">
                                            Bilty {group.lrNumber} (
                                            {group.legs.length}{' '}
                                            {group.legs.length === 1
                                                ? 'Stop'
                                                : 'Stops'}
                                            )
                                        </div>
                                        <div className="mt-1 space-y-0.5 text-xs text-muted-foreground">
                                            {group.legs.map((l) => (
                                                <div key={l.id}>
                                                    Stop {l.sequence_no}:{' '}
                                                    {l.from_station_name ?? '—'}{' '}
                                                    → {l.to_station_name ?? '—'}
                                                    {canViewFreight &&
                                                    l.freight_amount !== null
                                                        ? ` · ₹${l.freight_amount}`
                                                        : ''}
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                </label>
                            );
                        })}
                    </div>
                )}
                <InputError
                    message={errors.lorry_receipt_ids}
                    className="mt-2"
                />
            </LrfSection>

            {selected.size > 0 || selectedLegs.size > 0 ? (
                <>
                    <LrfSection
                        step={3}
                        title="Invoice Details"
                        description="Invoice Number is generated automatically; edit it to use a manual number."
                        tone="goods"
                    >
                        <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                            <div className="space-y-1.5">
                                <Label htmlFor="invoice_date" required>
                                    Invoice Date
                                </Label>
                                <Input
                                    id="invoice_date"
                                    type="date"
                                    value={details.invoice_date}
                                    required
                                    aria-invalid={
                                        Boolean(errors.invoice_date) ||
                                        undefined
                                    }
                                    onChange={(event) =>
                                        updateDetail(
                                            'invoice_date',
                                            event.target.value,
                                        )
                                    }
                                />
                                <InputError message={errors.invoice_date} />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="invoice_number" required>
                                    Invoice Number
                                </Label>
                                <Input
                                    id="invoice_number"
                                    value={details.invoice_number}
                                    maxLength={64}
                                    required
                                    readOnly={isEdit}
                                    aria-describedby="invoice_number_hint"
                                    aria-invalid={
                                        Boolean(errors.invoice_number) ||
                                        undefined
                                    }
                                    onChange={(event) =>
                                        updateDetail(
                                            'invoice_number',
                                            event.target.value,
                                        )
                                    }
                                />
                                <p
                                    id="invoice_number_hint"
                                    className="text-xs text-muted-foreground"
                                >
                                    {isEdit
                                        ? 'The invoice number cannot change.'
                                        : details.invoice_number.trim() ===
                                            defaults.invoice_number
                                          ? 'Next number in the series.'
                                          : 'Manual number — must be unique.'}
                                </p>
                                <InputError message={errors.invoice_number} />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="due_date">Due Date</Label>
                                <Input
                                    id="due_date"
                                    type="date"
                                    value={details.due_date}
                                    min={details.invoice_date || undefined}
                                    aria-describedby="due_date_hint"
                                    onChange={(event) =>
                                        updateDetail(
                                            'due_date',
                                            event.target.value,
                                        )
                                    }
                                />
                                <p
                                    id="due_date_hint"
                                    className="text-xs text-muted-foreground"
                                >
                                    Defaults to {defaults.credit_days} days
                                    after the Invoice Date.
                                </p>
                                <InputError message={errors.due_date} />
                            </div>
                            <div className="space-y-1.5">
                                <span className="text-sm font-medium">GST</span>
                                <dl className="space-y-0.5 text-sm">
                                    <div className="flex gap-1">
                                        <dt className="text-muted-foreground">
                                            Supplier GSTIN:
                                        </dt>
                                        <dd>
                                            {preview.totals?.supplier_gstin ||
                                                '—'}
                                        </dd>
                                    </div>
                                    <div className="flex gap-1">
                                        <dt className="text-muted-foreground">
                                            Customer GSTIN:
                                        </dt>
                                        <dd>{customer.gstin || '—'}</dd>
                                    </div>
                                </dl>
                            </div>
                            <div className="space-y-1.5 md:col-span-2">
                                <span className="text-sm font-medium">
                                    Billing Address
                                </span>
                                <p className="text-sm break-words">
                                    {[
                                        customer.address,
                                        customer.city,
                                        customer.state,
                                    ]
                                        .filter(Boolean)
                                        .join(', ') || '—'}
                                </p>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="particulars_mode">
                                    Particulars
                                </Label>
                                <select
                                    id="particulars_mode"
                                    className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    value={details.particulars_mode}
                                    onChange={(event) =>
                                        updateDetail(
                                            'particulars_mode',
                                            event.target.value,
                                        )
                                    }
                                >
                                    {particularsOptions.map((option) => (
                                        <option
                                            key={option.value}
                                            value={option.value}
                                        >
                                            {option.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1.5 md:col-span-2 xl:col-span-4">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <Label>Invoice Charges</Label>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() =>
                                            setCharges((prev) => [
                                                ...prev,
                                                {
                                                    charge_type:
                                                        chargeTypeOptions[0]
                                                            ?.value ?? 'other',
                                                    description: '',
                                                    amount: '',
                                                    tax_treatment: 'taxable',
                                                },
                                            ])
                                        }
                                    >
                                        Add charge
                                    </Button>
                                </div>
                                <p className="text-xs text-muted-foreground">
                                    Detention, demurrage and other invoice-level
                                    charges are included in GST (Rules §10).
                                    Separate from Bilty additional charges.
                                </p>
                                {charges.map((charge, index) => (
                                    <div
                                        key={index}
                                        data-testid="ftl-invoice-charge-row"
                                        className="mt-2 grid gap-2 md:grid-cols-[1fr_1.5fr_1fr_auto]"
                                    >
                                        <select
                                            data-testid="ftl-invoice-charge-type"
                                            className="h-9 rounded-md border border-input bg-background px-2 text-sm"
                                            value={charge.charge_type}
                                            onChange={(event) =>
                                                setCharges((prev) =>
                                                    prev.map((row, idx) =>
                                                        idx === index
                                                            ? {
                                                                  ...row,
                                                                  charge_type:
                                                                      event
                                                                          .target
                                                                          .value,
                                                              }
                                                            : row,
                                                    ),
                                                )
                                            }
                                        >
                                            {chargeTypeOptions.map((option) => (
                                                <option
                                                    key={option.value}
                                                    value={option.value}
                                                >
                                                    {option.label}
                                                </option>
                                            ))}
                                        </select>
                                        <Input
                                            data-testid="ftl-invoice-charge-description"
                                            placeholder="Description"
                                            value={charge.description}
                                            onChange={(event) =>
                                                setCharges((prev) =>
                                                    prev.map((row, idx) =>
                                                        idx === index
                                                            ? {
                                                                  ...row,
                                                                  description:
                                                                      event
                                                                          .target
                                                                          .value,
                                                              }
                                                            : row,
                                                    ),
                                                )
                                            }
                                        />
                                        <NumericInput
                                            decimals={2}
                                            min={0.01}
                                            data-testid="ftl-invoice-charge-amount"
                                            placeholder="Amount"
                                            value={charge.amount}
                                            onChange={(value) =>
                                                setCharges((prev) =>
                                                    prev.map((row, idx) =>
                                                        idx === index
                                                            ? {
                                                                  ...row,
                                                                  amount: value,
                                                              }
                                                            : row,
                                                    ),
                                                )
                                            }
                                        />
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            onClick={() =>
                                                setCharges((prev) =>
                                                    prev.filter(
                                                        (_, idx) =>
                                                            idx !== index,
                                                    ),
                                                )
                                            }
                                        >
                                            Remove
                                        </Button>
                                    </div>
                                ))}
                            </div>
                            <div className="space-y-1.5 md:col-span-2 xl:col-span-4">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <Label>Deductions / Discounts</Label>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        data-testid="ftl-add-deduction"
                                        onClick={() =>
                                            setDeductions((prev) => [
                                                ...prev,
                                                {
                                                    description: '',
                                                    amount: '',
                                                    tax_treatment: 'taxable',
                                                },
                                            ])
                                        }
                                    >
                                        Add deduction
                                    </Button>
                                </div>
                                <p className="text-xs text-muted-foreground">
                                    Invoice-level discounts and deductions
                                    reduce the taxable value before GST. Invoice
                                    TDS and round-off stay separate.
                                </p>
                                {deductions.map((deduction, index) => (
                                    <div
                                        key={index}
                                        data-testid="ftl-invoice-deduction-row"
                                        className="mt-2 grid gap-2 md:grid-cols-[1.5fr_1fr_auto]"
                                    >
                                        <Input
                                            data-testid="ftl-invoice-deduction-description"
                                            placeholder="Description"
                                            value={deduction.description}
                                            onChange={(event) =>
                                                setDeductions((prev) =>
                                                    prev.map((row, idx) =>
                                                        idx === index
                                                            ? {
                                                                  ...row,
                                                                  description:
                                                                      event
                                                                          .target
                                                                          .value,
                                                              }
                                                            : row,
                                                    ),
                                                )
                                            }
                                        />
                                        <NumericInput
                                            decimals={2}
                                            min={0.01}
                                            data-testid="ftl-invoice-deduction-amount"
                                            placeholder="Amount"
                                            value={deduction.amount}
                                            onChange={(value) =>
                                                setDeductions((prev) =>
                                                    prev.map((row, idx) =>
                                                        idx === index
                                                            ? {
                                                                  ...row,
                                                                  amount: value,
                                                              }
                                                            : row,
                                                    ),
                                                )
                                            }
                                        />
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            data-testid="ftl-remove-deduction"
                                            onClick={() =>
                                                setDeductions((prev) =>
                                                    prev.filter(
                                                        (_, idx) =>
                                                            idx !== index,
                                                    ),
                                                )
                                            }
                                        >
                                            Remove
                                        </Button>
                                    </div>
                                ))}
                                <InputError message={errors.deductions} />
                            </div>
                            <div className="space-y-1.5 md:col-span-2">
                                <Label htmlFor="remark">Remarks</Label>
                                <textarea
                                    id="remark"
                                    className="min-h-16 w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                                    maxLength={500}
                                    value={details.remark}
                                    onChange={(event) =>
                                        updateDetail(
                                            'remark',
                                            event.target.value,
                                        )
                                    }
                                />
                                <InputError message={errors.remark} />
                            </div>
                        </div>
                    </LrfSection>

                    <LrfSection
                        step={4}
                        title="Invoice Summary"
                        tone="optional"
                    >
                        <FtlInvoiceSummary
                            totals={preview.totals}
                            loading={preview.loading}
                            error={preview.error}
                            canViewFreight={canViewFreight}
                            weightDisplay={weightDisplay}
                        />
                    </LrfSection>
                </>
            ) : null}

            <div className="flex flex-wrap justify-end gap-2 pb-6">
                <CreateFormDraftClearButton
                    enabled={!isEdit}
                    disabled={visit.processing}
                    onClear={draft.clearDraftAndReload}
                />
                <Button asChild variant="outline">
                    <Link href={isEdit && urls.show ? urls.show : urls.index}>
                        Cancel
                    </Link>
                </Button>
                <Button
                    type="button"
                    className="bg-[#2D8CFF] text-white hover:bg-[#1F6FD1]"
                    disabled={!reviewReady || visit.processing}
                    onClick={review}
                    data-testid="ftl-review-invoice"
                >
                    {isEdit ? 'Review Changes' : 'Review Invoice'}
                </Button>
            </div>

            {preview.totals ? (
                <FtlInvoiceConfirmationDialog
                    open={confirmOpen}
                    onOpenChange={setConfirmOpen}
                    mode={mode}
                    customer={customer}
                    details={details}
                    groups={groups}
                    selected={selected}
                    totals={preview.totals}
                    previous={previous}
                    charges={chargeRows}
                    chargeTypeOptions={chargeTypeOptions}
                    deductions={deductionRows}
                    particularsLabel={
                        particularsOptions.find(
                            (option) =>
                                option.value === details.particulars_mode,
                        )?.label ?? details.particulars_mode
                    }
                    canViewFreight={canViewFreight}
                    weightDisplay={weightDisplay}
                    processing={visit.processing}
                    errors={visit.errors}
                    onConfirm={confirm}
                />
            ) : null}
        </div>
    );
}
