import type { ComponentProps } from 'react';

import { DateInput } from '@/components/ui/date-input';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';

type DateInputProps = ComponentProps<typeof DateInput>;

export type DateRangeFilterFieldsProps = {
    fromId?: string;
    toId?: string;
    fromName?: string;
    toName?: string;
    fromLabel?: string;
    toLabel?: string;
    fromDefaultValue?: string;
    toDefaultValue?: string;
    fromValue?: string;
    toValue?: string;
    onFromChange?: DateInputProps['onChange'];
    onToChange?: DateInputProps['onChange'];
    fromClassName?: string;
    toClassName?: string;
    fieldClassName?: string;
    className?: string;
};

/**
 * From / To date pair for register filter bars. The pair always shares one row:
 * equal halves on phones, compact fixed-width fields from `sm` up.
 */
export function DateRangeFilterFields({
    fromId = 'from_date',
    toId = 'to_date',
    fromName = 'from_date',
    toName = 'to_date',
    fromLabel = 'From Date',
    toLabel = 'To Date',
    fromDefaultValue,
    toDefaultValue,
    fromValue,
    toValue,
    onFromChange,
    onToChange,
    fromClassName,
    toClassName,
    fieldClassName,
    className,
}: DateRangeFilterFieldsProps) {
    const fieldClass = cn(
        'date-range-filter-field min-w-0 sm:w-36',
        fieldClassName,
    );

    return (
        <div
            className={cn(
                'date-range-filter-fields col-span-2 grid min-w-0 grid-cols-2 gap-2 sm:flex sm:shrink-0',
                className,
            )}
            data-slot="date-range-filter-fields"
        >
            <div className={fieldClass}>
                <Label htmlFor={fromId} className="mb-1 block leading-5">
                    {fromLabel}
                </Label>
                <DateInput
                    id={fromId}
                    name={fromName}
                    defaultValue={
                        fromValue === undefined ? fromDefaultValue : undefined
                    }
                    value={fromValue}
                    onChange={onFromChange}
                    className={fromClassName}
                />
            </div>
            <div className={fieldClass}>
                <Label htmlFor={toId} className="mb-1 block leading-5">
                    {toLabel}
                </Label>
                <DateInput
                    id={toId}
                    name={toName}
                    defaultValue={
                        toValue === undefined ? toDefaultValue : undefined
                    }
                    value={toValue}
                    onChange={onToChange}
                    className={toClassName}
                />
            </div>
        </div>
    );
}
