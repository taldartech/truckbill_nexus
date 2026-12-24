import { Form, Head, Link, usePage } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { CreateFormDraftClearButton } from '@/components/create-form-draft-actions';
import { diffScalarFields } from '@/components/form-confirmation/diff';
import type { ChangeReview } from '@/components/form-confirmation/types';
import { errorMessages } from '@/components/form-confirmation/use-confirmation-visit';
import { StateCityFields } from '@/components/geography/state-city-fields';
import InputError from '@/components/input-error';
import { StationConfirmationDialog } from '@/components/masters/station-confirmation-dialog';
import {
    LrfPage,
    LrfSection,
} from '@/pages/branch/lorry-receipts/lr-form-sections';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    CREATE_FORM_KEYS,
    namedFormChecked,
    namedFormText,
    snapshotNamedForm,
    type NamedFormFields,
} from '@/lib/create-form-draft';
import { readCanQuickCreateGeography } from '@/lib/geography-permissions';
import {
    useCreateFormDraftAutosave,
    useRestoredCreateFormDraft,
} from '@/hooks/use-create-form-draft';

type TransporterOption = {
    id: string;
    name: string;
};

type Station = {
    id: string;
    name: string;
    state: string | null;
    city: string | null;
    state_id?: string | null;
    city_id?: string | null;
    is_active: boolean;
    default_transporter_party_id?: string | null;
};
const STATION_FORM_ID = 'station-form';

function stationFormElement(): HTMLFormElement | null {
    const form = document.getElementById(STATION_FORM_ID);
    return form instanceof HTMLFormElement ? form : null;
}

type Props = {
    company: { id: string; name: string; status: string };
    branch: { id: string; name: string; status: string };
    mode: 'create' | 'edit';
    station: Station | null;
    transporterOptions?: TransporterOption[];
    links: {
        hub: string;
        index: string;
        store?: string;
        update?: string;
        show?: string;
    };
};

type StationCreateDraft = {
    fields: NamedFormFields;
    stateId: string;
    cityId: string;
    defaultTransporterPartyId: string;
};

export default function StationForm({
    mode,
    station,
    transporterOptions = [],
    links,
}: Props) {
    const canQuickCreateGeography = readCanQuickCreateGeography(
        usePage().props,
    );
    const action = mode === 'create' ? links.store! : links.update!;
    const restored = useRestoredCreateFormDraft<StationCreateDraft>(
        mode === 'create',
        CREATE_FORM_KEYS.stations,
    );
    const [stateId, setStateId] = useState(
        restored?.stateId ?? station?.state_id ?? '',
    );
    const [cityId, setCityId] = useState(
        restored?.cityId ?? station?.city_id ?? '',
    );
    const [state, setState] = useState(station?.state ?? '');
    const [city, setCity] = useState(station?.city ?? '');
    const [defaultTransporterPartyId, setDefaultTransporterPartyId] = useState(
        restored?.defaultTransporterPartyId ??
            station?.default_transporter_party_id ??
            '',
    );
    const submitAllowed = useRef(false);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);
    const [review, setReview] = useState<{
        name: string;
        isActive: boolean;
        remark: string;
    }>({ name: '', isActive: true, remark: '' });

    const transporterLabel = (partyId: string): string => {
        if (!partyId) {
            return 'None';
        }
        return (
            transporterOptions.find((option) => option.id === partyId)?.name ??
            'Unavailable transporter'
        );
    };

    const hasCurrentTransporter =
        !defaultTransporterPartyId ||
        transporterOptions.some(
            (option) => option.id === defaultTransporterPartyId,
        );

    const openConfirmation = (): boolean => {
        if (submitAllowed.current) {
            submitAllowed.current = false;
            return true;
        }
        const form = stationFormElement();
        if (!form) {
            return true;
        }
        const data = new FormData(form);
        const text = (field: string): string => {
            const value = data.get(field);
            return typeof value === 'string' ? value.trim() : '';
        };
        setConfirmErrors([]);
        setReview({
            name: text('name'),
            isActive: data.get('is_active') === '1',
            remark: text('remark'),
        });
        setConfirmOpen(true);
        return false;
    };

    const confirmSubmit = () => {
        submitAllowed.current = true;
        setConfirmErrors([]);
        stationFormElement()?.requestSubmit();
    };

    const draft = useCreateFormDraftAutosave({
        enabled: mode === 'create',
        formKey: CREATE_FORM_KEYS.stations,
        formId: STATION_FORM_ID,
        watch: { stateId, cityId, defaultTransporterPartyId },
        getSnapshot: () =>
            ({
                fields: snapshotNamedForm(STATION_FORM_ID),
                stateId,
                cityId,
                defaultTransporterPartyId,
            }) satisfies StationCreateDraft,
    });

    const activeLabel = (value: unknown): string =>
        value ? 'Active' : 'Inactive';
    const changes: ChangeReview[] =
        mode === 'edit' && station
            ? diffScalarFields(
                  {
                      name: station.name,
                      state: station.state ?? '',
                      city: station.city ?? '',
                      default_transporter_party_id:
                          station.default_transporter_party_id ?? '',
                      is_active: station.is_active,
                  },
                  {
                      name: review.name,
                      state,
                      city,
                      default_transporter_party_id: defaultTransporterPartyId,
                      is_active: review.isActive,
                  },
                  [
                      { key: 'name', label: 'Station Name' },
                      { key: 'state', label: 'State' },
                      { key: 'city', label: 'City' },
                      {
                          key: 'default_transporter_party_id',
                          label: 'Default Transporter',
                          format: (value) =>
                              transporterLabel(
                                  typeof value === 'string' ? value : '',
                              ),
                      },
                      {
                          key: 'is_active',
                          label: 'Status',
                          format: activeLabel,
                      },
                  ],
              )
            : [];

    return (
        <>
            <Head
                title={
                    mode === 'create'
                        ? 'Create station'
                        : `Edit ${station?.name}`
                }
            />
            <LrfPage
                title={
                    mode === 'create'
                        ? 'Create station'
                        : `Edit ${station?.name}`
                }
                subtitle="Owner-shared station directory."
                backHref={links.index}
                backLabel="Stations"
            >
                <Form
                    id={STATION_FORM_ID}
                    action={action}
                    method={mode === 'create' ? 'post' : 'patch'}
                    className="space-y-3"
                    onBefore={openConfirmation}
                    onSuccess={() => {
                        draft.markSubmittedSuccessfully();
                        setConfirmOpen(false);
                    }}
                    onError={(errors) =>
                        setConfirmErrors(errorMessages(errors))
                    }
                >
                    {({ errors, processing }) => (
                        <>
                            <LrfSection
                                step={1}
                                title="Station details"
                                description="Name and geography."
                                tone="receipt"
                            >
                                <div className="grid gap-3 md:grid-cols-2">
                                    <div className="space-y-2">
                                        <Label htmlFor="name" required>
                                            Name
                                        </Label>
                                        <Input
                                            id="name"
                                            name="name"
                                            required
                                            defaultValue={namedFormText(
                                                restored?.fields,
                                                'name',
                                                station?.name ?? '',
                                            )}
                                        />
                                        <InputError message={errors.name} />
                                    </div>
                                    <div className="space-y-2">
                                        <Label htmlFor="default_transporter_party_id">
                                            Default transporter
                                        </Label>
                                        <select
                                            id="default_transporter_party_id"
                                            name="default_transporter_party_id"
                                            value={defaultTransporterPartyId}
                                            onChange={(event) =>
                                                setDefaultTransporterPartyId(
                                                    event.target.value,
                                                )
                                            }
                                            className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                        >
                                            <option value="">None</option>
                                            {!hasCurrentTransporter &&
                                            defaultTransporterPartyId ? (
                                                <option
                                                    value={
                                                        defaultTransporterPartyId
                                                    }
                                                >
                                                    {defaultTransporterPartyId}
                                                </option>
                                            ) : null}
                                            {transporterOptions.map(
                                                (option) => (
                                                    <option
                                                        key={option.id}
                                                        value={option.id}
                                                    >
                                                        {option.name}
                                                    </option>
                                                ),
                                            )}
                                        </select>
                                        <InputError
                                            message={
                                                errors.default_transporter_party_id
                                            }
                                        />
                                    </div>
                                    <div className="md:col-span-2">
                                        <StateCityFields
                                            required
                                            canQuickCreate={
                                                canQuickCreateGeography
                                            }
                                            stateId={stateId}
                                            cityId={cityId}
                                            stateName={state}
                                            cityName={city}
                                            stateError={errors.state_id}
                                            cityError={errors.city_id}
                                            onChange={(next) => {
                                                setStateId(next.state_id);
                                                setCityId(next.city_id);
                                                setState(next.state);
                                                setCity(next.city);
                                            }}
                                        />
                                    </div>
                                    <label className="flex items-center gap-2 text-sm md:col-span-2">
                                        <input
                                            type="checkbox"
                                            name="is_active"
                                            value="1"
                                            defaultChecked={namedFormChecked(
                                                restored?.fields,
                                                'is_active',
                                                station?.is_active ?? true,
                                            )}
                                        />{' '}
                                        Active
                                    </label>
                                </div>
                            </LrfSection>
                            <LrfSection
                                step={2}
                                title={mode === 'edit' ? 'Remark' : 'Save'}
                                description={
                                    mode === 'edit'
                                        ? 'Audit remark required when editing this station.'
                                        : undefined
                                }
                                tone="optional"
                            >
                                <div className="space-y-3">
                                    {mode === 'edit' ? (
                                        <div className="space-y-2">
                                            <Label htmlFor="remark" required>
                                                Remark
                                            </Label>
                                            <Input
                                                id="remark"
                                                name="remark"
                                                required
                                            />
                                            <InputError
                                                message={errors.remark}
                                            />
                                        </div>
                                    ) : null}
                                    <div className="flex gap-3">
                                        <CreateFormDraftClearButton
                                            enabled={mode === 'create'}
                                            disabled={processing}
                                            onClear={draft.clearDraftAndReload}
                                        />
                                        <Button
                                            type="submit"
                                            variant="primary"
                                            disabled={processing}
                                        >
                                            {processing ? 'Saving…' : 'Save'}
                                        </Button>
                                        <Button asChild variant="outline">
                                            <Link
                                                href={links.show ?? links.index}
                                            >
                                                Cancel
                                            </Link>
                                        </Button>
                                    </div>
                                </div>
                            </LrfSection>
                            <StationConfirmationDialog
                                open={confirmOpen}
                                onOpenChange={setConfirmOpen}
                                station={{
                                    name:
                                        mode === 'edit' && station
                                            ? station.name
                                            : review.name,
                                    state,
                                    city,
                                    defaultTransporter: transporterLabel(
                                        defaultTransporterPartyId,
                                    ),
                                    isActive: review.isActive,
                                }}
                                edit={
                                    mode === 'edit'
                                        ? { changes, remark: review.remark }
                                        : undefined
                                }
                                description={
                                    mode === 'edit'
                                        ? 'Review the changed fields before updating this station.'
                                        : 'Review the station before saving. Back to Edit keeps every entered value.'
                                }
                                processing={processing}
                                errors={confirmErrors}
                                onConfirm={confirmSubmit}
                            />
                        </>
                    )}
                </Form>
            </LrfPage>
        </>
    );
}
