import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, Download, Printer } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import {
    SubscriptionCreditNoteDialog,
    SubscriptionInvoiceApprovalDialog,
} from '@/components/admin/subscription-invoice-dialogs';
import {
    PortalErrorList,
    PortalFlashBanner,
} from '@/components/admin/portal-feedback';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import {
    SubscriptionInvoiceDocument,
    type SubscriptionInvoiceLayout,
} from '@/components/subscription/subscription-invoice-document';
import { formatDisplayDateSmart } from '@/lib/dates';

const INVOICE_PRINT_MONTHS = [
    'January',
    'February',
    'March',
    'April',
    'May',
    'June',
    'July',
    'August',
    'September',
    'October',
    'November',
    'December',
] as const;

function formatInvoicePrintDate(value: string): string {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);
    if (!match) {
        return value;
    }

    const month = INVOICE_PRINT_MONTHS[Number(match[2]) - 1];
    if (!month) {
        return value;
    }

    return `${month} ${Number(match[3])}, ${match[1]}`;
}

type ActiveProfileOption = {
    id: string;
    legal_name: string;
    pan: string | null;
    gstin: string | null;
    registered_address: string;
    city: string;
    state_name: string;
    state_code: string | null;
    pin_code: string;
    contact_number: string;
    email: string;
    bank_name: string | null;
    bank_account_name: string | null;
    bank_account_number: string | null;
    bank_ifsc: string | null;
    website: string | null;
    notes_terms: string | null;
    compatible: boolean;
    compatibility_message: string | null;
    suggested_invoice_number: string;
};

type Props = {
    document: {
        is_approved: boolean;
        document_title: string;
        banner: string | null;
        supplier: Record<string, string | null> | null;
        supplier_logo_data_uri?: string | null;
        customer: Record<string, string | null>;
        invoice: {
            id: string;
            invoice_number: string | null;
            document_type: string;
            status: string;
            financial_year: string;
            invoice_date: string | null;
            sac_code: string | null;
            service_period_start: string | null;
            service_period_end: string | null;
            issued_at: string | null;
            approved_at: string | null;
            approved_by_name: string | null;
            payment_date: string | null;
            statutory_deadline: string | null;
            credit_note_reason: string | null;
        };
        layout: SubscriptionInvoiceLayout;
        totals: {
            amount: string;
            taxable_amount: string;
            gst_rate_percent: string;
            cgst_amount: string;
            sgst_amount: string;
            igst_amount: string;
        };
    };
    canManage: boolean;
    activeProfiles: ActiveProfileOption[];
    approvalDefaults: {
        invoice_date: string;
        min_date: string | null;
        max_date: string;
        payment_date: string;
        statutory_deadline: string;
        window_exceeded: boolean;
        today: string;
    };
    collection?: {
        payment_status: string;
        collection_mode: string;
        received_amount: string;
        outstanding_amount: string;
        email_status: string | null;
        activated_at: string | null;
        company_id: string | null;
        can_collect: boolean;
        can_activate: boolean;
        can_cancel: boolean;
        can_edit: boolean;
        payments: {
            id: string;
            payment_mode: string;
            payment_date: string;
            amount: string;
            transaction_reference: string | null;
            cheque_number: string | null;
            cheque_cleared_on: string | null;
            verification_status: string;
            proof_url: string | null;
            verify_url: string;
            reject_url: string;
        }[];
        payment_modes: Record<
            string,
            {
                label: string;
                requires_reference: boolean;
                requires_cheque: boolean;
            }
        >;
        receiving_accounts: { id: string; label: string }[];
        companies: { id: string; name: string }[];
    };
    links: {
        index: string;
        approve: string | null;
        download: string | null;
        suggested_number: string | null;
        credit_note: string | null;
        email: string | null;
        cancel: string | null;
        edit: string | null;
        record_payment: string | null;
        link_company: string | null;
        activate: string | null;
    };
};

export default function AdminSubscriptionInvoiceShow({
    document,
    collection,
    canManage,
    activeProfiles,
    approvalDefaults,
    links,
}: Props) {
    const { flash, errors } = usePage<{
        flash?: { success?: string | null };
        errors?: Record<string, string>;
    }>().props;
    const inv = document.invoice;
    const totals = document.totals;

    const firstCompatible = useMemo(
        () =>
            activeProfiles.find((p) => p.compatible)?.id ??
            activeProfiles[0]?.id ??
            '',
        [activeProfiles],
    );

    const suggestedInvoiceNumberForProfile = (profileId: string): string =>
        activeProfiles.find((p) => p.id === profileId)
            ?.suggested_invoice_number ?? '';

    const initialInvoiceNumber =
        suggestedInvoiceNumberForProfile(firstCompatible);

    const approvalForm = useForm({
        billing_profile_id: firstCompatible,
        invoice_number: initialInvoiceNumber,
        invoice_date: approvalDefaults.invoice_date,
        remark: '',
    });

    const [invoiceNumberDirty, setInvoiceNumberDirty] = useState(false);

    const [confirmOpen, setConfirmOpen] = useState(false);

    useEffect(() => {
        if (
            invoiceNumberDirty ||
            !links.suggested_number ||
            !approvalForm.data.billing_profile_id ||
            !approvalForm.data.invoice_date
        ) {
            return;
        }

        const controller = new AbortController();
        const params = new URLSearchParams({
            billing_profile_id: approvalForm.data.billing_profile_id,
            invoice_date: approvalForm.data.invoice_date,
        });

        void fetch(`${links.suggested_number}?${params.toString()}`, {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            signal: controller.signal,
        })
            .then(async (response) => {
                if (!response.ok) {
                    return;
                }
                const payload = (await response.json()) as {
                    suggested_invoice_number?: string;
                };
                if (payload.suggested_invoice_number) {
                    approvalForm.setData(
                        'invoice_number',
                        payload.suggested_invoice_number,
                    );
                }
            })
            .catch(() => undefined);

        return () => controller.abort();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [
        approvalForm.data.billing_profile_id,
        approvalForm.data.invoice_date,
        invoiceNumberDirty,
        links.suggested_number,
    ]);

    const selectedProfile = useMemo(
        () =>
            activeProfiles.find(
                (p) => p.id === approvalForm.data.billing_profile_id,
            ) ?? null,
        [activeProfiles, approvalForm.data.billing_profile_id],
    );

    const handleReviewSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        if (!selectedProfile || !selectedProfile.compatible) {
            return;
        }
        setConfirmOpen(true);
    };

    const confirmApprove = () => {
        if (!links.approve) {
            return;
        }
        approvalForm.post(links.approve, {
            onSuccess: () => setConfirmOpen(false),
        });
    };

    const [creditNoteOpen, setCreditNoteOpen] = useState(false);
    const [creditAmount, setCreditAmount] = useState('');
    const paymentForm = useForm({
        payment_mode: 'upi',
        platform_billing_profile_id:
            collection?.receiving_accounts[0]?.id ?? '',
        payment_date: approvalDefaults.today,
        amount: collection?.outstanding_amount ?? '',
        transaction_reference: '',
        cheque_number: '',
        cheque_cleared_on: '',
        remarks: '',
        proof: null as File | null,
    });
    const [chequeClearance, setChequeClearance] = useState<
        Record<string, string>
    >({});
    const cancelForm = useForm({ remark: '' });
    const linkForm = useForm({ customer_company: '' });
    const previewLayout = useMemo(() => {
        if (
            document.is_approved ||
            !canManage ||
            !links.approve ||
            approvalForm.data.invoice_date === ''
        ) {
            return document.layout;
        }

        return {
            ...document.layout,
            invoice_date: formatInvoicePrintDate(
                approvalForm.data.invoice_date,
            ),
        };
    }, [
        approvalForm.data.invoice_date,
        canManage,
        document.is_approved,
        document.layout,
        links.approve,
    ]);
    const invoiceIdentity = [
        { label: 'Invoice Number', value: inv.invoice_number || '—' },
        {
            label: 'Invoice Date',
            value: formatDisplayDateSmart(inv.invoice_date ?? inv.issued_at),
        },
        { label: 'Customer', value: document.customer.legal_name ?? '—' },
    ];

    return (
        <>
            <Head
                title={
                    inv.invoice_number
                        ? `${inv.invoice_number} · Admin`
                        : 'Pending Invoice Approval · Admin'
                }
            />
            <PageShell
                title={
                    inv.invoice_number
                        ? `${document.document_title} · ${inv.invoice_number}`
                        : 'Subscription Invoice · Pending Approval'
                }
                description={
                    document.is_approved
                        ? `FY ${inv.financial_year} · Invoice Date ${formatDisplayDateSmart(inv.invoice_date ?? inv.issued_at)} · Approved by ${inv.approved_by_name || 'Internal Team'}`
                        : collection?.collection_mode === 'invoice_first'
                          ? `Invoice Date ${formatDisplayDateSmart(inv.invoice_date ?? approvalDefaults.invoice_date)} · Statutory Issuance Deadline ${formatDisplayDateSmart(approvalDefaults.statutory_deadline)}`
                          : `Payment Date ${formatDisplayDateSmart(approvalDefaults.payment_date)} · Statutory Issuance Deadline ${formatDisplayDateSmart(approvalDefaults.statutory_deadline)}`
                }
                badges={
                    <WorkspaceStatusBadge
                        status={
                            document.is_approved
                                ? inv.status
                                : 'pending_approval'
                        }
                    />
                }
                actions={
                    <>
                        <AppIconAction
                            icon={ArrowLeft}
                            label="Back to Register"
                            href={links.index}
                            size="sm"
                        />
                        <AppIconAction
                            icon={Printer}
                            label="Print"
                            href={
                                links.download
                                    ? `${links.download}${links.download.includes('?') ? '&' : '?'}print=1`
                                    : undefined
                            }
                            external
                            variant="info"
                            size="sm"
                            visible={Boolean(links.download)}
                        />
                        <AppIconAction
                            icon={Download}
                            label="Download PDF"
                            href={
                                links.download
                                    ? `${links.download}${links.download.includes('?') ? '&' : '?'}format=pdf`
                                    : undefined
                            }
                            external
                            variant="info"
                            size="sm"
                            visible={Boolean(links.download)}
                        />
                    </>
                }
            >
                <PortalFlashBanner message={flash?.success} />
                <PortalErrorList
                    errors={errors}
                    keys={[
                        'approval',
                        'billing_profile_id',
                        'invoice_number',
                        'invoice_date',
                        'remark',
                        'credit_note',
                        'payment',
                        'proof',
                        'invoice',
                    ]}
                />

                {collection ? (
                    <section className="space-y-3 rounded-xl border border-border bg-card p-4">
                        <div className="flex flex-wrap items-center gap-2">
                            <WorkspaceStatusBadge
                                status={collection.payment_status}
                            />
                            <WorkspaceStatusBadge
                                status={
                                    document.is_approved
                                        ? document.invoice.status
                                        : 'pending_approval'
                                }
                            />
                            {collection.email_status ? (
                                <WorkspaceStatusBadge
                                    status={collection.email_status}
                                />
                            ) : (
                                <span className="text-xs text-muted-foreground">
                                    Email not sent
                                </span>
                            )}
                        </div>
                        <p className="text-sm">
                            Received {collection.received_amount} · Outstanding{' '}
                            {collection.outstanding_amount}
                        </p>
                        {canManage && links.edit ? (
                            <Button asChild size="sm" variant="outline">
                                <Link href={links.edit}>Edit draft</Link>
                            </Button>
                        ) : null}
                        {canManage && links.email ? (
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    links.email && router.post(links.email)
                                }
                            >
                                Send Email
                            </Button>
                        ) : null}
                        {canManage &&
                        collection.can_collect &&
                        links.record_payment ? (
                            <form
                                className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    paymentForm.post(links.record_payment!, {
                                        forceFormData: true,
                                    });
                                }}
                            >
                                <div className="space-y-1">
                                    <Label htmlFor="payment_mode">
                                        Record Payment
                                    </Label>
                                    <select
                                        id="payment_mode"
                                        className="flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                        value={paymentForm.data.payment_mode}
                                        onChange={(e) =>
                                            paymentForm.setData(
                                                'payment_mode',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        {Object.entries(
                                            collection.payment_modes,
                                        ).map(([value, mode]) => (
                                            <option key={value} value={value}>
                                                {mode.label}
                                            </option>
                                        ))}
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
                                    <Label htmlFor="payment_amount">
                                        Amount
                                    </Label>
                                    <Input
                                        id="payment_amount"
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
                                    <Label htmlFor="receiving_account">
                                        Receiving account
                                    </Label>
                                    <select
                                        id="receiving_account"
                                        className="flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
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
                                        {collection.receiving_accounts.map(
                                            (account) => (
                                                <option
                                                    key={account.id}
                                                    value={account.id}
                                                >
                                                    {account.label}
                                                </option>
                                            ),
                                        )}
                                    </select>
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="payment_ref">
                                        Transaction reference
                                    </Label>
                                    <Input
                                        id="payment_ref"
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
                                {collection.payment_modes[
                                    paymentForm.data.payment_mode
                                ]?.requires_cheque ? (
                                    <>
                                        <div className="space-y-1">
                                            <Label htmlFor="cheque_number">
                                                Cheque number
                                            </Label>
                                            <Input
                                                id="cheque_number"
                                                value={
                                                    paymentForm.data
                                                        .cheque_number
                                                }
                                                onChange={(e) =>
                                                    paymentForm.setData(
                                                        'cheque_number',
                                                        e.target.value,
                                                    )
                                                }
                                            />
                                        </div>
                                        <div className="space-y-1">
                                            <Label htmlFor="cheque_cleared_on">
                                                Cheque clearance date
                                            </Label>
                                            <Input
                                                id="cheque_cleared_on"
                                                type="date"
                                                value={
                                                    paymentForm.data
                                                        .cheque_cleared_on
                                                }
                                                onChange={(e) =>
                                                    paymentForm.setData(
                                                        'cheque_cleared_on',
                                                        e.target.value,
                                                    )
                                                }
                                            />
                                        </div>
                                    </>
                                ) : null}
                                <div className="space-y-1">
                                    <Label htmlFor="payment_proof">
                                        Payment proof
                                    </Label>
                                    <Input
                                        id="payment_proof"
                                        type="file"
                                        accept=".pdf,.png,.jpg,.jpeg,.webp"
                                        onChange={(e) =>
                                            paymentForm.setData(
                                                'proof',
                                                e.target.files?.[0] ?? null,
                                            )
                                        }
                                    />
                                </div>
                                <div className="flex items-end">
                                    <Button
                                        type="submit"
                                        size="sm"
                                        disabled={paymentForm.processing}
                                    >
                                        Record Payment
                                    </Button>
                                </div>
                            </form>
                        ) : null}
                        {collection.payments.length > 0 ? (
                            <div>
                                <p className="mb-2 text-xs font-medium">
                                    View Payments
                                </p>
                                <ul className="space-y-2">
                                    {collection.payments.map((payment) => (
                                        <li
                                            key={payment.id}
                                            className="flex flex-wrap items-center justify-between gap-2 rounded-md border px-3 py-2 text-xs"
                                        >
                                            <span>
                                                {payment.payment_date} ·{' '}
                                                {payment.payment_mode} ·{' '}
                                                {payment.amount} ·{' '}
                                                {payment.verification_status}
                                            </span>
                                            {payment.proof_url ? (
                                                <a
                                                    href={payment.proof_url}
                                                    className="text-[var(--brand-blue)] underline-offset-2 hover:underline"
                                                >
                                                    Proof
                                                </a>
                                            ) : null}
                                            {canManage &&
                                            payment.verification_status ===
                                                'pending_verification' ? (
                                                <span className="flex flex-wrap items-center gap-2">
                                                    {payment.payment_mode ===
                                                    'cheque' ? (
                                                        <Input
                                                            type="date"
                                                            aria-label="Cheque clearance date"
                                                            className="h-8 w-40"
                                                            value={
                                                                chequeClearance[
                                                                    payment.id
                                                                ] ??
                                                                payment.cheque_cleared_on ??
                                                                ''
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
                                                    ) : null}
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        onClick={() =>
                                                            router.post(
                                                                payment.verify_url,
                                                                {
                                                                    confirm_funds_received: true,
                                                                    cheque_cleared_on:
                                                                        chequeClearance[
                                                                            payment
                                                                                .id
                                                                        ] ??
                                                                        payment.cheque_cleared_on ??
                                                                        undefined,
                                                                },
                                                            )
                                                        }
                                                    >
                                                        Verify
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        onClick={() =>
                                                            router.post(
                                                                payment.reject_url,
                                                                {
                                                                    reason: 'Payment could not be verified.',
                                                                },
                                                            )
                                                        }
                                                    >
                                                        Reject
                                                    </Button>
                                                </span>
                                            ) : null}
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        ) : null}
                        {canManage &&
                        !collection.company_id &&
                        links.link_company ? (
                            <form
                                className="flex flex-wrap items-end gap-2"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    linkForm.post(links.link_company!);
                                }}
                            >
                                <div className="space-y-1">
                                    <Label htmlFor="link_company">
                                        Link customer company
                                    </Label>
                                    <select
                                        id="link_company"
                                        className="flex h-9 min-w-56 rounded-md border border-input bg-background px-3 text-sm"
                                        value={linkForm.data.customer_company}
                                        onChange={(e) =>
                                            linkForm.setData(
                                                'customer_company',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        <option value="">Select company</option>
                                        {collection.companies.map((company) => (
                                            <option
                                                key={company.id}
                                                value={company.id}
                                            >
                                                {company.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <Button type="submit" size="sm">
                                    Link company
                                </Button>
                            </form>
                        ) : null}
                        {canManage &&
                        links.activate &&
                        collection.can_activate ? (
                            <Button
                                type="button"
                                size="sm"
                                onClick={() =>
                                    links.activate &&
                                    router.post(links.activate)
                                }
                            >
                                Activate after verified payment
                            </Button>
                        ) : null}
                        {canManage && collection.can_cancel && links.cancel ? (
                            <form
                                className="space-y-2"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    cancelForm.post(links.cancel!);
                                }}
                            >
                                <Label htmlFor="cancel_remark">
                                    Cancel draft invoice
                                </Label>
                                <Input
                                    id="cancel_remark"
                                    value={cancelForm.data.remark}
                                    onChange={(e) =>
                                        cancelForm.setData(
                                            'remark',
                                            e.target.value,
                                        )
                                    }
                                />
                                <Button
                                    type="submit"
                                    size="sm"
                                    variant="destructive"
                                >
                                    Cancel draft
                                </Button>
                            </form>
                        ) : null}
                    </section>
                ) : null}

                {approvalDefaults.window_exceeded && !document.is_approved ? (
                    <div
                        role="alert"
                        className="rounded-xl border border-destructive/40 bg-destructive/10 px-4 py-3 text-sm text-destructive"
                    >
                        Statutory GST issuance window (30 days from payment
                        date) has elapsed. Issuing past the deadline is blocked
                        to prevent non-compliant backdating.
                    </div>
                ) : null}

                {canManage && links.approve && !document.is_approved ? (
                    <form
                        onSubmit={handleReviewSubmit}
                        className="w-full space-y-5 rounded-xl border border-border bg-card p-6 shadow-xs"
                    >
                        <div>
                            <h2 className="text-base font-semibold">
                                Approve &amp; Issue Subscription Invoice
                            </h2>
                            <p className="text-xs text-muted-foreground">
                                Select an active Billing Profile, review the
                                suggested Invoice Number (editable), and verify
                                the Invoice Date. Payment amount and activated
                                entitlements remain unchanged.
                            </p>
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            <div className="space-y-1.5">
                                <Label htmlFor="billing_profile_id" required>
                                    Billing Profile
                                </Label>
                                <select
                                    id="billing_profile_id"
                                    required
                                    value={approvalForm.data.billing_profile_id}
                                    onChange={(e) => {
                                        const profileId = e.target.value;
                                        approvalForm.setData((data) => ({
                                            ...data,
                                            billing_profile_id: profileId,
                                            invoice_number: invoiceNumberDirty
                                                ? data.invoice_number
                                                : suggestedInvoiceNumberForProfile(
                                                      profileId,
                                                  ),
                                        }));
                                    }}
                                    className="flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                >
                                    <option value="">
                                        Select Billing Profile
                                    </option>
                                    {activeProfiles.map((p) => (
                                        <option key={p.id} value={p.id}>
                                            {p.legal_name} (
                                            {p.gstin || 'Unregistered'})
                                        </option>
                                    ))}
                                </select>
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="invoice_number" required>
                                    Invoice Number
                                </Label>
                                <Input
                                    id="invoice_number"
                                    required
                                    maxLength={64}
                                    className="font-mono"
                                    placeholder="TB/2026-2027/000001"
                                    value={approvalForm.data.invoice_number}
                                    onChange={(e) => {
                                        setInvoiceNumberDirty(true);
                                        approvalForm.setData(
                                            'invoice_number',
                                            e.target.value,
                                        );
                                    }}
                                />
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="invoice_date" required>
                                    Invoice Date
                                </Label>
                                <Input
                                    id="invoice_date"
                                    type="date"
                                    required
                                    max={approvalDefaults.max_date}
                                    value={approvalForm.data.invoice_date}
                                    onChange={(e) =>
                                        approvalForm.setData(
                                            'invoice_date',
                                            e.target.value,
                                        )
                                    }
                                />
                                <p className="text-[11px] text-muted-foreground">
                                    Latest permitted date:{' '}
                                    {formatDisplayDateSmart(
                                        approvalDefaults.max_date,
                                    )}
                                </p>
                            </div>
                        </div>

                        {approvalForm.data.invoice_date <
                        approvalDefaults.today ? (
                            <div className="space-y-3">
                                <p
                                    role="alert"
                                    className="rounded-md border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-sm text-amber-900 dark:text-amber-100"
                                >
                                    You are creating a backdated transaction.
                                    Please verify the selected dates before
                                    proceeding.
                                </p>
                                <div className="space-y-1.5">
                                    <Label htmlFor="approval_remark" required>
                                        Remark
                                    </Label>
                                    <textarea
                                        id="approval_remark"
                                        required
                                        className="min-h-20 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm"
                                        value={approvalForm.data.remark}
                                        onChange={(e) =>
                                            approvalForm.setData(
                                                'remark',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                            </div>
                        ) : null}

                        {selectedProfile ? (
                            <div
                                className={
                                    selectedProfile.compatible
                                        ? 'rounded-lg border border-border bg-muted/25 p-4 text-xs'
                                        : 'rounded-lg border border-destructive/40 bg-destructive/10 p-4 text-xs'
                                }
                            >
                                <div className="flex flex-wrap items-center justify-between gap-2 pb-2">
                                    <span className="font-semibold text-muted-foreground uppercase">
                                        Selected Supplier Billing Information
                                    </span>
                                    <WorkspaceStatusBadge
                                        status={
                                            selectedProfile.compatible
                                                ? 'approved'
                                                : 'rejected'
                                        }
                                    />
                                </div>
                                <p className="text-sm font-semibold">
                                    {selectedProfile.legal_name}
                                </p>
                                <p>
                                    {selectedProfile.registered_address},{' '}
                                    {selectedProfile.city},{' '}
                                    {selectedProfile.state_name} -{' '}
                                    {selectedProfile.pin_code}
                                </p>
                                <p className="font-mono">
                                    GSTIN:{' '}
                                    {selectedProfile.gstin || 'Unregistered'} ·
                                    PAN: {selectedProfile.pan || '—'}
                                </p>
                                {!selectedProfile.compatible &&
                                selectedProfile.compatibility_message ? (
                                    <p
                                        role="alert"
                                        className="mt-2 font-medium text-destructive"
                                    >
                                        {selectedProfile.compatibility_message}
                                    </p>
                                ) : null}
                            </div>
                        ) : null}

                        <div className="flex justify-end">
                            <Button
                                type="submit"
                                disabled={
                                    approvalForm.processing ||
                                    !selectedProfile ||
                                    !selectedProfile.compatible ||
                                    approvalForm.data.invoice_number.trim() ===
                                        '' ||
                                    approvalForm.data.invoice_date >
                                        approvalDefaults.max_date ||
                                    (approvalForm.data.invoice_date <
                                        approvalDefaults.today &&
                                        approvalForm.data.remark.trim().length <
                                            5)
                                }
                            >
                                Review &amp; Approve Invoice
                            </Button>
                        </div>
                    </form>
                ) : null}

                {document.banner ? (
                    <p
                        role="status"
                        className="rounded-xl border border-amber-500/40 bg-amber-500/10 px-4 py-3 text-sm"
                    >
                        {document.banner}
                    </p>
                ) : null}

                {document.layout.sac_review ? (
                    <p
                        role="status"
                        className="rounded-xl border border-amber-500/40 bg-amber-500/10 px-4 py-3 text-sm"
                    >
                        {document.layout.sac_review}
                    </p>
                ) : null}

                <SubscriptionInvoiceDocument
                    layout={previewLayout}
                    logoDataUri={document.supplier_logo_data_uri}
                />

                {canManage && links.credit_note ? (
                    <section className="space-y-3 rounded-xl border border-border bg-card p-4">
                        <h3 className="text-sm font-semibold">
                            Issue Credit Note (Controlled Financial Correction)
                        </h3>
                        <p className="text-xs text-muted-foreground">
                            Approved tax invoices remain immutable. Issue a
                            Credit Note for refunds or tax/amount corrections.
                        </p>
                        <div className="max-w-xs space-y-1">
                            <Label htmlFor="cn_amount">
                                Credit Amount (optional full if blank)
                            </Label>
                            <NumericInput
                                decimals={2}
                                min={0.01}
                                id="cn_amount"
                                name="amount"
                                placeholder={totals.amount}
                                value={creditAmount}
                                onChange={setCreditAmount}
                            />
                        </div>
                        <Button
                            type="button"
                            variant="destructive"
                            size="sm"
                            onClick={() => setCreditNoteOpen(true)}
                        >
                            Issue Credit Note
                        </Button>
                        <SubscriptionCreditNoteDialog
                            open={creditNoteOpen}
                            onOpenChange={setCreditNoteOpen}
                            url={links.credit_note}
                            invoice={invoiceIdentity}
                            invoiceTotal={totals.amount}
                            creditAmount={creditAmount}
                        />
                    </section>
                ) : null}

                <SubscriptionInvoiceApprovalDialog
                    open={confirmOpen}
                    onOpenChange={setConfirmOpen}
                    invoice={[
                        {
                            label: 'Billing Profile',
                            value: selectedProfile?.legal_name || '—',
                        },
                        {
                            label: 'Supplier GSTIN',
                            value: selectedProfile?.gstin || 'Unregistered',
                        },
                        {
                            label: 'Invoice Number',
                            value: approvalForm.data.invoice_number || '—',
                        },
                        {
                            label: 'Invoice Date',
                            value: formatDisplayDateSmart(
                                approvalForm.data.invoice_date,
                            ),
                        },
                        {
                            label: 'Customer',
                            value: document.customer.legal_name ?? '—',
                        },
                        {
                            label: 'Customer GSTIN',
                            value: document.customer.gstin || 'Unregistered',
                        },
                    ]}
                    totals={totals}
                    processing={approvalForm.processing}
                    errors={Object.values(approvalForm.errors)}
                    onConfirm={confirmApprove}
                />
            </PageShell>
        </>
    );
}
