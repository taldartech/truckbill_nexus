import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import type { ReactNode } from 'react';

type Props = {
    children: ReactNode;
    /** When false/undefined, only the flexible control is rendered. */
    canAdd?: boolean;
    addLabel?: string;
    onAdd?: () => void;
    addAriaLabel?: string;
    className?: string;
    /** Compact square “+” control for dense tables. */
    compact?: boolean;
};

/**
 * Standard layout for a flexible control beside a fixed Quick Add action.
 * Dropdown/input grows; Add keeps a fixed height and never shrinks.
 */
export function QuickAddControl({
    children,
    canAdd = false,
    addLabel = 'Add',
    onAdd,
    addAriaLabel,
    className,
    compact = false,
}: Props) {
    return (
        <div
            className={cn('flex min-w-0 items-center gap-1.5', className)}
            data-quick-add-control=""
        >
            <div className="min-w-0 flex-1">{children}</div>
            {canAdd && onAdd ? (
                <Button
                    type="button"
                    variant="outline"
                    size={compact ? 'icon' : 'default'}
                    className={cn(
                        'h-9 shrink-0',
                        compact ? 'w-9' : 'min-w-14 px-3',
                    )}
                    aria-label={addAriaLabel ?? addLabel}
                    onClick={(event) => {
                        event.preventDefault();
                        event.stopPropagation();
                        onAdd();
                    }}
                >
                    {compact ? '+' : addLabel}
                </Button>
            ) : null}
        </div>
    );
}
