import { Head } from '@inertiajs/react';
import {
    PartloadLegacyCompanyHeader,
    PartloadLegacyPrintShell,
} from '@/components/partload/partload-legacy-print-chrome';
import {
    formatAmount,
    formatAmountInWords,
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
    deliveryReceipt: {
        dr_number: string;
        dr_date: string | null;
        consignee_name: string | null;
        haste: string | null;
        payment_mode_label: string;
        due_from_name: string | null;
        freight: string | null;
        handling_charge: string | null;
        delivery_charge: string | null;
        stationery_charge: string | null;
        demurrage: string | null;
        cartage_charge: string | null;
        other_charge: string | null;
        gst_amount: string | null;
        gst_pay_by: string;
        less_amount: string | null;
        final_amount: string | null;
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
    permissions?: {
        can_view_freight?: boolean;
    };
    urls: { show: string; pdf?: string };
    printTemplate?: PrintTemplateProps;
};

export default function PartloadDeliveryReceiptPrint({
    company,
    branch,
    deliveryReceipt,
    permissions,
    urls,
    printTemplate,
}: Props) {
    const legacy = isLegacyPartloadLayout(printTemplate);
    const isSignatureLayout = printTemplate?.layout_variant === 'signature';
    const mayViewFreight =
        permissions?.can_view_freight !== false &&
        deliveryReceipt.final_amount !== null;
    const ancillaryTotal = mayViewFreight
        ? Number(deliveryReceipt.stationery_charge ?? 0) +
          Number(deliveryReceipt.demurrage ?? 0) +
          Number(deliveryReceipt.cartage_charge ?? 0) +
          Number(deliveryReceipt.other_charge ?? 0)
        : null;
    const amountWords = formatAmountInWords(deliveryReceipt.final_amount);

    return (
        <>
            <Head title={`Print DR ${deliveryReceipt.dr_number}`} />
            <PartloadLegacyPrintShell
                printTemplate={printTemplate}
                backHref={urls.show}
                printLabel="Print Delivery Receipt"
                pdfDownloadUrl={urls.pdf}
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
                        legacy || isSignatureLayout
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
                            legacy || isSignatureLayout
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
                        legacy || isSignatureLayout
                            ? 'pl-print-table'
                            : 'w-full text-left text-sm'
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

                {amountWords ? (
                    <p className="text-xs font-medium">
                        Amount in Words: {amountWords}
                    </p>
                ) : null}

                {isSignatureLayout ? (
                    <div
                        className="mt-4 grid grid-cols-2 gap-6 rounded border-2 border-slate-700 p-4 text-xs"
                        data-testid="dr-enlarged-signature"
                    >
                        <div className="min-h-24">
                            <p className="font-bold uppercase">
                                Consignee Delivery Acknowledgement &amp; Seal
                            </p>
                            <p className="mt-1 text-slate-600">
                                Received packages in good condition against DR{' '}
                                {deliveryReceipt.dr_number}.
                            </p>
                            <div className="mt-14 border-t border-slate-600 pt-1">
                                Receiver&apos;s Signature, Name &amp; Stamp
                            </div>
                        </div>
                        <div className="flex min-h-24 flex-col justify-between text-right">
                            <p className="font-bold uppercase">
                                Issuing Branch
                            </p>
                            <div>
                                {company.signature_url ? (
                                    <img
                                        src={company.signature_url}
                                        alt="Authorized Signatory"
                                        className="mb-1 ml-auto h-10 object-contain"
                                    />
                                ) : null}
                                <div className="border-t border-slate-600 pt-1">
                                    For {company.name} ({branch.name})
                                </div>
                            </div>
                        </div>
                    </div>
                ) : null}

                <div className="mt-6 border-t-2 border-dashed border-slate-500 pt-4">
                    <div className="mb-2 flex items-center justify-between">
                        <span className="text-xs font-bold tracking-widest uppercase">
                            GATE PASS (GODOWN COPY)
                        </span>
                        <span className="text-xs font-semibold">
                            DR No: {deliveryReceipt.dr_number} · Date:{' '}
                            {deliveryReceipt.dr_date ?? '—'}
                        </span>
                    </div>
                    <table
                        className={
                            legacy || isSignatureLayout
                                ? 'pl-print-table pl-print-table--compact'
                                : 'w-full border text-left text-xs'
                        }
                    >
                        <tbody>
                            <tr>
                                <td className="pl-lbl">Bilty No.</td>
                                <td>{deliveryReceipt.lr?.lr_number ?? '—'}</td>
                                <td className="pl-lbl">Consignee</td>
                                <td>
                                    {deliveryReceipt.consignee_name ??
                                        deliveryReceipt.lr?.consignee_name ??
                                        '—'}
                                </td>
                            </tr>
                            <tr>
                                <td className="pl-lbl">Goods / Pkgs</td>
                                <td>
                                    {deliveryReceipt.lr?.goods_name ?? '—'} (
                                    {formatQuantity(
                                        deliveryReceipt.lr?.packages ?? 0,
                                    )}{' '}
                                    pkgs)
                                </td>
                                <td className="pl-lbl">Amount / Mode</td>
                                <td>
                                    {formatAmount(deliveryReceipt.final_amount)}{' '}
                                    ({deliveryReceipt.payment_mode_label})
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <div className="mt-4 flex items-end justify-between text-[11px]">
                        <span>Prepared By: {branch.name}</span>
                        <span>Godown Gate Keeper / Security</span>
                        <span className="text-slate-500">
                            Digitally Managed by TruckBill
                        </span>
                    </div>
                </div>

                {legacy ? (
                    <p className="pl-copy-label pl-copy-label--badge">
                        Office Copy
                    </p>
                ) : null}
            </PartloadLegacyPrintShell>
        </>
    );
}
