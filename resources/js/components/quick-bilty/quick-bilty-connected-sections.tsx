import { useState, type ReactNode } from 'react';
import { ChevronDown, ChevronRight, Eye, Printer } from 'lucide-react';
import { AppIconAction } from '@/components/app-icon-action';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import {
    printActionClass,
    viewActionClass,
} from '@/components/quick-bilty/view-action-tone';
import { formatDisplayDate } from '@/lib/dates';
import { cn } from '@/lib/utils';
import { displayMoney } from '@/components/quick-bilty/display-money';
import type {
    ConnectedRecord,
    ConnectedSection,
} from '@/components/quick-bilty/types';

/** Shared row grid so invoice + receipt View buttons share one column. */
const recordRowGrid = 'grid grid-cols-1 sm:grid-cols-[minmax(0,1fr)_auto]';
const recordRowPad = 'px-4 py-3.5 sm:px-5';
const recordActionPad =
    'flex items-center justify-end gap-1.5 px-4 py-3.5 sm:px-5';

export function QuickBiltyConnectedSections({
    sections,
}: {
    sections: ConnectedSection[];
}) {
    const invoices = sections.find((section) => section.key === 'invoices');
    if (!invoices) {
        return null;
    }

    return (
        <section className="space-y-2">
            <InvoiceReceiptsGroup section={invoices} />
        </section>
    );
}

function ViewButton({
    href,
    label,
    external = false,
}: {
    href: string;
    label: string;
    external?: boolean;
}) {
    return (
        <AppIconAction
            icon={Eye}
            label={label}
            href={href}
            external={external}
            variant="outline"
            size="sm"
            className={viewActionClass}
        >
            <span className="text-sm font-medium">View</span>
        </AppIconAction>
    );
}

function PrintButton({ href, label }: { href: string; label: string }) {
    return (
        <AppIconAction
            icon={Printer}
            label={label}
            href={href}
            external
            variant="outline"
            size="sm"
            className={printActionClass}
        >
            <span className="text-sm font-medium">Print</span>
        </AppIconAction>
    );
}

function InvoiceReceiptsGroup({ section }: { section: ConnectedSection }) {
    const [open, setOpen] = useState(true);
    const hasRecords = section.records.length > 0;

    return (
        <div
            className="overflow-hidden rounded-xl border border-indigo-300 bg-[#f7f7fb] shadow-sm"
            data-testid="quick-bilty-invoices-receipts"
        >
            <button
                type="button"
                className="bg-brand-gradient flex w-full items-center justify-between gap-2 px-3 py-2.5 text-left text-white"
                onClick={() => setOpen((value) => !value)}
                aria-expanded={open}
            >
                <span className="flex flex-wrap items-center gap-2 text-base font-semibold">
                    {section.title}
                    <span
                        className="inline-flex overflow-hidden rounded-full border border-sky-300 bg-sky-100 text-xs font-semibold text-sky-900"
                        data-testid="quick-bilty-invoices-count-badge"
                    >
                        <span className="px-2 py-0.5">Invoices</span>
                        <span className="border-l border-sky-300 bg-sky-200/80 px-2 py-0.5 tabular-nums">
                            {section.records.length}
                        </span>
                    </span>
                </span>
                {open ? (
                    <ChevronDown className="size-4 text-white/80" />
                ) : (
                    <ChevronRight className="size-4 text-white/80" />
                )}
            </button>

            {open ? (
                <div className="space-y-3 bg-[#f3f3f8] p-3">
                    {hasRecords ? (
                        section.records.map((invoice, index) => (
                            <InvoiceCard
                                key={`${section.key}-${index}`}
                                invoice={invoice}
                            />
                        ))
                    ) : (
                        <p
                            className="rounded-lg border border-dashed border-indigo-200 bg-[#fafafc] px-3 py-6 text-center text-base text-muted-foreground"
                            data-testid="quick-bilty-invoices-empty"
                        >
                            {section.empty_text ??
                                'No invoices or receipts recorded for this bilty.'}
                        </p>
                    )}
                </div>
            ) : null}
        </div>
    );
}

function InvoiceCard({ invoice }: { invoice: ConnectedRecord }) {
    const receipts = invoice.children ?? [];

    return (
        <article className="overflow-hidden rounded-xl border border-indigo-300 bg-[#fafafc] shadow-xs">
            <div
                className={cn(
                    recordRowGrid,
                    'border-b border-indigo-200 bg-[#f4f4fa]',
                )}
            >
                <div
                    className={cn(
                        'flex min-w-0 flex-wrap items-end gap-x-12 gap-y-4',
                        recordRowPad,
                    )}
                >
                    <ReceiptField label="Invoice no.">
                        <span className="font-semibold text-foreground">
                            {invoice.label}
                        </span>
                    </ReceiptField>
                    <ReceiptField label="Invoice date">
                        <span className="font-medium text-foreground">
                            {invoice.date
                                ? formatDisplayDate(invoice.date)
                                : '—'}
                        </span>
                    </ReceiptField>
                    <ReceiptField label="Status">
                        {invoice.status ? (
                            <WorkspaceStatusBadge status={invoice.status} />
                        ) : (
                            <span className="font-medium text-foreground">
                                —
                            </span>
                        )}
                    </ReceiptField>
                    <ReceiptField label="Total">
                        <span className="font-semibold text-foreground tabular-nums">
                            {displayMoney(invoice.total)}
                        </span>
                    </ReceiptField>
                    <ReceiptField label="Paid">
                        <span className="font-semibold text-primary tabular-nums">
                            {displayMoney(invoice.paid)}
                        </span>
                    </ReceiptField>
                    <ReceiptField label="Balance">
                        <span className="font-semibold text-destructive tabular-nums">
                            {displayMoney(invoice.balance)}
                        </span>
                    </ReceiptField>
                </div>
                <div className={recordActionPad}>
                    {invoice.show_url ? (
                        <ViewButton
                            href={invoice.show_url}
                            label={`View invoice ${invoice.label}`}
                        />
                    ) : null}
                    {invoice.print_url ? (
                        <PrintButton
                            href={invoice.print_url}
                            label={`Print invoice ${invoice.label}`}
                        />
                    ) : null}
                </div>
            </div>

            {receipts.length > 0 ? (
                <ul className="divide-y divide-amber-200/80 border-t border-amber-200 bg-[#fffaf3]">
                    {receipts.map((receipt, index) => (
                        <li key={`${invoice.label}-receipt-${index}`}>
                            <div className={recordRowGrid}>
                                <div
                                    className={cn(
                                        'flex min-w-0 flex-wrap items-end gap-x-12 gap-y-4',
                                        recordRowPad,
                                    )}
                                >
                                    <ReceiptField label="Receipt no.">
                                        <span className="font-semibold text-foreground">
                                            {receipt.label}
                                        </span>
                                    </ReceiptField>
                                    <ReceiptField label="Date">
                                        <span className="font-medium text-foreground">
                                            {receipt.date
                                                ? formatDisplayDate(
                                                      receipt.date,
                                                  )
                                                : '—'}
                                        </span>
                                    </ReceiptField>
                                    <ReceiptField label="Mode">
                                        <span className="font-medium text-foreground">
                                            {receipt.mode ?? '—'}
                                        </span>
                                    </ReceiptField>
                                    <ReceiptField label="Amount">
                                        <span className="font-semibold text-amber-800 tabular-nums">
                                            {displayMoney(receipt.amount)}
                                        </span>
                                    </ReceiptField>
                                </div>
                                <div className={recordActionPad}>
                                    {receipt.show_url ? (
                                        <ViewButton
                                            href={receipt.show_url}
                                            label={`View receipt ${receipt.label}`}
                                            external
                                        />
                                    ) : null}
                                </div>
                            </div>
                        </li>
                    ))}
                </ul>
            ) : (
                <p className="border-t border-amber-200 bg-[#fffaf3] px-4 py-3.5 text-base text-muted-foreground sm:px-5">
                    No receipts recorded against this invoice yet.
                </p>
            )}
        </article>
    );
}

function ReceiptField({
    label,
    children,
    className,
}: {
    label: string;
    children: ReactNode;
    className?: string;
}) {
    return (
        <div className={cn('min-w-0 shrink-0', className)}>
            <div className="text-xs font-medium tracking-wide text-muted-foreground uppercase">
                {label}
            </div>
            <div className="mt-1.5 text-base">{children}</div>
        </div>
    );
}
