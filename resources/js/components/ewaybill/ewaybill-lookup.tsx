import { type ReactNode, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { getCsrfToken } from '@/lib/csrf';
import { formatDisplayDate } from '@/lib/dates';
import { useUlipFeature } from '@/lib/ulip-availability';
import { lookup as ewaybillLookup } from '@/routes/ewaybill';

const EWB_PATTERN = /^[0-9]{12}$/;

type EwaybillBill = {
    ewb_no: string;
    status: string | null;
    status_label: string;
    is_active: boolean;
    is_expired: boolean;
    can_apply_dates: boolean;
    eway_bill_date: string | null;
    valid_upto: string | null;
    ewb_date: string | null;
    valid_until: string | null;
    from_pincode: string | null;
    to_pincode: string | null;
    hsn_code: string | null;
};

type EwaybillAppliedDates = {
    ewb_date?: string;
    valid_until?: string;
};

type LookupParts = {
    fetchButton: ReactNode;
    panel: ReactNode;
};

function normalizeEwbNo(value: string): string {
    return value.replace(/\s+/g, '');
}

function isCompleteEwbNo(value: string): boolean {
    return EWB_PATTERN.test(normalizeEwbNo(value));
}

function csrfToken(): string {
    const fromMeta = getCsrfToken();
    if (fromMeta !== '') {
        return fromMeta;
    }

    const row = document.cookie
        .split('; ')
        .find((part) => part.startsWith('XSRF-TOKEN='));

    return row ? decodeURIComponent(row.slice('XSRF-TOKEN='.length)) : '';
}

function displayDate(
    isoDate: string | null | undefined,
    rawValue: string | null | undefined,
): string {
    if (isoDate) {
        return formatDisplayDate(isoDate);
    }

    const trimmed = rawValue?.trim() ?? '';
    const match = trimmed.match(/(\d{1,2})\/(\d{1,2})\/(\d{4})/);
    if (match) {
        return `${match[1].padStart(2, '0')}-${match[2].padStart(2, '0')}-${match[3]}`;
    }

    return trimmed === '' ? '—' : trimmed;
}

function appliedDates(bill: EwaybillBill): EwaybillAppliedDates {
    return {
        ...(bill.ewb_date ? { ewb_date: bill.ewb_date } : {}),
        ...(bill.valid_until ? { valid_until: bill.valid_until } : {}),
    };
}

function BillPanel({ bill }: { bill: EwaybillBill }) {
    return (
        <div className="m-1 flex flex-wrap items-baseline gap-x-4 gap-y-1 rounded-md border border-border bg-muted/30 px-2.5 py-1.5 text-xs">
            <p>
                <span className="text-muted-foreground">E-Way Bill </span>
                <span className="font-medium">{bill.ewb_no}</span>
            </p>
            <p>
                <span className="text-muted-foreground">Status </span>
                <span className="font-medium">{bill.status_label}</span>
            </p>
            <p>
                <span className="text-muted-foreground">Bill date </span>
                <span className="font-medium">
                    {displayDate(bill.ewb_date, bill.eway_bill_date)}
                </span>
            </p>
            <p>
                <span className="text-muted-foreground">Valid upto </span>
                <span className="font-medium">
                    {displayDate(bill.valid_until, bill.valid_upto)}
                </span>
            </p>
            {bill.hsn_code ? (
                <p>
                    <span className="text-muted-foreground">HSN </span>
                    <span className="font-medium">{bill.hsn_code}</span>
                </p>
            ) : null}
            {bill.from_pincode || bill.to_pincode ? (
                <p>
                    <span className="text-muted-foreground">PIN </span>
                    <span className="font-medium">
                        {bill.from_pincode ?? '—'} → {bill.to_pincode ?? '—'}
                    </span>
                </p>
            ) : null}
        </div>
    );
}

type AppliedSnapshot = {
    ewbNumber: string;
    ewbDate: string | null;
    validUntil: string | null;
};

function matchesApplied(
    snapshot: AppliedSnapshot,
    ewbNumber: string,
    ewbDate: string | undefined,
    validUntil: string | undefined,
): boolean {
    if (normalizeEwbNo(ewbNumber) !== snapshot.ewbNumber) {
        return false;
    }

    if (
        snapshot.ewbDate !== null &&
        (ewbDate ?? '').trim() !== snapshot.ewbDate
    ) {
        return false;
    }

    return (
        snapshot.validUntil === null ||
        (validUntil ?? '').trim() === snapshot.validUntil
    );
}

export function EwaybillLookup({
    ewbNumber,
    ewbDate,
    validUntil,
    onApply,
    children,
}: {
    ewbNumber: string;
    ewbDate?: string;
    validUntil?: string;
    onApply?: (dates: EwaybillAppliedDates) => void;
    children: (parts: LookupParts) => ReactNode;
}) {
    const lookupAvailable = useUlipFeature('ewaybill_lookup');
    const [loading, setLoading] = useState(false);
    const [message, setMessage] = useState<string | null>(null);
    const [bill, setBill] = useState<EwaybillBill | null>(null);
    const [applied, setApplied] = useState<AppliedSnapshot | null>(null);
    const requestId = useRef(0);
    const ewbRef = useRef(ewbNumber);
    const onApplyRef = useRef(onApply);
    ewbRef.current = ewbNumber;
    onApplyRef.current = onApply;
    const appliedUnchanged =
        applied !== null &&
        matchesApplied(applied, ewbNumber, ewbDate, validUntil);

    async function fetchDetails(): Promise<void> {
        const requested = normalizeEwbNo(ewbNumber);
        if (!isCompleteEwbNo(requested) || loading) {
            return;
        }

        const id = ++requestId.current;
        setLoading(true);
        setMessage(null);

        try {
            const response = await fetch(ewaybillLookup.url(), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': csrfToken(),
                },
                body: JSON.stringify({ ewb_no: requested }),
            });
            const body = (await response.json()) as {
                status?: string;
                message?: string;
                bill?: EwaybillBill;
            };

            if (
                id !== requestId.current ||
                normalizeEwbNo(ewbRef.current) !== requested
            ) {
                return;
            }

            if (!response.ok || body.status !== 'success' || !body.bill) {
                setBill(null);
                setMessage(
                    body.message || 'E-Way Bill lookup could not be completed.',
                );
                return;
            }

            setMessage(null);
            if (!body.bill.can_apply_dates) {
                setApplied(null);
                setBill(body.bill);
                setMessage(
                    body.bill.is_expired
                        ? 'This E-Way Bill is expired. Dates were not applied.'
                        : 'This E-Way Bill is not active. Dates were not applied.',
                );
                return;
            }

            const dates = appliedDates(body.bill);
            if (dates.ewb_date || dates.valid_until) {
                setBill(null);
                setApplied({
                    ewbNumber: requested,
                    ewbDate: dates.ewb_date ?? null,
                    validUntil: dates.valid_until ?? null,
                });
                onApplyRef.current?.(dates);
                return;
            }

            setBill(body.bill);
        } catch {
            if (id === requestId.current) {
                setBill(null);
                setMessage('E-Way Bill lookup could not be completed.');
            }
        } finally {
            if (id === requestId.current) {
                setLoading(false);
            }
        }
    }

    if (!lookupAvailable) {
        return children({ fetchButton: null, panel: null });
    }

    const fetchButton = (
        <Button
            type="button"
            variant={appliedUnchanged ? 'default' : 'outline'}
            size="sm"
            className={
                appliedUnchanged
                    ? 'shrink-0 bg-emerald-600 text-white opacity-100 hover:bg-emerald-600 disabled:opacity-100'
                    : 'shrink-0'
            }
            disabled={
                appliedUnchanged || !isCompleteEwbNo(ewbNumber) || loading
            }
            onClick={() => {
                void fetchDetails();
            }}
        >
            {loading ? 'Fetching…' : appliedUnchanged ? 'Applied' : 'Fetch'}
        </Button>
    );

    const panel =
        message || bill ? (
            <>
                {message ? (
                    <p
                        role="status"
                        className={
                            bill && !bill.can_apply_dates
                                ? 'text-sm text-amber-800 dark:text-amber-200'
                                : 'text-sm text-destructive'
                        }
                    >
                        {message}
                    </p>
                ) : null}
                {bill ? <BillPanel bill={bill} /> : null}
            </>
        ) : null;

    return children({ fetchButton, panel });
}
