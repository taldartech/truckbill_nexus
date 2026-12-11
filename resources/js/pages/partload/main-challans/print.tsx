import { Head } from '@inertiajs/react';
import {
    PartloadLegacyCompanyHeader,
    PartloadLegacyPrintShell,
} from '@/components/partload/partload-legacy-print-chrome';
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
        truck_freight: string | null;
        labour_charge: string | null;
        kat: string | null;
        home_delivery_charge: string | null;
        cash_received: string | null;
        cash_paid: string | null;
        crossing_freight: string | null;
        cartage_dalali_pf: string | null;
        gst_amount: string | null;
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
            >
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
                            <th className="text-right">Balance Freight</th>
                        </tr>
                    </thead>
                    <tbody>
                        {mainChallan.lines.map((line, index) => {
                            const labour = lineAmount(line.labour_charge);
                            const crossing = lineAmount(line.crossing_freight);
                            const kat = lineAmount(line.kat);
                            const home = lineAmount(line.home_delivery_charge);
                            const toPay = lineAmount(line.to_pay_amount);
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
                                    : toPay + crossing - labour - kat - home;

                            return (
                                <tr key={line.id}>
                                    <td className="text-right">{index + 1}</td>
                                    <td>{line.challan_number}</td>
                                    <td>{line.to_station_name ?? '—'}</td>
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
                                        {formatAmount(line.to_pay_amount)}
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
                                <td colSpan={10} className="text-center">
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
                            <span>{formatAmount(bookingPlusCrossing)}</span>
                        </p>
                        <p className="flex justify-between gap-3">
                            <span>GST Tax</span>
                            <span>{formatAmount(mainChallan.gst_amount)}</span>
                        </p>
                        <p className="flex justify-between gap-3">
                            <span>Cash Paid (Cartage/Dalali/PF)</span>
                            <span>
                                {formatAmount(mainChallan.cartage_dalali_pf)}
                            </span>
                        </p>
                        <p className="flex justify-between gap-3">
                            <span>Paid Bilty</span>
                            <span>{formatAmount(mainChallan.paid_amount)}</span>
                        </p>
                    </div>
                    <div className="space-y-1 rounded-md border p-2">
                        <p className="flex justify-between gap-3">
                            <span>Labour</span>
                            <span>
                                {formatAmount(mainChallan.labour_charge)}
                            </span>
                        </p>
                        <p className="flex justify-between gap-3">
                            <span>Kat</span>
                            <span>{formatAmount(mainChallan.kat)}</span>
                        </p>
                        <p className="flex justify-between gap-3">
                            <span>Home Delivery</span>
                            <span>
                                {formatAmount(mainChallan.home_delivery_charge)}
                            </span>
                        </p>
                        <p className="flex justify-between gap-3">
                            <span>Truck Freight</span>
                            <span>
                                {formatAmount(mainChallan.truck_freight)}
                            </span>
                        </p>
                        <p className="flex justify-between gap-3 font-semibold">
                            <span>Total</span>
                            <span>{formatAmount(chargeSubtotal)}</span>
                        </p>
                        <p className="flex justify-between gap-3">
                            <span>Cash Receive</span>
                            <span>
                                {formatAmount(mainChallan.cash_received)}
                            </span>
                        </p>
                        <p className="flex justify-between gap-3">
                            <span>Cash Paid</span>
                            <span>{formatAmount(mainChallan.cash_paid)}</span>
                        </p>
                    </div>
                </div>

                <p className="mt-2 text-sm font-semibold">
                    Total Amount (Rs.): {formatAmount(mainChallan.total_amount)}
                </p>
                <p className="text-sm">
                    <span className="pl-lbl">Remark:</span>{' '}
                    {mainChallan.remark?.trim() ? mainChallan.remark : '—'}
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
                        Prepared By: {mainChallan.created_by_name ?? '—'}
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
            </PartloadLegacyPrintShell>
        </>
    );
}
