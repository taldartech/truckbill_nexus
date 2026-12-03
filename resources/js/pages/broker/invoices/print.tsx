import { Head } from '@inertiajs/react';
import { formatAmount, formatPercent } from '@/lib/display-format';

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
};

export default function BrokerInvoicePrint({
    invoice,
    company,
    sampleBanner,
}: Props) {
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
                {company.signature_url ? (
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
                ) : null}
            </div>
        </>
    );
}
