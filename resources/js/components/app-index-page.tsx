import type { FormEvent, ReactNode } from 'react';
import { PageHeaderBackActions } from '@/components/app-back-button';
import { AppCardHeader } from '@/components/app-card-header';
import { cn } from '@/lib/utils';

export function AppIndexPage({
    children,
    className,
}: {
    children: ReactNode;
    className?: string;
}) {
    return (
        <div
            className={cn(
                'app-index-page app-index-page--standard app-index-page--register w-full min-w-0',
                className,
            )}
        >
            {children}
        </div>
    );
}

export function AppIndexListCard({
    title,
    titleAs,
    toolbar,
    backHref,
    backLabel = 'Back',
    children,
    className,
}: {
    title: ReactNode;
    /** Register pages use the card title as the page heading. */
    titleAs?: 'h1' | 'h2';
    toolbar?: ReactNode;
    backHref?: string | null;
    backLabel?: string;
    children: ReactNode;
    className?: string;
}) {
    return (
        <div
            className={cn(
                'app-index-list-card overflow-hidden rounded-lg border border-[#e5e7eb] bg-white shadow-none',
                className,
            )}
        >
            <AppCardHeader
                className="app-index-list-card__header bg-[linear-gradient(135deg,#2fb36f_0%,#23965c_100%)] px-3 py-2.5 text-white sm:min-h-[calc(32px+1.25rem)] sm:items-center sm:px-4"
                title={title}
                titleAs={titleAs}
                titleClassName="text-[0.95rem] font-semibold tracking-normal text-white"
                actions={
                    toolbar || backHref ? (
                        <PageHeaderBackActions
                            actions={toolbar}
                            backHref={backHref}
                            backLabel={backLabel}
                        />
                    ) : null
                }
                actionsClassName="app-index-card-toolbar gap-2"
            />
            <div className="app-index-list-card__body min-w-0 overflow-x-auto p-0">
                {children}
            </div>
        </div>
    );
}

export function AppIndexFilters({
    children,
    onSubmit,
    className,
}: {
    children: ReactNode;
    onSubmit: (event: FormEvent<HTMLFormElement>) => void;
    className?: string;
}) {
    return (
        <form
            className={cn(
                'app-index-filters flex max-w-full min-w-0 flex-wrap items-end gap-x-3 gap-y-2 border-b border-[#e5e7eb] bg-[#f8fafc] px-3 py-2.5 sm:px-4 sm:py-3',
                className,
            )}
            onSubmit={onSubmit}
        >
            {children}
        </form>
    );
}
