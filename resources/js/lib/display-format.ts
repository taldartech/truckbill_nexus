import { KG_PER_MT, parseNumeric } from '@/lib/operational-weight';

/**
 * TruckBill display formatting standard (Rules.md §Display Formatting).
 * Presentation only: never feed a formatted value back into a calculation.
 *
 * Amount / Rate: Indian grouping, always 2 decimals (₹1,58,400.00).
 * Percentage: up to 2 decimals, no trailing zeros (1%, 2.5%, 2.75%).
 * Weight / Weight per Unit: MT, up to 3 decimals, no trailing zeros (60 MT, 25.125 MT).
 * Units / Quantity: integer where whole, otherwise up to 3 decimals.
 */

const EMPTY = '—';

const amountFormatter = new Intl.NumberFormat('en-IN', {
    style: 'currency',
    currency: 'INR',
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

const percentFormatter = new Intl.NumberFormat('en-IN', {
    minimumFractionDigits: 0,
    maximumFractionDigits: 2,
});

const upToThreeDecimals = new Intl.NumberFormat('en-IN', {
    minimumFractionDigits: 0,
    maximumFractionDigits: 3,
});

export function formatAmount(
    value: string | number | null | undefined,
): string {
    const n = parseNumeric(value);

    return n === null ? EMPTY : amountFormatter.format(n);
}

/** Amount with an explicit sign for differences (+₹1,000.00 / −₹250.00); zero stays unsigned. */
export function formatSignedAmount(
    value: string | number | null | undefined,
): string {
    const n = parseNumeric(value);
    if (n === null) {
        return EMPTY;
    }
    if (n === 0) {
        return amountFormatter.format(0);
    }

    return `${n > 0 ? '+' : '−'}${amountFormatter.format(Math.abs(n))}`;
}

/** Rates follow the amount rule (2 decimals) whatever precision is stored. */
export function formatRate(value: string | number | null | undefined): string {
    return formatAmount(value);
}

export function formatPercent(
    value: string | number | null | undefined,
): string {
    const n = parseNumeric(value);

    return n === null ? EMPTY : `${percentFormatter.format(n)}%`;
}

/** Weight already expressed in MT. */
export function formatWeightMt(
    value: string | number | null | undefined,
): string {
    const n = parseNumeric(value);

    return n === null ? EMPTY : `${upToThreeDecimals.format(n)} MT`;
}

/** Canonical KG weight shown as MT; storage stays in KG. */
export function formatKgAsMt(kg: string | number | null | undefined): string {
    const n = parseNumeric(kg);

    return n === null ? EMPTY : formatWeightMt(n / KG_PER_MT);
}

/** Canonical KG weight shown as KG (Partload / legacy Parchun). */
export function formatWeightKg(kg: string | number | null | undefined): string {
    const n = parseNumeric(kg);

    return n === null ? EMPTY : `${upToThreeDecimals.format(n)} KG`;
}

function roundToScale(value: number, scale: number): number {
    const factor = 10 ** scale;

    return Math.round(value * factor) / factor;
}

/** Print/PDF weight from canonical KG: below 1 MT as KG, otherwise MT. */
export function formatPrintWeightFromKg(
    kg: string | number | null | undefined,
): string {
    const n = parseNumeric(kg);
    if (n === null) {
        return EMPTY;
    }

    const roundedKg = roundToScale(n, 3);
    if (roundedKg < KG_PER_MT) {
        return `${upToThreeDecimals.format(roundedKg)} KG`;
    }

    return formatWeightMt(roundedKg / KG_PER_MT);
}

/** Print/PDF weight from a value already expressed in MT. */
export function formatPrintWeightFromMt(
    mt: string | number | null | undefined,
): string {
    const n = parseNumeric(mt);
    if (n === null) {
        return EMPTY;
    }

    return formatPrintWeightFromKg(roundToScale(n, 3) * KG_PER_MT);
}

export function formatQuantity(
    value: string | number | null | undefined,
): string {
    const n = parseNumeric(value);

    return n === null ? EMPTY : upToThreeDecimals.format(n);
}

const ONES = [
    '',
    'One',
    'Two',
    'Three',
    'Four',
    'Five',
    'Six',
    'Seven',
    'Eight',
    'Nine',
    'Ten',
    'Eleven',
    'Twelve',
    'Thirteen',
    'Fourteen',
    'Fifteen',
    'Sixteen',
    'Seventeen',
    'Eighteen',
    'Nineteen',
];

const TENS = [
    '',
    '',
    'Twenty',
    'Thirty',
    'Forty',
    'Fifty',
    'Sixty',
    'Seventy',
    'Eighty',
    'Ninety',
];

function twoDigitWords(num: number): string {
    if (num < 20) {
        return ONES[num] ?? '';
    }

    const ten = Math.floor(num / 10);
    const one = num % 10;

    return [TENS[ten], ONES[one]].filter(Boolean).join(' ');
}

function integerToIndianWords(num: number): string {
    if (num === 0) {
        return 'Zero';
    }

    const parts: string[] = [];
    const crore = Math.floor(num / 10_000_000);
    let rem = num % 10_000_000;

    const lakh = Math.floor(rem / 100_000);
    rem %= 100_000;

    const thousand = Math.floor(rem / 1_000);
    rem %= 1_000;

    const hundred = Math.floor(rem / 100);
    const lastTwo = rem % 100;

    if (crore > 0) {
        parts.push(`${integerToIndianWords(crore)} Crore`);
    }
    if (lakh > 0) {
        parts.push(`${twoDigitWords(lakh)} Lakh`);
    }
    if (thousand > 0) {
        parts.push(`${twoDigitWords(thousand)} Thousand`);
    }
    if (hundred > 0) {
        parts.push(`${ONES[hundred]} Hundred`);
    }
    if (lastTwo > 0) {
        parts.push(twoDigitWords(lastTwo));
    }

    return parts.join(' ').trim();
}

/** Formats an INR amount in Indian words (Rupees ... Paise ... Only), or null if masked/missing. */
export function formatAmountInWords(
    value: string | number | null | undefined,
): string | null {
    const n = parseNumeric(value);
    if (n === null || n < 0) {
        return null;
    }

    const rounded = Math.round(n * 100);
    const rupees = Math.floor(rounded / 100);
    const paise = rounded % 100;

    const rupeeText = `Rupees ${integerToIndianWords(rupees)}`;
    if (paise > 0) {
        return `${rupeeText} and ${twoDigitWords(paise)} Paise Only`;
    }

    return `${rupeeText} Only`;
}
