import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, Printer } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { formatAmount } from '@/lib/display-format';

type Props = {
    invoice: {
        id: string;
        invoice_number: string;
        invoice_date: string;
        status: string;
        payment_status: string;
        billing_customer_name: string | null;
        billing_customer_gstin: string | null;
        taxable_total: string | null;
        gst_amount: string | null;
        invoice_total: string | null;
        amount_received: string | null;
        customer_tds_amount: string | null;
        balance_due: string | null;
        gst_rate_snapshot?: Record<string, unknown> | null;
        lines: Array<{
            id: string;
            description: string;
            lr_number: string | null;
            lr_date: string | null;
            from_station_name: string | null;
            to_station_name: string | null;
            freight_amount: string | null;
            charges_amount: string | null;
            line_total: string | null;
        }>;
        payments: Array<{
            id: string;
            payment_date: string;
            amount_received: string | null;
            tds_amount: string | null;
            deduction_amount: string | null;
            payment_mode: string;
            reference: string | null;
        }>;
    };
    company: {
        name: string;
        gstin: string | null;
        signature_url: string | null;
    };
    urls: {
        show: string;
        index: string;
    };
    sampleBanner?: string | null;
};

export default function PartloadInvoicePrint({
    invoice,
    company,
    urls,
    sampleBanner,
}: Props) {
    const money = (value: string | null): string =>
        value !== null ? formatAmount(value) : '—';

    return (
        <>
            <Head title={`Print Partload Invoice ${invoice.invoice_number}`} />
            <div className="min-h-screen bg-slate-100 py-6 print:bg-white print:py-0">
                <div className="mx-auto mb-4 flex max-w-4xl items-center justify-between px-4 print:hidden">
                    <div className="flex items-center gap-2">
                        <Button asChild variant="outline" size="sm">
                            <Link href={urls.show}>
                                <ArrowLeft className="mr-1.5 size-4" />
                                Back to Invoice
                            </Link>
                        </Button>
                        <Button asChild variant="ghost" size="sm">
                            <Link href={urls.index}>All Partload Invoices</Link>
                        </Button>
                    </div>
                    <Button
                        type="button"
                        size="sm"
                        className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                        onClick={() => window.print()}
                    >
                        <Printer className="mr-1.5 size-4" />
                        Print Invoice
                    </Button>
                </div>

                <div className="mx-auto max-w-4xl border border-slate-300 bg-white p-8 shadow-sm print:border-0 print:shadow-none">
                    {sampleBanner ? (
                        <div className="mb-4 rounded border border-amber-300 bg-amber-50 px-3 py-1.5 text-center text-xs font-medium text-amber-900">
                            {sampleBanner}
                        </div>
                    ) : null}

                    <div className="flex items-start justify-between border-b pb-4">
                        <div>
                            <h1 className="text-xl font-bold text-slate-900">
                                {company.name}
                            </h1>
                            {company.gstin ? (
                                <p className="mt-0.5 text-xs text-slate-600">
                                    GSTIN: {company.gstin}
                                </p>
                            ) : null}
                            <p className="mt-1 text-xs font-semibold tracking-wider text-slate-500 uppercase">
                                Partload Customer Invoice
                            </p>
                        </div>
                        <div className="text-right text-sm">
                            <div className="font-semibold text-slate-900">
                                Invoice #{invoice.invoice_number}
                            </div>
                            <div className="text-xs text-slate-600">
                                Date: {invoice.invoice_date}
                            </div>
                            <div className="mt-1 text-xs uppercase">
                                Status: {invoice.status} · Payment:{' '}
                                {invoice.payment_status}
                            </div>
                        </div>
                    </div>

                    <div className="mt-4 grid gap-4 rounded border bg-slate-50 p-3 text-sm sm:grid-cols-2">
                        <div>
                            <div className="text-xs font-medium text-slate-500 uppercase">
                                Billed To
                            </div>
                            <div className="font-semibold text-slate-900">
                                {invoice.billing_customer_name ?? '—'}
                            </div>
                            {invoice.billing_customer_gstin ? (
                                <div className="text-xs text-slate-600">
                                    GSTIN: {invoice.billing_customer_gstin}
                                </div>
                            ) : null}
                        </div>
                        <div className="grid grid-cols-2 gap-2 text-xs sm:text-right">
                            <div>
                                <div className="text-slate-500">Taxable</div>
                                <div className="font-semibold">
                                    {money(invoice.taxable_total)}
                                </div>
                            </div>
                            <div>
                                <div className="text-slate-500">GST</div>
                                <div className="font-semibold">
                                    {money(invoice.gst_amount)}
                                </div>
                            </div>
                            <div>
                                <div className="text-slate-500">Total</div>
                                <div className="text-sm font-bold text-slate-900">
                                    {money(invoice.invoice_total)}
                                </div>
                            </div>
                            <div>
                                <div className="text-slate-500">
                                    Balance Due
                                </div>
                                <div className="text-sm font-bold text-slate-900">
                                    {money(invoice.balance_due)}
                                </div>
                            </div>
                        </div>
                    </div>

                    <div className="mt-5 overflow-x-auto">
                        <table className="w-full border-collapse text-left text-xs">
                            <thead>
                                <tr className="border-y bg-slate-100 text-slate-700">
                                    <th className="px-2 py-2 font-semibold">
                                        Bilty No.
                                    </th>
                                    <th className="px-2 py-2 font-semibold">
                                        Date
                                    </th>
                                    <th className="px-2 py-2 font-semibold">
                                        Route
                                    </th>
                                    <th className="px-2 py-2 font-semibold">
                                        Description
                                    </th>
                                    <th className="px-2 py-2 text-right font-semibold">
                                        Freight
                                    </th>
                                    <th className="px-2 py-2 text-right font-semibold">
                                        Charges
                                    </th>
                                    <th className="px-2 py-2 text-right font-semibold">
                                        Line Total
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {invoice.lines.map((line) => (
                                    <tr key={line.id} className="border-b">
                                        <td className="px-2 py-2 font-medium">
                                            {line.lr_number ?? '—'}
                                        </td>
                                        <td className="px-2 py-2">
                                            {line.lr_date ?? '—'}
                                        </td>
                                        <td className="px-2 py-2">
                                            {line.from_station_name ?? '—'} →{' '}
                                            {line.to_station_name ?? '—'}
                                        </td>
                                        <td className="px-2 py-2">
                                            {line.description}
                                        </td>
                                        <td className="px-2 py-2 text-right">
                                            {money(line.freight_amount)}
                                        </td>
                                        <td className="px-2 py-2 text-right">
                                            {money(line.charges_amount)}
                                        </td>
                                        <td className="px-2 py-2 text-right font-medium">
                                            {money(line.line_total)}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>

                    <div className="mt-5 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                        <div className="text-xs text-slate-600">
                            {invoice.payments.length > 0 ? (
                                <div>
                                    <div className="mb-1 font-semibold text-slate-800">
                                        Receipts Recorded
                                    </div>
                                    <ul className="space-y-0.5">
                                        {invoice.payments.map((p) => (
                                            <li key={p.id}>
                                                {p.payment_date} ·{' '}
                                                {p.payment_mode.toUpperCase()} ·
                                                Received{' '}
                                                {money(p.amount_received)} (TDS{' '}
                                                {money(p.tds_amount)})
                                                {p.reference
                                                    ? ` · Ref ${p.reference}`
                                                    : ''}
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            ) : (
                                <p>No customer receipts recorded yet.</p>
                            )}
                        </div>

                        <div className="text-right text-xs">
                            {company.signature_url ? (
                                <img
                                    src={company.signature_url}
                                    alt="Authorised Signatory"
                                    className="mb-1 ml-auto h-12 object-contain"
                                />
                            ) : (
                                <div className="h-10" />
                            )}
                            <div className="border-t border-slate-300 pt-1 font-semibold text-slate-700">
                                For {company.name}
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </>
    );
}
