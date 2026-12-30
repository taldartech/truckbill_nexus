import { Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

type AppBackButtonProps = {
    href?: string | null;
    label?: string;
    className?: string;
    onClick?: () => void;
    /** Use a native anchor instead of an Inertia visit. */
    native?: boolean;
};

/**
 * Shared Back control. Page chrome places this in the top-right header
 * action area so placement stays consistent across modules.
 */
export function AppBackButton({
    href,
    label = 'Back',
    className,
    onClick,
    native = false,
}: AppBackButtonProps) {
    const classes = cn('app-back-button', className);
    const content = (
        <>
            <ArrowLeft className="size-3.5" aria-hidden />
            <span>{label}</span>
        </>
    );

    if (href) {
        if (native) {
            return (
                <a
                    href={href}
                    className={classes}
                    data-testid="app-back-button"
                >
                    {content}
                </a>
            );
        }

        return (
            <Link href={href} className={classes} data-testid="app-back-button">
                {content}
            </Link>
        );
    }

    return (
        <button
            type="button"
            className={classes}
            data-testid="app-back-button"
            onClick={onClick ?? (() => window.history.back())}
        >
            {content}
        </button>
    );
}

export function PageHeaderBackActions({
    actions,
    backHref,
    backLabel = 'Back',
    backClassName,
    nativeBack = false,
}: {
    actions?: ReactNode;
    backHref?: string | null;
    backLabel?: string;
    backClassName?: string;
    nativeBack?: boolean;
}) {
    if (!actions && !backHref) {
        return null;
    }

    return (
        <>
            {actions}
            {backHref ? (
                <AppBackButton
                    href={backHref}
                    label={backLabel}
                    className={backClassName}
                    native={nativeBack}
                />
            ) : null}
        </>
    );
}
