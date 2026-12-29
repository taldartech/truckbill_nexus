import { Form, Head, usePage } from '@inertiajs/react';
import {
    ArrowLeft,
    Building2,
    Copy,
    KeyRound,
    UserRoundCog,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import {
    DetailItem,
    PortalErrorList,
    PortalFlashBanner,
} from '@/components/admin/portal-feedback';
import { AppIconAction } from '@/components/app-icon-action';
import { ConfirmationBadge } from '@/components/form-confirmation/confirmation-badges';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationNotice,
    ConfirmationSection,
    ConfirmationStatusChange,
} from '@/components/form-confirmation/confirmation-layout';
import {
    errorMessages,
    useConfirmationVisit,
} from '@/components/form-confirmation/use-confirmation-visit';
import { FormSection } from '@/components/form-section';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { useClipboard } from '@/hooks/use-clipboard';
import { formatDisplayDateTime } from '@/lib/dates';

type Props = {
    company: {
        id: string;
        name: string;
        pan: string | null;
        gstin: string | null;
        is_active: boolean;
        deactivated_at: string | null;
        owner: { id: number; name: string; email: string } | null;
    };
    customer_candidates: { id: number; name: string; email: string }[];
    transfers: {
        id: string;
        previous_owner: string | null;
        new_owner: string | null;
        initiated_by: string | null;
        remark: string;
        transferred_at: string | null;
    }[];
    audit_entries: {
        id: number;
        action: string;
        remark: string | null;
        created_at: string | null;
    }[];
    branches?: { id: string; name: string }[];
    unresolved?: {
        blocked: boolean;
        message: string | null;
        branches: Array<{
            id: string;
            name: string;
            status: string;
            message: string | null;
        }>;
    };
    enquiries_entitled?: boolean;
    enquiry_webhook_endpoint?: string;
    enquiry_webhook_credentials?: {
        id: string;
        label: string | null;
        token_prefix: string;
        receiving_branch_id: string | null;
        last_used_at: string | null;
        revoked_at: string | null;
        is_usable: boolean;
        rotate_url: string;
        revoke_url: string;
        update_url: string;
    }[];
    can_record_direct_payment?: boolean;
    urls: {
        index: string;
        deactivate: string;
        reactivate: string;
        transfer: string;
        enquiry_webhook_store?: string;
        direct_payment?: string;
    };
};

type CompanySummary = Props['company'];
type Candidate = Props['customer_candidates'][number];
type WebhookCredential = NonNullable<
    Props['enquiry_webhook_credentials']
>[number];
type TokenAction = {
    kind: 'rotate' | 'revoke';
    credential: WebhookCredential;
};

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

export default function AdminCompanyShow({
    company,
    customer_candidates,
    transfers,
    audit_entries,
    branches = [],
    unresolved,
    enquiries_entitled = false,
    enquiry_webhook_endpoint,
    enquiry_webhook_credentials = [],
    can_record_direct_payment = false,
    urls,
}: Props) {
    const { flash, errors } = usePage<{
        flash?: {
            success?: string | null;
            enquiry_webhook_plain_token?: string | null;
        };
        errors?: Record<string, string>;
    }>().props;

    const flashedToken = flash?.enquiry_webhook_plain_token ?? null;
    const seenFlashToken = useRef<string | null>(null);
    const [issuedToken, setIssuedToken] = useState<string | null>(flashedToken);
    const [lifecycleOpen, setLifecycleOpen] = useState(false);
    const [transferOpen, setTransferOpen] = useState(false);
    const [transferTargetId, setTransferTargetId] = useState('');
    const [tokenAction, setTokenAction] = useState<TokenAction | null>(null);
    const transferCandidates = customer_candidates.filter(
        (candidate) => candidate.id !== company.owner?.id,
    );
    const transferTarget =
        transferCandidates.find(
            (candidate) => String(candidate.id) === transferTargetId,
        ) ?? null;
    const branchName = (branchId: string | null): string =>
        branches.find((branch) => branch.id === branchId)?.name ??
        'Unassigned company queue';
    const webhookEndpoint = enquiry_webhook_endpoint ?? '';

    useEffect(() => {
        if (flashedToken && flashedToken !== seenFlashToken.current) {
            seenFlashToken.current = flashedToken;
            setIssuedToken(flashedToken);
        }
    }, [flashedToken]);

    return (
        <>
            <Head title={`${company.name} · lifecycle`} />
            <PageShell
                title={company.name}
                badges={
                    <WorkspaceStatusBadge
                        status={company.is_active ? 'active' : 'deactivated'}
                    />
                }
                actions={
                    <div className="flex flex-wrap items-center gap-2">
                        {can_record_direct_payment && urls.direct_payment ? (
                            <Button asChild size="sm">
                                <a href={urls.direct_payment}>
                                    Record Payment & Activate Subscription
                                </a>
                            </Button>
                        ) : null}
                        <AppIconAction
                            icon={ArrowLeft}
                            label="Back to companies"
                            href={urls.index}
                            variant="outline"
                        />
                    </div>
                }
            >
                <PortalFlashBanner message={flash?.success} />
                <PortalErrorList
                    errors={errors}
                    keys={['remark', 'target_user_id']}
                />

                <FormSection title="Profile" columns={2}>
                    <dl className="contents">
                        <DetailItem label="PAN" value={company.pan ?? '—'} />
                        <DetailItem
                            label="GSTIN"
                            value={company.gstin ?? '—'}
                        />
                        <DetailItem
                            label="Owner"
                            value={company.owner?.email ?? '—'}
                        />
                        {company.deactivated_at ? (
                            <DetailItem
                                label="Deactivated at"
                                value={company.deactivated_at}
                            />
                        ) : null}
                    </dl>
                </FormSection>

                {unresolved?.blocked ? (
                    <FormSection
                        title="Unresolved operational work"
                        description="Company deactivation is blocked until these transactions are completed or cancelled. If the company is already deactivated, reactivate it so the Owner can resolve leftover work."
                        columns={1}
                    >
                        {unresolved.message ? (
                            <p
                                role="status"
                                className="rounded-lg border border-border bg-muted/40 px-3 py-2 text-sm"
                            >
                                {unresolved.message}
                            </p>
                        ) : null}
                        <ul className="space-y-2" role="list">
                            {unresolved.branches.map((branch) => (
                                <li
                                    key={branch.id}
                                    className="rounded-lg border border-border px-3 py-2 text-sm"
                                >
                                    <div className="font-medium">
                                        {branch.name} · {branch.status}
                                    </div>
                                    <div className="text-muted-foreground">
                                        {branch.message}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    </FormSection>
                ) : null}

                <FormSection
                    title={
                        company.is_active
                            ? 'Deactivate company'
                            : 'Reactivate company'
                    }
                    description="A remark is required. Soft-delete and restore of companies are not permitted."
                    columns={1}
                >
                    <div>
                        <Button
                            type="button"
                            variant={
                                company.is_active ? 'destructive' : 'default'
                            }
                            onClick={() => setLifecycleOpen(true)}
                        >
                            {company.is_active
                                ? 'Deactivate company'
                                : 'Reactivate company'}
                        </Button>
                    </div>
                </FormSection>

                {enquiries_entitled && urls.enquiry_webhook_store ? (
                    <Form action={urls.enquiry_webhook_store} method="post">
                        <FormSection
                            title="Website enquiry webhook tokens"
                            description="Generate company-scoped bearer tokens. Plain token is shown once; only the prefix is stored on screen afterwards."
                            columns={2}
                        >
                            <div className="space-y-2">
                                <Label htmlFor="webhook-label">Label</Label>
                                <Input
                                    id="webhook-label"
                                    name="label"
                                    placeholder="Production website"
                                />
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="receiving_branch_id">
                                    Receiving branch
                                </Label>
                                <select
                                    id="receiving_branch_id"
                                    name="receiving_branch_id"
                                    className={selectClass}
                                    defaultValue=""
                                >
                                    <option value="">
                                        Unassigned company queue
                                    </option>
                                    {branches.map((branch) => (
                                        <option
                                            key={branch.id}
                                            value={branch.id}
                                        >
                                            {branch.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="md:col-span-2">
                                <Button type="submit">Generate token</Button>
                            </div>
                            {enquiry_webhook_credentials.length > 0 ? (
                                <ul className="space-y-2 text-sm md:col-span-2">
                                    {enquiry_webhook_credentials.map((row) => (
                                        <li
                                            key={row.id}
                                            className="rounded-md border border-border bg-muted/20 px-3 py-2"
                                        >
                                            <span className="font-mono text-xs">
                                                {row.token_prefix}…
                                            </span>
                                            {row.label ? ` · ${row.label}` : ''}
                                            <div className="text-xs text-muted-foreground">
                                                {row.is_usable
                                                    ? 'Active'
                                                    : 'Revoked/expired'}{' '}
                                                · last used{' '}
                                                {row.last_used_at ?? '—'}
                                            </div>
                                            {row.is_usable ? (
                                                <div className="mt-2 flex flex-wrap gap-2">
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        onClick={() =>
                                                            setTokenAction({
                                                                kind: 'rotate',
                                                                credential: row,
                                                            })
                                                        }
                                                    >
                                                        Rotate
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="destructive"
                                                        onClick={() =>
                                                            setTokenAction({
                                                                kind: 'revoke',
                                                                credential: row,
                                                            })
                                                        }
                                                    >
                                                        Revoke
                                                    </Button>
                                                </div>
                                            ) : null}
                                        </li>
                                    ))}
                                </ul>
                            ) : (
                                <p className="text-sm text-muted-foreground md:col-span-2">
                                    No webhook credentials yet.
                                </p>
                            )}
                        </FormSection>
                    </Form>
                ) : null}

                <FormSection
                    title="Ownership transfer"
                    description="Transfers ownership to an existing active Customer. Branches, subscriptions and company data stay with the company."
                    columns={2}
                >
                    <div className="space-y-2 md:col-span-2">
                        <Label htmlFor="target_user_id" required>
                            New owner
                        </Label>
                        <select
                            id="target_user_id"
                            className={selectClass}
                            value={transferTargetId}
                            onChange={(event) =>
                                setTransferTargetId(event.target.value)
                            }
                        >
                            <option value="" disabled>
                                Select customer
                            </option>
                            {transferCandidates.map((candidate) => (
                                <option key={candidate.id} value={candidate.id}>
                                    {candidate.email} — {candidate.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="md:col-span-2">
                        <Button
                            type="button"
                            variant="warning"
                            disabled={transferTarget === null}
                            onClick={() => setTransferOpen(true)}
                        >
                            Review ownership transfer
                        </Button>
                    </div>
                </FormSection>

                <FormSection title="Transfer history" columns={1}>
                    {transfers.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No ownership transfers recorded.
                        </p>
                    ) : (
                        <ul className="space-y-2 text-sm">
                            {transfers.map((transfer) => (
                                <li
                                    key={transfer.id}
                                    className="rounded-md border border-border bg-muted/20 px-3 py-2"
                                >
                                    {transfer.previous_owner} →{' '}
                                    {transfer.new_owner}
                                    <div className="text-xs text-muted-foreground">
                                        {transfer.transferred_at} ·{' '}
                                        {transfer.remark}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </FormSection>

                <FormSection title="Recent company audit" columns={1}>
                    {audit_entries.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No company audit entries.
                        </p>
                    ) : (
                        <ul className="space-y-2 text-sm">
                            {audit_entries.map((entry) => (
                                <li
                                    key={entry.id}
                                    className="rounded-md border border-border bg-muted/20 px-3 py-2"
                                >
                                    <span className="font-medium">
                                        {entry.action}
                                    </span>
                                    {entry.remark ? ` — ${entry.remark}` : ''}
                                    <div className="text-xs text-muted-foreground">
                                        {entry.created_at}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </FormSection>

                <CompanyLifecycleDialog
                    open={lifecycleOpen}
                    onOpenChange={setLifecycleOpen}
                    company={company}
                    branchCount={branches.length}
                    url={company.is_active ? urls.deactivate : urls.reactivate}
                />
                {transferTarget ? (
                    <OwnershipTransferDialog
                        open={transferOpen}
                        onOpenChange={setTransferOpen}
                        company={company}
                        newOwner={transferTarget}
                        url={urls.transfer}
                        onTransferred={() => setTransferTargetId('')}
                    />
                ) : null}
                <WebhookTokenDialog
                    action={tokenAction}
                    companyName={company.name}
                    branchName={branchName}
                    onClose={() => setTokenAction(null)}
                />
                <GeneratedWebhookTokenDialog
                    token={issuedToken}
                    endpointUrl={webhookEndpoint}
                    onClose={() => {
                        seenFlashToken.current =
                            flashedToken ?? seenFlashToken.current;
                        setIssuedToken(null);
                    }}
                />
            </PageShell>
        </>
    );
}

function CompanyIdentity({ company }: { company: CompanySummary }) {
    return (
        <ConfirmationSection title="Company" icon={Building2} tone="business">
            <ConfirmationInfoGrid
                columns={4}
                items={[
                    { label: 'Company', value: company.name },
                    { label: 'PAN', value: company.pan || '—' },
                    { label: 'GSTIN', value: company.gstin || '—' },
                    { label: 'Owner', value: company.owner?.name ?? '—' },
                ]}
            />
        </ConfirmationSection>
    );
}

function CompanyLifecycleDialog({
    open,
    onOpenChange,
    company,
    branchCount,
    url,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    company: CompanySummary;
    branchCount: number;
    url: string;
}) {
    const visit = useConfirmationVisit();
    const deactivating = company.is_active;
    const active = <ConfirmationBadge tone="success">Active</ConfirmationBadge>;
    const deactivated = (
        <ConfirmationBadge tone="danger">Deactivated</ConfirmationBadge>
    );
    const otherErrors = errorMessages(visit.errors, ['remark']);

    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={(next) => {
                visit.clearErrors();
                onOpenChange(next);
            }}
            tone={deactivating ? 'cancel' : 'status'}
            size="medium"
            title={deactivating ? 'Deactivate Company' : 'Reactivate Company'}
            description={company.name}
            confirmLabel={
                deactivating ? 'Confirm Deactivation' : 'Confirm Reactivation'
            }
            processing={visit.processing}
            error={
                otherErrors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The company"
                        errors={otherErrors}
                        outcome={deactivating ? 'deactivated' : 'reactivated'}
                        hint={null}
                    />
                ) : undefined
            }
            reason={{
                label: 'Remark',
                placeholder: 'Reason for the lifecycle change',
                error: visit.errors.remark,
            }}
            onConfirm={(remark) =>
                visit.submit(
                    'post',
                    url,
                    { remark: remark ?? '' },
                    { onSuccess: () => onOpenChange(false) },
                )
            }
        >
            <CompanyIdentity company={company} />
            <ConfirmationStatusChange
                current={deactivating ? active : deactivated}
                next={deactivating ? deactivated : active}
            />
            <ConfirmationNotice
                tone={deactivating ? 'danger' : 'info'}
                title="What happens next"
                items={
                    deactivating
                        ? [
                              `All users lose Branch Panel access to the company's ${branchCount} active branch${branchCount === 1 ? '' : 'es'}.`,
                              'The Owner keeps Owner Panel access to subscription and billing information only; company administration changes are blocked.',
                              'Company data, memberships and history are kept. Reactivation restores access.',
                          ]
                        : [
                              'Members regain Branch Panel access according to their branch assignments and roles.',
                              'Company administration in the Owner Panel is available again.',
                          ]
                }
                testId="confirmation-consequences"
            />
        </ConfirmationDialog>
    );
}

function OwnershipTransferDialog({
    open,
    onOpenChange,
    company,
    newOwner,
    url,
    onTransferred,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    company: CompanySummary;
    newOwner: Candidate;
    url: string;
    onTransferred: () => void;
}) {
    const visit = useConfirmationVisit();
    const otherErrors = errorMessages(visit.errors, ['remark']);

    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={(next) => {
                visit.clearErrors();
                onOpenChange(next);
            }}
            tone="status"
            size="medium"
            title="Transfer Company Ownership"
            description={company.name}
            confirmLabel="Confirm Ownership Transfer"
            processing={visit.processing}
            error={
                otherErrors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="Ownership"
                        errors={otherErrors}
                        outcome="transferred"
                        hint={null}
                    />
                ) : undefined
            }
            reason={{
                label: 'Remark',
                placeholder: 'Reason for the ownership transfer',
                error: visit.errors.remark,
            }}
            onConfirm={(remark) =>
                visit.submit(
                    'post',
                    url,
                    { target_user_id: newOwner.id, remark: remark ?? '' },
                    {
                        onSuccess: () => {
                            onOpenChange(false);
                            onTransferred();
                        },
                    },
                )
            }
        >
            <CompanyIdentity company={company} />
            <ConfirmationSection
                title="Owner"
                icon={UserRoundCog}
                tone="warning"
            >
                <ConfirmationStatusChange
                    current={
                        <span className="font-semibold">
                            {company.owner
                                ? `${company.owner.name} (${company.owner.email})`
                                : 'No owner'}
                        </span>
                    }
                    next={
                        <span className="font-semibold">
                            {newOwner.name} ({newOwner.email})
                        </span>
                    }
                />
            </ConfirmationSection>
            <ConfirmationNotice
                tone="danger"
                title="What happens next"
                items={[
                    'The current owner loses all access to this company.',
                    "The new owner's ordinary membership is replaced by the Owner designation, and their signed-in sessions end.",
                    'If the current owner belongs to no other company, their account is closed.',
                    'Branches, subscriptions and company data stay unchanged.',
                ]}
                testId="confirmation-consequences"
            />
        </ConfirmationDialog>
    );
}

function WebhookTokenDialog({
    action,
    companyName,
    branchName,
    onClose,
}: {
    action: TokenAction | null;
    companyName: string;
    branchName: (branchId: string | null) => string;
    onClose: () => void;
}) {
    const visit = useConfirmationVisit();
    const revoking = action?.kind === 'revoke';
    const errors = errorMessages(visit.errors);

    return (
        <ConfirmationDialog
            open={action !== null}
            onOpenChange={(open) => {
                if (!open) {
                    visit.clearErrors();
                    onClose();
                }
            }}
            tone={revoking ? 'cancel' : 'status'}
            size="medium"
            title={revoking ? 'Revoke Webhook Token' : 'Rotate Webhook Token'}
            description={companyName}
            confirmLabel={revoking ? 'Confirm Revocation' : 'Confirm Rotation'}
            processing={visit.processing}
            error={
                errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The token"
                        errors={errors}
                        outcome={revoking ? 'revoked' : 'rotated'}
                        hint={null}
                    />
                ) : undefined
            }
            onConfirm={() => {
                if (action) {
                    visit.submit(
                        'post',
                        revoking
                            ? action.credential.revoke_url
                            : action.credential.rotate_url,
                        {},
                        { onSuccess: onClose },
                    );
                }
            }}
        >
            {action ? (
                <>
                    <ConfirmationSection
                        title="Website enquiry webhook token"
                        icon={KeyRound}
                        tone="business"
                    >
                        <ConfirmationInfoGrid
                            columns={2}
                            items={[
                                {
                                    label: 'Token',
                                    value: `${action.credential.token_prefix}…`,
                                },
                                {
                                    label: 'Label',
                                    value: action.credential.label || '—',
                                },
                                {
                                    label: 'Receiving Branch',
                                    value: branchName(
                                        action.credential.receiving_branch_id,
                                    ),
                                },
                                {
                                    label: 'Last Used',
                                    value: action.credential.last_used_at
                                        ? formatDisplayDateTime(
                                              action.credential.last_used_at,
                                          )
                                        : 'Never',
                                },
                            ]}
                        />
                    </ConfirmationSection>
                    <ConfirmationNotice
                        tone="danger"
                        title="What happens next"
                        items={
                            revoking
                                ? [
                                      'The token stops working immediately; website enquiries sent with it are rejected.',
                                      'Revocation cannot be undone. Generate a new token to reconnect the website.',
                                  ]
                                : [
                                      'A new token is issued and shown once. Copy it and update the website integration.',
                                      'The current token stops working immediately.',
                                  ]
                        }
                        testId="confirmation-consequences"
                    />
                </>
            ) : null}
        </ConfirmationDialog>
    );
}

function GeneratedWebhookTokenDialog({
    token,
    endpointUrl,
    onClose,
}: {
    token: string | null;
    endpointUrl: string;
    onClose: () => void;
}) {
    const [, copyToClipboard] = useClipboard();
    const [copiedField, setCopiedField] = useState<'token' | 'endpoint' | null>(
        null,
    );
    const open = token !== null && token !== '';

    useEffect(() => {
        setCopiedField(null);
    }, [token]);

    async function copyValue(field: 'token' | 'endpoint', value: string) {
        const copied = await copyToClipboard(value);
        setCopiedField(copied ? field : null);
    }

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                if (!next) {
                    setCopiedField(null);
                    onClose();
                }
            }}
        >
            <DialogContent
                className="sm:max-w-lg"
                onPointerDownOutside={(event) => event.preventDefault()}
                onInteractOutside={(event) => event.preventDefault()}
                onEscapeKeyDown={(event) => event.preventDefault()}
            >
                <DialogHeader>
                    <DialogTitle>Enquiry webhook token generated</DialogTitle>
                    <DialogDescription>
                        Copy and securely save this token. It will not be
                        displayed again.
                    </DialogDescription>
                </DialogHeader>
                <div className="space-y-4">
                    <div className="space-y-2">
                        <Label htmlFor="generated-webhook-token">Token</Label>
                        <div className="flex flex-col gap-2 sm:flex-row">
                            <Input
                                id="generated-webhook-token"
                                readOnly
                                value={token ?? ''}
                                className="font-mono text-xs"
                            />
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => {
                                    if (token) {
                                        void copyValue('token', token);
                                    }
                                }}
                            >
                                <Copy className="size-4" aria-hidden />
                                {copiedField === 'token'
                                    ? 'Copied'
                                    : 'Copy Token'}
                            </Button>
                        </div>
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="generated-webhook-endpoint">
                            Webhook endpoint URL
                        </Label>
                        <div className="flex flex-col gap-2 sm:flex-row">
                            <Input
                                id="generated-webhook-endpoint"
                                readOnly
                                value={endpointUrl}
                                className="font-mono text-xs"
                            />
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => {
                                    if (endpointUrl) {
                                        void copyValue('endpoint', endpointUrl);
                                    }
                                }}
                            >
                                <Copy className="size-4" aria-hidden />
                                {copiedField === 'endpoint'
                                    ? 'Copied'
                                    : 'Copy URL'}
                            </Button>
                        </div>
                    </div>
                </div>
                <DialogFooter>
                    <Button type="button" onClick={onClose}>
                        Close
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
