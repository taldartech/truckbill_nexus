import type { FormComponentRef } from '@inertiajs/core';
import { Form, Head, Link } from '@inertiajs/react';
import { useMemo, useRef, useState } from 'react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { diffScalarFields } from '@/components/form-confirmation/diff';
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
import { SearchablePartySelect } from '@/components/searchable-party-select';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import { PartloadBiltyFormSection } from '@/pages/partload/bilties/partload-bilty-form-sections';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount, formatPercent } from '@/lib/display-format';

type Props = {
    permissions?: {
        can_view_freight?: boolean;
    };
    deliveryReceipt: {
        id: string;
        dr_number: string;
        dr_date: string | null;
        haste: string | null;
        payment_mode: string;
        payment_due_from_party_id: string | null;
        bank_cash_account_id: string | null;
        freight: string | null;
        handling_charge: string | null;
        delivery_charge: string | null;
        stationery_charge: string | null;
        demurrage: string | null;
        cartage_charge: string | null;
        other_charge: string | null;
        gst_on: string;
        gst_pay_by: string;
        less_amount: string | null;
        final_amount: string | null;
        remark: string | null;
        consignee_name: string | null;
        freight_payment_term_label?: string | null;
        collection_timing?: string | null;
        inward: {
            inward_number: string | null;
            packages: string;
            weight_kg: string;
        } | null;
        lr: {
            lr_number: string | null;
            consignor_name: string | null;
            consignee_name: string | null;
            from_station_name: string | null;
            to_station_name: string | null;
            packages: number | null;
            show_url: string;
        } | null;
    };
    gst_rate?: number;
    gst_exemption_limit?: number;
    paymentModeOptions: Array<{ value: string; label: string }>;
    bankCashAccounts: Array<{
        id: string;
        name: string;
        account_kind?: string;
    }>;
    dueFromParties: Array<{ id: string; name: string }>;
    urls: { index: string; show: string; update: string };
};

const FORM_ID = 'partload-delivery-receipt-edit-form';

type ChargeKey =
    | 'freight'
    | 'handling_charge'
    | 'delivery_charge'
    | 'stationery_charge'
    | 'demurrage'
    | 'cartage_charge'
    | 'other_charge'
    | 'less_amount';

const CHARGE_LABELS: Record<Exclude<ChargeKey, 'less_amount'>, string> = {
    freight: 'Freight',
    handling_charge: 'Handling Charge',
    delivery_charge: 'Delivery Charge',
    stationery_charge: 'Stationery Charge',
    demurrage: 'Demurrage',
    cartage_charge: 'Carriage Charge',
    other_charge: 'Other Charge',
};

const COMPARISON_FIELDS: { key: string; label: string }[] = [
    { key: 'drDate', label: 'DR Date' },
    { key: 'haste', label: 'Haste' },
    { key: 'paymentMode', label: 'Payment Mode' },
    { key: 'collectionParty', label: 'Cash / Bank or Due From' },
    ...(
        Object.entries(CHARGE_LABELS) as [
            Exclude<ChargeKey, 'less_amount'>,
            string,
        ][]
    ).map(([key, label]) => ({ key, label })),
    { key: 'gstOn', label: 'GST On' },
    { key: 'gstPayBy', label: 'GST Pay By' },
    { key: 'less_amount', label: 'Less Amount' },
    { key: 'gstAmount', label: 'GST Amount' },
    { key: 'finalAmount', label: 'Final Amount' },
    { key: 'remark', label: 'Remark' },
];

const TOTAL_LABELS = new Set(['Final Amount']);

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-background px-2 text-sm';

export default function PartloadDeliveryReceiptEdit({
    deliveryReceipt,
    gst_rate = 0,
    gst_exemption_limit = 0,
    paymentModeOptions,
    bankCashAccounts,
    dueFromParties,
    urls,
}: Props) {
    const [drDate, setDrDate] = useState(deliveryReceipt.dr_date ?? '');
    const [haste, setHaste] = useState(deliveryReceipt.haste ?? '');
    const [paymentMode, setPaymentMode] = useState(
        deliveryReceipt.payment_mode,
    );
    const [bankCashAccountId, setBankCashAccountId] = useState(
        deliveryReceipt.bank_cash_account_id ?? '',
    );
    const [dueFromPartyId, setDueFromPartyId] = useState(
        deliveryReceipt.payment_due_from_party_id ?? '',
    );
    const [amounts, setAmounts] = useState<Record<ChargeKey, string>>({
        freight: deliveryReceipt.freight ?? '0',
        handling_charge: deliveryReceipt.handling_charge ?? '0',
        delivery_charge: deliveryReceipt.delivery_charge ?? '0',
        stationery_charge: deliveryReceipt.stationery_charge ?? '0',
        demurrage: deliveryReceipt.demurrage ?? '0',
        cartage_charge: deliveryReceipt.cartage_charge ?? '0',
        other_charge: deliveryReceipt.other_charge ?? '0',
        less_amount: deliveryReceipt.less_amount ?? '0',
    });
    const [gstOn, setGstOn] = useState(
        deliveryReceipt.gst_on === 'other_charges'
            ? 'delivery_charge'
            : deliveryReceipt.gst_on,
    );
    const [gstPayBy, setGstPayBy] = useState(deliveryReceipt.gst_pay_by);
    const [remark, setRemark] = useState(deliveryReceipt.remark ?? '');
    const [editRemark, setEditRemark] = useState('');

    const formRef = useRef<FormComponentRef>(null);
    const submitAllowed = useRef(false);
    const [review, setReview] = useState<DeliveryReceiptReview | null>(null);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);

    const freightCollectable =
        deliveryReceipt.collection_timing ===
            'To Pay freight is collected on this Delivery Receipt.' ||
        (deliveryReceipt.collection_timing == null &&
            deliveryReceipt.freight_payment_term_label === 'To Pay');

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
    const needsBankCash = paymentMode === 'cash' || paymentMode === 'bank';
    const needsDueFrom = paymentMode === 'due';

    const amount = (key: ChargeKey) => Number(amounts[key] || 0);
    const computed = computeDeliveryCharges(
        {
            freight: amount('freight'),
            handling: amount('handling_charge'),
            delivery: amount('delivery_charge'),
            stationery: amount('stationery_charge'),
            demurrage: amount('demurrage'),
            cartage: amount('cartage_charge'),
            other: amount('other_charge'),
            less: amount('less_amount'),
            gstOn,
            gstPayBy,
        },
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
        }
    };

    const paymentModeLabel =
        paymentModeOptions.find((option) => option.value === paymentMode)
            ?.label ?? paymentMode;
    const collectionParty = needsDueFrom
        ? (dueFromParties.find((party) => party.id === dueFromPartyId)?.name ??
          null)
        : needsBankCash
          ? (bankCashAccounts.find(
                (account) => account.id === bankCashAccountId,
            )?.name ?? null)
          : null;

    const comparableValues = (): Record<string, string> => ({
        drDate: formatDisplayDate(drDate),
        haste: haste.trim(),
        paymentMode: paymentModeLabel,
        collectionParty: collectionParty ?? '',
        ...Object.fromEntries(
            (Object.keys(amounts) as ChargeKey[]).map((key) => [
                key,
                formatAmount(amount(key)),
            ]),
        ),
        gstOn: GST_ON_LABEL[gstOn] ?? gstOn,
        gstPayBy,
        gstAmount: formatAmount(computed.gstAmount),
        finalAmount: formatAmount(computed.finalAmount),
        remark: remark.trim(),
    });
    const [originalComparable] = useState(comparableValues);

    const biltyContext =
        useMemo((): PartloadDeliveryReceiptBiltyContext | null => {
            if (!deliveryReceipt.lr) {
                return null;
            }
            return {
                lr_number: deliveryReceipt.lr.lr_number ?? '—',
                consignor_name: deliveryReceipt.lr.consignor_name,
                consignee_name:
                    deliveryReceipt.consignee_name ??
                    deliveryReceipt.lr.consignee_name,
                from_station_name: deliveryReceipt.lr.from_station_name,
                to_station_name: deliveryReceipt.lr.to_station_name,
                packages: deliveryReceipt.inward
                    ? deliveryReceipt.inward.packages
                    : String(deliveryReceipt.lr.packages ?? 0),
                weight_kg: deliveryReceipt.inward?.weight_kg ?? null,
                inward_number: deliveryReceipt.inward?.inward_number ?? null,
                freight_payment_term_label:
                    deliveryReceipt.freight_payment_term_label ?? null,
                bilty_show_url: deliveryReceipt.lr.show_url,
            };
        }, [deliveryReceipt]);

    const openReview = () => {
        const formElement = document.getElementById(
            FORM_ID,
        ) as HTMLFormElement | null;
        if (formElement && !formElement.reportValidity()) {
            return;
        }
        if (!editRemark.trim()) {
            formElement
                ?.querySelector<HTMLInputElement>('#edit_remark')
                ?.reportValidity();

            return;
        }
        setConfirmErrors([]);
        setReview({
            mode: 'edit',
            drNumber: deliveryReceipt.dr_number,
            drDate,
            biltyNumber: deliveryReceipt.lr?.lr_number ?? '—',
            consignee: deliveryReceipt.consignee_name,
            collection: {
                mode: paymentMode,
                modeLabel: paymentModeLabel,
                counterparty: collectionParty,
            },
            computed,
            previousFinalAmount:
                deliveryReceipt.final_amount === null
                    ? null
                    : Number(deliveryReceipt.final_amount),
            changes: diffScalarFields(
                originalComparable,
                comparableValues(),
                COMPARISON_FIELDS,
            ).map((change) =>
                TOTAL_LABELS.has(change.label)
                    ? { ...change, bold: true }
                    : change,
            ),
            editRemark: editRemark.trim(),
        });
        setConfirmOpen(true);
    };

    return (
        <>
            <Head title={`Edit ${deliveryReceipt.dr_number}`} />
            <AppIndexPage>
                <AppIndexListCard
                    title={`Edit Delivery Receipt ${deliveryReceipt.dr_number}`}
                    toolbar={
                        <Button asChild variant="outline" size="sm">
                            <Link href={urls.show}>Back</Link>
                        </Button>
                    }
                >
                    <div className="px-4 pt-3">
                        <PartloadDeliveryReceiptBiltyContextPanel
                            context={biltyContext}
                        />
                    </div>

                    <Form
                        ref={formRef}
                        id={FORM_ID}
                        action={urls.update}
                        method="put"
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
                                                    value={
                                                        deliveryReceipt.dr_number
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1">
                                                <Label
                                                    htmlFor="dr_date"
                                                    required
                                                >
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
                                                    required
                                                />
                                            </div>
                                        </div>
                                    }
                                >
                                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                        <div className="space-y-1">
                                            <Label>GR No.</Label>
                                            <Input
                                                readOnly
                                                className="h-9 bg-muted/40"
                                                value={
                                                    deliveryReceipt.lr
                                                        ?.lr_number ?? '—'
                                                }
                                            />
                                        </div>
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
                                                className={SELECT_CLASS}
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
                                                    deliveryReceipt.consignee_name ??
                                                    deliveryReceipt.lr
                                                        ?.consignee_name ??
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
                                                    roles={[
                                                        'customer',
                                                        'consignee',
                                                    ]}
                                                    value={dueFromPartyId}
                                                    onValueChange={
                                                        setDueFromPartyId
                                                    }
                                                    required
                                                    emptyMessage="No customers or consignees found."
                                                    error={
                                                        errors.payment_due_from_party_id
                                                    }
                                                />
                                            </div>
                                        ) : null}
                                    </div>
                                    {deliveryReceipt.collection_timing ? (
                                        <p className="mt-2 text-xs text-muted-foreground">
                                            {deliveryReceipt.collection_timing}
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
                                                    'freight',
                                                    'handling_charge',
                                                    'delivery_charge',
                                                    'stationery_charge',
                                                ] as const
                                            ).map((name) => (
                                                <div
                                                    key={name}
                                                    className="grid grid-cols-[1fr_8rem] items-center gap-2"
                                                >
                                                    <Label htmlFor={name}>
                                                        {CHARGE_LABELS[name]}
                                                    </Label>
                                                    <NumericInput
                                                        decimals={2}
                                                        min={0}
                                                        id={name}
                                                        name={name}
                                                        value={
                                                            name ===
                                                                'freight' &&
                                                            !freightCollectable
                                                                ? '0.00'
                                                                : amounts[name]
                                                        }
                                                        onChange={(value) =>
                                                            setAmounts(
                                                                (current) => ({
                                                                    ...current,
                                                                    [name]: value,
                                                                }),
                                                            )
                                                        }
                                                        readOnly={
                                                            name ===
                                                                'freight' &&
                                                            !freightCollectable
                                                        }
                                                        className={
                                                            name ===
                                                                'freight' &&
                                                            !freightCollectable
                                                                ? 'bg-muted'
                                                                : undefined
                                                        }
                                                        required={
                                                            name === 'freight'
                                                        }
                                                    />
                                                </div>
                                            ))}
                                        </div>
                                        <div className="space-y-2">
                                            {(
                                                [
                                                    'demurrage',
                                                    'other_charge',
                                                    'cartage_charge',
                                                ] as const
                                            ).map((name) => (
                                                <div
                                                    key={name}
                                                    className="grid grid-cols-[1fr_8rem] items-center gap-2"
                                                >
                                                    <Label htmlFor={name}>
                                                        {CHARGE_LABELS[name]}
                                                    </Label>
                                                    <NumericInput
                                                        decimals={2}
                                                        min={0}
                                                        id={name}
                                                        name={name}
                                                        value={amounts[name]}
                                                        onChange={(value) =>
                                                            setAmounts(
                                                                (current) => ({
                                                                    ...current,
                                                                    [name]: value,
                                                                }),
                                                            )
                                                        }
                                                    />
                                                </div>
                                            ))}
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
                                                    className={SELECT_CLASS}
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
                                                <div className="space-y-1">
                                                    <Label htmlFor="gst_pay_by">
                                                        GST Pay By
                                                    </Label>
                                                    <select
                                                        id="gst_pay_by"
                                                        name="gst_pay_by"
                                                        value={gstPayBy}
                                                        onChange={(e) =>
                                                            setGstPayBy(
                                                                e.target.value,
                                                            )
                                                        }
                                                        className={SELECT_CLASS}
                                                    >
                                                        {((
                                                            GST_PAY_BY_OPTIONS as readonly string[]
                                                        ).includes(gstPayBy)
                                                            ? [
                                                                  ...GST_PAY_BY_OPTIONS,
                                                              ]
                                                            : [
                                                                  gstPayBy,
                                                                  ...GST_PAY_BY_OPTIONS,
                                                              ]
                                                        ).map((value) => (
                                                            <option
                                                                key={value}
                                                                value={value}
                                                            >
                                                                {value}
                                                            </option>
                                                        ))}
                                                    </select>
                                                </div>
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
                                                    value={amounts.less_amount}
                                                    onChange={(value) =>
                                                        setAmounts(
                                                            (current) => ({
                                                                ...current,
                                                                less_amount:
                                                                    value,
                                                            }),
                                                        )
                                                    }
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

                                <div className="grid gap-3">
                                    <div className="space-y-1">
                                        <Label htmlFor="remark">Remark</Label>
                                        <Input
                                            id="remark"
                                            name="remark"
                                            value={remark}
                                            onChange={(e) =>
                                                setRemark(e.target.value)
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="edit_remark" required>
                                            Edit Remark
                                        </Label>
                                        <Input
                                            id="edit_remark"
                                            name="edit_remark"
                                            required
                                            maxLength={2000}
                                            value={editRemark}
                                            onChange={(e) =>
                                                setEditRemark(e.target.value)
                                            }
                                            placeholder="Reason for editing Delivery Receipt"
                                        />
                                        {errors.edit_remark ? (
                                            <p className="text-xs text-destructive">
                                                {errors.edit_remark}
                                            </p>
                                        ) : null}
                                    </div>
                                </div>

                                {errors.financial_year_id ? (
                                    <p className="text-sm text-destructive">
                                        {errors.financial_year_id}
                                    </p>
                                ) : null}

                                <div className="flex flex-wrap gap-2">
                                    <Button
                                        asChild
                                        type="button"
                                        variant="outline"
                                    >
                                        <Link href={urls.show}>Cancel</Link>
                                    </Button>
                                    <Button
                                        type="button"
                                        disabled={processing}
                                        onClick={openReview}
                                    >
                                        Review Delivery Receipt Update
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
        </>
    );
}
