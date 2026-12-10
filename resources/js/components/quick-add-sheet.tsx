import { useLayoutEffect, useRef } from 'react';
import type { FormEvent, ReactNode } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { cn } from '@/lib/utils';

/**
 * Quick Add widths by form complexity (Design.md "Quick Add Form Standard"): simple
 * masters, Bank/Cash and Tyre Layout, Driver, Truck and Party. Small screens use the
 * full width.
 */
export type QuickAddSheetSize =
    | 'compact'
    | 'standard'
    | 'driver'
    | 'truck'
    | 'party';

const SIZE_CLASS: Record<QuickAddSheetSize, string> = {
    compact: 'sm:max-w-[440px]',
    standard: 'sm:max-w-[600px]',
    driver: 'sm:max-w-[680px]',
    truck: 'sm:max-w-[720px]',
    party: 'sm:max-w-[860px]',
};

/** Native `<select>` styling matching the shared `Input` height. */
export const QUICK_ADD_SELECT_CLASS =
    'flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm shadow-xs';

type QuickAddSheetProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    description?: ReactNode;
    size?: QuickAddSheetSize;
    /** Called on form submit (button or Enter); the native submit is already prevented. */
    onSubmit: () => void;
    submitLabel: string;
    processing?: boolean;
    submitDisabled?: boolean;
    formError?: string | null;
    /** Extra classes for the sheet surface, e.g. a raised stacking order. */
    className?: string;
    children: ReactNode;
};

/**
 * Shared Quick Add shell: compact header, scrollable field area and an always-visible
 * footer with Cancel and the operation-specific action. Each master supplies its own
 * field layout through `QuickAddSection` / `QuickAddGrid` / `QuickAddField`.
 */
export function QuickAddSheet({
    open,
    onOpenChange,
    title,
    description,
    size = 'compact',
    onSubmit,
    submitLabel,
    processing = false,
    submitDisabled = false,
    formError,
    className,
    children,
}: QuickAddSheetProps) {
    const returnFocusRef = useRef<HTMLElement | null>(null);

    // Runs before the portal content mounts, i.e. before any autoFocus field takes focus.
    useLayoutEffect(() => {
        if (open) {
            returnFocusRef.current =
                document.activeElement instanceof HTMLElement
                    ? document.activeElement
                    : null;
        }
    }, [open]);

    const handleSubmit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        onSubmit();
    };

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent
                side="right"
                data-quick-add-sheet={size}
                onCloseAutoFocus={(event) => {
                    // Sheets open without a Radix trigger, so Radix alone would leave focus on <body>.
                    const origin = returnFocusRef.current;
                    returnFocusRef.current = null;
                    if (origin?.isConnected) {
                        event.preventDefault();
                        origin.focus();
                    }
                }}
                className={cn(
                    'flex w-full flex-col gap-0 p-0',
                    SIZE_CLASS[size],
                    className,
                )}
            >
                <SheetHeader className="shrink-0 gap-0.5 border-b border-border px-5 py-3 pr-12 text-left">
                    <SheetTitle className="text-base">{title}</SheetTitle>
                    {description ? (
                        <SheetDescription className="text-xs">
                            {description}
                        </SheetDescription>
                    ) : null}
                </SheetHeader>

                <form
                    className="flex min-h-0 flex-1 flex-col"
                    onSubmit={handleSubmit}
                    noValidate
                    aria-busy={processing || undefined}
                >
                    <div
                        className="@container min-h-0 flex-1 space-y-4 overflow-y-auto px-5 py-4"
                        data-quick-add-body=""
                    >
                        {formError ? (
                            <p
                                className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive"
                                role="alert"
                            >
                                {formError}
                            </p>
                        ) : null}
                        {children}
                    </div>

                    <div
                        className="flex shrink-0 flex-row items-center justify-end gap-2 border-t border-border bg-background px-5 py-3"
                        data-quick-add-footer=""
                    >
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onOpenChange(false)}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            disabled={processing || submitDisabled}
                        >
                            {submitLabel}
                        </Button>
                    </div>
                </form>
            </SheetContent>
        </Sheet>
    );
}

/**
 * Field group with an optional compact heading. Omit the title when the form has a
 * single group.
 */
export function QuickAddSection({
    title,
    children,
    className,
    testId,
}: {
    title?: string;
    children: ReactNode;
    className?: string;
    testId?: string;
}) {
    return (
        <section
            className={cn('min-w-0 space-y-2.5', className)}
            data-testid={testId}
        >
            {title ? (
                <h3 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                    {title}
                </h3>
            ) : null}
            {children}
        </section>
    );
}

const GRID_COLUMNS_CLASS = {
    1: '',
    2: '@sm:grid-cols-2',
    3: '@sm:grid-cols-2 @xl:grid-cols-3',
} as const;

/**
 * Field grid sized by the sheet's own width (container queries), so a narrow sheet on
 * a wide screen never squeezes three columns. Long fields use `className="col-span-full"`.
 */
export function QuickAddGrid({
    cols = 2,
    children,
    className,
}: {
    cols?: 1 | 2 | 3;
    children: ReactNode;
    className?: string;
}) {
    return (
        <div
            className={cn(
                'grid gap-x-4 gap-y-3',
                GRID_COLUMNS_CLASS[cols],
                className,
            )}
        >
            {children}
        </div>
    );
}

/**
 * Label above the control, optional inline action (e.g. `+ Add`) and the field error
 * directly beneath it.
 */
export function QuickAddField({
    label,
    htmlFor,
    labelId,
    required,
    error,
    errorId,
    action,
    className,
    children,
}: {
    label: string;
    htmlFor?: string;
    labelId?: string;
    required?: boolean;
    error?: string;
    /** Error element id for controls that reference it via `aria-describedby`. */
    errorId?: string;
    action?: ReactNode;
    className?: string;
    children: ReactNode;
}) {
    return (
        <div className={cn('min-w-0 space-y-2', className)}>
            <div className="flex min-h-5 items-center justify-between gap-2">
                <Label id={labelId} htmlFor={htmlFor} required={required}>
                    {label}
                </Label>
                {action}
            </div>
            {children}
            <InputError id={errorId} message={error} />
        </div>
    );
}

/** Inline `+ Add` action for a field label row. */
export function QuickAddInlineAction({
    label = '+ Add',
    onClick,
}: {
    label?: string;
    onClick: () => void;
}) {
    const display = label.trim().startsWith('+')
        ? label.trim()
        : `+ ${label.trim()}`;

    return (
        <button
            type="button"
            data-quick-add-action=""
            className="inline-flex items-center gap-1 text-sm font-medium text-brand-green hover:underline focus-visible:rounded-sm focus-visible:ring-2 focus-visible:ring-brand-green/40 focus-visible:outline-none"
            onClick={onClick}
        >
            {display}
        </button>
    );
}
