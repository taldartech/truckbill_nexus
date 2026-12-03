import { Head, Link } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { formatAmount } from '@/lib/display-format';

type Props = {
    invoice: {
        id: string;
        invoice_number: string;
        invoice_date: string | null;
        billing_customer_name: string | null;
        invoice_total: string | null;
        balance_due: string | null;
        payment_status: string;
        source_label: string;
    };
    payment: {
        id: string;
        receipt_number: string;
        payment_date: string | null;
        payment_mode: string;
        amount_received: string | null;
        tds_amount: string | null;
        deduction_amount: string | null;
        deduction_reason: string | null;
        settled_amount: string | null;
        reference_number: string | null;
        remark: string | null;
    };
    company: {
        name: string;
        gstin: string | null;
        branch_name: string;
        signature_url: string | null;
    };
    urls: {
        invoice: string;
        payments: string;
    };
};

export default function PaymentReceiptPrint({
    invoice,
    payment,
    company,
    urls,
}: Props) {
    return (
        <>
            <Head title={`Payment Receipt ${payment.receipt_number}`} />
            <div className="mx-auto max-w-2xl space-y-6 p-6 text-sm print:p-0">
                <div className="flex items-center justify-between gap-3 print:hidden">
                    <div className="flex items-center gap-2">
                        <Button asChild variant="secondary" size="sm">
                            <Link href={urls.invoice}>Back to Invoice</Link>
                        </Button>
                        <Button asChild variant="outline" size="sm">
                            <Link href={urls.payments}>Customer Receipts</Link>
                        </Button>
                    </div>
                    <Button
                        type="button"
                        size="sm"
                        onClick={() => window.print()}
                    >
                        Print Receipt
                    </Button>
                </div>

                <div className="rounded-xl border border-border bg-white p-6 shadow-xs print:border-0 print:shadow-none">
                    <div className="flex items-start justify-between border-b border-border pb-4">
                        <div>
                            <h1 className="text-lg font-bold text-slate-900">
                                {company.name}
                            </h1>
                            <p className="text-xs text-muted-foreground">
                                {company.branch_name}
                                {company.gstin
                                    ? ` · GSTIN: ${company.gstin}`
                                    : ''}
                            </p>
                        </div>
                        <div className="text-right">
                            <p className="text-xs font-semibold tracking-wider text-muted-foreground uppercase">
                                Customer Payment Receipt
                            </p>
                            <p className="text-base font-bold text-slate-900">
                                Receipt #{payment.receipt_number}
                            </p>
                            <p className="text-xs text-muted-foreground">
                                Date: {payment.payment_date ?? '—'}
                            </p>
                        </div>
                    </div>

                    <div className="mt-4 grid gap-3 sm:grid-cols-2">
                        <div>
                            <p className="text-xs text-muted-foreground uppercase">
                                Received From
                            </p>
                            <p className="font-semibold text-slate-900">
                                {invoice.billing_customer_name ?? '—'}
                            </p>
                        </div>
                        <div>
                            <p className="text-xs text-muted-foreground uppercase">
                                Against Invoice
                            </p>
                            <p className="font-semibold text-slate-900">
                                {invoice.invoice_number} ({invoice.source_label}
                                )
                            </p>
                            <p className="text-xs text-muted-foreground">
                                Invoice Date: {invoice.invoice_date ?? '—'}
                            </p>
                        </div>
                    </div>

                    <div className="mt-5 overflow-hidden rounded-lg border border-border">
                        <table className="w-full text-left text-sm">
                            <thead className="bg-muted/40 text-xs text-muted-foreground uppercase">
                                <tr>
                                    <th className="px-3 py-2">Description</th>
                                    <th className="px-3 py-2 text-right">
                                        Amount
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr className="border-t border-border">
                                    <td className="px-3 py-2">
                                        Amount Received ({payment.payment_mode})
                                    </td>
                                    <td className="px-3 py-2 text-right font-medium tabular-nums">
                                        {formatAmount(payment.amount_received)}
                                    </td>
                                </tr>
                                <tr className="border-t border-border">
                                    <td className="px-3 py-2">
                                        Customer TDS Deducted
                                    </td>
                                    <td className="px-3 py-2 text-right tabular-nums">
                                        {formatAmount(payment.tds_amount)}
                                    </td>
                                </tr>
                                <tr className="border-t border-border">
                                    <td className="px-3 py-2">
                                        Other Deduction
                                        {payment.deduction_reason
                                            ? ` (${payment.deduction_reason})`
                                            : ''}
                                    </td>
                                    <td className="px-3 py-2 text-right tabular-nums">
                                        {formatAmount(payment.deduction_amount)}
                                    </td>
                                </tr>
                                <tr className="border-t border-border bg-muted/30 font-semibold">
                                    <td className="px-3 py-2">
                                        Total Settled Against Invoice
                                    </td>
                                    <td className="px-3 py-2 text-right tabular-nums">
                                        {formatAmount(payment.settled_amount)}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div className="mt-4 grid gap-2 rounded-lg bg-muted/30 p-3 text-xs sm:grid-cols-3">
                        <div>
                            <span className="text-muted-foreground">
                                Invoice Total:
                            </span>{' '}
                            <strong>
                                {formatAmount(invoice.invoice_total)}
                            </strong>
                        </div>
                        <div>
                            <span className="text-muted-foreground">
                                Remaining Balance:
                            </span>{' '}
                            <strong>{formatAmount(invoice.balance_due)}</strong>
                        </div>
                        <div>
                            <span className="text-muted-foreground">
                                Reference:
                            </span>{' '}
                            <strong>{payment.reference_number ?? '—'}</strong>
                        </div>
                    </div>

                    {payment.remark ? (
                        <p className="mt-3 text-xs text-muted-foreground">
                            Remark: {payment.remark}
                        </p>
                    ) : null}

                    {company.signature_url ? (
                        <div className="mt-6 flex justify-end">
                            <div className="text-center">
                                <img
                                    src={company.signature_url}
                                    alt="Authorized Signatory"
                                    className="mx-auto h-12 object-contain"
                                />
                                <p className="mt-1 text-xs text-muted-foreground">
                                    Authorized Signatory
                                </p>
                            </div>
                        </div>
                    ) : null}
                </div>
            </div>
        </>
    );
}
