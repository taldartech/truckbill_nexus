import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { DocumentCommunicationPanel } from '@/components/communications/document-communication-panel';
import type { DocumentCommunicationSummary } from '@/components/communications/types';
import { PartloadDeliveryReceiptDeleteDialog } from '@/components/partload/partload-delivery-receipt-dialogs';
import { Button } from '@/components/ui/button';
import { formatAmount, formatQuantity } from '@/lib/display-format';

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
        remark: string | null;
        edit_remark: string | null;
        lr: {
            id: string;
            lr_number: string;
            consignor_name: string | null;
            consignee_name: string | null;
            from_station_name: string | null;
            to_station_name: string | null;
            goods_name: string | null;
            packages: number | null;
            weight_kg?: string | null;
            show_url: string;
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

export default function PartloadDeliveryReceiptShow({
    permissions,
    deliveryReceipt,
    urls,
    communication = null,
}: Props) {
    const [deleteOpen, setDeleteOpen] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const [deleteErrors, setDeleteErrors] = useState<string[]>([]);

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
                                <Link href={urls.index}>Register</Link>
                            </Button>
                            <Button asChild variant="outline" size="sm">
                                <Link href={urls.print}>Print</Link>
                            </Button>
                            {permissions.can_edit ? (
                                <Button asChild size="sm">
                                    <Link href={urls.edit}>Edit</Link>
                                </Button>
                            ) : null}
                        </div>
                    }
                >
                    <div className="grid gap-3 p-4 text-sm md:grid-cols-3">
                        <div>
                            <div className="text-muted-foreground">Date</div>
                            <div className="font-medium">
                                {deliveryReceipt.dr_date}
                            </div>
                        </div>
                        <div>
                            <div className="text-muted-foreground">Status</div>
                            <div className="font-medium">
                                {deliveryReceipt.status_label ?? 'Posted'}
                            </div>
                        </div>
                        <div>
                            <div className="text-muted-foreground">
                                Collection
                            </div>
                            <div className="font-medium">
                                {deliveryReceipt.payment_mode_label}
                                {deliveryReceipt.due_from_name
                                    ? ` (${deliveryReceipt.due_from_name})`
                                    : ''}
                            </div>
                            {deliveryReceipt.collection_timing ? (
                                <p className="text-xs text-muted-foreground">
                                    {deliveryReceipt.collection_timing}
                                </p>
                            ) : null}
                        </div>
                        <div>
                            <div className="text-muted-foreground">Haste</div>
                            <div className="font-medium">
                                {deliveryReceipt.haste ?? '—'}
                            </div>
                        </div>
                        <div>
                            <div className="text-muted-foreground">
                                Private mark
                            </div>
                            <div className="font-medium">
                                {deliveryReceipt.private_marka ?? '—'}
                            </div>
                        </div>
                        <div>
                            <div className="text-muted-foreground">Basis</div>
                            <div className="font-medium">
                                {deliveryReceipt.basis_of_booking ?? '—'}
                            </div>
                        </div>
                        <div>
                            <div className="text-muted-foreground">
                                Private mark
                            </div>
                            <div className="font-medium">
                                {deliveryReceipt.private_marka ?? '—'}
                            </div>
                        </div>
                        <div>
                            <div className="text-muted-foreground">Basis</div>
                            <div className="font-medium">
                                {deliveryReceipt.basis_of_booking ?? '—'}
                            </div>
                        </div>
                        {deliveryReceipt.lr ? (
                            <>
                                <div>
                                    <div className="text-muted-foreground">
                                        Bilty No.
                                    </div>
                                    <Link
                                        href={deliveryReceipt.lr.show_url}
                                        className="font-medium text-primary hover:underline"
                                    >
                                        {deliveryReceipt.lr.lr_number}
                                    </Link>
                                </div>
                                <div>
                                    <div className="text-muted-foreground">
                                        Consignor → Consignee
                                    </div>
                                    <div className="font-medium">
                                        {deliveryReceipt.lr.consignor_name ??
                                            '—'}{' '}
                                        →{' '}
                                        {deliveryReceipt.lr.consignee_name ??
                                            '—'}
                                    </div>
                                </div>
                                <div>
                                    <div className="text-muted-foreground">
                                        Route & Goods
                                    </div>
                                    <div className="font-medium">
                                        {deliveryReceipt.lr.from_station_name ??
                                            '—'}{' '}
                                        →{' '}
                                        {deliveryReceipt.lr.to_station_name ??
                                            '—'}{' '}
                                        ({deliveryReceipt.lr.goods_name ?? '—'},{' '}
                                        {formatQuantity(
                                            deliveryReceipt.lr.packages ?? 0,
                                        )}{' '}
                                        pkgs
                                        {deliveryReceipt.lr.weight_kg
                                            ? `, ${deliveryReceipt.lr.weight_kg} kg`
                                            : ''}
                                        )
                                    </div>
                                </div>
                            </>
                        ) : null}
                    </div>

                    <div className="grid gap-2 border-t px-4 py-3 text-sm md:grid-cols-4">
                        <p>Freight: {formatAmount(deliveryReceipt.freight)}</p>
                        <p>
                            Handling:{' '}
                            {formatAmount(deliveryReceipt.handling_charge)}
                        </p>
                        <p>
                            Delivery:{' '}
                            {formatAmount(deliveryReceipt.delivery_charge)}
                        </p>
                        <p>
                            Stationery:{' '}
                            {formatAmount(deliveryReceipt.stationery_charge)}
                        </p>
                        <p>
                            Demurrage: {formatAmount(deliveryReceipt.demurrage)}
                        </p>
                        <p>
                            Cartage:{' '}
                            {formatAmount(deliveryReceipt.cartage_charge)}
                        </p>
                        <p>
                            Other: {formatAmount(deliveryReceipt.other_charge)}
                        </p>
                        <p>
                            GST ({deliveryReceipt.gst_pay_by},{' '}
                            {deliveryReceipt.gst_on}):{' '}
                            {formatAmount(deliveryReceipt.gst_amount)}
                        </p>
                        <p>Less: {formatAmount(deliveryReceipt.less_amount)}</p>
                        <p className="font-semibold">
                            Final Amount:{' '}
                            {formatAmount(deliveryReceipt.final_amount)}
                        </p>
                    </div>

                    {deliveryReceipt.accounting_voucher ? (
                        <div className="border-t px-4 py-3 text-sm">
                            Accounting Voucher:{' '}
                            <Link
                                href={
                                    deliveryReceipt.accounting_voucher.show_url
                                }
                                className="font-medium text-primary hover:underline"
                            >
                                {
                                    deliveryReceipt.accounting_voucher
                                        .voucher_number
                                }
                            </Link>{' '}
                            ({deliveryReceipt.accounting_voucher.voucher_type} ·{' '}
                            {formatAmount(
                                deliveryReceipt.accounting_voucher.total_debit,
                            )}
                            )
                        </div>
                    ) : null}

                    {permissions.can_delete ? (
                        <div className="border-t p-4">
                            <Button
                                type="button"
                                variant="destructive"
                                size="sm"
                                onClick={() => {
                                    setDeleteErrors([]);
                                    setDeleteOpen(true);
                                }}
                            >
                                Delete Delivery Receipt
                            </Button>
                        </div>
                    ) : null}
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
