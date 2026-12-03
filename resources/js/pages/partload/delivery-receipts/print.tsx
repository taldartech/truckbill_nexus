import { Head } from '@inertiajs/react';
import {
    PartloadLegacyCompanyHeader,
    PartloadLegacyPrintShell,
} from '@/components/partload/partload-legacy-print-chrome';
import { formatAmount, formatQuantity } from '@/lib/display-format';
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
    deliveryReceipt: {
        dr_number: string;
        dr_date: string | null;
        consignee_name: string | null;
        haste: string | null;
        payment_mode_label: string;
        due_from_name: string | null;
        freight: string;
        handling_charge: string;
        delivery_charge: string;
        stationery_charge: string;
        demurrage: string;
        cartage_charge: string;
        other_charge: string;
        gst_amount: string;
        gst_pay_by: string;
        less_amount: string;
        final_amount: string;
        lr: {
            lr_number: string;
            consignor_name: string | null;
            consignee_name: string | null;
            from_station_name: string | null;
            to_station_name: string | null;
            goods_name: string | null;
            packages: number | null;
        } | null;
    };
    urls: { show: string };
    printTemplate?: PrintTemplateProps;
};

export default function PartloadDeliveryReceiptPrint({
    company,
    branch,
    deliveryReceipt,
    urls,
    printTemplate,
}: Props) {
    const legacy = isLegacyPartloadLayout(printTemplate);
    const ancillaryTotal =
        Number(deliveryReceipt.stationery_charge) +
        Number(deliveryReceipt.demurrage) +
        Number(deliveryReceipt.cartage_charge) +
        Number(deliveryReceipt.other_charge);

    return (
        <>
            <Head title={`Print DR ${deliveryReceipt.dr_number}`} />
            <PartloadLegacyPrintShell
                printTemplate={printTemplate}
                backHref={urls.show}
                printLabel="Print Delivery Receipt"
                className="mx-auto max-w-4xl space-y-4 p-6 print:max-w-none print:p-0"
            >
                <PartloadLegacyCompanyHeader
                    company={company}
                    branch={branch}
                    documentTitle="DELIVERY RECEIPT"
                    subtitle={`DR No. ${deliveryReceipt.dr_number}`}
                />

                <div
                    className={
                        legacy
                            ? 'pl-meta-grid pl-meta-grid--4'
                            : 'grid gap-2 text-sm md:grid-cols-2'
                    }
                >
                    <p>Date: {deliveryReceipt.dr_date ?? '—'}</p>
                    <p>Mode: {deliveryReceipt.payment_mode_label}</p>
                    <p>Consignee: {deliveryReceipt.consignee_name ?? '—'}</p>
                    <p>Haste: {deliveryReceipt.haste ?? '—'}</p>
                    {deliveryReceipt.due_from_name ? (
                        <p>Due From: {deliveryReceipt.due_from_name}</p>
                    ) : null}
                </div>

                {deliveryReceipt.lr ? (
                    <table
                        className={
                            legacy
                                ? 'pl-print-table'
                                : 'w-full text-left text-sm'
                        }
                    >
                        <tbody>
                            <tr>
                                <td className="pl-lbl">Bilty No.</td>
                                <td>{deliveryReceipt.lr.lr_number}</td>
                                <td className="pl-lbl">Route</td>
                                <td>
                                    {deliveryReceipt.lr.from_station_name ??
                                        '—'}{' '}
                                    →{' '}
                                    {deliveryReceipt.lr.to_station_name ?? '—'}
                                </td>
                            </tr>
                            <tr>
                                <td className="pl-lbl">Consignor</td>
                                <td>
                                    {deliveryReceipt.lr.consignor_name ?? '—'}
                                </td>
                                <td className="pl-lbl">Goods</td>
                                <td>
                                    {deliveryReceipt.lr.goods_name ?? '—'} (
                                    {formatQuantity(
                                        deliveryReceipt.lr.packages ?? 0,
                                    )}{' '}
                                    pkgs)
                                </td>
                            </tr>
                        </tbody>
                    </table>
                ) : null}

                <table
                    className={
                        legacy ? 'pl-print-table' : 'w-full text-left text-sm'
                    }
                >
                    <tbody>
                        <tr>
                            <td>Freight</td>
                            <td className="text-right">
                                {formatAmount(deliveryReceipt.freight)}
                            </td>
                        </tr>
                        <tr>
                            <td>Handling</td>
                            <td className="text-right">
                                {formatAmount(deliveryReceipt.handling_charge)}
                            </td>
                        </tr>
                        <tr>
                            <td>Delivery</td>
                            <td className="text-right">
                                {formatAmount(deliveryReceipt.delivery_charge)}
                            </td>
                        </tr>
                        <tr>
                            <td>Stationery / Demurrage / Cartage / Other</td>
                            <td className="text-right">
                                {formatAmount(ancillaryTotal)}
                            </td>
                        </tr>
                        <tr>
                            <td>GST ({deliveryReceipt.gst_pay_by})</td>
                            <td className="text-right">
                                {formatAmount(deliveryReceipt.gst_amount)}
                            </td>
                        </tr>
                        <tr>
                            <td>Less</td>
                            <td className="text-right">
                                {formatAmount(deliveryReceipt.less_amount)}
                            </td>
                        </tr>
                        <tr>
                            <td className="pl-lbl">Final Amount</td>
                            <td className="pl-lbl text-right">
                                {formatAmount(deliveryReceipt.final_amount)}
                            </td>
                        </tr>
                    </tbody>
                </table>

                {legacy ? (
                    <p className="pl-copy-label pl-copy-label--badge">
                        Office Copy
                    </p>
                ) : null}
            </PartloadLegacyPrintShell>
        </>
    );
}
