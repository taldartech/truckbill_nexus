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
    const normalized = normalizeDlNumber(value);

    return normalized.length >= 1 && normalized.length <= 25;
}

export function isTgsarathiDlNumber(value: string): boolean {
    return /^[A-Z0-9]{1,25}$/.test(compactDlNumber(value));
}

export function isIsoDate(value: string): boolean {
    return /^\d{4}-(0[1-9]|1[012])-(0[1-9]|[12][0-9]|3[01])$/.test(value);
}
