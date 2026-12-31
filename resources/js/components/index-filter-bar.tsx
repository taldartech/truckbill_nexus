import { RotateCcw } from 'lucide-react';
import type { ComponentProps, ReactNode } from 'react';
import { AppIndexFilters } from '@/components/app-index-page';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';

/** Reads the submitted value of a named filter control ('' when absent). */
export type IndexFilterReader = (name: string) => string;

/** Lines a searchable select's own label row up with IndexFilterField. */
const COMBOBOX_ALIGNMENT_CLASS =
    '[&_[data-searchable-combobox-label-row]]:mb-1 [&_[data-searchable-combobox-label-row]_label]:leading-5 [&>*]:space-y-0';

/**
 * Register filter bar with the standard Apply / Reset pair.
 * Two columns on phones; a single wrapping row from `sm` up.
 */
export function IndexFilterBar({
    onApply,
    onReset,
    children,
}: {
    onApply: (read: IndexFilterReader) => void;
    /** Must return the register to the state it opens in. */
    onReset: () => void;
    children: ReactNode;
}) {
    return (
        <AppIndexFilters
            className="grid grid-cols-2 sm:flex"
            onSubmit={(event) => {
                event.preventDefault();
                const { elements } = event.currentTarget;
                onApply((name) => {
                    const control = elements.namedItem(name);

                    return control instanceof HTMLInputElement ||
                        control instanceof HTMLSelectElement
                        ? control.value
                        : '';
                });
            }}
        >
            {children}
            <div className="col-span-2 flex items-center gap-2">
                <Button type="submit" size="sm" className="h-9">
                    Apply
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    className="h-9"
                    onClick={onReset}
                >
                    <RotateCcw className="size-3.5" aria-hidden />
                    Reset
                </Button>
            </div>
        </AppIndexFilters>
    );
}

/** Label above control. Omit `label` for searchable selects, which render their own. */
export function IndexFilterField({
    label,
    htmlFor,
    className,
    children,
}: {
    label?: string;
    htmlFor?: string;
    className?: string;
    children: ReactNode;
}) {
    return (
        <div
            className={cn(
                'col-span-2 min-w-0 sm:w-38',
                !label && COMBOBOX_ALIGNMENT_CLASS,
                className,
            )}
        >
            {label ? (
                <Label htmlFor={htmlFor} className="mb-1 block leading-5">
                    {label}
                </Label>
            ) : null}
            {children}
        </div>
    );
}

export function IndexFilterSelect({
    id,
    label,
    emptyLabel,
    options,
    className,
    ...selectProps
}: Omit<ComponentProps<'select'>, 'children' | 'id'> & {
    id: string;
    label: string;
    /** Text of the "no filter" option. */
    emptyLabel: string;
    options: Array<{ value: string; label: string }>;
}) {
    return (
        <IndexFilterField
            label={label}
            htmlFor={id}
            className={cn('col-span-1 sm:w-26', className)}
        >
            <select
                id={id}
                name={id}
                className="block h-9 w-full min-w-0 rounded-md border border-input bg-background px-2 text-sm"
                {...selectProps}
            >
                <option value="">{emptyLabel}</option>
                {options.map((option) => (
                    <option key={option.value} value={option.value}>
                        {option.label}
                    </option>
                ))}
            </select>
        </IndexFilterField>
    );
}
