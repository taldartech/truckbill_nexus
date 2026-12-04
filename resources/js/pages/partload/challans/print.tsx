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
    challan: {
        challan_number: string;
        challan_date: string | null;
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
        cash_payment: string | null;
        to_pay_amount: string | null;
        paid_amount: string | null;
        total_packages: string;
        total_weight_kg: string;
        total_amount: string | null;
        remark: string | null;
        lines: Array<{
            id: string;
            lr_number: string | null;
            billing_customer_name: string | null;
            to_station_name: string | null;
            packages: string;
            weight_kg: string;
            freight_amount: string | null;
            freight_payment_term: string | null;
        }>;
    };
    permissions?: {
        can_view_freight?: boolean;
    };
    urls: { show: string; pdf?: string };
    printTemplate?: PrintTemplateProps;
};

export default function PartloadChallanPrint({
    company,
    branch,
    challan,
    urls,
    printTemplate,
}: Props) {
    const legacy = isLegacyPartloadLayout(printTemplate);
    const isSummary = printTemplate?.layout_variant === 'summary';

    return (
        <>
            <Head title={`Print Challan ${challan.challan_number}`} />
            <PartloadLegacyPrintShell
                printTemplate={printTemplate}
                backHref={urls.show}
                printLabel="Print Challan"
                pdfDownloadUrl={urls.pdf}
            >
                <PartloadLegacyCompanyHeader
                    company={company}
                    branch={branch}
                    documentTitle={
                        isSummary ? 'CHALLAN GATE SUMMARY' : 'CHALLAN'
                    }
                    subtitle={`Challan No. ${challan.challan_number}`}
                />

                {isSummary ? (
                    <div
                        className="mb-3 grid gap-2 rounded border-2 border-rose-700 bg-rose-50/40 p-2.5 text-xs md:grid-cols-4"
                        data-testid="challan-gate-summary"
                    >
                        <p>
                            <strong>Total Bilties:</strong>{' '}
                            {challan.lines.length}
                        </p>
                        <p>
                            <strong>Total Pkgs / Wt:</strong>{' '}
                            {formatQuantity(challan.total_packages)} /{' '}
                            {formatKgAsMt(challan.total_weight_kg)}
                        </p>
                        <p>
                            <strong>Paid / To-Pay Frt:</strong>{' '}
                            {formatAmount(challan.paid_amount)} /{' '}
                            {formatAmount(challan.to_pay_amount)}
                        </p>
                        <p>
                            <strong>Total Payable Amount:</strong>{' '}
                            {formatAmount(challan.total_amount)}
                        </p>
                    </div>
                ) : null}

                <div
                    className={
                        legacy || isSummary
                            ? 'pl-meta-grid pl-meta-grid--4'
                            : 'grid gap-2 text-sm md:grid-cols-4'
                    }
                >
                    <p>
                        <span className="pl-lbl">Date:</span>{' '}
                        {challan.challan_date ?? '—'}
                    </p>
                    <p>
                        <span className="pl-lbl">Status:</span>{' '}
                        {challan.status_label}
                    </p>
                    <p>
                        <span className="pl-lbl">From:</span>{' '}
                        {challan.from_station_name ?? '—'}
                    </p>
                    <p>
                        <span className="pl-lbl">To:</span>{' '}
                        {challan.to_station_name ?? '—'}
                    </p>
                    <p>
                        <span className="pl-lbl">Vehicle:</span>{' '}
                        {challan.vehicle_registration ?? '—'}
                    </p>
                    <p>
                        <span className="pl-lbl">Driver:</span>{' '}
                        {challan.driver_name ?? '—'}
                    </p>
                </div>

                <table
                    className={
                        legacy || isSummary
                            ? 'pl-print-table pl-print-table--compact'
                            : 'w-full text-left text-sm'
                    }
                >
                    <thead>
                        <tr>
                            <th>Bilty No.</th>
                            <th>Customer</th>
                            <th>Station</th>
                            <th>Pkgs</th>
                            <th>Weight</th>
                            <th>Term</th>
                            <th>Freight</th>
                        </tr>
                    </thead>
                    <tbody>
                        {challan.lines.map((line) => (
                            <tr key={line.id}>
                                <td>{line.lr_number}</td>
                                <td>{line.billing_customer_name ?? '—'}</td>
                                <td>{line.to_station_name ?? '—'}</td>
                                <td className="text-center">
                                    {formatQuantity(line.packages)}
                                </td>
                                <td>{formatKgAsMt(line.weight_kg)}</td>
                                <td>{line.freight_payment_term ?? '—'}</td>
                                <td className="text-right">
                                    {formatAmount(line.freight_amount)}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>

                <div
                    className={
                        legacy || isSummary
                            ? 'pl-summary-lines'
                            : 'grid gap-2 text-sm md:grid-cols-4'
                    }
                >
                    <p>Packages: {formatQuantity(challan.total_packages)}</p>
                    <p>Weight: {formatKgAsMt(challan.total_weight_kg)}</p>
                    <p>Paid Frt: {formatAmount(challan.paid_amount)}</p>
                    <p>To Pay Frt: {formatAmount(challan.to_pay_amount)}</p>
                    <p>Truck Freight: {formatAmount(challan.truck_freight)}</p>
                    <p>Labour: {formatAmount(challan.labour_charge)}</p>
                    <p>Kat: {formatAmount(challan.kat)}</p>
                    <p>Total Amount: {formatAmount(challan.total_amount)}</p>
                </div>

                {challan.remark ? (
                    <p className="mt-2 text-sm">
                        <span className="pl-lbl">Remark:</span> {challan.remark}
                    </p>
                ) : null}

                <footer
                    className={
                        legacy || isSummary
                            ? 'pl-signatures'
                            : 'flex justify-between pt-8 text-xs'
                    }
                >
                    <div>Signature of Driver or Truck Owner</div>
                    <div>
                        Authorized Signatory ({company.name})
                        {(legacy || isSummary) && company.signature_url ? (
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

                {legacy || isSummary ? (
                    <p className="pl-copy-label pl-copy-label--badge mt-2">
                        {isSummary ? 'Gate Pass Copy' : 'Office Copy'}
                    </p>
                ) : null}
            </PartloadLegacyPrintShell>
        </>
    );
}
