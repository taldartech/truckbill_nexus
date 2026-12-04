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
import { formatAmount } from '@/lib/display-format';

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
        to_account_party_name: string | null;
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
                                    <Link href={urls.edit}>Edit Draft</Link>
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
                    <div className="grid gap-3 p-4 text-sm md:grid-cols-3">
                        <div>
                            <div className="text-muted-foreground">Date</div>
                            <div className="font-medium">
                                {formatDisplayDate(
                                    mainChallan.main_challan_date,
                                )}
                            </div>
                        </div>
                        <div>
                            <div className="text-muted-foreground">Status</div>
                            <div className="font-medium">
                                {mainChallan.status_label}
                            </div>
                        </div>
                        <div>
                            <div className="text-muted-foreground">Route</div>
                            <div className="font-medium">
                                {mainChallan.from_station_name} →{' '}
                                {mainChallan.to_station_name}
                            </div>
                        </div>
                        <div>
                            <div className="text-muted-foreground">Vehicle</div>
                            <div className="font-medium">
                                {mainChallan.vehicle_registration}
                            </div>
                        </div>
                        <div>
                            <div className="text-muted-foreground">Driver</div>
                            <div className="font-medium">
                                {mainChallan.driver_name}
                            </div>
                        </div>
                        <div>
                            <div className="text-muted-foreground">Total</div>
                            <div className="font-medium">
                                {formatAmount(mainChallan.total_amount)}
                            </div>
                        </div>
                    </div>

                    <div className="overflow-x-auto border-t">
                        <table className="w-full min-w-[720px] text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="px-3 py-2 font-medium">
                                        Challan
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Route
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Vehicle
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Status
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {mainChallan.lines.map((line) => (
                                    <tr
                                        key={line.id}
                                        className="border-b last:border-0"
                                    >
                                        <td className="px-3 py-2">
                                            {line.urls.show ? (
                                                <Link
                                                    href={line.urls.show}
                                                    className="text-primary hover:underline"
                                                >
                                                    {line.challan_number}
                                                </Link>
                                            ) : (
                                                line.challan_number
                                            )}
                                        </td>
                                        <td className="px-3 py-2">
                                            {line.from_station_name} →{' '}
                                            {line.to_station_name}
                                        </td>
                                        <td className="px-3 py-2">
                                            {line.vehicle_registration}
                                        </td>
                                        <td className="px-3 py-2">
                                            {line.challan_status_label ?? '—'}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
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
                        otherCharge: amount(mainChallan.other_charge),
                        cashPaid: amount(mainChallan.cash_paid),
                        cashReceived: amount(mainChallan.cash_received),
                        cartageDalaliPf: amount(mainChallan.cartage_dalali_pf),
                        gstAmount: amount(mainChallan.gst_amount),
                        netTotal: amount(mainChallan.total_amount),
                        settlementParty: mainChallan.to_account_party_name,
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
