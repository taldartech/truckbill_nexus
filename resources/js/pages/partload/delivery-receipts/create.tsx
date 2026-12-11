import type { FormComponentRef } from '@inertiajs/core';
import { Form, Head, Link } from '@inertiajs/react';
import { useMemo, useRef, useState } from 'react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import {
    QuickCreateBankCashSheet,
    type QuickCreatedBankCashAccount,
} from '@/components/masters/quick-create-bank-cash-sheet';
import {
    computeDeliveryCharges,
    GST_ON_LABEL,
    GST_PAY_BY_OPTIONS,
} from '@/components/partload/partload-delivery-charges';
import {
    PartloadDeliveryReceiptBiltyContextPanel,
    type PartloadDeliveryReceiptBiltyContext,
} from '@/components/partload/partload-delivery-receipt-bilty-context';
import {
    PartloadDeliveryReceiptConfirmationDialog,
    type DeliveryReceiptReview,
} from '@/components/partload/partload-delivery-receipt-dialogs';
import {
    SearchableCombobox,
    type ComboboxOption,
} from '@/components/searchable-combobox';
import { SearchablePartySelect } from '@/components/searchable-party-select';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import { formatAmount, formatPercent } from '@/lib/display-format';

type PartyOption = {
    id: string;
    name: string;
    city?: string | null;
    state?: string | null;
    contact_number?: string | null;
};

type GrSource = PartloadDeliveryReceiptBiltyContext & {
    key: string;
    label: string;
    lorry_receipt_id: string;
    partload_inward_line_id: string | null;
    freight: string | null;
};

type Props = {
    lorryReceipt: {
        id: string;
        lr_number: string | null;
        freight_total: string | null;
        consignee_name: string | null;
        billing_customer_name?: string | null;
    } | null;
    partload_inward_line_id: string | null;
    gr_sources?: GrSource[];
    biltyContext?: PartloadDeliveryReceiptBiltyContext | null;
    gst_rate?: number;
    gst_exemption_limit?: number;
    paymentModeOptions: Array<{ value: string; label: string }>;
    bankCashAccounts: Array<{
        id: string;
        name: string;
        account_kind?: string;
    }>;
    dueFromParties: PartyOption[];
    permissions?: {
        can_create_bank_cash?: boolean;
        can_create_party?: boolean;
        can_view_freight?: boolean;
    };
    urls: {
        index?: string;
        store: string;
        gr_lookup?: string;
        bank_cash_store?: string;
        parties_options?: string;
        parties_store?: string;
    };
};

export default function PartloadDeliveryReceiptCreate({
    lorryReceipt,
    partload_inward_line_id: initialInwardLineId,
    gr_sources = [],
    biltyContext: initialBiltyContext = null,
    gst_rate = 0,
    gst_exemption_limit = 0,
    paymentModeOptions,
    bankCashAccounts: initialBankCashAccounts,
    dueFromParties,
    permissions,
    urls,
}: Props) {
    const [selectedLrId, setSelectedLrId] = useState(lorryReceipt?.id ?? '');
    const [inwardLineId, setInwardLineId] = useState(initialInwardLineId ?? '');
    const initialCollectable =
        initialBiltyContext?.freight_collectable !== false;
    const [freight, setFreight] = useState(
        initialCollectable ? (lorryReceipt?.freight_total ?? '0.00') : '0.00',
    );
    const [handlingCharge, setHandlingCharge] = useState('0');
    const [deliveryCharge, setDeliveryCharge] = useState('0');
    const [stationeryCharge, setStationeryCharge] = useState('0');
    const [demurrage, setDemurrage] = useState('0');
    const [cartageCharge, setCartageCharge] = useState('0');
    const [otherCharge, setOtherCharge] = useState('0');
    const [gstOn, setGstOn] = useState('total_charge');
    const [gstPayBy, setGstPayBy] = useState('Consignee');
    const [lessAmount, setLessAmount] = useState('0');
    const [drDate, setDrDate] = useState('');
    const [haste, setHaste] = useState('');
    const [freightCollectable, setFreightCollectable] =
        useState(initialCollectable);
    const [collectionTiming, setCollectionTiming] = useState(
        initialBiltyContext?.collection_timing ?? '',
    );
    const [dueFromName, setDueFromName] = useState('');

    const formRef = useRef<FormComponentRef>(null);
    const submitAllowed = useRef(false);
    const [review, setReview] = useState<DeliveryReceiptReview | null>(null);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);

    const [paymentMode, setPaymentMode] = useState(
        paymentModeOptions[0]?.value ?? 'due',
    );
    const [bankCashAccounts, setBankCashAccounts] = useState(
        initialBankCashAccounts,
    );
    const [bankCashAccountId, setBankCashAccountId] = useState('');
    const [dueFromPartyId, setDueFromPartyId] = useState('');
    const [bankCashQuickCreateOpen, setBankCashQuickCreateOpen] =
        useState(false);
    const [grSourceKey, setGrSourceKey] = useState('');
    const [biltyContext, setBiltyContext] =
        useState<PartloadDeliveryReceiptBiltyContext | null>(
            initialBiltyContext,
        );

    const grOptions: ComboboxOption[] = useMemo(
        () =>
            gr_sources.map((src) => ({
                id: src.key,
                label: src.label,
            })),
        [gr_sources],
    );

    const needsBankCash = paymentMode === 'cash' || paymentMode === 'bank';
    const needsDueFrom = paymentMode === 'due';
    const canQuickCreateBankCash =
        Boolean(permissions?.can_create_bank_cash) &&
        Boolean(urls.bank_cash_store);

    const accountKind = paymentMode === 'bank' ? 'bank' : 'cash';
    const accountOptions: ComboboxOption[] = useMemo(
        () =>
            bankCashAccounts
                .filter(
                    (account) =>
                        !account.account_kind ||
                        account.account_kind === accountKind,
                )
                .map((account) => ({
                    id: account.id,
                    label: account.name,
                })),
        [accountKind, bankCashAccounts],
    );

    const charges = {
        freight: Number(freight || 0),
        handling: Number(handlingCharge || 0),
        delivery: Number(deliveryCharge || 0),
        stationery: Number(stationeryCharge || 0),
        demurrage: Number(demurrage || 0),
        cartage: Number(cartageCharge || 0),
        other: Number(otherCharge || 0),
        less: Number(lessAmount || 0),
        gstOn,
        gstPayBy,
    };
    const computed = computeDeliveryCharges(
        charges,
        gst_rate,
        gst_exemption_limit,
    );

    const openReview = () => {
        const formElement = document.getElementById(
            'partload-delivery-receipt-form',
        ) as HTMLFormElement | null;
        if (formElement && !formElement.reportValidity()) {
            return;
        }
        const source = gr_sources.find(
            (candidate) => candidate.lorry_receipt_id === selectedLrId,
        );
        setConfirmErrors([]);
        setReview({
            mode: 'create',
            drDate: drDate || new Date(),
            haste: haste.trim(),
            biltyNumber: lorryReceipt?.lr_number ?? source?.lr_number ?? '—',
            consignee:
                lorryReceipt?.consignee_name ?? source?.consignee_name ?? null,
            customer: lorryReceipt?.billing_customer_name ?? null,
            collection: {
                mode: paymentMode,
                modeLabel:
                    paymentModeOptions.find(
                        (option) => option.value === paymentMode,
                    )?.label ?? paymentMode,
                counterparty: needsDueFrom
                    ? dueFromName ||
                      (dueFromParties.find(
                          (party) => party.id === dueFromPartyId,
                      )?.name ??
                          null)
                    : (bankCashAccounts.find(
                          (account) => account.id === bankCashAccountId,
                      )?.name ?? null),
            },
            charges,
            computed,
            gstRatePercent: gst_rate,
        });
        setConfirmOpen(true);
    };

    const handleGrSelect = async (key: string) => {
        if (!key) {
            return;
        }
        setGrSourceKey(key);
        const matched = gr_sources.find((s) => s.key === key);
        if (matched) {
            setSelectedLrId(matched.lorry_receipt_id);
            setInwardLineId(matched.partload_inward_line_id ?? '');
            const collects = matched.freight_collectable !== false;
            setFreightCollectable(collects);
            setCollectionTiming(matched.collection_timing ?? '');
            setFreight(collects ? (matched.freight ?? '0.00') : '0.00');
            setHaste(matched.private_marka ?? '');
            setBiltyContext(matched);
        }
        if (urls.gr_lookup) {
            try {
                const res = await fetch(
                    `${urls.gr_lookup}?key=${encodeURIComponent(key)}`,
                    { headers: { Accept: 'application/json' } },
                );
                if (res.ok) {
                    const body = await res.json();
                    if (body.data) {
                        setSelectedLrId(body.data.lorry_receipt_id ?? '');
                        setInwardLineId(
                            body.data.partload_inward_line_id ?? '',
                        );
                        const collects =
                            body.data.freight_collectable !== false;
                        setFreightCollectable(collects);
                        setCollectionTiming(body.data.collection_timing ?? '');
                        setFreight(
                            collects ? (body.data.freight ?? '0.00') : '0.00',
                        );
                        setDeliveryCharge(body.data.delivery_charge ?? '0');
                        setHaste(
                            body.data.haste ?? body.data.private_marka ?? '',
                        );
                        setBiltyContext({
                            lr_number: body.data.lr_number ?? '—',
                            consignor_name: body.data.consignor_name,
                            consignee_name: body.data.consignee_name,
                            from_station_name: body.data.from_station_name,
                            to_station_name: body.data.to_station_name,
                            packages: body.data.packages,
                            weight_kg: body.data.weight_kg,
                            inward_number: body.data.inward_number,
                            freight_payment_term_label:
                                body.data.freight_payment_term_label,
                            goods_name: body.data.goods_name,
                            private_marka: body.data.private_marka,
                            basis_of_booking: body.data.basis_of_booking,
                            gr_date: body.data.gr_date,
                            freight_collectable: collects,
                            collection_timing: body.data.collection_timing,
                        });
                    }
                }
            } catch {
                // Keep locally selected source fallback
            }
        }
    };

    return (
        <>
            <Head
                title={
                    lorryReceipt
                        ? `DR for ${lorryReceipt.lr_number}`
                        : 'Create Delivery Receipt'
                }
            />
            <AppIndexPage>
                <AppIndexListCard
                    title={
                        lorryReceipt
                            ? `Delivery Receipt · ${lorryReceipt.lr_number}`
                            : 'Create Delivery Receipt'
                    }
                    toolbar={
                        urls.index ? (
                            <Button asChild variant="outline" size="sm">
                                <Link href={urls.index}>Register</Link>
                            </Button>
                        ) : null
                    }
                >
                    <div className="px-4 pt-3">
                        <PartloadDeliveryReceiptBiltyContextPanel
                            context={
                                biltyContext ??
                                (lorryReceipt
                                    ? {
                                          lr_number:
                                              lorryReceipt.lr_number ?? '—',
                                          consignee_name:
                                              lorryReceipt.consignee_name,
                                          billing_customer_name:
                                              lorryReceipt.billing_customer_name,
                                          freight_payment_term_label: null,
                                      }
                                    : null)
                            }
                        />
                    </div>

                    <Form
                        ref={formRef}
                        id="partload-delivery-receipt-form"
                        action={urls.store}
                        method="post"
                        className="space-y-4 p-4"
                        options={{ preserveScroll: true }}
                        onBefore={() => {
                            if (submitAllowed.current) {
                                return true;
                            }
                            openReview();

                            return false;
                        }}
                        onStart={() => setSubmitting(true)}
                        onFinish={() => {
                            submitAllowed.current = false;
                            setSubmitting(false);
                        }}
                        onSuccess={() => setConfirmOpen(false)}
                        onError={(errors) =>
                            setConfirmErrors([
                                ...new Set(Object.values(errors)),
                            ])
                        }
                    >
                        {({ errors, processing }) => (
                            <>
                                {!lorryReceipt && gr_sources.length > 0 ? (
                                    <SearchableCombobox
                                        id="gr_source"
                                        name="gr_source"
                                        label="Select inward GR line / Bilty"
                                        options={grOptions}
                                        value={grSourceKey}
                                        onValueChange={(key) =>
                                            void handleGrSelect(key)
                                        }
                                        placeholder="Search pending delivery GR…"
                                        emptyMessage="No pending delivery GR lines."
                                        required
                                    />
                                ) : null}

                                <input
                                    type="hidden"
                                    name="lorry_receipt_id"
                                    value={selectedLrId}
                                />
                                {inwardLineId ? (
                                    <input
                                        type="hidden"
                                        name="partload_inward_line_id"
                                        value={inwardLineId}
                                    />
                                ) : null}

                                <p className="text-xs text-muted-foreground">
                                    Receipt number is assigned when you save.
                                    Consignee comes from the selected GR.
                                </p>
                                {collectionTiming ? (
                                    <p className="text-xs text-muted-foreground">
                                        {collectionTiming}
                                    </p>
                                ) : null}

                                <div className="grid gap-3 md:grid-cols-3">
                                    <div className="space-y-1">
                                        <Label htmlFor="consignee_name">
                                            Consignee
                                        </Label>
                                        <Input
                                            id="consignee_name"
                                            value={
                                                biltyContext?.consignee_name ??
                                                lorryReceipt?.consignee_name ??
                                                ''
                                            }
                                            readOnly
                                            tabIndex={-1}
                                            className="bg-muted"
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="dr_date">Date</Label>
                                        <Input
                                            id="dr_date"
                                            name="dr_date"
                                            type="date"
                                            value={drDate}
                                            onChange={(e) =>
                                                setDrDate(e.target.value)
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="haste">Haste</Label>
                                        <Input
                                            id="haste"
                                            name="haste"
                                            value={haste}
                                            onChange={(e) =>
                                                setHaste(e.target.value)
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="freight">Freight</Label>
                                        <NumericInput
                                            decimals={2}
                                            min={0}
                                            id="freight"
                                            name="freight"
                                            value={freight}
                                            onChange={setFreight}
                                            readOnly={!freightCollectable}
                                            className={
                                                freightCollectable
                                                    ? undefined
                                                    : 'bg-muted'
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="handling_charge">
                                            Handling
                                        </Label>
                                        <NumericInput
                                            decimals={2}
                                            min={0}
                                            id="handling_charge"
                                            name="handling_charge"
                                            value={handlingCharge}
                                            onChange={(value) =>
                                                setHandlingCharge(value)
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="delivery_charge">
                                            Delivery
                                        </Label>
                                        <NumericInput
                                            decimals={2}
                                            min={0}
                                            id="delivery_charge"
                                            name="delivery_charge"
                                            value={deliveryCharge}
                                            onChange={(value) =>
                                                setDeliveryCharge(value)
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="stationery_charge">
                                            Stationery
                                        </Label>
                                        <NumericInput
                                            decimals={2}
                                            min={0}
                                            id="stationery_charge"
                                            name="stationery_charge"
                                            value={stationeryCharge}
                                            onChange={(value) =>
                                                setStationeryCharge(value)
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="demurrage">
                                            Demurrage
                                        </Label>
                                        <NumericInput
                                            decimals={2}
                                            min={0}
                                            id="demurrage"
                                            name="demurrage"
                                            value={demurrage}
                                            onChange={setDemurrage}
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="cartage_charge">
                                            Cartage
                                        </Label>
                                        <NumericInput
                                            decimals={2}
                                            min={0}
                                            id="cartage_charge"
                                            name="cartage_charge"
                                            value={cartageCharge}
                                            onChange={setCartageCharge}
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="other_charge">
                                            Other Charge
                                        </Label>
                                        <NumericInput
                                            decimals={2}
                                            min={0}
                                            id="other_charge"
                                            name="other_charge"
                                            value={otherCharge}
                                            onChange={setOtherCharge}
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="gst_on">GST On</Label>
                                        <select
                                            id="gst_on"
                                            name="gst_on"
                                            value={gstOn}
                                            onChange={(e) =>
                                                setGstOn(e.target.value)
                                            }
                                            className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                        >
                                            {Object.entries(GST_ON_LABEL).map(
                                                ([value, label]) => (
                                                    <option
                                                        key={value}
                                                        value={value}
                                                    >
                                                        {label}
                                                    </option>
                                                ),
                                            )}
                                        </select>
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="gst_pay_by">
                                            GST Pay By
                                        </Label>
                                        <select
                                            id="gst_pay_by"
                                            name="gst_pay_by"
                                            value={gstPayBy}
                                            onChange={(e) =>
                                                setGstPayBy(e.target.value)
                                            }
                                            className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                        >
                                            {GST_PAY_BY_OPTIONS.map((value) => (
                                                <option
                                                    key={value}
                                                    value={value}
                                                >
                                                    {value}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="less_amount">
                                            Less Amount
                                        </Label>
                                        <NumericInput
                                            decimals={2}
                                            min={0}
                                            id="less_amount"
                                            name="less_amount"
                                            value={lessAmount}
                                            onChange={setLessAmount}
                                        />
                                    </div>
                                </div>

                                <fieldset className="space-y-3 rounded-md border px-3 py-3">
                                    <legend className="px-1 text-sm font-medium">
                                        To Pay collection
                                    </legend>
                                    <p className="text-xs text-muted-foreground">
                                        Choose how delivery freight is collected
                                        when the bilty term is To Pay. Paid
                                        bilties should not be re-collected here.
                                    </p>
                                    <div className="grid gap-3 md:grid-cols-3">
                                        <div className="space-y-1 sm:col-span-1 md:col-span-3">
                                            <Label
                                                htmlFor="payment_mode"
                                                required
                                            >
                                                Collection mode
                                            </Label>
                                            <select
                                                id="payment_mode"
                                                name="payment_mode"
                                                required
                                                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                                value={paymentMode}
                                                onChange={(event) => {
                                                    const next =
                                                        event.target.value;
                                                    setPaymentMode(next);
                                                    setBankCashAccountId('');
                                                    if (next !== 'due') {
                                                        setDueFromPartyId('');
                                                    }
                                                }}
                                            >
                                                {paymentModeOptions.map(
                                                    (option) => (
                                                        <option
                                                            key={option.value}
                                                            value={option.value}
                                                        >
                                                            {option.label}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                            {errors.payment_mode ? (
                                                <p className="text-sm text-destructive">
                                                    {errors.payment_mode}
                                                </p>
                                            ) : null}
                                        </div>
                                        {needsDueFrom ? (
                                            <div className="space-y-1 md:col-span-2">
                                                <SearchablePartySelect
                                                    id="payment_due_from_party_id"
                                                    name="payment_due_from_party_id"
                                                    label="Due from (party)"
                                                    options={dueFromParties}
                                                    searchUrl={
                                                        urls.parties_options
                                                    }
                                                    roles={[
                                                        'customer',
                                                        'consignee',
                                                    ]}
                                                    value={dueFromPartyId}
                                                    onValueChange={
                                                        setDueFromPartyId
                                                    }
                                                    onPartyChange={(party) =>
                                                        setDueFromName(
                                                            party?.name ?? '',
                                                        )
                                                    }
                                                    required
                                                    createStoreUrl={
                                                        permissions?.can_create_party
                                                            ? urls.parties_store
                                                            : undefined
                                                    }
                                                    createRole="customer"
                                                    emptyMessage="No customers or consignees found."
                                                    error={
                                                        errors.payment_due_from_party_id
                                                    }
                                                />
                                            </div>
                                        ) : null}
                                        {needsBankCash ? (
                                            <div className="space-y-1 md:col-span-2">
                                                <SearchableCombobox
                                                    id="bank_cash_account_id"
                                                    name="bank_cash_account_id"
                                                    label={
                                                        paymentMode === 'bank'
                                                            ? 'Bank account'
                                                            : 'Cash account'
                                                    }
                                                    options={accountOptions}
                                                    value={bankCashAccountId}
                                                    onValueChange={
                                                        setBankCashAccountId
                                                    }
                                                    required
                                                    placeholder="Search account…"
                                                    emptyMessage="No bank/cash accounts in this branch."
                                                    error={
                                                        errors.bank_cash_account_id
                                                    }
                                                    addAction={
                                                        canQuickCreateBankCash
                                                            ? {
                                                                  label: 'Add',
                                                                  onClick: () =>
                                                                      setBankCashQuickCreateOpen(
                                                                          true,
                                                                      ),
                                                              }
                                                            : undefined
                                                    }
                                                />
                                            </div>
                                        ) : null}
                                    </div>
                                </fieldset>

                                <div className="rounded border bg-muted/30 px-3 py-2 text-sm">
                                    Estimated GST ({formatPercent(gst_rate)}):{' '}
                                    <strong>
                                        {formatAmount(computed.gstAmount)}
                                    </strong>{' '}
                                    · Final Total:{' '}
                                    <strong>
                                        {formatAmount(computed.finalAmount)}
                                    </strong>
                                </div>

                                {errors.lorry_receipt_id ? (
                                    <p className="text-sm text-destructive">
                                        {errors.lorry_receipt_id}
                                    </p>
                                ) : null}
                                <Button
                                    type="button"
                                    disabled={processing}
                                    onClick={openReview}
                                >
                                    Review Delivery Receipt
                                </Button>
                            </>
                        )}
                    </Form>
                </AppIndexListCard>
            </AppIndexPage>

            <PartloadDeliveryReceiptConfirmationDialog
                open={confirmOpen}
                onOpenChange={setConfirmOpen}
                review={review}
                processing={submitting}
                errors={confirmErrors}
                onConfirm={() => {
                    submitAllowed.current = true;
                    setConfirmErrors([]);
                    formRef.current?.submit();
                }}
            />

            {bankCashQuickCreateOpen && urls.bank_cash_store ? (
                <QuickCreateBankCashSheet
                    open={bankCashQuickCreateOpen}
                    onOpenChange={setBankCashQuickCreateOpen}
                    storeUrl={urls.bank_cash_store}
                    onCreated={(account: QuickCreatedBankCashAccount) => {
                        setBankCashAccounts((current) =>
                            current.some((row) => row.id === account.id)
                                ? current
                                : [
                                      ...current,
                                      {
                                          id: account.id,
                                          name: account.name,
                                          account_kind: account.account_kind,
                                      },
                                  ],
                        );
                        setBankCashAccountId(account.id);
                        setBankCashQuickCreateOpen(false);
                    }}
                />
            ) : null}
        </>
    );
}
