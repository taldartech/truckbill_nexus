import type { PartyOption } from '@/components/searchable-party-select';
import type { VehicleSelectOption } from '@/components/searchable-vehicle-select';

type OptionsResponse<T> = {
    data?: T[];
};

async function fetchSelectedOption<T extends { id: string }>(
    searchUrl: string,
    selectedId: string,
    extraParams?: URLSearchParams | Record<string, string>,
): Promise<T | null> {
    if (searchUrl.trim() === '' || selectedId.trim() === '') {
        return null;
    }

    const params =
        extraParams instanceof URLSearchParams
            ? extraParams
            : new URLSearchParams({
                  selected_id: selectedId,
                  limit: '1',
                  ...extraParams,
              });
    if (!params.has('selected_id')) {
        params.set('selected_id', selectedId);
    }
    if (!params.has('limit')) {
        params.set('limit', '1');
    }

    try {
        const response = await fetch(`${searchUrl}?${params.toString()}`, {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        });
        if (!response.ok) {
            return null;
        }

        const payload = (await response.json()) as OptionsResponse<T>;
        return payload.data?.find((option) => option.id === selectedId) ?? null;
    } catch {
        return null;
    }
}

export function findOptionById<T extends { id: string }>(
    options: T[] | undefined,
    id: string | null | undefined,
): T | null {
    if (!id) {
        return null;
    }

    return options?.find((option) => option.id === id) ?? null;
}

export async function fetchSelectedPartyOption(
    searchUrl: string | null | undefined,
    partyId: string,
    role?: string,
    roles?: string[],
): Promise<PartyOption | null> {
    if (!searchUrl) {
        return null;
    }

    const params = new URLSearchParams();
    if (role) {
        params.set('role', role);
    }
    for (const item of roles ?? []) {
        params.append('roles[]', item);
    }

    return fetchSelectedOption<PartyOption>(searchUrl, partyId, params);
}

export async function fetchSelectedVehicleOption(
    searchUrl: string | null | undefined,
    vehicleId: string,
): Promise<VehicleSelectOption | null> {
    if (!searchUrl) {
        return null;
    }

    return fetchSelectedOption<VehicleSelectOption>(searchUrl, vehicleId);
}

export async function fetchSelectedStateOption(
    stateId: string,
): Promise<{ id: string; name: string } | null> {
    return fetchSelectedOption<{ id: string; name: string }>(
        '/api/geography/states',
        stateId,
    );
}

export async function fetchSelectedCityOption(
    stateId: string,
    cityId: string,
): Promise<{ id: string; name: string; state_id: string } | null> {
    if (stateId.trim() === '') {
        return null;
    }

    return fetchSelectedOption<{ id: string; name: string; state_id: string }>(
        '/api/geography/cities',
        cityId,
        { state_id: stateId },
    );
}
