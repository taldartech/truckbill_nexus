import { Head } from '@inertiajs/react';
import { formatAmount, formatPercent } from '@/lib/display-format';

type PrintTemplateProp = {
    template_key?: string;
    layout_variant?: string | null;
    template_name?: string;
};

type Props = {
    invoice: {
        invoice_number: string;
        manual_invoice_number?: string | null;
        invoice_date: string | null;
        effective_due_date?: string | null;
        billing_customer_name: string | null;
        taxable_total: string | null;
        gst_amount: string | null;
        cgst_amount?: string | null;
        sgst_amount?: string | null;
        igst_amount?: string | null;
        cgst_rate?: string | number | null;
        sgst_rate?: string | number | null;
        igst_rate?: string | number | null;
        invoice_total: string | null;
        amount_received: string | null;
        customer_tds_amount: string | null;
        balance_due: string | null;
        payment_status: string;
        lines: Array<{
            lr_number: string;
            memo_number: string | null;
            pod_number: string | null;
            freight_amount: string | null;
            charges_amount: string | null;
            shortage_damage_amount: string | null;
            line_total: string | null;
        }>;
        payments: Array<{
            payment_date: string | null;
            amount_received: string | null;
            tds_amount: string | null;
            deduction_amount: string | null;
        }>;
    };
    company: {
        name: string;
        gstin: string | null;
        signature_url?: string | null;
    };
    sampleBanner?: string | null;
    printTemplate?: PrintTemplateProp | null;
};

function TaxRows({ invoice }: { invoice: Props['invoice'] }) {
    return (
        <>
            <tr className="border-b">
                <td className="py-2">Taxable</td>
                <td className="py-2 text-right">
                    {formatAmount(invoice.taxable_total)}
                </td>
            </tr>
            {invoice.cgst_amount &&
            invoice.cgst_amount !== '0.00' &&
            invoice.cgst_amount !== '—' ? (
                <tr className="border-b">
                    <td className="py-2">
                        CGST
                        {invoice.cgst_rate
                            ? ` (${formatPercent(invoice.cgst_rate)})`
                            : ''}
                    </td>
                    <td className="py-2 text-right">
                        {formatAmount(invoice.cgst_amount)}
                    </td>
                </tr>
            ) : null}
            {invoice.sgst_amount &&
            invoice.sgst_amount !== '0.00' &&
            invoice.sgst_amount !== '—' ? (
                <tr className="border-b">
                    <td className="py-2">
                        SGST
                        {invoice.sgst_rate
                            ? ` (${formatPercent(invoice.sgst_rate)})`
                            : ''}
                    </td>
                    <td className="py-2 text-right">
                        {formatAmount(invoice.sgst_amount)}
                    </td>
                </tr>
            ) : null}
            {invoice.igst_amount &&
            invoice.igst_amount !== '0.00' &&
            invoice.igst_amount !== '—' ? (
                <tr className="border-b">
                    <td className="py-2">
                        IGST
                        {invoice.igst_rate
                            ? ` (${formatPercent(invoice.igst_rate)})`
                            : ''}
                    </td>
                    <td className="py-2 text-right">
                        {formatAmount(invoice.igst_amount)}
                    </td>
                </tr>
            ) : null}
            <tr className="border-b">
                <td className="py-2">Total GST</td>
                <td className="py-2 text-right">
                    {formatAmount(invoice.gst_amount)}
                </td>
            </tr>
            <tr className="border-b">
                <td className="py-2 font-semibold">Total</td>
                <td className="py-2 text-right font-semibold">
                    {formatAmount(invoice.invoice_total)}
                </td>
            </tr>
            <tr className="border-b">
                <td className="py-2">Received / TDS</td>
                <td className="py-2 text-right">
                    {formatAmount(invoice.amount_received)} /{' '}
                    {formatAmount(invoice.customer_tds_amount)}
                </td>
            </tr>
            <tr>
                <td className="py-2 font-semibold">Balance due</td>
                <td className="py-2 text-right font-semibold">
                    {formatAmount(invoice.balance_due)}
                </td>
            </tr>
        </>
    );
}

function SignatureBlock({ company }: { company: Props['company'] }) {
    if (!company.signature_url) {
        return null;
    }

    return (
        <footer className="flex justify-end pt-6">
            <div className="text-right">
                <img
                    src={company.signature_url}
                    alt="Authorized signature"
                    className="ml-auto max-h-16 object-contain"
                />
                <p className="mt-1 border-t border-black pt-1 text-xs font-medium">
                    Authorized Signatory ({company.name})
                </p>
            </div>
        </footer>
    );
}

export default function BrokerInvoicePrint({
    invoice,
    company,
    sampleBanner,
    printTemplate,
}: Props) {
    const variant = printTemplate?.layout_variant ?? null;
    const isModern = variant === 'legacy_modern';
    const isCompact = variant === 'legacy_compact';

    if (isModern) {
        return (
            <>
                <Head title={`Print ${invoice.invoice_number}`} />
                <div className="mx-auto max-w-3xl bg-white p-4 text-[9pt] text-slate-900 print:max-w-none print:p-0">
                    {sampleBanner ? (
                        <p className="mb-2 border border-amber-600 bg-amber-50 px-3 py-2 font-medium">
                            {sampleBanner}
                        </p>
                    ) : null}
                    <div className="overflow-hidden rounded-lg border border-gray-300">
                        <div className="border-b-2 border-[#23965C] bg-[#2FB36F] px-3.5 py-2.5 text-white">
                            <p className="text-[23px] leading-none font-extrabold tracking-wide">
                                TAX INVOICE
                            </p>
                            <p className="mt-1 text-lg font-bold">
                                {company.name}
                            </p>
                            <p className="text-[10px] opacity-95">
                                GSTIN: {company.gstin ?? '—'}
                            </p>
                        </div>
                        <div className="space-y-3 p-3">
                            <span className="inline-block rounded border border-[#cceedd] bg-[#E9F7F0] px-2 py-1 text-[10px] font-bold tracking-wide text-[#23965C] uppercase">
                                Bill To
                            </span>
                            <p className="font-medium">
                                {invoice.billing_customer_name ?? '—'}
                            </p>
                            <div className="grid grid-cols-2 gap-2 text-[8.5pt]">
                                <p>
                                    Invoice:{' '}
                                    <strong>{invoice.invoice_number}</strong>
                                </p>
                                <p className="text-right">
                                    Date: {invoice.invoice_date ?? '—'}
                                </p>
                                {invoice.manual_invoice_number ? (
                                    <p>Ref: {invoice.manual_invoice_number}</p>
                                ) : null}
                                {invoice.effective_due_date ? (
                                    <p className="text-right">
                                        Due: {invoice.effective_due_date}
                                    </p>
                                ) : null}
                            </div>
                            <table className="w-full table-fixed border-collapse text-left text-[8.3pt]">
                                <thead>
                                    <tr className="bg-[#E9F7F0]">
                                        <th className="border border-gray-300 px-1 py-1">
                                            Particulars
                                        </th>
                                        <th className="w-28 border border-gray-300 px-1 py-1 text-right">
                                            Amount (₹)
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {invoice.lines.map((line) => (
                                        <tr key={line.lr_number}>
                                            <td className="border border-gray-300 px-1 py-1">
                                                LR {line.lr_number}
                                                {line.memo_number
                                                    ? ` · Memo ${line.memo_number}`
                                                    : ''}
                                            </td>
                                            <td className="border border-gray-300 px-1 py-1 text-right">
                                                {formatAmount(line.line_total)}
                                            </td>
                                        </tr>
                                    ))}
                                    <TaxRows invoice={invoice} />
                                </tbody>
                            </table>
                            <SignatureBlock company={company} />
                        </div>
                    </div>
                </div>
            </>
        );
    }

    if (isCompact) {
        return (
            <>
                <Head title={`Print ${invoice.invoice_number}`} />
                <div className="mx-auto max-w-3xl bg-white p-3 text-[8.6pt] text-gray-900 print:max-w-none print:p-0">
                    {sampleBanner ? (
                        <p className="mb-2 border border-amber-600 bg-amber-50 px-2 py-1 font-medium">
                            {sampleBanner}
                        </p>
                    ) : null}
                    <div className="rounded-md border-[1.5px] border-[#2FB36F] bg-white p-1.5 shadow-[inset_0_0_0_1px_#d1fae5]">
                        <div className="mb-1.5 rounded bg-gradient-to-r from-[#2FB36F] to-[#2D8CFF] px-2 py-1.5 text-white">
                            <p className="text-[9.2px] font-semibold tracking-wide">
                                TAX INVOICE (COMPACT)
                            </p>
                            <p className="text-[11px] font-bold">
                                {company.name}
                            </p>
                            <p className="text-[7.5px] text-[#eaf8ff]">
                                GSTIN: {company.gstin ?? '—'} ·{' '}
                                {invoice.invoice_number} ·{' '}
                                {invoice.invoice_date ?? '—'}
                            </p>
                        </div>
                        <p className="mb-1 text-[8pt]">
                            <strong>Bill To:</strong>{' '}
                            {invoice.billing_customer_name ?? '—'}
                        </p>
                        <table className="mb-1.5 w-full table-fixed border-collapse text-left text-[8pt]">
                            <thead>
                                <tr>
                                    <th className="border border-gray-300 px-1 py-0.5">
                                        LR / Memo
                                    </th>
                                    <th className="w-24 border border-gray-300 px-1 py-0.5 text-right">
                                        ₹
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {invoice.lines.map((line) => (
                                    <tr key={line.lr_number}>
                                        <td className="border border-gray-300 px-1 py-0.5">
                                            {line.lr_number}
                                            {line.memo_number
                                                ? ` / ${line.memo_number}`
                                                : ''}
                                        </td>
                                        <td className="border border-gray-300 px-1 py-0.5 text-right">
                                            {formatAmount(line.line_total)}
                                        </td>
                                    </tr>
                                ))}
                                <TaxRows invoice={invoice} />
                            </tbody>
                        </table>
                        <SignatureBlock company={company} />
                    </div>
                </div>
            </>
        );
    }

    return (
        <>
            <Head title={`Print ${invoice.invoice_number}`} />
            <div className="mx-auto max-w-3xl space-y-4 p-8 text-sm text-black print:p-0">
                {sampleBanner ? (
                    <p className="border border-amber-600 bg-amber-50 px-3 py-2 font-medium">
                        {sampleBanner}
                    </p>
                ) : null}
                <header className="flex justify-between gap-4">
                    <div>
                        <h1 className="text-xl font-semibold">
                            {company.name}
                        </h1>
                        <p>GSTIN: {company.gstin ?? '—'}</p>
                    </div>
                    <div className="text-right">
                        <p className="text-lg font-semibold">
                            Invoice {invoice.invoice_number}
                        </p>
                        {invoice.manual_invoice_number ? (
                            <p>Ref: {invoice.manual_invoice_number}</p>
                        ) : null}
                        <p>Date: {invoice.invoice_date ?? '—'}</p>
                        {invoice.effective_due_date ? (
                            <p>Due: {invoice.effective_due_date}</p>
                        ) : null}
                        <p>Payment: {invoice.payment_status}</p>
                    </div>
                </header>
                <p>
                    <strong>Bill To:</strong>{' '}
                    {invoice.billing_customer_name ?? '—'}
                </p>
                <table className="w-full border-collapse border text-left">
                    <thead>
                        <tr className="border-b">
                            <th className="py-2">Particulars</th>
                            <th className="py-2 text-right">Amount (₹)</th>
                        </tr>
                    </thead>
                    <tbody>
                        {invoice.lines.map((line) => (
                            <tr key={line.lr_number} className="border-b">
                                <td className="py-2">
                                    LR {line.lr_number}
                                    {line.memo_number
                                        ? ` · Memo ${line.memo_number}`
                                        : ''}
                                    {line.pod_number
                                        ? ` · POD ${line.pod_number}`
                                        : ''}
                                </td>
                                <td className="py-2 text-right">
                                    {formatAmount(line.line_total)}
                                </td>
                            </tr>
                        ))}
                        <TaxRows invoice={invoice} />
                    </tbody>
                </table>
                {invoice.payments.length > 0 ? (
                    <section>
                        <h2 className="mb-2 font-semibold">Settlements</h2>
                        <ul className="space-y-1">
                            {invoice.payments.map((payment, index) => (
                                <li key={`${payment.payment_date}-${index}`}>
                                    {payment.payment_date ?? '—'} · received{' '}
                                    {formatAmount(payment.amount_received)}
                                    {payment.tds_amount
                                        ? ` · TDS ${payment.tds_amount}`
                                        : ''}
                                    {payment.deduction_amount
                                        ? ` · deduction ${payment.deduction_amount}`
                                        : ''}
                                </li>
                            ))}
                        </ul>
                    </section>
                ) : null}
                <SignatureBlock company={company} />
            </div>
        </>
    );
}
