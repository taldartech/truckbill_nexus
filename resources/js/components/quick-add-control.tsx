import { cn } from '@/lib/utils';
import { Plus } from 'lucide-react';
import type { ReactNode } from 'react';

type Props = {
    children: ReactNode;
    /** When false/undefined, only the flexible control is rendered. */
    canAdd?: boolean;
    addLabel?: string;
    onAdd?: () => void;
    addAriaLabel?: string;
    className?: string;
    /**
     * Optional field label rendered on the left of the approved header row.
     * When provided, Add moves above the control instead of beside it.
     */
    label?: ReactNode;
    /** Compact mode keeps a small “+ Add” text action (no bordered button). */
    compact?: boolean;
};

function normalizeAddLabel(label: string): string {
    const trimmed = label.trim();
    if (trimmed === '' || trimmed === '+') {
        return 'Add';
    }
    return trimmed.replace(/^\+\s*/, '');
}

/**
 * Standard Quick Add layout: optional label + green "+ Add" above a full-width control.
 */
export function QuickAddControl({
    children,
    canAdd = false,
    addLabel = 'Add',
    onAdd,
    addAriaLabel,
    className,
    label,
    compact = false,
}: Props) {
    const addControl =
        canAdd && onAdd ? (
            <button
                type="button"
                data-quick-add-action=""
                aria-label={addAriaLabel ?? normalizeAddLabel(addLabel)}
                className={cn(
                    'inline-flex shrink-0 items-center gap-1 font-medium text-brand-green hover:underline focus-visible:rounded-sm focus-visible:ring-2 focus-visible:ring-brand-green/40 focus-visible:outline-none',
                    compact ? 'text-xs' : 'text-sm',
                )}
                onClick={(event) => {
                    event.preventDefault();
                    event.stopPropagation();
                    onAdd();
                }}
            >
                <Plus className="size-3.5" aria-hidden="true" />
                <span>{normalizeAddLabel(addLabel)}</span>
            </button>
        ) : null;

    if (label !== undefined) {
        return (
            <div
                className={cn('min-w-0 space-y-2', className)}
                data-quick-add-control=""
            >
                <div className="flex min-h-5 items-center justify-between gap-2">
                    <div className="min-w-0 truncate">{label}</div>
                    {addControl}
                </div>
                <div className="min-w-0">{children}</div>
            </div>
        );
    }

    return (
        <div
            className={cn('min-w-0 space-y-2', className)}
            data-quick-add-control=""
        >
            {addControl ? (
                <div className="flex justify-end">{addControl}</div>
            ) : null}
            <div className="min-w-0">{children}</div>
        </div>
    );
}
