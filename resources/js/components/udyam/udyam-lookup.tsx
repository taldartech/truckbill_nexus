import { useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { getCsrfToken } from '@/lib/csrf';
import { useUlipFeature } from '@/lib/ulip-availability';
import { lookup as udyamLookup } from '@/routes/udyam';

const UDYAM_PATTERN = /^UDYAM-[A-Z]{2}-\d{2}-\d{7}$/;

export type UdyamSuggestion = {
    udyam_no: string;
    enterprise_name: string | null;
    owner_name: string | null;
    organisation_type: string | null;
    enterprise_type: string | null;
    major_activity: string | null;
    registration_date: string | null;
    email: string | null;
    address: string | null;
    state_id: string | null;
    state_name: string | null;
    city_id: string | null;
    city_name: string | null;
    pincode: string | null;
    warnings: string[];
};

export type UdyamCurrentValues = {
    name?: string;
    contactPerson?: string;
    email?: string;
    address?: string;
    pincode?: string;
    stateName?: string;
    cityName?: string;
};

export type UdyamAppliedValues = {
    name?: string;
    contactPerson?: string;
    email?: string;
    address?: string;
    pincode?: string;
    stateId?: string;
    stateName?: string;
    cityId?: string;
    cityName?: string;
};

type ReviewField = {
    key: keyof UdyamAppliedValues;
    label: string;
    next: string;
    current: string;
};

function normalizeUdyamNo(value: string): string {
    return value.toUpperCase().replace(/\s+/g, '');
}

export function isCompleteUdyamNo(value: string): boolean {
    return UDYAM_PATTERN.test(normalizeUdyamNo(value));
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

function reviewFields(
    suggestion: UdyamSuggestion,
    current: UdyamCurrentValues,
    showContactPerson: boolean,
    showEmail: boolean,
    showPincode: boolean,
): ReviewField[] {
    const fields: ReviewField[] = [];
    const push = (
        key: keyof UdyamAppliedValues,
        label: string,
        next: string | null | undefined,
        currentValue: string | undefined,
    ) => {
        if (!next) {
            return;
        }
        fields.push({
            key,
            label,
            next,
            current: currentValue?.trim() ?? '',
        });
    };

    push('name', 'Name', suggestion.enterprise_name, current.name);
    if (showContactPerson) {
        push(
            'contactPerson',
            'Contact person',
            suggestion.owner_name,
            current.contactPerson,
        );
    }
    if (showEmail) {
        push('email', 'Email', suggestion.email, current.email);
    }
    push('address', 'Address', suggestion.address, current.address);
    if (showPincode) {
        push('pincode', 'PIN', suggestion.pincode, current.pincode);
    }
    if (suggestion.state_id && suggestion.state_name) {
        push('stateId', 'State', suggestion.state_name, current.stateName);
    }
    if (suggestion.city_id && suggestion.city_name) {
        push('cityId', 'City', suggestion.city_name, current.cityName);
    }

    return fields;
}

export function UdyamLookup({
    idPrefix = '',
    current,
    showContactPerson = true,
    showEmail = true,
    showPincode = false,
    onApply,
}: {
    idPrefix?: string;
    current: UdyamCurrentValues;
    showContactPerson?: boolean;
    showEmail?: boolean;
    showPincode?: boolean;
    onApply: (values: UdyamAppliedValues) => void;
}) {
    const lookupAvailable = useUlipFeature('udyam_lookup');
    const [udyamNo, setUdyamNo] = useState('');
    const [loading, setLoading] = useState(false);
    const [message, setMessage] = useState<string | null>(null);
    const [suggestion, setSuggestion] = useState<UdyamSuggestion | null>(null);
    const [selected, setSelected] = useState<Record<string, boolean>>({});
    const [applied, setApplied] = useState(false);
    const requestId = useRef(0);
    const udyamRef = useRef(udyamNo);
    udyamRef.current = udyamNo;

    const fields = suggestion
        ? reviewFields(
              suggestion,
              current,
              showContactPerson,
              showEmail,
              showPincode,
          )
        : [];

    async function fetchDetails(): Promise<void> {
        const requested = normalizeUdyamNo(udyamNo);
        if (!isCompleteUdyamNo(requested) || loading) {
            return;
        }

        const id = ++requestId.current;
        setLoading(true);
        setMessage(null);
        setApplied(false);

        try {
            const response = await fetch(udyamLookup.url(), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': csrfToken(),
                },
                body: JSON.stringify({ udyam_no: requested }),
            });
            const body = (await response.json()) as {
                status?: string;
                message?: string;
                suggestion?: UdyamSuggestion;
            };

            if (
                id !== requestId.current ||
                normalizeUdyamNo(udyamRef.current) !== requested
            ) {
                return;
            }

            if (!response.ok || body.status !== 'success' || !body.suggestion) {
                setSuggestion(null);
                setMessage(
                    body.message || 'Udyam lookup could not be completed.',
                );
                return;
            }

            setSuggestion(body.suggestion);
            const nextFields = reviewFields(
                body.suggestion,
                current,
                showContactPerson,
                showEmail,
                showPincode,
            );
            setSelected(
                Object.fromEntries(
                    nextFields.map((field) => [
                        field.key,
                        field.current === '' ||
                            field.current.toUpperCase() ===
                                field.next.toUpperCase(),
                    ]),
                ),
            );
            setMessage(null);
        } catch {
            if (id === requestId.current) {
                setSuggestion(null);
                setMessage('Udyam lookup could not be completed.');
            }
        } finally {
            if (id === requestId.current) {
                setLoading(false);
            }
        }
    }

    function useData(): void {
        if (!suggestion) {
            return;
        }

        const next: UdyamAppliedValues = {};
        for (const field of fields) {
            if (!selected[field.key]) {
                continue;
            }
            if (field.key === 'stateId') {
                next.stateId = suggestion.state_id ?? undefined;
                next.stateName = suggestion.state_name ?? undefined;
                continue;
            }
            if (field.key === 'cityId') {
                next.cityId = suggestion.city_id ?? undefined;
                next.cityName = suggestion.city_name ?? undefined;
                continue;
            }
            if (
                field.key === 'name' ||
                field.key === 'contactPerson' ||
                field.key === 'email' ||
                field.key === 'address' ||
                field.key === 'pincode'
            ) {
                next[field.key] = field.next;
            }
        }

        onApply(next);
        setApplied(true);
    }

    if (!lookupAvailable) {
        return null;
    }

    return (
        <div className="space-y-2">
            <div className="space-y-2">
                <Label htmlFor={`${idPrefix}udyam_no`}>Udyam number</Label>
                <div className="flex items-center gap-2">
                    <Input
                        id={`${idPrefix}udyam_no`}
                        value={udyamNo}
                        onChange={(event) => {
                            setUdyamNo(event.target.value.toUpperCase());
                            setSuggestion(null);
                            setMessage(null);
                            setApplied(false);
                        }}
                        className="uppercase"
                        autoComplete="off"
                        maxLength={19}
                    />
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="shrink-0"
                        disabled={!isCompleteUdyamNo(udyamNo) || loading}
                        onClick={() => {
                            void fetchDetails();
                        }}
                    >
                        {loading ? 'Fetching…' : 'Fetch details'}
                    </Button>
                </div>
            </div>
            {message ? (
                <p role="status" className="text-sm text-destructive">
                    {message}
                </p>
            ) : null}
            {suggestion ? (
                <div className="space-y-3 rounded-md border border-border bg-muted/30 p-3 text-sm">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <p className="font-medium">Review Udyam details</p>
                        {suggestion.enterprise_type ? (
                            <span className="rounded-md bg-emerald-100 px-2 py-0.5 text-xs text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200">
                                {suggestion.enterprise_type}
                            </span>
                        ) : null}
                    </div>
                    {suggestion.warnings.map((warning) => (
                        <p
                            key={warning}
                            className="text-xs text-amber-800 dark:text-amber-200"
                        >
                            {warning}
                        </p>
                    ))}
                    <dl className="grid gap-1 text-xs text-muted-foreground">
                        {suggestion.organisation_type ? (
                            <div>
                                Organisation type:{' '}
                                {suggestion.organisation_type}
                            </div>
                        ) : null}
                        {suggestion.major_activity ? (
                            <div>
                                Major activity: {suggestion.major_activity}
                            </div>
                        ) : null}
                        {suggestion.registration_date ? (
                            <div>
                                Registration date:{' '}
                                {suggestion.registration_date}
                            </div>
                        ) : null}
                    </dl>
                    <ul className="space-y-2">
                        {fields.map((field) => {
                            const differs =
                                field.current !== '' &&
                                field.current.toUpperCase() !==
                                    field.next.toUpperCase();

                            return (
                                <li
                                    key={field.key}
                                    className="flex items-start gap-2"
                                >
                                    <input
                                        type="checkbox"
                                        className="mt-1"
                                        checked={selected[field.key] ?? false}
                                        onChange={(event) =>
                                            setSelected((existing) => ({
                                                ...existing,
                                                [field.key]:
                                                    event.target.checked,
                                            }))
                                        }
                                    />
                                    <span>
                                        <span className="font-medium">
                                            {field.label}:{' '}
                                        </span>
                                        {field.next}
                                        {differs ? (
                                            <span className="mt-0.5 block text-xs text-amber-800 dark:text-amber-200">
                                                Current: {field.current}
                                            </span>
                                        ) : null}
                                    </span>
                                </li>
                            );
                        })}
                    </ul>
                    <Button type="button" size="sm" onClick={useData}>
                        {applied ? 'Data used' : 'Use data'}
                    </Button>
                </div>
            ) : null}
        </div>
    );
}
