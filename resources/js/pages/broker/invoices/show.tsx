import { Form, Head, Link, router } from '@inertiajs/react';
import {
    ArrowLeft,
    FileText,
    Printer,
    ReceiptText,
    RotateCcw,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import {
    ArchivedRecordBanner,
    type ArchivedRecordInfo,
} from '@/components/archived-record-banner';
import { DocumentCommunicationPanel } from '@/components/communications/document-communication-panel';
import type { DocumentCommunicationSummary } from '@/components/communications/types';
import { DetailTabPanel, DetailTabs } from '@/components/detail-tabs';
import {
    FbCompactTable,
    FbDetailCard,
    FbDetailLayout,
    FbDetailPage,
    FbFinancialSummary,
    FbInfoGrid,
    FbInfoItem,
} from '@/components/fb-detail';
import { toneWhenNonZero } from '@/lib/financial-tone';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    ConfirmationSummaryCards,
    FinancialValue,
    type ConfirmationSummaryItem,
} from '@/components/form-confirmation/confirmation-financials';
import {
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationNotice,
    ConfirmationSection,
    type ConfirmationInfoItem,
} from '@/components/form-confirmation/confirmation-layout';
import InputError from '@/components/input-error';
import { NumericInput } from '@/components/numeric-input';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { formatDisplayToday } from '@/lib/dates';
import { formatAmount, formatPercent } from '@/lib/display-format';

type Props = {
    invoice: {
        id: string;
        invoice_number: string;
        manual_invoice_number?: string | null;
        custom_invoice_type?: string | null;
        custom_invoice_details?: Record<string, string | number | null> | null;
        remark?: string | null;
        status: string;
        payment_status: string;
        invoice_date: string | null;
        due_date?: string | null;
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
        supply_type?: string | null;
        tax_liability?: string | null;
        invoice_total: string | null;
        additional_charges_total?: string | null;
        invoice_deductions_total?: string | null;
        tds_basis_freight?: string | null;
        amount_received: string | null;
        customer_tds_amount: string | null;
        deduction_total?: string | null;
        settled_total?: string | null;
        balance_due: string | null;
        partload_invoice_only?: boolean;
        cancellation_remark: string | null;
        invoice_charges?: Array<{
            id?: string;
            charge_type: string;
            description: string;
            amount: string;
            tax_treatment?: string;
        }>;
        invoice_deductions?: Array<{
            id?: string;
            description: string;
            amount: string;
            tax_treatment: string;
        }>;
        lines: Array<{
            id: string;
            lr_number: string;
            memo_number: string | null;
            pod_number: string | null;
            freight_amount: string | null;
            charges_amount: string | null;
            shortage_damage_amount: string | null;
            line_total: string | null;
        }>;
        payments: Array<{
            id: string;
            receipt_number?: string | null;
            payment_date: string | null;
            payment_mode: string | null;
            amount_received: string | null;
            tds_amount: string | null;
            deduction_amount: string | null;
            deduction_reason?: string | null;
            reference_number: string | null;
            remark: string | null;
            print_url?: string;
            reverse_url?: string;
        }>;
    };
    permissions: {
        can_edit?: boolean;
        can_delete?: boolean;
        can_cancel: boolean;
        can_record_payment: boolean;
        can_reverse_payment?: boolean;
        can_print?: boolean;
        can_view_freight: boolean;
    };
    bankCashAccounts: Array<{ id: string; label: string }>;
    urls: {
        index: string;
        edit?: string | null;
        destroy?: string | null;
        cancel: string | null;
        payment: string | null;
        print?: string | null;
    };
    communication?: DocumentCommunicationSummary | null;
    is_archived?: boolean;
    archived_info?: ArchivedRecordInfo | null;
};

export default function BrokerInvoiceShow({
    invoice,
    permissions,
    bankCashAccounts,
    urls,
    communication = null,
    is_archived = false,
    archived_info = null,
}: Props) {
    const cancelled = invoice.status === 'cancelled';
    const [tab, setTab] = useState('lines');
    const balanceNumber = Number(invoice.balance_due ?? NaN);
    const balanceDueFlag = Number.isFinite(balanceNumber) && balanceNumber > 0;
    const cleared = Number.isFinite(balanceNumber) && balanceNumber <= 0;
    const destroyUrl = urls.destroy ?? null;
    const [removal, setRemoval] = useState<{
        action: 'cancel' | 'delete';
        url: string;
    } | null>(null);

    return (
        <>
            <Head title={`Invoice ${invoice.invoice_number}`} />
            <FbDetailPage title={`Invoice ${invoice.invoice_number}`}>
                {is_archived ? (
                    <ArchivedRecordBanner
                        info={archived_info}
                        backHref={urls.index}
                        backLabel="Back to Archived Invoices"
                        recordLabel="invoice"
                        className="mb-3"
                    />
                ) : null}

                {invoice.cancellation_remark ? (
                    <div
                        className="mb-3 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-900"
                        role="alert"
                    >
                        <strong>Cancelled invoice</strong>
                        <div className="text-xs">
                            {invoice.cancellation_remark}
                        </div>
                    </div>
                ) : null}

                <FbDetailLayout
                    main={
                        <>
                            <FbDetailCard
                                title={`Customer Invoice (${invoice.invoice_number})`}
                                badges={
                                    <>
                                        <WorkspaceStatusBadge
                                            status={invoice.status}
                                        />
                                        <WorkspaceStatusBadge
                                            status={invoice.payment_status}
                                        />
                                    </>
                                }
                                actions={
                                    <>
                                        <AppIconAction
                                            icon={ArrowLeft}
                                            label={
                                                is_archived
                                                    ? 'Back to Archived Invoices'
                                                    : 'All invoices'
                                            }
                                            href={urls.index}
                                            variant="outline"
                                            size="sm"
                                        />
                                        {permissions.can_edit && urls.edit ? (
                                            <Button
                                                asChild
                                                variant="outline"
                                                size="sm"
                                            >
                                                <Link href={urls.edit}>
                                                    Edit invoice
                                                </Link>
                                            </Button>
                                        ) : null}
                                        {permissions.can_print && urls.print ? (
                                            <Button
                                                asChild
                                                variant="info"
                                                size="sm"
                                            >
                                                <Link href={urls.print}>
                                                    Print / Preview
                                                </Link>
                                            </Button>
                                        ) : null}
                                        {permissions.can_record_payment &&
                                        !cancelled &&
                                        Number(invoice.balance_due ?? 0) > 0 ? (
                                            <Button
                                                type="button"
                                                size="sm"
                                                className="bg-[#2D8CFF] text-white hover:bg-[#2573d9]"
                                                onClick={() => {
                                                    setTab('payments');
                                                    window.requestAnimationFrame(
                                                        () => {
                                                            document
                                                                .getElementById(
                                                                    'broker-invoice-payment-form',
                                                                )
                                                                ?.scrollIntoView(
                                                                    {
                                                                        behavior:
                                                                            'smooth',
                                                                        block: 'start',
                                                                    },
                                                                );
                                                        },
                                                    );
                                                }}
                                            >
                                                Receive Payment
                                            </Button>
                                        ) : null}
                                    </>
                                }
                            >
                                <FbInfoGrid>
                                    <FbInfoItem
                                        label="Customer"
                                        value={invoice.billing_customer_name}
                                        accent
                                    />
                                    <FbInfoItem
                                        label="Manual invoice #"
                                        value={invoice.manual_invoice_number}
                                    />
                                    <FbInfoItem
                                        label="Invoice date"
                                        value={invoice.invoice_date}
                                    />
                                    <FbInfoItem
                                        label="Due date"
                                        value={
                                            invoice.effective_due_date ??
                                            invoice.due_date ??
                                            null
                                        }
                                    />
                                </FbInfoGrid>
                            </FbDetailCard>

                            {invoice.custom_invoice_type ? (
                                <FbDetailCard title="Custom invoice details">
                                    <FbInfoGrid>
                                        <FbInfoItem
                                            label="Type"
                                            value={
                                                invoice.custom_invoice_type ===
                                                'rate_difference'
                                                    ? 'Rate Difference'
                                                    : 'Shortage / Damage'
                                            }
                                        />
                                        {invoice.custom_invoice_details
                                            ?.lr_number ? (
                                            <FbInfoItem
                                                label="LR No."
                                                value={String(
                                                    invoice
                                                        .custom_invoice_details
                                                        .lr_number,
                                                )}
                                            />
                                        ) : null}
                                        {invoice.custom_invoice_details
                                            ?.portal_rate ? (
                                            <FbInfoItem
                                                label="Portal Rate"
                                                value={String(
                                                    invoice
                                                        .custom_invoice_details
                                                        .portal_rate,
                                                )}
                                            />
                                        ) : null}
                                        {invoice.custom_invoice_details
                                            ?.diff ? (
                                            <FbInfoItem
                                                label="Diff"
                                                value={String(
                                                    invoice
                                                        .custom_invoice_details
                                                        .diff,
                                                )}
                                            />
                                        ) : null}
                                        {invoice.custom_invoice_details
                                            ?.damage_qty ? (
                                            <FbInfoItem
                                                label="Damage Qty"
                                                value={String(
                                                    invoice
                                                        .custom_invoice_details
                                                        .damage_qty,
                                                )}
                                            />
                                        ) : null}
                                        {invoice.custom_invoice_details
                                            ?.damage_rate ? (
                                            <FbInfoItem
                                                label="Damage Rate"
                                                value={String(
                                                    invoice
                                                        .custom_invoice_details
                                                        .damage_rate,
                                                )}
                                            />
                                        ) : null}
                                        {invoice.custom_invoice_details
                                            ?.shortage_qty ? (
                                            <FbInfoItem
                                                label="Shortage Qty"
                                                value={String(
                                                    invoice
                                                        .custom_invoice_details
                                                        .shortage_qty,
                                                )}
                                            />
                                        ) : null}
                                        {invoice.remark ? (
                                            <FbInfoItem
                                                label="Remark"
                                                value={invoice.remark}
                                                full
                                            />
                                        ) : null}
                                    </FbInfoGrid>
                                </FbDetailCard>
                            ) : null}

                            <FbDetailCard title="Tax Breakup">
                                <FbInfoGrid>
                                    {Number(
                                        invoice.additional_charges_total ?? 0,
                                    ) > 0 ? (
                                        <FbInfoItem
                                            label="Invoice Charges"
                                            value={formatAmount(
                                                invoice.additional_charges_total ??
                                                    '0.00',
                                            )}
                                        />
                                    ) : null}
                                    {Number(
                                        invoice.invoice_deductions_total ?? 0,
                                    ) > 0 ? (
                                        <FbInfoItem
                                            label="Invoice Deductions / Discounts"
                                            value={`-${formatAmount(
                                                invoice.invoice_deductions_total ??
                                                    '0.00',
                                            )}`}
                                        />
                                    ) : null}
                                    <FbInfoItem
                                        label="Base Amount (Taxable)"
                                        value={formatAmount(
                                            invoice.taxable_total,
                                        )}
                                    />
                                    <FbInfoItem
                                        label={`CGST${invoice.cgst_rate ? ` (${formatPercent(invoice.cgst_rate)})` : ''}`}
                                        value={formatAmount(
                                            invoice.cgst_amount ?? '0.00',
                                        )}
                                    />
                                    <FbInfoItem
                                        label={`SGST${invoice.sgst_rate ? ` (${formatPercent(invoice.sgst_rate)})` : ''}`}
                                        value={formatAmount(
                                            invoice.sgst_amount ?? '0.00',
                                        )}
                                    />
                                    <FbInfoItem
                                        label={`IGST${invoice.igst_rate ? ` (${formatPercent(invoice.igst_rate)})` : ''}`}
                                        value={formatAmount(
                                            invoice.igst_amount ?? '0.00',
                                        )}
                                    />
                                    <FbInfoItem
                                        label="Total GST"
                                        value={formatAmount(invoice.gst_amount)}
                                    />
                                    <FbInfoItem
                                        label="Net Amount (After GST)"
                                        value={formatAmount(
                                            invoice.invoice_total,
                                        )}
                                        accent
                                    />
                                </FbInfoGrid>
                            </FbDetailCard>

                            {(invoice.invoice_charges?.length ?? 0) > 0 ||
                            (invoice.invoice_deductions?.length ?? 0) > 0 ? (
                                <FbDetailCard title="Invoice Charges & Deductions">
                                    <div className="space-y-3 px-4 py-3 text-sm">
                                        {(invoice.invoice_charges?.length ??
                                            0) > 0 ? (
                                            <div>
                                                <p className="mb-1 text-xs font-semibold text-muted-foreground uppercase">
                                                    Add-on Charges
                                                </p>
                                                <div className="divide-y divide-border/60 rounded-md border">
                                                    {invoice.invoice_charges?.map(
                                                        (charge, idx) => (
                                                            <div
                                                                key={
                                                                    charge.id ??
                                                                    idx
                                                                }
                                                                className="flex items-center justify-between gap-2 px-3 py-1.5"
                                                            >
                                                                <span>
                                                                    {
                                                                        charge.description
                                                                    }{' '}
                                                                    <span className="text-xs text-muted-foreground">
                                                                        (
                                                                        {
                                                                            charge.charge_type
                                                                        }
                                                                        {' · '}
                                                                        {charge.tax_treatment ===
                                                                        'non_taxable'
                                                                            ? 'After GST'
                                                                            : 'Before GST'}
                                                                        )
                                                                    </span>
                                                                </span>
                                                                <span className="font-medium tabular-nums">
                                                                    {formatAmount(
                                                                        charge.amount,
                                                                    )}
                                                                </span>
                                                            </div>
                                                        ),
                                                    )}
                                                </div>
                                            </div>
                                        ) : null}
                                        {(invoice.invoice_deductions?.length ??
                                            0) > 0 ? (
                                            <div>
                                                <p className="mb-1 text-xs font-semibold text-muted-foreground uppercase">
                                                    Deductions / Discounts
                                                </p>
                                                <div className="divide-y divide-border/60 rounded-md border">
                                                    {invoice.invoice_deductions?.map(
                                                        (deduction, idx) => (
                                                            <div
                                                                key={
                                                                    deduction.id ??
                                                                    idx
                                                                }
                                                                className="flex items-center justify-between gap-2 px-3 py-1.5"
                                                            >
                                                                <span>
                                                                    {
                                                                        deduction.description
                                                                    }{' '}
                                                                    <span className="text-xs text-muted-foreground">
                                                                        (
                                                                        {deduction.tax_treatment ===
                                                                        'non_taxable'
                                                                            ? 'After GST'
                                                                            : 'Before GST'}
                                                                        )
                                                                    </span>
                                                                </span>
                                                                <span className="font-medium text-destructive tabular-nums">
                                                                    -
                                                                    {formatAmount(
                                                                        deduction.amount,
                                                                    )}
                                                                </span>
                                                            </div>
                                                        ),
                                                    )}
                                                </div>
                                            </div>
                                        ) : null}
                                    </div>
                                </FbDetailCard>
                            ) : null}

                            <DetailTabs
                                tabs={[
                                    {
                                        id: 'lines',
                                        label: 'LR lines',
                                        count: invoice.lines.length,
                                    },
                                    {
                                        id: 'payments',
                                        label: 'Payments',
                                        count: invoice.payments.length,
                                    },
                                ]}
                                activeId={tab}
                                onChange={setTab}
                            >
                                <DetailTabPanel id="lines" activeId={tab}>
                                    <FbCompactTable
                                        title="Invoice lines"
                                        count={invoice.lines.length}
                                        headers={[
                                            'LR',
                                            invoice.partload_invoice_only
                                                ? 'Reference'
                                                : 'Memo',
                                            'Line total',
                                        ]}
                                        empty="No LR lines on this invoice."
                                    >
                                        {invoice.lines.map((line) => (
                                            <tr key={line.id}>
                                                <td className="px-3 py-2">
                                                    {line.lr_number}
                                                </td>
                                                <td className="px-3 py-2">
                                                    {line.memo_number ?? '—'}
                                                </td>
                                                <td className="px-3 py-2 text-right tabular-nums">
                                                    {formatAmount(
                                                        line.line_total,
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </FbCompactTable>
                                </DetailTabPanel>
                                <DetailTabPanel id="payments" activeId={tab}>
                                    <PaymentsPanel
                                        invoice={invoice}
                                        permissions={permissions}
                                        bankCashAccounts={bankCashAccounts}
                                        urls={urls}
                                        cancelled={cancelled}
                                    />
                                </DetailTabPanel>
                            </DetailTabs>

                            {(permissions.can_cancel && urls.cancel) ||
                            (permissions.can_delete && destroyUrl) ? (
                                <FbDetailCard title="Invoice actions">
                                    <div className="flex flex-wrap gap-2 px-4 py-3">
                                        {permissions.can_cancel &&
                                        urls.cancel ? (
                                            <Button
                                                type="button"
                                                variant="destructive"
                                                onClick={() =>
                                                    setRemoval({
                                                        action: 'cancel',
                                                        url: urls.cancel!,
                                                    })
                                                }
                                            >
                                                Cancel Invoice
                                            </Button>
                                        ) : null}
                                        {permissions.can_delete &&
                                        destroyUrl ? (
                                            <Button
                                                type="button"
                                                variant="destructive"
                                                onClick={() =>
                                                    setRemoval({
                                                        action: 'delete',
                                                        url: destroyUrl,
                                                    })
                                                }
                                            >
                                                Delete Invoice
                                            </Button>
                                        ) : null}
                                    </div>
                                </FbDetailCard>
                            ) : null}
                        </>
                    }
                    side={
                        <FbFinancialSummary
                            balanceDue={balanceDueFlag}
                            cleared={cleared}
                            trAmount={formatAmount(invoice.invoice_total)}
                            deductions={formatAmount(
                                invoice.customer_tds_amount,
                            )}
                            balance={formatAmount(invoice.balance_due)}
                            rows={[
                                {
                                    label: 'Received',
                                    value: formatAmount(
                                        invoice.amount_received,
                                    ),
                                    tone: toneWhenNonZero(
                                        invoice.amount_received,
                                        'positive',
                                    ),
                                },
                                {
                                    label: 'Customer TDS',
                                    value: formatAmount(
                                        invoice.customer_tds_amount,
                                    ),
                                    tone: toneWhenNonZero(
                                        invoice.customer_tds_amount,
                                        'warning',
                                    ),
                                },
                                {
                                    label: 'Taxable',
                                    value: formatAmount(invoice.taxable_total),
                                },
                                {
                                    label: 'GST',
                                    value: formatAmount(invoice.gst_amount),
                                    tone: 'info',
                                },
                            ]}
                        />
                    }
                />
                <div className="mt-4">
                    <DocumentCommunicationPanel communication={communication} />
                </div>
            </FbDetailPage>
            {removal ? (
                <InvoiceRemovalDialog
                    action={removal.action}
                    invoice={invoice}
                    url={removal.url}
                    onClose={() => setRemoval(null)}
                />
            ) : null}
        </>
    );
}

function invoiceIdentification(
    invoice: Props['invoice'],
): ConfirmationInfoItem[] {
    return [
        { label: 'Invoice No.', value: invoice.invoice_number },
        {
            label: 'Manual Invoice No.',
            value: invoice.manual_invoice_number ?? null,
        },
        { label: 'Invoice Date', value: invoice.invoice_date },
        { label: 'Billing Customer', value: invoice.billing_customer_name },
        {
            label: 'Bilties',
            value:
                invoice.lines.length > 0
                    ? invoice.lines.map((line) => line.lr_number).join(', ')
                    : null,
        },
        {
            label: 'Invoice Total',
            value:
                invoice.invoice_total === null ? null : (
                    <FinancialValue
                        value={invoice.invoice_total}
                        role="total"
                    />
                ),
        },
    ];
}

/** Cancel / Delete customer invoice with the mandatory remark (Rules §49). */
function InvoiceRemovalDialog({
    action,
    invoice,
    url,
    onClose,
}: {
    action: 'cancel' | 'delete';
    invoice: Props['invoice'];
    url: string;
    onClose: () => void;
}) {
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const remarkField =
        action === 'cancel' ? 'cancellation_remark' : 'delete_remark';
    const remarkError = errors[remarkField] ?? null;
    const otherErrors = Object.entries(errors)
        .filter(([key]) => key !== remarkField)
        .map(([, message]) => message);
    const hasReceipts = invoice.payments.length > 0;

    const confirm = (remark?: string) => {
        const options = {
            preserveScroll: true,
            onStart: () => {
                setProcessing(true);
                setErrors({});
            },
            onSuccess: onClose,
            onError: (visitErrors: Record<string, string>) =>
                setErrors(visitErrors),
            onFinish: () => setProcessing(false),
        };
        const data = { [remarkField]: remark ?? '' };
        if (action === 'cancel') {
            router.post(url, data, options);
        } else {
            router.delete(url, { ...options, data });
        }
    };

    return (
        <ConfirmationDialog
            open
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
            tone={action}
            size="medium"
            title={`${action === 'cancel' ? 'Cancel' : 'Delete'} Invoice ${invoice.invoice_number}?`}
            processing={processing}
            reason={{
                label:
                    action === 'cancel'
                        ? 'Cancellation remark'
                        : 'Delete remark',
                placeholder: 'Reason recorded in the audit history',
                error: remarkError,
            }}
            error={
                otherErrors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The invoice"
                        errors={[...new Set(otherErrors)]}
                    />
                ) : undefined
            }
            confirmDisabled={hasReceipts}
            onConfirm={confirm}
        >
            <ConfirmationSection
                title="Invoice"
                icon={FileText}
                tone="destructive"
            >
                <ConfirmationInfoGrid
                    columns={3}
                    items={invoiceIdentification(invoice)}
                />
            </ConfirmationSection>
            <ConfirmationNotice
                tone="danger"
                title="What happens next"
                testId="invoice-removal-consequences"
                items={[
                    action === 'cancel'
                        ? 'The invoice status changes to Cancelled and it stops counting towards customer outstanding.'
                        : 'The invoice is removed from the register; the audit history keeps the record and remark.',
                    'Its Bilties become available for billing on a new invoice.',
                    ...(action === 'delete'
                        ? ['Only the latest invoice in scope can be deleted.']
                        : []),
                    ...(hasReceipts
                        ? [
                              'This invoice has recorded customer receipts, so it cannot be cancelled or deleted.',
                          ]
                        : []),
                ]}
            />
        </ConfirmationDialog>
    );
}

function PaymentsPanel({
    invoice,
    permissions,
    bankCashAccounts,
    urls,
    cancelled,
}: {
    invoice: Props['invoice'];
    permissions: Props['permissions'];
    bankCashAccounts: Props['bankCashAccounts'];
    urls: Props['urls'];
    cancelled: boolean;
}) {
    const submitAllowed = useRef(false);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);
    const [submitting, setSubmitting] = useState(false);
    const [receipt, setReceipt] = useState<ReceiptReview | null>(null);
    const [reverseTarget, setReverseTarget] = useState<
        Props['invoice']['payments'][number] | null
    >(null);
    const [reversalRemark, setReversalRemark] = useState('');
    const [reversing, setReversing] = useState(false);
    const [reversalError, setReversalError] = useState<string | null>(null);

    const todayIso = new Date().toLocaleDateString('en-CA');
    const tdsBasis = Number(
        invoice.tds_basis_freight ?? invoice.taxable_total ?? 0,
    );
    const remainingBalance = Number(invoice.balance_due ?? 0);
    const balanceKey = invoice.balance_due ?? '0';
    const paymentCount = invoice.payments.length;
    const previousBalanceKey = useRef(balanceKey);
    const previousPaymentCount = useRef(paymentCount);

    const [amountReceived, setAmountReceived] = useState(
        () => invoice.balance_due ?? '',
    );
    const [tdsAmount, setTdsAmount] = useState('0');
    const [deductionAmount, setDeductionAmount] = useState('0');

    const closePaymentConfirmation = () => {
        setConfirmOpen(false);
        setReceipt(null);
        setConfirmErrors([]);
        setSubmitting(false);
        submitAllowed.current = false;
    };

    // Form remounts when balance_due changes (key below), which drops Inertia
    // Form callbacks. Close only after a confirmed payment landed (new receipt
    // row and/or reduced balance) — not on incidental remounts.
    useEffect(() => {
        const balanceChanged = previousBalanceKey.current !== balanceKey;
        const paymentAdded = paymentCount > previousPaymentCount.current;

        previousBalanceKey.current = balanceKey;
        previousPaymentCount.current = paymentCount;

        if (!balanceChanged && !paymentAdded) {
            return;
        }

        if (paymentAdded || balanceChanged) {
            closePaymentConfirmation();
            setAmountReceived(invoice.balance_due ?? '');
            setTdsAmount('0');
            setDeductionAmount('0');
        }
    }, [balanceKey, paymentCount, invoice.balance_due]);

    const applyTdsPercent = (percent: number) => {
        const computedTds = Math.round(tdsBasis * (percent / 100) * 100) / 100;
        const formattedTds = computedTds.toFixed(2);
        setTdsAmount(formattedTds);
        const ded = Number(deductionAmount || 0);
        const net = Math.max(
            0,
            Math.round((remainingBalance - computedTds - ded) * 100) / 100,
        );
        setAmountReceived(net.toFixed(2));
    };

    const fillNetAmount = () => {
        const tds = Number(tdsAmount || 0);
        const ded = Number(deductionAmount || 0);
        const net = Math.max(
            0,
            Math.round((remainingBalance - tds - ded) * 100) / 100,
        );
        setAmountReceived(net.toFixed(2));
    };

    const submitReversal = () => {
        if (!reverseTarget?.reverse_url) {
            return;
        }
        if (reversalRemark.trim() === '') {
            setReversalError('Reversal reason is required.');
            return;
        }
        setReversing(true);
        setReversalError(null);
        router.post(
            reverseTarget.reverse_url,
            { reversal_remark: reversalRemark.trim() },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setReverseTarget(null);
                    setReversalRemark('');
                },
                onError: (errs) => {
                    setReversalError(
                        errs.reversal_remark ?? 'Unable to reverse payment.',
                    );
                },
                onFinish: () => setReversing(false),
            },
        );
    };

    const openConfirmation = (form: HTMLFormElement) => {
        const data = new FormData(form);
        const read = (key: string, fallback: string): string => {
            const value = data.get(key);
            return typeof value === 'string' ? value : fallback;
        };
        const amount = (key: string): number => Number(read(key, '0') || 0);
        setReceipt({
            received: amount('amount_received'),
            tds: amount('tds_amount'),
            deduction: amount('deduction_amount'),
            deductionReason: read('deduction_reason', '').trim(),
            mode: read('payment_mode', '').trim(),
            account:
                bankCashAccounts.find(
                    (account) =>
                        account.id === read('bank_cash_account_id', ''),
                )?.label ?? '',
            reference: read('reference', '').trim(),
        });
        setConfirmErrors([]);
        setConfirmOpen(true);
    };

    return (
        <div className="space-y-6">
            <div className="overflow-x-auto rounded-lg border border-border">
                <table className="min-w-full text-sm">
                    <thead className="bg-muted/50 text-left text-xs text-muted-foreground uppercase">
                        <tr>
                            <th className="px-3 py-2">Receipt No.</th>
                            <th className="px-3 py-2">Date</th>
                            <th className="px-3 py-2">Mode</th>
                            <th className="px-3 py-2">Received</th>
                            <th className="px-3 py-2">TDS</th>
                            <th className="px-3 py-2">Deduction</th>
                            <th className="px-3 py-2">Reference</th>
                            <th className="px-3 py-2 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        {invoice.payments.length === 0 ? (
                            <tr>
                                <td
                                    colSpan={8}
                                    className="px-3 py-6 text-center text-muted-foreground"
                                >
                                    No payments recorded.
                                </td>
                            </tr>
                        ) : (
                            invoice.payments.map((p) => (
                                <tr
                                    key={p.id}
                                    className="border-t border-border"
                                >
                                    <td className="px-3 py-2 font-medium">
                                        {p.receipt_number ?? '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        {p.payment_date ?? '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        {p.payment_mode ?? '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        {formatAmount(p.amount_received)}
                                    </td>
                                    <td className="px-3 py-2">
                                        {formatAmount(p.tds_amount)}
                                    </td>
                                    <td className="px-3 py-2">
                                        {formatAmount(
                                            p.deduction_amount ?? '0.00',
                                        )}
                                        {p.deduction_reason
                                            ? ` (${p.deduction_reason})`
                                            : ''}
                                    </td>
                                    <td className="px-3 py-2">
                                        {p.reference_number ?? '—'}
                                    </td>
                                    <td className="px-3 py-2 text-right">
                                        <div className="inline-flex items-center gap-1">
                                            {p.print_url ? (
                                                <Button
                                                    asChild
                                                    variant="ghost"
                                                    size="sm"
                                                    className="h-7 px-2 text-xs"
                                                >
                                                    <Link href={p.print_url}>
                                                        <Printer className="mr-1 size-3.5" />
                                                        Receipt
                                                    </Link>
                                                </Button>
                                            ) : null}
                                            {permissions.can_reverse_payment &&
                                            !cancelled &&
                                            p.reverse_url ? (
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="sm"
                                                    className="h-7 px-2 text-xs text-red-600 hover:bg-red-50 hover:text-red-700"
                                                    onClick={() => {
                                                        setReversalRemark('');
                                                        setReversalError(null);
                                                        setReverseTarget(p);
                                                    }}
                                                >
                                                    <RotateCcw className="mr-1 size-3.5" />
                                                    Reverse
                                                </Button>
                                            ) : null}
                                        </div>
                                    </td>
                                </tr>
                            ))
                        )}
                    </tbody>
                </table>
            </div>

            {permissions.can_record_payment && !cancelled && urls.payment && (
                <Form
                    key={invoice.balance_due ?? '0'}
                    id="broker-invoice-payment-form"
                    action={urls.payment}
                    method="post"
                    className="grid max-w-xl gap-3 rounded-lg border border-border p-4"
                    onStart={() => setSubmitting(true)}
                    onFinish={() => setSubmitting(false)}
                    onSuccess={() => {
                        closePaymentConfirmation();
                    }}
                    onError={(errors) => {
                        setSubmitting(false);
                        setConfirmErrors([...new Set(Object.values(errors))]);
                    }}
                    onBefore={() => {
                        if (!submitAllowed.current) {
                            openConfirmation(
                                document.getElementById(
                                    'broker-invoice-payment-form',
                                ) as HTMLFormElement,
                            );
                            return false;
                        }
                        submitAllowed.current = false;
                        return true;
                    }}
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="flex items-center justify-between">
                                <h3 className="text-sm font-semibold">
                                    Receive Payment
                                </h3>
                                <span className="text-xs font-medium text-muted-foreground">
                                    Remaining Balance:{' '}
                                    {formatAmount(
                                        invoice.balance_due ?? '0.00',
                                    )}
                                </span>
                            </div>
                            <div className="space-y-1.5">
                                <div className="flex items-center justify-between gap-2">
                                    <Label htmlFor="amount_received" required>
                                        Amount received
                                    </Label>
                                    <button
                                        type="button"
                                        onClick={fillNetAmount}
                                        className="text-xs font-medium text-[#2D8CFF] hover:underline"
                                    >
                                        Fill Net
                                    </button>
                                </div>
                                <NumericInput
                                    id="amount_received"
                                    name="amount_received"
                                    decimals={2}
                                    min={0}
                                    required
                                    value={amountReceived}
                                    onChange={setAmountReceived}
                                    className="h-auto px-2 py-1.5 text-sm"
                                />
                                <InputError message={errors.amount_received} />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="payment_date">
                                    Payment date
                                </Label>
                                <input
                                    id="payment_date"
                                    name="payment_date"
                                    type="date"
                                    defaultValue={todayIso}
                                    className="w-full rounded-md border border-border px-2 py-1.5 text-sm"
                                />
                                <InputError message={errors.payment_date} />
                            </div>
                            <div className="space-y-1.5">
                                <div className="flex items-center justify-between gap-2">
                                    <Label htmlFor="tds_amount">
                                        Customer TDS
                                    </Label>
                                    <div className="flex items-center gap-1.5 text-xs">
                                        <button
                                            type="button"
                                            onClick={() => applyTdsPercent(1)}
                                            className="rounded border border-border px-1.5 py-0.5 font-medium hover:bg-muted"
                                        >
                                            1%
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => applyTdsPercent(2)}
                                            className="rounded border border-border px-1.5 py-0.5 font-medium hover:bg-muted"
                                        >
                                            2%
                                        </button>
                                    </div>
                                </div>
                                <NumericInput
                                    id="tds_amount"
                                    name="tds_amount"
                                    decimals={2}
                                    min={0}
                                    value={tdsAmount}
                                    onChange={setTdsAmount}
                                    className="h-auto px-2 py-1.5 text-sm"
                                />
                                <InputError message={errors.tds_amount} />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="deduction_amount">
                                    Deduction
                                </Label>
                                <NumericInput
                                    id="deduction_amount"
                                    name="deduction_amount"
                                    decimals={2}
                                    min={0}
                                    value={deductionAmount}
                                    onChange={setDeductionAmount}
                                    className="h-auto px-2 py-1.5 text-sm"
                                />
                                <InputError message={errors.deduction_amount} />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="deduction_reason">
                                    Deduction reason
                                </Label>
                                <input
                                    id="deduction_reason"
                                    name="deduction_reason"
                                    className="w-full rounded-md border border-border px-2 py-1.5 text-sm"
                                />
                                <InputError message={errors.deduction_reason} />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="payment_mode">
                                    Payment mode
                                </Label>
                                <input
                                    id="payment_mode"
                                    name="payment_mode"
                                    className="w-full rounded-md border border-border px-2 py-1.5 text-sm"
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="bank_cash_account_id">
                                    Bank / cash account
                                </Label>
                                <select
                                    id="bank_cash_account_id"
                                    name="bank_cash_account_id"
                                    className="w-full rounded-md border border-border px-2 py-1.5 text-sm"
                                >
                                    <option value="">Optional</option>
                                    {bankCashAccounts.map((a) => (
                                        <option key={a.id} value={a.id}>
                                            {a.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="reference">Reference</Label>
                                <input
                                    id="reference"
                                    name="reference"
                                    className="w-full rounded-md border border-border px-2 py-1.5 text-sm"
                                />
                            </div>
                            <Button
                                type="submit"
                                disabled={processing}
                                className="bg-[#2D8CFF] text-white hover:bg-[#2573d9]"
                            >
                                Receive Payment
                            </Button>
                        </>
                    )}
                </Form>
            )}

            {receipt ? (
                <ConfirmationDialog
                    open={confirmOpen}
                    onOpenChange={setConfirmOpen}
                    tone="payment"
                    size="medium"
                    title="Confirm Customer Receipt"
                    processing={submitting}
                    error={
                        confirmErrors.length > 0 ? (
                            <ConfirmationErrorSummary
                                subject="The receipt"
                                errors={confirmErrors}
                            />
                        ) : undefined
                    }
                    onConfirm={() => {
                        submitAllowed.current = true;
                        setConfirmErrors([]);
                        const formElement = document.getElementById(
                            'broker-invoice-payment-form',
                        ) as HTMLFormElement | null;
                        formElement?.requestSubmit();
                    }}
                >
                    <ConfirmationSection
                        title="Receipt"
                        icon={ReceiptText}
                        tone="financial"
                    >
                        <ConfirmationInfoGrid
                            columns={3}
                            items={[
                                {
                                    label: 'Customer',
                                    value: invoice.billing_customer_name,
                                },
                                {
                                    label: 'Invoice No.',
                                    value: invoice.invoice_number,
                                },
                                {
                                    label: 'Receipt Date',
                                    value: formatDisplayToday(),
                                },
                                {
                                    label: 'Payment Mode',
                                    value: receipt.mode || null,
                                },
                                {
                                    label: 'Account',
                                    value: receipt.account || null,
                                },
                                {
                                    label: 'Reference',
                                    value: receipt.reference || null,
                                },
                                {
                                    label: 'Deduction Reason',
                                    value: receipt.deductionReason || null,
                                },
                            ]}
                        />
                    </ConfirmationSection>
                    <ConfirmationSummaryCards
                        testId="customer-receipt-summary"
                        items={receiptSummary(invoice.balance_due, receipt)}
                    />
                </ConfirmationDialog>
            ) : null}
            {reverseTarget ? (
                <ConfirmationDialog
                    open={true}
                    onOpenChange={(open) => {
                        if (!open && !reversing) {
                            setReverseTarget(null);
                        }
                    }}
                    title={`Reverse Receipt #${reverseTarget.receipt_number ?? ''}`}
                    description="Reversing this payment will restore the invoice balance and reverse the accounting receipt voucher."
                    confirmLabel="Confirm Reversal"
                    tone="cancel"
                    processing={reversing}
                    onConfirm={submitReversal}
                >
                    <div className="space-y-3 text-sm">
                        <div className="rounded-md bg-muted/40 p-3">
                            <p>
                                Received:{' '}
                                <strong>
                                    {formatAmount(
                                        reverseTarget.amount_received,
                                    )}
                                </strong>
                            </p>
                            <p>
                                Customer TDS:{' '}
                                <strong>
                                    {formatAmount(reverseTarget.tds_amount)}
                                </strong>
                            </p>
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="reversal_remark" required>
                                Reversal reason
                            </Label>
                            <input
                                id="reversal_remark"
                                type="text"
                                value={reversalRemark}
                                onChange={(e) =>
                                    setReversalRemark(e.target.value)
                                }
                                placeholder="e.g. Cheque bounced / entered wrong account"
                                className="w-full rounded-md border border-border px-2 py-1.5 text-sm"
                            />
                            <InputError message={reversalError ?? undefined} />
                        </div>
                    </div>
                </ConfirmationDialog>
            ) : null}
        </div>
    );
}

type ReceiptReview = {
    received: number;
    tds: number;
    deduction: number;
    deductionReason: string;
    mode: string;
    account: string;
    reference: string;
};

function receiptSummary(
    balanceDue: string | null,
    receipt: ReceiptReview,
): ConfirmationSummaryItem[] {
    const outstanding = balanceDue === null ? null : Number(balanceDue);
    const items: ConfirmationSummaryItem[] = [];
    if (outstanding !== null) {
        items.push({
            label: 'Existing Outstanding',
            value: outstanding,
            role: 'outstanding',
        });
    }
    items.push({ label: 'Receipt', value: receipt.received, role: 'payment' });
    if (receipt.tds > 0) {
        items.push({
            label: 'Customer TDS',
            value: receipt.tds,
            role: 'deduction',
        });
    }
    if (receipt.deduction > 0) {
        items.push({
            label: 'Deduction',
            value: receipt.deduction,
            role: 'deduction',
        });
    }
    if (outstanding !== null) {
        items.push({
            label: 'Remaining Outstanding',
            value:
                outstanding -
                receipt.received -
                receipt.tds -
                receipt.deduction,
            role: 'outstanding',
        });
    }

    return items;
}
