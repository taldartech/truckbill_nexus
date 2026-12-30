/**
 * Centralized user-facing date formatting (PO: DD-MM-YYYY).
 * Persist UTC / ISO on the server; format only for display.
 * Date-only values must not be shifted by timezone conversion.
 */

const DATE_ONLY = /^(\d{4})-(\d{2})-(\d{2})$/;
const DAY_MONTH_YEAR = /^(\d{2})-(\d{2})-(\d{4})$/;
const DAY_MONTH_YEAR_SLASH = /^(\d{2})\/(\d{2})\/(\d{4})$/;
const DAY_MON_YEAR = /^(\d{2})-([A-Za-z]{3})-(\d{4})$/;
const MONTH_ABBREVIATIONS = [
    'Jan',
    'Feb',
    'Mar',
    'Apr',
    'May',
    'Jun',
    'Jul',
    'Aug',
    'Sep',
    'Oct',
    'Nov',
    'Dec',
] as const;

export type DateInput = string | Date | null | undefined;

/**
 * Format a calendar date (YYYY-MM-DD or ISO date prefix) as DD-MM-YYYY
 * without applying timezone shifts.
 */
export function formatDisplayDate(value: DateInput): string {
    if (value == null || value === '') {
        return '—';
    }

    if (typeof value === 'string' && DATE_ONLY.test(value)) {
        const [, year, month, day] = DATE_ONLY.exec(value) ?? [];
        return `${day}-${month}-${year}`;
    }

    const date = value instanceof Date ? value : new Date(value);
    if (Number.isNaN(date.getTime())) {
        return '—';
    }

    const parts = new Intl.DateTimeFormat('en-GB', {
        timeZone: 'Asia/Kolkata',
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
    }).formatToParts(date);
    const get = (type: Intl.DateTimeFormatPartTypes): string =>
        parts.find((part) => part.type === type)?.value ?? '';

    return `${get('day')}-${get('month')}-${get('year')}`;
}

function formatDayMonYearParts(
    year: string,
    month: string,
    day: string,
): string {
    const monthIndex = Number(month) - 1;
    const monthLabel = MONTH_ABBREVIATIONS[monthIndex];
    if (!monthLabel) {
        return '';
    }

    return `${day}-${monthLabel}-${year}`;
}

/**
 * Print date as DD-MMM-YYYY (02-Dec-2026). Empty values stay blank.
 * Date-only values are not shifted by timezone conversion.
 */
export function formatDisplayDayMonYear(value: DateInput): string {
    if (value == null || value === '') {
        return '';
    }

    if (typeof value === 'string') {
        const trimmed = value.trim();
        if (trimmed === '' || trimmed === '—') {
            return '';
        }

        const alreadyFormatted = DAY_MON_YEAR.exec(trimmed);
        if (alreadyFormatted) {
            const [, day, month, year] = alreadyFormatted;
            const normalizedMonth =
                month.charAt(0).toUpperCase() + month.slice(1).toLowerCase();
            if (
                MONTH_ABBREVIATIONS.includes(
                    normalizedMonth as (typeof MONTH_ABBREVIATIONS)[number],
                )
            ) {
                return `${day}-${normalizedMonth}-${year}`;
            }
        }

        const iso = DATE_ONLY.exec(trimmed);
        if (iso) {
            const [, year, month, day] = iso;
            return formatDayMonYearParts(year, month, day);
        }

        const dashed = DAY_MONTH_YEAR.exec(trimmed);
        if (dashed) {
            const [, day, month, year] = dashed;
            return formatDayMonYearParts(year, month, day);
        }

        const slashed = DAY_MONTH_YEAR_SLASH.exec(trimmed);
        if (slashed) {
            const [, day, month, year] = slashed;
            return formatDayMonYearParts(year, month, day);
        }
    }

    const date = value instanceof Date ? value : new Date(value);
    if (Number.isNaN(date.getTime())) {
        return '';
    }

    const parts = new Intl.DateTimeFormat('en-GB', {
        timeZone: 'Asia/Kolkata',
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    }).formatToParts(date);
    const get = (type: Intl.DateTimeFormatPartTypes): string =>
        parts.find((part) => part.type === type)?.value ?? '';

    return `${get('day')}-${get('month')}-${get('year')}`;
}

/**
 * Current Asia/Kolkata date and time as YYYY-MM-DDTHH:mm for datetime-local inputs.
 */
export function nowKolkataDateTimeLocal(): string {
    const parts = new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Asia/Kolkata',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).formatToParts(new Date());
    const get = (type: Intl.DateTimeFormatPartTypes): string =>
        parts.find((part) => part.type === type)?.value ?? '';

    return `${get('year')}-${get('month')}-${get('day')}T${get('hour')}:${get('minute')}`;
}

export function todayIsoDate(timeZone = 'Asia/Kolkata'): string {
    return new Intl.DateTimeFormat('en-CA', {
        timeZone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(new Date());
}

/**
 * Today's calendar date in the given IANA timezone as DD-MM-YYYY.
 */
export function formatDisplayToday(timeZone = 'Asia/Kolkata'): string {
    return formatDisplayDate(todayIsoDate(timeZone));
}

/**
 * Format an instant in the given IANA timezone as DD-MM-YYYY hh:mm A.
 * Defaults to Asia/Kolkata.
 */
export function formatDisplayDateTime(
    value: DateInput,
    timeZone = 'Asia/Kolkata',
): string {
    if (value == null || value === '') {
        return '—';
    }

    const date = value instanceof Date ? value : new Date(value);
    if (Number.isNaN(date.getTime())) {
        return '—';
    }

    const parts = new Intl.DateTimeFormat('en-GB', {
        timeZone,
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        hour12: true,
    }).formatToParts(date);

    const get = (type: Intl.DateTimeFormatPartTypes): string =>
        parts.find((part) => part.type === type)?.value ?? '';

    const day = get('day');
    const month = get('month');
    const year = get('year');
    const hour = get('hour');
    const minute = get('minute');
    const dayPeriod = get('dayPeriod').toUpperCase();

    return `${day}-${month}-${year} ${hour}:${minute} ${dayPeriod}`;
}

/**
 * Prefer date-only formatting when the value has no meaningful time
 * (midnight UTC or date-only string); otherwise date-time.
 */
/**
 * Format a lifecycle date with the status-driven label from the server.
 */
export function formatLifecycleDisplayDate(
    label: string | null | undefined,
    date: DateInput,
): string {
    if (label == null || label === '' || date == null || date === '') {
        return '—';
    }

    return `${label} ${formatDisplayDateSmart(date)}`;
}

export function formatDisplayDateSmart(
    value: DateInput,
    timeZone = 'Asia/Kolkata',
): string {
    if (value == null || value === '') {
        return '—';
    }

    if (
        typeof value === 'string' &&
        DATE_ONLY.test(value.slice(0, 10)) &&
        !value.includes('T')
    ) {
        return formatDisplayDate(value);
    }

    if (
        typeof value === 'string' &&
        /T00:00:00(\.0+)?(Z|[+-]00:00)?$/.test(value)
    ) {
        return formatDisplayDate(value);
    }

    return formatDisplayDateTime(value, timeZone);
}

/**
 * Convert DD-MM-YYYY user input to YYYY-MM-DD for server payloads.
 */
export function parseDisplayDateToIso(value: string): string | null {
    const match = /^(\d{2})-(\d{2})-(\d{4})$/.exec(value.trim());
    if (!match) {
        return null;
    }
    const [, day, month, year] = match;
    const iso = `${year}-${month}-${day}`;
    const probe = new Date(`${iso}T00:00:00Z`);
    if (
        Number.isNaN(probe.getTime()) ||
        probe.getUTCFullYear() !== Number(year) ||
        probe.getUTCMonth() + 1 !== Number(month) ||
        probe.getUTCDate() !== Number(day)
    ) {
        return null;
    }
    return iso;
}
