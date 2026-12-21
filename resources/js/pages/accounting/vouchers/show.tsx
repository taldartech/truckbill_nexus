import { Head, Link, router } from '@inertiajs/react';
import { Download, Printer } from 'lucide-react';
import { useState } from 'react';
import { AccountingVoucherReversalDialog } from '@/components/accounting/accounting-confirmation-dialogs';
import { AccountingBackAction } from '@/components/accounting/accounting-back-action';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { PrintDocumentShell } from '@/components/print/print-document-shell';
import { TruckBillPrintBrand } from '@/components/print/truckbill-print-brand';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatAmount, formatAmountInWords } from '@/lib/display-format';
import type { PrintTemplateProps } from '@/lib/print-template';

type Props = {
    company?: {
        name: string;
        gstin?: string | null;
        registered_address?: string | null;
        mobile?: string | null;
        logo_url?: string | null;
        signature_url?: string | null;
    };
    branch?: {
        name: string;
        address?: string | null;
        contact_number?: string | null;
    };
    voucher: {
        id?: string;
        voucher_number: string;
        voucher_date: string | null;
        voucher_type_label: string;
        status?: string;
        narration: string | null;
        total_debit: string;
        total_credit: string;
        posted_by_name?: string | null;
        source_document?: {
            type: string;
            id: string;
            label: string;
            purpose: string;
            url: string | null;
        } | null;
        lines: Array<{
            ledger_name: string | null;
            debit_amount: string;
            credit_amount: string;
            narration: string | null;
        }>;
    };
    permissions?: {
        can_reverse?: boolean;
    };
    urls: { index: string; reverse?: string; pdf?: string };
    printTemplate?: PrintTemplateProps;
};

export default function AccountingVoucherShow({
    company,
    branch,
    voucher,
    permissions,
    urls,
    printTemplate,
}: Props) {
    const [reverseOpen, setReverseOpen] = useState(false);
    const [reversing, setReversing] = useState(false);
    const [reverseErrors, setReverseErrors] = useState<string[]>([]);
    const isCompact = printTemplate?.layout_variant === 'print_compact';
    const amountWords = formatAmountInWords(voucher.total_debit);

    const submitReverse = (reason: string) => {
        if (!urls.reverse) {
            return;
        }
        router.post(
            urls.reverse,
            { reason },
            {
                preserveScroll: true,
                onStart: () => setReversing(true),
                onFinish: () => setReversing(false),
                onSuccess: () => setReverseOpen(false),
                onError: (errors) =>
                    setReverseErrors([...new Set(Object.values(errors))]),
            },
        );
    };

    return (
        <>
            <Head title={`Voucher ${voucher.voucher_number}`} />
            <PrintDocumentShell printTemplate={printTemplate}>
                <AppIndexPage>
                    <AppIndexListCard
                        title={`${voucher.voucher_type_label} ${voucher.voucher_number}`}
                        toolbar={
                            <div className="flex flex-wrap items-center gap-2 print:hidden">
                                {voucher.status ? (
                                    <Badge variant="outline">
                                        {voucher.status}
                                    </Badge>
                                ) : null}
                                {urls.pdf ? (
                                    <Button asChild size="sm" variant="outline">
                                        <a
                                            href={urls.pdf}
                                            data-testid="download-document-pdf"
                                        >
                                            <Download className="mr-1.5 size-4" />
                                            Download PDF
                                        </a>
                                    </Button>
                                ) : null}
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="secondary"
                                    onClick={() => window.print()}
                                    data-testid="print-accounting-voucher"
                                >
                                    <Printer className="mr-1.5 size-4" />
                                    Print Voucher
                                </Button>
                                <AccountingBackAction
                                    href={urls.index}
                                    label="Back to Day Book"
                                />
                            </div>
                        }
                    >
                        {company ? (
                            <div className="hidden border-b border-black p-4 print:block">
                                <div className="flex items-start justify-between gap-4">
                                    <div>
                                        <p className="text-base font-bold uppercase">
                                            {company.name}
                                        </p>
                                        {branch ? (
                                            <p className="text-xs">
                                                Branch: {branch.name}
                                                {company.gstin
                                                    ? ` · GSTIN: ${company.gstin}`
                                                    : ''}
                                            </p>
                                        ) : null}
                                        {company.registered_address ? (
                                            <p className="text-xs">
                                                {company.registered_address}
                                            </p>
                                        ) : null}
                                    </div>
                                    <div className="text-right">
                                        <p className="text-sm font-bold uppercase">
                                            {voucher.voucher_type_label}
                                        </p>
                                        <p className="text-xs font-semibold">
                                            Voucher No: {voucher.voucher_number}
                                        </p>
                                        <p className="text-xs">
                                            Date: {voucher.voucher_date}
                                        </p>
                                    </div>
                                </div>
                            </div>
                        ) : null}

                        <div
                            className={`grid gap-3 md:grid-cols-3 ${
                                isCompact ? 'p-3 text-xs' : 'p-4'
                            }`}
                        >
                            <div>
                                <div className="text-xs text-muted-foreground">
                                    Date
                                </div>
                                <div className="font-medium">
                                    {voucher.voucher_date}
                                </div>
                            </div>
                            <div>
                                <div className="text-xs text-muted-foreground">
                                    Totals
                                </div>
                                <div className="font-medium">
                                    Dr {formatAmount(voucher.total_debit)} / Cr{' '}
                                    {formatAmount(voucher.total_credit)}
                                </div>
                            </div>
                            <div>
                                <div className="text-xs text-muted-foreground">
                                    Narration
                                </div>
                                <div className="font-medium">
                                    {voucher.narration || '—'}
                                </div>
                            </div>
                        </div>

                        {voucher.source_document ? (
                            <div className="flex flex-wrap items-center justify-between gap-2 border-t bg-muted/20 px-4 py-3 text-sm">
                                <div>
                                    <span className="text-muted-foreground">
                                        {voucher.source_document.purpose
                                            ? `Source Document (${voucher.source_document.purpose}): `
                                            : 'Source Document: '}
                                    </span>
                                    <span className="font-medium">
                                        {voucher.source_document.label}
                                    </span>
                                </div>
                                {voucher.source_document.url ? (
                                    <Button
                                        asChild
                                        variant="outline"
                                        size="sm"
                                        className="print:hidden"
                                    >
                                        <Link
                                            href={voucher.source_document.url}
                                        >
                                            Open Source
                                        </Link>
                                    </Button>
                                ) : null}
                            </div>
                        ) : null}

                        <div className="overflow-x-auto border-t">
                            <table
                                className={`w-full min-w-[640px] text-left ${
                                    isCompact ? 'text-xs' : 'text-sm'
                                }`}
                            >
                                <thead className="border-b text-muted-foreground">
                                    <tr>
                                        <th className="px-3 py-2 font-medium">
                                            Ledger
                                        </th>
                                        <th className="px-3 py-2 text-right font-medium">
                                            Debit
                                        </th>
                                        <th className="px-3 py-2 text-right font-medium">
                                            Credit
                                        </th>
                                        <th className="px-3 py-2 font-medium">
                                            Narration
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {voucher.lines.map((line, index) => (
                                        <tr
                                            key={index}
                                            className="border-b last:border-0"
                                        >
                                            <td className="px-3 py-2 font-medium">
                                                {line.ledger_name}
                                            </td>
                                            <td className="px-3 py-2 text-right tabular-nums">
                                                {formatAmount(
                                                    line.debit_amount,
                                                )}
                                            </td>
                                            <td className="px-3 py-2 text-right tabular-nums">
                                                {formatAmount(
                                                    line.credit_amount,
                                                )}
                                            </td>
                                            <td className="px-3 py-2">
                                                {line.narration}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        {amountWords ? (
                            <div className="border-t px-4 py-2 text-xs">
                                <strong>Amount in Words:</strong> {amountWords}
                            </div>
                        ) : null}

                        <div className="hidden grid-cols-3 gap-6 border-t px-4 pt-10 pb-3 text-center text-xs print:grid">
                            <p className="border-t border-slate-500 pt-1">
                                Prepared By
                                {voucher.posted_by_name
                                    ? ` (${voucher.posted_by_name})`
                                    : ''}
                            </p>
                            <p className="border-t border-slate-500 pt-1">
                                Checked By
                            </p>
                            <p className="border-t border-slate-500 pt-1">
                                Authorised Signatory
                            </p>
                        </div>
                        <div className="hidden px-4 pb-3 print:block">
                            <TruckBillPrintBrand />
                        </div>

                        {permissions?.can_reverse && urls.reverse ? (
                            <div className="border-t p-4 print:hidden">
                                <Button
                                    type="button"
                                    variant="destructive"
                                    size="sm"
                                    onClick={() => {
                                        setReverseErrors([]);
                                        setReverseOpen(true);
                                    }}
                                >
                                    Reverse Voucher
                                </Button>
                            </div>
                        ) : null}
                    </AppIndexListCard>
                </AppIndexPage>
            </PrintDocumentShell>

            {permissions?.can_reverse && urls.reverse ? (
                <AccountingVoucherReversalDialog
                    open={reverseOpen}
                    onOpenChange={setReverseOpen}
                    processing={reversing}
                    errors={reverseErrors}
                    target={{
                        voucherNumber: voucher.voucher_number,
                        voucherTypeLabel: voucher.voucher_type_label,
                        voucherDate: voucher.voucher_date,
                        narration: voucher.narration,
                        entries: voucher.lines.map((line) => ({
                            ledger: line.ledger_name ?? '—',
                            narration: line.narration,
                            debit: Number(line.debit_amount),
                            credit: Number(line.credit_amount),
                        })),
                    }}
                    onConfirm={submitReverse}
                />
            ) : null}
        </>
    );
}
