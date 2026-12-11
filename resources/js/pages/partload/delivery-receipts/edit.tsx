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
import { SearchableCombobox } from '@/components/searchable-combobox';
import { SearchablePartySelect } from '@/components/searchable-party-select';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';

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

const CHARGE_FIELDS: { key: ChargeKey; label: string; required?: boolean }[] = [
    { key: 'freight', label: 'Freight', required: true },
    { key: 'handling_charge', label: 'Handling' },
    { key: 'delivery_charge', label: 'Delivery' },
    { key: 'stationery_charge', label: 'Stationery' },
    { key: 'demurrage', label: 'Demurrage' },
    { key: 'cartage_charge', label: 'Cartage' },
    { key: 'other_charge', label: 'Other Charge' },
];

const COMPARISON_FIELDS: { key: string; label: string }[] = [
    { key: 'drDate', label: 'DR Date' },
    { key: 'haste', label: 'Haste' },
    { key: 'paymentMode', label: 'Payment Mode' },
    { key: 'collectionParty', label: 'Cash / Bank or Due From' },
    ...CHARGE_FIELDS.map(({ key, label }) => ({ key, label })),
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
        deliveryReceipt.freight_payment_term_label === 'To Pay' ||
        deliveryReceipt.freight_payment_term_label == null;
    const accountKind = paymentMode === 'bank' ? 'bank' : 'cash';
    const accountOptions = bankCashAccounts.filter(
        (account) =>
            !account.account_kind || account.account_kind === accountKind,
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
                                <PartloadDeliveryReceiptBiltyContextPanel
                                    context={biltyContext}
                                />
                                <div className="grid gap-3 md:grid-cols-3">
                                    <div className="space-y-1">
                                        <Label htmlFor="dr_date" required>
                                            DR Date
                                        </Label>
                                        <Input
                                            id="dr_date"
                                            name="dr_date"
                                            type="date"
                                            value={drDate}
                                            onChange={(e) =>
                                                setDrDate(e.target.value)
                                            }
                                            required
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
                                    {CHARGE_FIELDS.map((field) => (
                                        <div
                                            key={field.key}
                                            className="space-y-1"
                                        >
                                            <Label
                                                htmlFor={field.key}
                                                required={field.required}
                                            >
                                                {field.label}
                                            </Label>
                                            <NumericInput
                                                decimals={2}
                                                min={0}
                                                id={field.key}
                                                name={field.key}
                                                value={
                                                    field.key === 'freight' &&
                                                    !freightCollectable
                                                        ? '0.00'
                                                        : amounts[field.key]
                                                }
                                                onChange={(value) =>
                                                    setAmounts((current) => ({
                                                        ...current,
                                                        [field.key]: value,
                                                    }))
                                                }
                                                readOnly={
                                                    field.key === 'freight' &&
                                                    !freightCollectable
                                                }
                                                className={
                                                    field.key === 'freight' &&
                                                    !freightCollectable
                                                        ? 'bg-muted'
                                                        : undefined
                                                }
                                                required={field.required}
                                            />
                                        </div>
                                    ))}
                                    <div className="space-y-1">
                                        <Label htmlFor="gst_on">GST On</Label>
                                        <select
                                            id="gst_on"
                                            name="gst_on"
                                            value={gstOn}
                                            onChange={(e) =>
                                                setGstOn(e.target.value)
                                            }
                                            className={SELECT_CLASS}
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
                                            className={SELECT_CLASS}
                                        >
                                            {((
                                                GST_PAY_BY_OPTIONS as readonly string[]
                                            ).includes(gstPayBy)
                                                ? [...GST_PAY_BY_OPTIONS]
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
                                    <div className="space-y-1">
                                        <Label htmlFor="less_amount">
                                            Less Amount
                                        </Label>
                                        <NumericInput
                                            decimals={2}
                                            min={0}
                                            id="less_amount"
                                            name="less_amount"
                                            value={amounts.less_amount}
                                            onChange={(value) =>
                                                setAmounts((current) => ({
                                                    ...current,
                                                    less_amount: value,
                                                }))
                                            }
                                        />
                                    </div>
                                </div>

                                <fieldset className="space-y-3 rounded-md border px-3 py-3">
                                    <legend className="px-1 text-sm font-medium">
                                        Collection
                                    </legend>
                                    {deliveryReceipt.collection_timing ? (
                                        <p className="text-xs text-muted-foreground">
                                            {deliveryReceipt.collection_timing}
                                        </p>
                                    ) : null}
                                    <div className="grid gap-3 md:grid-cols-3">
                                        <div className="space-y-1">
                                            <Label
                                                htmlFor="payment_mode"
                                                required
                                            >
                                                Collection mode
                                            </Label>
                                            <select
                                                id="payment_mode"
                                                name="payment_mode"
                                                value={paymentMode}
                                                onChange={(e) => {
                                                    setPaymentMode(
                                                        e.target.value,
                                                    );
                                                    setBankCashAccountId('');
                                                }}
                                                className={SELECT_CLASS}
                                            >
                                                {paymentModeOptions.map((o) => (
                                                    <option
                                                        key={o.value}
                                                        value={o.value}
                                                    >
                                                        {o.label}
                                                    </option>
                                                ))}
                                            </select>
                                        </div>
                                        {needsDueFrom ? (
                                            <div className="space-y-1 md:col-span-2">
                                                <SearchablePartySelect
                                                    id="payment_due_from_party_id"
                                                    name="payment_due_from_party_id"
                                                    label="Due from (party)"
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
                                                    options={accountOptions.map(
                                                        (a) => ({
                                                            id: a.id,
                                                            label: a.name,
                                                        }),
                                                    )}
                                                    value={bankCashAccountId}
                                                    onValueChange={
                                                        setBankCashAccountId
                                                    }
                                                    required
                                                    error={
                                                        errors.bank_cash_account_id
                                                    }
                                                />
                                            </div>
                                        ) : null}
                                    </div>
                                </fieldset>

                                <div className="grid gap-3 md:grid-cols-3">
                                    <div className="space-y-1 md:col-span-3">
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
                                    <div className="space-y-1 md:col-span-3">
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

                                <p className="text-sm text-muted-foreground">
                                    GST: {formatAmount(computed.gstAmount)} ·
                                    Final Amount:{' '}
                                    <strong>
                                        {formatAmount(computed.finalAmount)}
                                    </strong>
                                </p>

                                {errors.financial_year_id ? (
                                    <p className="text-sm text-destructive">
                                        {errors.financial_year_id}
                                    </p>
                                ) : null}

                                <Button
                                    type="button"
                                    disabled={processing}
                                    onClick={openReview}
                                >
                                    Review Delivery Receipt Update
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
        </>
    );
}
