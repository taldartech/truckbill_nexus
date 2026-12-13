import { Head } from '@inertiajs/react';
import { PrintDocumentShell } from '@/components/print/print-document-shell';
import { PrintOuterFrame } from '@/components/print/print-outer-frame';
import { PrintToolbar } from '@/components/print/print-toolbar';
import { formatAmount, formatAmountInWords } from '@/lib/display-format';
import type { PrintTemplateProps } from '@/lib/print-template';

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
        registered_address?: string | null;
        mobile?: string | null;
        branch_name: string;
        logo_url?: string | null;
        signature_url: string | null;
    };
    urls: {
        invoice: string;
        payments: string;
        pdf?: string;
    };
    printTemplate?: PrintTemplateProps | null;
};

export default function PaymentReceiptPrint({
    invoice,
    payment,
    company,
    urls,
    printTemplate,
}: Props) {
    const isCompact = printTemplate?.layout_variant === 'compact';
    const words = formatAmountInWords(
        payment.settled_amount ?? payment.amount_received,
    );

    return (
        <PrintDocumentShell printTemplate={printTemplate}>
            <Head title={`Payment Receipt ${payment.receipt_number}`} />
            <div className="min-h-screen bg-slate-100 py-4 print:bg-white print:py-0">
                <PrintToolbar
                    backHref={urls.invoice}
                    backLabel="Back to Invoice"
                    secondaryHref={urls.payments}
                    secondaryLabel="Customer Receipts"
                    printLabel="Print Receipt"
                    templateName={printTemplate?.template_name}
                    pdfDownloadUrl={urls?.pdf}
                />

                <PrintOuterFrame className="mx-auto max-w-2xl print:max-w-none">
                    <div
                        className={`rounded-xl border border-border bg-white shadow-xs print:rounded-none print:border-black print:shadow-none ${
                            isCompact
                                ? 'space-y-3 p-4 text-xs'
                                : 'space-y-5 p-6 text-sm'
                        }`}
                        data-testid="payment-receipt-print"
                    >
                        <div className="flex items-start justify-between border-b border-border pb-3">
                            <div className="flex items-start gap-2.5">
                                {company.logo_url ? (
                                    <img
                                        src={company.logo_url}
                                        alt={`${company.name} logo`}
                                        className="max-h-11 max-w-16 object-contain"
                                    />
                                ) : null}
                                <div>
                                    <h1 className="text-lg font-bold text-slate-900">
                                        {company.name}
                                    </h1>
                                    <p className="text-xs text-muted-foreground">
                                        {company.branch_name}
                                        {company.gstin
                                            ? ` · GSTIN: ${company.gstin}`
                                            : ''}
                                        {company.mobile
                                            ? ` · Mob: ${company.mobile}`
                                            : ''}
                                    </p>
                                    {company.registered_address ? (
                                        <p className="text-xs text-muted-foreground">
                                            {company.registered_address}
                                        </p>
                                    ) : null}
                                </div>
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

                        <div className="grid gap-3 sm:grid-cols-2">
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
                                    {invoice.invoice_number} (
                                    {invoice.source_label})
                                </p>
                                <p className="text-xs text-muted-foreground">
                                    Invoice Date: {invoice.invoice_date ?? '—'}
                                </p>
                            </div>
                        </div>

                        <div className="overflow-hidden rounded-lg border border-border">
                            <table className="w-full text-left text-sm">
                                <thead className="bg-muted/40 text-xs text-muted-foreground uppercase">
                                    <tr>
                                        <th className="px-3 py-2">
                                            Description
                                        </th>
                                        <th className="px-3 py-2 text-right">
                                            Amount
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr className="border-t border-border">
                                        <td className="px-3 py-2">
                                            {payment.payment_mode &&
                                            payment.payment_mode !== '—'
                                                ? `Amount Received (${payment.payment_mode})`
                                                : 'Amount Received'}
                                        </td>
                                        <td className="px-3 py-2 text-right font-medium tabular-nums">
                                            {formatAmount(
                                                payment.amount_received,
                                            )}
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
                                            {formatAmount(
                                                payment.deduction_amount,
                                            )}
                                        </td>
                                    </tr>
                                    <tr className="border-t border-border bg-muted/30 font-semibold">
                                        <td className="px-3 py-2">
                                            Total Settled Against Invoice
                                        </td>
                                        <td className="px-3 py-2 text-right tabular-nums">
                                            {formatAmount(
                                                payment.settled_amount,
                                            )}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        {words ? (
                            <p className="text-xs">
                                <strong>Settled Amount in Words:</strong>{' '}
                                {words}
                            </p>
                        ) : null}

                        <div className="grid gap-2 rounded-lg bg-muted/30 p-3 text-xs sm:grid-cols-3">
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
                                <strong>
                                    {formatAmount(invoice.balance_due)}
                                </strong>
                            </div>
                            <div>
                                <span className="text-muted-foreground">
                                    Reference:
                                </span>{' '}
                                <strong>
                                    {payment.reference_number ?? '—'}
                                </strong>
                            </div>
                        </div>

                        {payment.remark ? (
                            <p className="text-xs text-muted-foreground">
                                Remark: {payment.remark}
                            </p>
                        ) : null}

                        <div className="flex items-end justify-end pt-4 text-xs">
                            <div className="text-right">
                                {company.signature_url ? (
                                    <img
                                        src={company.signature_url}
                                        alt="Authorized Signatory"
                                        className="mb-1 ml-auto h-11 object-contain"
                                    />
                                ) : (
                                    <div className="h-8" />
                                )}
                                <p className="border-t border-slate-400 pt-1 font-medium">
                                    For {company.name} · Authorized Signatory
                                </p>
                            </div>
                        </div>
                    </div>
                </PrintOuterFrame>
            </div>
        </PrintDocumentShell>
    );
}
