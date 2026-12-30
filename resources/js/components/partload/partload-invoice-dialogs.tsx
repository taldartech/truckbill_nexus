import { ArrowDownLeft, FileText, Receipt } from 'lucide-react';
import { ConfirmationBadge } from '@/components/form-confirmation/confirmation-badges';
import { ConfirmationDataTable } from '@/components/form-confirmation/confirmation-data-table';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    ConfirmationSummaryCards,
    FinancialValue,
} from '@/components/form-confirmation/confirmation-financials';
import {
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationNotice,
    ConfirmationSection,
    ConfirmationStatusChange,
} from '@/components/form-confirmation/confirmation-layout';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';

type SubmitProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    processing: boolean;
    errors: string[];
};

export type InvoiceBiltyReview = {
    id: string;
    lrNumber: string;
    /** Already DD-MM-YYYY from the server. */
    lrDate: string | null;
    route: string;
    termLabel: string | null;
    sourceLabel: string | null;
    freight: string | null;
    charges: string | null;
    lineTotal: string | null;
};

export type PartloadInvoiceCreateReview = {
    invoiceDate: string;
    customer: string | null;
    bilties: InvoiceBiltyReview[];
    canViewFreight: boolean;
};

function sumAmounts(values: (string | null)[]): number {
    return values.reduce((sum, value) => sum + Number(value ?? 0), 0);
}

/** Partload customer invoice issue confirmation. */
export function PartloadInvoiceConfirmationDialog({
    review,
    onConfirm,
    ...submit
}: SubmitProps & {
    review: PartloadInvoiceCreateReview | null;
    onConfirm: () => void;
}) {
    if (review === null) {
        return null;
    }
    const { bilties, canViewFreight } = review;
    const taxableTotal = sumAmounts(bilties.map((row) => row.lineTotal));
    const money = (value: string | null) =>
        canViewFreight && value !== null ? formatAmount(value) : '—';

    return (
        <ConfirmationDialog
            open={submit.open}
            onOpenChange={submit.onOpenChange}
            tone="invoice"
            size="xl"
            title="Confirm Partload Customer Invoice"
            description="The invoice number is allocated when the invoice is issued."
            processing={submit.processing}
            error={
                submit.errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The Partload Invoice"
                        outcome="issued"
                        errors={submit.errors}
                    />
                ) : undefined
            }
            onConfirm={onConfirm}
        >
            <ConfirmationSection
                title="Invoice"
                icon={FileText}
                tone="business"
            >
                <ConfirmationInfoGrid
                    columns={3}
                    items={[
                        {
                            label: 'Invoice Date',
                            value: formatDisplayDate(review.invoiceDate),
                        },
                        {
                            label: 'Billing Customer',
                            value: review.customer ?? '',
                        },
                        {
                            label: 'Bilties',
                            value: bilties.length.toString(),
                        },
                    ]}
                />
            </ConfirmationSection>
            <ConfirmationDataTable
                testId="invoice-bilties-review"
                caption="Bilties to invoice"
                rows={bilties}
                rowKey={(row) => row.id}
                pageSize={8}
                columns={[
                    {
                        key: 'bilty',
                        header: 'Bilty',
                        render: (row) => (
                            <span className="font-medium">{row.lrNumber}</span>
                        ),
                    },
                    {
                        key: 'date',
                        header: 'Date',
                        render: (row) => row.lrDate ?? '—',
                    },
                    {
                        key: 'route',
                        header: 'Route',
                        render: (row) => row.route,
                    },
                    {
                        key: 'source',
                        header: 'Billed From',
                        render: (row) =>
                            [row.termLabel, row.sourceLabel]
                                .filter(Boolean)
                                .join(' · ') || '—',
                    },
                    {
                        key: 'freight',
                        header: 'Freight',
                        align: 'right',
                        render: (row) =>
                            canViewFreight ? (
                                <FinancialValue
                                    value={row.freight}
                                    role="customerFreight"
                                />
                            ) : (
                                '—'
                            ),
                    },
                    {
                        key: 'charges',
                        header: 'Charges',
                        align: 'right',
                        render: (row) => money(row.charges),
                    },
                    {
                        key: 'total',
                        header: 'Line Total',
                        align: 'right',
                        render: (row) => (
                            <span className="font-semibold">
                                {money(row.lineTotal)}
                            </span>
                        ),
                    },
                ]}
            />
            {canViewFreight ? (
                <ConfirmationSummaryCards
                    testId="invoice-summary"
                    items={[
                        {
                            label: 'Freight',
                            value: sumAmounts(
                                bilties.map((row) => row.freight),
                            ),
                            role: 'customerFreight',
                        },
                        {
                            label: 'Charges',
                            value: sumAmounts(
                                bilties.map((row) => row.charges),
                            ),
                        },
                        {
                            label: 'Taxable Total',
                            value: taxableTotal,
                            role: 'total',
                        },
                        {
                            label: 'Receivable (before GST)',
                            value: taxableTotal,
                            role: 'outstanding',
                            hint: review.customer ?? undefined,
                        },
                    ]}
                />
            ) : null}
            <ConfirmationNotice
                tone="info"
                title="On confirmation"
                items={[
                    'GST is calculated on issue from the company GST configuration and the customer’s state.',
                    'The selected Bilties are marked Invoiced and cannot be billed again.',
                    'The invoice is posted to the customer ledger as receivable.',
                ]}
            />
        </ConfirmationDialog>
    );
}

export type PartloadInvoiceReceiptReview = {
    invoiceNumber: string;
    customer: string | null;
    receiptDate: string;
    modeLabel: string;
    accountName: string | null;
    reference: string;
    received: number;
    tds: number;
    deduction: number;
    /** Null when the viewer may not see invoice amounts. */
    balanceDue: number | null;
};

/** Customer receipt against a Partload invoice; settlement may not exceed the balance due. */
export function PartloadInvoiceReceiptDialog({
    review,
    onConfirm,
    ...submit
}: SubmitProps & {
    review: PartloadInvoiceReceiptReview | null;
    onConfirm: () => void;
}) {
    if (review === null) {
        return null;
    }
    const settled = review.received + review.tds + review.deduction;
    const balanceAfter =
        review.balanceDue === null ? null : review.balanceDue - settled;
    const exceedsBalance = balanceAfter !== null && balanceAfter < -0.005;

    return (
        <ConfirmationDialog
            open={submit.open}
            onOpenChange={submit.onOpenChange}
            tone="payment"
            size="large"
            title={`Confirm Receipt for ${review.invoiceNumber}`}
            description="Back to Edit keeps the entered receipt."
            processing={submit.processing}
            confirmDisabled={exceedsBalance}
            error={
                submit.errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The receipt"
                        errors={submit.errors}
                    />
                ) : undefined
            }
            onConfirm={onConfirm}
        >
            <ConfirmationSection
                title="Customer Receipt"
                icon={ArrowDownLeft}
                tone="success"
                aside={
                    <ConfirmationBadge tone="success">
                        {review.modeLabel}
                    </ConfirmationBadge>
                }
            >
                <ConfirmationInfoGrid
                    columns={2}
                    items={[
                        { label: 'Customer', value: review.customer ?? '' },
                        {
                            label: 'Receipt Date',
                            value: formatDisplayDate(review.receiptDate),
                        },
                        {
                            label: 'Bank / Cash Account',
                            value: review.accountName ?? '',
                        },
                        {
                            label: 'Reference',
                            value: review.reference || null,
                        },
                    ]}
                />
            </ConfirmationSection>
            <ConfirmationSummaryCards
                testId="invoice-receipt-summary"
                items={[
                    ...(review.balanceDue === null
                        ? []
                        : [
                              {
                                  label: 'Balance Due',
                                  value: review.balanceDue,
                                  role: 'outstanding' as const,
                              },
                          ]),
                    {
                        label: 'Amount Received',
                        value: review.received,
                        role: 'payment',
                    },
                    { label: 'TDS Deducted', value: review.tds, role: 'tds' },
                    {
                        label: 'Shortage / Deduction',
                        value: review.deduction,
                        role: 'deduction',
                    },
                    ...(balanceAfter === null
                        ? []
                        : [
                              {
                                  label: 'Balance After Receipt',
                                  value: balanceAfter,
                                  role: exceedsBalance
                                      ? ('deduction' as const)
                                      : ('outstanding' as const),
                              },
                          ]),
                ]}
            />
            {exceedsBalance ? (
                <ConfirmationNotice
                    tone="danger"
                    title="Settlement exceeds the balance due"
                    testId="invoice-receipt-exceeds"
                    items={[
                        `Received + TDS + Deduction is ${formatAmount(settled)} against a balance due of ${formatAmount(review.balanceDue ?? 0)}. Go back and correct the amounts.`,
                    ]}
                />
            ) : null}
        </ConfirmationDialog>
    );
}

export type PartloadInvoiceCancelTarget = {
    invoiceNumber: string;
    /** Already DD-MM-YYYY from the server. */
    invoiceDate: string;
    customer: string | null;
    statusLabel: string;
    bilties: string[];
    invoiceTotal: string | null;
};

/** Partload invoice cancellation or latest-unpaid soft-deletion with mandatory remark. */
export function PartloadInvoiceRemovalDialog({
    action = 'cancel',
    target,
    onConfirm,
    ...submit
}: SubmitProps & {
    action?: 'cancel' | 'delete';
    target: PartloadInvoiceCancelTarget;
    onConfirm: (remark: string) => void;
}) {
    const isDelete = action === 'delete';

    return (
        <ConfirmationDialog
            open={submit.open}
            onOpenChange={submit.onOpenChange}
            tone={isDelete ? 'delete' : 'cancel'}
            size="medium"
            title={`${isDelete ? 'Delete' : 'Cancel'} Partload Invoice ${target.invoiceNumber}`}
            description={
                isDelete
                    ? 'Only the latest unpaid invoice across all modules can be deleted.'
                    : 'Cancellation cannot be undone.'
            }
            processing={submit.processing}
            error={
                submit.errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The Partload Invoice"
                        outcome={isDelete ? 'deleted' : 'cancelled'}
                        errors={submit.errors}
                        hint={null}
                    />
                ) : undefined
            }
            reason={{
                label: isDelete ? 'Delete Remark' : 'Cancellation Remark',
                placeholder: isDelete
                    ? 'Why is this invoice being deleted?'
                    : 'Why is this invoice being cancelled?',
            }}
            onConfirm={(remark) => onConfirm(remark ?? '')}
        >
            <ConfirmationSection
                title="Invoice"
                icon={Receipt}
                tone="destructive"
            >
                <ConfirmationInfoGrid
                    columns={3}
                    items={[
                        { label: 'Invoice No.', value: target.invoiceNumber },
                        { label: 'Invoice Date', value: target.invoiceDate },
                        { label: 'Customer', value: target.customer ?? '' },
                        {
                            label: 'Bilties',
                            value: target.bilties.join(', '),
                            span: 'full',
                        },
                    ]}
                />
                <ConfirmationStatusChange
                    current={target.statusLabel}
                    next={isDelete ? 'Deleted' : 'Cancelled'}
                    effectiveDate={formatDisplayDate(new Date())}
                />
                {target.invoiceTotal !== null ? (
                    <ConfirmationSummaryCards
                        items={[
                            {
                                label: 'Invoice Total to Reverse',
                                value: target.invoiceTotal,
                                role: 'deduction',
                            },
                        ]}
                    />
                ) : null}
            </ConfirmationSection>
            <ConfirmationNotice
                tone="danger"
                title="Consequences"
                testId="confirmation-consequences"
                items={[
                    'The invoice posting is reversed in the customer ledger.',
                    'The Bilties return to Delivered (or In Transit) and can be invoiced again.',
                    ...(isDelete
                        ? [
                              'Only the latest unpaid invoice across Broker, OwnFleet, and Partload can be deleted.',
                          ]
                        : [
                              'Invoices with recorded receipts cannot be cancelled.',
                          ]),
                ]}
            />
        </ConfirmationDialog>
    );
}

/** Partload invoice cancellation with mandatory remark. */
export function PartloadInvoiceCancelDialog(
    props: SubmitProps & {
        target: PartloadInvoiceCancelTarget;
        onConfirm: (remark: string) => void;
    },
) {
    return <PartloadInvoiceRemovalDialog action="cancel" {...props} />;
}
