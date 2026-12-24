import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, Download } from 'lucide-react';
import { useState } from 'react';
import {
    DetailItem,
    PortalErrorList,
    PortalFlashBanner,
} from '@/components/admin/portal-feedback';
import { AppIconAction } from '@/components/app-icon-action';
import { FormSection } from '@/components/form-section';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatDisplayDateSmart } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';

type Receipt = {
    id: string;
    payment_date: string | null;
    company: string | null;
    company_id: string;
    purpose: string | null;
    payment_mode: string;
    amount_received: string;
    allocated_amount: string;
    unallocated_amount: string;
    verification_status: string;
    activation_status: string;
    transaction_reference: string | null;
    recorded_by: string | null;
    verified_by: string | null;
    remark: string | null;
    subscription_start_date?: string | null;
    invoice_date?: string | null;
    service_period_start?: string | null;
    service_period_end?: string | null;
    catalogue_name?: string | null;
    payer_name: string | null;
    cheque_number: string | null;
    cheque_cleared_on: string | null;
    rejection_reason: string | null;
    receiving_account: {
        id: string;
        legal_name: string;
        bank_name: string | null;
        bank_account_number: string | null;
        bank_ifsc: string | null;
    } | null;
    intent: {
        id: string;
        amount: string;
        status: string;
        verification_status: string;
        gateway: string;
        purpose: string | null;
    } | null;
    owner: { name: string; email: string } | null;
    verified_at: string | null;
    applied_at: string | null;
    created_at: string | null;
};

type Props = {
    receipt: Receipt;
    can_verify: boolean;
    can_reject: boolean;
    urls: {
        index: string;
        verify: string;
        reject: string;
        proof: string | null;
    };
};

const textareaClass =
    'min-h-20 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

export default function AdminDirectPaymentShow({
    receipt,
    can_verify,
    can_reject,
    urls,
}: Props) {
    const { flash, errors } = usePage<{
        flash?: { success?: string | null };
        errors?: Record<string, string>;
    }>().props;

    const [confirmOpen, setConfirmOpen] = useState(false);
    const verifyForm = useForm({ confirm_funds_received: false });
    const rejectForm = useForm({ rejection_reason: '' });

    return (
        <>
            <Head title={`Direct payment · ${receipt.company ?? receipt.id}`} />
            <PageShell
                title="Direct payment"
                badges={
                    <div className="flex flex-wrap gap-2">
                        <WorkspaceStatusBadge
                            status={receipt.verification_status.replaceAll(
                                '_',
                                ' ',
                            )}
                        />
                        <WorkspaceStatusBadge
                            status={receipt.activation_status.replaceAll(
                                '_',
                                ' ',
                            )}
                        />
                    </div>
                }
                actions={
                    <div className="flex flex-wrap gap-2">
                        {urls.proof ? (
                            <AppIconAction
                                icon={Download}
                                label="Payment proof"
                                href={urls.proof}
                                variant="outline"
                            />
                        ) : null}
                        <AppIconAction
                            icon={ArrowLeft}
                            label="Back to register"
                            href={urls.index}
                            variant="outline"
                        />
                    </div>
                }
            >
                <PortalFlashBanner message={flash?.success} />
                <PortalErrorList errors={errors} />

                <div className="grid gap-4 lg:grid-cols-2">
                    <FormSection title="Customer & payment">
                        <div className="grid gap-3 sm:grid-cols-2">
                            <DetailItem
                                label="Company"
                                value={receipt.company}
                            />
                            <DetailItem
                                label="Owner"
                                value={
                                    receipt.owner
                                        ? `${receipt.owner.name} · ${receipt.owner.email}`
                                        : '—'
                                }
                            />
                            <DetailItem
                                label="Payment date"
                                value={formatDisplayDateSmart(
                                    receipt.payment_date,
                                )}
                            />
                            <DetailItem
                                label="Subscription start date"
                                value={formatDisplayDateSmart(
                                    receipt.subscription_start_date,
                                )}
                            />
                            <DetailItem
                                label="Invoice date"
                                value={formatDisplayDateSmart(
                                    receipt.invoice_date,
                                )}
                            />
                            <DetailItem
                                label="Service period"
                                value={
                                    receipt.service_period_start ||
                                    receipt.service_period_end
                                        ? `${receipt.service_period_start ?? '—'} to ${receipt.service_period_end ?? '—'}`
                                        : '—'
                                }
                            />
                            <DetailItem
                                label="Catalogue"
                                value={receipt.catalogue_name}
                            />
                            <DetailItem
                                label="Mode"
                                value={receipt.payment_mode
                                    .replaceAll('_', ' ')
                                    .toUpperCase()}
                            />
                            <DetailItem
                                label="Amount received"
                                value={formatAmount(receipt.amount_received)}
                            />
                            <DetailItem
                                label="Allocated"
                                value={formatAmount(receipt.allocated_amount)}
                            />
                            <DetailItem
                                label="Unallocated"
                                value={formatAmount(receipt.unallocated_amount)}
                            />
                            <DetailItem
                                label="Reference"
                                value={
                                    receipt.transaction_reference ||
                                    receipt.cheque_number ||
                                    '—'
                                }
                            />
                            <DetailItem
                                label="Payer"
                                value={receipt.payer_name || '—'}
                            />
                            <DetailItem
                                label="Cheque cleared"
                                value={
                                    receipt.cheque_cleared_on
                                        ? formatDisplayDateSmart(
                                              receipt.cheque_cleared_on,
                                          )
                                        : '—'
                                }
                            />
                            <DetailItem
                                label="Recorded by"
                                value={receipt.recorded_by || '—'}
                            />
                            <DetailItem
                                label="Verified by"
                                value={receipt.verified_by || '—'}
                            />
                        </div>
                        <div className="mt-3 text-sm">
                            <div className="text-muted-foreground">Remark</div>
                            <p className="mt-1 whitespace-pre-wrap">
                                {receipt.remark || '—'}
                            </p>
                        </div>
                        {receipt.rejection_reason ? (
                            <div className="mt-3 text-sm text-destructive">
                                Rejection: {receipt.rejection_reason}
                            </div>
                        ) : null}
                    </FormSection>

                    <FormSection title="Receiving account & intent">
                        <div className="grid gap-3 sm:grid-cols-2">
                            <DetailItem
                                label="Legal name"
                                value={
                                    receipt.receiving_account?.legal_name || '—'
                                }
                            />
                            <DetailItem
                                label="Bank"
                                value={
                                    receipt.receiving_account?.bank_name || '—'
                                }
                            />
                            <DetailItem
                                label="Account"
                                value={
                                    receipt.receiving_account
                                        ?.bank_account_number || '—'
                                }
                            />
                            <DetailItem
                                label="IFSC"
                                value={
                                    receipt.receiving_account?.bank_ifsc || '—'
                                }
                            />
                            <DetailItem
                                label="Gateway"
                                value={receipt.intent?.gateway || '—'}
                            />
                            <DetailItem
                                label="Intent status"
                                value={
                                    receipt.intent
                                        ? `${receipt.intent.status} / ${receipt.intent.verification_status}`
                                        : '—'
                                }
                            />
                            <DetailItem
                                label="Quoted payable"
                                value={formatAmount(
                                    receipt.intent?.amount ?? '0',
                                )}
                            />
                            <DetailItem
                                label="Purpose"
                                value={(
                                    receipt.intent?.purpose ??
                                    receipt.purpose ??
                                    '—'
                                ).replaceAll('_', ' ')}
                            />
                        </div>
                    </FormSection>
                </div>

                <div className="flex flex-wrap gap-2">
                    {can_verify ? (
                        <Button
                            type="button"
                            onClick={() => {
                                verifyForm.setData(
                                    'confirm_funds_received',
                                    false,
                                );
                                setConfirmOpen(true);
                            }}
                        >
                            Verify Payment & Activate
                        </Button>
                    ) : null}
                    <Button asChild variant="outline">
                        <Link
                            href={`/admin/direct-payments/create?customer_company=${receipt.company_id}`}
                        >
                            Record another payment
                        </Link>
                    </Button>
                </div>

                {can_reject ? (
                    <FormSection title="Reject payment">
                        <form
                            className="space-y-3"
                            onSubmit={(e) => {
                                e.preventDefault();
                                rejectForm.post(urls.reject);
                            }}
                        >
                            <div className="space-y-1">
                                <Label htmlFor="rejection_reason">
                                    Rejection reason
                                </Label>
                                <textarea
                                    id="rejection_reason"
                                    className={textareaClass}
                                    value={rejectForm.data.rejection_reason}
                                    onChange={(e) =>
                                        rejectForm.setData(
                                            'rejection_reason',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                            <Button
                                type="submit"
                                variant="destructive"
                                disabled={
                                    rejectForm.processing ||
                                    rejectForm.data.rejection_reason.trim()
                                        .length < 5
                                }
                            >
                                Reject Payment
                            </Button>
                        </form>
                    </FormSection>
                ) : null}

                {confirmOpen ? (
                    <div className="fixed inset-0 z-50 flex items-end justify-center bg-black/40 p-4 sm:items-center">
                        <div className="w-full max-w-lg rounded-lg border bg-background p-4 shadow-lg">
                            <h2 className="text-base font-semibold">
                                Confirm funds received
                            </h2>
                            <p className="mt-2 text-sm text-muted-foreground">
                                {receipt.company} ·{' '}
                                {formatAmount(receipt.amount_received)} ·{' '}
                                {receipt.payment_mode
                                    .replaceAll('_', ' ')
                                    .toUpperCase()}
                            </p>
                            <label className="mt-4 flex items-start gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    checked={
                                        verifyForm.data.confirm_funds_received
                                    }
                                    onChange={(e) =>
                                        verifyForm.setData(
                                            'confirm_funds_received',
                                            e.target.checked,
                                        )
                                    }
                                    className="mt-0.5"
                                />
                                <span>
                                    I confirm that the payment has been received
                                    and verified in the selected account.
                                </span>
                            </label>
                            <div className="mt-4 flex flex-wrap justify-end gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => setConfirmOpen(false)}
                                >
                                    Cancel
                                </Button>
                                <Button
                                    type="button"
                                    disabled={
                                        !verifyForm.data
                                            .confirm_funds_received ||
                                        verifyForm.processing
                                    }
                                    onClick={() => {
                                        setConfirmOpen(false);
                                        verifyForm.post(urls.verify);
                                    }}
                                >
                                    Verify & Activate
                                </Button>
                            </div>
                        </div>
                    </div>
                ) : null}
            </PageShell>
        </>
    );
}
