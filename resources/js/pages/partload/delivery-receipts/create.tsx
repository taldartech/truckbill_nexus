import type { FormComponentRef } from '@inertiajs/core';
import { Form, Head, Link } from '@inertiajs/react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { CreateFormDraftClearButton } from '@/components/create-form-draft-actions';
import { CREATE_FORM_KEYS } from '@/lib/create-form-draft';
import {
    useCreateFormDraftAutosave,
    useRestoredCreateFormDraft,
} from '@/hooks/use-create-form-draft';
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
import { SearchableBankCashSelect } from '@/components/searchable-bank-cash-select';
import {
    SearchableCombobox,
    type ComboboxOption,
} from '@/components/searchable-combobox';
import { SearchablePartySelect } from '@/components/searchable-party-select';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import { PartloadBiltyFormSection } from '@/pages/partload/bilties/partload-bilty-form-sections';
import { formatAmount, formatPercent } from '@/lib/display-format';

type PartyOption = {
    id: string;
    name: string;
    city?: string | null;
    state?: string | null;
    contact_number?: string | null;
};

type DeliveryReceiptCreateDraft = {
    selectedLrId: string;
    inwardLineId: string;
    consigneePartyId: string;
    freight: string;
    handlingCharge: string;
    deliveryCharge: string;
    stationeryCharge: string;
    demurrage: string;
    cartageCharge: string;
    otherCharge: string;
    gstOn: string;
    gstPayBy: string;
    lessAmount: string;
    drDate: string;
    haste: string;
    freightCollectable: boolean;
    collectionTiming: string;
    dueFromName: string;
    paymentMode: string;
    bankCashAccountId: string;
    dueFromPartyId: string;
    grSourceKey: string;
};

type GrSource = PartloadDeliveryReceiptBiltyContext & {
    key: string;
    label: string;
    lorry_receipt_id: string;
    partload_inward_line_id: string | null;
    freight: string | null;
    haste?: string | null;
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
    const draftContext = `${lorryReceipt?.id ?? ''}:${initialInwardLineId ?? ''}`;
    const restored = useRestoredCreateFormDraft<DeliveryReceiptCreateDraft>(
        true,
        CREATE_FORM_KEYS.partloadDeliveryReceipts,
        draftContext,
    );
    const [selectedLrId, setSelectedLrId] = useState(
        restored?.selectedLrId ?? lorryReceipt?.id ?? '',
    );
    const [inwardLineId, setInwardLineId] = useState(
        restored?.inwardLineId ?? initialInwardLineId ?? '',
    );
    const [consigneePartyId, setConsigneePartyId] = useState(
        restored?.consigneePartyId ?? '',
    );
    const initialCollectable =
        initialBiltyContext?.freight_collectable !== false;
    const [freight, setFreight] = useState(
        restored?.freight ??
            (initialCollectable
                ? (lorryReceipt?.freight_total ?? '0.00')
                : '0.00'),
    );
    const [handlingCharge, setHandlingCharge] = useState(
        restored?.handlingCharge ?? '0',
    );
    const [deliveryCharge, setDeliveryCharge] = useState(
        restored?.deliveryCharge ?? '0',
    );
    const [stationeryCharge, setStationeryCharge] = useState(
        restored?.stationeryCharge ?? '0',
    );
    const [demurrage, setDemurrage] = useState(restored?.demurrage ?? '0');
    const [cartageCharge, setCartageCharge] = useState(
        restored?.cartageCharge ?? '0',
    );
    const [otherCharge, setOtherCharge] = useState(
        restored?.otherCharge ?? '0',
    );
    const [gstOn, setGstOn] = useState(restored?.gstOn ?? 'total_charge');
    const [gstPayBy, setGstPayBy] = useState(restored?.gstPayBy ?? 'Consignee');
    const [lessAmount, setLessAmount] = useState(restored?.lessAmount ?? '0');
    const [drDate, setDrDate] = useState(restored?.drDate ?? '');
    const [haste, setHaste] = useState(
        restored?.haste ??
            initialBiltyContext?.consignee_name ??
            lorryReceipt?.consignee_name ??
            '',
    );
    const [freightCollectable, setFreightCollectable] = useState(
        restored?.freightCollectable ?? initialCollectable,
    );
    const [collectionTiming, setCollectionTiming] = useState(
        restored?.collectionTiming ??
            initialBiltyContext?.collection_timing ??
            '',
    );
    const [dueFromName, setDueFromName] = useState(() => {
        if (restored?.dueFromPartyId) {
            return (
                dueFromParties.find(
                    (party) => party.id === restored.dueFromPartyId,
                )?.name ?? ''
            );
        }

        return restored?.dueFromName ?? '';
    });

    const formRef = useRef<FormComponentRef>(null);
    const submitAllowed = useRef(false);
    const [review, setReview] = useState<DeliveryReceiptReview | null>(null);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);

    const [paymentMode, setPaymentMode] = useState(
        restored?.paymentMode ?? paymentModeOptions[0]?.value ?? 'due',
    );
    const [bankCashAccounts, setBankCashAccounts] = useState(
        initialBankCashAccounts,
    );
    const [bankCashAccountId, setBankCashAccountId] = useState(
        restored?.bankCashAccountId ?? '',
    );
    const [dueFromPartyId, setDueFromPartyId] = useState(
        restored?.dueFromPartyId ?? '',
    );
    const [bankCashQuickCreateOpen, setBankCashQuickCreateOpen] =
        useState(false);
    const [grSourceKey, setGrSourceKey] = useState(restored?.grSourceKey ?? '');
    const [biltyContext, setBiltyContext] =
        useState<PartloadDeliveryReceiptBiltyContext | null>(() => {
            if (initialBiltyContext) {
                return initialBiltyContext;
            }
            const restoredKey = restored?.grSourceKey ?? '';
            return (
                gr_sources.find((source) => source.key === restoredKey) ?? null
            );
        });
    const draft = useCreateFormDraftAutosave({
        enabled: true,
        formKey: CREATE_FORM_KEYS.partloadDeliveryReceipts,
        contextId: draftContext,
        formId: 'partload-delivery-receipt-form',
        watch: {
            selectedLrId,
            inwardLineId,
            consigneePartyId,
            freight,
            handlingCharge,
            deliveryCharge,
            stationeryCharge,
            demurrage,
            cartageCharge,
            otherCharge,
            gstOn,
            gstPayBy,
            lessAmount,
            drDate,
            haste,
            freightCollectable,
            collectionTiming,
            dueFromName,
            paymentMode,
            bankCashAccountId,
            dueFromPartyId,
            grSourceKey,
            biltyContext,
        },
        getSnapshot: () =>
            ({
                selectedLrId,
                inwardLineId,
                consigneePartyId,
                freight,
                handlingCharge,
                deliveryCharge,
                stationeryCharge,
                demurrage,
                cartageCharge,
                otherCharge,
                gstOn,
                gstPayBy,
                lessAmount,
                drDate,
                haste,
                freightCollectable,
                collectionTiming,
                dueFromName: dueFromPartyId === '' ? dueFromName : '',
                paymentMode,
                bankCashAccountId,
                dueFromPartyId,
                grSourceKey,
            }) satisfies DeliveryReceiptCreateDraft,
    });

    useEffect(() => {
        const restoredKey = restored?.grSourceKey ?? '';
        if (restoredKey === '' || biltyContext !== null) {
            return;
        }
        const matched = gr_sources.find((source) => source.key === restoredKey);
        if (matched) {
            setBiltyContext(matched);
            return;
        }
        if (!urls.gr_lookup) {
            return;
        }

        let cancelled = false;
        void fetch(`${urls.gr_lookup}?key=${encodeURIComponent(restoredKey)}`, {
            headers: { Accept: 'application/json' },
        })
            .then(async (response) => {
                if (!response.ok) {
                    return;
                }
                const body = (await response.json()) as {
                    data?: PartloadDeliveryReceiptBiltyContext & {
                        lorry_receipt_id?: string;
                        partload_inward_line_id?: string | null;
                    };
                };
                if (!cancelled && body.data) {
                    setBiltyContext(body.data);
                }
            })
            .catch(() => undefined);

        return () => {
            cancelled = true;
        };
    }, [biltyContext, gr_sources, restored?.grSourceKey, urls.gr_lookup]);

    const grOptions: ComboboxOption[] = useMemo(
        () =>
            gr_sources.map((src) => ({
                id: src.key,
                label: src.label,
            })),
        [gr_sources],
    );

    const gstPayByOptions: ComboboxOption[] = useMemo(
        () =>
            GST_PAY_BY_OPTIONS.map((value) => ({
                id: value,
                label: value,
            })),
        [],
    );

    const needsBankCash = paymentMode === 'cash' || paymentMode === 'bank';
    const needsDueFrom = paymentMode === 'due';
    const canQuickCreateBankCash =
        Boolean(permissions?.can_create_bank_cash) &&
        Boolean(urls.bank_cash_store);

    const accountKind = paymentMode === 'bank' ? 'bank' : 'cash';
    const accountOptions = useMemo(
        () =>
            bankCashAccounts.filter(
                (account) =>
                    !account.account_kind ||
                    account.account_kind === accountKind,
            ),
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

    const showGstFields = computed.gross > gst_exemption_limit && gst_rate > 0;
    const showGstLiability = computed.gstAmount > 0 || gstPayBy === 'Exempted';

    const applyPaymentMode = (next: string) => {
        setPaymentMode(next);
        setBankCashAccountId('');
        if (next !== 'due') {
            setDueFromPartyId('');
            setDueFromName('');
            return;
        }
        if (!dueFromPartyId && consigneePartyId) {
            setDueFromPartyId(consigneePartyId);
            const party = dueFromParties.find((p) => p.id === consigneePartyId);
            setDueFromName(party?.name ?? biltyContext?.consignee_name ?? '');
        }
    };

    const openReview = () => {
        const formElement = document.getElementById(
            'partload-delivery-receipt-form',
        ) as HTMLFormElement | null;
        if (formElement && !formElement.reportValidity()) {
            return;
        }
        const source = gr_sources.find(
            (candidate) =>
                candidate.key === grSourceKey ||
                (inwardLineId !== '' &&
                    candidate.partload_inward_line_id === inwardLineId) ||
                (selectedLrId !== '' &&
                    candidate.lorry_receipt_id === selectedLrId),
        );
        setConfirmErrors([]);
        setReview({
            mode: 'create',
            drDate: drDate || new Date(),
            haste: haste.trim(),
            biltyNumber:
                lorryReceipt?.lr_number ??
                biltyContext?.lr_number ??
                source?.lr_number ??
                '—',
            consignee:
                biltyContext?.consignee_name ??
                lorryReceipt?.consignee_name ??
                source?.consignee_name ??
                null,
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
            setHaste(matched.haste ?? matched.consignee_name ?? '');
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
                        setConsigneePartyId(body.data.consignee_party_id ?? '');
                        const collects =
                            body.data.freight_collectable !== false;
                        setFreightCollectable(collects);
                        setCollectionTiming(body.data.collection_timing ?? '');
                        setFreight(
                            collects ? (body.data.freight ?? '0.00') : '0.00',
                        );
                        setHandlingCharge(body.data.handling_charge ?? '0');
                        setDeliveryCharge(body.data.delivery_charge ?? '0');
                        setStationeryCharge(body.data.stationery_charge ?? '0');
                        setDemurrage(body.data.demurrage ?? '0');
                        setCartageCharge(body.data.cartage_charge ?? '0');
                        setOtherCharge(body.data.other_charge ?? '0');
                        setGstOn(body.data.gst_on ?? 'total_charge');
                        setGstPayBy(body.data.gst_pay_by ?? 'Consignee');
                        setHaste(
                            body.data.haste ?? body.data.consignee_name ?? '',
                        );
                        if (
                            paymentMode === 'due' &&
                            body.data.consignee_party_id
                        ) {
                            setDueFromPartyId(body.data.consignee_party_id);
                            setDueFromName(body.data.consignee_name ?? '');
                        }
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
                        onSuccess={() => {
                            draft.markSubmittedSuccessfully();
                            setConfirmOpen(false);
                        }}
                        onError={(errors) =>
                            setConfirmErrors([
                                ...new Set(Object.values(errors)),
                            ])
                        }
                    >
                        {({ errors, processing }) => (
                            <>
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

                                <PartloadBiltyFormSection
                                    step={1}
                                    title="Receipt Details"
                                    description="GR reference, payment and consignee"
                                    accent="booking"
                                    headRight={
                                        <div className="flex flex-wrap gap-3">
                                            <div className="space-y-1">
                                                <Label>Receipt No.</Label>
                                                <Input
                                                    readOnly
                                                    className="h-9 w-40 bg-muted/40"
                                                    value="Auto on save"
                                                />
                                            </div>
                                            <div className="space-y-1">
                                                <Label htmlFor="dr_date">
                                                    Date
                                                </Label>
                                                <Input
                                                    id="dr_date"
                                                    name="dr_date"
                                                    type="date"
                                                    className="h-9 w-40"
                                                    value={drDate}
                                                    onChange={(e) =>
                                                        setDrDate(
                                                            e.target.value,
                                                        )
                                                    }
                                                />
                                            </div>
                                        </div>
                                    }
                                >
                                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                        {!lorryReceipt &&
                                        gr_sources.length > 0 ? (
                                            <SearchableCombobox
                                                id="gr_source"
                                                name="gr_source"
                                                label="GR No."
                                                options={grOptions}
                                                value={grSourceKey}
                                                onValueChange={(key) =>
                                                    void handleGrSelect(key)
                                                }
                                                placeholder="Select GR No."
                                                emptyMessage="No pending delivery GR lines."
                                                required
                                            />
                                        ) : (
                                            <div className="space-y-1">
                                                <Label>GR No.</Label>
                                                <Input
                                                    readOnly
                                                    className="h-9 bg-muted/40"
                                                    value={
                                                        lorryReceipt?.lr_number ??
                                                        biltyContext?.lr_number ??
                                                        '—'
                                                    }
                                                />
                                            </div>
                                        )}
                                        <div className="space-y-1">
                                            <Label
                                                htmlFor="payment_mode"
                                                required
                                            >
                                                Mode of Payment
                                            </Label>
                                            <select
                                                id="payment_mode"
                                                name="payment_mode"
                                                required
                                                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                                value={paymentMode}
                                                onChange={(event) =>
                                                    applyPaymentMode(
                                                        event.target.value,
                                                    )
                                                }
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
                                                className="h-9 bg-muted"
                                            />
                                        </div>
                                        <div className="space-y-1">
                                            <Label htmlFor="haste">Haste</Label>
                                            <Input
                                                id="haste"
                                                name="haste"
                                                className="h-9"
                                                value={haste}
                                                onChange={(e) =>
                                                    setHaste(e.target.value)
                                                }
                                            />
                                        </div>
                                        {needsBankCash ? (
                                            <div className="space-y-1 sm:col-span-2">
                                                <SearchableBankCashSelect
                                                    id="bank_cash_account_id"
                                                    name="bank_cash_account_id"
                                                    label={
                                                        paymentMode === 'bank'
                                                            ? 'Bank Account'
                                                            : 'Cash Account'
                                                    }
                                                    accounts={accountOptions}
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
                                        {needsDueFrom ? (
                                            <div className="space-y-1 sm:col-span-2">
                                                <SearchablePartySelect
                                                    id="payment_due_from_party_id"
                                                    name="payment_due_from_party_id"
                                                    label="Payment Due From"
                                                    options={dueFromParties}
                                                    searchUrl={
                                                        urls.parties_options
                                                    }
                                                    roles={['customer']}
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
                                                    emptyMessage="No customers found."
                                                    error={
                                                        errors.payment_due_from_party_id
                                                    }
                                                />
                                            </div>
                                        ) : null}
                                    </div>
                                    {collectionTiming ? (
                                        <p className="mt-2 text-xs text-muted-foreground">
                                            {collectionTiming}
                                        </p>
                                    ) : null}
                                </PartloadBiltyFormSection>

                                <PartloadBiltyFormSection
                                    step={2}
                                    title="Charges"
                                    description="Freight, handling and other charges"
                                    accent="charges"
                                >
                                    <div className="grid gap-4 lg:grid-cols-2">
                                        <div className="space-y-2">
                                            {(
                                                [
                                                    [
                                                        'freight',
                                                        'Freight',
                                                        freight,
                                                        setFreight,
                                                        !freightCollectable,
                                                    ],
                                                    [
                                                        'handling_charge',
                                                        'Handling Charge',
                                                        handlingCharge,
                                                        setHandlingCharge,
                                                        false,
                                                    ],
                                                    [
                                                        'delivery_charge',
                                                        'Delivery Charge',
                                                        deliveryCharge,
                                                        setDeliveryCharge,
                                                        false,
                                                    ],
                                                    [
                                                        'stationery_charge',
                                                        'Stationery Charge',
                                                        stationeryCharge,
                                                        setStationeryCharge,
                                                        false,
                                                    ],
                                                ] as const
                                            ).map(
                                                ([
                                                    name,
                                                    label,
                                                    value,
                                                    onChange,
                                                    readOnly,
                                                ]) => (
                                                    <div
                                                        key={name}
                                                        className="grid grid-cols-[1fr_8rem] items-center gap-2"
                                                    >
                                                        <Label htmlFor={name}>
                                                            {label}
                                                        </Label>
                                                        <NumericInput
                                                            decimals={2}
                                                            min={0}
                                                            id={name}
                                                            name={name}
                                                            value={value}
                                                            onChange={onChange}
                                                            readOnly={readOnly}
                                                            className={
                                                                readOnly
                                                                    ? 'bg-muted'
                                                                    : undefined
                                                            }
                                                        />
                                                    </div>
                                                ),
                                            )}
                                        </div>
                                        <div className="space-y-2">
                                            {(
                                                [
                                                    [
                                                        'demurrage',
                                                        'Demurrage',
                                                        demurrage,
                                                        setDemurrage,
                                                    ],
                                                    [
                                                        'other_charge',
                                                        'Other Charge',
                                                        otherCharge,
                                                        setOtherCharge,
                                                    ],
                                                    [
                                                        'cartage_charge',
                                                        'Carriage Charge',
                                                        cartageCharge,
                                                        setCartageCharge,
                                                    ],
                                                ] as const
                                            ).map(
                                                ([
                                                    name,
                                                    label,
                                                    value,
                                                    onChange,
                                                ]) => (
                                                    <div
                                                        key={name}
                                                        className="grid grid-cols-[1fr_8rem] items-center gap-2"
                                                    >
                                                        <Label htmlFor={name}>
                                                            {label}
                                                        </Label>
                                                        <NumericInput
                                                            decimals={2}
                                                            min={0}
                                                            id={name}
                                                            name={name}
                                                            value={value}
                                                            onChange={onChange}
                                                        />
                                                    </div>
                                                ),
                                            )}
                                            <div className="grid grid-cols-[1fr_8rem] items-center gap-2">
                                                <Label
                                                    htmlFor="sub_total_amount"
                                                    className="font-semibold"
                                                >
                                                    Sub Total Amount
                                                </Label>
                                                <Input
                                                    id="sub_total_amount"
                                                    readOnly
                                                    className="h-9 bg-muted font-semibold tabular-nums"
                                                    value={formatAmount(
                                                        computed.gross,
                                                    )}
                                                />
                                            </div>
                                        </div>
                                    </div>
                                </PartloadBiltyFormSection>

                                <PartloadBiltyFormSection
                                    step={3}
                                    title="GST & Total"
                                    description="Tax details and payable amount"
                                    accent="shipment"
                                >
                                    <div className="grid gap-4 lg:grid-cols-[1fr_16rem]">
                                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                            <div className="space-y-1">
                                                <Label htmlFor="gst_on">
                                                    GST On
                                                </Label>
                                                <select
                                                    id="gst_on"
                                                    name="gst_on"
                                                    value={gstOn}
                                                    onChange={(e) =>
                                                        setGstOn(e.target.value)
                                                    }
                                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                                >
                                                    {Object.entries(
                                                        GST_ON_LABEL,
                                                    ).map(([value, label]) => (
                                                        <option
                                                            key={value}
                                                            value={value}
                                                        >
                                                            {label} (
                                                            {formatAmount(
                                                                value ===
                                                                    'delivery_charge'
                                                                    ? computed.otherCharges
                                                                    : computed.gross,
                                                            )}
                                                            )
                                                        </option>
                                                    ))}
                                                </select>
                                            </div>
                                            {showGstFields ? (
                                                <div className="space-y-1">
                                                    <Label>
                                                        GST (
                                                        {formatPercent(
                                                            gst_rate,
                                                        )}
                                                        )
                                                    </Label>
                                                    <Input
                                                        readOnly
                                                        className="h-9 bg-muted tabular-nums"
                                                        value={formatAmount(
                                                            computed.gstAmount,
                                                        )}
                                                    />
                                                    <input
                                                        type="hidden"
                                                        name="gst_amount"
                                                        value={computed.gstAmount.toFixed(
                                                            2,
                                                        )}
                                                    />
                                                </div>
                                            ) : null}
                                            {showGstFields &&
                                            showGstLiability ? (
                                                <SearchableCombobox
                                                    id="gst_pay_by"
                                                    name="gst_pay_by"
                                                    label="GST Pay By"
                                                    options={gstPayByOptions}
                                                    value={gstPayBy}
                                                    onValueChange={(id) =>
                                                        setGstPayBy(id)
                                                    }
                                                    placeholder="Select GST Pay By"
                                                    emptyMessage="No options."
                                                />
                                            ) : (
                                                <input
                                                    type="hidden"
                                                    name="gst_pay_by"
                                                    value={gstPayBy}
                                                />
                                            )}
                                            <div className="space-y-1">
                                                <Label htmlFor="less_amount">
                                                    Less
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
                                        <div className="rounded-md border bg-muted/20 p-3">
                                            <div className="text-xs font-medium tracking-wide text-muted-foreground uppercase">
                                                FINAL AMOUNT
                                            </div>
                                            <div className="mt-1 text-2xl font-semibold tabular-nums">
                                                {formatAmount(
                                                    computed.finalAmount,
                                                )}
                                            </div>
                                        </div>
                                    </div>
                                </PartloadBiltyFormSection>

                                {errors.lorry_receipt_id ? (
                                    <p className="text-sm text-destructive">
                                        {errors.lorry_receipt_id}
                                    </p>
                                ) : null}
                                <div className="flex flex-wrap gap-2">
                                    <CreateFormDraftClearButton
                                        enabled
                                        disabled={processing}
                                        onClear={draft.clearDraftAndReload}
                                    />
                                    {urls.index ? (
                                        <Button
                                            asChild
                                            type="button"
                                            variant="outline"
                                        >
                                            <Link href={urls.index}>
                                                Cancel
                                            </Link>
                                        </Button>
                                    ) : null}
                                    <Button
                                        type="button"
                                        disabled={processing}
                                        onClick={openReview}
                                    >
                                        Save
                                    </Button>
                                </div>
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
