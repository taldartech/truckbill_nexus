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
 * From / To date pair for AppIndexFilters and report filter bars.
 * Wraps or stacks with the parent flex-wrap; never forces horizontal overflow.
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
        'date-range-filter-field max-w-full min-w-[14rem] flex-[1_1_14rem] space-y-1 sm:max-w-[16rem] sm:flex-none',
        fieldClassName,
    );

    return (
        <div
            className={cn(
                'date-range-filter-fields flex max-w-full min-w-0 flex-[1_1_100%] flex-wrap items-end gap-x-3 gap-y-2 sm:flex-[0_1_auto]',
                className,
            )}
            data-slot="date-range-filter-fields"
        >
            <div className={fieldClass}>
                <Label htmlFor={fromId}>{fromLabel}</Label>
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
                <Label htmlFor={toId}>{toLabel}</Label>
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
