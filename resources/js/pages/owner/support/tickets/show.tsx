import { Form, Head, Link, usePage } from '@inertiajs/react';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { PortalFlashBanner } from '@/components/admin/portal-feedback';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

type Message = {
    id: string;
    body: string;
    author: string;
    created_at: string | null;
};

type Props = {
    ticket: {
        id: string;
        ticket_number: string;
        subject: string;
        status: string;
        priority: string;
        category: string | null;
        company_name: string;
        created_at: string | null;
    };
    messages: Message[];
    can_reply: boolean;
    urls: { index: string; reply: string };
};

const textareaClass =
    'min-h-24 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs';

export default function OwnerSupportTicketShow({
    ticket,
    messages,
    can_reply,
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
                        <Link href={urls.index}>Back to tickets</Link>
                    </Button>
                }
            >
                <PortalFlashBanner flash={flash} />
                <div className="mb-6 flex flex-wrap gap-3 text-sm text-muted-foreground">
                    <span>{ticket.company_name}</span>
                    <WorkspaceStatusBadge status={ticket.status} />
                    <span>{ticket.priority}</span>
                    {ticket.category ? <span>{ticket.category}</span> : null}
                </div>
                <div className="space-y-4">
                    {messages.map((message) => (
                        <div
                            key={message.id}
                            className="rounded-lg border p-4"
                        >
                            <ul className="mb-2 text-xs text-muted-foreground">
                                <li>{message.author}</li>
                                <li>{message.created_at}</li>
                            </ul>
                            <p className="whitespace-pre-wrap text-sm">
                                {message.body}
                            </p>
                        </div>
                    ))}
                </div>
                {can_reply ? (
                    <Form
                        action={urls.reply}
                        method="post"
                        className="mt-8 space-y-3"
                    >
                        <Label htmlFor="body">Reply to Support</Label>
                        <textarea
                            id="body"
                            name="body"
                            className={textareaClass}
                            required
                        />
                        <Button type="submit">Send Reply</Button>
                    </Form>
                ) : null}
            </PageShell>
        </>
    );
}