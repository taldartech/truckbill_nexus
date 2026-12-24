import { Form, Head, usePage } from '@inertiajs/react';
import {
    ArrowLeft,
    Check,
    Copy,
    Mail,
    Pencil,
    Plus,
    RotateCcw,
    Save,
    Trash2,
    UserPlus,
    XCircle,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import {
    LeadDeleteDialog,
    LeadInviteRevokeDialog,
    LeadInviteSendDialog,
    LeadNoteDialog,
    LeadStatusDialog,
    leadStatusLabel,
} from '@/components/admin/crm-lead-dialogs';
import {
    DetailItem,
    PortalErrorList,
    PortalFlashBanner,
} from '@/components/admin/portal-feedback';
import { LeadUlipVerifySection } from '@/components/admin/lead-ulip-verify';
import { AppIconAction } from '@/components/app-icon-action';
import { FormSection } from '@/components/form-section';
import { PageShell } from '@/components/page-shell';
import {
    WorkflowProgress,
    type WorkflowStep,
} from '@/components/workflow-progress';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatDisplayDateSmart } from '@/lib/dates';
import { useClipboard } from '@/hooks/use-clipboard';

type AssignableUser = { id: number; name: string; email: string };

type OwnerWorkspaceCompany = {
    id: string;
    name: string;
    gstin: string | null;
    pan: string | null;
    is_active: boolean;
    is_converted_from_lead: boolean;
    admin_company_url: string;
    direct_payment_url: string | null;
    lifecycle_status: string;
    trial_ends_at: string | null;
    paid_through_date: string | null;
    plan_summary: string | null;
    renewal_date: string | null;
    display_date_label: string | null;
    display_date: string | null;
    active_subscription: {
        id: string;
        status: string;
        tenure: string;
        activated_at: string | null;
        common_renewal_date: string | null;
        items: {
            item_type: string;
            module: string | null;
            code: string | null;
            name: string;
            quantity: number;
        }[];
    } | null;
    recent_subscriptions: {
        id: string;
        status: string;
        tenure: string;
        plan_summary: string | null;
        common_renewal_date: string | null;
    }[];
    entitlements: {
        active_modules: string[];
        mutations_allowed: boolean;
    };
};

type OnboardingSummary = {
    status: string;
    recipient: string | null;
    sent_at?: string | null;
    expires_at?: string | null;
    completed_at?: string | null;
    delivery_status?: string | null;
    interested_products?: string[];
    interested_product_labels?: string[];
    invitation_products?: string[];
    invitation_product_labels?: string[];
    trial_days?: number;
    trial?: {
        products: string[];
        product_labels: string[];
        starts_at: string | null;
        ends_at: string | null;
        remaining_days?: number | null;
        status: string | null;
    } | null;
    can_send: boolean;
    can_resend: boolean;
    can_revoke: boolean;
    accept_url: string | null;
};

type Props = {
    lead: {
        id: string;
        contact_name: string;
        email: string | null;
        mobile: string | null;
        company_name: string | null;
        cin: string | null;
        state: string | null;
        city: string | null;
        status: string;
        source: string;
        source_channel: string | null;
        interested_product: string;
        interested_products: string[];
        interested_product_labels: string[];
        utm_source: string | null;
        utm_medium: string | null;
        utm_campaign: string | null;
        landing_url: string | null;
        referrer: string | null;
        edit_url?: string | null;
        remarks: string | null;
        assignee: { id: number; name: string; email: string } | null;
        allowed_transitions: string[];
        can_invite: boolean;
        converted_company: { id: string; name: string } | null;
    };
    follow_ups: {
        id: string;
        due_at: string | null;
        notes: string | null;
        completed_at: string | null;
        completion_notes: string | null;
        assignee: string | null;
        is_overdue: boolean;
        complete_url: string | null;
    }[];
    activities: {
        id: string;
        activity_type: string;
        body: string | null;
        is_note: boolean;
        actor: string | null;
        created_at: string | null;
    }[];
    assignable_users: AssignableUser[];
    can_update?: boolean;
    can_assign: boolean;
    can_delete?: boolean;
    can_invite?: boolean;
    can_record_direct_payment?: boolean;
    onboarding: OnboardingSummary;
    owner_workspace: {
        owner: { id: number; name: string; email: string } | null;
        companies: OwnerWorkspaceCompany[];
        has_workspace: boolean;
    };
    billing_summary: {
        payments: {
            id: string;
            company_name: string | null;
            payment_date: string;
            payment_mode: string;
            amount_received: string;
            verification_status: string;
            show_url: string;
        }[];
        invoices: {
            id: string;
            company_name: string | null;
            status: string;
            invoice_number: string | null;
            amount: string;
            currency: string;
            invoice_date: string | null;
            show_url: string;
        }[];
        pre_invoices?: {
            id: string;
            pre_invoice_number: string;
            pre_invoice_date: string;
            customer_name: string;
            status: string;
            total_amount: string;
            received_amount: string;
            outstanding_amount: string;
            subscription_status: string | null;
            final_invoice_number: string | null;
            final_invoice_url: string | null;
            show_url: string;
        }[];
    };
    support_summary: {
        open_ticket_count: number;
        waiting_for_customer_count: number;
        latest_activity_at: string | null;
        recent_tickets: {
            id: string;
            ticket_number: string;
            subject: string;
            status: string;
            company_id: string;
            company_name: string | null;
            last_activity_at: string | null;
            show_url: string;
        }[];
        create_url: string | null;
    };
    urls: {
        index: string;
        transition: string;
        assign: string;
        follow_up: string;
        note: string;
        invite: string;
        invite_resend: string;
        invite_revoke: string;
        destroy?: string;
        direct_payment?: string | null;
        pre_invoice?: string | null;
    };
    ulip_verify?: {
        can_verify: boolean;
        production_blocked: boolean;
        last_result: {
            status: string;
            retrieved_at: string;
            data?: {
                company?: Record<string, string | null | undefined> | null;
            } | null;
        } | null;
        verify_url: string;
        apply_url: string;
    };
};

const selectClass =
    'flex h-8 w-full rounded-md border border-input bg-transparent px-2.5 text-xs shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

const textareaClass =
    'min-h-14 w-full rounded-md border border-input bg-transparent px-2.5 py-1.5 text-xs shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

const PIPELINE_ORDER = [
    'new',
    'contacted',
    'qualified',
    'onboarding_invite_sent',
    'onboarded',
    'trial',
    'converted',
] as const;

function formatActivityType(activity_type: string, is_note: boolean): string {
    if (is_note) {
        return 'Note';
    }
    if (activity_type === 'website_enquiry') {
        return 'Website enquiry';
    }
    return activity_type.replace(/_/g, ' ');
}

function resolveActivityActor(
    activity_type: string,
    actor: string | null,
): string {
    if (actor) {
        return actor;
    }
    if (activity_type === 'website_enquiry') {
        return 'Website';
    }
    return 'System';
}

function hasCampaignAttribution(lead: Props['lead']): boolean {
    return (
        Boolean(lead.utm_source) ||
        Boolean(lead.utm_medium) ||
        Boolean(lead.utm_campaign) ||
        Boolean(lead.landing_url) ||
        Boolean(lead.referrer) ||
        Boolean(lead.source_channel)
    );
}

function buildLeadWorkflowSteps(status: string): WorkflowStep[] {
    const normalized = status.toLowerCase();

    if (normalized === 'disqualified' || normalized === 'lost') {
        return PIPELINE_ORDER.map((id, position) => ({
            id,
            label: leadStatusLabel(id),
            status: position === 0 ? 'blocked' : 'upcoming',
        }));
    }

    const idx = Math.max(
        0,
        PIPELINE_ORDER.indexOf(normalized as (typeof PIPELINE_ORDER)[number]),
    );

    return PIPELINE_ORDER.map((id, position) => {
        const label = leadStatusLabel(id);
        if (position < idx) {
            return { id, label, status: 'complete' as const };
        }
        if (position === idx) {
            return { id, label, status: 'current' as const };
        }
        return { id, label, status: 'upcoming' as const };
    });
}

export default function CrmLeadShow({
    lead,
    follow_ups,
    activities,
    assignable_users,
    can_assign,
    can_delete = false,
    can_record_direct_payment = false,
    onboarding,
    owner_workspace,
    billing_summary,
    support_summary,
    urls,
    ulip_verify,
}: Props) {
    const { flash, errors } = usePage<{
        flash?: {
            success?: string | null;
            onboarding_accept_url?: string | null;
        };
        errors?: Record<string, string>;
    }>().props;

    const [, copyToClipboard] = useClipboard();
    const [noteDialogOpen, setNoteDialogOpen] = useState(false);
    const [deleteDialogOpen, setDeleteDialogOpen] = useState(false);
    const [revokeDialogOpen, setRevokeDialogOpen] = useState(false);
    const [inviteDialog, setInviteDialog] = useState<'send' | 'resend' | null>(
        null,
    );
    const [statusDialogOpen, setStatusDialogOpen] = useState(false);
    const [nextStatus, setNextStatus] = useState(
        lead.allowed_transitions[0] ?? '',
    );
    const [transitionRemark, setTransitionRemark] = useState('');
    const selectedStatus = lead.allowed_transitions.includes(nextStatus)
        ? nextStatus
        : (lead.allowed_transitions[0] ?? '');
    const interestedLabels =
        lead.interested_product_labels.length > 0
            ? lead.interested_product_labels.join(', ')
            : 'None selected';
    const invitationLabels =
        (onboarding.invitation_product_labels ?? []).length > 0
            ? onboarding.invitation_product_labels!.join(', ')
            : interestedLabels;
    const trialLabels =
        (onboarding.trial?.product_labels ?? []).length > 0
            ? onboarding.trial!.product_labels.join(', ')
            : '—';
    const leadDetails = [
        { label: 'Contact', value: lead.contact_name },
        { label: 'Company', value: lead.company_name ?? '—' },
        { label: 'Status', value: leadStatusLabel(lead.status) },
        { label: 'Email', value: lead.email ?? '—' },
        { label: 'Mobile', value: lead.mobile ?? '—' },
        { label: 'Interested products', value: interestedLabels },
        { label: 'Assignee', value: lead.assignee?.name ?? 'Unassigned' },
    ];
    const inviteDetails = [
        ...leadDetails,
        {
            label: 'Invitation products',
            value: invitationLabels,
        },
        {
            label: 'Trial duration',
            value: `${onboarding.trial_days ?? 15} day(s)`,
        },
    ];
    const [copiedAcceptUrl, setCopiedAcceptUrl] = useState(false);

    const acceptUrl = flash?.onboarding_accept_url ?? null;

    const workflowSteps = useMemo(
        () => buildLeadWorkflowSteps(lead.status),
        [lead.status],
    );

    const canSendInvite = onboarding.can_send;

    async function handleCopyAcceptUrl() {
        if (!acceptUrl) {
            return;
        }
        const ok = await copyToClipboard(acceptUrl);
        setCopiedAcceptUrl(ok);
    }

    return (
        <>
            <Head title={`${lead.contact_name} · lead`} />
            <PageShell
                compact
                title={lead.contact_name}
                description={`${interestedLabels} · ${lead.source}`}
                badges={<WorkspaceStatusBadge status={lead.status} />}
                actions={
                    <div className="flex flex-wrap items-center gap-1.5">
                        {can_record_direct_payment && urls.direct_payment ? (
                            <Button
                                asChild
                                size="sm"
                                className="h-8 px-2.5 text-xs"
                            >
                                <a href={urls.direct_payment}>
                                    Record Payment & Activate Subscription
                                </a>
                            </Button>
                        ) : null}
                        {lead.edit_url ? (
                            <Button
                                asChild
                                variant="outline"
                                size="sm"
                                className="h-8 px-2.5 text-xs"
                            >
                                <a
                                    href={lead.edit_url}
                                    className="inline-flex items-center gap-1.5"
                                >
                                    <Pencil className="size-3.5" aria-hidden />
                                    Edit
                                </a>
                            </Button>
                        ) : null}
                        {can_delete && urls.destroy ? (
                            <Button
                                type="button"
                                variant="destructive"
                                size="sm"
                                className="inline-flex h-8 items-center gap-1.5 px-2.5 text-xs"
                                onClick={() => setDeleteDialogOpen(true)}
                            >
                                <Trash2 className="size-3.5" aria-hidden />
                                Delete
                            </Button>
                        ) : null}
                        <AppIconAction
                            icon={ArrowLeft}
                            label="Back to leads"
                            href={urls.index}
                            variant="outline"
                        />
                    </div>
                }
            >
                <PortalFlashBanner message={flash?.success} />
                <PortalErrorList errors={errors} />

                {acceptUrl ? (
                    <div className="rounded-lg border border-border bg-muted/20 px-3 py-3 text-sm">
                        <p className="font-medium">Onboarding test link</p>
                        <p className="mt-1 text-muted-foreground">
                            Copy the accept URL for local or staging QA (not
                            customer-facing email).
                        </p>
                        <div className="mt-2 flex flex-wrap items-center gap-2">
                            <Input
                                readOnly
                                value={acceptUrl}
                                className="max-w-xl font-mono text-xs"
                            />
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="gap-1.5"
                                onClick={() => void handleCopyAcceptUrl()}
                            >
                                <Copy className="size-4" aria-hidden />
                                {copiedAcceptUrl ? 'Copied' : 'Copy link'}
                            </Button>
                        </div>
                    </div>
                ) : null}

                <WorkflowProgress
                    aria-label="Lead lifecycle"
                    steps={workflowSteps}
                    compact
                />

                <div className="space-y-3">
                    <FormSection
                        title="Lead information"
                        description="Prospect intake, attribution, and CRM status."
                        columns={3}
                        compact
                    >
                        <dl className="contents">
                            <DetailItem
                                compact
                                label="Email"
                                value={lead.email ?? '—'}
                            />
                            <DetailItem
                                compact
                                label="Mobile"
                                value={lead.mobile ?? '—'}
                            />
                            <DetailItem
                                compact
                                label="Company"
                                value={lead.company_name ?? '—'}
                            />
                            <DetailItem
                                compact
                                label="CIN"
                                value={lead.cin ?? '—'}
                            />
                            <DetailItem
                                compact
                                label="State"
                                value={lead.state ?? '—'}
                            />
                            <DetailItem
                                compact
                                label="City"
                                value={lead.city ?? '—'}
                            />
                            <DetailItem
                                compact
                                label="Assignee"
                                value={
                                    lead.assignee
                                        ? lead.assignee.email
                                        : 'Unassigned'
                                }
                            />
                            <DetailItem
                                compact
                                label="Interested products"
                                value={interestedLabels}
                            />
                            {lead.remarks ? (
                                <DetailItem
                                    compact
                                    className="sm:col-span-2 lg:col-span-3"
                                    label="Remarks"
                                    value={lead.remarks}
                                />
                            ) : null}
                            {lead.converted_company ? (
                                <DetailItem
                                    compact
                                    className="sm:col-span-2 lg:col-span-3"
                                    label="Converted company"
                                    value={
                                        <span className="font-medium">
                                            {lead.converted_company.name}
                                        </span>
                                    }
                                />
                            ) : null}
                        </dl>
                    </FormSection>

                    {ulip_verify ? (
                        <LeadUlipVerifySection
                            cin={lead.cin}
                            can_verify={ulip_verify.can_verify}
                            production_blocked={ulip_verify.production_blocked}
                            last_result={ulip_verify.last_result}
                            verify_url={ulip_verify.verify_url}
                            apply_url={ulip_verify.apply_url}
                        />
                    ) : null}

                    {hasCampaignAttribution(lead) ||
                    lead.allowed_transitions.length > 0 ? (
                        <div className="grid items-start gap-3 lg:grid-cols-12">
                            {hasCampaignAttribution(lead) ? (
                                <FormSection
                                    title="Campaign attribution"
                                    description="Values captured at lead intake."
                                    columns={
                                        lead.allowed_transitions.length > 0
                                            ? 2
                                            : 3
                                    }
                                    compact
                                    className={
                                        lead.allowed_transitions.length > 0
                                            ? 'lg:col-span-5'
                                            : 'lg:col-span-12'
                                    }
                                >
                                    <dl className="contents">
                                        {lead.source_channel ? (
                                            <DetailItem
                                                compact
                                                label="Source channel"
                                                value={lead.source_channel}
                                            />
                                        ) : null}
                                        {lead.utm_source ? (
                                            <DetailItem
                                                compact
                                                label="UTM source"
                                                value={lead.utm_source}
                                            />
                                        ) : null}
                                        {lead.utm_medium ? (
                                            <DetailItem
                                                compact
                                                label="UTM medium"
                                                value={lead.utm_medium}
                                            />
                                        ) : null}
                                        {lead.utm_campaign ? (
                                            <DetailItem
                                                compact
                                                label="UTM campaign"
                                                value={lead.utm_campaign}
                                            />
                                        ) : null}
                                        {lead.landing_url ? (
                                            <DetailItem
                                                compact
                                                className="sm:col-span-2"
                                                label="Landing URL"
                                                value={
                                                    <a
                                                        href={lead.landing_url}
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        className="break-all text-[var(--brand-blue)] underline-offset-4 hover:underline"
                                                    >
                                                        {lead.landing_url}
                                                    </a>
                                                }
                                            />
                                        ) : null}
                                        {lead.referrer ? (
                                            <DetailItem
                                                compact
                                                className="sm:col-span-2"
                                                label="Referrer"
                                                value={lead.referrer}
                                            />
                                        ) : null}
                                    </dl>
                                </FormSection>
                            ) : null}

                            {lead.allowed_transitions.length > 0 ? (
                                <form
                                    className={
                                        hasCampaignAttribution(lead)
                                            ? 'space-y-0 lg:col-span-7'
                                            : 'space-y-0 lg:col-span-12'
                                    }
                                    onSubmit={(event) => {
                                        event.preventDefault();
                                        setStatusDialogOpen(true);
                                    }}
                                >
                                    <FormSection
                                        title="Update status"
                                        description="Disqualified and Lost require a remark."
                                        columns={1}
                                        compact
                                    >
                                        <div className="grid items-end gap-2.5 sm:grid-cols-[170px_minmax(0,1fr)_auto]">
                                            <div className="space-y-1">
                                                <Label
                                                    htmlFor="status"
                                                    className="text-xs"
                                                >
                                                    New status
                                                </Label>
                                                <select
                                                    id="status"
                                                    name="status"
                                                    required
                                                    className={selectClass}
                                                    value={selectedStatus}
                                                    onChange={(event) =>
                                                        setNextStatus(
                                                            event.target.value,
                                                        )
                                                    }
                                                >
                                                    {lead.allowed_transitions.map(
                                                        (status) => (
                                                            <option
                                                                key={status}
                                                                value={status}
                                                            >
                                                                {leadStatusLabel(
                                                                    status,
                                                                )}
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                            </div>
                                            <div className="space-y-1">
                                                <Label
                                                    htmlFor="transition-remark"
                                                    className="text-xs"
                                                >
                                                    Remark
                                                </Label>
                                                <Input
                                                    id="transition-remark"
                                                    name="remark"
                                                    className="h-8 text-xs"
                                                    placeholder="Required for Disqualified/Lost"
                                                    value={transitionRemark}
                                                    onChange={(event) =>
                                                        setTransitionRemark(
                                                            event.target.value,
                                                        )
                                                    }
                                                />
                                            </div>
                                            <AppIconAction
                                                icon={Save}
                                                label="Save status"
                                                type="submit"
                                                variant="warning"
                                                size="sm"
                                                className="h-8 gap-1.5 px-3"
                                            >
                                                <span className="text-xs font-medium">
                                                    Save status
                                                </span>
                                            </AppIconAction>
                                        </div>
                                    </FormSection>
                                </form>
                            ) : null}
                        </div>
                    ) : null}

                    {owner_workspace.has_workspace ? null : (
                        <FormSection
                            title="Associated owner and company"
                            description="Customer company workspace is not linked yet."
                            columns={1}
                            compact
                        >
                            <p className="text-xs text-muted-foreground">
                                Not yet created. Use onboarding below to invite
                                the prospect into the customer signup flow, or
                                continue qualifying this lead.
                            </p>
                        </FormSection>
                    )}

                    {owner_workspace.has_workspace ? (
                        <FormSection
                            title="Associated owner and companies"
                            description="Owner account and each company workspace (subscriptions are per company)."
                            columns={1}
                            compact
                        >
                            <dl className="mb-3 grid gap-2 rounded-lg border border-border bg-muted/20 p-3 text-xs sm:grid-cols-3">
                                <DetailItem
                                    compact
                                    label="Owner"
                                    value={
                                        owner_workspace.owner
                                            ? `${owner_workspace.owner.name} · ${owner_workspace.owner.email}`
                                            : '—'
                                    }
                                />
                                <DetailItem
                                    compact
                                    label="Companies"
                                    value={String(
                                        owner_workspace.companies.length,
                                    )}
                                />
                                <DetailItem
                                    compact
                                    label="Converted company"
                                    value={lead.converted_company?.name ?? '—'}
                                />
                            </dl>
                            <ul className="space-y-3">
                                {owner_workspace.companies.map((company) => (
                                    <li
                                        key={company.id}
                                        className="rounded-lg border border-border bg-card p-3 text-xs"
                                    >
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div>
                                                <p className="font-medium">
                                                    {company.name}
                                                    {company.is_converted_from_lead ? (
                                                        <span className="ml-2 text-[11px] font-normal text-muted-foreground">
                                                            (from this lead)
                                                        </span>
                                                    ) : null}
                                                </p>
                                                <p className="mt-0.5 text-muted-foreground">
                                                    GSTIN {company.gstin ?? '—'}{' '}
                                                    · PAN {company.pan ?? '—'}
                                                </p>
                                            </div>
                                            <div className="flex flex-wrap items-center gap-2">
                                                <WorkspaceStatusBadge
                                                    status={
                                                        company.is_active
                                                            ? 'active'
                                                            : 'deactivated'
                                                    }
                                                />
                                                <WorkspaceStatusBadge
                                                    status={
                                                        company.lifecycle_status
                                                    }
                                                />
                                                <Button
                                                    asChild
                                                    variant="outline"
                                                    size="sm"
                                                    className="h-8 text-xs"
                                                >
                                                    <a
                                                        href={
                                                            company.admin_company_url
                                                        }
                                                    >
                                                        Company lifecycle
                                                    </a>
                                                </Button>
                                                {company.direct_payment_url ? (
                                                    <Button
                                                        asChild
                                                        size="sm"
                                                        className="h-8 text-xs"
                                                    >
                                                        <a
                                                            href={
                                                                company.direct_payment_url
                                                            }
                                                        >
                                                            Record payment
                                                        </a>
                                                    </Button>
                                                ) : null}
                                            </div>
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        </FormSection>
                    ) : null}

                    {owner_workspace.companies.length > 0 ? (
                        <FormSection
                            title="Subscription information"
                            description="Modules, plans, and renewal dates per company."
                            columns={1}
                            compact
                        >
                            <ul className="space-y-3">
                                {owner_workspace.companies.map((company) => (
                                    <li
                                        key={`sub-${company.id}`}
                                        className="rounded-lg border border-border bg-muted/15 p-3 text-xs"
                                    >
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="font-medium">
                                                {company.name}
                                            </span>
                                            <WorkspaceStatusBadge
                                                status={
                                                    company.lifecycle_status
                                                }
                                            />
                                            {company.plan_summary ? (
                                                <span className="text-muted-foreground">
                                                    Plan: {company.plan_summary}
                                                </span>
                                            ) : null}
                                            {company.display_date_label &&
                                            company.display_date ? (
                                                <span className="text-muted-foreground">
                                                    {company.display_date_label}{' '}
                                                    {formatDisplayDateSmart(
                                                        company.display_date,
                                                    )}
                                                </span>
                                            ) : null}
                                        </div>
                                        {company.entitlements.active_modules
                                            .length > 0 ? (
                                            <p className="mt-2 text-muted-foreground">
                                                Active modules:{' '}
                                                {company.entitlements.active_modules.join(
                                                    ', ',
                                                )}
                                            </p>
                                        ) : null}
                                        {company.active_subscription ? (
                                            <ul className="mt-2 space-y-1">
                                                {company.active_subscription.items.map(
                                                    (item) => (
                                                        <li
                                                            key={`${company.id}-${item.code ?? item.name}`}
                                                        >
                                                            {item.name}{' '}
                                                            <span className="text-muted-foreground">
                                                                (
                                                                {item.item_type}
                                                                {item.module
                                                                    ? ` · ${item.module}`
                                                                    : ''}
                                                                )
                                                            </span>
                                                        </li>
                                                    ),
                                                )}
                                            </ul>
                                        ) : (
                                            <p className="mt-2 text-muted-foreground">
                                                No active subscription contract
                                                on file.
                                            </p>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </FormSection>
                    ) : null}

                    {owner_workspace.has_workspace ? (
                        <FormSection
                            title="Support tickets"
                            description="Open platform support activity for linked companies."
                            columns={1}
                            compact
                        >
                            <div className="mb-3 flex flex-wrap items-center gap-3 text-xs">
                                <span>
                                    Open tickets:{' '}
                                    <strong>
                                        {support_summary.open_ticket_count}
                                    </strong>
                                </span>
                                <span>
                                    Waiting for customer:{' '}
                                    <strong>
                                        {
                                            support_summary.waiting_for_customer_count
                                        }
                                    </strong>
                                </span>
                                {support_summary.create_url ? (
                                    <Button
                                        asChild
                                        size="sm"
                                        className="h-8 text-xs"
                                    >
                                        <a href={support_summary.create_url}>
                                            Create ticket on behalf
                                        </a>
                                    </Button>
                                ) : null}
                            </div>
                            {support_summary.recent_tickets.length === 0 ? (
                                <p className="text-xs text-muted-foreground">
                                    No support tickets yet.
                                </p>
                            ) : (
                                <ul className="space-y-2">
                                    {support_summary.recent_tickets.map(
                                        (ticket) => (
                                            <li
                                                key={ticket.id}
                                                className="rounded-md border border-border px-2.5 py-2"
                                            >
                                                <div className="flex flex-wrap items-center justify-between gap-2">
                                                    <span>
                                                        {ticket.ticket_number} ·{' '}
                                                        {ticket.subject}
                                                    </span>
                                                    <WorkspaceStatusBadge
                                                        status={ticket.status}
                                                    />
                                                </div>
                                                <p className="mt-0.5 text-muted-foreground">
                                                    {ticket.company_name ?? '—'}
                                                </p>
                                                <a
                                                    href={ticket.show_url}
                                                    className="mt-1 inline-block text-[var(--brand-blue)] underline-offset-4 hover:underline"
                                                >
                                                    Open ticket
                                                </a>
                                            </li>
                                        ),
                                    )}
                                </ul>
                            )}
                        </FormSection>
                    ) : null}

                    <FormSection
                        title="Payment and invoice summary"
                        description="Direct payments and subscription invoices across linked companies."
                        columns={1}
                        compact
                    >
                        <div className="mb-3 flex flex-wrap gap-2">
                            {urls.pre_invoice ? (
                                <Button
                                    asChild
                                    size="sm"
                                    className="h-8 text-xs"
                                >
                                    <a href={urls.pre_invoice}>
                                        Create Pre-Invoice
                                    </a>
                                </Button>
                            ) : null}
                            {can_record_direct_payment &&
                            urls.direct_payment ? (
                                <Button
                                    asChild
                                    size="sm"
                                    variant="outline"
                                    className="h-8 text-xs"
                                >
                                    <a href={urls.direct_payment}>
                                        Record Payment & Activate Subscription
                                    </a>
                                </Button>
                            ) : null}
                        </div>
                        <div className="mb-3">
                            <p className="mb-2 text-xs font-medium">
                                Pre-invoices
                            </p>
                            {(billing_summary.pre_invoices ?? []).length ===
                            0 ? (
                                <p className="text-xs text-muted-foreground">
                                    No pre-invoices generated.
                                </p>
                            ) : (
                                <ul className="space-y-2">
                                    {(billing_summary.pre_invoices ?? []).map(
                                        (preInvoice) => (
                                            <li
                                                key={preInvoice.id}
                                                className="rounded-md border px-2 py-1.5 text-xs"
                                            >
                                                <a
                                                    href={preInvoice.show_url}
                                                    className="font-medium underline-offset-2 hover:underline"
                                                >
                                                    {
                                                        preInvoice.pre_invoice_number
                                                    }
                                                </a>
                                                <span className="text-muted-foreground">
                                                    {' '}
                                                    · {preInvoice.status} ·
                                                    outstanding{' '}
                                                    {
                                                        preInvoice.outstanding_amount
                                                    }
                                                    {preInvoice.subscription_status
                                                        ? ` · subscription ${preInvoice.subscription_status}`
                                                        : ''}
                                                    {preInvoice.final_invoice_number
                                                        ? ` · invoice ${preInvoice.final_invoice_number}`
                                                        : ''}
                                                </span>
                                            </li>
                                        ),
                                    )}
                                </ul>
                            )}
                        </div>
                        <div className="grid gap-3 lg:grid-cols-2">
                            <div>
                                <p className="mb-2 text-xs font-medium">
                                    Recent direct payments
                                </p>
                                {billing_summary.payments.length === 0 ? (
                                    <p className="text-xs text-muted-foreground">
                                        No direct payments recorded.
                                    </p>
                                ) : (
                                    <ul className="space-y-2">
                                        {billing_summary.payments.map(
                                            (payment) => (
                                                <li
                                                    key={payment.id}
                                                    className="rounded-md border border-border px-2.5 py-2"
                                                >
                                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                                        <span>
                                                            {
                                                                payment.company_name
                                                            }{' '}
                                                            · ₹
                                                            {
                                                                payment.amount_received
                                                            }
                                                        </span>
                                                        <WorkspaceStatusBadge
                                                            status={
                                                                payment.verification_status
                                                            }
                                                        />
                                                    </div>
                                                    <p className="mt-0.5 text-muted-foreground">
                                                        {formatDisplayDateSmart(
                                                            payment.payment_date,
                                                        )}{' '}
                                                        · {payment.payment_mode}
                                                    </p>
                                                    <a
                                                        href={payment.show_url}
                                                        className="mt-1 inline-block text-[var(--brand-blue)] underline-offset-4 hover:underline"
                                                    >
                                                        View receipt
                                                    </a>
                                                </li>
                                            ),
                                        )}
                                    </ul>
                                )}
                            </div>
                            <div>
                                <p className="mb-2 text-xs font-medium">
                                    Recent subscription invoices
                                </p>
                                {billing_summary.invoices.length === 0 ? (
                                    <p className="text-xs text-muted-foreground">
                                        No subscription invoices yet.
                                    </p>
                                ) : (
                                    <ul className="space-y-2">
                                        {billing_summary.invoices.map(
                                            (invoice) => (
                                                <li
                                                    key={invoice.id}
                                                    className="rounded-md border border-border px-2.5 py-2"
                                                >
                                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                                        <span>
                                                            {
                                                                invoice.company_name
                                                            }{' '}
                                                            ·{' '}
                                                            {invoice.invoice_number ??
                                                                'Pending number'}
                                                        </span>
                                                        <WorkspaceStatusBadge
                                                            status={
                                                                invoice.status
                                                            }
                                                        />
                                                    </div>
                                                    <p className="mt-0.5 text-muted-foreground">
                                                        {formatDisplayDateSmart(
                                                            invoice.invoice_date,
                                                        )}{' '}
                                                        · {invoice.currency}{' '}
                                                        {invoice.amount}
                                                    </p>
                                                    <a
                                                        href={invoice.show_url}
                                                        className="mt-1 inline-block text-[var(--brand-blue)] underline-offset-4 hover:underline"
                                                    >
                                                        View invoice
                                                    </a>
                                                </li>
                                            ),
                                        )}
                                    </ul>
                                )}
                            </div>
                        </div>
                    </FormSection>

                    <div className="grid items-start gap-3 lg:grid-cols-12">
                        <Form
                            action={urls.follow_up}
                            method="post"
                            className="space-y-0 lg:col-span-5"
                        >
                            <FormSection
                                title="Schedule follow-up"
                                description="Schedule the next touchpoint."
                                columns={2}
                                compact
                            >
                                <div className="space-y-1">
                                    <Label htmlFor="due_at" className="text-xs">
                                        Due at
                                    </Label>
                                    <Input
                                        id="due_at"
                                        type="datetime-local"
                                        name="due_at"
                                        className="h-8 text-xs"
                                        required
                                    />
                                </div>
                                {can_assign ? (
                                    <div className="space-y-1">
                                        <Label
                                            htmlFor="followup-assignee"
                                            className="text-xs"
                                        >
                                            Assignee
                                        </Label>
                                        <select
                                            id="followup-assignee"
                                            name="assigned_to_user_id"
                                            className={selectClass}
                                            defaultValue={
                                                lead.assignee?.id ?? ''
                                            }
                                        >
                                            <option value="">
                                                Lead assignee / me
                                            </option>
                                            {assignable_users.map((user) => (
                                                <option
                                                    key={user.id}
                                                    value={user.id}
                                                >
                                                    {user.name}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                ) : null}
                                <div className="space-y-1 sm:col-span-2">
                                    <Label
                                        htmlFor="followup-notes"
                                        className="text-xs"
                                    >
                                        Notes
                                    </Label>
                                    <textarea
                                        id="followup-notes"
                                        name="notes"
                                        rows={2}
                                        className={textareaClass}
                                    />
                                </div>
                                <div className="sm:col-span-2">
                                    <Button
                                        type="submit"
                                        variant="default"
                                        size="sm"
                                        className="h-8 text-xs"
                                    >
                                        Schedule follow-up
                                    </Button>
                                </div>
                            </FormSection>
                        </Form>

                        <FormSection
                            title="Scheduled follow-ups"
                            columns={1}
                            compact
                            className="lg:col-span-7"
                        >
                            <ul className="space-y-2">
                                {follow_ups.length === 0 ? (
                                    <li className="text-xs text-muted-foreground">
                                        No follow-ups scheduled.
                                    </li>
                                ) : (
                                    follow_ups.map((followUp) => (
                                        <li
                                            key={followUp.id}
                                            className="rounded-lg border border-border bg-muted/20 p-2.5 text-xs"
                                        >
                                            <div className="flex flex-wrap items-center gap-2">
                                                <span className="font-medium">
                                                    Due {followUp.due_at ?? '—'}
                                                </span>
                                                {followUp.is_overdue ? (
                                                    <WorkspaceStatusBadge status="overdue" />
                                                ) : null}
                                            </div>
                                            <p className="mt-0.5 text-muted-foreground">
                                                {followUp.assignee ??
                                                    'Unassigned'}
                                                {followUp.notes
                                                    ? ` · ${followUp.notes}`
                                                    : ''}
                                            </p>
                                            {followUp.completed_at ? (
                                                <p className="mt-0.5 text-muted-foreground">
                                                    Completed{' '}
                                                    {followUp.completed_at}
                                                    {followUp.completion_notes
                                                        ? ` · ${followUp.completion_notes}`
                                                        : ''}
                                                </p>
                                            ) : followUp.complete_url ? (
                                                <Form
                                                    action={
                                                        followUp.complete_url
                                                    }
                                                    method="post"
                                                    className="mt-2 flex flex-wrap items-end gap-2"
                                                >
                                                    <div className="w-full min-w-0 flex-1 space-y-1 sm:min-w-[12rem]">
                                                        <Label
                                                            htmlFor={`complete-${followUp.id}`}
                                                            className="text-xs"
                                                        >
                                                            Completion remark
                                                        </Label>
                                                        <Input
                                                            id={`complete-${followUp.id}`}
                                                            name="remark"
                                                            className="h-8 text-xs"
                                                        />
                                                    </div>
                                                    <AppIconAction
                                                        icon={Check}
                                                        label="Complete follow-up"
                                                        type="submit"
                                                        variant="default"
                                                        size="sm"
                                                    />
                                                </Form>
                                            ) : null}
                                        </li>
                                    ))
                                )}
                            </ul>
                        </FormSection>
                    </div>

                    {can_assign ? (
                        <Form
                            action={urls.assign}
                            method="post"
                            className="space-y-0"
                        >
                            <FormSection
                                title="Assign lead"
                                description="Route ownership with a mandatory remark."
                                columns={1}
                                compact
                            >
                                <div className="grid items-end gap-2.5 sm:grid-cols-[260px_minmax(0,1fr)_auto]">
                                    <div className="space-y-1">
                                        <Label
                                            htmlFor="assigned_to_user_id"
                                            className="text-xs"
                                        >
                                            Assignee
                                        </Label>
                                        <select
                                            id="assigned_to_user_id"
                                            name="assigned_to_user_id"
                                            required
                                            className={selectClass}
                                            defaultValue={
                                                lead.assignee?.id ?? ''
                                            }
                                        >
                                            <option value="" disabled>
                                                Select internal user
                                            </option>
                                            {assignable_users.map((user) => (
                                                <option
                                                    key={user.id}
                                                    value={user.id}
                                                >
                                                    {user.name} ({user.email})
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <div className="space-y-1">
                                        <Label
                                            htmlFor="assign-remark"
                                            className="text-xs"
                                        >
                                            Remark
                                        </Label>
                                        <Input
                                            id="assign-remark"
                                            name="remark"
                                            required
                                            className="h-8 text-xs"
                                            placeholder="Mandatory handover remark"
                                        />
                                    </div>
                                    <AppIconAction
                                        icon={UserPlus}
                                        label="Assign lead"
                                        type="submit"
                                        variant="default"
                                        size="sm"
                                        className="h-8 gap-1.5 px-3"
                                    >
                                        <span className="text-xs font-medium">
                                            Assign
                                        </span>
                                    </AppIconAction>
                                </div>
                            </FormSection>
                        </Form>
                    ) : (
                        <p className="rounded-lg border border-border bg-muted/20 px-3 py-3 text-xs text-muted-foreground">
                            Assignment is not available for this lead in its
                            current status.
                        </p>
                    )}

                    <FormSection
                        title="CRM notes and activity"
                        description="Newest first. Notes are visually distinct from system events."
                        columns={1}
                        compact
                    >
                        <div className="mb-2.5">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="h-8 gap-1.5 px-2.5 text-xs"
                                onClick={() => setNoteDialogOpen(true)}
                            >
                                <Plus className="size-3.5" aria-hidden />
                                Add note
                            </Button>
                        </div>

                        {activities.length === 0 ? (
                            <p className="text-xs text-muted-foreground">
                                No activity yet.
                            </p>
                        ) : (
                            <ul className="relative space-y-0">
                                {activities.map((activity, index) => (
                                    <li
                                        key={activity.id}
                                        className="relative flex gap-2.5 pb-2.5"
                                    >
                                        {index < activities.length - 1 ? (
                                            <span
                                                className="absolute top-3 left-[9px] h-[calc(100%-0.25rem)] w-px bg-border"
                                                aria-hidden
                                            />
                                        ) : null}
                                        <span
                                            className={
                                                activity.is_note
                                                    ? 'relative z-1 mt-1 size-[18px] shrink-0 rounded-full bg-[#2D8CFF] ring-2 ring-card'
                                                    : activity.activity_type ===
                                                        'website_enquiry'
                                                      ? 'relative z-1 mt-1 size-[18px] shrink-0 rounded-full bg-[var(--brand-blue)] ring-2 ring-card'
                                                      : 'relative z-1 mt-1 size-[18px] shrink-0 rounded-full bg-[var(--brand-green)] ring-2 ring-card'
                                            }
                                            aria-hidden
                                        />
                                        <div
                                            className={
                                                activity.is_note
                                                    ? 'min-w-0 flex-1 rounded-md border border-[#2D8CFF]/30 bg-[#2D8CFF]/5 px-2.5 py-1.5 text-xs'
                                                    : activity.activity_type ===
                                                        'website_enquiry'
                                                      ? 'min-w-0 flex-1 rounded-md border border-[var(--brand-blue)]/30 bg-[var(--brand-blue)]/5 px-2.5 py-1.5 text-xs'
                                                      : 'min-w-0 flex-1 rounded-md border border-border bg-muted/20 px-2.5 py-1.5 text-xs'
                                            }
                                        >
                                            {activity.activity_type ===
                                            'website_enquiry' ? (
                                                <span className="inline-flex items-center rounded-full bg-[var(--brand-blue)]/15 px-2 py-0.5 text-[11px] font-semibold text-[var(--brand-blue)]">
                                                    Website enquiry
                                                </span>
                                            ) : (
                                                <span className="font-medium">
                                                    {formatActivityType(
                                                        activity.activity_type,
                                                        activity.is_note,
                                                    )}
                                                </span>
                                            )}
                                            {activity.body ? (
                                                <p className="mt-0.5 whitespace-pre-wrap">
                                                    {activity.body}
                                                </p>
                                            ) : null}
                                            <p className="mt-0.5 text-[11px] text-muted-foreground">
                                                {resolveActivityActor(
                                                    activity.activity_type,
                                                    activity.actor,
                                                )}
                                                {activity.created_at
                                                    ? ` · ${activity.created_at}`
                                                    : ''}
                                            </p>
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </FormSection>

                    <LeadNoteDialog
                        open={noteDialogOpen}
                        onOpenChange={setNoteDialogOpen}
                        url={urls.note}
                        lead={leadDetails}
                    />

                    <FormSection
                        title="Onboarding invitation"
                        description="Customer completes account setup via the public website flow."
                        columns={3}
                        compact
                    >
                        <dl className="contents">
                            <DetailItem
                                compact
                                label="Status"
                                value={
                                    <WorkspaceStatusBadge
                                        status={onboarding.status}
                                    />
                                }
                            />
                            <DetailItem
                                compact
                                label="Recipient"
                                value={onboarding.recipient ?? '—'}
                            />
                            <DetailItem
                                compact
                                label="Sent at"
                                value={onboarding.sent_at ?? '—'}
                            />
                            <DetailItem
                                compact
                                label="Expires at"
                                value={onboarding.expires_at ?? '—'}
                            />
                            <DetailItem
                                compact
                                label="Completed at"
                                value={onboarding.completed_at ?? '—'}
                            />
                            <DetailItem
                                compact
                                label="Delivery"
                                value={
                                    onboarding.delivery_status ? (
                                        <WorkspaceStatusBadge
                                            status={onboarding.delivery_status}
                                        />
                                    ) : (
                                        '—'
                                    )
                                }
                            />
                            <DetailItem
                                compact
                                label="Invitation products"
                                value={
                                    (onboarding.invitation_product_labels ?? [])
                                        .length > 0
                                        ? onboarding.invitation_product_labels!.join(
                                              ', ',
                                          )
                                        : '—'
                                }
                            />
                            <DetailItem
                                compact
                                label="Trial products"
                                value={trialLabels}
                            />
                            <DetailItem
                                compact
                                label="Trial window"
                                value={
                                    onboarding.trial?.starts_at &&
                                    onboarding.trial?.ends_at
                                        ? `${onboarding.trial.starts_at} → ${onboarding.trial.ends_at}`
                                        : '—'
                                }
                            />
                            <DetailItem
                                compact
                                label="Remaining trial days"
                                value={
                                    onboarding.trial?.remaining_days !==
                                        undefined &&
                                    onboarding.trial?.remaining_days !== null
                                        ? `${onboarding.trial.remaining_days} day(s)`
                                        : '—'
                                }
                            />
                        </dl>

                        <div className="flex flex-wrap gap-2 sm:col-span-2 lg:col-span-3">
                            {canSendInvite ? (
                                <Button
                                    type="button"
                                    variant="default"
                                    size="sm"
                                    className="h-8 gap-1.5 px-3 text-xs"
                                    onClick={() => setInviteDialog('send')}
                                >
                                    <Mail className="size-3.5" aria-hidden />
                                    Send onboarding invite
                                </Button>
                            ) : null}
                            {onboarding.can_resend ? (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    className="h-8 gap-1.5 px-3 text-xs"
                                    onClick={() => setInviteDialog('resend')}
                                >
                                    <RotateCcw
                                        className="size-3.5"
                                        aria-hidden
                                    />
                                    Resend invite
                                </Button>
                            ) : null}
                        </div>
                        <LeadInviteSendDialog
                            open={inviteDialog !== null}
                            onOpenChange={(next) => {
                                if (!next) {
                                    setInviteDialog(null);
                                }
                            }}
                            url={
                                inviteDialog === 'resend'
                                    ? urls.invite_resend
                                    : urls.invite
                            }
                            lead={inviteDetails}
                            recipient={
                                (inviteDialog === 'resend'
                                    ? onboarding.recipient
                                    : lead.email) ?? '—'
                            }
                            resend={inviteDialog === 'resend'}
                        />

                        {onboarding.can_revoke ? (
                            <div className="sm:col-span-2 lg:col-span-3">
                                <Button
                                    type="button"
                                    variant="destructive"
                                    size="sm"
                                    className="h-8 gap-1.5 px-3 text-xs"
                                    onClick={() => setRevokeDialogOpen(true)}
                                >
                                    <XCircle className="size-3.5" aria-hidden />
                                    Revoke invitation
                                </Button>
                                <LeadInviteRevokeDialog
                                    open={revokeDialogOpen}
                                    onOpenChange={setRevokeDialogOpen}
                                    url={urls.invite_revoke}
                                    lead={leadDetails}
                                    recipient={onboarding.recipient ?? '—'}
                                />
                            </div>
                        ) : null}

                        {!lead.email ? (
                            <p className="text-xs text-muted-foreground sm:col-span-2 lg:col-span-3">
                                Add an email on this lead before sending an
                                onboarding invite.
                            </p>
                        ) : null}
                    </FormSection>
                </div>

                {can_delete && urls.destroy ? (
                    <LeadDeleteDialog
                        open={deleteDialogOpen}
                        onOpenChange={setDeleteDialogOpen}
                        url={urls.destroy}
                        lead={leadDetails}
                        contactName={lead.contact_name}
                    />
                ) : null}
                {lead.allowed_transitions.length > 0 ? (
                    <LeadStatusDialog
                        open={statusDialogOpen}
                        onOpenChange={setStatusDialogOpen}
                        url={urls.transition}
                        lead={leadDetails}
                        currentStatus={lead.status}
                        nextStatus={selectedStatus}
                        remark={transitionRemark}
                        onChanged={() => setTransitionRemark('')}
                    />
                ) : null}
            </PageShell>
        </>
    );
}
