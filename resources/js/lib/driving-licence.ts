const SARATHI_01_PATTERN =
    /^(([A-Z]{2}(-)[0-9]{2})|([A-Z]{2}[0-9]{2} ))((19|20)[0-9][0-9])[0-9]{7}$/;
const COMPACT_PATTERN = /^[A-Z]{2}[0-9]{2}((19|20)[0-9]{2})[0-9]{7}$/;

export function normalizeDlNumber(value: string): string {
    return value.toUpperCase().trim().replace(/\s+/g, ' ');
}

export function compactDlNumber(value: string): string {
    return normalizeDlNumber(value).replace(/[\s-]+/g, '');
}

export function sarathi01DlNumber(value: string): string | null {
    const normalized = normalizeDlNumber(value);
    if (SARATHI_01_PATTERN.test(normalized)) {
        return normalized;
    }

    const compact = compactDlNumber(value);
    if (!COMPACT_PATTERN.test(compact)) {
        return null;
    }

    return `${compact.slice(0, 4)} ${compact.slice(4)}`;
}

export function isSarathi02DlNumber(value: string): boolean {
    return /^(?=.*[A-Z])[A-Z0-9]{8,25}$/.test(compactDlNumber(value));
}

export function isTgsarathiDlNumber(value: string): boolean {
    return /^(?=.*[A-Z])[A-Z0-9]{8,25}$/.test(compactDlNumber(value));
}

export function isIsoDate(value: string): boolean {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) {
        return false;
    }

    const [year, month, day] = value.split('-').map(Number);
    const parsed = new Date(Date.UTC(year, month - 1, day));

    return (
        parsed.getUTCFullYear() === year &&
        parsed.getUTCMonth() === month - 1 &&
        parsed.getUTCDate() === day
    );
}
