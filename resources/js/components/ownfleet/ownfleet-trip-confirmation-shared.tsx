import { Truck } from 'lucide-react';
import type { FormEvent } from 'react';
import { ConfirmationBadge } from '@/components/form-confirmation/confirmation-badges';
import { FinancialValue } from '@/components/form-confirmation/confirmation-financials';
import {
    ConfirmationInfoGrid,
    ConfirmationSection,
    type ConfirmationInfoItem,
} from '@/components/form-confirmation/confirmation-layout';
import type { ConfirmationSectionTone } from '@/components/form-confirmation/confirmation-theme';
import { formatQuantity } from '@/lib/display-format';
import { parseNumeric } from '@/lib/operational-weight';
import { TRIP_TYPE_LABEL, type TripType } from '@/lib/ownfleet-trip';

/** Operational identity of an OwnFleet Trip shown at the top of every Trip action confirmation. */
export type OwnFleetTripSubject = {
    biltyNumbers: string[];
    tripTypeLabel: string;
    statusLabel: string;
    customer?: string | null;
    vehicle: string | null;
    driver: string | null;
    from: string | null;
    to: string | null;
    /** Server-formatted (DD-MM-YYYY HH:mm). */
    departureAt?: string | null;
    startingOdometer?: string | null;
    /** Null when the viewer may not see freight. */
    freightTotal?: string | null;
};

export const TRIP_STATUS_LABEL: Record<string, string> = {
    pending: 'Pending',
    in_progress: 'In Progress',
    completed: 'Completed',
    cancelled: 'Cancelled',
};

export function tripStatusLabel(status: string): string {
    return TRIP_STATUS_LABEL[status] ?? status;
}

export function tripTypeLabel(tripType: string | null | undefined): string {
    return TRIP_TYPE_LABEL[(tripType ?? 'one_way') as TripType] ?? 'One Way';
}

export function formatKm(value: string | number | null | undefined) {
    const km = parseNumeric(value);

    return km === null ? null : `${formatQuantity(km)} KM`;
}

export function formatLitres(value: string | number | null | undefined) {
    const litres = parseNumeric(value);

    return litres === null ? null : `${formatQuantity(litres)} L`;
}

/** `YYYY-MM-DDTHH:mm` from a datetime-local input as DD-MM-YYYY hh:mm AM/PM, without timezone shifts. */
export function formatDateTimeInput(value: string): string | null {
    const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(value);
    if (!match) {
        return null;
    }
    const [, year, month, day, hour, minute] = match;
    const hours = Number(hour);
    const period = hours >= 12 ? 'PM' : 'AM';
    const twelveHour = String(hours % 12 === 0 ? 12 : hours % 12).padStart(
        2,
        '0',
    );

    return `${day}-${month}-${year} ${twelveHour}:${minute} ${period}`;
}

/** Form `onSubmit` that keeps the page form (and its entered values) and hands it to a confirmation instead. */
export function confirmOnSubmit(open: (form: HTMLFormElement) => void) {
    return (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();
        open(event.currentTarget);
    };
}

/** Submitted values of a form, keyed by field name (unchecked boxes are absent, as in a native submit). */
export function formValues(form: HTMLFormElement): Record<string, string> {
    const values: Record<string, string> = {};
    new FormData(form).forEach((value, key) => {
        if (typeof value === 'string') {
            values[key] = value.trim();
        }
    });

    return values;
}

export function optionName(
    options: Array<{ id: string; name: string }> | undefined,
    id: string | undefined,
): string | null {
    if (!id) {
        return null;
    }

    return options?.find((option) => option.id === id)?.name ?? null;
}

/** Trip, Bilty number(s), truck, driver, route and status (Rules §49 record identification). */
export function OwnFleetTripSubjectSection({
    subject,
    tone = 'business',
    extra = [],
    columns = 3,
    compact = false,
}: {
    subject: OwnFleetTripSubject;
    tone?: ConfirmationSectionTone;
    extra?: ConfirmationInfoItem[];
    columns?: 2 | 3 | 4;
    compact?: boolean;
}) {
    const biltyLabel =
        subject.biltyNumbers.length > 1
            ? `Bilties (${subject.biltyNumbers.length})`
            : 'Bilty No.';

    return (
        <ConfirmationSection
            title="Trip"
            icon={Truck}
            tone={tone}
            className={compact ? 'space-y-1 p-2' : undefined}
            aside={
                <span className="flex flex-wrap gap-1.5">
                    <ConfirmationBadge tone="info">
                        {subject.tripTypeLabel}
                    </ConfirmationBadge>
                    <ConfirmationBadge tone="neutral">
                        {subject.statusLabel}
                    </ConfirmationBadge>
                </span>
            }
        >
            <ConfirmationInfoGrid
                columns={columns}
                compact={compact}
                items={[
                    {
                        label: biltyLabel,
                        value: subject.biltyNumbers.join(', ') || '—',
                    },
                    { label: 'Truck', value: subject.vehicle ?? '—' },
                    { label: 'Driver', value: subject.driver ?? '—' },
                    {
                        label: 'Route',
                        value:
                            subject.from || subject.to
                                ? `${subject.from ?? '—'} → ${subject.to ?? '—'}`
                                : null,
                    },
                    { label: 'Customer', value: subject.customer },
                    { label: 'Departure', value: subject.departureAt },
                    {
                        label: 'Starting Odometer',
                        value: formatKm(subject.startingOdometer),
                    },
                    {
                        label: 'Customer Freight',
                        value:
                            subject.freightTotal !== null &&
                            subject.freightTotal !== undefined ? (
                                <FinancialValue
                                    value={subject.freightTotal}
                                    role="customerFreight"
                                />
                            ) : null,
                    },
                    ...extra,
                ]}
            />
        </ConfirmationSection>
    );
}
