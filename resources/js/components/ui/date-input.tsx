import type { ComponentProps } from 'react';

import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

/**
 * Shared date input — keeps the calendar icon and value fully visible
 * inside the field across filter bars and forms.
 *
 * Native `input[type=date]` needs more horizontal room than a generic
 * text field; rigid widths like `w-36` clip the picker indicator.
 */
const DATE_FIELD_CLASS =
    'block h-9 w-full min-w-[min(14rem,100%)] max-w-full shrink-0 box-border pe-2 ' +
    '[color-scheme:light] ' +
    '[&::-webkit-calendar-picker-indicator]:cursor-pointer ' +
    '[&::-webkit-calendar-picker-indicator]:opacity-100 ' +
    '[&::-webkit-calendar-picker-indicator]:ms-auto';

export type DateInputProps = Omit<ComponentProps<typeof Input>, 'type'>;

function DateInput({ className, ...props }: DateInputProps) {
    return (
        <Input
            type="date"
            data-slot="date-input"
            className={cn(className, DATE_FIELD_CLASS)}
            {...props}
        />
    );
}

export { DateInput, DATE_FIELD_CLASS };
