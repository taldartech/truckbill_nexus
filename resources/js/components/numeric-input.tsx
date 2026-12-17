import {
    useEffect,
    useLayoutEffect,
    useRef,
    useState,
    type AriaAttributes,
    type FocusEventHandler,
} from 'react';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

const SPINNER_CLASS =
    '[appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none';

type NumericInputCommonProps = {
    /** Maximum fraction digits applied on blur. Ignored when `integer` is set. */
    decimals?: number;
    integer?: boolean;
    disabled?: boolean;
    readOnly?: boolean;
    required?: boolean;
    min?: number;
    max?: number;
    id?: string;
    name?: string;
    className?: string;
    placeholder?: string;
    autoComplete?: string;
    /** Forwarded for Playwright / accessibility hooks. */
    'data-testid'?: string;
    onFocus?: FocusEventHandler<HTMLInputElement>;
    onBlur?: FocusEventHandler<HTMLInputElement>;
} & Pick<
    AriaAttributes,
    | 'aria-label'
    | 'aria-labelledby'
    | 'aria-describedby'
    | 'aria-invalid'
    | 'aria-required'
    | 'aria-errormessage'
>;

type NumericInputControlledProps = NumericInputCommonProps & {
    value: string;
    onChange: (value: string) => void;
    defaultValue?: never;
};

type NumericInputUncontrolledProps = NumericInputCommonProps & {
    defaultValue?: string;
    onChange?: (value: string) => void;
    value?: never;
};

export type NumericInputProps =
    | NumericInputControlledProps
    | NumericInputUncontrolledProps;

function digitsOnly(value: string): string {
    return value.replace(/\D/g, '');
}

/**
 * Keep a draft the user can still edit, including empty, "-", and ".".
 * Does not round or pad.
 */
function sanitizeDraft(raw: string, integer: boolean): string {
    const negative = raw.trimStart().startsWith('-');
    // Accept locale decimal commas (e.g. "12,5") as "." before stripping.
    const unsigned = raw.replace(/-/g, '').replace(/,/g, '.');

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

function clampFormatted(
    formatted: string,
    decimals: number,
    integer: boolean,
    min?: number,
    max?: number,
): string {
    if (formatted === '') {
        return '';
    }

    const numeric = Number(formatted);

    if (!Number.isFinite(numeric)) {
        return formatted;
    }

    let clamped = numeric;

    if (min !== undefined) {
        clamped = Math.max(min, clamped);
    }

    if (max !== undefined) {
        clamped = Math.min(max, clamped);
    }

    if (clamped === numeric) {
        return formatted;
    }

    if (integer) {
        return String(Math.trunc(clamped));
    }

    return formatOnBlur(String(clamped), decimals, false);
}

/**
 * Text entry for amounts and counts. Formats on blur only.
 * Controlled callers pass `value` + `onChange`. Uncontrolled callers may pass
 * `name`, `defaultValue`, and native form attributes for FormData submission.
 */
export function NumericInput(props: NumericInputProps) {
    const {
        decimals = 2,
        integer = false,
        disabled,
        readOnly,
        required,
        min,
        max,
        id,
        name,
        className,
        placeholder,
        autoComplete,
        onFocus,
        onBlur,
        'data-testid': dataTestId,
        'aria-label': ariaLabel,
        'aria-labelledby': ariaLabelledBy,
        'aria-describedby': ariaDescribedBy,
        'aria-invalid': ariaInvalid,
        'aria-required': ariaRequired,
        'aria-errormessage': ariaErrorMessage,
    } = props;

    const isControlled = 'value' in props && props.value !== undefined;
    const controlledValue = isControlled ? props.value : undefined;
    const onChangeProp = props.onChange;

    const [uncontrolledValue, setUncontrolledValue] = useState(() =>
        !isControlled ? (props.defaultValue ?? '') : '',
    );

    const value = isControlled ? controlledValue : uncontrolledValue;

    const inputRef = useRef<HTMLInputElement>(null);
    const caretRef = useRef<number | null>(null);
    const defaultValueRef = useRef(
        !isControlled ? (props.defaultValue ?? '') : '',
    );

    useEffect(() => {
        if (isControlled) {
            return;
        }

        defaultValueRef.current = props.defaultValue ?? '';
    }, [isControlled, props.defaultValue]);

    useEffect(() => {
        if (isControlled) {
            return;
        }

        const node = inputRef.current;
        const form = node?.form;

        if (!form) {
            return;
        }

        const handleReset = () => {
            setUncontrolledValue(defaultValueRef.current);
        };

        form.addEventListener('reset', handleReset);

        return () => {
            form.removeEventListener('reset', handleReset);
        };
    }, [isControlled, name]);

    const commitValue = (next: string) => {
        if (isControlled) {
            onChangeProp?.(next);
            return;
        }

        setUncontrolledValue(next);
        onChangeProp?.(next);
    };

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
            readOnly={readOnly}
            required={required}
            placeholder={placeholder}
            autoComplete={autoComplete}
            data-testid={dataTestId}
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
                commitValue(next);
            }}
            onFocus={onFocus}
            onBlur={(event) => {
                const formatted = clampFormatted(
                    formatOnBlur(value ?? '', decimals, integer),
                    decimals,
                    integer,
                    min,
                    max,
                );

                if (formatted !== value) {
                    commitValue(formatted);
                }

                onBlur?.(event);
            }}
        />
    );
}
