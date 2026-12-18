import { type ReactNode, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { getCsrfToken } from '@/lib/csrf';
import { useUlipFeature } from '@/lib/ulip-availability';
import { lookup as gstinLookup } from '@/routes/gstin';

const GSTIN_PATTERN = /^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/;

export type GstinLookupProfile = 'company' | 'party' | 'branch';

export type GstPlace = {
    key: string;
    label: string;
    line: string | null;
    pincode: string | null;
};

export type GstSuggestion = {
    gstin: string;
    legal_name: string | null;
    pan: string | null;
    gst_registration_type: 'regular' | 'composition' | null;
    registration_status: string | null;
    is_active: boolean;
    address: string | null;
    state_id: string | null;
    state_name: string | null;
    city_id: string | null;
    city_name: string | null;
    pincode: string | null;
    places: GstPlace[];
    warnings: string[];
};

export type GstinCurrentValues = {
    name?: string;
    pan?: string;
    gstin?: string;
    address?: string;
    stateName?: string;
    cityName?: string;
    pincode?: string;
    gstRegistrationType?: string;
    gstApplicable?: boolean | null;
};

export type GstinAppliedValues = {
    name?: string;
    pan?: string;
    gstin?: string;
    address?: string;
    stateId?: string;
    stateName?: string;
    cityId?: string;
    cityName?: string;
    pincode?: string;
    gstRegistrationType?: string;
    gstApplicable?: boolean;
};

type ReviewField = {
    key: keyof GstinAppliedValues;
    label: string;
    next: string;
    current: string;
};

function normalizeGstin(value: string): string {
    return value.toUpperCase().replace(/\s+/g, '');
}

export function isCompleteGstin(value: string): boolean {
    return GSTIN_PATTERN.test(normalizeGstin(value));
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
    profile: GstinLookupProfile,
    suggestion: GstSuggestion,
    current: GstinCurrentValues,
    place: GstPlace | null,
    allowRegistrationType: boolean,
): ReviewField[] {
    const fields: ReviewField[] = [];
    const push = (
        key: keyof GstinAppliedValues,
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

    push('gstin', 'GSTIN', suggestion.gstin, current.gstin);

    if (profile !== 'branch') {
        push('name', 'Name', suggestion.legal_name, current.name);
        push('pan', 'PAN', suggestion.pan, current.pan);
        push(
            'address',
            'Address',
            place?.line ?? suggestion.address,
            current.address,
        );
        push(
            'pincode',
            'PIN',
            place?.pincode ?? suggestion.pincode,
            current.pincode,
        );
        if (suggestion.state_id && suggestion.state_name) {
            push('stateId', 'State', suggestion.state_name, current.stateName);
        }
        if (suggestion.city_id && suggestion.city_name) {
            push('cityId', 'City', suggestion.city_name, current.cityName);
        }
    }

    if (
        allowRegistrationType &&
        suggestion.gst_registration_type &&
        profile !== 'party'
    ) {
        push(
            'gstRegistrationType',
            'GST registration type',
            suggestion.gst_registration_type,
            current.gstRegistrationType,
        );
    }

    if (profile === 'party' && suggestion.is_active) {
        push(
            'gstApplicable',
            'GST applicable',
            'Yes',
            current.gstApplicable === true
                ? 'Yes'
                : current.gstApplicable === false
                  ? 'No'
                  : '',
        );
    }

    return fields;
}

export function GstinLookup({
    gstin,
    companyId,
    profile,
    current,
    allowRegistrationType = true,
    onApply,
    children,
}: {
    gstin: string;
    companyId?: string | null;
    profile: GstinLookupProfile;
    current: GstinCurrentValues;
    allowRegistrationType?: boolean;
    onApply: (values: GstinAppliedValues) => void;
    children: ReactNode;
}) {
    const lookupAvailable = useUlipFeature('gstin_lookup');
    const [loading, setLoading] = useState(false);
    const [message, setMessage] = useState<string | null>(null);
    const [suggestion, setSuggestion] = useState<GstSuggestion | null>(null);
    const [placeKey, setPlaceKey] = useState('principal');
    const [selected, setSelected] = useState<Record<string, boolean>>({});
    const requestId = useRef(0);
    const gstinRef = useRef(gstin);
    gstinRef.current = gstin;

    const place =
        suggestion?.places.find((item) => item.key === placeKey) ??
        suggestion?.places[0] ??
        null;
    const fields = suggestion
        ? reviewFields(
              profile,
              suggestion,
              current,
              place,
              allowRegistrationType,
          )
        : [];

    async function fetchDetails(): Promise<void> {
        const requested = normalizeGstin(gstin);
        if (!isCompleteGstin(requested) || loading) {
            return;
        }

        const id = ++requestId.current;
        setLoading(true);
        setMessage(null);

        try {
            const response = await fetch(gstinLookup.url(), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': csrfToken(),
                },
                body: JSON.stringify({
                    gstin: requested,
                    ...(companyId ? { company_id: companyId } : {}),
                }),
            });
            const body = (await response.json()) as {
                status?: string;
                message?: string;
                suggestion?: GstSuggestion;
            };

            if (
                id !== requestId.current ||
                normalizeGstin(gstinRef.current) !== requested
            ) {
                return;
            }

            if (!response.ok || body.status !== 'success' || !body.suggestion) {
                setSuggestion(null);
                setMessage(
                    body.message || 'GST lookup could not be completed.',
                );
                return;
            }

            setSuggestion(body.suggestion);
            setPlaceKey(body.suggestion.places[0]?.key ?? 'principal');
            const nextFields = reviewFields(
                profile,
                body.suggestion,
                current,
                body.suggestion.places[0] ?? null,
                allowRegistrationType,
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
                setMessage('GST lookup could not be completed.');
            }
        } finally {
            if (id === requestId.current) {
                setLoading(false);
            }
        }
    }

    function applySelected(): void {
        if (!suggestion) {
            return;
        }

        const applied: GstinAppliedValues = {};
        for (const field of fields) {
            if (!selected[field.key]) {
                continue;
            }
            if (field.key === 'stateId') {
                applied.stateId = suggestion.state_id ?? undefined;
                applied.stateName = suggestion.state_name ?? undefined;
                continue;
            }
            if (field.key === 'cityId') {
                applied.cityId = suggestion.city_id ?? undefined;
                applied.cityName = suggestion.city_name ?? undefined;
                continue;
            }
            if (field.key === 'gstApplicable') {
                applied.gstApplicable = true;
                continue;
            }
            if (
                field.key === 'name' ||
                field.key === 'pan' ||
                field.key === 'gstin' ||
                field.key === 'address' ||
                field.key === 'pincode' ||
                field.key === 'gstRegistrationType'
            ) {
                applied[field.key] = field.next;
            }
        }

        onApply(applied);
    }

    if (!lookupAvailable) {
        return <>{children}</>;
    }

    return (
        <div className="space-y-2">
            <div className="flex items-end gap-2">
                <div className="min-w-0 flex-1">{children}</div>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    className="mb-0.5 shrink-0"
                    disabled={!isCompleteGstin(gstin) || loading}
                    onClick={() => {
                        void fetchDetails();
                    }}
                >
                    {loading ? 'Fetching…' : 'Fetch details'}
                </Button>
            </div>
            {message ? (
                <p role="status" className="text-sm text-destructive">
                    {message}
                </p>
            ) : null}
            {suggestion ? (
                <div className="space-y-3 rounded-md border border-border bg-muted/30 p-3 text-sm">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <p className="font-medium">Review GST details</p>
                        <span
                            className={
                                suggestion.is_active
                                    ? 'rounded-md bg-emerald-100 px-2 py-0.5 text-xs text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200'
                                    : 'rounded-md bg-amber-100 px-2 py-0.5 text-xs text-amber-950 dark:bg-amber-950 dark:text-amber-200'
                            }
                        >
                            {suggestion.registration_status || 'Unknown status'}
                        </span>
                    </div>
                    {suggestion.warnings.map((warning) => (
                        <p
                            key={warning}
                            className="text-xs text-amber-800 dark:text-amber-200"
                        >
                            {warning}
                        </p>
                    ))}
                    {profile === 'branch' ? (
                        <p className="text-xs text-muted-foreground">
                            Branch name and address stay as entered. Choose a
                            place only to read the registered address.
                        </p>
                    ) : null}
                    {suggestion.places.length > 1 ? (
                        <label className="block space-y-1 text-xs">
                            <span>Place of business</span>
                            <select
                                className="flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                value={place?.key ?? ''}
                                onChange={(event) =>
                                    setPlaceKey(event.target.value)
                                }
                            >
                                {suggestion.places.map((item) => (
                                    <option key={item.key} value={item.key}>
                                        {item.label}
                                    </option>
                                ))}
                            </select>
                        </label>
                    ) : null}
                    {place?.line ? (
                        <p className="text-xs text-muted-foreground">
                            {place.line}
                        </p>
                    ) : null}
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
                    <Button type="button" size="sm" onClick={applySelected}>
                        Apply selected
                    </Button>
                </div>
            ) : null}
        </div>
    );
}
