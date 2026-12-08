import { Form, Head, router, usePage } from '@inertiajs/react';
import { ArrowLeft, Banknote, FileText, Pencil, Printer } from 'lucide-react';
import { useRef, useState } from 'react';
import {
    moneyToPaise,
    TripInvoicePaymentConfirmationDialog,
    type TripInvoicePaymentReview,
} from '@/components/invoices/trip/trip-invoice-payment-confirmation-dialog';
import { AppIconAction } from '@/components/app-icon-action';
import { DocumentCommunicationPanel } from '@/components/communications/document-communication-panel';
import type { DocumentCommunicationSummary } from '@/components/communications/types';
import { DetailTabPanel, DetailTabs } from '@/components/detail-tabs';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import { FinancialValue } from '@/components/form-confirmation/confirmation-financials';
import {
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationNotice,
    ConfirmationSection,
} from '@/components/form-confirmation/confirmation-layout';
import { FormSection } from '@/components/form-section';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { MetricCard } from '@/components/ui/metric-card';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount, formatPercent } from '@/lib/display-format';

type Props = {
    invoice: {
        id: string;
        invoice_number: string;
        invoice_date: string | null;
        payment_status: string;
        balance_due: string;
        invoice_total: string;
        base_freight_total: string;
        additional_charges_total: string;
        gst_amount: string;
        invoice_tds_rate_percent: string;
        tds_basis_freight: string;
        billing_customer: { name: string } | null;
        lines: Array<{ lr_number: string | null; base_freight: string }>;
        charges: Array<{
            charge_type: string;
            description: string;
            amount: string;
        }>;
        payments: Array<{
            id?: string;
            payment_date: string | null;
            amount_received: string;
            tds_amount: string;
            shortage_damage?: string | null;
            discount?: string | null;
            discount_reason?: string | null;
            settlement_amount: string;
            reference?: string | null;
            payment_mode?: string | null;
            print_url?: string | null;
        }>;
    };
    permissions: {
        can_cancel: boolean;
        can_delete: boolean;
        can_print: boolean;
        can_record_payment: boolean;
        can_edit_charges: boolean;
        can_view_freight: boolean;
    };
    paymentModes: Array<{ id: string; name: string }>;
    sampleBanner?: string | null;
    communication?: DocumentCommunicationSummary | null;
};

function moneyLabel(
    value: string | null | undefined,
    mayView: boolean,
): string {
    if (!mayView || value === null || value === undefined) {
        return '—';
    }

    return formatAmount(value);
}

export default function TripInvoiceShow({
    invoice,
    permissions,
    paymentModes,
    sampleBanner,
    communication = null,
}: Props) {
    const { errors } = usePage<{ errors?: Record<string, string> }>().props;
    const [showPayment, setShowPayment] = useState(false);
    const [tab, setTab] = useState('overview');
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);
    const [paymentReview, setPaymentReview] =
        useState<TripInvoicePaymentReview | null>(null);
    const [deleteOpen, setDeleteOpen] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const [deleteErrors, setDeleteErrors] = useState<Record<string, string>>(
        {},
    );
    const submitAllowed = useRef(false);
    const mayViewFreight = permissions.can_view_freight;

    const lineCount =
        invoice.lines.length + (invoice.charges.length > 0 ? 1 : 0);

    const openPaymentConfirmation = (form: HTMLFormElement) => {
        const data = new FormData(form);
        const read = (key: string): string => {
            const value = data.get(key);

            return typeof value === 'string' ? value.trim() : '';
        };
        const modeId = read('payment_mode_id');
        const fillNet = data.get('fill_net') === '1';
        const outstandingPaise = moneyToPaise(invoice.balance_due);
        const tdsPaise = moneyToPaise(read('tds_amount'));
        const shortagePaise = moneyToPaise(read('shortage_damage'));
        const discountPaise = moneyToPaise(read('discount'));
        const nonCashPaise = tdsPaise + shortagePaise + discountPaise;
        const receivedPaise = fillNet
            ? Math.max(0, outstandingPaise - nonCashPaise)
            : moneyToPaise(read('amount_received'));

        setPaymentReview({
            invoiceNumber: invoice.invoice_number,
            customer: invoice.billing_customer?.name ?? null,
            paymentDate: read('payment_date') || null,
            mode: paymentModes.find((mode) => mode.id === modeId)?.name ?? null,
            reference: read('reference') || null,
            receivedPaise,
            tdsPaise,
            shortagePaise,
            discountPaise,
            discountReason: read('discount_reason') || null,
            outstandingPaise,
        });
        setConfirmErrors([]);
        setConfirmOpen(true);
    };

    return (
        <>
            <Head title={`Invoice ${invoice.invoice_number}`} />
            <PageShell
                title={`Invoice ${invoice.invoice_number}`}
                description="OwnFleet billing, TDS, and payment settlement."
                actions={
                    <>
                        <AppIconAction
                            icon={ArrowLeft}
                            label="Back to invoices"
                            href="/trip-invoices"
                            variant="outline"
                        />
                        {permissions.can_print ? (
                            <AppIconAction
                                icon={Printer}
                                label="Print invoice"
                                href={`/trip-invoices/${invoice.id}/print`}
                                variant="secondary"
                            />
                        ) : null}
                        {permissions.can_edit_charges ? (
                            <AppIconAction
                                icon={Pencil}
                                label="Edit charges"
                                href={`/trip-invoices/${invoice.id}/edit-charges`}
                                variant="warning"
                            />
                        ) : null}
                    </>
                }
            >
                {sampleBanner ? (
                    <p className="rounded-xl border border-[#FFC107]/40 bg-[#FFC107]/15 px-4 py-3 text-sm text-[#8a6a00]">
                        {sampleBanner}
                    </p>
                ) : null}

                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <MetricCard
                        label="Invoice total"
                        value={moneyLabel(
                            invoice.invoice_total,
                            mayViewFreight,
                        )}
                        tone="blue"
                    />
                    <MetricCard
                        label="Balance due"
                        value={moneyLabel(invoice.balance_due, mayViewFreight)}
                        tone="amber"
                    />
                    <MetricCard
                        label="Payment status"
                        value={
                            <WorkspaceStatusBadge
                                status={invoice.payment_status}
                            />
                        }
                        tone="green"
                    />
                    <MetricCard
                        label="TDS rate"
                        value={formatPercent(invoice.invoice_tds_rate_percent)}
                        hint={`Basis freight ${formatAmount(invoice.tds_basis_freight)}`}
                        tone="neutral"
                    />
                </div>

                <DetailTabs
                    aria-label="Invoice detail sections"
                    activeId={tab}
                    onChange={setTab}
                    tabs={[
                        { id: 'overview', label: 'Overview' },
                        {
                            id: 'lines',
                            label: 'Lines',
                            count: lineCount,
                        },
                        {
                            id: 'payments',
                            label: 'Payments',
                            count: invoice.payments.length,
                            tone:
                                invoice.balance_due !== '0.00' && mayViewFreight
                                    ? 'warning'
                                    : undefined,
                        },
                        { id: 'actions', label: 'Actions' },
                    ]}
                >
                    <DetailTabPanel id="overview" activeId={tab}>
                        <FormSection title="Invoice details" columns={2}>
                            <ReadonlyField
                                label="Date"
                                value={formatDisplayDate(invoice.invoice_date)}
                            />
                            <ReadonlyField
                                label="Customer"
                                value={invoice.billing_customer?.name ?? '—'}
                            />
                            <ReadonlyField
                                label="Base freight"
                                value={moneyLabel(
                                    invoice.base_freight_total,
                                    mayViewFreight,
                                )}
                            />
                            <ReadonlyField
                                label="Additional charges"
                                value={moneyLabel(
                                    invoice.additional_charges_total,
                                    mayViewFreight,
                                )}
                            />
                            <ReadonlyField
                                label="GST"
                                value={moneyLabel(
                                    invoice.gst_amount,
                                    mayViewFreight,
                                )}
                            />
                            <ReadonlyField
                                label="Invoice total"
                                value={moneyLabel(
                                    invoice.invoice_total,
                                    mayViewFreight,
                                )}
                            />
                        </FormSection>
                    </DetailTabPanel>

                    <DetailTabPanel id="lines" activeId={tab}>
                        <FormSection title="LR lines" columns={2}>
                            {invoice.lines.length === 0 ? (
                                <p className="text-sm text-muted-foreground md:col-span-2">
                                    No LR lines on this invoice.
                                </p>
                            ) : (
                                invoice.lines.map((line, index) => (
                                    <div key={index} className="text-sm">
                                        <p className="font-medium">
                                            {line.lr_number ?? '—'}
                                        </p>
                                        <p className="text-muted-foreground">
                                            Base freight{' '}
                                            {moneyLabel(
                                                line.base_freight,
                                                mayViewFreight,
                                            )}
                                        </p>
                                    </div>
                                ))
                            )}
                        </FormSection>

                        {invoice.charges.length > 0 ? (
                            <FormSection
                                title="Additional charge lines"
                                columns={2}
                            >
                                {invoice.charges.map((c, index) => (
                                    <div key={index} className="text-sm">
                                        <p className="font-medium">
                                            {c.description}
                                        </p>
                                        <p className="text-muted-foreground">
                                            {c.charge_type} ·{' '}
                                            {moneyLabel(
                                                c.amount,
                                                mayViewFreight,
                                            )}
                                        </p>
                                    </div>
                                ))}
                            </FormSection>
                        ) : null}
                    </DetailTabPanel>

                    <DetailTabPanel id="payments" activeId={tab}>
                        <FormSection
                            title="Payment history & settlement"
                            columns={1}
                        >
                            {invoice.payments.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    No payments yet.
                                </p>
                            ) : (
                                <ul className="space-y-2 text-sm">
                                    {invoice.payments.map((p, index) => (
                                        <li
                                            key={index}
                                            className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border px-3 py-2"
                                        >
                                            <span>
                                                {formatDisplayDate(
                                                    p.payment_date,
                                                )}
                                                {p.payment_mode
                                                    ? ` · ${p.payment_mode}`
                                                    : ''}
                                                {p.reference
                                                    ? ` · Ref ${p.reference}`
                                                    : ''}
                                            </span>
                                            <span>
                                                Received{' '}
                                                {moneyLabel(
                                                    p.amount_received,
                                                    mayViewFreight,
                                                )}{' '}
                                                · TDS{' '}
                                                {moneyLabel(
                                                    p.tds_amount,
                                                    mayViewFreight,
                                                )}
                                                {p.shortage_damage &&
                                                Number(p.shortage_damage) > 0
                                                    ? ` · Shortage ${moneyLabel(p.shortage_damage, mayViewFreight)}`
                                                    : ''}
                                                {p.discount &&
                                                Number(p.discount) > 0
                                                    ? ` · Discount ${moneyLabel(p.discount, mayViewFreight)}${p.discount_reason ? ` (${p.discount_reason})` : ''}`
                                                    : ''}
                                            </span>
                                            <span className="flex items-center gap-2 font-medium">
                                                Settlement{' '}
                                                {moneyLabel(
                                                    p.settlement_amount,
                                                    mayViewFreight,
                                                )}
                                                {p.print_url ? (
                                                    <AppIconAction
                                                        icon={Printer}
                                                        label="Print receipt"
                                                        href={p.print_url}
                                                        variant="outline"
                                                    />
                                                ) : null}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            )}

                            {permissions.can_record_payment &&
                            mayViewFreight &&
                            invoice.balance_due !== '0.00' &&
                            invoice.balance_due !== null ? (
                                <div className="mt-4 space-y-3 border-t border-border pt-4">
                                    <Button
                                        type="button"
                                        variant="primary"
                                        className="gap-2"
                                        onClick={() =>
                                            setShowPayment((v) => !v)
                                        }
                                    >
                                        <Banknote className="size-4" />
                                        {showPayment
                                            ? 'Hide payment form'
                                            : 'Record payment'}
                                    </Button>
                                    {showPayment ? (
                                        <Form
                                            id="trip-invoice-payment-form"
                                            action={`/trip-invoices/${invoice.id}/payments`}
                                            method="post"
                                            resetOnSuccess
                                            className="grid gap-3 md:grid-cols-2"
                                            onStart={() => setSubmitting(true)}
                                            onFinish={() =>
                                                setSubmitting(false)
                                            }
                                            onSuccess={() =>
                                                setConfirmOpen(false)
                                            }
                                            onError={(formErrors) =>
                                                setConfirmErrors([
                                                    ...new Set(
                                                        Object.values(
                                                            formErrors,
                                                        ),
                                                    ),
                                                ])
                                            }
                                            onBefore={() => {
                                                if (!submitAllowed.current) {
                                                    const form =
                                                        document.getElementById(
                                                            'trip-invoice-payment-form',
                                                        );
                                                    if (
                                                        form instanceof
                                                        HTMLFormElement
                                                    ) {
                                                        openPaymentConfirmation(
                                                            form,
                                                        );
                                                    }

                                                    return false;
                                                }
                                                submitAllowed.current = false;

                                                return true;
                                            }}
                                        >
                                            {({ processing }) => (
                                                <>
                                                    <div className="space-y-2">
                                                        <Label htmlFor="payment_date">
                                                            Payment date
                                                        </Label>
                                                        <Input
                                                            id="payment_date"
                                                            name="payment_date"
                                                            type="date"
                                                        />
                                                    </div>
                                                    <div className="space-y-2">
                                                        <Label htmlFor="payment_mode_id">
                                                            Mode
                                                        </Label>
                                                        <select
                                                            id="payment_mode_id"
                                                            name="payment_mode_id"
                                                            className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                                        >
                                                            <option value="">
                                                                —
                                                            </option>
                                                            {paymentModes.map(
                                                                (mode) => (
                                                                    <option
                                                                        key={
                                                                            mode.id
                                                                        }
                                                                        value={
                                                                            mode.id
                                                                        }
                                                                    >
                                                                        {
                                                                            mode.name
                                                                        }
                                                                    </option>
                                                                ),
                                                            )}
                                                        </select>
                                                    </div>
                                                    <div className="space-y-2">
                                                        <Label htmlFor="amount_received">
                                                            Amount received
                                                        </Label>
                                                        <Input
                                                            id="amount_received"
                                                            name="amount_received"
                                                            type="number"
                                                            step="0.01"
                                                            min="0"
                                                        />
                                                    </div>
                                                    <div className="space-y-2">
                                                        <Label htmlFor="tds_amount">
                                                            TDS
                                                        </Label>
                                                        <Input
                                                            id="tds_amount"
                                                            name="tds_amount"
                                                            type="number"
                                                            step="0.01"
                                                            min="0"
                                                        />
                                                    </div>
                                                    <div className="space-y-2">
                                                        <Label htmlFor="shortage_damage">
                                                            Shortage / Damage
                                                        </Label>
                                                        <Input
                                                            id="shortage_damage"
                                                            name="shortage_damage"
                                                            type="number"
                                                            step="0.01"
                                                            min="0"
                                                        />
                                                    </div>
                                                    <div className="space-y-2">
                                                        <Label htmlFor="discount">
                                                            Discount
                                                        </Label>
                                                        <Input
                                                            id="discount"
                                                            name="discount"
                                                            type="number"
                                                            step="0.01"
                                                            min="0"
                                                        />
                                                    </div>
                                                    <div className="space-y-2">
                                                        <Label htmlFor="discount_reason">
                                                            Discount reason
                                                        </Label>
                                                        <Input
                                                            id="discount_reason"
                                                            name="discount_reason"
                                                            placeholder="Required when discount > 0"
                                                        />
                                                    </div>
                                                    <div className="space-y-2">
                                                        <Label htmlFor="reference">
                                                            Reference
                                                        </Label>
                                                        <Input
                                                            id="reference"
                                                            name="reference"
                                                            placeholder="UTR / Cheque no."
                                                        />
                                                    </div>
                                                    <label className="flex items-center gap-2 text-sm md:col-span-2">
                                                        <input
                                                            type="checkbox"
                                                            name="fill_net"
                                                            value="1"
                                                        />
                                                        Fill net (auto amount
                                                        received)
                                                    </label>
                                                    {errors?.amount_received ? (
                                                        <p className="text-xs text-destructive md:col-span-2">
                                                            {
                                                                errors.amount_received
                                                            }
                                                        </p>
                                                    ) : null}
                                                    {errors?.discount_reason ? (
                                                        <p className="text-xs text-destructive md:col-span-2">
                                                            {
                                                                errors.discount_reason
                                                            }
                                                        </p>
                                                    ) : null}
                                                    <Button
                                                        type="submit"
                                                        variant="primary"
                                                        disabled={processing}
                                                    >
                                                        Review payment
                                                    </Button>
                                                </>
                                            )}
                                        </Form>
                                    ) : null}
                                </div>
                            ) : null}
                        </FormSection>
                    </DetailTabPanel>

                    <DetailTabPanel id="actions" activeId={tab}>
                        {permissions.can_cancel ? (
                            <FormSection title="Cancel invoice" columns={1}>
                                <Form
                                    action={`/trip-invoices/${invoice.id}/cancel`}
                                    method="post"
                                    className="space-y-3"
                                >
                                    <div className="space-y-2">
                                        <Label htmlFor="cancellation_remark">
                                            Cancel reason
                                        </Label>
                                        <textarea
                                            id="cancellation_remark"
                                            name="cancellation_remark"
                                            required
                                            className="min-h-20 w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                                        />
                                    </div>
                                    <Button type="submit" variant="destructive">
                                        Cancel invoice
                                    </Button>
                                </Form>
                            </FormSection>
                        ) : null}

                        {permissions.can_delete ? (
                            <FormSection
                                title="Delete invoice"
                                columns={1}
                                description="Available only for the latest unpaid invoice across all modules."
                            >
                                <div>
                                    <Button
                                        type="button"
                                        variant="destructive"
                                        onClick={() => {
                                            setDeleteErrors({});
                                            setDeleteOpen(true);
                                        }}
                                    >
                                        Delete Invoice
                                    </Button>
                                </div>
                            </FormSection>
                        ) : null}

                        {!permissions.can_cancel && !permissions.can_delete ? (
                            <p className="text-sm text-muted-foreground">
                                No destructive actions are available for this
                                invoice.
                            </p>
                        ) : null}
                    </DetailTabPanel>
                </DetailTabs>
                <DocumentCommunicationPanel communication={communication} />
            </PageShell>

            {confirmOpen && paymentReview ? (
                <TripInvoicePaymentConfirmationDialog
                    open={confirmOpen}
                    onOpenChange={setConfirmOpen}
                    review={paymentReview}
                    processing={submitting}
                    errors={confirmErrors}
                    onConfirm={() => {
                        submitAllowed.current = true;
                        setConfirmErrors([]);
                        const form = document.getElementById(
                            'trip-invoice-payment-form',
                        );
                        if (form instanceof HTMLFormElement) {
                            form.requestSubmit();
                        }
                    }}
                />
            ) : null}

            {permissions.can_delete ? (
                <ConfirmationDialog
                    open={deleteOpen}
                    onOpenChange={(open) => {
                        if (!open) {
                            setDeleteOpen(false);
                        }
                    }}
                    tone="delete"
                    size="medium"
                    title={`Delete Invoice ${invoice.invoice_number}?`}
                    processing={deleting}
                    reason={{
                        label: 'Delete remark',
                        placeholder: 'Reason recorded in the audit history',
                        error: deleteErrors.delete_remark ?? null,
                    }}
                    error={
                        Object.entries(deleteErrors).some(
                            ([k]) => k !== 'delete_remark',
                        ) ? (
                            <ConfirmationErrorSummary
                                subject="The invoice"
                                errors={[
                                    ...new Set(
                                        Object.entries(deleteErrors)
                                            .filter(
                                                ([k]) => k !== 'delete_remark',
                                            )
                                            .map(([, msg]) => msg),
                                    ),
                                ]}
                            />
                        ) : undefined
                    }
                    onConfirm={(remark) => {
                        router.delete(`/trip-invoices/${invoice.id}`, {
                            data: { delete_remark: remark ?? '' },
                            preserveScroll: true,
                            onStart: () => {
                                setDeleting(true);
                                setDeleteErrors({});
                            },
                            onSuccess: () => setDeleteOpen(false),
                            onError: (visitErrors: Record<string, string>) =>
                                setDeleteErrors(visitErrors),
                            onFinish: () => setDeleting(false),
                        });
                    }}
                >
                    <ConfirmationSection
                        title="Invoice"
                        icon={FileText}
                        tone="destructive"
                    >
                        <ConfirmationInfoGrid
                            columns={3}
                            items={[
                                {
                                    label: 'Invoice No.',
                                    value: invoice.invoice_number,
                                },
                                {
                                    label: 'Invoice Date',
                                    value: invoice.invoice_date,
                                },
                                {
                                    label: 'Billing Customer',
                                    value:
                                        invoice.billing_customer?.name ?? null,
                                },
                                {
                                    label: 'Bilties',
                                    value:
                                        invoice.lines
                                            .map((l) => l.lr_number)
                                            .filter(Boolean)
                                            .join(', ') || null,
                                },
                                {
                                    label: 'Invoice Total',
                                    value: mayViewFreight ? (
                                        <FinancialValue
                                            value={invoice.invoice_total}
                                            role="total"
                                        />
                                    ) : (
                                        '—'
                                    ),
                                },
                            ]}
                        />
                    </ConfirmationSection>
                    <ConfirmationNotice
                        tone="danger"
                        title="What happens next"
                        testId="trip-invoice-delete-consequences"
                        items={[
                            'The invoice is removed from active billing; audit history keeps the record and remark.',
                            'Linked Bilties become available for invoicing again.',
                            'Only the single latest unpaid invoice across Broker, OwnFleet, and Partload can be deleted.',
                        ]}
                    />
                </ConfirmationDialog>
            ) : null}
        </>
    );
}

function ReadonlyField({ label, value }: { label: string; value: string }) {
    return (
        <div className="space-y-1">
            <p className="text-xs font-medium tracking-wide text-muted-foreground uppercase">
                {label}
            </p>
            <p className="text-sm font-medium">{value}</p>
        </div>
    );
}
