import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, Download, Printer } from 'lucide-react';
import { useState } from 'react';
import {
    DetailItem,
    PortalErrorList,
    PortalFlashBanner,
} from '@/components/admin/portal-feedback';
import { AppIconAction } from '@/components/app-icon-action';
import { FormSection } from '@/components/form-section';
import { PageShell } from '@/components/page-shell';
import {
    SubscriptionInvoiceDocument,
    type SubscriptionInvoiceLayout,
} from '@/components/subscription/subscription-invoice-document';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatDisplayDateSmart } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';

type PaymentRow = {
    id: string;
    payment_mode: string;
    payment_date: string;
    amount: string;
    transaction_reference: string | null;
    cheque_number: string | null;
    cheque_cleared_on: string | null;
    verification_status: string;
    remarks: string | null;
    proof_url: string | null;
    verify_url: string;
    reject_url: string;
};

type PreInvoice = {
    id: string;
    pre_invoice_number: string;
    pre_invoice_date: string;
    customer_name: string;
    status: string;
    email_status: string;
    total_amount: string;
    received_amount: string;
    outstanding_amount: string;
    can_edit: boolean;
    valid_until: string | null;
    billing_address: string | null;
    gstin: string | null;
    email: string | null;
    contact_number: string | null;
    remarks: string | null;
    company_id: string | null;
    lead_status: string | null;
    cancellation_remark: string | null;
    activated_at: string | null;
    payments: PaymentRow[];
    final_invoice: {
        invoice_number: string | null;
        status: string;
        show_url: string;
    } | null;
    subscription: {
        status: string;
        paid_through_date: string | null;
    } | null;
};

type Props = {
    pre_invoice: PreInvoice;
    document: {
        layout: SubscriptionInvoiceLayout;
        supplier_logo_data_uri?: string | null;
    };
    payment_modes: Record<
        string,
        { label: string; requires_reference: boolean; requires_cheque: boolean }
    >;
    receiving_accounts: { id: string; label: string }[];
    can_manage: boolean;
    can_record: boolean;
    can_verify: boolean;
    today: string;
    urls: Record<string, string | null>;
};

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

export default function AdminPreInvoiceShow({
    pre_invoice,
    document,
    payment_modes,
    receiving_accounts,
    can_manage,
    can_record,
    can_verify,
    today,
    urls,
}: Props) {
    const { flash, errors } = usePage<{
        flash?: { success?: string | null };
        errors?: Record<string, string>;
    }>().props;
    const [cancelRemark, setCancelRemark] = useState('');
    const [chequeClearance, setChequeClearance] = useState<
        Record<string, string>
    >({});
    const [subscriptionStartDate, setSubscriptionStartDate] = useState('');
    const [activationRemark, setActivationRemark] = useState('');
    const collectable = ['awaiting_payment', 'partially_paid'].includes(
        pre_invoice.status,
    );

    const paymentForm = useForm({
        payment_mode: Object.keys(payment_modes)[0] ?? 'upi',
        platform_billing_profile_id: receiving_accounts[0]?.id ?? '',
        payment_date: today,
        amount: pre_invoice.outstanding_amount,
        transaction_reference: '',
        cheque_number: '',
        cheque_cleared_on: '',
        remarks: '',
        proof: null as File | null,
    });

    return (
        <>
            <Head title={pre_invoice.pre_invoice_number} />
            <PageShell
                title={pre_invoice.pre_invoice_number}
                actions={
                    <div className="flex flex-wrap gap-2">
                        <AppIconAction
                            icon={ArrowLeft}
                            label="Back to register"
                            href={urls.index ?? '/admin/pre-invoices'}
                            variant="outline"
                        />
                        <AppIconAction
                            icon={Printer}
                            label="Print"
                            href={urls.print ?? '#'}
                            external
                        />
                        <AppIconAction
                            icon={Download}
                            label="Download PDF"
                            href={urls.download ?? '#'}
                            external
                        />
                    </div>
                }
            >
                <PortalFlashBanner message={flash?.success} />
                <PortalErrorList errors={errors} />

                <div className="mb-4 flex flex-wrap items-center gap-2">
                    <WorkspaceStatusBadge
                        status={pre_invoice.status.replaceAll('_', ' ')}
                    />
                    <WorkspaceStatusBadge
                        status={`email ${pre_invoice.email_status.replaceAll('_', ' ')}`}
                    />
                    {can_manage && pre_invoice.can_edit && urls.edit ? (
                        <Button asChild size="sm" variant="outline">
                            <Link href={urls.edit}>Edit</Link>
                        </Button>
                    ) : null}
                    {can_manage && pre_invoice.status === 'draft' ? (
                        <Button
                            size="sm"
                            onClick={() => router.post(urls.finalize ?? '', {})}
                        >
                            Finalize
                        </Button>
                    ) : null}
                    {can_manage &&
                    !['draft', 'cancelled'].includes(pre_invoice.status) ? (
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => router.post(urls.email ?? '', {})}
                        >
                            Send email
                        </Button>
                    ) : null}
                    {can_verify &&
                    pre_invoice.status === 'paid' &&
                    !pre_invoice.activated_at ? (
                        <Button
                            size="sm"
                            onClick={() => router.post(urls.activate ?? '', {})}
                        >
                            Activate subscription
                        </Button>
                    ) : null}
                </div>

                <div className="mb-4 grid gap-3 sm:grid-cols-4">
                    <DetailItem
                        label="Customer"
                        value={pre_invoice.customer_name}
                    />
                    <DetailItem
                        label="Total"
                        value={formatAmount(pre_invoice.total_amount)}
                    />
                    <DetailItem
                        label="Received"
                        value={formatAmount(pre_invoice.received_amount)}
                    />
                    <DetailItem
                        label="Outstanding"
                        value={formatAmount(pre_invoice.outstanding_amount)}
                    />
                </div>

                {pre_invoice.final_invoice ? (
                    <p className="mb-4 text-sm">
                        Final invoice:{' '}
                        <Link
                            href={pre_invoice.final_invoice.show_url}
                            className="underline-offset-2 hover:underline"
                        >
                            {pre_invoice.final_invoice.invoice_number ??
                                'Pending approval'}
                        </Link>
                    </p>
                ) : null}

                <SubscriptionInvoiceDocument
                    layout={document.layout}
                    logoDataUri={document.supplier_logo_data_uri}
                />

                {can_record && collectable ? (
                    <div id="record-payment">
                        <FormSection title="Record payment" className="mt-4">
                            <form
                                className="grid gap-3 sm:grid-cols-2"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    paymentForm.post(
                                        urls.record_payment ?? '',
                                        {
                                            forceFormData: true,
                                        },
                                    );
                                }}
                            >
                                <div className="space-y-1">
                                    <Label htmlFor="payment_mode">
                                        Payment mode
                                    </Label>
                                    <select
                                        id="payment_mode"
                                        className={selectClass}
                                        value={paymentForm.data.payment_mode}
                                        onChange={(e) =>
                                            paymentForm.setData(
                                                'payment_mode',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        {Object.entries(payment_modes).map(
                                            ([code, mode]) => (
                                                <option key={code} value={code}>
                                                    {mode.label}
                                                </option>
                                            ),
                                        )}
                                    </select>
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="payment_date">
                                        Payment date
                                    </Label>
                                    <Input
                                        id="payment_date"
                                        type="date"
                                        value={paymentForm.data.payment_date}
                                        onChange={(e) =>
                                            paymentForm.setData(
                                                'payment_date',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="amount">
                                        Amount received
                                    </Label>
                                    <Input
                                        id="amount"
                                        type="number"
                                        min="0.01"
                                        step="0.01"
                                        value={paymentForm.data.amount}
                                        onChange={(e) =>
                                            paymentForm.setData(
                                                'amount',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="receiving">
                                        Receiving account
                                    </Label>
                                    <select
                                        id="receiving"
                                        className={selectClass}
                                        value={
                                            paymentForm.data
                                                .platform_billing_profile_id
                                        }
                                        onChange={(e) =>
                                            paymentForm.setData(
                                                'platform_billing_profile_id',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        {receiving_accounts.map((account) => (
                                            <option
                                                key={account.id}
                                                value={account.id}
                                            >
                                                {account.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="transaction_reference">
                                        Transaction reference
                                    </Label>
                                    <Input
                                        id="transaction_reference"
                                        value={
                                            paymentForm.data
                                                .transaction_reference
                                        }
                                        onChange={(e) =>
                                            paymentForm.setData(
                                                'transaction_reference',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="cheque_number">
                                        Cheque number
                                    </Label>
                                    <Input
                                        id="cheque_number"
                                        value={paymentForm.data.cheque_number}
                                        onChange={(e) =>
                                            paymentForm.setData(
                                                'cheque_number',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-1 sm:col-span-2">
                                    <Label htmlFor="payment_remarks">
                                        Remarks
                                    </Label>
                                    <Input
                                        id="payment_remarks"
                                        value={paymentForm.data.remarks}
                                        onChange={(e) =>
                                            paymentForm.setData(
                                                'remarks',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-1 sm:col-span-2">
                                    <Label htmlFor="proof">Payment proof</Label>
                                    <Input
                                        id="proof"
                                        type="file"
                                        onChange={(e) =>
                                            paymentForm.setData(
                                                'proof',
                                                e.target.files?.[0] ?? null,
                                            )
                                        }
                                    />
                                </div>
                                <div>
                                    <Button
                                        type="submit"
                                        size="sm"
                                        disabled={paymentForm.processing}
                                    >
                                        Record payment
                                    </Button>
                                </div>
                            </form>
                        </FormSection>
                    </div>
                ) : null}

                <FormSection title="Payments" className="mt-4">
                    {can_verify && collectable ? (
                        <div className="mb-3 grid gap-3 sm:grid-cols-2">
                            <div className="space-y-1">
                                <Label htmlFor="subscription_start_date">
                                    Subscription start date
                                </Label>
                                <Input
                                    id="subscription_start_date"
                                    type="date"
                                    value={subscriptionStartDate}
                                    onChange={(e) =>
                                        setSubscriptionStartDate(e.target.value)
                                    }
                                    placeholder={today}
                                />
                                <p className="text-xs text-muted-foreground">
                                    New subscriptions start on the verified
                                    payment date unless an authorized backdated
                                    start is entered.
                                </p>
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="activation_remark">
                                    Activation remark
                                </Label>
                                <Input
                                    id="activation_remark"
                                    value={activationRemark}
                                    onChange={(e) =>
                                        setActivationRemark(e.target.value)
                                    }
                                    placeholder="Required for backdated activation"
                                />
                            </div>
                        </div>
                    ) : null}
                    {pre_invoice.payments.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No payments recorded.
                        </p>
                    ) : (
                        <ul className="space-y-3">
                            {pre_invoice.payments.map((payment) => {
                                const chequeClearedOn =
                                    chequeClearance[payment.id] ??
                                    payment.cheque_cleared_on ??
                                    '';
                                const chequeNeedsClearance =
                                    payment.payment_mode === 'cheque' &&
                                    chequeClearedOn === '';

                                return (
                                    <li
                                        key={payment.id}
                                        className="rounded-md border p-3 text-sm"
                                    >
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div>
                                                {formatDisplayDateSmart(
                                                    payment.payment_date,
                                                )}{' '}
                                                · {payment.payment_mode} ·{' '}
                                                {formatAmount(payment.amount)}
                                            </div>
                                            <WorkspaceStatusBadge
                                                status={payment.verification_status.replaceAll(
                                                    '_',
                                                    ' ',
                                                )}
                                            />
                                        </div>
                                        {can_verify &&
                                        payment.verification_status ===
                                            'pending_verification' ? (
                                            <div className="mt-2 flex flex-wrap items-end gap-2">
                                                {payment.payment_mode ===
                                                'cheque' ? (
                                                    <div className="space-y-1">
                                                        <Label
                                                            htmlFor={`cheque-cleared-${payment.id}`}
                                                        >
                                                            Cheque cleared on
                                                        </Label>
                                                        <Input
                                                            id={`cheque-cleared-${payment.id}`}
                                                            type="date"
                                                            value={
                                                                chequeClearedOn
                                                            }
                                                            onChange={(e) =>
                                                                setChequeClearance(
                                                                    (
                                                                        current,
                                                                    ) => ({
                                                                        ...current,
                                                                        [payment.id]:
                                                                            e
                                                                                .target
                                                                                .value,
                                                                    }),
                                                                )
                                                            }
                                                        />
                                                    </div>
                                                ) : null}
                                                <Button
                                                    size="sm"
                                                    disabled={
                                                        chequeNeedsClearance
                                                    }
                                                    onClick={() =>
                                                        router.post(
                                                            payment.verify_url,
                                                            {
                                                                confirm_funds_received: true,
                                                                cheque_cleared_on:
                                                                    payment.payment_mode ===
                                                                    'cheque'
                                                                        ? chequeClearedOn
                                                                        : undefined,
                                                                subscription_start_date:
                                                                    subscriptionStartDate ||
                                                                    undefined,
                                                                activation_remark:
                                                                    activationRemark ||
                                                                    undefined,
                                                            },
                                                        )
                                                    }
                                                >
                                                    Verify payment
                                                </Button>
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    onClick={() => {
                                                        const reason =
                                                            window.prompt(
                                                                'Rejection reason',
                                                            );
                                                        if (reason) {
                                                            router.post(
                                                                payment.reject_url,
                                                                { reason },
                                                            );
                                                        }
                                                    }}
                                                >
                                                    Reject
                                                </Button>
                                            </div>
                                        ) : null}
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </FormSection>

                {can_manage &&
                !['paid', 'cancelled'].includes(pre_invoice.status) ? (
                    <div id="cancel">
                        <FormSection
                            title="Cancel pre-invoice"
                            className="mt-4"
                        >
                            <div className="flex flex-col gap-2 sm:flex-row">
                                <Input
                                    value={cancelRemark}
                                    onChange={(e) =>
                                        setCancelRemark(e.target.value)
                                    }
                                    placeholder="Cancellation remark"
                                />
                                <Button
                                    size="sm"
                                    variant="destructive"
                                    disabled={cancelRemark.trim().length < 5}
                                    onClick={() =>
                                        router.post(urls.cancel ?? '', {
                                            remark: cancelRemark,
                                        })
                                    }
                                >
                                    Cancel
                                </Button>
                            </div>
                        </FormSection>
                    </div>
                ) : null}
            </PageShell>
        </>
    );
}
