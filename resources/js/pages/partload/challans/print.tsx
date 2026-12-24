import { Head } from '@inertiajs/react';
import {
    PartloadLegacyCompanyHeader,
    PartloadLegacyPrintShell,
} from '@/components/partload/partload-legacy-print-chrome';
import {
    PartloadChallanSheet,
    formatChallanDate,
} from '@/components/partload/partload-challan-sheet';
import { TruckBillPrintBrand } from '@/components/print/truckbill-print-brand';
import {
    formatAmount,
    formatPrintWeightFromKg,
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
        to_account_party_name?: string | null;
        delivery_at_party_name?: string | null;
        prepared_by?: string | null;
        truck_freight: string | null;
        labour_charge: string | null;
        kat: string | null;
        home_delivery_charge: string | null;
        cash_received: string | null;
        cash_payment: string | null;
        crossing_freight?: string | null;
        cartage_dalali_pf?: string | null;
        gst_amount?: string | null;
        to_pay_amount: string | null;
        paid_amount: string | null;
        total_packages: string;
        total_weight_kg: string;
        total_amount: string | null;
        remark: string | null;
        lines: Array<{
            id: string;
            lr_number: string | null;
            private_marka?: string | null;
            item_name?: string | null;
            billing_customer_name: string | null;
            consignee_name?: string | null;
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
    const isClonedChallan =
        printTemplate?.layout_variant === 'partload_challan' ||
        printTemplate?.template_key === 'partload_challan';

    const totalBookingFreight = challan.lines.reduce((sum, l) => {
        const val = Number.parseFloat(l.freight_amount || '0');
        return sum + (Number.isNaN(val) ? 0 : val);
    }, 0);
    const crossingFreight = Number.parseFloat(challan.crossing_freight || '0');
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
            <Head title={`Print Challan ${challan.challan_number}`} />
            <PartloadLegacyPrintShell
                printTemplate={printTemplate}
                backHref={urls.show}
                printLabel="Print Challan"
                pdfDownloadUrl={urls.pdf}
            >
                {isClonedChallan ? (
                    <PartloadChallanSheet
                        companyName={company.name}
                        logoUrl={company.logo_url}
                        addressLine={addressLine}
                        documentTitle="CHALLAN"
                        numberLabel="Challan No"
                        documentNumber={challan.challan_number}
                        dateLabel={formatChallanDate(challan.challan_date)}
                        vehicleNumber={challan.vehicle_registration}
                        driverName={challan.driver_name}
                        fromStation={challan.from_station_name}
                        toStation={challan.to_station_name}
                        bookingFreight={totalBookingFreight}
                        crossingFreight={
                            Number.isNaN(crossingFreight) ? 0 : crossingFreight
                        }
                        gstAmount={challan.gst_amount ?? null}
                        cartageDalaliPf={challan.cartage_dalali_pf ?? null}
                        paidAmount={challan.paid_amount}
                        labourCharge={challan.labour_charge}
                        kat={challan.kat}
                        homeDeliveryCharge={challan.home_delivery_charge}
                        truckFreight={challan.truck_freight}
                        cashReceived={challan.cash_received}
                        cashPaid={challan.cash_payment}
                        totalAmount={challan.total_amount}
                        payByName={challan.to_account_party_name}
                        deliveryAt={
                            challan.delivery_at_party_name ??
                            challan.to_station_name
                        }
                        remark={challan.remark}
                        preparedBy={challan.prepared_by}
                    >
                        <table className="w-full border-collapse text-[10px]">
                            <thead>
                                <tr className="bg-slate-100">
                                    <th className="border border-black px-1.5 py-1 text-left">
                                        S.N.
                                    </th>
                                    <th className="border border-black px-1.5 py-1 text-left">
                                        GR/Bilty No.
                                    </th>
                                    <th className="border border-black px-1.5 py-1 text-left">
                                        Pvt. Marka
                                    </th>
                                    <th className="border border-black px-1.5 py-1 text-right">
                                        Nugs
                                    </th>
                                    <th className="border border-black px-1.5 py-1 text-left">
                                        Item Name
                                    </th>
                                    <th className="border border-black px-1.5 py-1 text-left">
                                        To Station
                                    </th>
                                    <th className="border border-black px-1.5 py-1 text-left">
                                        Consignee Name
                                    </th>
                                    <th className="border border-black px-1.5 py-1 text-right">
                                        Weight
                                    </th>
                                    <th className="border border-black px-1.5 py-1 text-right">
                                        Freight
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {challan.lines.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={9}
                                            className="border border-black px-2 py-2 text-center"
                                        >
                                            No goods loaded.
                                        </td>
                                    </tr>
                                ) : (
                                    challan.lines.map((line, idx) => (
                                        <tr key={line.id}>
                                            <td className="border border-black px-1.5 py-1 text-right">
                                                {idx + 1}
                                            </td>
                                            <td className="border border-black px-1.5 py-1">
                                                {line.lr_number ?? '—'}
                                            </td>
                                            <td className="border border-black px-1.5 py-1">
                                                {line.private_marka ?? '—'}
                                            </td>
                                            <td className="border border-black px-1.5 py-1 text-right">
                                                {formatQuantity(line.packages)}
                                            </td>
                                            <td className="border border-black px-1.5 py-1">
                                                {line.item_name ?? '—'}
                                            </td>
                                            <td className="border border-black px-1.5 py-1">
                                                {line.to_station_name ?? '—'}
                                            </td>
                                            <td className="border border-black px-1.5 py-1">
                                                {line.consignee_name ??
                                                    line.billing_customer_name ??
                                                    '—'}
                                            </td>
                                            <td className="border border-black px-1.5 py-1 text-right">
                                                {formatPrintWeightFromKg(
                                                    line.weight_kg,
                                                )}
                                            </td>
                                            <td className="border border-black px-1.5 py-1 text-right">
                                                {formatAmount(
                                                    line.freight_amount,
                                                )}
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                            {challan.lines.length > 0 ? (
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
                                                challan.total_packages,
                                            )}
                                        </td>
                                        <td
                                            colSpan={3}
                                            className="border border-black px-1.5 py-1"
                                        />
                                        <td className="border border-black px-1.5 py-1 text-right">
                                            {formatPrintWeightFromKg(
                                                challan.total_weight_kg,
                                            )}
                                        </td>
                                        <td className="border border-black px-1.5 py-1 text-right">
                                            {formatAmount(
                                                String(totalBookingFreight),
                                            )}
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
                                    {formatPrintWeightFromKg(
                                        challan.total_weight_kg,
                                    )}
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
                                        <td>
                                            {line.billing_customer_name ?? '—'}
                                        </td>
                                        <td>{line.to_station_name ?? '—'}</td>
                                        <td className="text-center">
                                            {formatQuantity(line.packages)}
                                        </td>
                                        <td>
                                            {formatPrintWeightFromKg(
                                                line.weight_kg,
                                            )}
                                        </td>
                                        <td>
                                            {line.freight_payment_term ?? '—'}
                                        </td>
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
                            <p>
                                Packages:{' '}
                                {formatQuantity(challan.total_packages)}
                            </p>
                            <p>
                                Weight:{' '}
                                {formatPrintWeightFromKg(
                                    challan.total_weight_kg,
                                )}
                            </p>
                            <p>Paid Frt: {formatAmount(challan.paid_amount)}</p>
                            <p>
                                To Pay Frt:{' '}
                                {formatAmount(challan.to_pay_amount)}
                            </p>
                            <p>
                                Truck Freight:{' '}
                                {formatAmount(challan.truck_freight)}
                            </p>
                            <p>Labour: {formatAmount(challan.labour_charge)}</p>
                            <p>Kat: {formatAmount(challan.kat)}</p>
                            <p>
                                Total Amount:{' '}
                                {formatAmount(challan.total_amount)}
                            </p>
                        </div>

                        {challan.remark ? (
                            <p className="mt-2 text-sm">
                                <span className="pl-lbl">Remark:</span>{' '}
                                {challan.remark}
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
                                {(legacy || isSummary) &&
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

                        {legacy || isSummary ? (
                            <p className="pl-copy-label pl-copy-label--badge mt-2">
                                {isSummary ? 'Gate Pass Copy' : 'Office Copy'}
                            </p>
                        ) : null}
                        <TruckBillPrintBrand />
                    </>
                )}
            </PartloadLegacyPrintShell>
        </>
    );
}
