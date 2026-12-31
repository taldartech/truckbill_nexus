import type { ComponentProps, ReactNode } from 'react';
import { PageHeaderBackActions } from '@/components/app-back-button';
import { AppCardHeader } from '@/components/app-card-header';
import { FormSection as SharedFormSection } from '@/components/form-section';
import { cn } from '@/lib/utils';

type PageShellProps = {
    title?: string;
    description?: string;
    /** Status badges rendered beside the title (never in the actions area). */
    badges?: ReactNode;
    actions?: ReactNode;
    backHref?: string | null;
    backLabel?: string;
    children: ReactNode;
    className?: string;
    /** Prefer full content width for operational pages. */
    width?: 'full' | 'wide' | 'form';
    /** `compact` skips the gradient title card for dense operational toolbars. */
    chrome?: 'default' | 'compact';
    /** Tighter spacing and header card padding for dense detail screens. */
    compact?: boolean;
    /** Rendered beside the title when chrome is compact (e.g. back button). */
    titleAddon?: ReactNode;
};

const widthClass = {
    full: 'max-w-none',
    wide: 'max-w-7xl',
    form: 'max-w-6xl',
} as const;

/**
 * Consistent page chrome for Management / Branch / Admin surfaces.
 * Full-width by default to avoid skeleton-like empty space.
 */
export function PageShell({
    title,
    description,
    badges,
    actions,
    backHref,
    backLabel = 'Back',
    children,
    className,
    width = 'full',
    chrome = 'default',
    compact = false,
    titleAddon,
}: PageShellProps) {
    const headerActions = (
        <PageHeaderBackActions
            actions={actions}
            backHref={backHref}
            backLabel={backLabel}
        />
    );

    return (
        <div
            className={cn(
                'min-w-0',
                compact
                    ? 'mx-auto flex w-full flex-1 flex-col gap-3 bg-[var(--brand-surface-muted)] p-3 md:gap-3 md:p-4'
                    : 'mx-auto flex w-full flex-1 flex-col gap-4 bg-[var(--brand-surface-muted)] p-3 md:gap-4 md:p-5',
                widthClass[width],
                className,
            )}
        >
            {(title || actions || backHref) &&
                (chrome === 'compact' ? (
                    <AppCardHeader
                        className="mb-1"
                        title={title}
                        titleAs="h1"
                        titleClassName="text-base font-semibold tracking-tight text-foreground md:text-lg"
                        badges={
                            titleAddon || badges ? (
                                <>
                                    {titleAddon}
                                    {badges}
                                </>
                            ) : undefined
                        }
                        meta={description}
                        metaClassName="max-w-3xl text-[0.78rem]"
                        actions={
                            actions || backHref ? headerActions : undefined
                        }
                        actionsClassName="gap-2"
                    />
                ) : (
                    <AppCardHeader
                        className={cn(
                            'rounded-lg border border-l-[3px] border-border border-l-primary bg-card px-3.5 py-2.5 shadow-none md:px-4',
                            compact ? 'py-2' : 'md:py-3',
                        )}
                        title={title}
                        titleAs="h1"
                        titleClassName={
                            compact
                                ? 'text-base font-semibold tracking-tight text-foreground md:text-lg'
                                : 'text-lg font-semibold tracking-tight text-foreground md:text-xl'
                        }
                        badges={badges}
                        meta={description}
                        metaClassName={
                            compact ? 'max-w-3xl text-xs' : 'max-w-3xl'
                        }
                        actions={
                            actions || backHref ? headerActions : undefined
                        }
                        actionsClassName="gap-2"
                    />
                ))}
            {children}
        </div>
    );
}

/** Two-column default for admin/index consumers of PageShell. */
export function FormSection(props: ComponentProps<typeof SharedFormSection>) {
    return <SharedFormSection columns={2} {...props} />;
}
