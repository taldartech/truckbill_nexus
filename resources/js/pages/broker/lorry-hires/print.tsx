import { Head } from '@inertiajs/react';
import { PrintDocumentShell } from '@/components/print/print-document-shell';
import { PrintOuterFrame } from '@/components/print/print-outer-frame';
import { PrintToolbar } from '@/components/print/print-toolbar';
import {
    formatAmount,
    formatAmountInWords,
    formatPrintWeightFromKg,
} from '@/lib/display-format';
import type { PrintTemplateProps } from '@/lib/print-template';

type Props = {
    company: {
        name: string;
        gstin: string | null;
        pan?: string | null;
        registered_address?: string | null;
        city?: string | null;
        state?: string | null;
        pin?: string | null;
        mobile?: string | null;
        logo_url?: string | null;
        signature_url?: string | null;
    };
    branch: {
        name: string;
        address?: string | null;
        contact_number?: string | null;
    };
    lorryHire: {
        hire_number: string;
        lr_number: string | null;
        lr_date: string | null;
        billing_customer_name: string | null;
        consignor_name?: string | null;
        consignee_name?: string | null;
        transporter_name: string | null;
        transporter_pan?: string | null;
        transporter_beneficiary?: string | null;
        vehicle_registration: string | null;
        vehicle_type?: string | null;
        vehicle_model?: string | null;
        driver_name?: string | null;
        driver_mobile?: string | null;
        loading_station: string | null;
        unloading_station: string | null;
        eway_bill_number?: string | null;
        eway_bill_valid_until?: string | null;
        memo_number?: string | null;
        pod_number?: string | null;
        freight_total: string | null;
        tds_percent?: string | null;
        tds_amount: string | null;
        net_payable: string | null;
        outstanding_amount: string | null;
        remarks: string | null;
        goods_lines: Array<{
            goods_label?: string | null;
            rate_type_label?: string | null;
            rate: string | null;
            freight_amount: string | null;
            loading_weight: string | null;
        }>;
        custom_amounts: Array<{ description: string; amount: string | null }>;
        vouchers?: Array<{
            id: string;
            voucher_number: string;
            voucher_date: string | null;
            payment_type: string;
            payment_mode: string | null;
            amount: string | null;
            status: string;
        }>;
    };
    urls?: { show?: string; pdf?: string };
    sampleBanner?: string | null;
    printTemplate?: PrintTemplateProps | null;
};

export default function LorryHirePrint({
    company,
    branch,
    lorryHire,
    urls,
    sampleBanner,
    printTemplate,
}: Props) {
    const variant = printTemplate?.layout_variant ?? null;
    const isDetailed = variant === 'detailed';
    const isBrokerHindi = variant === 'broker_challan_hindi';
    const isBrokerEnglish = variant === 'broker_challan_english';
    const companyAddress = [
        company.registered_address,
        company.city,
        company.state,
        company.pin,
    ]
        .filter(Boolean)
        .join(', ');
    const netWords = formatAmountInWords(lorryHire.net_payable);

    if (isBrokerHindi) {
        return (
            <PrintDocumentShell printTemplate={printTemplate}>
                <Head title={`Print ${lorryHire.hire_number}`} />
                <div className="min-h-screen bg-slate-100 py-4 print:bg-white print:py-0">
                    <PrintToolbar
                        backHref={urls?.show}
                        backLabel="Back to Lorry Hire"
                        printLabel="Print Challan"
                        templateName={printTemplate?.template_name}
                        pdfDownloadUrl={urls?.pdf}
                    />
                    <PrintOuterFrame className="mx-auto max-w-4xl print:max-w-none">
                        <div
                            className="border-[1.5px] border-black bg-white p-4 text-[11px] text-black print:p-2"
                            data-testid="lorry-hire-print"
                        >
                            {sampleBanner ? (
                                <p className="mb-2 border border-amber-600 bg-amber-50 px-2 py-1 text-center font-medium">
                                    {sampleBanner}
                                </p>
                            ) : null}

                            <table className="mb-2 w-full border-collapse">
                                <tbody>
                                    <tr>
                                        <td className="w-[26%] text-left align-top">
                                            <span className="text-[17px] font-bold">
                                                (भाड़ा-चालान)
                                            </span>
                                        </td>
                                        <td className="w-[48%] text-center align-top">
                                            {company.logo_url ? (
                                                <img
                                                    src={company.logo_url}
                                                    alt={`${company.name} logo`}
                                                    className="mx-auto mb-1 max-h-9 object-contain"
                                                />
                                            ) : null}
                                            <div className="text-[20px] font-extrabold uppercase">
                                                {company.name}
                                            </div>
                                            {companyAddress ? (
                                                <div className="text-[10px]">
                                                    {companyAddress}
                                                </div>
                                            ) : null}
                                            <div className="text-[10px]">
                                                GSTIN: {company.gstin ?? '—'}
                                            </div>
                                        </td>
                                        <td className="w-[26%] text-right align-top text-[10.5px]">
                                            <div>
                                                <b>Tel.:</b>{' '}
                                                {company.mobile ?? '—'}
                                            </div>
                                            <div className="mt-4">
                                                चालान नं.{' '}
                                                <span className="inline-block min-w-16 border-b border-dotted border-black px-1 font-semibold">
                                                    {lorryHire.hire_number}
                                                </span>
                                            </div>
                                            <div className="mt-1">
                                                दिनांक{' '}
                                                <span className="inline-block min-w-16 border-b border-dotted border-black px-1 font-semibold">
                                                    {lorryHire.lr_date ?? '—'}
                                                </span>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>

                            <div className="my-2 border-y border-black py-1.5 leading-7">
                                ट्रक नं.{' '}
                                <span className="inline-block min-w-24 border-b border-dotted border-black px-1.5 font-semibold">
                                    {lorryHire.vehicle_registration ?? '—'}
                                </span>{' '}
                                ड्राईवर श्री{' '}
                                <span className="inline-block min-w-28 border-b border-dotted border-black px-1.5 font-semibold">
                                    {lorryHire.driver_name ?? '—'}
                                </span>{' '}
                                ट्रक मालिक का नाम{' '}
                                <span className="inline-block min-w-36 border-b border-dotted border-black px-1.5 font-semibold">
                                    {lorryHire.transporter_name ?? '—'}
                                </span>
                                <br />
                                कहाँ से{' '}
                                <span className="inline-block min-w-24 border-b border-dotted border-black px-1.5 font-semibold">
                                    {lorryHire.loading_station ?? '—'}
                                </span>{' '}
                                कहाँ को{' '}
                                <span className="inline-block min-w-24 border-b border-dotted border-black px-1.5 font-semibold">
                                    {lorryHire.unloading_station ?? '—'}
                                </span>{' '}
                                बिल्टी नं.{' '}
                                <span className="inline-block min-w-24 border-b border-dotted border-black px-1.5 font-semibold">
                                    {lorryHire.lr_number ?? '—'}
                                </span>
                            </div>

                            <table className="mt-2 w-full border-collapse text-[10.5px]">
                                <thead>
                                    <tr className="bg-slate-100">
                                        <th className="border border-black px-1.5 py-1 text-left">
                                            भेजने वाले का नाम
                                        </th>
                                        <th className="border border-black px-1.5 py-1 text-left">
                                            पाने वाले का नाम
                                        </th>
                                        <th className="border border-black px-1.5 py-1 text-left">
                                            बिल्टी नं.
                                        </th>
                                        <th className="border border-black px-1.5 py-1 text-left">
                                            विवरण
                                        </th>
                                        <th className="border border-black px-1.5 py-1 text-right">
                                            वजन
                                        </th>
                                        <th className="border border-black px-1.5 py-1 text-right">
                                            रेट
                                        </th>
                                        <th className="border border-black px-1.5 py-1 text-right">
                                            कुल रकम
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {(lorryHire.goods_lines ?? []).map(
                                        (line, idx) => (
                                            <tr
                                                key={`${line.goods_label ?? 'row'}-${idx}`}
                                            >
                                                <td className="border border-black px-1.5 py-1">
                                                    {lorryHire.consignor_name ??
                                                        '—'}
                                                </td>
                                                <td className="border border-black px-1.5 py-1">
                                                    {lorryHire.consignee_name ??
                                                        '—'}
                                                </td>
                                                <td className="border border-black px-1.5 py-1">
                                                    {lorryHire.lr_number ?? '—'}
                                                </td>
                                                <td className="border border-black px-1.5 py-1">
                                                    {line.goods_label ?? '—'}
                                                </td>
                                                <td className="border border-black px-1.5 py-1 text-right">
                                                    {line.loading_weight
                                                        ? formatPrintWeightFromKg(
                                                              line.loading_weight,
                                                          )
                                                        : '—'}
                                                </td>
                                                <td className="border border-black px-1.5 py-1 text-right">
                                                    {line.rate
                                                        ? formatAmount(
                                                              line.rate,
                                                          )
                                                        : '—'}
                                                </td>
                                                <td className="border border-black px-1.5 py-1 text-right">
                                                    {line.freight_amount
                                                        ? formatAmount(
                                                              line.freight_amount,
                                                          )
                                                        : '—'}
                                                </td>
                                            </tr>
                                        ),
                                    )}
                                </tbody>
                            </table>

                            <div className="mt-3 grid grid-cols-3 gap-3">
                                <div className="col-span-2 text-[11px]">
                                    <p className="mb-2">
                                        <b>R.C. PAN / TDS FORM:</b> जमा □
                                        &nbsp;&nbsp;&nbsp; बाकी □
                                    </p>
                                    {netWords ? (
                                        <p className="text-[10px]">
                                            <b>शब्दों में:</b> {netWords}
                                        </p>
                                    ) : null}
                                    {lorryHire.remarks ? (
                                        <p className="mt-1 text-[10px]">
                                            <b>नोट:</b> {lorryHire.remarks}
                                        </p>
                                    ) : null}
                                </div>
                                <table className="w-full border-collapse text-[10.5px]">
                                    <tbody>
                                        <tr>
                                            <td className="border border-black px-2 py-1">
                                                कुल भाड़ा (Total Freight)
                                            </td>
                                            <td className="border border-black px-2 py-1 text-right">
                                                {lorryHire.freight_total
                                                    ? formatAmount(
                                                          lorryHire.freight_total,
                                                      )
                                                    : '—'}
                                            </td>
                                        </tr>
                                        <tr>
                                            <td className="border border-black px-2 py-1">
                                                TDS
                                            </td>
                                            <td className="border border-black px-2 py-1 text-right">
                                                {lorryHire.tds_amount
                                                    ? formatAmount(
                                                          lorryHire.tds_amount,
                                                      )
                                                    : '—'}
                                            </td>
                                        </tr>
                                        <tr>
                                            <td className="border border-black px-2 py-1">
                                                शुद्ध देय (Net Payable)
                                            </td>
                                            <td className="border border-black px-2 py-1 text-right">
                                                {lorryHire.net_payable
                                                    ? formatAmount(
                                                          lorryHire.net_payable,
                                                      )
                                                    : '—'}
                                            </td>
                                        </tr>
                                        <tr>
                                            <td className="border border-black px-2 py-1 font-bold">
                                                शेष देय (Balance)
                                            </td>
                                            <td className="border border-black px-2 py-1 text-right font-bold">
                                                {lorryHire.outstanding_amount
                                                    ? formatAmount(
                                                          lorryHire.outstanding_amount,
                                                      )
                                                    : '—'}
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <div className="mt-8 flex justify-between border-t border-black pt-2 text-[11px] font-semibold">
                                <span>हस्ताक्षर ड्राईवर / मालिक</span>
                                <span>वास्ते {company.name}</span>
                            </div>
                        </div>
                    </PrintOuterFrame>
                </div>
            </PrintDocumentShell>
        );
    }

    return (
        <PrintDocumentShell printTemplate={printTemplate}>
            <Head title={`Print ${lorryHire.hire_number}`} />
            <div className="min-h-screen bg-slate-100 py-4 print:bg-white print:py-0">
                <PrintToolbar
                    backHref={urls?.show}
                    backLabel="Back to Lorry Hire"
                    printLabel="Print Challan"
                    templateName={printTemplate?.template_name}
                    pdfDownloadUrl={urls?.pdf}
                />

                <PrintOuterFrame className="mx-auto max-w-[210mm] print:max-w-none">
                    <div
                        className="broker-op-print bg-white print:shadow-none"
                        data-testid="lorry-hire-print"
                    >
                        {sampleBanner ? (
                            <p className="broker-op-print__banner">
                                {sampleBanner}
                            </p>
                        ) : null}

                        {isDetailed || isBrokerEnglish ? (
                            <div className="border-[1.5px] border-black p-2.5 text-[9px]">
                                <div className="mb-1.5 flex items-center justify-between gap-2 border-b border-black pb-1.5">
                                    <div className="w-16">
                                        {company.logo_url ? (
                                            <img
                                                src={company.logo_url}
                                                alt={`${company.name} logo`}
                                                className="max-h-9 max-w-14 object-contain"
                                            />
                                        ) : null}
                                    </div>
                                    <div className="text-center">
                                        <p className="text-sm font-extrabold tracking-widest uppercase">
                                            CHALLAN
                                        </p>
                                        <p className="text-[11px] font-bold">
                                            {company.name}
                                        </p>
                                    </div>
                                    <div className="w-28 text-right text-[8px]">
                                        <span className="text-slate-500">
                                            Mobile
                                        </span>
                                        <br />
                                        {company.mobile ??
                                            branch.contact_number ??
                                            '—'}
                                    </div>
                                </div>

                                <table>
                                    <tbody>
                                        <tr>
                                            <td style={{ width: '50%' }}>
                                                <span className="text-[7.5px] text-slate-500">
                                                    Registered office / Branch (
                                                    {branch.name})
                                                </span>
                                                <br />
                                                {companyAddress ||
                                                    branch.address ||
                                                    '—'}
                                            </td>
                                            <td style={{ width: '25%' }}>
                                                <span className="text-[7.5px] text-slate-500">
                                                    Challan / Hire No.
                                                </span>
                                                <br />
                                                <strong>
                                                    {lorryHire.hire_number}
                                                </strong>
                                            </td>
                                            <td style={{ width: '25%' }}>
                                                <span className="text-[7.5px] text-slate-500">
                                                    GST / PAN
                                                </span>
                                                <br />
                                                {company.gstin ?? '—'}
                                                {company.pan
                                                    ? ` / ${company.pan}`
                                                    : ''}
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>

                                <table>
                                    <thead>
                                        <tr>
                                            <th>Date</th>
                                            <th>Vehicle No.</th>
                                            <th>Vehicle Type</th>
                                            <th>Model</th>
                                            <th>Driver / Contact</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr>
                                            <td>{lorryHire.lr_date ?? '—'}</td>
                                            <td>
                                                {lorryHire.vehicle_registration ??
                                                    '—'}
                                            </td>
                                            <td>
                                                {lorryHire.vehicle_type ?? '—'}
                                            </td>
                                            <td>
                                                {lorryHire.vehicle_model ?? '—'}
                                            </td>
                                            <td>
                                                {lorryHire.driver_name ?? '—'}
                                                {lorryHire.driver_mobile
                                                    ? ` (${lorryHire.driver_mobile})`
                                                    : ''}
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>

                                <table>
                                    <thead>
                                        <tr>
                                            <th>Loaded From</th>
                                            <th>Destination</th>
                                            <th>Payee / Transporter PAN</th>
                                            <th>E-Way Bill</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr>
                                            <td>
                                                {lorryHire.loading_station ??
                                                    '—'}
                                            </td>
                                            <td>
                                                {lorryHire.unloading_station ??
                                                    '—'}
                                            </td>
                                            <td>
                                                {lorryHire.transporter_name ??
                                                    '—'}
                                                {lorryHire.transporter_pan
                                                    ? ` · PAN: ${lorryHire.transporter_pan}`
                                                    : ''}
                                            </td>
                                            <td>
                                                {lorryHire.eway_bill_number ??
                                                    '—'}
                                                {lorryHire.eway_bill_valid_until
                                                    ? ` (Valid: ${lorryHire.eway_bill_valid_until})`
                                                    : ''}
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        ) : (
                            <header className="broker-op-print__header">
                                <div className="flex items-start gap-2.5">
                                    {company.logo_url ? (
                                        <img
                                            src={company.logo_url}
                                            alt={`${company.name} logo`}
                                            className="max-h-10 max-w-16 object-contain"
                                        />
                                    ) : null}
                                    <div>
                                        <h1 className="broker-op-print__title">
                                            {company.name}
                                        </h1>
                                        <p>
                                            Branch: {branch.name}
                                            {company.mobile
                                                ? ` · Mob: ${company.mobile}`
                                                : ''}
                                        </p>
                                        <p>GSTIN: {company.gstin ?? '—'}</p>
                                    </div>
                                </div>
                                <div className="text-end">
                                    <p className="broker-op-print__title">
                                        Lorry Hire {lorryHire.hire_number}
                                    </p>
                                    <p>GR Date: {lorryHire.lr_date ?? '—'}</p>
                                    {lorryHire.memo_number ? (
                                        <p>Memo: {lorryHire.memo_number}</p>
                                    ) : null}
                                </div>
                            </header>
                        )}

                        <table>
                            <tbody>
                                <tr>
                                    <th>LR Number</th>
                                    <td>{lorryHire.lr_number ?? '—'}</td>
                                    <th>Customer</th>
                                    <td>
                                        {lorryHire.billing_customer_name ?? '—'}
                                    </td>
                                </tr>
                                <tr>
                                    <th>Consignor</th>
                                    <td>{lorryHire.consignor_name ?? '—'}</td>
                                    <th>Consignee</th>
                                    <td>{lorryHire.consignee_name ?? '—'}</td>
                                </tr>
                                <tr>
                                    <th>Payee</th>
                                    <td>{lorryHire.transporter_name ?? '—'}</td>
                                    <th>Truck</th>
                                    <td>
                                        {lorryHire.vehicle_registration ?? '—'}
                                    </td>
                                </tr>
                                <tr>
                                    <th>Route</th>
                                    <td colSpan={3}>
                                        {lorryHire.loading_station ?? '—'} →{' '}
                                        {lorryHire.unloading_station ?? '—'}
                                    </td>
                                </tr>
                            </tbody>
                        </table>

                        <table>
                            <thead>
                                <tr>
                                    <th>Goods</th>
                                    <th>Weight</th>
                                    <th>Rate Type</th>
                                    <th className="text-end">Rate</th>
                                    <th className="text-end">Freight</th>
                                </tr>
                            </thead>
                            <tbody>
                                {lorryHire.goods_lines.map((line, index) => (
                                    <tr
                                        key={`${line.goods_label ?? 'line'}-${index}`}
                                    >
                                        <td>{line.goods_label ?? '—'}</td>
                                        <td>
                                            {line.loading_weight
                                                ? formatPrintWeightFromKg(
                                                      line.loading_weight,
                                                  )
                                                : '—'}
                                        </td>
                                        <td>{line.rate_type_label ?? '—'}</td>
                                        <td className="text-end">
                                            {line.rate
                                                ? formatAmount(line.rate)
                                                : '—'}
                                        </td>
                                        <td className="text-end">
                                            {line.freight_amount
                                                ? formatAmount(
                                                      line.freight_amount,
                                                  )
                                                : '—'}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>

                        {lorryHire.custom_amounts.length > 0 ? (
                            <table>
                                <thead>
                                    <tr>
                                        <th>Additional / Custom Charge</th>
                                        <th className="text-end">Amount</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {lorryHire.custom_amounts.map((row) => (
                                        <tr key={row.description}>
                                            <td>{row.description}</td>
                                            <td className="text-end">
                                                {row.amount
                                                    ? formatAmount(row.amount)
                                                    : '—'}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        ) : null}

                        <table>
                            <tbody>
                                <tr>
                                    <th>Transporter Freight</th>
                                    <td className="text-end">
                                        {lorryHire.freight_total
                                            ? formatAmount(
                                                  lorryHire.freight_total,
                                              )
                                            : '—'}
                                    </td>
                                </tr>
                                <tr>
                                    <th>
                                        TDS
                                        {lorryHire.tds_percent
                                            ? ` (${lorryHire.tds_percent}%)`
                                            : ''}
                                    </th>
                                    <td className="text-end">
                                        {lorryHire.tds_amount
                                            ? formatAmount(lorryHire.tds_amount)
                                            : '—'}
                                    </td>
                                </tr>
                                <tr>
                                    <th>Net Payable</th>
                                    <td className="text-end font-bold">
                                        {lorryHire.net_payable
                                            ? formatAmount(
                                                  lorryHire.net_payable,
                                              )
                                            : '—'}
                                    </td>
                                </tr>
                                <tr>
                                    <th>Outstanding Balance</th>
                                    <td className="text-end font-bold">
                                        {lorryHire.outstanding_amount
                                            ? formatAmount(
                                                  lorryHire.outstanding_amount,
                                              )
                                            : '—'}
                                    </td>
                                </tr>
                            </tbody>
                        </table>

                        {lorryHire.vouchers && lorryHire.vouchers.length > 0 ? (
                            <table>
                                <thead>
                                    <tr>
                                        <th>Voucher No.</th>
                                        <th>Date</th>
                                        <th>Type / Mode</th>
                                        <th>Status</th>
                                        <th className="text-end">Amount</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {lorryHire.vouchers.map((v) => (
                                        <tr key={v.id}>
                                            <td>{v.voucher_number}</td>
                                            <td>{v.voucher_date ?? '—'}</td>
                                            <td>
                                                {v.payment_type}
                                                {v.payment_mode
                                                    ? ` · ${v.payment_mode}`
                                                    : ''}
                                            </td>
                                            <td className="uppercase">
                                                {v.status}
                                            </td>
                                            <td className="text-end">
                                                {v.amount
                                                    ? formatAmount(v.amount)
                                                    : '—'}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        ) : null}

                        {netWords ? (
                            <p className="mb-1 text-[9.5px]">
                                <strong>Net Payable in Words:</strong>{' '}
                                {netWords}
                            </p>
                        ) : null}

                        {lorryHire.remarks ? (
                            <p className="mb-2">
                                <strong>Remarks:</strong> {lorryHire.remarks}
                            </p>
                        ) : null}

                        <div className="broker-op-print__signatures">
                            <p>Prepared By</p>
                            <p>Driver / Truck Owner Signature</p>
                            <div>
                                {company.signature_url ? (
                                    <img
                                        src={company.signature_url}
                                        alt="Authorised Signatory"
                                        className="mb-1 max-h-10 object-contain"
                                    />
                                ) : null}
                                <p>Authorised Signatory ({company.name})</p>
                            </div>
                        </div>
                    </div>
                </PrintOuterFrame>
            </div>
        </PrintDocumentShell>
    );
}
