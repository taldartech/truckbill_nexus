import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, Download, Printer } from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
    PartloadLegacyCompanyHeader,
    PartloadLegacyPrintShell,
} from '@/components/partload/partload-legacy-print-chrome';
import {
    formatAmount,
    formatAmountInWords,
    formatPercent,
} from '@/lib/display-format';
import {
    isLegacyPartloadLayout,
    type PrintTemplateProps,
} from '@/lib/print-template';

type BankDetails = {
    account_name: string | null;
    bank_name: string | null;
    account_number: string | null;
    ifsc: string | null;
};

type Props = {
    invoice: {
        id: string;
        invoice_number: string;
        invoice_date: string;
        status: string;
        payment_status: string;
        billing_customer_name: string | null;
        billing_customer_gstin: string | null;
        billing_customer_address?: string | null;
        billing_customer_city?: string | null;
        billing_customer_state?: string | null;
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
        pan?: string | null;
        signature_url: string | null;
        logo_url?: string | null;
        registered_address?: string | null;
        city?: string | null;
        state?: string | null;
        mobile?: string | null;
        bank_details?: BankDetails | null;
    };
    branch?: {
        name: string;
        address?: string | null;
        contact_number?: string | null;
    };
    urls: {
        show: string;
        index: string;
        pdf?: string;
    };
    sampleBanner?: string | null;
    printTemplate?: PrintTemplateProps;
};

function hasPositive(val: string | null | undefined): boolean {
    if (!val || val === '—') {
        return false;
    }

    const n = Number(val);

    return Number.isFinite(n) && n > 0;
}

export default function PartloadInvoicePrint({
    invoice,
    company,
    branch,
    urls,
    sampleBanner,
    printTemplate,
}: Props) {
    const legacy = isLegacyPartloadLayout(printTemplate);
    const money = (value: string | null | undefined): string =>
        value !== null && value !== undefined ? formatAmount(value) : '—';
    const branchStub = branch ?? {
        name: company.name,
        address: company.registered_address,
        contact_number: company.mobile,
    };
    const words = formatAmountInWords(invoice.invoice_total);
    const customerAddr = [
        invoice.billing_customer_address,
        invoice.billing_customer_city,
        invoice.billing_customer_state,
    ]
        .filter(Boolean)
        .join(', ');

    const linesTable = (
        <table
            className={
                legacy
                    ? 'pl-print-table pl-print-table--compact'
                    : 'w-full border-collapse text-left text-xs'
            }
        >
            <thead>
                <tr
                    className={
                        legacy
                            ? undefined
                            : 'border-y bg-slate-100 text-slate-700'
                    }
                >
                    <th className="px-2 py-2 font-semibold">Bilty No.</th>
                    <th className="px-2 py-2 font-semibold">Date</th>
                    <th className="px-2 py-2 font-semibold">Route</th>
                    <th className="px-2 py-2 font-semibold">Description</th>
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
                    <tr
                        key={line.id}
                        className={legacy ? undefined : 'border-b'}
                    >
                        <td className="px-2 py-2 font-medium">
                            {line.lr_number ?? '—'}
                        </td>
                        <td className="px-2 py-2">{line.lr_date ?? '—'}</td>
                        <td className="px-2 py-2">
                            {line.from_station_name ?? '—'} →{' '}
                            {line.to_station_name ?? '—'}
                        </td>
                        <td className="px-2 py-2">{line.description}</td>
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
    );

    const totalsAndFooter = (
        <>
            <div className="mt-3 grid gap-3 sm:grid-cols-2">
                <div className="space-y-1 text-xs">
                    {words ? (
                        <p className="font-semibold text-slate-800">
                            Amount in Words: {words}
                        </p>
                    ) : null}
                    {company.bank_details ? (
                        <p className="text-slate-700">
                            <strong>Bank:</strong>{' '}
                            {company.bank_details.bank_name ||
                                company.bank_details.account_name}{' '}
                            · A/C: {company.bank_details.account_number || '—'}{' '}
                            · IFSC: {company.bank_details.ifsc || '—'}
                        </p>
                    ) : null}
                    <div className="pt-1 text-[11px] text-slate-600">
                        <p className="font-semibold text-slate-700">
                            Terms &amp; Conditions:
                        </p>
                        <ol className="list-inside list-decimal space-y-0.5">
                            <li>
                                Goods carried at owner&apos;s risk unless
                                insured; subject to{' '}
                                {company.city || branchStub.name} jurisdiction.
                            </li>
                            <li>
                                Payment due against presentation; discrepancies
                                must be reported within 7 days.
                            </li>
                            <li>Services classified under SAC 996511 (GTA).</li>
                        </ol>
                    </div>
                </div>

                <table
                    className={
                        legacy
                            ? 'pl-print-table pl-print-table--compact'
                            : 'w-full border-collapse border text-xs'
                    }
                >
                    <tbody>
                        <tr>
                            <td className="px-2 py-1">Taxable Value</td>
                            <td className="px-2 py-1 text-right">
                                {money(invoice.taxable_total)}
                            </td>
                        </tr>
                        {hasPositive(invoice.cgst_amount) ? (
                            <tr>
                                <td className="px-2 py-1">
                                    CGST
                                    {invoice.cgst_rate
                                        ? ` (${formatPercent(invoice.cgst_rate)})`
                                        : ''}
                                </td>
                                <td className="px-2 py-1 text-right">
                                    {money(invoice.cgst_amount)}
                                </td>
                            </tr>
                        ) : null}
                        {hasPositive(invoice.sgst_amount) ? (
                            <tr>
                                <td className="px-2 py-1">
                                    SGST
                                    {invoice.sgst_rate
                                        ? ` (${formatPercent(invoice.sgst_rate)})`
                                        : ''}
                                </td>
                                <td className="px-2 py-1 text-right">
                                    {money(invoice.sgst_amount)}
                                </td>
                            </tr>
                        ) : null}
                        {hasPositive(invoice.igst_amount) ? (
                            <tr>
                                <td className="px-2 py-1">
                                    IGST
                                    {invoice.igst_rate
                                        ? ` (${formatPercent(invoice.igst_rate)})`
                                        : ''}
                                </td>
                                <td className="px-2 py-1 text-right">
                                    {money(invoice.igst_amount)}
                                </td>
                            </tr>
                        ) : null}
                        <tr>
                            <td className="px-2 py-1">Total GST</td>
                            <td className="px-2 py-1 text-right">
                                {money(invoice.gst_amount)}
                            </td>
                        </tr>
                        <tr className="bg-slate-100 font-bold">
                            <td className="px-2 py-1.5">Grand Total</td>
                            <td className="px-2 py-1.5 text-right">
                                {money(invoice.invoice_total)}
                            </td>
                        </tr>
                        <tr>
                            <td className="px-2 py-1">
                                Received {money(invoice.amount_received)} · TDS{' '}
                                {money(invoice.customer_tds_amount)}
                            </td>
                            <td className="px-2 py-1 text-right font-semibold">
                                Balance Due: {money(invoice.balance_due)}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div className="mt-4 flex flex-col gap-4 text-xs sm:flex-row sm:items-end sm:justify-between">
                <div className="text-slate-600">
                    {invoice.payments.length > 0 ? (
                        <>
                            <div className="mb-1 font-semibold text-slate-800">
                                Receipts Recorded
                            </div>
                            <ul className="space-y-0.5">
                                {invoice.payments.map((p) => (
                                    <li key={p.id}>
                                        {p.payment_date} ·{' '}
                                        {p.payment_mode.toUpperCase()} ·
                                        Received {money(p.amount_received)} (TDS{' '}
                                        {money(p.tds_amount)})
                                        {p.reference
                                            ? ` · Ref ${p.reference}`
                                            : ''}
                                    </li>
                                ))}
                            </ul>
                        </>
                    ) : (
                        <p>No customer receipts recorded yet.</p>
                    )}
                </div>

                <div className="flex items-end gap-8">
                    <div className="pt-8 text-center">
                        <div className="border-t border-slate-400 px-3 pt-1 text-slate-700">
                            Receiver&apos;s Signature &amp; Seal
                        </div>
                    </div>
                    <div className="text-right">
                        {company.signature_url ? (
                            <img
                                src={company.signature_url}
                                alt="Authorised Signatory"
                                className="mb-1 ml-auto h-12 object-contain"
                            />
                        ) : (
                            <div className="h-10" />
                        )}
                        <div className="border-t border-slate-400 px-2 pt-1 font-semibold text-slate-700">
                            For {company.name} · Auth. Signatory
                        </div>
                    </div>
                </div>
            </div>
        </>
    );

    const toolbar = (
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
            <div className="flex items-center gap-2">
                {urls.pdf ? (
                    <Button asChild variant="outline" size="sm">
                        <a href={urls.pdf} data-testid="download-document-pdf">
                            <Download className="mr-1.5 size-4" />
                            Download PDF
                        </a>
                    </Button>
                ) : null}
                <Button
                    type="button"
                    size="sm"
                    className={
                        legacy
                            ? undefined
                            : 'bg-[#2FB36F] text-white hover:bg-[#279960]'
                    }
                    onClick={() => window.print()}
                >
                    <Printer className="mr-1.5 size-4" />
                    Print Invoice
                </Button>
            </div>
        </div>
    );

    if (legacy) {
        return (
            <>
                <Head
                    title={`Print Partload Invoice ${invoice.invoice_number}`}
                />
                <div className="min-h-screen bg-slate-100 py-6 print:bg-white print:py-0">
                    {toolbar}
                    <PartloadLegacyPrintShell
                        printTemplate={printTemplate}
                        backHref={urls.show}
                        showToolbar={false}
                        className="mx-auto max-w-4xl print:max-w-none"
                    >
                        {sampleBanner ? (
                            <div className="mb-3 rounded border border-amber-400 bg-amber-50 px-2 py-1 text-center text-xs print:hidden">
                                {sampleBanner}
                            </div>
                        ) : null}

                        <PartloadLegacyCompanyHeader
                            company={company}
                            branch={branchStub}
                            documentTitle="TAX INVOICE"
                        />

                        <div className="pl-meta-grid pl-meta-grid--4 mb-3">
                            <div className="pl-meta-box">
                                <p className="pl-lbl">Invoice No.</p>
                                <p>{invoice.invoice_number}</p>
                                <p className="pl-lbl mt-1">Date</p>
                                <p>{invoice.invoice_date}</p>
                                <p className="pl-lbl mt-1">Status</p>
                                <p>
                                    {invoice.status} · {invoice.payment_status}
                                </p>
                            </div>
                            <div className="pl-meta-box">
                                <p className="pl-lbl">Bill To</p>
                                <p className="font-semibold">
                                    {invoice.billing_customer_name ?? '—'}
                                </p>
                                {customerAddr ? (
                                    <p className="text-xs">{customerAddr}</p>
                                ) : null}
                                {invoice.billing_customer_gstin ? (
                                    <p>
                                        GSTIN: {invoice.billing_customer_gstin}
                                    </p>
                                ) : null}
                                {company.gstin ? (
                                    <p className="mt-1">
                                        Supplier GSTIN: {company.gstin}
                                    </p>
                                ) : null}
                            </div>
                        </div>

                        {linesTable}
                        {totalsAndFooter}

                        <div className="mt-3 flex items-center justify-between">
                            <span className="pl-copy-label pl-copy-label--badge">
                                Office Copy
                            </span>
                            <span className="text-[10px] text-slate-500">
                                Digitally Managed by TruckBill
                            </span>
                        </div>
                    </PartloadLegacyPrintShell>
                </div>
            </>
        );
    }

    return (
        <>
            <Head title={`Print Partload Invoice ${invoice.invoice_number}`} />
            <div className="min-h-screen bg-slate-100 py-6 print:bg-white print:py-0">
                {toolbar}

                <div className="mx-auto max-w-4xl border border-slate-300 bg-white p-8 shadow-sm print:border-0 print:shadow-none">
                    {sampleBanner ? (
                        <div className="mb-4 rounded border border-amber-300 bg-amber-50 px-3 py-1.5 text-center text-xs font-medium text-amber-900">
                            {sampleBanner}
                        </div>
                    ) : null}

                    <PartloadLegacyCompanyHeader
                        company={company}
                        branch={branchStub}
                        documentTitle="Partload Customer Invoice"
                    />

                    <div className="mt-4 grid gap-4 rounded border bg-slate-50 p-3 text-sm sm:grid-cols-2">
                        <div>
                            <div className="text-xs font-medium text-slate-500 uppercase">
                                Billed To
                            </div>
                            <div className="font-semibold text-slate-900">
                                {invoice.billing_customer_name ?? '—'}
                            </div>
                            {customerAddr ? (
                                <div className="text-xs text-slate-600">
                                    {customerAddr}
                                </div>
                            ) : null}
                            {invoice.billing_customer_gstin ? (
                                <div className="text-xs text-slate-600">
                                    GSTIN: {invoice.billing_customer_gstin}
                                </div>
                            ) : null}
                        </div>
                        <div className="text-xs sm:text-right">
                            <div className="font-semibold">
                                Invoice #{invoice.invoice_number}
                            </div>
                            <div>Date: {invoice.invoice_date}</div>
                            <div>
                                Status: {invoice.status} · Payment:{' '}
                                {invoice.payment_status}
                            </div>
                        </div>
                    </div>

                    <div className="mt-5 overflow-x-auto">{linesTable}</div>
                    {totalsAndFooter}
                </div>
            </div>
        </>
    );
}
