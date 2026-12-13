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
    total_packages?: string | null;
    total_weight_kg?: string | null;
    paid_amount: string | null;
    to_pay_amount: string | null;
    labour_charge: string | null;
    kat: string | null;
    home_delivery_charge: string | null;
    crossing_freight: string | null;
    truck_freight: string | null;
    total_amount: string | null;
};

function lineAmount(value: string | null | undefined): number | null {
    if (value === null || value === undefined) {
        return null;
    }
    const parsed = Number(value);
    return Number.isFinite(parsed) ? parsed : null;
}

function sumLine(
    lines: ChildLine[],
    pick: (line: ChildLine) => number | null,
): number | null {
    let total = 0;
    for (const line of lines) {
        const value = pick(line);
        if (value === null) {
            return null;
        }
        total += value;
    }
    return total;
}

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
        created_by_name?: string | null;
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
    const bookingFreight = sumLine(mainChallan.lines, (line) => {
        const paid = lineAmount(line.paid_amount);
        const toPay = lineAmount(line.to_pay_amount);
        if (paid === null || toPay === null) {
            return null;
        }
        return paid + toPay;
    });
    const crossingTotal = lineAmount(mainChallan.crossing_freight);
    const bookingPlusCrossing =
        bookingFreight === null || crossingTotal === null
            ? null
            : bookingFreight + crossingTotal;
    const chargeSubtotal = [
        mainChallan.labour_charge,
        mainChallan.kat,
        mainChallan.home_delivery_charge,
        mainChallan.truck_freight,
    ].every((value) => value !== null)
        ? Number(mainChallan.labour_charge ?? 0) +
          Number(mainChallan.kat ?? 0) +
          Number(mainChallan.home_delivery_charge ?? 0) +
          Number(mainChallan.truck_freight ?? 0)
        : null;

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
                            <p>
                                <span className="pl-lbl">Date:</span>{' '}
                                {mainChallan.main_challan_date ?? '—'}
                            </p>
                            <p>
                                <span className="pl-lbl">Truck No:</span>{' '}
                                {mainChallan.vehicle_registration ?? '—'}
                            </p>
                            <p>
                                <span className="pl-lbl">Driver:</span>{' '}
                                {mainChallan.driver_name ?? '—'}
                            </p>
                            <p>
                                <span className="pl-lbl">From:</span>{' '}
                                {mainChallan.from_station_name ?? '—'}
                            </p>
                            <p>
                                <span className="pl-lbl">To:</span>{' '}
                                {mainChallan.to_station_name ?? '—'}
                            </p>
                            <p>
                                <span className="pl-lbl">Status:</span>{' '}
                                {mainChallan.status_label}
                            </p>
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
                                    <th className="text-right">S.N.</th>
                                    <th>Challan No.</th>
                                    <th>To Station</th>
                                    <th className="text-right">Nugs</th>
                                    <th className="text-right">Weight</th>
                                    <th className="text-right">Paid Frt</th>
                                    <th className="text-right">To Pay Frt</th>
                                    <th className="text-right">Lab/Cro</th>
                                    <th className="text-right">Kat/HD</th>
                                    <th className="text-right">
                                        Balance Freight
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {mainChallan.lines.map((line, index) => {
                                    const labour = lineAmount(
                                        line.labour_charge,
                                    );
                                    const crossing = lineAmount(
                                        line.crossing_freight,
                                    );
                                    const kat = lineAmount(line.kat);
                                    const home = lineAmount(
                                        line.home_delivery_charge,
                                    );
                                    const toPay = lineAmount(
                                        line.to_pay_amount,
                                    );
                                    const labCro =
                                        labour === null || crossing === null
                                            ? null
                                            : labour + crossing;
                                    const katHd =
                                        kat === null || home === null
                                            ? null
                                            : kat + home;
                                    const balance =
                                        toPay === null ||
                                        crossing === null ||
                                        labour === null ||
                                        kat === null ||
                                        home === null
                                            ? null
                                            : toPay +
                                              crossing -
                                              labour -
                                              kat -
                                              home;

                                    return (
                                        <tr key={line.id}>
                                            <td className="text-right">
                                                {index + 1}
                                            </td>
                                            <td>{line.challan_number}</td>
                                            <td>
                                                {line.to_station_name ?? '—'}
                                            </td>
                                            <td className="text-right">
                                                {formatQuantity(
                                                    line.total_packages ?? '0',
                                                )}
                                            </td>
                                            <td className="text-right">
                                                {formatKgAsMt(
                                                    line.total_weight_kg ?? '0',
                                                )}
                                            </td>
                                            <td className="text-right">
                                                {formatAmount(line.paid_amount)}
                                            </td>
                                            <td className="text-right">
                                                {formatAmount(
                                                    line.to_pay_amount,
                                                )}
                                            </td>
                                            <td className="text-right">
                                                {formatAmount(labCro)}
                                            </td>
                                            <td className="text-right">
                                                {formatAmount(katHd)}
                                            </td>
                                            <td className="text-right">
                                                {formatAmount(balance)}
                                            </td>
                                        </tr>
                                    );
                                })}
                                {mainChallan.lines.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={10}
                                            className="text-center"
                                        >
                                            No challans linked.
                                        </td>
                                    </tr>
                                ) : null}
                            </tbody>
                        </table>

                        <div className="grid gap-3 text-sm md:grid-cols-2">
                            <div className="space-y-1 rounded-md border p-2">
                                <p className="flex justify-between gap-3">
                                    <span>Total Booking Freight</span>
                                    <span>{formatAmount(bookingFreight)}</span>
                                </p>
                                <p className="flex justify-between gap-3">
                                    <span>Total Crossing Freight</span>
                                    <span>{formatAmount(crossingTotal)}</span>
                                </p>
                                <p className="flex justify-between gap-3 font-semibold">
                                    <span>Total</span>
                                    <span>
                                        {formatAmount(bookingPlusCrossing)}
                                    </span>
                                </p>
                                <p className="flex justify-between gap-3">
                                    <span>GST Tax</span>
                                    <span>
                                        {formatAmount(mainChallan.gst_amount)}
                                    </span>
                                </p>
                                <p className="flex justify-between gap-3">
                                    <span>Cash Paid (Cartage/Dalali/PF)</span>
                                    <span>
                                        {formatAmount(
                                            mainChallan.cartage_dalali_pf,
                                        )}
                                    </span>
                                </p>
                                <p className="flex justify-between gap-3">
                                    <span>Paid Bilty</span>
                                    <span>
                                        {formatAmount(mainChallan.paid_amount)}
                                    </span>
                                </p>
                            </div>
                            <div className="space-y-1 rounded-md border p-2">
                                <p className="flex justify-between gap-3">
                                    <span>Labour</span>
                                    <span>
                                        {formatAmount(
                                            mainChallan.labour_charge,
                                        )}
                                    </span>
                                </p>
                                <p className="flex justify-between gap-3">
                                    <span>Kat</span>
                                    <span>{formatAmount(mainChallan.kat)}</span>
                                </p>
                                <p className="flex justify-between gap-3">
                                    <span>Home Delivery</span>
                                    <span>
                                        {formatAmount(
                                            mainChallan.home_delivery_charge,
                                        )}
                                    </span>
                                </p>
                                <p className="flex justify-between gap-3">
                                    <span>Truck Freight</span>
                                    <span>
                                        {formatAmount(
                                            mainChallan.truck_freight,
                                        )}
                                    </span>
                                </p>
                                <p className="flex justify-between gap-3 font-semibold">
                                    <span>Total</span>
                                    <span>{formatAmount(chargeSubtotal)}</span>
                                </p>
                                <p className="flex justify-between gap-3">
                                    <span>Cash Receive</span>
                                    <span>
                                        {formatAmount(
                                            mainChallan.cash_received,
                                        )}
                                    </span>
                                </p>
                                <p className="flex justify-between gap-3">
                                    <span>Cash Paid</span>
                                    <span>
                                        {formatAmount(mainChallan.cash_paid)}
                                    </span>
                                </p>
                            </div>
                        </div>

                        <p className="mt-2 text-sm font-semibold">
                            Total Amount (Rs.):{' '}
                            {formatAmount(mainChallan.total_amount)}
                        </p>
                        <p className="text-sm">
                            <span className="pl-lbl">Remark:</span>{' '}
                            {mainChallan.remark?.trim()
                                ? mainChallan.remark
                                : '—'}
                        </p>

                        <footer
                            className={
                                legacy || isManifest
                                    ? 'pl-signatures'
                                    : 'flex justify-between pt-10 text-xs'
                            }
                        >
                            <div>Signature of Driver or Truck Owner</div>
                            <div>Loaded By</div>
                            <div>
                                Prepared By:{' '}
                                {mainChallan.created_by_name ?? '—'}
                                {(legacy || isManifest) &&
                                company.signature_url ? (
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
