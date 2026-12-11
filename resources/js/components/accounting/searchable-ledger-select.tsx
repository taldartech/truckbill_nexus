import {
    SearchableCombobox,
    type ComboboxOption,
} from '@/components/searchable-combobox';
import { useMemo } from 'react';

export type LedgerSelectOption = {
    id: string;
    name: string;
};

type Props = {
    id: string;
    name: string;
    label: string;
    ledgers: LedgerSelectOption[];
    value?: string;
    defaultValue?: string;
    onValueChange?: (ledgerId: string) => void;
    required?: boolean;
    disabled?: boolean;
    error?: string;
    className?: string;
    placeholder?: string;
    addAction?: {
        label: string;
        onClick?: () => void;
    };
};

export function SearchableLedgerSelect({
    id,
    name,
    label,
    ledgers,
    value,
    defaultValue,
    onValueChange,
    required,
    disabled,
    error,
    className,
    placeholder = 'Search and select ledger...',
    addAction,
}: Props) {
    const options = useMemo<ComboboxOption[]>(
        () =>
            ledgers.map((ledger) => ({
                id: ledger.id,
                label: ledger.name,
            })),
        [ledgers],
    );

    return (
        <SearchableCombobox
            id={id}
            name={name}
            label={label}
            className={className}
            options={options}
            value={value}
            defaultValue={defaultValue}
            onValueChange={(nextId) => onValueChange?.(nextId)}
            required={required}
            disabled={disabled}
            placeholder={placeholder}
            emptyMessage="No ledgers match your search."
            error={error}
            addAction={
                addAction
                    ? {
                          label: addAction.label,
                          onClick: addAction.onClick,
                      }
                    : undefined
            }
        />
    );
}
