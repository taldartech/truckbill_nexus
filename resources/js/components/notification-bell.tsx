import { Link, router, usePage } from '@inertiajs/react';
import { Bell } from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { formatDisplayDateTime } from '@/lib/dates';

type NotificationRow = {
    id: string;
    category: string;
    title: string;
    body: string;
    read_at: string | null;
    created_at: string | null;
    source_url: string | null;
    mark_read_url: string;
};

type NotificationShare = {
    unread_count: number;
    index_url: string;
    mark_all_read_url: string;
    recent: NotificationRow[];
};

type PageProps = {
    notificationBell: NotificationShare | null;
};

export function NotificationBell() {
    const { notificationBell } = usePage<PageProps>().props;

    if (!notificationBell) {
        return null;
    }

    const { unread_count, index_url, mark_all_read_url, recent } =
        notificationBell;
    const recentItems = recent ?? [];

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    className="relative h-9 w-9"
                    aria-label={
                        unread_count > 0
                            ? `${unread_count} unread notifications`
                            : 'Notifications'
                    }
                >
                    <Bell className="size-5" />
                    {unread_count > 0 ? (
                        <span className="absolute -top-0.5 -right-0.5 inline-flex min-h-4 min-w-4 items-center justify-center rounded-full bg-destructive px-1 text-[10px] font-semibold text-destructive-foreground">
                            {unread_count > 9 ? '9+' : unread_count}
                        </span>
                    ) : null}
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-80">
                <DropdownMenuLabel className="flex items-center justify-between gap-2">
                    <span>Notifications</span>
                    {unread_count > 0 ? (
                        <Button
                            type="button"
                            variant="link"
                            className="h-auto p-0 text-xs"
                            onClick={() =>
                                router.post(
                                    mark_all_read_url,
                                    {},
                                    { preserveScroll: true },
                                )
                            }
                        >
                            Mark all read
                        </Button>
                    ) : null}
                </DropdownMenuLabel>
                <DropdownMenuSeparator />
                {recentItems.length === 0 ? (
                    <p className="px-2 py-3 text-sm text-muted-foreground">
                        No notifications yet.
                    </p>
                ) : (
                    recentItems.map((row) => (
                        <DropdownMenuItem
                            key={row.id}
                            className="flex flex-col items-start gap-1 py-2"
                            asChild
                        >
                            <div className="w-full">
                                <div className="flex w-full items-start justify-between gap-2">
                                    <div className="min-w-0">
                                        <p
                                            className={`truncate text-sm font-medium ${row.read_at ? 'text-muted-foreground' : ''}`}
                                        >
                                            {row.title}
                                        </p>
                                        <p className="line-clamp-2 text-xs text-muted-foreground">
                                            {row.body}
                                        </p>
                                        <p className="text-[11px] text-muted-foreground">
                                            {row.category}
                                            {row.created_at
                                                ? ` · ${formatDisplayDateTime(row.created_at)}`
                                                : ''}
                                        </p>
                                    </div>
                                    {row.read_at === null ? (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            className="h-7 shrink-0 px-2 text-xs"
                                            onClick={(event) => {
                                                event.preventDefault();
                                                event.stopPropagation();
                                                router.post(
                                                    row.mark_read_url,
                                                    {},
                                                    {
                                                        preserveScroll: true,
                                                    },
                                                );
                                            }}
                                        >
                                            Read
                                        </Button>
                                    ) : null}
                                </div>
                                {row.source_url ? (
                                    <Link
                                        href={row.source_url}
                                        className="mt-1 text-xs font-medium text-[#2D8CFF] underline-offset-4 hover:underline"
                                    >
                                        Open source
                                    </Link>
                                ) : null}
                            </div>
                        </DropdownMenuItem>
                    ))
                )}
                <DropdownMenuSeparator />
                <DropdownMenuItem asChild>
                    <Link
                        href={index_url}
                        className="w-full text-center text-sm font-medium"
                    >
                        View all notifications
                    </Link>
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
