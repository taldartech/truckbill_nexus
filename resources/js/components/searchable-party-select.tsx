import {
    QuickCreatePartySheet,
    type QuickCreatePartyRole,
} from '@/components/masters/quick-create-party-sheet';
import type { DriverModule } from '@/lib/driver-type';
import {
    SearchableCombobox,
    type ComboboxOption,
} from '@/components/searchable-combobox';
import { invalidateSelectOptionCaches } from '@/lib/select-option-cache';
import { usePage } from '@inertiajs/react';
import { useCallback, useMemo, useRef, useState } from 'react';

export type PartyOption = {
    id: string;
    name: string;
    short_name?: string | null;
    city?: string | null;
    state?: string | null;
    city_id?: string | null;
    state_id?: string | null;
    contact_number?: string | null;
    gstin?: string | null;
    default_bilty_charge?: string | null;
    default_bilty_charge_type?: string | null;
    default_surcharge?: string | null;
    default_surcharge_type?: string | null;
    default_handling_charge?: string | null;
    default_handling_charge_type?: string | null;
    /** Present on driver-role options. */
    driver_type?: string | null;
    license_number?: string | null;
    license_expiry?: string | null;
};

type Props = {
    id: string;
    name: string;
    label: string;
    options: PartyOption[];
    /** Server search endpoint (e.g. /parties/options). When set, searches beyond the initial option list. */
    searchUrl?: string | null;
    /** Required role for remote search (e.g. customer). */
    role?: string;
    /** Optional multi-role remote search. */
    roles?: string[];
    /** Optional purpose flag for specialized option sets (e.g. ftl_invoice). */
    purpose?: string;
    required?: boolean;
    /** Shows the required star without native validation (form checks it itself). */
    requiredMark?: boolean;
    defaultValue?: string;
    value?: string;
    onValueChange?: (value: string) => void;
    onPartyChange?: (party: PartyOption | null) => void;
    emptyMessage?: string;
    /** Full-page create fallback when quick create is unavailable. */
    createHref?: string | null;
    createLabel?: string;
    /** JSON store URL for inline quick create (preferred over createHref). */
    createStoreUrl?: string | null;
    /** Role assigned when quick-creating from this selector. */
    createRole?: QuickCreatePartyRole;
    error?: string;
    className?: string;
    disabled?: boolean;
    /** Operation using this driver selector. Broker lists Temporary drivers only; OwnFleet lists both. */
    driverModule?: DriverModule;
};

function partyOptionLabel(option: PartyOption): string {
    const shortName = option.short_name?.trim() ?? '';
    const parts = [
        shortName !== '' && shortName !== option.name
            ? `${option.name} (${shortName})`
            : option.name,
    ];
    if (option.city) {
        parts.push(option.city);
    }
    if (option.contact_number) {
        parts.push(option.contact_number);
    }
    return parts.join(' · ');
}

function toComboboxOption(option: PartyOption): ComboboxOption {
    return {
        id: option.id,
        label: partyOptionLabel(option),
        keywords: option.short_name ? [option.short_name] : undefined,
    };
}

/**
 * Searchable party selector for role-filtered master options.
 * Supports optional server-side search for large Party masters.
 */
export function SearchablePartySelect({
    id,
    name,
    label,
    options,
    searchUrl,
    role,
    roles,
    purpose,
    required = false,
    requiredMark = false,
    defaultValue = '',
    value,
    onValueChange,
    onPartyChange,
    emptyMessage = 'No eligible parties available.',
    createHref,
    createLabel = 'Add',
    createStoreUrl,
    createRole,
    error,
    className,
    disabled = false,
    driverModule,
}: Props) {
    const page = usePage();
    const partyByIdRef = useRef<Map<string, PartyOption>>(new Map());
    const [extraOptions, setExtraOptions] = useState<PartyOption[]>([]);
    const [quickCreateOpen, setQuickCreateOpen] = useState(false);

    const currentValue = value ?? defaultValue;
    const mergedOptions = useMemo(() => {
        const map = new Map<string, PartyOption>();
        for (const option of [...options, ...extraOptions]) {
            const brokerExcluded =
                driverModule === 'broker' &&
                option.driver_type === 'permanent' &&
                option.id !== currentValue;
            if (!brokerExcluded) {
                map.set(option.id, option);
            }
        }
        for (const party of map.values()) {
            partyByIdRef.current.set(party.id, party);
        }

        return [...map.values()];
    }, [options, extraOptions, driverModule, currentValue]);

    const comboboxOptions = useMemo(
        () => mergedOptions.map(toComboboxOption),
        [mergedOptions],
    );

    const remoteEnabled = Boolean(searchUrl && role);
    const quickCreateRole =
        createRole ??
        (role === 'customer' ||
        role === 'transporter' ||
        role === 'truck_owner' ||
        role === 'driver' ||
        role === 'pump_vendor' ||
        role === 'general_vendor'
            ? role
            : role === 'consignor' || role === 'consignee'
              ? 'customer'
              : undefined);
    const canQuickCreate = Boolean(
        createStoreUrl && createStoreUrl !== '' && quickCreateRole,
    );
    const rolesKey = roles?.join('|') ?? '';
    const rolesRef = useRef(roles);
    rolesRef.current = roles;

    const buildSearchParams = useCallback(
        (query: string, selectedId: string) => {
            const params = new URLSearchParams();
            const canonicalRole = (value: string): string =>
                value === 'consignor' || value === 'consignee'
                    ? 'customer'
                    : value;
            if (role) {
                params.set('role', canonicalRole(role));
            }
            const currentRoles = rolesRef.current;
            if (currentRoles && currentRoles.length > 0) {
                for (const item of currentRoles) {
                    params.append('roles[]', canonicalRole(item));
                }
            }
            if (purpose && purpose.trim() !== '') {
                params.set('purpose', purpose.trim());
            }
            if (query.trim() !== '') {
                params.set('q', query.trim());
            }
            if (driverModule === 'broker') {
                params.set('driver_type', 'temporary');
            }
            params.set('limit', '50');
            if (selectedId !== '') {
                params.set('selected_id', selectedId);
            }
            return params;
        },
        [role, rolesKey, purpose, driverModule],
    );

    const mapResponse = useCallback((json: unknown): ComboboxOption[] => {
        const payload = json as { data?: PartyOption[] };
        const data = payload.data ?? [];
        for (const option of data) {
            partyByIdRef.current.set(option.id, option);
        }
        return data.map(toComboboxOption);
    }, []);

    const applyParty = useCallback(
        (party: PartyOption | null) => {
            const nextId = party?.id ?? '';
            onValueChange?.(nextId);
            onPartyChange?.(party);
        },
        [onPartyChange, onValueChange],
    );

    const addAction = canQuickCreate
        ? {
              label: createLabel,
              onClick: () => setQuickCreateOpen(true),
          }
        : createHref && createHref !== ''
          ? { label: createLabel, href: createHref }
          : undefined;

    const showEmptyState = !searchUrl && mergedOptions.length === 0;

    return (
        <>
            <SearchableCombobox
                id={id}
                name={name}
                label={label}
                options={comboboxOptions}
                value={value}
                defaultValue={defaultValue}
                onValueChange={(nextId, option) => {
                    if (nextId === '') {
                        applyParty(null);
                        return;
                    }
                    const party =
                        partyByIdRef.current.get(nextId) ??
                        mergedOptions.find((item) => item.id === nextId) ??
                        (option ? { id: option.id, name: option.label } : null);
                    if (
                        party &&
                        !mergedOptions.some((item) => item.id === party.id)
                    ) {
                        setExtraOptions((current) =>
                            current.some((item) => item.id === party.id)
                                ? current
                                : [...current, party],
                        );
                    }
                    applyParty(party);
                }}
                searchUrl={remoteEnabled && searchUrl ? searchUrl : undefined}
                buildSearchParams={
                    remoteEnabled ? buildSearchParams : undefined
                }
                mapResponse={remoteEnabled ? mapResponse : undefined}
                required={required}
                requiredMark={requiredMark}
                disabled={disabled}
                clearable={!required}
                emptyMessage={emptyMessage}
                error={error}
                className={className}
                addAction={addAction}
                showEmptyState={showEmptyState}
            />
            {canQuickCreate && quickCreateRole && createStoreUrl ? (
                <QuickCreatePartySheet
                    open={quickCreateOpen}
                    onOpenChange={setQuickCreateOpen}
                    storeUrl={createStoreUrl}
                    role={quickCreateRole}
                    driverModule={driverModule}
                    onCreated={(party) => {
                        invalidateSelectOptionCaches({
                            companyId:
                                page.props.workspace?.active_company_id ?? null,
                            branchId:
                                page.props.workspace?.active_branch_id ?? null,
                            endpoint: searchUrl ?? undefined,
                        });
                        setExtraOptions((current) => {
                            if (current.some((item) => item.id === party.id)) {
                                return current;
                            }
                            return [...current, party];
                        });
                        applyParty(party);
                    }}
                />
            ) : null}
        </>
    );
}
