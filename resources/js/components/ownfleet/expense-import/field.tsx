import type { ComponentProps, ReactNode } from 'react';
import { SearchableCombobox } from '@/components/searchable-combobox';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';

export function Field({
    id,
    label,
    required,
    className,
    children,
}: {
    id: string;
    label: string;
    required?: boolean;
    className?: string;
    children: ReactNode;
}) {
    return (
        <div className={cn('flex min-w-0 flex-col gap-1.5', className)}>
            <Label
                htmlFor={id}
                required={required}
                className="flex min-h-5 items-center"
            >
                {label}
            </Label>
            {children}
        </div>
    );
}

/** Searchable combobox spaced to line up with `Field`. */
export function ComboboxField({
    className,
    ...props
}: ComponentProps<typeof SearchableCombobox>) {
    return (
        <SearchableCombobox
            {...props}
            className={cn('flex min-w-0 flex-col gap-1.5 space-y-0', className)}
        />
    );
}
