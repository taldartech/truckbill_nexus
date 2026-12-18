import { Head } from '@inertiajs/react';
import { PrintDocumentShell } from '@/components/print/print-document-shell';
import { PrintOuterFrame } from '@/components/print/print-outer-frame';
import { PrintToolbar } from '@/components/print/print-toolbar';
import {
    formatAmount,
    formatAmountInWords,
    formatKgAsMt,
    formatPercent,
    formatQuantity,
} from '@/lib/display-format';
import type { PrintTemplateProps } from '@/lib/print-template';

type BankDetails = {
    account_name: string | null;
    bank_name: string | null;
    account_number: string | null;
    ifsc: string | null;
};

type BillingCustomer = {
    name: string | null;
    gstin: string | null;
    pan: string | null;
    address: string | null;
    city: string | null;
    state: string | null;
    contact_number: string | null;
};

type Props = {
    invoice: {
        invoice_number: string;
        manual_invoice_number?: string | null;
        invoice_date: string | null;
        effective_due_date?: string | null;
        billing_customer_name: string | null;
        billing_customer?: BillingCustomer | null;
        taxable_total: string | null;
        gst_amount: string | null;
        cgst_amount?: string | null;
        sgst_amount?: string | null;
        igst_amount?: string | null;
        cgst_rate?: string | number | null;
        sgst_rate?: string | number | null;
        igst_rate?: string | number | null;
        supply_type?: string | null;
        tax_liability?: string | null;
        invoice_total: string | null;
        additional_charges_total?: string | null;
        invoice_deductions_total?: string | null;
        amount_received: string | null;
        customer_tds_amount: string | null;
        balance_due: string | null;
        payment_status: string;
        remark?: string | null;
        tax_footing?: {
            reconciles: boolean;
            grand_total: string | null;
            rows: Array<{
                key: string;
                kind: string;
                label: string;
                amount: string | null;
                rate?: string | null;
            }>;
        };
        lines: Array<{
            lr_number: string;
            lr_date?: string | null;
            vehicle_registration?: string | null;
            destination?: string | null;
            client_invoice_number?: string | null;
            lc_number?: string | null;
            lc_date?: string | null;
            packages?: number | null;
            weight_kg?: string | null;
            rate?: string | null;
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
        pan?: string | null;
        registered_address?: string | null;
        city?: string | null;
        state?: string | null;
        pin?: string | null;
        mobile?: string | null;
        email?: string | null;
        logo_url?: string | null;
        signature_url?: string | null;
        bank_details?: BankDetails | null;
    };
    branch?: {
        name: string;
        address?: string | null;
        contact_number?: string | null;
        gstin?: string | null;
    };
    urls?: {
        show?: string;
        index?: string;
        pdf?: string;
    };
    sampleBanner?: string | null;
    printTemplate?: PrintTemplateProps | null;
};

function hasPositiveAmount(value: string | null | undefined): boolean {
    if (!value || value === '—') {
        return false;
    }

    const n = Number(value);

    return Number.isFinite(n) && n > 0;
}

function reverseChargeLabel(taxLiability: string | null | undefined): string {
    if (!taxLiability) {
        return 'Yes (RCM)';
    }

    return taxLiability === 'reverse_charge' ? 'Yes' : 'No';
}

function companyAddressLine(company: Props['company']): string {
    return [
        company.registered_address,
        company.city,
        company.state,
        company.pin,
    ]
        .filter(Boolean)
        .join(', ');
}

function customerAddressLine(
    customer: BillingCustomer | null | undefined,
): string {
    if (!customer) {
        return '—';
    }

    return (
        [customer.address, customer.city, customer.state]
            .filter(Boolean)
            .join(', ') || '—'
    );
}

function TaxBreakdownRows({ invoice }: { invoice: Props['invoice'] }) {
    const rows = invoice.tax_footing?.rows ?? [];

    return (
        <>
            {rows.map((row) => (
                <tr
                    key={row.key}
                    className={
                        row.kind === 'grand_total'
                            ? 'border-b border-black/50 bg-slate-100 font-bold'
                            : 'border-b border-black/30'
                    }
                >
                    <td
                        className={
                            row.kind === 'grand_total'
                                ? 'px-2 py-1.5'
                                : 'px-2 py-1'
                        }
                    >
                        {row.label}
                        {row.rate ? ` (${formatPercent(row.rate)})` : ''}
                    </td>
                    <td
                        className={
                            row.kind === 'grand_total'
                                ? 'px-2 py-1.5 text-right tabular-nums'
                                : 'px-2 py-1 text-right tabular-nums'
                        }
                    >
                        {formatAmount(row.amount)}
                    </td>
                </tr>
            ))}
            <tr className="border-b border-black/30 text-[7.8pt]">
                <td className="px-2 py-1">Received / Customer TDS</td>
                <td className="px-2 py-1 text-right tabular-nums">
                    {formatAmount(invoice.amount_received)} /{' '}
                    {formatAmount(invoice.customer_tds_amount)}
                </td>
            </tr>
            <tr className="font-semibold">
                <td className="px-2 py-1">Balance Due</td>
                <td className="px-2 py-1 text-right tabular-nums">
                    {formatAmount(invoice.balance_due)}
                </td>
            </tr>
        </>
    );
}

function SignatureBlock({ company }: { company: Props['company'] }) {
    return (
        <div className="flex flex-col items-end justify-end text-right text-[8pt]">
            {company.signature_url ? (
                <img
                    src={company.signature_url}
                    alt="Authorized signature"
                    className="mb-1 max-h-12 object-contain"
                />
            ) : (
                <div className="h-9" />
            )}
            <p className="border-t border-black px-2 pt-1 font-semibold">
                For {company.name} · Authorised Signatory
            </p>
        </div>
    );
}

export default function BrokerInvoicePrint({
    invoice,
    company,
    branch,
    urls,
    sampleBanner,
    printTemplate,
}: Props) {
    const variant = printTemplate?.layout_variant ?? null;
    const isModern = variant === 'legacy_modern';
    const isCompact = variant === 'legacy_compact';
    const isBrokerClassic = variant === 'broker_classic';
    const amountWords = formatAmountInWords(invoice.invoice_total);
    const addr = companyAddressLine(company);
    const customer = invoice.billing_customer;
    const bank = company.bank_details;

    const toolbar = (
        <PrintToolbar
            backHref={urls?.show}
            backLabel="Back to Invoice"
            secondaryHref={urls?.index}
            secondaryLabel="All Invoices"
            printLabel="Print Invoice"
            templateName={printTemplate?.template_name}
            pdfDownloadUrl={urls?.pdf}
        />
    );

    const bankDetailsBlock = (
        <div className="space-y-0.5 text-[7.8pt]">
            <p className="font-bold uppercase">Bank Details</p>
            {bank ? (
                <>
                    <p>Bank: {bank.bank_name || bank.account_name || '—'}</p>
                    <p>A/C Holder: {bank.account_name || company.name}</p>
                    <p className="font-mono">
                        A/C No: {bank.account_number || '—'} · IFSC:{' '}
                        {bank.ifsc || '—'}
                    </p>
                </>
            ) : (
                <p className="text-slate-600">
                    Payable to {company.name} ({branch?.name ?? 'Main Branch'})
                </p>
            )}
            {amountWords ? (
                <p className="pt-1 font-semibold">
                    Amount in Words: {amountWords}
                </p>
            ) : null}
        </div>
    );

    const linesRows = invoice.lines.map((line, idx) => (
        <tr key={`${line.lr_number}-${idx}`}>
            <td className="border border-black/60 px-1 py-1 text-center">
                {idx + 1}
            </td>
            <td className="border border-black/60 px-1 py-1 font-medium">
                {line.lr_number}
                {line.memo_number ? (
                    <span className="block text-[7pt] text-slate-600">
                        Memo: {line.memo_number}
                    </span>
                ) : null}
                {line.lc_number ? (
                    <span className="block text-[7pt] text-slate-600">
                        LC No: {line.lc_number}
                    </span>
                ) : null}
                {line.lc_date ? (
                    <span className="block text-[7pt] text-slate-600">
                        LC Date: {line.lc_date}
                    </span>
                ) : null}
            </td>
            <td className="border border-black/60 px-1 py-1">
                {line.lr_date ?? '—'}
            </td>
            <td className="border border-black/60 px-1 py-1">
                {line.vehicle_registration ?? '—'}
            </td>
            <td className="border border-black/60 px-1 py-1">
                {line.destination ?? '—'}
            </td>
            <td className="border border-black/60 px-1 py-1">
                {line.client_invoice_number ?? '—'}
            </td>
            <td className="border border-black/60 px-1 py-1 text-right tabular-nums">
                {line.weight_kg
                    ? formatKgAsMt(line.weight_kg)
                    : line.packages
                      ? `${formatQuantity(line.packages)} pkgs`
                      : '—'}
            </td>
            <td className="border border-black/60 px-1 py-1 text-right tabular-nums">
                {formatAmount(line.freight_amount)}
            </td>
            <td className="border border-black/60 px-1 py-1 text-right tabular-nums">
                {formatAmount(line.charges_amount)}
            </td>
            <td className="border border-black/60 px-1 py-1 text-right tabular-nums">
                {formatAmount(line.shortage_damage_amount)}
            </td>
            <td className="border border-black/60 px-1 py-1 text-right font-semibold tabular-nums">
                {formatAmount(line.line_total)}
            </td>
        </tr>
    ));

    const rcmNote = (
        <p className="text-[7.2pt] leading-snug text-slate-700">
            Declaration: Services classified under SAC 996511 (Goods Transport
            Agency).{' '}
            {invoice.tax_liability === 'reverse_charge' ||
            !invoice.tax_liability
                ? 'GST under Reverse Charge Mechanism is payable by the recipient.'
                : 'GST charged under Forward Charge as applicable.'}
        </p>
    );

    if (isBrokerClassic) {
        return (
            <PrintDocumentShell printTemplate={printTemplate}>
                <Head title={`Print ${invoice.invoice_number}`} />
                <div className="min-h-screen bg-slate-100 py-4 print:bg-white print:py-0">
                    {toolbar}
                    <PrintOuterFrame className="mx-auto max-w-4xl print:max-w-none">
                        <div
                            className="border-[1.5px] border-black bg-white p-5 text-[8.5pt] text-black print:p-3"
                            data-testid="broker-invoice-print"
                        >
                            {sampleBanner ? (
                                <p className="mb-2 border border-amber-600 bg-amber-50 px-3 py-1.5 text-center font-medium">
                                    {sampleBanner}
                                </p>
                            ) : null}
                            <div className="border-b-2 border-black pb-2 text-center">
                                <h1 className="text-base font-bold uppercase">
                                    {company.name}
                                </h1>
                                {addr ? (
                                    <p className="text-[8pt]">{addr}</p>
                                ) : null}
                                <p className="text-[8pt]">
                                    GSTIN: {company.gstin ?? '—'}
                                    {company.pan
                                        ? ` · PAN: ${company.pan}`
                                        : ''}
                                </p>
                                <p className="mt-1 text-xs font-bold tracking-wider uppercase">
                                    TAX INVOICE / PARTY BILL
                                </p>
                            </div>

                            <div className="mt-2 grid grid-cols-2 border border-black text-[8pt]">
                                <div className="border-r border-black p-2">
                                    <p className="font-bold uppercase">
                                        Bill To
                                    </p>
                                    <p className="font-semibold">
                                        {customer?.name ?? '—'}
                                    </p>
                                    <p>{customer?.address ?? '—'}</p>
                                    <p>GSTIN: {customer?.gstin ?? '—'}</p>
                                </div>
                                <div className="p-2">
                                    <p>
                                        <span className="font-semibold">
                                            Invoice No:
                                        </span>{' '}
                                        {invoice.invoice_number}
                                    </p>
                                    <p>
                                        <span className="font-semibold">
                                            Date:
                                        </span>{' '}
                                        {invoice.invoice_date}
                                    </p>
                                    <p>
                                        <span className="font-semibold">
                                            Due Date:
                                        </span>{' '}
                                        {invoice.effective_due_date ?? '—'}
                                    </p>
                                    <p>
                                        <span className="font-semibold">
                                            Branch:
                                        </span>{' '}
                                        {branch?.name ?? '—'}
                                    </p>
                                </div>
                            </div>

                            <table className="mt-3 w-full border-collapse text-[7.8pt]">
                                <thead>
                                    <tr className="bg-slate-100">
                                        <th className="border border-black px-1 py-1 text-center">
                                            #
                                        </th>
                                        <th className="border border-black px-1 py-1 text-left">
                                            LR / Memo
                                        </th>
                                        <th className="border border-black px-1 py-1 text-left">
                                            Date
                                        </th>
                                        <th className="border border-black px-1 py-1 text-left">
                                            Vehicle
                                        </th>
                                        <th className="border border-black px-1 py-1 text-left">
                                            Destination
                                        </th>
                                        <th className="border border-black px-1 py-1 text-left">
                                            Ref No.
                                        </th>
                                        <th className="border border-black px-1 py-1 text-right">
                                            Wt / Pkgs
                                        </th>
                                        <th className="border border-black px-1 py-1 text-right">
                                            Freight
                                        </th>
                                        <th className="border border-black px-1 py-1 text-right">
                                            Charges
                                        </th>
                                        <th className="border border-black px-1 py-1 text-right">
                                            Shortage
                                        </th>
                                        <th className="border border-black px-1 py-1 text-right">
                                            Total
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>{linesRows}</tbody>
                            </table>

                            <div className="mt-3 grid grid-cols-2 gap-4 border-t border-black pt-2">
                                <div className="space-y-2">
                                    {bankDetailsBlock}
                                    {rcmNote}
                                </div>
                                <div className="space-y-1 text-right text-[8.5pt]">
                                    <p>
                                        Taxable Total:{' '}
                                        <span className="font-semibold">
                                            {formatAmount(
                                                invoice.taxable_total,
                                            )}
                                        </span>
                                    </p>
                                    <p>
                                        GST:{' '}
                                        <span className="font-semibold">
                                            {formatAmount(invoice.gst_amount)}
                                        </span>
                                    </p>
                                    <p className="border-t border-black pt-1 text-sm font-bold">
                                        Invoice Total:{' '}
                                        {formatAmount(invoice.invoice_total)}
                                    </p>
                                    <div className="pt-8 text-xs font-semibold">
                                        For {company.name} (Authorized
                                        Signatory)
                                    </div>
                                </div>
                            </div>
                        </div>
                    </PrintOuterFrame>
                </div>
            </PrintDocumentShell>
        );
    }

    if (isModern) {
        return (
            <PrintDocumentShell printTemplate={printTemplate}>
                <Head title={`Print ${invoice.invoice_number}`} />
                <div className="min-h-screen bg-slate-100 py-4 print:bg-white print:py-0">
                    {toolbar}
                    <div
                        className="mx-auto max-w-4xl bg-white p-4 text-[8.5pt] text-slate-900 print:max-w-none print:p-0"
                        data-testid="broker-invoice-print"
                    >
                        {sampleBanner ? (
                            <p className="mb-2 border border-amber-600 bg-amber-50 px-3 py-1.5 text-center font-medium">
                                {sampleBanner}
                            </p>
                        ) : null}
                        <div className="overflow-hidden rounded border border-slate-400">
                            <div className="flex items-start justify-between gap-4 border-b-2 border-[#23965C] bg-[#2FB36F] px-4 py-3 text-white">
                                <div className="flex items-start gap-3">
                                    {company.logo_url ? (
                                        <img
                                            src={company.logo_url}
                                            alt={`${company.name} logo`}
                                            className="max-h-12 max-w-20 rounded bg-white object-contain p-0.5"
                                        />
                                    ) : null}
                                    <div>
                                        <p className="text-lg font-extrabold tracking-wide uppercase">
                                            {company.name}
                                        </p>
                                        {addr ? (
                                            <p className="text-[7.8pt] opacity-95">
                                                {addr}
                                            </p>
                                        ) : null}
                                        <p className="text-[7.8pt] opacity-95">
                                            GSTIN: {company.gstin ?? '—'}
                                            {company.pan
                                                ? ` · PAN: ${company.pan}`
                                                : ''}
                                            {company.mobile
                                                ? ` · Mob: ${company.mobile}`
                                                : ''}
                                        </p>
                                    </div>
                                </div>
                                <div className="text-right">
                                    <p className="text-[20px] leading-none font-extrabold tracking-wider">
                                        TAX INVOICE
                                    </p>
                                    <p className="mt-1 text-sm font-bold">
                                        {invoice.invoice_number}
                                    </p>
                                    <p className="text-[8pt]">
                                        Date: {invoice.invoice_date ?? '—'}
                                    </p>
                                </div>
                            </div>

                            <div className="space-y-3 p-3">
                                <div className="grid grid-cols-2 gap-3 rounded border border-slate-300 p-2.5">
                                    <div>
                                        <span className="inline-block rounded border border-[#cceedd] bg-[#E9F7F0] px-2 py-0.5 text-[7.5pt] font-bold text-[#23965C] uppercase">
                                            Billing Details
                                        </span>
                                        <p className="mt-1 text-[9.5pt] font-bold">
                                            {customer?.name ??
                                                invoice.billing_customer_name ??
                                                '—'}
                                        </p>
                                        <p className="text-[7.8pt] text-slate-700">
                                            {customerAddressLine(customer)}
                                        </p>
                                        <p className="text-[7.8pt]">
                                            GSTIN: {customer?.gstin ?? '—'}
                                            {customer?.pan
                                                ? ` · PAN: ${customer.pan}`
                                                : ''}
                                        </p>
                                    </div>
                                    <div className="space-y-0.5 text-right text-[8pt]">
                                        <p>
                                            <strong>Bill No.:</strong>{' '}
                                            {invoice.invoice_number}
                                            {invoice.manual_invoice_number
                                                ? ` (${invoice.manual_invoice_number})`
                                                : ''}
                                        </p>
                                        <p>
                                            <strong>Bill Date:</strong>{' '}
                                            {invoice.invoice_date ?? '—'}
                                        </p>
                                        <p>
                                            <strong>Due Date:</strong>{' '}
                                            {invoice.effective_due_date ?? '—'}
                                        </p>
                                        <p>
                                            <strong>SAC Code:</strong> 996511
                                        </p>
                                        <p>
                                            <strong>Reverse Charge:</strong>{' '}
                                            {reverseChargeLabel(
                                                invoice.tax_liability,
                                            )}
                                        </p>
                                    </div>
                                </div>

                                <table className="w-full border-collapse text-left text-[7.8pt]">
                                    <thead>
                                        <tr className="bg-[#E9F7F0] text-[#175c38]">
                                            <th className="border border-black/60 px-1 py-1 text-center">
                                                Sr.
                                            </th>
                                            <th className="border border-black/60 px-1 py-1">
                                                GR / Memo
                                            </th>
                                            <th className="border border-black/60 px-1 py-1">
                                                Date
                                            </th>
                                            <th className="border border-black/60 px-1 py-1">
                                                Truck No.
                                            </th>
                                            <th className="border border-black/60 px-1 py-1">
                                                Destination
                                            </th>
                                            <th className="border border-black/60 px-1 py-1">
                                                Party Inv.
                                            </th>
                                            <th className="border border-black/60 px-1 py-1 text-right">
                                                Wt / Pkgs
                                            </th>
                                            <th className="border border-black/60 px-1 py-1 text-right">
                                                Freight
                                            </th>
                                            <th className="border border-black/60 px-1 py-1 text-right">
                                                Charges
                                            </th>
                                            <th className="border border-black/60 px-1 py-1 text-right">
                                                Shrt/Dmg
                                            </th>
                                            <th className="border border-black/60 px-1 py-1 text-right">
                                                Amount (₹)
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>{linesRows}</tbody>
                                </table>

                                <div className="grid grid-cols-1 gap-3 border-t border-slate-300 pt-2 sm:grid-cols-2">
                                    <div className="space-y-2">
                                        {bankDetailsBlock}
                                        {rcmNote}
                                    </div>
                                    <table className="w-full border-collapse border border-black/50 text-[8.2pt]">
                                        <tbody>
                                            <TaxBreakdownRows
                                                invoice={invoice}
                                            />
                                        </tbody>
                                    </table>
                                </div>

                                <div className="flex items-end justify-between pt-2">
                                    <span className="text-[7pt] text-slate-500">
                                        Digitally Managed by TruckBill
                                    </span>
                                    <SignatureBlock company={company} />
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </PrintDocumentShell>
        );
    }

    if (isCompact) {
        return (
            <PrintDocumentShell printTemplate={printTemplate}>
                <Head title={`Print ${invoice.invoice_number}`} />
                <div className="min-h-screen bg-slate-100 py-4 print:bg-white print:py-0">
                    {toolbar}
                    <div
                        className="mx-auto max-w-4xl bg-white p-3 text-[8pt] text-gray-900 print:max-w-none print:p-0"
                        data-testid="broker-invoice-print"
                    >
                        {sampleBanner ? (
                            <p className="mb-2 border border-amber-600 bg-amber-50 px-2 py-1 text-center font-medium">
                                {sampleBanner}
                            </p>
                        ) : null}
                        <div className="rounded-md border-[1.5px] border-[#2FB36F] bg-white p-2 shadow-[inset_0_0_0_1px_#d1fae5]">
                            <div className="mb-2 flex items-center justify-between rounded bg-gradient-to-r from-[#2FB36F] to-[#2D8CFF] px-3 py-2 text-white">
                                <div className="flex items-center gap-2">
                                    {company.logo_url ? (
                                        <img
                                            src={company.logo_url}
                                            alt={`${company.name} logo`}
                                            className="max-h-9 max-w-16 rounded bg-white object-contain p-0.5"
                                        />
                                    ) : null}
                                    <div>
                                        <p className="text-[8.5pt] font-semibold tracking-wide uppercase">
                                            TAX INVOICE (COMPACT)
                                        </p>
                                        <p className="text-[11pt] font-bold">
                                            {company.name}
                                        </p>
                                        <p className="text-[7.2pt] text-[#eaf8ff]">
                                            GSTIN: {company.gstin ?? '—'}
                                            {company.pan
                                                ? ` · PAN: ${company.pan}`
                                                : ''}
                                            {company.mobile
                                                ? ` · Mob: ${company.mobile}`
                                                : ''}
                                        </p>
                                    </div>
                                </div>
                                <div className="text-right text-[7.8pt]">
                                    <p className="font-bold">
                                        {invoice.invoice_number}
                                    </p>
                                    <p>Date: {invoice.invoice_date ?? '—'}</p>
                                    <p>SAC: 996511</p>
                                </div>
                            </div>

                            <div className="mb-2 grid grid-cols-2 gap-2 border border-emerald-200 bg-emerald-50/40 p-1.5 text-[7.8pt]">
                                <div>
                                    <strong>Bill To:</strong>{' '}
                                    {customer?.name ??
                                        invoice.billing_customer_name ??
                                        '—'}
                                    <br />
                                    <span>{customerAddressLine(customer)}</span>
                                </div>
                                <div className="text-right">
                                    <span>GSTIN: {customer?.gstin ?? '—'}</span>
                                    <br />
                                    <span>
                                        RCM:{' '}
                                        {reverseChargeLabel(
                                            invoice.tax_liability,
                                        )}
                                    </span>
                                </div>
                            </div>

                            <table className="mb-2 w-full border-collapse text-left text-[7.5pt]">
                                <thead>
                                    <tr className="bg-emerald-50">
                                        <th className="border border-black/60 px-1 py-0.5 text-center">
                                            Sr.
                                        </th>
                                        <th className="border border-black/60 px-1 py-0.5">
                                            GR / Memo
                                        </th>
                                        <th className="border border-black/60 px-1 py-0.5">
                                            Date
                                        </th>
                                        <th className="border border-black/60 px-1 py-0.5">
                                            Truck
                                        </th>
                                        <th className="border border-black/60 px-1 py-0.5">
                                            Destination
                                        </th>
                                        <th className="border border-black/60 px-1 py-0.5">
                                            Party Inv.
                                        </th>
                                        <th className="border border-black/60 px-1 py-0.5 text-right">
                                            Wt/Pkgs
                                        </th>
                                        <th className="border border-black/60 px-1 py-0.5 text-right">
                                            Freight
                                        </th>
                                        <th className="border border-black/60 px-1 py-0.5 text-right">
                                            Chg
                                        </th>
                                        <th className="border border-black/60 px-1 py-0.5 text-right">
                                            Shrt/Dmg
                                        </th>
                                        <th className="border border-black/60 px-1 py-0.5 text-right">
                                            Total (₹)
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>{linesRows}</tbody>
                            </table>

                            <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                <div className="space-y-1">
                                    {bankDetailsBlock}
                                    {rcmNote}
                                </div>
                                <table className="w-full border-collapse border border-black/50 text-[7.8pt]">
                                    <tbody>
                                        <TaxBreakdownRows invoice={invoice} />
                                    </tbody>
                                </table>
                            </div>

                            <div className="mt-2 flex items-end justify-between">
                                <span className="text-[7pt] text-slate-500">
                                    Digitally Managed by TruckBill
                                </span>
                                <SignatureBlock company={company} />
                            </div>
                        </div>
                    </div>
                </div>
            </PrintDocumentShell>
        );
    }

    return (
        <PrintDocumentShell printTemplate={printTemplate}>
            <Head title={`Print ${invoice.invoice_number}`} />
            <div className="min-h-screen bg-slate-100 py-4 print:bg-white print:py-0">
                {toolbar}
                <div
                    className="mx-auto max-w-4xl bg-white p-4 text-[8.5pt] text-black print:max-w-none print:p-0"
                    data-testid="broker-invoice-print"
                >
                    {sampleBanner ? (
                        <p className="mb-2 border border-amber-600 bg-amber-50 px-3 py-1.5 text-center font-medium">
                            {sampleBanner}
                        </p>
                    ) : null}

                    <div className="break-inside-avoid border border-black bg-white px-1 pt-1 pb-0.5">
                        <div className="border-[1.5px] border-black p-3">
                            <p className="mb-2 border-b border-black pb-1 text-center text-base font-extrabold tracking-widest uppercase">
                                TRANSPORTATION BILL
                            </p>

                            <header className="mb-2 flex items-start justify-between gap-4 border-b border-black pb-2">
                                <div className="flex items-start gap-3">
                                    {company.logo_url ? (
                                        <img
                                            src={company.logo_url}
                                            alt={`${company.name} logo`}
                                            className="max-h-14 max-w-24 object-contain"
                                        />
                                    ) : null}
                                    <div>
                                        <h1 className="text-base font-bold uppercase">
                                            {company.name}
                                        </h1>
                                        {addr ? (
                                            <p className="text-[7.8pt]">
                                                {addr}
                                            </p>
                                        ) : null}
                                        <p className="text-[7.8pt]">
                                            Branch:{' '}
                                            {branch?.name ?? 'Main Branch'}
                                            {company.mobile
                                                ? ` · Mob: ${company.mobile}`
                                                : ''}
                                        </p>
                                    </div>
                                </div>
                                <div className="text-right text-[7.8pt]">
                                    <p className="font-bold">TAX INVOICE</p>
                                    <p>
                                        Status:{' '}
                                        <span className="uppercase">
                                            {invoice.payment_status}
                                        </span>
                                    </p>
                                </div>
                            </header>

                            <div className="mb-2 grid grid-cols-1 gap-0 border border-black sm:grid-cols-2">
                                <div className="border-b border-black p-2 sm:border-r sm:border-b-0">
                                    <p className="text-[7.2pt] font-bold uppercase">
                                        To / Billing Party
                                    </p>
                                    <p className="text-[9.5pt] font-bold">
                                        {customer?.name ??
                                            invoice.billing_customer_name ??
                                            '—'}
                                    </p>
                                    <p className="text-[7.8pt]">
                                        {customerAddressLine(customer)}
                                    </p>
                                    <p className="text-[7.8pt]">
                                        GSTIN: {customer?.gstin ?? '—'}
                                        {customer?.pan
                                            ? ` · PAN: ${customer.pan}`
                                            : ''}
                                    </p>
                                </div>
                                <table className="w-full border-collapse text-[7.8pt]">
                                    <tbody>
                                        <tr>
                                            <th className="border-r border-b border-black bg-slate-100 px-2 py-0.5 text-left">
                                                Bill No.
                                            </th>
                                            <td className="border-b border-black px-2 py-0.5 font-bold">
                                                {invoice.invoice_number}
                                                {invoice.manual_invoice_number
                                                    ? ` (${invoice.manual_invoice_number})`
                                                    : ''}
                                            </td>
                                        </tr>
                                        <tr>
                                            <th className="border-r border-b border-black bg-slate-100 px-2 py-0.5 text-left">
                                                Bill Date
                                            </th>
                                            <td className="border-b border-black px-2 py-0.5">
                                                {invoice.invoice_date ?? '—'}
                                            </td>
                                        </tr>
                                        <tr>
                                            <th className="border-r border-b border-black bg-slate-100 px-2 py-0.5 text-left">
                                                Supplier GSTIN
                                            </th>
                                            <td className="border-b border-black px-2 py-0.5">
                                                {company.gstin ?? '—'}
                                            </td>
                                        </tr>
                                        <tr>
                                            <th className="border-r border-b border-black bg-slate-100 px-2 py-0.5 text-left">
                                                PAN No.
                                            </th>
                                            <td className="border-b border-black px-2 py-0.5">
                                                {company.pan ?? '—'}
                                            </td>
                                        </tr>
                                        <tr>
                                            <th className="border-r border-black bg-slate-100 px-2 py-0.5 text-left">
                                                SAC / RCM
                                            </th>
                                            <td className="px-2 py-0.5">
                                                996511 · Reverse Charge:{' '}
                                                {reverseChargeLabel(
                                                    invoice.tax_liability,
                                                )}
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <table className="mb-2 w-full border-collapse text-left text-[7.8pt]">
                                <thead>
                                    <tr className="bg-slate-100">
                                        <th className="border border-black px-1 py-1 text-center">
                                            Sr.
                                        </th>
                                        <th className="border border-black px-1 py-1">
                                            GR / Memo No.
                                        </th>
                                        <th className="border border-black px-1 py-1">
                                            Date
                                        </th>
                                        <th className="border border-black px-1 py-1">
                                            Truck No.
                                        </th>
                                        <th className="border border-black px-1 py-1">
                                            Destination
                                        </th>
                                        <th className="border border-black px-1 py-1">
                                            Party Inv.
                                        </th>
                                        <th className="border border-black px-1 py-1 text-right">
                                            Wt / Pkgs
                                        </th>
                                        <th className="border border-black px-1 py-1 text-right">
                                            Freight
                                        </th>
                                        <th className="border border-black px-1 py-1 text-right">
                                            Charges
                                        </th>
                                        <th className="border border-black px-1 py-1 text-right">
                                            Shrt/Dmg
                                        </th>
                                        <th className="border border-black px-1 py-1 text-right">
                                            Amount (₹)
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>{linesRows}</tbody>
                            </table>

                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <div className="space-y-2 border border-black p-2">
                                    {bankDetailsBlock}
                                    {rcmNote}
                                    {invoice.payments.length > 0 ? (
                                        <div className="border-t border-black/40 pt-1 text-[7.4pt]">
                                            <p className="font-bold">
                                                Settlements
                                            </p>
                                            <ul className="space-y-0.5">
                                                {invoice.payments.map(
                                                    (payment, index) => (
                                                        <li
                                                            key={`${payment.payment_date}-${index}`}
                                                        >
                                                            {payment.payment_date ??
                                                                '—'}{' '}
                                                            · Recd{' '}
                                                            {formatAmount(
                                                                payment.amount_received,
                                                            )}
                                                            {hasPositiveAmount(
                                                                payment.tds_amount,
                                                            )
                                                                ? ` · TDS ${formatAmount(payment.tds_amount)}`
                                                                : ''}
                                                        </li>
                                                    ),
                                                )}
                                            </ul>
                                        </div>
                                    ) : null}
                                </div>
                                <table className="w-full border-collapse border border-black text-[8pt]">
                                    <tbody>
                                        <TaxBreakdownRows invoice={invoice} />
                                    </tbody>
                                </table>
                            </div>

                            <div className="mt-3 flex items-end justify-end">
                                <SignatureBlock company={company} />
                            </div>
                        </div>
                        <div className="mt-0.5 text-right text-[7px] leading-none font-bold text-slate-600">
                            Digitally Managed by TruckBill (www.truckbill.in)
                        </div>
                    </div>
                </div>
            </div>
        </PrintDocumentShell>
    );
}
