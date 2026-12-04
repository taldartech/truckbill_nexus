import { Head } from '@inertiajs/react';
import { PrintDocumentShell } from '@/components/print/print-document-shell';
import { PrintToolbar } from '@/components/print/print-toolbar';
import {
    formatAmount,
    formatAmountInWords,
    formatKgAsMt,
    formatPercent,
} from '@/lib/display-format';
import type { PrintTemplateProps } from '@/lib/print-template';

type BillingCustomer = {
    name: string;
    gstin: string | null;
    pan?: string | null;
    address?: string | null;
    city?: string | null;
    state?: string | null;
    contact_number?: string | null;
};

type Props = {
    invoice: {
        id: string;
        invoice_number: string;
        invoice_date: string | null;
        payment_status?: string;
        particulars_mode: string;
        billing_customer: BillingCustomer | null;
        lines: Array<{
            id: string;
            lr_number: string | null;
            lr_date?: string | null;
            consignor_name?: string | null;
            consignee_name?: string | null;
            from_station?: string | null;
            to_station?: string | null;
            vehicle_registration?: string | null;
            driver_name?: string | null;
            trip_type?: string | null;
            pickup_date?: string | null;
            delivery_date?: string | null;
            goods_label?: string | null;
            weight_kg?: string | null;
            base_freight: string | null;
        }>;
        charges?: Array<{
            charge_type: string;
            description: string;
            amount: string | null;
        }>;
        payments?: Array<{
            id: string;
            payment_date: string;
            amount_received: string | null;
            tds_amount: string | null;
            settlement_amount: string | null;
            payment_mode?: string | null;
        }>;
        base_freight_total: string | null;
        additional_charges_total?: string | null;
        taxable_total?: string | null;
        gst_amount: string | null;
        cgst_amount?: string | null;
        sgst_amount?: string | null;
        igst_amount?: string | null;
        cgst_rate?: string | null;
        sgst_rate?: string | null;
        igst_rate?: string | null;
        gst_rate_percent?: string | null;
        supply_type?: string | null;
        tax_liability?: string | null;
        invoice_total: string | null;
        amount_received_total?: string | null;
        tds_received_total?: string | null;
        balance_due?: string | null;
    };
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
    branch?: {
        name: string;
        address?: string | null;
        contact_number?: string | null;
    };
    urls?: {
        show?: string;
        index?: string;
        pdf?: string;
    };
    sampleBanner?: string | null;
    printTemplate?: PrintTemplateProps | null;
};

function hasPositive(value: string | null | undefined): boolean {
    if (!value || value === '—') {
        return false;
    }

    const n = Number(value);

    return Number.isFinite(n) && n > 0;
}

export default function TripInvoicePrint({
    invoice,
    company,
    branch,
    urls,
    sampleBanner,
    printTemplate,
}: Props) {
    const variant = printTemplate?.layout_variant ?? null;
    const isGstSummary = variant === 'gst';
    const isReceipt = variant === 'receipt';
    const firstLine = invoice.lines[0];
    const companyAddr = [
        company.registered_address,
        company.city,
        company.state,
        company.pin,
    ]
        .filter(Boolean)
        .join(', ');
    const customerAddr = [
        invoice.billing_customer?.address,
        invoice.billing_customer?.city,
        invoice.billing_customer?.state,
    ]
        .filter(Boolean)
        .join(', ');
    const totalWords = formatAmountInWords(invoice.invoice_total);

    return (
        <PrintDocumentShell printTemplate={printTemplate}>
            <Head title={`Print ${invoice.invoice_number}`} />
            <div className="min-h-screen bg-slate-100 py-4 print:bg-white print:py-0">
                <PrintToolbar
                    backHref={urls?.show}
                    backLabel="Back to Invoice"
                    secondaryHref={urls?.index}
                    secondaryLabel="All Invoices"
                    printLabel={isReceipt ? 'Print Receipt' : 'Print Invoice'}
                    templateName={printTemplate?.template_name}
                    pdfDownloadUrl={urls?.pdf}
                />

                <div
                    className="mx-auto max-w-4xl bg-white p-4 text-[8.5pt] text-slate-900 shadow-sm print:max-w-none print:p-0 print:shadow-none"
                    data-testid="trip-invoice-print"
                >
                    {sampleBanner ? (
                        <p className="mb-2 border border-amber-600 bg-amber-50 px-3 py-2 text-center font-medium">
                            {sampleBanner}
                        </p>
                    ) : null}

                    <div className="overflow-hidden border-[1.5px] border-black">
                        <header className="flex items-start justify-between gap-4 bg-[#2FB36F] px-4 py-3 text-white">
                            <div className="flex items-start gap-3">
                                {company.logo_url ? (
                                    <img
                                        src={company.logo_url}
                                        alt={`${company.name} logo`}
                                        className="max-h-12 max-w-20 rounded bg-white object-contain p-0.5"
                                    />
                                ) : null}
                                <div>
                                    <h1 className="text-base font-bold uppercase">
                                        {company.name}
                                    </h1>
                                    {companyAddr ? (
                                        <p className="text-[8pt] opacity-95">
                                            {companyAddr}
                                        </p>
                                    ) : null}
                                    <p className="text-[8pt] opacity-95">
                                        GSTIN: {company.gstin ?? '—'}
                                        {company.pan
                                            ? ` · PAN: ${company.pan}`
                                            : ''}
                                        {company.mobile
                                            ? ` · Mob: ${company.mobile}`
                                            : ''}
                                        {branch ? ` · ${branch.name}` : ''}
                                    </p>
                                </div>
                            </div>
                            <div className="text-right">
                                <p className="text-sm font-bold">
                                    {invoice.invoice_number}
                                </p>
                                <p className="text-[8pt]">
                                    Date: {invoice.invoice_date ?? '—'}
                                </p>
                            </div>
                        </header>

                        <div className="space-y-3 p-3">
                            <h2 className="text-center text-base font-extrabold tracking-widest uppercase">
                                {isReceipt
                                    ? 'TRIP PAYMENT RECEIPT'
                                    : isGstSummary
                                      ? 'TAX INVOICE (GST SUMMARY)'
                                      : 'TAX INVOICE'}
                            </h2>

                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <div className="border border-black p-2">
                                    <p className="text-[7.5pt] font-bold uppercase">
                                        Invoice To
                                    </p>
                                    <p className="text-[9.5pt] font-bold">
                                        {invoice.billing_customer?.name ?? '—'}
                                    </p>
                                    {customerAddr ? (
                                        <p className="text-[8pt]">
                                            {customerAddr}
                                        </p>
                                    ) : null}
                                    <p className="text-[8pt]">
                                        GSTIN:{' '}
                                        {invoice.billing_customer?.gstin ?? '—'}
                                        {invoice.billing_customer?.pan
                                            ? ` · PAN: ${invoice.billing_customer.pan}`
                                            : ''}
                                    </p>
                                </div>
                                <div className="border border-black p-2 text-[8pt]">
                                    <p className="text-[7.5pt] font-bold uppercase">
                                        Consignor / Consignee
                                    </p>
                                    <p>
                                        <strong>Consignor:</strong>{' '}
                                        {firstLine?.consignor_name ?? '—'}
                                    </p>
                                    <p>
                                        <strong>Consignee:</strong>{' '}
                                        {firstLine?.consignee_name ?? '—'}
                                    </p>
                                    <p>
                                        <strong>SAC Code:</strong> 996511 ·{' '}
                                        <strong>RCM:</strong>{' '}
                                        {invoice.tax_liability ===
                                        'reverse_charge'
                                            ? 'Yes'
                                            : 'No'}
                                    </p>
                                </div>
                            </div>

                            {firstLine ? (
                                <table className="w-full border-collapse text-[8pt]">
                                    <thead>
                                        <tr className="bg-[#2FB36F] text-white">
                                            <th
                                                colSpan={4}
                                                className="border border-black px-2 py-1 text-left uppercase"
                                            >
                                                Trip &amp; Consignment Details
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr>
                                            <td className="border border-black px-2 py-1">
                                                <strong>Vehicle No.:</strong>{' '}
                                                {firstLine.vehicle_registration ??
                                                    '—'}
                                            </td>
                                            <td className="border border-black px-2 py-1">
                                                <strong>Trip Type:</strong>{' '}
                                                {firstLine.trip_type
                                                    ? firstLine.trip_type.replaceAll(
                                                          '_',
                                                          ' ',
                                                      )
                                                    : '—'}
                                            </td>
                                            <td className="border border-black px-2 py-1">
                                                <strong>Origin:</strong>{' '}
                                                {firstLine.from_station ?? '—'}
                                            </td>
                                            <td className="border border-black px-2 py-1">
                                                <strong>Destination:</strong>{' '}
                                                {firstLine.to_station ?? '—'}
                                            </td>
                                        </tr>
                                        <tr>
                                            <td className="border border-black px-2 py-1">
                                                <strong>Driver:</strong>{' '}
                                                {firstLine.driver_name ?? '—'}
                                            </td>
                                            <td className="border border-black px-2 py-1">
                                                <strong>Pickup / Drop:</strong>{' '}
                                                {firstLine.pickup_date ?? '—'} /{' '}
                                                {firstLine.delivery_date ?? '—'}
                                            </td>
                                            <td className="border border-black px-2 py-1">
                                                <strong>Goods:</strong>{' '}
                                                {firstLine.goods_label ?? '—'}
                                            </td>
                                            <td className="border border-black px-2 py-1">
                                                <strong>Weight:</strong>{' '}
                                                {firstLine.weight_kg
                                                    ? formatKgAsMt(
                                                          firstLine.weight_kg,
                                                      )
                                                    : '—'}
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            ) : null}

                            <table className="w-full border-collapse text-left text-[8pt]">
                                <thead>
                                    <tr className="bg-[#2FB36F] text-white">
                                        <th className="border border-black px-2 py-1 text-center">
                                            S.No.
                                        </th>
                                        <th className="border border-black px-2 py-1">
                                            Particulars / LR
                                        </th>
                                        <th className="border border-black px-2 py-1 text-center">
                                            HSN/SAC
                                        </th>
                                        <th className="border border-black px-2 py-1 text-right">
                                            Amount (₹)
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {invoice.particulars_mode ===
                                    'combined_freight' ? (
                                        <tr>
                                            <td className="border border-black px-2 py-1 text-center">
                                                1
                                            </td>
                                            <td className="border border-black px-2 py-1">
                                                Consolidated Trip Freight (LRs:{' '}
                                                {invoice.lines
                                                    .map((l) => l.lr_number)
                                                    .join(', ')}
                                                )
                                            </td>
                                            <td className="border border-black px-2 py-1 text-center">
                                                996511
                                            </td>
                                            <td className="border border-black px-2 py-1 text-right tabular-nums">
                                                {formatAmount(
                                                    invoice.base_freight_total,
                                                )}
                                            </td>
                                        </tr>
                                    ) : (
                                        invoice.lines.map((line, index) => (
                                            <tr key={line.id ?? index}>
                                                <td className="border border-black px-2 py-1 text-center">
                                                    {index + 1}
                                                </td>
                                                <td className="border border-black px-2 py-1">
                                                    LR {line.lr_number ?? '—'}
                                                    {line.from_station ||
                                                    line.to_station
                                                        ? ` (${line.from_station ?? '—'} → ${line.to_station ?? '—'})`
                                                        : ''}
                                                </td>
                                                <td className="border border-black px-2 py-1 text-center">
                                                    996511
                                                </td>
                                                <td className="border border-black px-2 py-1 text-right tabular-nums">
                                                    {formatAmount(
                                                        line.base_freight,
                                                    )}
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                    {(invoice.charges ?? []).map(
                                        (charge, idx) => (
                                            <tr
                                                key={`${charge.charge_type}-${idx}`}
                                            >
                                                <td className="border border-black px-2 py-1 text-center">
                                                    +
                                                </td>
                                                <td className="border border-black px-2 py-1">
                                                    {charge.description ||
                                                        charge.charge_type}
                                                </td>
                                                <td className="border border-black px-2 py-1 text-center">
                                                    996511
                                                </td>
                                                <td className="border border-black px-2 py-1 text-right tabular-nums">
                                                    {formatAmount(
                                                        charge.amount,
                                                    )}
                                                </td>
                                            </tr>
                                        ),
                                    )}
                                    <tr className="bg-slate-50">
                                        <td
                                            colSpan={3}
                                            className="border border-black px-2 py-1 text-right font-medium"
                                        >
                                            Taxable Value
                                        </td>
                                        <td className="border border-black px-2 py-1 text-right font-medium tabular-nums">
                                            {formatAmount(
                                                invoice.taxable_total ??
                                                    invoice.base_freight_total,
                                            )}
                                        </td>
                                    </tr>
                                    {hasPositive(invoice.cgst_amount) ? (
                                        <tr>
                                            <td
                                                colSpan={3}
                                                className="border border-black px-2 py-1 text-right"
                                            >
                                                CGST
                                                {invoice.cgst_rate
                                                    ? ` (${formatPercent(invoice.cgst_rate)})`
                                                    : ''}
                                            </td>
                                            <td className="border border-black px-2 py-1 text-right tabular-nums">
                                                {formatAmount(
                                                    invoice.cgst_amount,
                                                )}
                                            </td>
                                        </tr>
                                    ) : null}
                                    {hasPositive(invoice.sgst_amount) ? (
                                        <tr>
                                            <td
                                                colSpan={3}
                                                className="border border-black px-2 py-1 text-right"
                                            >
                                                SGST
                                                {invoice.sgst_rate
                                                    ? ` (${formatPercent(invoice.sgst_rate)})`
                                                    : ''}
                                            </td>
                                            <td className="border border-black px-2 py-1 text-right tabular-nums">
                                                {formatAmount(
                                                    invoice.sgst_amount,
                                                )}
                                            </td>
                                        </tr>
                                    ) : null}
                                    {hasPositive(invoice.igst_amount) ? (
                                        <tr>
                                            <td
                                                colSpan={3}
                                                className="border border-black px-2 py-1 text-right"
                                            >
                                                IGST
                                                {invoice.igst_rate
                                                    ? ` (${formatPercent(invoice.igst_rate)})`
                                                    : ''}
                                            </td>
                                            <td className="border border-black px-2 py-1 text-right tabular-nums">
                                                {formatAmount(
                                                    invoice.igst_amount,
                                                )}
                                            </td>
                                        </tr>
                                    ) : null}
                                    <tr>
                                        <td
                                            colSpan={3}
                                            className="border border-black px-2 py-1 text-right"
                                        >
                                            Total GST
                                        </td>
                                        <td className="border border-black px-2 py-1 text-right tabular-nums">
                                            {formatAmount(invoice.gst_amount)}
                                        </td>
                                    </tr>
                                    <tr className="bg-slate-100 font-bold">
                                        <td
                                            colSpan={3}
                                            className="border border-black px-2 py-1.5 text-right"
                                        >
                                            Grand Total
                                        </td>
                                        <td className="border border-black px-2 py-1.5 text-right tabular-nums">
                                            {formatAmount(
                                                invoice.invoice_total,
                                            )}
                                        </td>
                                    </tr>
                                    {invoice.balance_due ? (
                                        <tr>
                                            <td
                                                colSpan={3}
                                                className="border border-black px-2 py-1 text-right"
                                            >
                                                Received{' '}
                                                {formatAmount(
                                                    invoice.amount_received_total ??
                                                        '0',
                                                )}{' '}
                                                · Balance Due
                                            </td>
                                            <td className="border border-black px-2 py-1 text-right font-semibold tabular-nums">
                                                {formatAmount(
                                                    invoice.balance_due,
                                                )}
                                            </td>
                                        </tr>
                                    ) : null}
                                </tbody>
                            </table>

                            {isGstSummary ? (
                                <div className="border border-emerald-600 bg-emerald-50/50 p-2 text-[8pt]">
                                    <p className="font-bold text-emerald-900 uppercase">
                                        GST Supply &amp; Statutory Summary
                                    </p>
                                    <p>
                                        Supply Type:{' '}
                                        {invoice.supply_type ?? 'intra_state'} ·
                                        Tax Liability:{' '}
                                        {invoice.tax_liability ??
                                            'forward_charge'}{' '}
                                        · GST Rate:{' '}
                                        {invoice.gst_rate_percent
                                            ? formatPercent(
                                                  invoice.gst_rate_percent,
                                              )
                                            : '0%'}{' '}
                                        · SAC: 996511
                                    </p>
                                </div>
                            ) : null}

                            {totalWords ? (
                                <p className="text-[8.2pt]">
                                    <strong>Amount in Words:</strong>{' '}
                                    {totalWords}
                                </p>
                            ) : null}

                            <div className="flex items-end justify-between pt-3">
                                <span className="text-[7.2pt] text-slate-500">
                                    Digitally Managed by TruckBill
                                </span>
                                <div className="text-right">
                                    {company.signature_url ? (
                                        <img
                                            src={company.signature_url}
                                            alt="Authorized signature"
                                            className="mb-1 ml-auto max-h-14 object-contain"
                                        />
                                    ) : (
                                        <div className="h-10" />
                                    )}
                                    <p className="border-t border-black px-2 pt-1 text-xs font-medium">
                                        Authorized Signatory ({company.name})
                                    </p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </PrintDocumentShell>
    );
}
