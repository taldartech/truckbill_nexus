import { Head, Link, router } from '@inertiajs/react';
import { useMemo, useState, type ReactNode } from 'react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { DocumentCommunicationPanel } from '@/components/communications/document-communication-panel';
import type { DocumentCommunicationSummary } from '@/components/communications/types';
import { GST_ON_LABEL } from '@/components/partload/partload-delivery-charges';
import { PartloadDeliveryReceiptDeleteDialog } from '@/components/partload/partload-delivery-receipt-dialogs';
import { Button } from '@/components/ui/button';
import { PartloadBiltyFormSection } from '@/pages/partload/bilties/partload-bilty-form-sections';
import { formatDisplayDate } from '@/lib/dates';
import {
    formatAmount,
    formatPercent,
    formatQuantity,
} from '@/lib/display-format';

type Props = {
    permissions: {
        can_edit: boolean;
        can_delete: boolean;
        can_view_freight?: boolean;
    };
    deliveryReceipt: {
        id: string;
        dr_number: string;
        dr_date: string | null;
        consignee_name: string | null;
        haste: string | null;
        payment_mode_label: string;
        due_from_name: string | null;
        bank_account_name?: string | null;
        freight: string | null;
        handling_charge: string | null;
        delivery_charge: string | null;
        stationery_charge: string | null;
        demurrage: string | null;
        cartage_charge: string | null;
        other_charge: string | null;
        gst_on: string;
        gst_rate: string;
        gst_amount: string | null;
        gst_pay_by: string;
        less_amount: string | null;
        final_amount: string | null;
        status_label?: string;
        collection_timing?: string | null;
        private_marka?: string | null;
        basis_of_booking?: string | null;
        consignee_address?: string | null;
        consignee_city?: string | null;
        gr_date?: string | null;
        received_date?: string | null;
        remark: string | null;
        edit_remark: string | null;
        inward?: {
            inward_number: string | null;
            packages: string;
            weight_kg: string;
        } | null;
        lr: {
            id: string | null;
            lr_number: string;
            consignor_name: string | null;
            consignee_name: string | null;
            from_station_name: string | null;
            to_station_name: string | null;
            goods_name: string | null;
            packages: number | null;
            weight_kg?: string | null;
            show_url: string | null;
        } | null;
        accounting_voucher: {
            voucher_number: string;
            voucher_type: string;
            voucher_date: string | null;
            total_debit: string | null;
            show_url: string;
        } | null;
    };
    urls: {
        index: string;
        edit: string;
        destroy: string;
        print: string;
    };
    communication?: DocumentCommunicationSummary | null;
};

function DetailField({
    label,
    children,
}: {
    label: string;
    children: ReactNode;
}) {
    return (
        <div>
            <div className="text-xs text-muted-foreground">{label}</div>
            <div className="font-medium">{children}</div>
        </div>
    );
}

function ChargeRow({ label, value }: { label: string; value: string | null }) {
    return (
        <div className="flex justify-between gap-3 text-sm">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="font-medium tabular-nums">{formatAmount(value)}</dd>
        </div>
    );
}

function parseAmount(value: string | null): number {
    if (value === null || value === '') {
        return 0;
    }

    const parsed = Number(value);

    return Number.isFinite(parsed) ? parsed : 0;
}

export default function PartloadDeliveryReceiptShow({
    permissions,
    deliveryReceipt,
    urls,
    communication = null,
}: Props) {
    const [deleteOpen, setDeleteOpen] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const [deleteErrors, setDeleteErrors] = useState<string[]>([]);

    const subTotal = useMemo(() => {
        return (
            parseAmount(deliveryReceipt.freight) +
            parseAmount(deliveryReceipt.handling_charge) +
            parseAmount(deliveryReceipt.delivery_charge) +
            parseAmount(deliveryReceipt.stationery_charge) +
            parseAmount(deliveryReceipt.demurrage) +
            parseAmount(deliveryReceipt.cartage_charge) +
            parseAmount(deliveryReceipt.other_charge)
        );
    }, [deliveryReceipt]);

    const gstOnLabel =
        GST_ON_LABEL[deliveryReceipt.gst_on] ?? deliveryReceipt.gst_on;

    const collectionCounterparty =
        deliveryReceipt.due_from_name ??
        deliveryReceipt.bank_account_name ??
        null;

    const storedGstRate = Number(deliveryReceipt.gst_rate);
    const storedGstAmount = parseAmount(deliveryReceipt.gst_amount);
    const showStoredGstFields =
        storedGstAmount > 0 || deliveryReceipt.gst_pay_by === 'Exempted';
    const showStoredGstPayBy =
        showStoredGstFields &&
        (storedGstAmount > 0 || deliveryReceipt.gst_pay_by === 'Exempted');

    const submitDelete = (remark: string) => {
        router.delete(urls.destroy, {
            data: { delete_remark: remark },
            preserveScroll: true,
            onStart: () => setDeleting(true),
            onFinish: () => setDeleting(false),
            onSuccess: () => setDeleteOpen(false),
            onError: (errors) =>
                setDeleteErrors([...new Set(Object.values(errors))]),
        });
    };

    return (
        <>
            <Head title={`Delivery Receipt ${deliveryReceipt.dr_number}`} />
            <AppIndexPage>
                <AppIndexListCard
                    title={`Delivery Receipt ${deliveryReceipt.dr_number}`}
                    toolbar={
                        <div className="flex flex-wrap gap-2">
                            <Button asChild variant="outline" size="sm">
                                <Link href={urls.index}>Back</Link>
                            </Button>
                            {permissions.can_edit ? (
                                <Button asChild size="sm">
                                    <Link href={urls.edit}>Edit</Link>
                                </Button>
                            ) : null}
                            <Button asChild variant="outline" size="sm">
                                <Link href={urls.print}>Print</Link>
                            </Button>
                            {permissions.can_delete ? (
                                <Button
                                    type="button"
                                    variant="destructive"
                                    size="sm"
                                    onClick={() => {
                                        setDeleteErrors([]);
                                        setDeleteOpen(true);
                                    }}
                                >
                                    Delete
                                </Button>
                            ) : null}
                        </div>
                    }
                >
                    <div className="space-y-4 p-4">
                        <PartloadBiltyFormSection
                            step={1}
                            title="Receipt Details"
                            accent="booking"
                        >
                            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                <DetailField label="Receipt No.">
                                    {deliveryReceipt.dr_number}
                                </DetailField>
                                <DetailField label="Date">
                                    {formatDisplayDate(
                                        deliveryReceipt.dr_date,
                                    ) ?? '—'}
                                </DetailField>
                                <DetailField label="Status">
                                    {deliveryReceipt.status_label ?? 'Posted'}
                                </DetailField>
                                <DetailField label="Haste">
                                    {deliveryReceipt.haste ?? '—'}
                                </DetailField>
                            </div>
                            {deliveryReceipt.remark ? (
                                <div className="mt-3 rounded-md border border-dashed bg-muted/15 px-3 py-2 text-sm">
                                    <span className="text-muted-foreground">
                                        Remark:{' '}
                                    </span>
                                    {deliveryReceipt.remark}
                                </div>
                            ) : null}
                            {deliveryReceipt.edit_remark ? (
                                <div className="mt-2 rounded-md border border-dashed bg-muted/15 px-3 py-2 text-sm">
                                    <span className="text-muted-foreground">
                                        Last edit remark:{' '}
                                    </span>
                                    {deliveryReceipt.edit_remark}
                                </div>
                            ) : null}
                        </PartloadBiltyFormSection>

                        <PartloadBiltyFormSection
                            step={2}
                            title="GR & Consignee Details"
                            accent="parties"
                        >
                            {deliveryReceipt.lr ? (
                                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                    <DetailField label="GR No.">
                                        {deliveryReceipt.lr.show_url ? (
                                            <Link
                                                href={
                                                    deliveryReceipt.lr.show_url
                                                }
                                                className="text-primary hover:underline"
                                            >
                                                {deliveryReceipt.lr.lr_number}
                                            </Link>
                                        ) : (
                                            deliveryReceipt.lr.lr_number
                                        )}
                                    </DetailField>
                                    <DetailField label="GR Date">
                                        {formatDisplayDate(
                                            deliveryReceipt.gr_date,
                                        ) ?? '—'}
                                    </DetailField>
                                    <DetailField label="Inward Received">
                                        {deliveryReceipt.inward?.inward_number
                                            ? `${deliveryReceipt.inward.inward_number}${
                                                  deliveryReceipt.received_date
                                                      ? ` · ${formatDisplayDate(deliveryReceipt.received_date)}`
                                                      : ''
                                              }`
                                            : (formatDisplayDate(
                                                  deliveryReceipt.received_date,
                                              ) ?? '—')}
                                    </DetailField>
                                    <DetailField label="Consignee">
                                        {deliveryReceipt.consignee_name ??
                                            deliveryReceipt.lr.consignee_name ??
                                            '—'}
                                    </DetailField>
                                    <DetailField label="Consignor">
                                        {deliveryReceipt.lr.consignor_name ??
                                            '—'}
                                    </DetailField>
                                    <DetailField label="Route">
                                        {deliveryReceipt.lr.from_station_name ??
                                            '—'}{' '}
                                        →{' '}
                                        {deliveryReceipt.lr.to_station_name ??
                                            '—'}
                                    </DetailField>
                                    <DetailField label="Goods">
                                        {deliveryReceipt.lr.goods_name ?? '—'}
                                    </DetailField>
                                    <DetailField label="Packages / Weight">
                                        {formatQuantity(
                                            deliveryReceipt.inward?.packages ??
                                                deliveryReceipt.lr.packages ??
                                                0,
                                        )}{' '}
                                        pkgs
                                        {deliveryReceipt.inward?.weight_kg ||
                                        deliveryReceipt.lr.weight_kg
                                            ? ` · ${
                                                  deliveryReceipt.inward
                                                      ?.weight_kg ??
                                                  deliveryReceipt.lr.weight_kg
                                              } kg`
                                            : ''}
                                    </DetailField>
                                    <DetailField label="Private Mark">
                                        {deliveryReceipt.private_marka ?? '—'}
                                    </DetailField>
                                    <DetailField label="Basis of Booking">
                                        {deliveryReceipt.basis_of_booking ??
                                            '—'}
                                    </DetailField>
                                    {deliveryReceipt.consignee_address ||
                                    deliveryReceipt.consignee_city ? (
                                        <div className="sm:col-span-2 lg:col-span-3">
                                            <DetailField label="Consignee Address">
                                                {[
                                                    deliveryReceipt.consignee_address,
                                                    deliveryReceipt.consignee_city,
                                                ]
                                                    .filter(Boolean)
                                                    .join(', ') || '—'}
                                            </DetailField>
                                        </div>
                                    ) : null}
                                </div>
                            ) : (
                                <p className="text-sm text-muted-foreground">
                                    No linked GR on this delivery receipt.
                                </p>
                            )}
                        </PartloadBiltyFormSection>

                        <PartloadBiltyFormSection
                            step={3}
                            title="Payment Details"
                            accent="shipment"
                        >
                            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                <DetailField label="Mode of Payment">
                                    {deliveryReceipt.payment_mode_label}
                                </DetailField>
                                <DetailField
                                    label={
                                        deliveryReceipt.due_from_name
                                            ? 'Payment Due From'
                                            : 'Cash / Bank Account'
                                    }
                                >
                                    {collectionCounterparty ?? '—'}
                                </DetailField>
                                <DetailField label="Collection Amount">
                                    {formatAmount(deliveryReceipt.final_amount)}
                                </DetailField>
                            </div>
                            {deliveryReceipt.collection_timing ? (
                                <p className="mt-2 text-xs text-muted-foreground">
                                    {deliveryReceipt.collection_timing}
                                </p>
                            ) : null}
                        </PartloadBiltyFormSection>

                        <PartloadBiltyFormSection
                            step={4}
                            title="Charges"
                            accent="charges"
                        >
                            <div className="grid gap-4 lg:grid-cols-2">
                                <dl className="space-y-2 rounded-md border bg-muted/15 p-3">
                                    <ChargeRow
                                        label="Freight"
                                        value={deliveryReceipt.freight}
                                    />
                                    <ChargeRow
                                        label="Handling Charge"
                                        value={deliveryReceipt.handling_charge}
                                    />
                                    <ChargeRow
                                        label="Delivery Charge"
                                        value={deliveryReceipt.delivery_charge}
                                    />
                                    <ChargeRow
                                        label="Stationery Charge"
                                        value={
                                            deliveryReceipt.stationery_charge
                                        }
                                    />
                                </dl>
                                <dl className="space-y-2 rounded-md border bg-muted/15 p-3">
                                    <ChargeRow
                                        label="Demurrage"
                                        value={deliveryReceipt.demurrage}
                                    />
                                    <ChargeRow
                                        label="Other Charge"
                                        value={deliveryReceipt.other_charge}
                                    />
                                    <ChargeRow
                                        label="Carriage Charge"
                                        value={deliveryReceipt.cartage_charge}
                                    />
                                    <div className="flex justify-between gap-3 border-t pt-2 text-sm font-semibold">
                                        <dt>Sub Total Amount</dt>
                                        <dd className="tabular-nums">
                                            {formatAmount(subTotal)}
                                        </dd>
                                    </div>
                                </dl>
                            </div>
                        </PartloadBiltyFormSection>

                        <PartloadBiltyFormSection
                            step={5}
                            title="GST & Final Amount"
                            accent="goods"
                        >
                            <div className="grid gap-4 lg:grid-cols-[1fr_16rem]">
                                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                    <DetailField label="GST On">
                                        {gstOnLabel}
                                    </DetailField>
                                    {showStoredGstFields ? (
                                        <DetailField
                                            label={`GST (${formatPercent(storedGstRate)})`}
                                        >
                                            {formatAmount(
                                                deliveryReceipt.gst_amount,
                                            )}
                                        </DetailField>
                                    ) : null}
                                    {showStoredGstPayBy ? (
                                        <DetailField label="GST Pay By">
                                            {deliveryReceipt.gst_pay_by}
                                        </DetailField>
                                    ) : null}
                                    <DetailField label="Less">
                                        {formatAmount(
                                            deliveryReceipt.less_amount,
                                        )}
                                    </DetailField>
                                </div>
                                <div className="rounded-md border bg-muted/20 p-3">
                                    <div className="text-xs font-medium tracking-wide text-muted-foreground uppercase">
                                        FINAL AMOUNT
                                    </div>
                                    <div className="mt-1 text-2xl font-semibold tabular-nums">
                                        {formatAmount(
                                            deliveryReceipt.final_amount,
                                        )}
                                    </div>
                                </div>
                            </div>
                        </PartloadBiltyFormSection>

                        {deliveryReceipt.accounting_voucher ? (
                            <div className="rounded-xl border px-4 py-3 text-sm">
                                <span className="text-muted-foreground">
                                    Accounting Voucher:{' '}
                                </span>
                                <Link
                                    href={
                                        deliveryReceipt.accounting_voucher
                                            .show_url
                                    }
                                    className="font-medium text-primary hover:underline"
                                >
                                    {
                                        deliveryReceipt.accounting_voucher
                                            .voucher_number
                                    }
                                </Link>{' '}
                                (
                                {
                                    deliveryReceipt.accounting_voucher
                                        .voucher_type
                                }{' '}
                                ·{' '}
                                {formatDisplayDate(
                                    deliveryReceipt.accounting_voucher
                                        .voucher_date,
                                )}{' '}
                                ·{' '}
                                {formatAmount(
                                    deliveryReceipt.accounting_voucher
                                        .total_debit,
                                )}
                                )
                            </div>
                        ) : null}
                    </div>
                </AppIndexListCard>
                <div className="mt-4">
                    <DocumentCommunicationPanel communication={communication} />
                </div>
            </AppIndexPage>

            {permissions.can_delete ? (
                <PartloadDeliveryReceiptDeleteDialog
                    open={deleteOpen}
                    onOpenChange={setDeleteOpen}
                    processing={deleting}
                    errors={deleteErrors}
                    target={{
                        drNumber: deliveryReceipt.dr_number,
                        drDate: deliveryReceipt.dr_date,
                        biltyNumber: deliveryReceipt.lr?.lr_number ?? null,
                        consignee:
                            deliveryReceipt.consignee_name ??
                            deliveryReceipt.lr?.consignee_name ??
                            null,
                        paymentModeLabel: deliveryReceipt.payment_mode_label,
                        finalAmount: deliveryReceipt.final_amount,
                        hasAccountingVoucher:
                            deliveryReceipt.accounting_voucher !== null,
                    }}
                    onConfirm={submitDelete}
                />
            ) : null}
        </>
    );
}
