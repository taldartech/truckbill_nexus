import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { DocumentCommunicationPanel } from '@/components/communications/document-communication-panel';
import type { DocumentCommunicationSummary } from '@/components/communications/types';
import {
    PartloadChallanCancelDialog,
    PartloadChallanDispatchDialog,
    PartloadInwardFromChallanDialog,
    type ChallanBiltyReview,
    type ChallanHeaderReview,
} from '@/components/partload/partload-challan-dialogs';
import { freightTermLabel } from '@/components/partload/partload-freight-term';
import { Button } from '@/components/ui/button';
import {
    formatAmount,
    formatWeightKg,
    formatQuantity,
} from '@/lib/display-format';
import { PartloadBiltyFormSection } from '@/pages/partload/bilties/partload-bilty-form-sections';

type Props = {
    permissions: {
        can_dispatch: boolean;
        can_cancel: boolean;
        can_create_inward: boolean;
        can_view_freight?: boolean;
    };
    challan: {
        id: string;
        challan_number: string;
        challan_date: string | null;
        status: string;
        status_label: string;
        ownership_mode: string;
        from_station_name: string | null;
        to_station_name: string | null;
        to_account_party_name: string | null;
        delivery_at_party_name?: string | null;
        vehicle_registration: string | null;
        driver_name: string | null;
        truck_freight: string | null;
        labour_charge: string | null;
        kat: string | null;
        home_delivery_charge: string | null;
        cash_received: string | null;
        cash_payment: string | null;
        crossing_freight: string | null;
        cartage_dalali_pf: string | null;
        gst_amount: string | null;
        to_pay_amount: string | null;
        paid_amount: string | null;
        total_packages: string;
        total_weight_kg: string;
        total_amount: string | null;
        remark: string | null;
        inward_id: string | null;
        to_station_id: string | null;
        partload_main_challan_id?: string | null;
        main_challan?: {
            number: string;
            status_label: string;
            url: string;
        } | null;
        lines: Array<{
            id: string;
            lr_number: string | null;
            line_type?: string | null;
            billing_customer_name: string | null;
            consignee_name?: string | null;
            to_station_id: string | null;
            to_station_name: string | null;
            packages: string;
            weight_kg: string;
            freight_amount: string | null;
            freight_payment_term: string | null;
            freight_payment_term_label: string | null;
        }>;
    };
    urls: {
        index: string;
        edit?: string | null;
        print?: string | null;
        dispatch: string | null;
        cancel: string | null;
        create_inward: string | null;
        create_inward_form?: string | null;
        create_main_challan?: string | null;
    };
    primaryOperation?: {
        kind: string;
        label: string;
        url: string;
    } | null;
    communication?: DocumentCommunicationSummary | null;
};

function ChargeRow({ label, value }: { label: string; value: string | null }) {
    return (
        <div className="flex justify-between gap-3 text-sm">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="font-medium tabular-nums">{formatAmount(value)}</dd>
        </div>
    );
}

export default function PartloadChallanShow({
    permissions,
    challan,
    urls,
    primaryOperation = null,
    communication = null,
}: Props) {
    const [openDialog, setOpenDialog] = useState<
        'dispatch' | 'cancel' | 'inward' | null
    >(null);
    const [processing, setProcessing] = useState(false);
    const [dialogErrors, setDialogErrors] = useState<string[]>([]);

    const header: ChallanHeaderReview = {
        challanNumber: challan.challan_number,
        challanDate: challan.challan_date,
        from: challan.from_station_name ?? '',
        to: challan.to_station_name ?? '',
        vehicle: challan.vehicle_registration ?? '—',
        driver: challan.driver_name ?? '—',
    };
    const bilties: ChallanBiltyReview[] = challan.lines.map((line) => ({
        id: line.id,
        biltyNumber: line.lr_number ?? '—',
        customer: line.billing_customer_name,
        to: line.to_station_name,
        packages: line.packages,
        weightKg: line.weight_kg,
        freight: line.freight_amount,
        term: line.freight_payment_term,
    }));
    const amount = (value: string | null) =>
        value === null ? null : Number(value || 0);

    const show = (dialog: 'dispatch' | 'cancel' | 'inward') => {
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
            <Head title={`Challan ${challan.challan_number}`} />
            <AppIndexPage>
                <AppIndexListCard
                    title={`Challan ${challan.challan_number}`}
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
                            {primaryOperation ? (
                                <Button
                                    asChild
                                    size="sm"
                                    className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                                >
                                    <Link href={primaryOperation.url}>
                                        {primaryOperation.label}
                                    </Link>
                                </Button>
                            ) : null}
                            {permissions.can_dispatch && urls.dispatch ? (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant={
                                        primaryOperation ? 'outline' : 'default'
                                    }
                                    className={
                                        primaryOperation
                                            ? undefined
                                            : 'bg-[#2FB36F] text-white hover:bg-[#279960]'
                                    }
                                    onClick={() => show('dispatch')}
                                >
                                    Dispatch
                                </Button>
                            ) : null}
                            {urls.create_main_challan ? (
                                <Button asChild variant="outline" size="sm">
                                    <Link href={urls.create_main_challan}>
                                        Create Main Challan
                                    </Link>
                                </Button>
                            ) : null}
                            {permissions.can_create_inward &&
                            urls.create_inward_form &&
                            primaryOperation?.kind !== 'create_inward' ? (
                                <Button asChild variant="outline" size="sm">
                                    <Link href={urls.create_inward_form}>
                                        Inward Entry
                                    </Link>
                                </Button>
                            ) : null}
                            {permissions.can_create_inward &&
                            urls.create_inward ? (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant={
                                        primaryOperation?.kind ===
                                        'create_inward'
                                            ? 'outline'
                                            : 'secondary'
                                    }
                                    onClick={() => show('inward')}
                                >
                                    Create Inward
                                </Button>
                            ) : null}
                            {permissions.can_cancel && urls.cancel ? (
                                <Button
                                    type="button"
                                    variant="destructive"
                                    size="sm"
                                    onClick={() => show('cancel')}
                                >
                                    Cancel Challan
                                </Button>
                            ) : null}
                        </div>
                    }
                >
                    <div className="space-y-4 p-4">
                        <PartloadBiltyFormSection
                            step={1}
                            title="Challan Details"
                            accent="booking"
                        >
                            <div className="grid gap-3 sm:grid-cols-3">
                                <div>
                                    <div className="text-xs text-muted-foreground">
                                        Challan Number
                                    </div>
                                    <div className="font-medium">
                                        {challan.challan_number}
                                    </div>
                                </div>
                                <div>
                                    <div className="text-xs text-muted-foreground">
                                        Challan Date
                                    </div>
                                    <div className="font-medium">
                                        {challan.challan_date ?? '—'}
                                    </div>
                                </div>
                                <div>
                                    <div className="text-xs text-muted-foreground">
                                        Status
                                    </div>
                                    <div className="font-medium">
                                        {challan.status_label}
                                    </div>
                                </div>
                                {challan.main_challan ? (
                                    <div className="sm:col-span-3">
                                        <div className="text-xs text-muted-foreground">
                                            Main Challan
                                        </div>
                                        <div className="font-medium">
                                            <Link
                                                href={challan.main_challan.url}
                                                className="text-[#2D8CFF] hover:underline"
                                            >
                                                {challan.main_challan.number}
                                            </Link>
                                            <span className="text-muted-foreground">
                                                {' '}
                                                ·{' '}
                                                {
                                                    challan.main_challan
                                                        .status_label
                                                }
                                            </span>
                                        </div>
                                    </div>
                                ) : null}
                            </div>
                        </PartloadBiltyFormSection>

                        <PartloadBiltyFormSection
                            step={2}
                            title="Route & Vehicle"
                            accent="parties"
                        >
                            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                <div>
                                    <div className="text-xs text-muted-foreground">
                                        From
                                    </div>
                                    <div className="font-medium">
                                        {challan.from_station_name}
                                    </div>
                                </div>
                                <div>
                                    <div className="text-xs text-muted-foreground">
                                        To
                                    </div>
                                    <div className="font-medium">
                                        {challan.to_station_name}
                                    </div>
                                </div>
                                <div>
                                    <div className="text-xs text-muted-foreground">
                                        Truck
                                    </div>
                                    <div className="font-medium">
                                        {challan.vehicle_registration}
                                    </div>
                                </div>
                                <div>
                                    <div className="text-xs text-muted-foreground">
                                        Driver
                                    </div>
                                    <div className="font-medium">
                                        {challan.driver_name}
                                    </div>
                                </div>
                            </div>
                        </PartloadBiltyFormSection>

                        <PartloadBiltyFormSection
                            step={3}
                            title="Bilty Details"
                            accent="goods"
                        >
                            <div className="-mx-3 -mb-3 overflow-x-auto border-t sm:-mx-4">
                                <table className="w-full min-w-[880px] text-left text-sm">
                                    <thead className="border-b bg-muted/40 text-muted-foreground">
                                        <tr>
                                            <th className="px-3 py-2 font-medium">
                                                GR / Bilty
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                Type
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                Customer
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                To
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                Packages
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                Weight (KG)
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                Freight
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                B.O.B.
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {challan.lines.map((line) => (
                                            <tr
                                                key={line.id}
                                                className="border-b last:border-0"
                                            >
                                                <td className="px-3 py-2 font-medium">
                                                    {line.lr_number}
                                                </td>
                                                <td className="px-3 py-2">
                                                    {line.line_type ??
                                                        'Booking'}
                                                </td>
                                                <td className="px-3 py-2">
                                                    {line.billing_customer_name ??
                                                        line.consignee_name}
                                                </td>
                                                <td className="px-3 py-2">
                                                    {line.to_station_name}
                                                </td>
                                                <td className="px-3 py-2">
                                                    {formatQuantity(
                                                        line.packages,
                                                    )}
                                                </td>
                                                <td className="px-3 py-2">
                                                    {formatWeightKg(
                                                        line.weight_kg,
                                                    )}
                                                </td>
                                                <td className="px-3 py-2">
                                                    {formatAmount(
                                                        line.freight_amount,
                                                    )}
                                                </td>
                                                <td className="px-3 py-2">
                                                    {line.freight_payment_term_label ??
                                                        freightTermLabel(
                                                            line.freight_payment_term,
                                                        )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </PartloadBiltyFormSection>

                        <PartloadBiltyFormSection
                            step={4}
                            title="Charges & Total"
                            accent="charges"
                        >
                            <div className="grid gap-4 lg:grid-cols-2">
                                <dl className="space-y-2 rounded-md border bg-muted/15 p-3">
                                    <div className="flex justify-between gap-3 text-sm">
                                        <dt className="text-muted-foreground">
                                            Total Weight (KG)
                                        </dt>
                                        <dd className="font-medium tabular-nums">
                                            {formatWeightKg(
                                                challan.total_weight_kg,
                                            )}
                                        </dd>
                                    </div>
                                    <div className="flex justify-between gap-3 text-sm">
                                        <dt className="text-muted-foreground">
                                            Total Nugs (packages)
                                        </dt>
                                        <dd className="font-medium tabular-nums">
                                            {formatQuantity(
                                                challan.total_packages,
                                            )}
                                        </dd>
                                    </div>
                                    <ChargeRow
                                        label="To Pay Amount"
                                        value={challan.to_pay_amount}
                                    />
                                    <ChargeRow
                                        label="Paid Amt / Adv. Rec."
                                        value={challan.paid_amount}
                                    />
                                    <ChargeRow
                                        label="Crossing Freight"
                                        value={challan.crossing_freight}
                                    />
                                    <ChargeRow
                                        label="Cartage / Dalali / PF"
                                        value={challan.cartage_dalali_pf}
                                    />
                                    <ChargeRow
                                        label="GST Tax"
                                        value={challan.gst_amount}
                                    />
                                </dl>
                                <dl className="space-y-2 rounded-md border p-3">
                                    <ChargeRow
                                        label="Labour Commission"
                                        value={challan.labour_charge}
                                    />
                                    <ChargeRow
                                        label="Kat"
                                        value={challan.kat}
                                    />
                                    <ChargeRow
                                        label="Home Delivery"
                                        value={challan.home_delivery_charge}
                                    />
                                    <ChargeRow
                                        label="Truck Freight"
                                        value={challan.truck_freight}
                                    />
                                    <ChargeRow
                                        label="Cash Receive"
                                        value={challan.cash_received}
                                    />
                                    <ChargeRow
                                        label="Cash Paid"
                                        value={challan.cash_payment}
                                    />
                                    <ChallanTotalRow
                                        total={challan.total_amount}
                                    />
                                    <div className="flex justify-between gap-3 border-t pt-2 text-sm">
                                        <dt className="text-muted-foreground">
                                            To (Account)
                                        </dt>
                                        <dd className="font-medium">
                                            {challan.to_account_party_name ??
                                                '—'}
                                        </dd>
                                    </div>
                                    <div className="flex justify-between gap-3 text-sm">
                                        <dt className="text-muted-foreground">
                                            Delivery At
                                        </dt>
                                        <dd className="font-medium">
                                            {challan.delivery_at_party_name ??
                                                '—'}
                                        </dd>
                                    </div>
                                </dl>
                            </div>
                        </PartloadBiltyFormSection>

                        {challan.remark ? (
                            <PartloadBiltyFormSection
                                step={5}
                                title="Remark"
                                accent="shipment"
                            >
                                <p className="text-sm whitespace-pre-wrap">
                                    {challan.remark}
                                </p>
                            </PartloadBiltyFormSection>
                        ) : null}
                    </div>
                </AppIndexListCard>
                <div className="mt-4">
                    <DocumentCommunicationPanel communication={communication} />
                </div>
            </AppIndexPage>

            {urls.dispatch ? (
                <PartloadChallanDispatchDialog
                    open={openDialog === 'dispatch'}
                    onOpenChange={closeDialog}
                    processing={processing}
                    errors={dialogErrors}
                    header={header}
                    bilties={bilties}
                    settlement={{
                        toPay: amount(challan.to_pay_amount),
                        paid: amount(challan.paid_amount),
                        crossingFreight: amount(challan.crossing_freight),
                        truckFreight: amount(challan.truck_freight),
                        labourCharge: amount(challan.labour_charge),
                        kat: amount(challan.kat),
                        homeDeliveryCharge: amount(
                            challan.home_delivery_charge,
                        ),
                        otherCharge: null,
                        cashPaid: amount(challan.cash_payment),
                        cashReceived: amount(challan.cash_received),
                        cartageDalaliPf: amount(challan.cartage_dalali_pf),
                        gstAmount: amount(challan.gst_amount),
                        netTotal: amount(challan.total_amount),
                        settlementParty: challan.to_account_party_name,
                    }}
                    onConfirm={() =>
                        router.post(urls.dispatch!, {}, visitOptions)
                    }
                />
            ) : null}

            {urls.cancel ? (
                <PartloadChallanCancelDialog
                    open={openDialog === 'cancel'}
                    onOpenChange={closeDialog}
                    processing={processing}
                    errors={dialogErrors}
                    header={header}
                    statusLabel={challan.status_label}
                    isDispatched={
                        challan.status === 'created' ||
                        challan.status === 'in_progress'
                    }
                    biltyCount={challan.lines.length}
                    toPay={challan.to_pay_amount}
                    total={challan.total_amount}
                    onConfirm={(remark) =>
                        router.post(
                            urls.cancel!,
                            { cancellation_remark: remark },
                            visitOptions,
                        )
                    }
                />
            ) : null}

            {urls.create_inward ? (
                <PartloadInwardFromChallanDialog
                    open={openDialog === 'inward'}
                    onOpenChange={closeDialog}
                    processing={processing}
                    errors={dialogErrors}
                    header={header}
                    lines={bilties.map((bilty, index) => ({
                        ...bilty,
                        disposition:
                            challan.lines[index].to_station_id ===
                            challan.to_station_id
                                ? 'delivery'
                                : 'forward',
                    }))}
                    onConfirm={() =>
                        router.post(
                            urls.create_inward!,
                            { partload_challan_id: challan.id },
                            visitOptions,
                        )
                    }
                />
            ) : null}
        </>
    );
}

function ChallanTotalRow({ total }: { total: string | null }) {
    return (
        <div className="flex justify-between gap-3 border-t pt-2">
            <dt className="font-semibold">TOTAL</dt>
            <dd className="text-base font-bold text-[#2FB36F] tabular-nums">
                {formatAmount(total)}
            </dd>
        </div>
    );
}
