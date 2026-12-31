import { QuickCreateStationSheet } from '@/components/masters/quick-create-station-sheet';
import {
    SearchableCombobox,
    type ComboboxOption,
} from '@/components/searchable-combobox';
import { invalidateSelectOptionCaches } from '@/lib/select-option-cache';
import { usePage } from '@inertiajs/react';
import { useCallback, useMemo, useRef, useState } from 'react';

export type StationSelectOption = {
    id: string;
    name?: string | null;
    city?: string | null;
    state?: string | null;
};

type Props = {
    id: string;
    name: string;
    label: string;
    options: StationSelectOption[];
    /** Server search endpoint. When omitted, the selector filters the supplied options locally. */
    searchUrl?: string | null;
    required?: boolean;
    /** Shows the required star without native validation (form checks it itself). */
    requiredMark?: boolean;
    defaultValue?: string;
    value?: string;
    onValueChange?: (value: string, option: StationSelectOption | null) => void;
    emptyMessage?: string;
    placeholder?: string;
    createHref?: string | null;
    createLabel?: string;
    createStoreUrl?: string | null;
    error?: string;
    className?: string;
    disabled?: boolean;
};

function stationLabel(option: StationSelectOption): string {
    const name = option.name?.trim() ?? '';

    return name !== '' ? name : 'Station';
}

function stationPlace(option: StationSelectOption): string | null {
    const place = [option.city, option.state]
        .map((part) => part?.trim() ?? '')
        .filter((part) => part !== '')
        .join(', ');

    return place !== '' ? place : null;
}

function toComboboxOption(option: StationSelectOption): ComboboxOption {
    const place = stationPlace(option);

    return {
        id: option.id,
        label: stationLabel(option),
        description: place,
        keywords: place ? [place] : undefined,
    };
}

/**
 * Searchable station selector with optional quick create.
 * Uses the supplied option list, and a search endpoint when one is provided.
 */
export function SearchableStationSelect({
    id,
    name,
    label,
    options,
    searchUrl,
    required = false,
    requiredMark = false,
    defaultValue = '',
    value,
    onValueChange,
    emptyMessage = 'No stations available.',
    placeholder,
    createHref,
    createLabel = 'Add',
    createStoreUrl,
    error,
    className,
    disabled = false,
}: Props) {
    const page = usePage();
    const stationByIdRef = useRef<Map<string, StationSelectOption>>(new Map());
    const [extraOptions, setExtraOptions] = useState<StationSelectOption[]>([]);
    const [quickCreateOpen, setQuickCreateOpen] = useState(false);

    const mergedOptions = useMemo(() => {
        const map = new Map<string, StationSelectOption>();
        for (const option of [...options, ...extraOptions]) {
            map.set(option.id, option);
        }
        stationByIdRef.current = map;

        return [...map.values()];
    }, [options, extraOptions]);

    const comboboxOptions = useMemo(
        () => mergedOptions.map(toComboboxOption),
        [mergedOptions],
    );

    const remoteEnabled = Boolean(searchUrl);
    const canQuickCreate = Boolean(createStoreUrl && createStoreUrl !== '');

    const buildSearchParams = useCallback(
        (query: string, selectedId: string) => {
            const params = new URLSearchParams();
            if (query.trim() !== '') {
                params.set('q', query.trim());
            }
            params.set('limit', '50');
            if (selectedId !== '') {
                params.set('selected_id', selectedId);
            }

            return params;
        },
        [],
    );

    const mapResponse = useCallback((json: unknown): ComboboxOption[] => {
        const payload = json as { data?: StationSelectOption[] };
        const data = payload.data ?? [];
        for (const option of data) {
            stationByIdRef.current.set(option.id, option);
        }

        return data.map(toComboboxOption);
    }, []);

    const applyStation = useCallback(
        (station: StationSelectOption | null) => {
            onValueChange?.(station?.id ?? '', station);
        },
        [onValueChange],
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
                onValueChange={(nextId) => {
                    if (nextId === '') {
                        applyStation(null);

                        return;
                    }
                    const station =
                        stationByIdRef.current.get(nextId) ??
                        mergedOptions.find((item) => item.id === nextId) ??
                        null;
                    applyStation(station);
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
                placeholder={placeholder}
                error={error}
                className={className}
                addAction={addAction}
                showEmptyState={showEmptyState}
            />
            {canQuickCreate && createStoreUrl ? (
                <QuickCreateStationSheet
                    open={quickCreateOpen}
                    onOpenChange={setQuickCreateOpen}
                    storeUrl={createStoreUrl}
                    onCreated={(station) => {
                        if (searchUrl) {
                            invalidateSelectOptionCaches({
                                companyId:
                                    page.props.workspace?.active_company_id ??
                                    null,
                                branchId:
                                    page.props.workspace?.active_branch_id ??
                                    null,
                                endpoint: searchUrl,
                            });
                        }
                        const created: StationSelectOption = {
                            id: station.id,
                            name: station.name,
                        };
                        setExtraOptions((current) => {
                            if (
                                current.some((item) => item.id === created.id)
                            ) {
                                return current;
                            }

                            return [...current, created];
                        });
                        stationByIdRef.current.set(created.id, created);
                        applyStation(created);
                    }}
                />
            ) : null}
        </>
    );
}
