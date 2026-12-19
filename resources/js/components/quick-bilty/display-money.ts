import { formatAmount } from '@/lib/display-format';

/** Format a Quick Bilty money value, preserving freight-redaction masks. */
export function displayMoney(value: string | null | undefined): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }
    if (value === '••••' || value.includes('•')) {
        return value;
    }

    return formatAmount(value);
}
