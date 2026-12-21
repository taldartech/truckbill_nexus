import { useRef, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { DateInput } from '@/components/ui/date-input';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { getCsrfToken } from '@/lib/csrf';
import {
    isIsoDate,
    isSarathi02DlNumber,
    isTgsarathiDlNumber,
    sarathi01DlNumber,
} from '@/lib/driving-licence';
import { useUlipFeature } from '@/lib/ulip-availability';
import { lookup as sarathiLookup } from '@/routes/sarathi';

export type DrivingLicenceClass = {
    code: string | null;
    description: string | null;
};

export type DrivingLicenceSuggestion = {
    dl_number: string | null;
    holder_name: string | null;
    dob: string | null;
    mobile: string | null;
    address: string | null;
    state_id: string | null;
    state_name: string | null;
    city_id: string | null;
    city_name: string | null;
    status: string | null;
    status_label: string;
    is_active: boolean;
    non_transport_valid_to: string | null;
    transport_valid_to: string | null;
    valid_until: string | null;
    vehicle_classes: DrivingLicenceClass[];
    warnings: string[];
    source: string;
};

export type DrivingLicenceAppliedValues = {
    name?: string;
    licenseNumber?: string;
    licenseExpiry?: string;
    address?: string;
    mobile?: string;
    stateId?: string;
    stateName?: string;
    cityId?: string;
    cityName?: string;
};

type ReviewField = {
    key: keyof DrivingLicenceAppliedValues;
    label: string;
    next: string;
    current: string;
};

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
    suggestion: DrivingLicenceSuggestion,
    current: {
        name: string;
        licenseNumber: string;
        licenseExpiry: string;
        address: string;
        mobile: string;
        stateName: string;
        cityName: string;
    },
): ReviewField[] {
    const fields: ReviewField[] = [];
    const push = (
        key: keyof DrivingLicenceAppliedValues,
        label: string,
        next: string | null | undefined,
        currentValue: string,
    ) => {
        if (!next) {
            return;
        }
        fields.push({
            key,
            label,
            next,
            current: currentValue.trim(),
        });
    };

    push('name', 'Driver name', suggestion.holder_name, current.name);
    push(
        'licenseNumber',
        'Licence number',
        suggestion.dl_number,
        current.licenseNumber,
    );
    push(
        'licenseExpiry',
        'Licence expiry',
        suggestion.valid_until,
        current.licenseExpiry,
    );
    push('mobile', 'Mobile number', suggestion.mobile, current.mobile);
    push('address', 'Address', suggestion.address, current.address);
    if (suggestion.state_id && suggestion.state_name) {
        push('stateId', 'State', suggestion.state_name, current.stateName);
    }
    if (suggestion.city_id && suggestion.city_name) {
        push('cityId', 'City', suggestion.city_name, current.cityName);
    }

    return fields;
}

export function DrivingLicenceLookup({
    idPrefix = '',
    licenseNumber,
    licenseExpiry,
    driverName,
    driverAddress = '',
    driverMobile = '',
    stateName = '',
    cityName = '',
    required,
    error,
    nativeForm,
    licenseFieldName,
    onLicenseNumberChange,
    onApply,
}: {
    idPrefix?: string;
    licenseNumber: string;
    licenseExpiry: string;
    driverName: string;
    driverAddress?: string;
    driverMobile?: string;
    stateName?: string;
    cityName?: string;
    required: boolean;
    error?: string;
    nativeForm: boolean;
    licenseFieldName: string;
    onLicenseNumberChange: (value: string) => void;
    onApply: (values: DrivingLicenceAppliedValues) => void;
}) {
    const lookupAvailable = useUlipFeature('sarathi_lookup');
    const numberLookupAvailable = useUlipFeature('sarathi_number_lookup');
    const dobLookupAvailable = useUlipFeature('sarathi_dob_lookup');
    const telanganaLookupAvailable = useUlipFeature('tgsarathi_lookup');
    const [withDob, setWithDob] = useState(false);
    const [telangana, setTelangana] = useState(false);
    const [dob, setDob] = useState('');
    const [loading, setLoading] = useState(false);
    const [message, setMessage] = useState<string | null>(null);
    const [suggestion, setSuggestion] =
        useState<DrivingLicenceSuggestion | null>(null);
    const [selected, setSelected] = useState<Record<string, boolean>>({});
    const requestId = useRef(0);
    const licenseRef = useRef(licenseNumber);
    licenseRef.current = licenseNumber;

    const telanganaOnly =
        telanganaLookupAvailable &&
        !numberLookupAvailable &&
        !dobLookupAvailable;
    const useTelangana =
        telanganaLookupAvailable && (telangana || telanganaOnly);
    const useDob =
        !useTelangana &&
        dobLookupAvailable &&
        (withDob || !numberLookupAvailable);
    const canVerify = useTelangana
        ? isTgsarathiDlNumber(licenseNumber)
        : useDob
          ? sarathi01DlNumber(licenseNumber) !== null && isIsoDate(dob)
          : isSarathi02DlNumber(licenseNumber);
    const currentValues = {
        name: driverName,
        licenseNumber,
        licenseExpiry,
        address: driverAddress,
        mobile: driverMobile,
        stateName,
        cityName,
    };
    const fields = suggestion ? reviewFields(suggestion, currentValues) : [];
    const showDobCheckbox = numberLookupAvailable && dobLookupAvailable;
    const showLookupOptions = showDobCheckbox || telanganaLookupAvailable;

    async function verify(): Promise<void> {
        if (!canVerify || loading) {
            return;
        }

        const requested = licenseNumber;
        const id = ++requestId.current;
        setLoading(true);
        setMessage(null);

        try {
            const response = await fetch(sarathiLookup.url(), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': csrfToken(),
                },
                body: JSON.stringify({
                    dl_number: requested,
                    telangana: useTelangana,
                    with_dob: useDob,
                    ...(useDob ? { dob } : {}),
                }),
            });
            const body = (await response.json()) as {
                status?: string;
                message?: string;
                licence?: DrivingLicenceSuggestion;
            };

            if (id !== requestId.current || licenseRef.current !== requested) {
                return;
            }

            if (!response.ok || body.status !== 'success' || !body.licence) {
                setSuggestion(null);
                setMessage(
                    body.message ||
                        'Driving licence verification could not be completed.',
                );
                return;
            }

            setSuggestion(body.licence);
            const nextFields = reviewFields(body.licence, currentValues);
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
                setMessage(
                    'Driving licence verification could not be completed.',
                );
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

        const applied: DrivingLicenceAppliedValues = {};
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
            if (
                field.key === 'name' ||
                field.key === 'licenseNumber' ||
                field.key === 'licenseExpiry' ||
                field.key === 'address' ||
                field.key === 'mobile'
            ) {
                applied[field.key] = field.next;
            }
        }

        onApply(applied);
    }

    return (
        <div className="space-y-3" data-testid="driving-licence-lookup">
            <div className="space-y-2">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-start">
                    <div className="min-w-0 flex-1 space-y-2">
                        <Label
                            htmlFor={`${idPrefix}license_number`}
                            required={required}
                            className="block"
                        >
                            Licence number
                        </Label>
                        <Input
                            id={`${idPrefix}license_number`}
                            required={required}
                            value={licenseNumber}
                            autoComplete="off"
                            onChange={(event) => {
                                onLicenseNumberChange(event.target.value);
                                setSuggestion(null);
                                setMessage(null);
                            }}
                        />
                    </div>
                    {lookupAvailable && useDob ? (
                        <div className="space-y-2 sm:w-44">
                            <Label
                                htmlFor={`${idPrefix}dl_dob`}
                                required
                                className="block"
                            >
                                Date of birth
                            </Label>
                            <DateInput
                                id={`${idPrefix}dl_dob`}
                                value={dob}
                                onChange={(event) => {
                                    setDob(event.target.value);
                                    setSuggestion(null);
                                    setMessage(null);
                                }}
                            />
                        </div>
                    ) : null}
                    {lookupAvailable ? (
                        <div className="space-y-2">
                            <span
                                className="invisible hidden text-sm leading-none font-medium sm:block"
                                aria-hidden="true"
                            >
                                Verify
                            </span>
                            <Button
                                type="button"
                                variant="outline"
                                className="h-9 w-full shrink-0 sm:w-auto"
                                disabled={!canVerify || loading}
                                onClick={() => {
                                    void verify();
                                }}
                            >
                                {loading ? 'Verifying…' : 'Verify'}
                            </Button>
                        </div>
                    ) : null}
                </div>
                {nativeForm && licenseNumber !== '' ? (
                    <input
                        type="hidden"
                        name={licenseFieldName}
                        value={licenseNumber}
                    />
                ) : null}
                <InputError message={error} />
            </div>
            {showLookupOptions ? (
                <div className="flex flex-wrap items-center gap-x-6 gap-y-2">
                    {showDobCheckbox ? (
                        <label className="flex items-center gap-2 text-sm">
                            <input
                                type="checkbox"
                                checked={withDob && !useTelangana}
                                disabled={useTelangana}
                                onChange={(event) => {
                                    setWithDob(event.target.checked);
                                    setSuggestion(null);
                                    setMessage(null);
                                }}
                            />
                            Verify with date of birth
                        </label>
                    ) : null}
                    {telanganaLookupAvailable ? (
                        <label className="flex items-center gap-2 text-sm">
                            <input
                                type="checkbox"
                                checked={telangana || telanganaOnly}
                                disabled={telanganaOnly}
                                onChange={(event) => {
                                    const checked = event.target.checked;
                                    setTelangana(checked);
                                    if (checked) {
                                        setWithDob(false);
                                    }
                                    setSuggestion(null);
                                    setMessage(null);
                                }}
                            />
                            Telangana Licence
                        </label>
                    ) : null}
                </div>
            ) : null}
            {message ? (
                <p role="status" className="text-sm text-destructive">
                    {message}
                </p>
            ) : null}
            {suggestion ? (
                <div className="space-y-3 rounded-md border border-border bg-muted/30 p-3 text-sm">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <p className="font-medium">Review licence details</p>
                        <span
                            className={
                                suggestion.is_active
                                    ? 'rounded-md bg-emerald-100 px-2 py-0.5 text-xs text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200'
                                    : 'rounded-md bg-amber-100 px-2 py-0.5 text-xs text-amber-950 dark:bg-amber-950 dark:text-amber-200'
                            }
                        >
                            {suggestion.status_label}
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
                    <dl className="grid gap-2 sm:grid-cols-2">
                        {suggestion.holder_name ? (
                            <div>
                                <dt className="text-xs text-muted-foreground">
                                    Holder
                                </dt>
                                <dd>{suggestion.holder_name}</dd>
                            </div>
                        ) : null}
                        {suggestion.mobile ? (
                            <div>
                                <dt className="text-xs text-muted-foreground">
                                    Mobile
                                </dt>
                                <dd>{suggestion.mobile}</dd>
                            </div>
                        ) : null}
                        {suggestion.transport_valid_to ? (
                            <div>
                                <dt className="text-xs text-muted-foreground">
                                    Transport validity
                                </dt>
                                <dd>{suggestion.transport_valid_to}</dd>
                            </div>
                        ) : null}
                        {suggestion.non_transport_valid_to ? (
                            <div>
                                <dt className="text-xs text-muted-foreground">
                                    Non-transport validity
                                </dt>
                                <dd>{suggestion.non_transport_valid_to}</dd>
                            </div>
                        ) : null}
                    </dl>
                    {suggestion.vehicle_classes.length > 0 ? (
                        <div>
                            <p className="text-xs text-muted-foreground">
                                Vehicle classes
                            </p>
                            <ul className="mt-1 list-disc space-y-1 pl-5">
                                {suggestion.vehicle_classes.map(
                                    (item, index) => (
                                        <li
                                            key={`${item.code ?? 'class'}-${index}`}
                                        >
                                            {item.description ||
                                                item.code ||
                                                'Class'}
                                        </li>
                                    ),
                                )}
                            </ul>
                        </div>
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
