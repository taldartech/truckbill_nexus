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
        truck_freight: string | null;
        labour_charge: string | null;
        kat: string | null;
        home_delivery_charge: string | null;
        other_charge: string | null;
        cash_received: string | null;
        cash_paid: string | null;
        to_pay_amount: string | null;
        paid_amount: string | null;
        total_packages: string;
        total_weight_kg: string;
        total_amount: string | null;
        to_account_party_name?: string | null;
        dr_cr_label?: string | null;
        net_settlement_amount?: string | null;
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
                    {mainChallan.to_account_party_name ? (
                        <p>
                            To Account ({mainChallan.to_account_party_name}):{' '}
                            {formatAmount(mainChallan.net_settlement_amount)}{' '}
                            {mainChallan.dr_cr_label}
                        </p>
                    ) : null}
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
            </PartloadLegacyPrintShell>
        </>
    );
}
