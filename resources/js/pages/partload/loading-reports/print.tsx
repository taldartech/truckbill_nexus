import { Head } from '@inertiajs/react';
import {
    PartloadLegacyCompanyHeader,
    PartloadLegacyPrintShell,
} from '@/components/partload/partload-legacy-print-chrome';
import { TruckBillPrintBrand } from '@/components/print/truckbill-print-brand';
import { formatPrintWeightFromKg, formatQuantity } from '@/lib/display-format';
import {
    isLegacyPartloadLayout,
    type PrintTemplateProps,
} from '@/lib/print-template';

type ReportRow = {
    serial: number;
    lr_number: string;
    private_marka: string;
    nugs: number;
    goods_name: string;
    consignee_name: string;
    weight: number;
};

type StationGroup = {
    station_name: string;
    rows: ReportRow[];
    subtotal: { nugs: number; weight: number };
};

type Props = {
    company: {
        name: string;
        gstin?: string | null;
        registered_address?: string | null;
        mobile?: string | null;
        logo_url?: string | null;
    };
    branch: {
        name: string;
        address?: string | null;
        contact_number?: string | null;
    };
    printData: {
        from_station_name: string;
        to_station_name: string;
        vehicle_registration: string;
        driver_name: string;
        date: string;
        remark: string | null;
        groups: StationGroup[];
        grand_total: { nugs: number; weight: number };
    };
    urls: { create: string };
    printTemplate?: PrintTemplateProps;
};

export default function PartloadLoadingReportPrint({
    company,
    branch,
    printData,
    urls,
    printTemplate,
}: Props) {
    const legacy = isLegacyPartloadLayout(printTemplate);
    const isTruckMode = printTemplate?.layout_variant === 'truck';
    const flatRows = printData.groups.flatMap((group) =>
        group.rows.map((row) => ({ ...row, station_name: group.station_name })),
    );

    return (
        <>
            <Head title="Loading Report Print" />
            <PartloadLegacyPrintShell
                printTemplate={printTemplate}
                backHref={urls.create}
                backLabel="Back"
                printLabel="Print Loading Report"
            >
                <PartloadLegacyCompanyHeader
                    company={company}
                    branch={branch}
                    documentTitle={
                        isTruckMode
                            ? 'TRUCK YARD LOADING REPORT'
                            : 'LOADING REPORT'
                    }
                />

                <div
                    className={
                        legacy || isTruckMode
                            ? 'pl-meta-grid pl-meta-grid--4'
                            : 'grid gap-2 text-sm md:grid-cols-3'
                    }
                >
                    <p>Date: {printData.date}</p>
                    <p>Vehicle: {printData.vehicle_registration}</p>
                    <p>Driver: {printData.driver_name}</p>
                    <p>From: {printData.from_station_name}</p>
                    <p>To: {printData.to_station_name}</p>
                    {printData.remark ? (
                        <p>Remark: {printData.remark}</p>
                    ) : null}
                </div>

                {isTruckMode ? (
                    <section
                        className="mt-4"
                        data-testid="loading-report-truck-table"
                    >
                        <h2 className="pl-station-group-title">
                            Truck Manifest: {printData.vehicle_registration} (
                            {printData.from_station_name} →{' '}
                            {printData.to_station_name})
                        </h2>
                        <table className="pl-print-table pl-print-table--compact">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Station</th>
                                    <th>Bilty No.</th>
                                    <th>Private Marka</th>
                                    <th>Nugs</th>
                                    <th>Goods</th>
                                    <th>Consignee</th>
                                    <th>Weight</th>
                                    <th>Loaded OK</th>
                                </tr>
                            </thead>
                            <tbody>
                                {flatRows.map((row, idx) => (
                                    <tr
                                        key={`${row.lr_number}-${row.serial}-${idx}`}
                                    >
                                        <td>{idx + 1}</td>
                                        <td>{row.station_name}</td>
                                        <td>{row.lr_number}</td>
                                        <td>{row.private_marka || '—'}</td>
                                        <td className="text-center">
                                            {formatQuantity(row.nugs)}
                                        </td>
                                        <td>{row.goods_name}</td>
                                        <td>{row.consignee_name}</td>
                                        <td>
                                            {formatPrintWeightFromKg(
                                                row.weight,
                                            )}
                                        </td>
                                        <td className="text-center">[ ]</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </section>
                ) : (
                    printData.groups.map((group, groupIndex) => (
                        <section
                            key={group.station_name}
                            className={
                                groupIndex > 0 && legacy
                                    ? 'pl-print-page-break mt-4'
                                    : 'mt-4'
                            }
                        >
                            <h2 className="pl-station-group-title">
                                Station: {group.station_name}
                            </h2>
                            <table
                                className={
                                    legacy
                                        ? 'pl-print-table pl-print-table--compact'
                                        : 'w-full text-left text-sm'
                                }
                            >
                                <thead>
                                    <tr>
                                        <th>S.N.</th>
                                        <th>GR/Bilty No.</th>
                                        <th>Pvt. Marka</th>
                                        <th>No. of Units/Pkg</th>
                                        <th>Goods Name</th>
                                        <th>Consignee Name</th>
                                        <th>Weight</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {group.rows.map((row) => (
                                        <tr
                                            key={`${row.lr_number}-${row.serial}`}
                                        >
                                            <td>{row.serial}</td>
                                            <td>{row.lr_number}</td>
                                            <td>{row.private_marka || '—'}</td>
                                            <td className="text-center">
                                                {formatQuantity(row.nugs)}
                                            </td>
                                            <td>{row.goods_name}</td>
                                            <td>{row.consignee_name}</td>
                                            <td>
                                                {formatPrintWeightFromKg(
                                                    row.weight,
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                                <tfoot>
                                    <tr>
                                        <td colSpan={3}>Station Subtotal</td>
                                        <td className="text-center">
                                            {formatQuantity(
                                                group.subtotal.nugs,
                                            )}
                                        </td>
                                        <td colSpan={2} />
                                        <td>
                                            {formatPrintWeightFromKg(
                                                group.subtotal.weight,
                                            )}
                                        </td>
                                    </tr>
                                </tfoot>
                            </table>
                        </section>
                    ))
                )}

                <footer className="pl-summary-lines font-semibold">
                    Grand Total — Packages:{' '}
                    {formatQuantity(printData.grand_total.nugs)} · Weight:{' '}
                    {formatPrintWeightFromKg(printData.grand_total.weight)}
                </footer>
                <TruckBillPrintBrand />
            </PartloadLegacyPrintShell>
        </>
    );
}
