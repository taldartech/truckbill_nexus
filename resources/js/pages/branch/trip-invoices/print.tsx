import { Head } from '@inertiajs/react';
import { formatAmount } from '@/lib/display-format';

type Props = {
    invoice: {
        invoice_number: string;
        invoice_date: string | null;
        billing_customer: { name: string; gstin: string | null } | null;
        lines: Array<{ lr_number: string | null; base_freight: string }>;
        base_freight_total: string;
        gst_amount: string;
        invoice_total: string;
        particulars_mode: string;
    };
    company: {
        name: string;
        gstin: string | null;
        signature_url?: string | null;
    };
    sampleBanner?: string | null;
};

export default function TripInvoicePrint({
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
                <header className="flex justify-between">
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
                        <p>Date: {invoice.invoice_date}</p>
                    </div>
                </header>
                <p>
                    <strong>Bill To:</strong> {invoice.billing_customer?.name}
                    {invoice.billing_customer?.gstin
                        ? ` (${invoice.billing_customer.gstin})`
                        : ''}
                </p>
                <table className="w-full border-collapse border text-left">
                    <thead>
                        <tr className="border-b">
                            <th className="py-2">Particulars</th>
                            <th className="py-2 text-right">Amount (₹)</th>
                        </tr>
                    </thead>
                    <tbody>
                        {invoice.particulars_mode === 'combined_freight' ? (
                            <tr className="border-b">
                                <td className="py-2">
                                    Freight (see annexure:{' '}
                                    {invoice.lines
                                        .map((l) => l.lr_number)
                                        .join(', ')}
                                    )
                                </td>
                                <td className="py-2 text-right">
                                    {formatAmount(invoice.base_freight_total)}
                                </td>
                            </tr>
                        ) : (
                            invoice.lines.map((line, index) => (
                                <tr key={index} className="border-b">
                                    <td className="py-2">
                                        LR {line.lr_number}
                                    </td>
                                    <td className="py-2 text-right">
                                        {formatAmount(line.base_freight)}
                                    </td>
                                </tr>
                            ))
                        )}
                        <tr className="border-b">
                            <td className="py-2">GST</td>
                            <td className="py-2 text-right">
                                {formatAmount(invoice.gst_amount)}
                            </td>
                        </tr>
                        <tr>
                            <td className="py-2 font-semibold">Total</td>
                            <td className="py-2 text-right font-semibold">
                                {formatAmount(invoice.invoice_total)}
                            </td>
                        </tr>
                    </tbody>
                </table>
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
