import {
    SearchableCombobox,
    type ComboboxOption,
} from '@/components/searchable-combobox';
import { useMemo } from 'react';

export type BankCashAccountOption = {
    id: string;
    name: string;
    account_type?: string | null;
};

type Props = {
    id: string;
    name: string;
    label: string;
    accounts: BankCashAccountOption[];
    value?: string;
    defaultValue?: string;
    onValueChange?: (accountId: string) => void;
    required?: boolean;
    disabled?: boolean;
    clearable?: boolean;
    error?: string;
    className?: string;
    placeholder?: string;
    emptyMessage?: string;
    addAction?: {
        label: string;
        onClick?: () => void;
    };
};

/**
 * Searchable Bank / Cash account selector (shared master control).
 */
export function SearchableBankCashSelect({
    id,
    name,
    label,
    accounts,
    value,
    defaultValue,
    onValueChange,
    required = false,
    disabled = false,
    clearable,
    error,
    className,
    placeholder = 'Search and select account...',
    emptyMessage = 'No accounts match your search.',
    addAction,
}: Props) {
    const options = useMemo<ComboboxOption[]>(
        () =>
            accounts.map((account) => ({
                id: account.id,
                label: account.name,
                keywords: account.account_type
                    ? [account.account_type]
                    : undefined,
            })),
        [accounts],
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
            clearable={clearable ?? !required}
            placeholder={placeholder}
            emptyMessage={emptyMessage}
            error={error}
            showEmptyState={accounts.length === 0}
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
