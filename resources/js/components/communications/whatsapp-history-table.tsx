import { Link } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatDisplayDateSmart } from '@/lib/dates';

export type WhatsAppMessageRow = {
    id: string;
    message: string;
    reference: string | null;
    recipient_name: string | null;
    recipient_phone: string;
    branch_name: string | null;
    sent_by: string;
    status: string;
    problem: string | null;
    meta_message_id: string | null;
    created_at: string | null;
    delivered_at: string | null;
    read_at: string | null;
    company_name?: string | null;
};

export type WhatsAppMessagePage = {
    data: WhatsAppMessageRow[];
    prev_page_url: string | null;
    next_page_url: string | null;
};

export function WhatsAppHistoryTable({
    messages,
    showCompany = false,
}: {
    messages: WhatsAppMessagePage;
    showCompany?: boolean;
}) {
    if (messages.data.length === 0) {
        return (
            <p className="rounded-xl border bg-card p-6 text-center text-sm text-muted-foreground">
                No WhatsApp messages found.
            </p>
        );
    }

    return (
        <>
            <div className="overflow-x-auto rounded-xl border bg-card">
                <table className="w-full min-w-[760px] text-left text-sm">
                    <thead className="border-b text-xs text-muted-foreground">
                        <tr>
                            <th className="px-4 py-2 font-medium">Date</th>
                            {showCompany && (
                                <th className="px-4 py-2 font-medium">
                                    Company
                                </th>
                            )}
                            <th className="px-4 py-2 font-medium">Message</th>
                            <th className="px-4 py-2 font-medium">Recipient</th>
                            <th className="px-4 py-2 font-medium">Sent by</th>
                            <th className="px-4 py-2 font-medium">Status</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y">
                        {messages.data.map((row) => (
                            <tr key={row.id} className="align-top">
                                <td className="px-4 py-2.5 whitespace-nowrap">
                                    {formatDisplayDateSmart(row.created_at)}
                                </td>
                                {showCompany && (
                                    <td className="px-4 py-2.5">
                                        {row.company_name ?? '—'}
                                        {row.branch_name && (
                                            <p className="text-xs text-muted-foreground">
                                                {row.branch_name}
                                            </p>
                                        )}
                                    </td>
                                )}
                                <td className="px-4 py-2.5">
                                    {row.message}
                                    {row.reference && (
                                        <p className="text-xs text-muted-foreground">
                                            {row.reference}
                                        </p>
                                    )}
                                </td>
                                <td className="px-4 py-2.5">
                                    {row.recipient_name ?? '—'}
                                    <p className="text-xs text-muted-foreground">
                                        {row.recipient_phone}
                                    </p>
                                </td>
                                <td className="px-4 py-2.5">{row.sent_by}</td>
                                <td className="max-w-xs px-4 py-2.5">
                                    <WorkspaceStatusBadge status={row.status} />
                                    {row.problem && (
                                        <p className="mt-1 text-xs text-destructive">
                                            {row.problem}
                                        </p>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {(messages.prev_page_url || messages.next_page_url) && (
                <nav
                    aria-label="Message history pages"
                    className="flex justify-end gap-2"
                >
                    <PageLink url={messages.prev_page_url} label="Previous" />
                    <PageLink url={messages.next_page_url} label="Next" />
                </nav>
            )}
        </>
    );
}

function PageLink({ url, label }: { url: string | null; label: string }) {
    return url ? (
        <Button asChild size="sm" variant="outline">
            <Link href={url} preserveScroll>
                {label}
            </Link>
        </Button>
    ) : (
        <Button size="sm" variant="outline" disabled>
            {label}
        </Button>
    );
}
