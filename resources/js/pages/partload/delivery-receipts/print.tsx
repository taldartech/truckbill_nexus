import { Head } from '@inertiajs/react';
import {
    PartloadLegacyCompanyHeader,
    PartloadLegacyPrintShell,
} from '@/components/partload/partload-legacy-print-chrome';
import {
    formatAmount,
    formatAmountInWords,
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
        pan?: string | null;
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
        consignee_address?: string | null;
        consignee_city?: string | null;
        prepared_by?: string | null;
        haste: string | null;
        payment_mode?: string;
        payment_mode_label: string;
        due_from_name: string | null;
        freight: string | null;
        handling_charge: string | null;
        delivery_charge: string | null;
        stationery_charge: string | null;
        demurrage: string | null;
        cartage_charge: string | null;
        other_charge: string | null;
        gst_rate?: string;
        gst_amount: string | null;
        gst_pay_by: string;
        less_amount: string | null;
        final_amount: string | null;
        lr: {
            lr_number: string;
            lr_date?: string | null;
            rec_date?: string | null;
            consignor_name: string | null;
            consignee_name: string | null;
            from_station_name: string | null;
            to_station_name: string | null;
            goods_name: string | null;
            packages: number | null;
            weight_kg?: string | number | null;
            private_marka?: string | null;
            freight_payment_term_label?: string | null;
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
    const isClonedDr =
        printTemplate?.layout_variant === 'partload_delivery_receipt' ||
        printTemplate?.template_key === 'partload_delivery_receipt';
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

    const fmtSlashDate = (raw: string | null | undefined) => {
        if (!raw) return '—';
        const [y, m, d] = raw.slice(0, 10).split('-');
        return y && m && d ? `${d}/${m}/${y}` : raw;
    };
    const num = (v: string | null | undefined) => {
        const p = Number.parseFloat(v || '0');
        return Number.isNaN(p) ? 0 : p;
    };
    const fmtPlainMoney = (v: string | null | undefined) =>
        mayViewFreight
            ? num(v).toLocaleString('en-US', {
                  minimumFractionDigits: 2,
                  maximumFractionDigits: 2,
              })
            : '—';
    const receiptTotalExclCarriage = Math.max(
        0,
        num(deliveryReceipt.final_amount) - num(deliveryReceipt.cartage_charge),
    );
    const basisOfBooking = (
        deliveryReceipt.lr?.freight_payment_term_label ||
        (deliveryReceipt.payment_mode === 'due'
            ? 'TO PAY'
            : deliveryReceipt.payment_mode === 'cash' ||
                deliveryReceipt.payment_mode === 'bank'
              ? 'PAID'
              : deliveryReceipt.payment_mode_label)
    ).toUpperCase();
    const headerMeta = [
        company.pan ? `PAN : ${company.pan}` : null,
        branch.contact_number || company.mobile
            ? `Mob. : ${branch.contact_number || company.mobile}`
            : null,
    ]
        .filter(Boolean)
        .join('   ');

    return (
        <>
            <Head title={`Print DR ${deliveryReceipt.dr_number}`} />
            <PartloadLegacyPrintShell
                printTemplate={printTemplate}
                backHref={urls.show}
                printLabel="Print Delivery Receipt"
                pdfDownloadUrl={urls.pdf}
                className="mx-auto max-w-4xl space-y-4 p-6 print:max-w-none print:p-0"
                hideFooterBranding={isClonedDr}
            >
                {isClonedDr ? (
                    <div className="space-y-3 break-inside-avoid">
                        {/* Panel 1: DELIVERY RECEIPT */}
                        <div className="border border-black bg-white px-1 pt-1 pb-0.5 text-black">
                            <div className="border border-black bg-white p-2.5 text-[11px] leading-snug">
                            <div className="mb-1.5 border-b-2 border-black pb-1.5 text-center">
                                <div className="flex items-center justify-center gap-2">
                                    {company.logo_url ? (
                                        <img
                                            src={company.logo_url}
                                            alt={company.name}
                                            className="max-h-8 max-w-20 object-contain"
                                        />
                                    ) : null}
                                    <div className="text-base font-bold uppercase">
                                        {company.name}
                                    </div>
                                </div>
                                {branch.address ||
                                company.registered_address ? (
                                    <div className="text-[10px]">
                                        {branch.address ||
                                            company.registered_address}
                                    </div>
                                ) : null}
                                {headerMeta ? (
                                    <div className="text-[10px]">
                                        {headerMeta}
                                    </div>
                                ) : null}
                            </div>

                            <div className="mb-1.5 text-center text-lg font-bold tracking-wider uppercase">
                                DELIVERY RECEIPT
                            </div>

                            <div className="mb-1.5 flex justify-between font-bold">
                                <span>
                                    Delivery No. : {deliveryReceipt.dr_number}
                                </span>
                                <span>
                                    Date :{' '}
                                    {fmtSlashDate(deliveryReceipt.dr_date)}
                                </span>
                            </div>

                            <div className="mb-2 grid grid-cols-12 gap-x-3 gap-y-0.5 text-[11px]">
                                <div className="col-span-7 space-y-0.5">
                                    <div>
                                        <strong>Consignee :</strong>{' '}
                                        {deliveryReceipt.consignee_name || '—'}
                                    </div>
                                    <div>
                                        <strong>Consignor :</strong>{' '}
                                        {deliveryReceipt.lr?.consignor_name ||
                                            '—'}
                                    </div>
                                    <div>
                                        <strong>Haste Name :</strong>{' '}
                                        {deliveryReceipt.haste ||
                                            deliveryReceipt.lr?.private_marka ||
                                            '—'}
                                    </div>
                                    <div>
                                        <strong>G.R. No :</strong>{' '}
                                        {deliveryReceipt.lr?.lr_number || '—'}
                                    </div>
                                    <div>
                                        <strong>From :</strong>{' '}
                                        {deliveryReceipt.lr
                                            ?.from_station_name || '—'}
                                    </div>
                                    <div>
                                        <strong>Goods Name :</strong>{' '}
                                        {deliveryReceipt.lr?.goods_name || '—'}
                                    </div>
                                    <div>
                                        <strong>Pvt. Mark :</strong>{' '}
                                        {deliveryReceipt.lr?.private_marka ||
                                            '—'}
                                    </div>
                                </div>
                                <div className="col-span-5 space-y-0.5">
                                    <div>
                                        <strong>Office Name :</strong>{' '}
                                        {branch.name || ''}
                                    </div>
                                    <div>
                                        <strong>Date :</strong>{' '}
                                        {fmtSlashDate(
                                            deliveryReceipt.lr?.lr_date,
                                        )}
                                    </div>
                                    <div>
                                        <strong>Rec. Date :</strong>{' '}
                                        {fmtSlashDate(
                                            deliveryReceipt.lr?.rec_date ||
                                                deliveryReceipt.dr_date,
                                        )}
                                    </div>
                                    <div>
                                        <strong>Nugs :</strong>{' '}
                                        {deliveryReceipt.lr?.packages !==
                                            null &&
                                        deliveryReceipt.lr?.packages !==
                                            undefined
                                            ? formatQuantity(
                                                  deliveryReceipt.lr.packages,
                                              )
                                            : '—'}
                                    </div>
                                    <div>
                                        <strong>Weight :</strong>{' '}
                                        {deliveryReceipt.lr?.weight_kg !==
                                            null &&
                                        deliveryReceipt.lr?.weight_kg !==
                                            undefined
                                            ? formatKgAsMt(
                                                  String(
                                                      deliveryReceipt.lr
                                                          .weight_kg,
                                                  ),
                                              )
                                            : '—'}
                                    </div>
                                </div>
                            </div>

                            <table className="w-full border-collapse text-[10.5px]">
                                <thead>
                                    <tr>
                                        <th className="w-[62%] border border-black px-2 py-1 text-center font-bold">
                                            PARTICULARS
                                        </th>
                                        <th className="w-[38%] border border-black px-2 py-1 text-center font-bold">
                                            AMOUNT
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr>
                                        <td className="border border-black px-2 py-0.5">
                                            Basis of Booking
                                        </td>
                                        <td className="border border-black px-2 py-0.5 text-right">
                                            {basisOfBooking}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="border border-black px-2 py-0.5">
                                            Freight
                                        </td>
                                        <td className="border border-black px-2 py-0.5 text-right">
                                            {fmtPlainMoney(
                                                deliveryReceipt.freight,
                                            )}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="border border-black px-2 py-0.5">
                                            Handling Charge
                                        </td>
                                        <td className="border border-black px-2 py-0.5 text-right">
                                            {fmtPlainMoney(
                                                deliveryReceipt.handling_charge,
                                            )}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="border border-black px-2 py-0.5">
                                            Delivery Charge
                                        </td>
                                        <td className="border border-black px-2 py-0.5 text-right">
                                            {fmtPlainMoney(
                                                deliveryReceipt.delivery_charge,
                                            )}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="border border-black px-2 py-0.5">
                                            Stationery Charge
                                        </td>
                                        <td className="border border-black px-2 py-0.5 text-right">
                                            {fmtPlainMoney(
                                                deliveryReceipt.stationery_charge,
                                            )}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="border border-black px-2 py-0.5">
                                            Demurrage
                                        </td>
                                        <td className="border border-black px-2 py-0.5 text-right">
                                            {fmtPlainMoney(
                                                deliveryReceipt.demurrage,
                                            )}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="border border-black px-2 py-0.5">
                                            Other Charge
                                        </td>
                                        <td className="border border-black px-2 py-0.5 text-right">
                                            {fmtPlainMoney(
                                                deliveryReceipt.other_charge,
                                            )}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="border border-black px-2 py-0.5">
                                            Less
                                        </td>
                                        <td className="border border-black px-2 py-0.5 text-right">
                                            {fmtPlainMoney(
                                                deliveryReceipt.less_amount,
                                            )}
                                        </td>
                                    </tr>
                                    {mayViewFreight &&
                                    num(deliveryReceipt.gst_amount) > 0 ? (
                                        <tr>
                                            <td className="border border-black px-2 py-0.5">
                                                GST (
                                                {num(
                                                    deliveryReceipt.gst_rate,
                                                ).toFixed(2)}
                                                %)
                                            </td>
                                            <td className="border border-black px-2 py-0.5 text-right">
                                                {fmtPlainMoney(
                                                    deliveryReceipt.gst_amount,
                                                )}
                                            </td>
                                        </tr>
                                    ) : null}
                                    <tr className="font-bold">
                                        <td className="border border-black px-2 py-1">
                                            TOTAL
                                        </td>
                                        <td className="border border-black px-2 py-1 text-right">
                                            {mayViewFreight
                                                ? receiptTotalExclCarriage.toLocaleString(
                                                      'en-US',
                                                      {
                                                          minimumFractionDigits: 2,
                                                          maximumFractionDigits: 2,
                                                      },
                                                  )
                                                : '—'}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>

                            <div className="mt-3 text-right text-[10.5px]">
                                {deliveryReceipt.prepared_by ? (
                                    <div className="font-bold uppercase">
                                        {deliveryReceipt.prepared_by}
                                    </div>
                                ) : null}
                                <div>Prepared By</div>
                            </div>
                        </div>
                        <div className="mt-0.5 text-right text-[7px] leading-none font-bold text-slate-600">
                            Digitally Managed by TruckBill (www.truckbill.in)
                        </div>
                        </div>

                        {/* Panel 2: GATE PASS */}
                        <div className="border border-black bg-white px-1 pt-1 pb-0.5 text-black">
                        <div className="border border-black bg-white p-2.5 text-[11px] leading-snug">
                            <div className="mb-1.5 border-b-2 border-black pb-1.5 text-center">
                                <div className="flex items-center justify-center gap-2">
                                    {company.logo_url ? (
                                        <img
                                            src={company.logo_url}
                                            alt={company.name}
                                            className="max-h-8 max-w-20 object-contain"
                                        />
                                    ) : null}
                                    <div className="text-base font-bold uppercase">
                                        {company.name}
                                    </div>
                                </div>
                                {branch.address ||
                                company.registered_address ? (
                                    <div className="text-[10px]">
                                        {branch.address ||
                                            company.registered_address}
                                    </div>
                                ) : null}
                                {headerMeta ? (
                                    <div className="text-[10px]">
                                        {headerMeta}
                                    </div>
                                ) : null}
                            </div>

                            <div className="mb-1.5 text-center text-lg font-bold tracking-wider uppercase">
                                GATE PASS
                            </div>

                            <div className="mb-1.5 flex justify-between font-bold">
                                <span>
                                    Gate Pass No. : {deliveryReceipt.dr_number}
                                </span>
                                <span>
                                    Date :{' '}
                                    {fmtSlashDate(deliveryReceipt.dr_date)}
                                </span>
                            </div>

                            <div className="mb-2 grid grid-cols-12 gap-x-3 gap-y-0.5 text-[11px]">
                                <div className="col-span-7 space-y-0.5">
                                    <div>
                                        <strong>Consignee :</strong>{' '}
                                        {deliveryReceipt.consignee_name || '—'}
                                    </div>
                                    <div>
                                        <strong>Address :</strong>{' '}
                                        {deliveryReceipt.consignee_address ||
                                            '—'}
                                    </div>
                                    <div>
                                        <strong>City :</strong>{' '}
                                        {deliveryReceipt.consignee_city || '—'}
                                    </div>
                                    <div>
                                        <strong>G.R. No :</strong>{' '}
                                        {deliveryReceipt.lr?.lr_number || '—'}
                                    </div>
                                    <div>
                                        <strong>From :</strong>{' '}
                                        {deliveryReceipt.lr
                                            ?.from_station_name || '—'}
                                    </div>
                                    <div>
                                        <strong>Goods Name :</strong>{' '}
                                        {deliveryReceipt.lr?.goods_name || '—'}
                                    </div>
                                    <div>
                                        <strong>Pvt. Mark :</strong>{' '}
                                        {deliveryReceipt.lr?.private_marka ||
                                            '—'}
                                    </div>
                                </div>
                                <div className="col-span-5 space-y-0.5">
                                    <div>
                                        <strong>GR Date :</strong>{' '}
                                        {fmtSlashDate(
                                            deliveryReceipt.lr?.lr_date,
                                        )}
                                    </div>
                                    <div>
                                        <strong>Haste Name :</strong>{' '}
                                        {deliveryReceipt.haste ||
                                            deliveryReceipt.lr?.private_marka ||
                                            '—'}
                                    </div>
                                    <div>
                                        <strong>Nugs :</strong>{' '}
                                        {deliveryReceipt.lr?.packages !==
                                            null &&
                                        deliveryReceipt.lr?.packages !==
                                            undefined
                                            ? formatQuantity(
                                                  deliveryReceipt.lr.packages,
                                              )
                                            : '—'}
                                    </div>
                                    <div>
                                        <strong>Weight :</strong>{' '}
                                        {deliveryReceipt.lr?.weight_kg !==
                                            null &&
                                        deliveryReceipt.lr?.weight_kg !==
                                            undefined
                                            ? formatKgAsMt(
                                                  String(
                                                      deliveryReceipt.lr
                                                          .weight_kg,
                                                  ),
                                              )
                                            : '—'}
                                    </div>
                                </div>
                            </div>

                            <div className="mt-2 border-t border-black pt-1 text-[10.5px] font-bold">
                                <div className="flex justify-between py-0.5">
                                    <span>Freight Amount:</span>
                                    <span>
                                        {mayViewFreight
                                            ? receiptTotalExclCarriage.toLocaleString(
                                                  'en-US',
                                                  {
                                                      minimumFractionDigits: 2,
                                                      maximumFractionDigits: 2,
                                                  },
                                              )
                                            : '—'}
                                    </span>
                                </div>
                                <div className="flex justify-between py-0.5">
                                    <span>Carriage Charge :</span>
                                    <span>
                                        {fmtPlainMoney(
                                            deliveryReceipt.cartage_charge,
                                        )}
                                    </span>
                                </div>
                                <div className="mt-1 flex justify-between border-y-2 border-black py-1 text-[11px] font-bold">
                                    <span>Grand Total :</span>
                                    <span>
                                        {fmtPlainMoney(
                                            deliveryReceipt.final_amount,
                                        )}
                                    </span>
                                </div>
                            </div>

                            <div className="mt-3 text-right text-[10.5px]">
                                {deliveryReceipt.prepared_by ? (
                                    <div className="font-bold uppercase">
                                        {deliveryReceipt.prepared_by}
                                    </div>
                                ) : null}
                                <div>Prepared By</div>
                            </div>
                        </div>

                        <div className="mt-0.5 text-right text-[7px] leading-none font-bold text-slate-600">
                            Digitally Managed by TruckBill (www.truckbill.in)
                        </div>
                        </div>
                    </div>
                ) : (
                    <>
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
                    </>
                )}
            </PartloadLegacyPrintShell>
        </>
    );
}
