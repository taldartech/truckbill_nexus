import { Head, Link, router } from '@inertiajs/react';
import { Bell } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatDisplayDateTime } from '@/lib/dates';

type NotificationRow = {
    id: string;
    category: string;
    title: string;
    body: string;
    read_at: string | null;
    created_at: string | null;
    action_url?: string | null;
    mark_read_url: string;
};

type Props = {
    filters: { category: string; read: string };
    unread_count: number;
    notifications: {
        data: NotificationRow[];
        meta: { current_page: number; last_page: number; total: number };
    };
    links: { index: string; mark_all_read: string };
};

export default function NotificationsIndex({
    filters,
    unread_count,
    notifications,
    links,
}: Props) {
    const applyFilter = (read: string) => {
        router.get(
            links.index,
            { ...filters, read },
            { preserveState: true, replace: true },
        );
    };

    return (
        <>
            <Head title="Notifications" />
            <div className="mx-auto max-w-3xl space-y-4 p-4">
                <header className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex items-center gap-2">
                        <Bell className="size-5" aria-hidden />
                        <h1 className="text-base font-semibold">
                            Notifications
                        </h1>
                        <WorkspaceStatusBadge
                            status={
                                unread_count > 0
                                    ? `${unread_count} unread`
                                    : 'All read'
                            }
                        />
                    </div>
                    <div className="flex gap-2">
                        <Button
                            type="button"
                            variant={
                                filters.read === 'unread'
                                    ? 'default'
                                    : 'outline'
                            }
                            size="sm"
                            onClick={() => applyFilter('unread')}
                        >
                            Unread
                        </Button>
                        <Button
                            type="button"
                            variant={
                                filters.read === 'all' ? 'default' : 'outline'
                            }
                            size="sm"
                            onClick={() => applyFilter('all')}
                        >
                            All
                        </Button>
                        <Button asChild variant="secondary" size="sm">
                            <Link
                                href={links.mark_all_read}
                                method="post"
                                as="button"
                            >
                                Mark all read
                            </Link>
                        </Button>
                    </div>
                </header>

                <ul className="space-y-3">
                    {notifications.data.map((row) => (
                        <li
                            key={row.id}
                            className="rounded-xl border border-border bg-card p-4"
                        >
                            <div className="flex flex-wrap items-start justify-between gap-2">
                                <div>
                                    <p className="text-sm font-medium">
                                        {row.title}
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        {row.category}
                                        {row.created_at
                                            ? ` · ${formatDisplayDateTime(row.created_at)}`
                                            : ''}
                                    </p>
                                </div>
                                <WorkspaceStatusBadge
                                    status={row.read_at ? 'Read' : 'Unread'}
                                />
                            </div>
                            <p className="mt-2 text-sm text-muted-foreground">
                                {row.body}
                            </p>
                            <div className="mt-2 flex flex-wrap items-center gap-4">
                                {row.action_url ? (
                                    <Button
                                        asChild
                                        variant="link"
                                        className="h-auto p-0"
                                    >
                                        <Link href={row.action_url}>
                                            Open record
                                        </Link>
                                    </Button>
                                ) : null}
                                {!row.read_at ? (
                                    <Button
                                        asChild
                                        variant="link"
                                        className="h-auto p-0"
                                    >
                                        <Link
                                            href={row.mark_read_url}
                                            method="post"
                                            as="button"
                                        >
                                            Mark as read
                                        </Link>
                                    </Button>
                                ) : null}
                            </div>
                        </li>
                    ))}
                </ul>
                {notifications.data.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No notifications match this filter.
                    </p>
                ) : null}
            </div>
        </>
    );
}
