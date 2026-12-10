import type { HTMLAttributes, ReactNode } from 'react';
import { cn } from '@/lib/utils';

type FormSectionProps = {
    title: string;
    description?: string;
    children: ReactNode;
    /** Optional compact footer (e.g. actions) inside the section. */
    footer?: ReactNode;
    columns?: 1 | 2 | 3;
    compact?: boolean;
} & Omit<HTMLAttributes<HTMLElement>, 'title'>;

/**
 * Compact form grouping with brand accent header for operational forms.
 */
export function FormSection({
    title,
    description,
    children,
    className,
    footer,
    columns = 1,
    compact = false,
    ...props
}: FormSectionProps) {
    const gridClass =
        columns === 1
            ? compact
                ? 'space-y-2.5'
                : 'space-y-3'
            : columns === 3
              ? compact
                  ? 'grid gap-2.5 sm:grid-cols-2 lg:grid-cols-3'
                  : 'grid gap-3 md:grid-cols-2 xl:grid-cols-3'
              : compact
                ? 'grid gap-2.5 sm:grid-cols-2'
                : 'grid gap-3 md:grid-cols-2';

    return (
        <section
            className={cn(
                'min-w-0 rounded-xl border border-border bg-card shadow-xs',
                className,
            )}
            {...props}
        >
            <header
                className={cn(
                    'border-b border-border bg-gradient-to-r from-[#2FB36F]/10 via-[#2D8CFF]/5 to-transparent',
                    compact
                        ? 'flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 px-3 py-1.5'
                        : 'px-3 py-2.5 md:px-4',
                )}
            >
                <h2
                    className={cn(
                        'font-semibold tracking-tight text-foreground',
                        compact ? 'text-[13px]' : 'text-sm',
                    )}
                >
                    {title}
                </h2>
                {description ? (
                    <p
                        className={cn(
                            'text-muted-foreground',
                            compact ? 'text-[11px]' : 'mt-0.5 text-xs',
                        )}
                    >
                        {description}
                    </p>
                ) : null}
            </header>
            <div
                className={cn(
                    compact ? 'p-2.5 md:p-3' : 'p-3 md:p-3.5',
                    gridClass,
                )}
            >
                {children}
            </div>
            {footer ? (
                <div
                    className={cn(
                        'border-t border-border bg-muted/30',
                        compact ? 'px-3 py-2' : 'px-3 py-2.5 md:px-4',
                    )}
                >
                    {footer}
                </div>
            ) : null}
        </section>
    );
}
