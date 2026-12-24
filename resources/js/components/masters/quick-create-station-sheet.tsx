import { CreateFormDraftClearButton } from '@/components/create-form-draft-actions';
import { StateCityFields } from '@/components/geography/state-city-fields';
import { StationConfirmationDialog } from '@/components/masters/station-confirmation-dialog';
import {
    QUICK_ADD_SELECT_CLASS,
    QuickAddField,
    QuickAddGrid,
    QuickAddSheet,
} from '@/components/quick-add-sheet';
import { Input } from '@/components/ui/input';
import {
    useCreateFormDraftAutosave,
    useRestoredCreateFormDraft,
} from '@/hooks/use-create-form-draft';
import { useQuickAddRequest } from '@/hooks/use-quick-add-request';
import {
    CREATE_FORM_KEYS,
    mergeCreateFormDraft,
} from '@/lib/create-form-draft';
import { readCanQuickCreateGeography } from '@/lib/geography-permissions';
import { usePage } from '@inertiajs/react';
import { useMemo, useState } from 'react';

export type QuickCreatedStation = {
    id: string;
    name: string;
};

type TransporterOption = {
    id: string;
    name: string;
};

type Draft = {
    name: string;
    state_id: string;
    city_id: string;
    state: string;
    city: string;
    default_transporter_party_id: string;
    is_active: boolean;
};

const EMPTY: Draft = {
    name: '',
    state_id: '',
    city_id: '',
    state: '',
    city: '',
    default_transporter_party_id: '',
    is_active: true,
};

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    storeUrl: string;
    onCreated: (station: QuickCreatedStation) => void;
    /** Show active toggle (station register). Operational quick-add keeps default active. */
    showActiveToggle?: boolean;
    /** Optional transporter selector (station register). */
    transporterOptions?: TransporterOption[];
    /** Persist Local Storage draft for the Station Register create sheet. */
    persistCreateDraft?: boolean;
};

function parseCreatedStation(json: unknown): QuickCreatedStation | null {
    if (!json || typeof json !== 'object') {
        return null;
    }

    const payload = json as { data?: QuickCreatedStation };
    if (!payload.data?.id || !payload.data.name) {
        return null;
    }

    return {
        id: payload.data.id,
        name: payload.data.name,
    };
}

export function QuickCreateStationSheet({
    open,
    onOpenChange,
    storeUrl,
    onCreated,
    showActiveToggle = false,
    transporterOptions = [],
    persistCreateDraft = false,
}: Props) {
    const canQuickCreateGeography = readCanQuickCreateGeography(
        usePage().props,
    );
    const restored = useRestoredCreateFormDraft<Draft>(
        persistCreateDraft,
        CREATE_FORM_KEYS.stations,
    );
    const [draft, setDraft] = useState<Draft>(
        mergeCreateFormDraft(EMPTY, {
            name: restored?.name ?? '',
            state_id: restored?.state_id ?? '',
            city_id: restored?.city_id ?? '',
            default_transporter_party_id:
                restored?.default_transporter_party_id ?? '',
            is_active: restored?.is_active,
        }),
    );
    const createDraft = useCreateFormDraftAutosave({
        enabled: persistCreateDraft,
        formKey: CREATE_FORM_KEYS.stations,
        watch: draft,
        getDefaults: () => EMPTY,
        getSnapshot: () => ({
            name: draft.name,
            state_id: draft.state_id,
            city_id: draft.city_id,
            default_transporter_party_id: draft.default_transporter_party_id,
            is_active: draft.is_active,
        }),
    });
    const [formError, setFormError] = useState<string | null>(null);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const request = useQuickAddRequest('station');
    const errors = request.fieldErrors;

    const selectedTransporterName = useMemo(
        () =>
            transporterOptions.find(
                (option) => option.id === draft.default_transporter_party_id,
            )?.name ?? null,
        [transporterOptions, draft.default_transporter_party_id],
    );

    const reset = () => {
        setDraft(EMPTY);
        setFormError(null);
        setConfirmOpen(false);
        request.reset();
    };

    const handleOpenChange = (next: boolean) => {
        if (!next) {
            if (persistCreateDraft) {
                setFormError(null);
                setConfirmOpen(false);
                request.reset();
            } else {
                reset();
            }
        }
        onOpenChange(next);
    };

    const openConfirm = () => {
        setFormError(null);
        request.reset();
        if (draft.name.trim() === '') {
            setFormError('Station name is required.');
            return;
        }
        setConfirmOpen(true);
    };

    const submit = async () => {
        const payload: Record<string, string | boolean> = {
            name: draft.name.trim(),
            is_active: showActiveToggle ? draft.is_active : true,
        };
        if (draft.state_id !== '') {
            payload.state_id = draft.state_id;
        }
        if (draft.city_id !== '') {
            payload.city_id = draft.city_id;
        }
        if (draft.default_transporter_party_id !== '') {
            payload.default_transporter_party_id =
                draft.default_transporter_party_id;
        }

        const created = await request.create(
            storeUrl,
            payload,
            parseCreatedStation,
        );
        if (created) {
            if (persistCreateDraft) {
                createDraft.markSubmittedSuccessfully();
                reset();
            }
            onCreated(created);
            handleOpenChange(false);
        }
    };

    return (
        <>
            <QuickAddSheet
                open={open}
                onOpenChange={handleOpenChange}
                title="Add Station"
                description="Create a station with its State and City."
                size="compact"
                onSubmit={openConfirm}
                submitLabel="Create Station"
                processing={request.processing}
                formError={formError ?? request.failure?.message}
            >
                <QuickAddGrid cols={1}>
                    <QuickAddField
                        label="Station Name"
                        htmlFor="station-name"
                        required
                        error={errors.name}
                    >
                        <Input
                            id="station-name"
                            value={draft.name}
                            onChange={(event) =>
                                setDraft((current) => ({
                                    ...current,
                                    name: event.target.value,
                                }))
                            }
                            autoFocus
                        />
                    </QuickAddField>

                    <StateCityFields
                        required
                        canQuickCreate={canQuickCreateGeography}
                        stateId={draft.state_id}
                        cityId={draft.city_id}
                        stateName={draft.state}
                        cityName={draft.city}
                        stateError={errors.state_id}
                        cityError={errors.city_id}
                        onChange={(next) =>
                            setDraft((current) => ({
                                ...current,
                                state_id: next.state_id,
                                city_id: next.city_id,
                                state: next.state,
                                city: next.city,
                            }))
                        }
                    />

                    {transporterOptions.length > 0 ? (
                        <QuickAddField
                            label="Default transporter"
                            htmlFor="station-default-transporter"
                            error={errors.default_transporter_party_id}
                        >
                            <select
                                id="station-default-transporter"
                                value={draft.default_transporter_party_id}
                                onChange={(event) =>
                                    setDraft((current) => ({
                                        ...current,
                                        default_transporter_party_id:
                                            event.target.value,
                                    }))
                                }
                                className={QUICK_ADD_SELECT_CLASS}
                            >
                                <option value="">None</option>
                                {transporterOptions.map((option) => (
                                    <option key={option.id} value={option.id}>
                                        {option.name}
                                    </option>
                                ))}
                            </select>
                        </QuickAddField>
                    ) : null}

                    {showActiveToggle ? (
                        <label className="flex items-center gap-2 text-sm">
                            <input
                                type="checkbox"
                                checked={draft.is_active}
                                onChange={(event) =>
                                    setDraft((current) => ({
                                        ...current,
                                        is_active: event.target.checked,
                                    }))
                                }
                            />
                            Active
                        </label>
                    ) : null}
                    {persistCreateDraft ? (
                        <CreateFormDraftClearButton
                            enabled
                            disabled={request.processing}
                            onClear={() => {
                                createDraft.clearDraftAndResume();
                                reset();
                            }}
                        />
                    ) : null}
                </QuickAddGrid>
            </QuickAddSheet>

            <StationConfirmationDialog
                open={confirmOpen}
                onOpenChange={setConfirmOpen}
                station={{
                    name: draft.name.trim(),
                    state: draft.state,
                    city: draft.city,
                    defaultTransporter:
                        transporterOptions.length > 0
                            ? (selectedTransporterName ?? 'None')
                            : undefined,
                    isActive: showActiveToggle ? draft.is_active : undefined,
                }}
                description="Create this station and select it on the form."
                processing={request.processing}
                errors={request.failure?.messages ?? []}
                onConfirm={() => {
                    void submit();
                }}
            />
        </>
    );
}
