import { Head } from '@inertiajs/react';
import {
    PartloadLegacyCompanyHeader,
    PartloadLegacyPrintShell,
} from '@/components/partload/partload-legacy-print-chrome';
import {
    PartloadChallanSheet,
    formatChallanDate,
} from '@/components/partload/partload-challan-sheet';
import {
    formatAmount,
    formatKgAsMt,
    formatQuantity,
} from '@/lib/display-format';
import {
    isLegacyPartloadLayout,
    type PrintTemplateProps,
} from '@/lib/print-template';

type ChildLine = {
    id: string;
    challan_number: string | null;
    to_station_name: string | null;
    total_packages?: string;
    total_weight_kg?: string;
    paid_amount: string | null;
    to_pay_amount: string | null;
    labour_charge: string | null;
    kat: string | null;
    home_delivery_charge: string | null;
    crossing_freight: string | null;
    truck_freight: string | null;
    total_amount: string | null;
};

type Props = {
    company: {
        name: string;
        gstin?: string | null;
        registered_address?: string | null;
        mobile?: string | null;
        logo_url?: string | null;
        signature_url?: string | null;
    };
    branch: {
        name: string;
        address?: string | null;
        contact_number?: string | null;
    };
    permissions?: {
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
        to_account_party_name?: string | null;
        prepared_by?: string | null;
        truck_freight: string | null;
        labour_charge: string | null;
        kat: string | null;
        home_delivery_charge: string | null;
        other_charge: string | null;
        cash_received: string | null;
        cash_paid: string | null;
        crossing_freight?: string | null;
        cartage_dalali_pf?: string | null;
        gst_amount?: string | null;
        to_pay_amount: string | null;
        paid_amount: string | null;
        total_packages: string;
        total_weight_kg: string;
        total_amount: string | null;
        remark: string | null;
        lines: ChildLine[];
    };
    urls: { show: string; pdf?: string };
    printTemplate?: PrintTemplateProps;
};

export default function PartloadMainChallanPrint({
    company,
    branch,
    mainChallan,
    urls,
    printTemplate,
}: Props) {
    const legacy = isLegacyPartloadLayout(printTemplate);
    const isManifest = printTemplate?.layout_variant === 'manifest';
    const isClonedMainChallan =
        printTemplate?.layout_variant === 'partload_main_challan' ||
        printTemplate?.template_key === 'partload_main_challan';

    const num = (v: string | null | undefined) => {
        const p = Number.parseFloat(v || '0');
        return Number.isNaN(p) ? 0 : p;
    };
    const totalBookingFreight = mainChallan.lines.reduce(
        (sum, l) => sum + num(l.paid_amount) + num(l.to_pay_amount),
        0,
    );
    const linesCrossing = mainChallan.lines.reduce(
        (sum, l) => sum + num(l.crossing_freight),
        0,
    );
    const crossingFreight =
        mainChallan.crossing_freight !== undefined &&
        mainChallan.crossing_freight !== null
            ? num(mainChallan.crossing_freight)
            : linesCrossing;
    const totalPaidFrt = mainChallan.lines.reduce(
        (sum, l) => sum + num(l.paid_amount),
        0,
    );
    const totalToPayFrt = mainChallan.lines.reduce(
        (sum, l) => sum + num(l.to_pay_amount),
        0,
    );
    const totalLabCro = mainChallan.lines.reduce(
        (sum, l) => sum + num(l.labour_charge) + num(l.crossing_freight),
        0,
    );
    const totalKatHd = mainChallan.lines.reduce(
        (sum, l) => sum + num(l.kat) + num(l.home_delivery_charge),
        0,
    );
    const totalBalFrt = mainChallan.lines.reduce(
        (sum, l) =>
            sum +
            num(l.to_pay_amount) +
            num(l.crossing_freight) -
            num(l.labour_charge) -
            num(l.kat) -
            num(l.home_delivery_charge),
        0,
    );
    const addressLine = [
        branch.address || company.registered_address,
        branch.contact_number || company.mobile
            ? `Phone: ${branch.contact_number || company.mobile}`
            : null,
    ]
        .filter(Boolean)
        .join(', ');

    return (
        <>
            <Head
                title={`Print Main Challan ${mainChallan.main_challan_number}`}
            />
            <PartloadLegacyPrintShell
                printTemplate={printTemplate}
                backHref={urls.show}
                printLabel="Print Main Challan"
                pdfDownloadUrl={urls.pdf}
                className={isManifest ? 'mx-auto max-w-6xl' : undefined}
                hideFooterBranding={isClonedMainChallan}
            >
                {isClonedMainChallan ? (
                    <PartloadChallanSheet
                        companyName={company.name}
                        logoUrl={company.logo_url}
                        addressLine={addressLine}
                        documentTitle="MAIN CHALLAN"
                        numberLabel="Main Challan No"
                        documentNumber={mainChallan.main_challan_number}
                        dateLabel={formatChallanDate(
                            mainChallan.main_challan_date,
                        )}
                        vehicleNumber={mainChallan.vehicle_registration}
                        driverName={mainChallan.driver_name}
                        fromStation={mainChallan.from_station_name}
                        toStation={mainChallan.to_station_name}
                        bookingFreight={totalBookingFreight}
                        crossingFreight={crossingFreight}
                        gstAmount={mainChallan.gst_amount ?? null}
                        cartageDalaliPf={mainChallan.cartage_dalali_pf ?? null}
                        paidAmount={mainChallan.paid_amount}
                        labourCharge={mainChallan.labour_charge}
                        kat={mainChallan.kat}
                        homeDeliveryCharge={mainChallan.home_delivery_charge}
                        truckFreight={mainChallan.truck_freight}
                        cashReceived={mainChallan.cash_received}
                        cashPaid={mainChallan.cash_paid}
                        totalAmount={mainChallan.total_amount}
                        payByName={mainChallan.to_account_party_name}
                        remark={mainChallan.remark}
                        preparedBy={mainChallan.prepared_by}
                    >
                        <table className="w-full border-collapse text-[10px]">
                            <thead>
                                <tr className="bg-slate-100">
                                    <th className="border border-black px-1.5 py-1 text-left">
                                        S.N.
                                    </th>
                                    <th className="border border-black px-1.5 py-1 text-left">
                                        Challan No.
                                    </th>
                                    <th className="border border-black px-1.5 py-1 text-left">
                                        To Station
                                    </th>
                                    <th className="border border-black px-1.5 py-1 text-right">
                                        Nugs
                                    </th>
                                    <th className="border border-black px-1.5 py-1 text-right">
                                        Weight
                                    </th>
                                    <th className="border border-black px-1.5 py-1 text-right">
                                        Paid Frt
                                    </th>
                                    <th className="border border-black px-1.5 py-1 text-right">
                                        To Pay Frt
                                    </th>
                                    <th className="border border-black px-1.5 py-1 text-right">
                                        Lab/Cro
                                    </th>
                                    <th className="border border-black px-1.5 py-1 text-right">
                                        Kat/HD
                                    </th>
                                    <th className="border border-black px-1.5 py-1 text-right">
                                        Balance Freight
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {mainChallan.lines.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={10}
                                            className="border border-black px-2 py-2 text-center"
                                        >
                                            No challans linked.
                                        </td>
                                    </tr>
                                ) : (
                                    mainChallan.lines.map((line, idx) => {
                                        const labCro =
                                            num(line.labour_charge) +
                                            num(line.crossing_freight);
                                        const katHd =
                                            num(line.kat) +
                                            num(line.home_delivery_charge);
                                        const balFrt =
                                            num(line.to_pay_amount) +
                                            num(line.crossing_freight) -
                                            num(line.labour_charge) -
                                            num(line.kat) -
                                            num(line.home_delivery_charge);
                                        return (
                                            <tr key={line.id}>
                                                <td className="border border-black px-1.5 py-1 text-right">
                                                    {idx + 1}
                                                </td>
                                                <td className="border border-black px-1.5 py-1">
                                                    {line.challan_number ?? '—'}
                                                </td>
                                                <td className="border border-black px-1.5 py-1">
                                                    {line.to_station_name ??
                                                        '—'}
                                                </td>
                                                <td className="border border-black px-1.5 py-1 text-right">
                                                    {formatQuantity(
                                                        line.total_packages ??
                                                            '0',
                                                    )}
                                                </td>
                                                <td className="border border-black px-1.5 py-1 text-right">
                                                    {formatKgAsMt(
                                                        line.total_weight_kg ??
                                                            '0',
                                                    )}
                                                </td>
                                                <td className="border border-black px-1.5 py-1 text-right">
                                                    {formatAmount(
                                                        line.paid_amount,
                                                    )}
                                                </td>
                                                <td className="border border-black px-1.5 py-1 text-right">
                                                    {formatAmount(
                                                        line.to_pay_amount,
                                                    )}
                                                </td>
                                                <td className="border border-black px-1.5 py-1 text-right">
                                                    {labCro.toFixed(2)}
                                                </td>
                                                <td className="border border-black px-1.5 py-1 text-right">
                                                    {katHd.toFixed(2)}
                                                </td>
                                                <td className="border border-black px-1.5 py-1 text-right">
                                                    {formatAmount(
                                                        String(balFrt),
                                                    )}
                                                </td>
                                            </tr>
                                        );
                                    })
                                )}
                            </tbody>
                            {mainChallan.lines.length > 0 ? (
                                <tfoot>
                                    <tr className="font-bold">
                                        <td
                                            colSpan={3}
                                            className="border border-black px-1.5 py-1"
                                        >
                                            Total :-
                                        </td>
                                        <td className="border border-black px-1.5 py-1 text-right">
                                            {formatQuantity(
                                                mainChallan.total_packages,
                                            )}
                                        </td>
                                        <td className="border border-black px-1.5 py-1 text-right">
                                            {formatKgAsMt(
                                                mainChallan.total_weight_kg,
                                            )}
                                        </td>
                                        <td className="border border-black px-1.5 py-1 text-right">
                                            {formatAmount(String(totalPaidFrt))}
                                        </td>
                                        <td className="border border-black px-1.5 py-1 text-right">
                                            {formatAmount(
                                                String(totalToPayFrt),
                                            )}
                                        </td>
                                        <td className="border border-black px-1.5 py-1 text-right">
                                            {totalLabCro.toFixed(2)}
                                        </td>
                                        <td className="border border-black px-1.5 py-1 text-right">
                                            {totalKatHd.toFixed(2)}
                                        </td>
                                        <td className="border border-black px-1.5 py-1 text-right">
                                            {formatAmount(String(totalBalFrt))}
                                        </td>
                                    </tr>
                                </tfoot>
                            ) : null}
                        </table>
                    </PartloadChallanSheet>
                ) : (
                    <>
                        <PartloadLegacyCompanyHeader
                    company={company}
                    branch={branch}
                    documentTitle={
                        isManifest
                            ? 'HUB MANIFEST — MAIN CHALLAN'
                            : 'MAIN CHALLAN'
                    }
                    subtitle={`Main Challan No. ${mainChallan.main_challan_number}`}
                />

                <div
                    className={
                        legacy || isManifest
                            ? 'pl-meta-grid pl-meta-grid--4'
                            : 'grid gap-2 text-sm md:grid-cols-4'
                    }
                >
                    <p>Date: {mainChallan.main_challan_date ?? '—'}</p>
                    <p>Status: {mainChallan.status_label}</p>
                    <p>From: {mainChallan.from_station_name ?? '—'}</p>
                    <p>To: {mainChallan.to_station_name ?? '—'}</p>
                    <p>Vehicle: {mainChallan.vehicle_registration ?? '—'}</p>
                    <p>Driver: {mainChallan.driver_name ?? '—'}</p>
                </div>

                <table
                    className={
                        legacy || isManifest
                            ? 'pl-print-table pl-print-table--compact'
                            : 'w-full text-left text-sm'
                    }
                >
                    <thead>
                        <tr>
                            <th>Challan No.</th>
                            <th>To Station</th>
                            <th>Paid Frt</th>
                            <th>To Pay Frt</th>
                            <th>Lab/Cro</th>
                            <th>Kat/HD</th>
                            {isManifest ? <th>Truck Freight</th> : null}
                            <th>Balance Freight</th>
                            <th>Total Booking Freight</th>
                        </tr>
                    </thead>
                    <tbody>
                        {mainChallan.lines.map((line) => {
                            const labCro =
                                line.labour_charge === null &&
                                line.crossing_freight === null
                                    ? null
                                    : Number(line.labour_charge ?? 0) +
                                      Number(line.crossing_freight ?? 0);
                            const katHd =
                                line.kat === null &&
                                line.home_delivery_charge === null
                                    ? null
                                    : Number(line.kat ?? 0) +
                                      Number(line.home_delivery_charge ?? 0);
                            const totalBooking =
                                line.paid_amount === null &&
                                line.to_pay_amount === null
                                    ? null
                                    : Number(line.paid_amount ?? 0) +
                                      Number(line.to_pay_amount ?? 0);

                            return (
                                <tr key={line.id}>
                                    <td>{line.challan_number}</td>
                                    <td>{line.to_station_name ?? '—'}</td>
                                    <td className="text-right">
                                        {formatAmount(line.paid_amount)}
                                    </td>
                                    <td className="text-right">
                                        {formatAmount(line.to_pay_amount)}
                                    </td>
                                    <td className="text-right">
                                        {formatAmount(labCro)}
                                    </td>
                                    <td className="text-right">
                                        {formatAmount(katHd)}
                                    </td>
                                    {isManifest ? (
                                        <td className="text-right">
                                            {formatAmount(line.truck_freight)}
                                        </td>
                                    ) : null}
                                    <td className="text-right">
                                        {formatAmount(line.to_pay_amount)}
                                    </td>
                                    <td className="text-right">
                                        {formatAmount(totalBooking)}
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>

                <div
                    className={
                        legacy || isManifest
                            ? 'pl-summary-lines'
                            : 'grid gap-2 text-sm md:grid-cols-3'
                    }
                >
                    <p>
                        Total Packages:{' '}
                        {formatQuantity(mainChallan.total_packages)}
                    </p>
                    <p>
                        Total Weight:{' '}
                        {formatKgAsMt(mainChallan.total_weight_kg)}
                    </p>
                    <p>
                        Truck Freight: {formatAmount(mainChallan.truck_freight)}
                    </p>
                    <p>Paid Freight: {formatAmount(mainChallan.paid_amount)}</p>
                    <p>
                        To Pay Freight:{' '}
                        {formatAmount(mainChallan.to_pay_amount)}
                    </p>
                    <p>
                        Total Amount: {formatAmount(mainChallan.total_amount)}
                    </p>
                </div>

                {mainChallan.remark ? (
                    <p className="mt-2 text-sm">
                        <span className="pl-lbl">Remark:</span>{' '}
                        {mainChallan.remark}
                    </p>
                ) : null}

                <footer
                    className={
                        legacy || isManifest
                            ? 'pl-signatures'
                            : 'flex justify-between pt-10 text-xs'
                    }
                >
                    <div>Signature of Driver or Truck Owner</div>
                    <div>
                        Authorized Signatory ({company.name})
                        {(legacy || isManifest) && company.signature_url ? (
                            <img
                                src={company.signature_url}
                                alt="Authorized signature"
                                style={{
                                    display: 'block',
                                    margin: '4px auto 0',
                                    maxHeight: '40px',
                                }}
                            />
                        ) : null}
                    </div>
                </footer>
                    </>
                )}
            </PartloadLegacyPrintShell>
        </>
    );
}
