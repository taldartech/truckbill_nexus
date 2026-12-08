import { Form, Head, Link, usePage } from '@inertiajs/react';
import {
    SupportAttachmentField,
    SupportAttachmentList,
    type SupportAttachmentLimits,
    type SupportMessageAttachment,
} from '@/components/support/support-attachment-field';
import { PortalFlashBanner } from '@/components/admin/portal-feedback';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

type Message = {
    id: string;
    body: string;
    visibility: string;
    author: string;
    created_at: string | null;
    attachments: SupportMessageAttachment[];
};

type Props = {
    ticket: {
        id: string;
        ticket_number: string;
        subject: string;
        description: string;
        status: string;
        priority: string;
        source: string;
        company_name: string | null;
        branch_name: string | null;
        category: string | null;
        assignee: string | null;
        allowed_transitions: string[];
    };
    messages: Message[];
    assignable_users: { id: number; name: string; email: string }[];
    attachment_limits: SupportAttachmentLimits;
    urls: {
        index: string;
        assign: string;
        reply: string;
        internal_note: string;
        transition: string;
        escalate: string;
    };
};

const fieldClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs';
const textareaClass =
    'min-h-20 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs';

export default function AdminSupportTicketShow({
    ticket,
    messages,
    assignable_users,
    attachment_limits,
    urls,
}: Props) {
    const { flash } = usePage<{
        flash?: { success?: string | null };
    }>().props;

    return (
        <>
            <Head title={ticket.ticket_number} />
            <PageShell
                title={ticket.ticket_number}
                description={ticket.subject}
                actions={
                    <Button variant="outline" asChild>
                        <Link href={urls.index}>All tickets</Link>
                    </Button>
                }
            >
                <PortalFlashBanner message={flash?.success} />
                <ConfigurationSummary ticket={ticket} />
                <Conversation messages={messages} />
                <div className="mt-8 grid gap-8 lg:grid-cols-2">
                    <AssignForm
                        assignable_users={assignable_users}
                        assign_url={urls.assign}
                    />
                    <StatusForm
                        allowed={ticket.allowed_transitions}
                        transition_url={urls.transition}
                    />
                </div>
                <ReplyForms
                    reply_url={urls.reply}
                    internal_note_url={urls.internal_note}
                    escalate_url={urls.escalate}
                    attachment_limits={attachment_limits}
                />
            </PageShell>
        </>
    );
}

function ConfigurationSummary({ ticket }: { ticket: Props['ticket'] }) {
    return (
        <div className="mb-6 flex flex-wrap gap-3 text-sm text-muted-foreground">
            <WorkspaceStatusBadge status={ticket.status} />
            <span>{ticket.priority}</span>
            <span>{ticket.source}</span>
            {ticket.company_name ? <span>{ticket.company_name}</span> : null}
            {ticket.branch_name ? <span>{ticket.branch_name}</span> : null}
            {ticket.category ? <span>{ticket.category}</span> : null}
            {ticket.assignee ? <span>Assignee: {ticket.assignee}</span> : null}
        </div>
    );
}

function Conversation({ messages }: { messages: Message[] }) {
    return (
        <div className="space-y-3">
            {messages.map((message) => (
                <div
                    key={message.id}
                    className={`rounded-lg border p-4 ${
                        message.visibility === 'internal'
                            ? 'border-amber-200 bg-amber-50/50 dark:border-amber-900 dark:bg-amber-950/20'
                            : ''
                    }`}
                >
                    <div className="mb-2 text-xs text-muted-foreground">
                        {message.author} · {message.visibility} ·{' '}
                        {message.created_at}
                    </div>
                    <p className="text-sm whitespace-pre-wrap">
                        {message.body}
                    </p>
                    <SupportAttachmentList
                        attachments={message.attachments ?? []}
                    />
                </div>
            ))}
        </div>
    );
}

function AssignForm({
    assignable_users,
    assign_url,
}: {
    assignable_users: Props['assignable_users'];
    assign_url: string;
}) {
    return (
        <Form action={assign_url} method="post" className="space-y-3">
            <h3 className="font-medium">Assignment</h3>
            <Label htmlFor="assigned_to_user_id">Assignee</Label>
            <select
                id="assigned_to_user_id"
                name="assigned_to_user_id"
                className={fieldClass}
            >
                <option value="">Unassigned</option>
                {assignable_users.map((user) => (
                    <option key={user.id} value={user.id}>
                        {user.name} ({user.email})
                    </option>
                ))}
            </select>
            <Label htmlFor="assign_remark">Remark</Label>
            <input
                id="assign_remark"
                name="remark"
                className={fieldClass}
                placeholder="Optional"
            />
            <Button type="submit">Update assignment</Button>
        </Form>
    );
}

function StatusForm({
    allowed,
    transition_url,
}: {
    allowed: string[];
    transition_url: string;
}) {
    return (
        <Form action={transition_url} method="post" className="space-y-3">
            <h3 className="font-medium">Status</h3>
            <Label htmlFor="status">Transition</Label>
            <select id="status" name="status" className={fieldClass} required>
                {allowed.map((status) => (
                    <option key={status} value={status}>
                        {status}
                    </option>
                ))}
            </select>
            <Label htmlFor="status_remark">Remark</Label>
            <input
                id="status_remark"
                name="remark"
                className={fieldClass}
                placeholder="Required for reopen"
            />
            <Button type="submit">Update status</Button>
        </Form>
    );
}

function ReplyForms({
    reply_url,
    internal_note_url,
    escalate_url,
    attachment_limits,
}: {
    reply_url: string;
    internal_note_url: string;
    escalate_url: string;
    attachment_limits: SupportAttachmentLimits;
}) {
    return (
        <div className="mt-8 grid gap-8 lg:grid-cols-2">
            <Form
                action={reply_url}
                method="post"
                encType="multipart/form-data"
                className="space-y-3"
            >
                {({ errors }) => (
                    <>
                        <h3 className="font-medium">Customer-visible reply</h3>
                        <textarea
                            name="body"
                            className={textareaClass}
                            required
                        />
                        <input
                            type="hidden"
                            name="customer_visible"
                            value="1"
                        />
                        <SupportAttachmentField
                            limits={attachment_limits}
                            error={
                                typeof errors.attachments === 'string'
                                    ? errors.attachments
                                    : undefined
                            }
                        />
                        <Button type="submit">Post reply</Button>
                    </>
                )}
            </Form>
            <Form
                action={internal_note_url}
                method="post"
                encType="multipart/form-data"
                className="space-y-3"
            >
                {({ errors }) => (
                    <>
                        <h3 className="font-medium">Internal note</h3>
                        <textarea
                            name="body"
                            className={textareaClass}
                            required
                        />
                        <SupportAttachmentField
                            limits={attachment_limits}
                            error={
                                typeof errors.attachments === 'string'
                                    ? errors.attachments
                                    : undefined
                            }
                        />
                        <Button type="submit">Add internal note</Button>
                    </>
                )}
            </Form>
            <Form action={escalate_url} method="post" className="space-y-3">
                <h3 className="font-medium">Escalate</h3>
                <textarea
                    name="remark"
                    className={textareaClass}
                    placeholder="Optional escalation context"
                />
                <Button type="submit" variant="destructive">
                    Escalate to urgent
                </Button>
            </Form>
        </div>
    );
}
