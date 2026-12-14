import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { DocumentCommunicationPanel } from '@/components/communications/document-communication-panel';
import type { DocumentCommunicationSummary } from '@/components/communications/types';
import type { ChallanHeaderReview } from '@/components/partload/partload-challan-dialogs';
import {
    PartloadMainChallanCancelDialog,
    PartloadMainChallanDispatchDialog,
    type MainChallanChallanReview,
} from '@/components/partload/partload-main-challan-dialogs';
import { Button } from '@/components/ui/button';
import { formatDisplayDate } from '@/lib/dates';
import {
    formatAmount,
    formatWeightKg,
    formatQuantity,
} from '@/lib/display-format';

type Props = {
    permissions: {
        can_dispatch: boolean;
        can_cancel: boolean;
        can_view_freight?: boolean;
    };
    mainChallan: {
        main_challan_number: string;
        main_challan_date: string | null;
        status_label: string;
        from_station_name: string | null;
        to_station_name: string | null;
        vehicle_registration: string | null;
        driver_name: string | null;
        truck_freight: string | null;
        labour_charge: string | null;
        kat: string | null;
        home_delivery_charge: string | null;
        other_charge: string | null;
        cash_received: string | null;
        cash_paid: string | null;
        crossing_freight: string | null;
        cartage_dalali_pf: string | null;
        gst_amount: string | null;
        paid_amount: string | null;
        total_packages: string;
        total_weight_kg: string;
        to_pay_amount: string | null;
        total_amount: string | null;
        remark: string | null;
        created_by_name?: string | null;
        lines: Array<{
            id: string;
            challan_number: string | null;
            challan_date: string | null;
            challan_status: string | null;
            challan_status_label: string | null;
            from_station_name: string | null;
            to_station_name: string | null;
            vehicle_registration: string | null;
            total_packages: string;
            total_weight_kg: string;
            to_pay_amount: string | null;
            paid_amount: string | null;
            total_amount: string | null;
            urls: { show: string | null };
        }>;
    };
    urls: {
        index: string;
        edit?: string | null;
        print?: string | null;
        dispatch: string | null;
        cancel: string | null;
    };
    communication?: DocumentCommunicationSummary | null;
};

export default function PartloadMainChallanShow({
    permissions,
    mainChallan,
    urls,
    communication = null,
}: Props) {
    const [openDialog, setOpenDialog] = useState<'dispatch' | 'cancel' | null>(
        null,
    );
    const [processing, setProcessing] = useState(false);
    const [dialogErrors, setDialogErrors] = useState<string[]>([]);

    const header: ChallanHeaderReview = {
        challanNumber: mainChallan.main_challan_number,
        challanDate: mainChallan.main_challan_date,
        from: mainChallan.from_station_name ?? '',
        to: mainChallan.to_station_name ?? '',
        vehicle: mainChallan.vehicle_registration ?? '—',
        driver: mainChallan.driver_name ?? '—',
    };
    const challans: MainChallanChallanReview[] = mainChallan.lines.map(
        (line) => ({
            id: line.id,
            challanNumber: line.challan_number ?? '—',
            challanDate: line.challan_date,
            from: line.from_station_name,
            to: line.to_station_name,
            vehicle: line.vehicle_registration,
            packages: line.total_packages,
            weightKg: line.total_weight_kg,
            toPay: line.to_pay_amount,
            paid: line.paid_amount,
        }),
    );
    const amount = (value: string | null) =>
        value === null ? null : Number(value || 0);

    const show = (dialog: 'dispatch' | 'cancel') => {
        setDialogErrors([]);
        setOpenDialog(dialog);
    };
    const closeDialog = (open: boolean) => {
        if (!open) {
            setOpenDialog(null);
        }
    };
    const visitOptions = {
        preserveScroll: true,
        onStart: () => setProcessing(true),
        onFinish: () => setProcessing(false),
        onSuccess: () => setOpenDialog(null),
        onError: (errors: Record<string, string>) =>
            setDialogErrors([...new Set(Object.values(errors))]),
    };

    return (
        <>
            <Head title={`Main Challan ${mainChallan.main_challan_number}`} />
            <AppIndexPage>
                <AppIndexListCard
                    title={`Main Challan ${mainChallan.main_challan_number}`}
                    toolbar={
                        <div className="flex flex-wrap gap-2">
                            <Button asChild variant="outline" size="sm">
                                <Link href={urls.index}>Register</Link>
                            </Button>
                            {urls.edit ? (
                                <Button asChild variant="outline" size="sm">
                                    <Link href={urls.edit}>Edit</Link>
                                </Button>
                            ) : null}
                            {urls.print ? (
                                <Button asChild variant="outline" size="sm">
                                    <Link href={urls.print}>Print</Link>
                                </Button>
                            ) : null}
                            {urls.dispatch && permissions.can_dispatch ? (
                                <Button
                                    type="button"
                                    size="sm"
                                    onClick={() => show('dispatch')}
                                >
                                    Dispatch
                                </Button>
                            ) : null}
                        </div>
                    }
                >
                    <div className="grid gap-4 p-4 lg:grid-cols-[minmax(0,1fr)_18rem]">
                        <div className="space-y-4">
                            <dl className="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-3">
                                {(
                                    [
                                        [
                                            'Date',
                                            formatDisplayDate(
                                                mainChallan.main_challan_date,
                                            ),
                                        ],
                                        [
                                            'From Station',
                                            mainChallan.from_station_name ??
                                                '—',
                                        ],
                                        [
                                            'To Station',
                                            mainChallan.to_station_name ?? '—',
                                        ],
                                        [
                                            'Truck Number',
                                            mainChallan.vehicle_registration ??
                                                '—',
                                        ],
                                        [
                                            'Driver',
                                            mainChallan.driver_name ?? '—',
                                        ],
                                        ['Status', mainChallan.status_label],
                                        [
                                            'Remark',
                                            mainChallan.remark?.trim()
                                                ? mainChallan.remark
                                                : '—',
                                        ],
                                    ] as const
                                ).map(([label, value]) => (
                                    <div key={label}>
                                        <dt className="text-muted-foreground">
                                            {label}
                                        </dt>
                                        <dd className="font-medium">{value}</dd>
                                    </div>
                                ))}
                            </dl>
                            <div className="overflow-x-auto rounded-md border">
                                <table className="w-full min-w-[760px] text-left text-sm">
                                    <thead className="border-b text-muted-foreground">
                                        <tr>
                                            <th className="px-3 py-2 font-medium">
                                                #
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                Challan No
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                Date
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                From Station
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                To Station
                                            </th>
                                            <th className="px-3 py-2 text-right font-medium">
                                                Packages
                                            </th>
                                            <th className="px-3 py-2 text-right font-medium">
                                                Weight
                                            </th>
                                            <th className="px-3 py-2 text-right font-medium">
                                                Amount
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {mainChallan.lines.map(
                                            (line, index) => (
                                                <tr
                                                    key={line.id}
                                                    className="border-b last:border-0"
                                                >
                                                    <td className="px-3 py-2">
                                                        {index + 1}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {line.urls.show ? (
                                                            <Link
                                                                href={
                                                                    line.urls
                                                                        .show
                                                                }
                                                                className="text-primary hover:underline"
                                                            >
                                                                {
                                                                    line.challan_number
                                                                }
                                                            </Link>
                                                        ) : (
                                                            line.challan_number
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {formatDisplayDate(
                                                            line.challan_date,
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {line.from_station_name ??
                                                            '—'}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {line.to_station_name ??
                                                            '—'}
                                                    </td>
                                                    <td className="px-3 py-2 text-right tabular-nums">
                                                        {formatQuantity(
                                                            line.total_packages,
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2 text-right tabular-nums">
                                                        {formatWeightKg(
                                                            line.total_weight_kg,
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2 text-right tabular-nums">
                                                        {formatAmount(
                                                            line.total_amount,
                                                        )}
                                                    </td>
                                                </tr>
                                            ),
                                        )}
                                        {mainChallan.lines.length === 0 ? (
                                            <tr>
                                                <td
                                                    className="px-3 py-6 text-muted-foreground"
                                                    colSpan={8}
                                                >
                                                    No challans loaded
                                                </td>
                                            </tr>
                                        ) : null}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                        <aside className="space-y-2 rounded-md border bg-muted/15 p-3 text-sm">
                            <h2 className="font-semibold">Charges & Total</h2>
                            <dl className="space-y-1.5">
                                {(
                                    [
                                        [
                                            'Crossing Freight',
                                            mainChallan.crossing_freight,
                                        ],
                                        [
                                            'Truck Freight',
                                            mainChallan.truck_freight,
                                        ],
                                        ['Labour', mainChallan.labour_charge],
                                        ['Kat', mainChallan.kat],
                                        [
                                            'Home Delivery',
                                            mainChallan.home_delivery_charge,
                                        ],
                                        [
                                            'Cartage/Dalali/PF',
                                            mainChallan.cartage_dalali_pf,
                                        ],
                                        ['GST', mainChallan.gst_amount],
                                        [
                                            'Cash Received',
                                            mainChallan.cash_received,
                                        ],
                                        ['Cash Paid', mainChallan.cash_paid],
                                        ['To Pay', mainChallan.to_pay_amount],
                                        ['Paid', mainChallan.paid_amount],
                                    ] as const
                                ).map(([label, value]) => (
                                    <div
                                        key={label}
                                        className="flex justify-between gap-3"
                                    >
                                        <dt className="text-muted-foreground">
                                            {label}
                                        </dt>
                                        <dd className="tabular-nums">
                                            {formatAmount(value)}
                                        </dd>
                                    </div>
                                ))}
                            </dl>
                            <div className="flex justify-between gap-3 border-t pt-2 font-semibold">
                                <span>Total Amount</span>
                                <span className="tabular-nums">
                                    {formatAmount(mainChallan.total_amount)}
                                </span>
                            </div>
                            {mainChallan.created_by_name ? (
                                <p className="pt-2 text-xs text-muted-foreground">
                                    Prepared by {mainChallan.created_by_name}
                                </p>
                            ) : null}
                        </aside>
                    </div>

                    {urls.cancel && permissions.can_cancel ? (
                        <div className="border-t p-4">
                            <Button
                                type="button"
                                variant="destructive"
                                onClick={() => show('cancel')}
                            >
                                Cancel Main Challan
                            </Button>
                        </div>
                    ) : null}
                </AppIndexListCard>
                <div className="mt-4">
                    <DocumentCommunicationPanel communication={communication} />
                </div>
            </AppIndexPage>

            {urls.dispatch ? (
                <PartloadMainChallanDispatchDialog
                    open={openDialog === 'dispatch'}
                    onOpenChange={closeDialog}
                    processing={processing}
                    errors={dialogErrors}
                    header={header}
                    challans={challans}
                    settlement={{
                        toPay: amount(mainChallan.to_pay_amount),
                        paid: amount(mainChallan.paid_amount),
                        crossingFreight: amount(mainChallan.crossing_freight),
                        truckFreight: amount(mainChallan.truck_freight),
                        labourCharge: amount(mainChallan.labour_charge),
                        kat: amount(mainChallan.kat),
                        homeDeliveryCharge: amount(
                            mainChallan.home_delivery_charge,
                        ),
                        otherCharge: null,
                        cashPaid: amount(mainChallan.cash_paid),
                        cashReceived: amount(mainChallan.cash_received),
                        cartageDalaliPf: amount(mainChallan.cartage_dalali_pf),
                        gstAmount: amount(mainChallan.gst_amount),
                        netTotal: amount(mainChallan.total_amount),
                        settlementParty: null,
                    }}
                    onConfirm={() =>
                        router.post(urls.dispatch!, {}, visitOptions)
                    }
                />
            ) : null}

            {urls.cancel ? (
                <PartloadMainChallanCancelDialog
                    open={openDialog === 'cancel'}
                    onOpenChange={closeDialog}
                    processing={processing}
                    errors={dialogErrors}
                    header={header}
                    statusLabel={mainChallan.status_label}
                    challanCount={mainChallan.lines.length}
                    total={mainChallan.total_amount}
                    onConfirm={(remark) =>
                        router.post(
                            urls.cancel!,
                            { cancellation_remark: remark },
                            visitOptions,
                        )
                    }
                />
            ) : null}
        </>
    );
}
