import { useLayoutEffect, useRef, type AriaAttributes } from 'react';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

const SPINNER_CLASS =
    '[appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none';

type NumericInputProps = {
    value: string;
    onChange: (value: string) => void;
    /** Maximum fraction digits applied on blur. Ignored when `integer` is set. */
    decimals?: number;
    integer?: boolean;
    disabled?: boolean;
    id?: string;
    name?: string;
    className?: string;
} & Pick<
    AriaAttributes,
    | 'aria-label'
    | 'aria-labelledby'
    | 'aria-describedby'
    | 'aria-invalid'
    | 'aria-required'
    | 'aria-errormessage'
>;

function digitsOnly(value: string): string {
    return value.replace(/\D/g, '');
}

/**
 * Keep a draft the user can still edit, including empty, "-", and ".".
 * Does not round or pad.
 */
function sanitizeDraft(raw: string, integer: boolean): string {
    const negative = raw.trimStart().startsWith('-');
    const unsigned = raw.replace(/-/g, '');

    if (integer) {
        const digits = digitsOnly(unsigned);

        if (!negative) {
            return digits;
        }

        return digits === '' ? '-' : `-${digits}`;
    }

    const cleaned = unsigned.replace(/[^\d.]/g, '');
    const dot = cleaned.indexOf('.');
    const body =
        dot === -1
            ? digitsOnly(cleaned)
            : `${digitsOnly(cleaned.slice(0, dot))}.${digitsOnly(cleaned.slice(dot + 1))}`;

    if (!negative) {
        return body;
    }

    return body === '' ? '-' : `-${body}`;
}

function incrementInteger(digits: string): string {
    const chars = digits.split('');
    let carry = 1;

    for (let index = chars.length - 1; index >= 0 && carry > 0; index -= 1) {
        const next = Number(chars[index]) + carry;

        if (next >= 10) {
            chars[index] = '0';
            carry = 1;
        } else {
            chars[index] = String(next);
            carry = 0;
        }
    }

    if (carry > 0) {
        chars.unshift('1');
    }

    return chars.join('');
}

function stripLeadingZeros(digits: string): string {
    const stripped = digits.replace(/^0+(?=\d)/, '');

    return stripped === '' ? '0' : stripped;
}

/**
 * Pad or round to `decimals` using integer digits only.
 * Empty and incomplete drafts stay empty. This does not calculate freight,
 * tax, or balances.
 */
function formatOnBlur(raw: string, decimals: number, integer: boolean): string {
    const trimmed = raw.trim();

    if (
        trimmed === '' ||
        trimmed === '-' ||
        trimmed === '.' ||
        trimmed === '-.'
    ) {
        return '';
    }

    const negative = trimmed.startsWith('-');
    const unsigned = negative ? trimmed.slice(1) : trimmed;

    if (integer) {
        const digits = stripLeadingZeros(digitsOnly(unsigned));

        if (digits === '0') {
            return '0';
        }

        return negative ? `-${digits}` : digits;
    }

    const places = Math.max(0, Math.trunc(decimals));
    const [wholeRaw, fractionRaw = ''] = unsigned.split('.');
    let whole = digitsOnly(wholeRaw);
    let fraction = digitsOnly(fractionRaw);

    if (whole === '') {
        whole = '0';
    }

    if (places === 0) {
        if (fraction.length > 0 && Number(fraction[0]) >= 5) {
            whole = incrementInteger(whole);
        }

        whole = stripLeadingZeros(whole);

        if (whole === '0') {
            return '0';
        }

        return negative ? `-${whole}` : whole;
    }

    if (fraction.length > places) {
        const roundDigit = Number(fraction[places] ?? '0');
        let truncated = fraction.slice(0, places);

        if (roundDigit >= 5) {
            const combined = incrementInteger(
                `${whole}${truncated.padEnd(places, '0')}`,
            );
            whole =
                combined.length > places
                    ? combined.slice(0, combined.length - places)
                    : '0';
            truncated = combined.slice(-places).padStart(places, '0');
        }

        fraction = truncated;
    }

    fraction = fraction.padEnd(places, '0');
    whole = stripLeadingZeros(whole);
    const formatted = `${whole}.${fraction}`;

    if (negative && whole === '0' && /^0+$/.test(fraction)) {
        return formatted;
    }

    return negative ? `-${formatted}` : formatted;
}

/**
 * Text entry for amounts and counts. Formats on blur only.
 * Callers keep their existing calculation code and pass the string through.
 */
export function NumericInput({
    value,
    onChange,
    decimals = 2,
    integer = false,
    disabled,
    id,
    name,
    className,
    'aria-label': ariaLabel,
    'aria-labelledby': ariaLabelledBy,
    'aria-describedby': ariaDescribedBy,
    'aria-invalid': ariaInvalid,
    'aria-required': ariaRequired,
    'aria-errormessage': ariaErrorMessage,
}: NumericInputProps) {
    const inputRef = useRef<HTMLInputElement>(null);
    const caretRef = useRef<number | null>(null);

    useLayoutEffect(() => {
        const node = inputRef.current;
        const caret = caretRef.current;

        if (!node || caret === null || document.activeElement !== node) {
            return;
        }

        node.setSelectionRange(caret, caret);
        caretRef.current = null;
    }, [value]);

    return (
        <Input
            ref={inputRef}
            id={id}
            name={name}
            type="text"
            inputMode={integer ? 'numeric' : 'decimal'}
            disabled={disabled}
            value={value}
            aria-label={ariaLabel}
            aria-labelledby={ariaLabelledBy}
            aria-describedby={ariaDescribedBy}
            aria-invalid={ariaInvalid}
            aria-required={ariaRequired}
            aria-errormessage={ariaErrorMessage}
            className={cn(SPINNER_CLASS, className)}
            onChange={(event) => {
                const input = event.target;
                const selection = input.selectionStart ?? input.value.length;
                const next = sanitizeDraft(input.value, integer);
                caretRef.current = Math.max(
                    0,
                    selection - (input.value.length - next.length),
                );
                onChange(next);
            }}
            onBlur={() => {
                const formatted = formatOnBlur(value, decimals, integer);

                if (formatted !== value) {
                    onChange(formatted);
                }
            }}
        />
    );
}
