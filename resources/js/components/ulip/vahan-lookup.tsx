import { useEffect, useRef } from 'react';
import { Button } from '@/components/ui/button';
import { getCsrfToken } from '@/lib/csrf';
import { formatDisplayDate } from '@/lib/dates';
import { useUlipFeature } from '@/lib/ulip-availability';
import { normalizeVehicleRegistration } from '@/lib/vehicle-registration';
import { lookup as tgvahanLookup } from '@/routes/tgvahan';
import { chassisLookup as vahanChassisLookup } from '@/routes/vahan';
import { lookup as vahanLookup } from '@/routes/vahan';

const ULIP_VEHICLE_PATTERN = /^[A-Z0-9]{5,11}$/;
const VAHAN_CHASSIS_PATTERN = /^[^\s]{5,24}$/;
const VAHAN_ENGINE_PATTERN = /^[^\s]{1,30}$/;

export type VahanTruckSuggestion = {
    registration_number: string | null;
    registration_date: string | null;
    vehicle_type: string | null;
    make: string | null;
    model: string | null;
    manufacture_year: string | null;
    chassis_number?: string | null;
    engine_number?: string | null;
};

export type VahanDocumentSuggestion = {
    document_number: string | null;
    issuing_authority: string | null;
    issue_date: string | null;
    effective_date: string | null;
    expiry_date: string | null;
};

export type VahanSuggestion = {
    vehicle_number: string;
    truck: VahanTruckSuggestion;
    documents: Record<string, VahanDocumentSuggestion>;
};

export const VAHAN_DOCUMENT_TYPE_OPTIONS = [
    ['registration_certificate', 'Registration Certificate'],
    ['insurance', 'Insurance'],
    ['fitness_certificate', 'Fitness Certificate'],
    ['puc', 'PUC Certificate'],
    ['road_tax', 'Road Tax'],
    ['national_permit', 'National Permit'],
] as const;

export type VahanDocumentTypeCode =
    (typeof VAHAN_DOCUMENT_TYPE_OPTIONS)[number][0];

function filledText(value: string | null | undefined): string | null {
    const text = value?.trim() ?? '';

    return text === '' ? null : text;
}

export function vahanDocumentHasEnoughData(
    code: string,
    fields: VahanDocumentSuggestion | undefined,
): boolean {
    if (!fields) {
        return false;
    }

    const number = filledText(fields.document_number);
    const authority = filledText(fields.issuing_authority);
    const expiry = filledText(fields.expiry_date);

    if (code === 'registration_certificate') {
        return number !== null;
    }
    if (code === 'insurance') {
        return expiry !== null && (number !== null || authority !== null);
    }
    if (
        code === 'fitness_certificate' ||
        code === 'puc' ||
        code === 'road_tax' ||
        code === 'national_permit'
    ) {
        return expiry !== null;
    }

    return false;
}

export function availableVahanDocumentTypes(
    documents: Record<string, VahanDocumentSuggestion> | null,
): Array<{ code: VahanDocumentTypeCode; label: string }> {
    if (!documents) {
        return [];
    }

    return VAHAN_DOCUMENT_TYPE_OPTIONS.filter(([code]) =>
        vahanDocumentHasEnoughData(code, documents[code]),
    ).map(([code, label]) => ({ code, label }));
}

export function vahanDocumentPreviewLines(
    fields: VahanDocumentSuggestion,
): string[] {
    const lines: string[] = [];
    const number = filledText(fields.document_number);
    const authority = filledText(fields.issuing_authority);
    const issueDate = filledText(fields.issue_date);
    const expiryDate = filledText(fields.expiry_date);

    if (number) {
        lines.push(`Document number: ${number}`);
    }
    if (authority) {
        lines.push(`Issuing authority: ${authority}`);
    }
    if (issueDate) {
        lines.push(`Issue date: ${formatDisplayDate(issueDate)}`);
    }
    if (expiryDate) {
        lines.push(`Expiry date: ${formatDisplayDate(expiryDate)}`);
    }

    return lines;
}

export type VahanReviewField = {
    key: string;
    label: string;
    next: string;
    current: string;
};

export function normalizeVahanVehicleNumber(value: string): string {
    return normalizeVehicleRegistration(value);
}

export function isVahanVehicleNumber(value: string): boolean {
    return ULIP_VEHICLE_PATTERN.test(normalizeVahanVehicleNumber(value));
}

export function isTelanganaVehicleNumber(value: string): boolean {
    return normalizeVahanVehicleNumber(value).startsWith('TG');
}

export function normalizeVahanChassisOrEngine(value: string): string {
    return value.trim();
}

export function isVahanChassisNumber(value: string): boolean {
    return VAHAN_CHASSIS_PATTERN.test(normalizeVahanChassisOrEngine(value));
}

export function isVahanEngineNumber(value: string): boolean {
    return VAHAN_ENGINE_PATTERN.test(normalizeVahanChassisOrEngine(value));
}

function csrfToken(): string {
    const fromMeta = getCsrfToken();
    if (fromMeta !== '') {
        return fromMeta;
    }

    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

function valuesDiffer(current: string, next: string): boolean {
    return current !== '' && current.toUpperCase() !== next.toUpperCase();
}

export function reviewNeedsConfirmation(fields: VahanReviewField[]): boolean {
    return fields.some((field) => valuesDiffer(field.current, field.next));
}

export function defaultSelectedFields(
    fields: VahanReviewField[],
): Record<string, boolean> {
    return Object.fromEntries(
        fields.map((field) => [
            field.key,
            field.current === '' ||
                field.current.toUpperCase() === field.next.toUpperCase(),
        ]),
    );
}

export function truckReviewFields(
    suggestion: VahanSuggestion,
    current: {
        registrationDate: string;
        vehicleType: string;
        make: string;
        model: string;
        manufactureYear: string;
        chassisNumber?: string;
        engineNumber?: string;
        includeOwnFleet: boolean;
    },
): VahanReviewField[] {
    const fields: VahanReviewField[] = [];
    const push = (
        key: string,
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

    push(
        'registration_date',
        'Registration Date',
        suggestion.truck.registration_date,
        current.registrationDate,
    );

    if (current.includeOwnFleet) {
        push(
            'vehicle_type',
            'Vehicle type',
            suggestion.truck.vehicle_type,
            current.vehicleType,
        );
        push('make', 'Make', suggestion.truck.make, current.make);
        push('model', 'Model', suggestion.truck.model, current.model);
        push(
            'manufacture_year',
            'Manufacture year',
            suggestion.truck.manufacture_year,
            current.manufactureYear,
        );
        push(
            'chassis_number',
            'Chassis number',
            suggestion.truck.chassis_number,
            current.chassisNumber ?? '',
        );
        push(
            'engine_number',
            'Engine number',
            suggestion.truck.engine_number,
            current.engineNumber ?? '',
        );
    }

    return fields;
}

export function documentReviewFields(
    suggestion: VahanSuggestion,
    documentTypeCode: string | null,
    current: {
        vehicleNumber: string;
        documentNumber: string;
        issuingAuthority: string;
        issueDate: string;
        effectiveDate: string;
        expiryDate: string;
        expiryApplicable: boolean;
    },
): VahanReviewField[] {
    const mapped =
        documentTypeCode !== null
            ? (suggestion.documents[documentTypeCode] ?? null)
            : null;
    const fields: VahanReviewField[] = [];
    const push = (
        key: string,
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

    push(
        'vehicle_number',
        'Vehicle Number',
        suggestion.vehicle_number,
        current.vehicleNumber,
    );

    if (mapped) {
        push(
            'document_number',
            'Document Number',
            mapped.document_number,
            current.documentNumber,
        );
        push(
            'issuing_authority',
            'Issuing Authority',
            mapped.issuing_authority,
            current.issuingAuthority,
        );
        push('issue_date', 'Issue Date', mapped.issue_date, current.issueDate);
        push(
            'effective_date',
            'Effective Date',
            mapped.effective_date,
            current.effectiveDate,
        );
        if (current.expiryApplicable) {
            push(
                'expiry_date',
                'Expiry Date',
                mapped.expiry_date,
                current.expiryDate,
            );
        }
    }

    return fields;
}

export async function fetchVahanSuggestion(input: {
    vehicleNumber: string;
    vehicleId?: string;
}): Promise<{
    status: string;
    message: string | null;
    suggestion: VahanSuggestion | null;
}> {
    const response = await fetch(vahanLookup.url(), {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': csrfToken(),
        },
        body: JSON.stringify({
            vehicle_number: normalizeVahanVehicleNumber(input.vehicleNumber),
            ...(input.vehicleId ? { vehicle_id: input.vehicleId } : {}),
        }),
    });
    const body = (await response.json()) as {
        status?: string;
        message?: string;
        suggestion?: VahanSuggestion;
    };

    if (!response.ok || body.status !== 'success' || !body.suggestion) {
        return {
            status: body.status ?? 'error',
            message: body.message || 'VAHAN lookup could not be completed.',
            suggestion: null,
        };
    }

    return {
        status: 'success',
        message: null,
        suggestion: body.suggestion,
    };
}

export function VahanReviewPanel({
    fields,
    selected,
    onSelectedChange,
    onApply,
    applyLabel = 'Apply selected',
}: {
    fields: VahanReviewField[];
    selected: Record<string, boolean>;
    onSelectedChange: (next: Record<string, boolean>) => void;
    onApply: () => void;
    applyLabel?: string;
}) {
    if (fields.length === 0) {
        return null;
    }

    return (
        <div className="space-y-2 rounded-md border border-border bg-muted/30 p-3">
            <p className="text-xs text-muted-foreground">
                Review the VAHAN values before applying them. Fields that
                already have a different value stay unchecked until you confirm.
            </p>
            <ul className="space-y-2">
                {fields.map((field) => {
                    const differs = valuesDiffer(field.current, field.next);

                    return (
                        <li
                            key={field.key}
                            className="flex items-start gap-2 text-sm"
                        >
                            <input
                                type="checkbox"
                                className="mt-1"
                                checked={selected[field.key] ?? false}
                                onChange={(event) =>
                                    onSelectedChange({
                                        ...selected,
                                        [field.key]: event.target.checked,
                                    })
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
            <Button type="button" size="sm" onClick={onApply}>
                {applyLabel}
            </Button>
        </div>
    );
}

export function VahanTruckFetchButton({
    vehicleNumber,
    disabled,
    loading,
    onClick,
}: {
    vehicleNumber: string;
    disabled?: boolean;
    loading: boolean;
    onClick: () => void;
}) {
    const vahanAvailable = useUlipFeature('vahan_lookup');
    const tgvahanAvailable = useUlipFeature('tgvahan_lookup');
    const lookupAvailable = isTelanganaVehicleNumber(vehicleNumber)
        ? tgvahanAvailable
        : vahanAvailable;
    if (!lookupAvailable) {
        return null;
    }

    return (
        <Button
            type="button"
            variant="outline"
            className="shrink-0"
            disabled={
                disabled || loading || !isVahanVehicleNumber(vehicleNumber)
            }
            onClick={onClick}
        >
            {loading ? 'Fetching…' : 'Fetch Details'}
        </Button>
    );
}

export async function fetchTgvahanSuggestion(input: {
    vehicleNumber: string;
    vehicleId?: string;
}): Promise<{
    status: string;
    message: string | null;
    suggestion: VahanSuggestion | null;
}> {
    const response = await fetch(tgvahanLookup.url(), {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': csrfToken(),
        },
        body: JSON.stringify({
            vehicle_number: normalizeVahanVehicleNumber(input.vehicleNumber),
            ...(input.vehicleId ? { vehicle_id: input.vehicleId } : {}),
        }),
    });
    const body = (await response.json()) as {
        status?: string;
        message?: string;
        suggestion?: VahanSuggestion;
    };

    if (!response.ok || body.status !== 'success' || !body.suggestion) {
        return {
            status: body.status ?? 'error',
            message:
                body.message ||
                'Telangana VAHAN lookup could not be completed.',
            suggestion: null,
        };
    }

    return {
        status: 'success',
        message: null,
        suggestion: body.suggestion,
    };
}

export async function fetchVahanChassisSuggestion(input: {
    chassisNumber: string;
    engineNumber: string;
    vehicleId?: string;
}): Promise<{
    status: string;
    message: string | null;
    suggestion: VahanSuggestion | null;
}> {
    const response = await fetch(vahanChassisLookup.url(), {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': csrfToken(),
        },
        body: JSON.stringify({
            chassis_number: normalizeVahanChassisOrEngine(input.chassisNumber),
            engine_number: normalizeVahanChassisOrEngine(input.engineNumber),
            ...(input.vehicleId ? { vehicle_id: input.vehicleId } : {}),
        }),
    });
    const body = (await response.json()) as {
        status?: string;
        message?: string;
        suggestion?: VahanSuggestion;
    };

    if (!response.ok || body.status !== 'success' || !body.suggestion) {
        return {
            status: body.status ?? 'error',
            message: body.message || 'VAHAN lookup could not be completed.',
            suggestion: null,
        };
    }

    return {
        status: 'success',
        message: null,
        suggestion: body.suggestion,
    };
}

export function VahanChassisFetchButton({
    chassisNumber,
    engineNumber,
    disabled,
    loading,
    onClick,
}: {
    chassisNumber: string;
    engineNumber: string;
    disabled?: boolean;
    loading: boolean;
    onClick: () => void;
}) {
    const lookupAvailable = useUlipFeature('vahan_chassis_lookup');
    if (!lookupAvailable) {
        return null;
    }

    return (
        <Button
            type="button"
            variant="outline"
            className="shrink-0"
            disabled={
                disabled ||
                loading ||
                !isVahanChassisNumber(chassisNumber) ||
                !isVahanEngineNumber(engineNumber)
            }
            onClick={onClick}
        >
            {loading ? 'Fetching…' : 'Fetch Details'}
        </Button>
    );
}

export async function fetchTruckCreateSuggestion(input: {
    vehicleNumber: string;
    vehicleId?: string;
}): Promise<{
    status: string;
    message: string | null;
    suggestion: VahanSuggestion | null;
}> {
    if (isTelanganaVehicleNumber(input.vehicleNumber)) {
        return fetchTgvahanSuggestion(input);
    }

    return fetchVahanSuggestion(input);
}

export function truckCreateLookupSource(
    vehicleNumber: string,
): 'vahan' | 'tgvahan' {
    return isTelanganaVehicleNumber(vehicleNumber) ? 'tgvahan' : 'vahan';
}

export function useVahanLookupAvailability(): boolean {
    return useUlipFeature('vahan_lookup');
}

export function useVahanRequestGuard() {
    const requestId = useRef(0);

    useEffect(() => {
        return () => {
            requestId.current += 1;
        };
    }, []);

    return requestId;
}
