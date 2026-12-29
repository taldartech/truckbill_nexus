import { Form, Head, Link } from '@inertiajs/react';
import { Fragment, useMemo, useState } from 'react';
import { CreateFormDraftClearButton } from '@/components/create-form-draft-actions';
import { diffScalarFields } from '@/components/form-confirmation/diff';
import type { ChangeReview } from '@/components/form-confirmation/types';
import { useFormConfirmation } from '@/components/form-confirmation/use-form-confirmation';
import InputError from '@/components/input-error';
import { QuickCreateCatalogueSheet } from '@/components/masters/quick-create-catalogue-sheet';
import { QuickCreateTyreLayoutSheet } from '@/components/masters/quick-create-tyre-layout-sheet';
import {
    VehicleConfirmationDialog,
    type VehicleReview,
} from '@/components/masters/vehicle-confirmation-dialog';
import {
    SearchablePartySelect,
    type PartyOption,
} from '@/components/searchable-party-select';
import {
    availableVahanDocumentTypes,
    fetchTruckCreateSuggestion,
    fetchVahanChassisSuggestion,
    truckCreateLookupSource,
    truckReviewFields,
    useVahanRequestGuard,
    vahanDocumentPreviewLines,
    VahanChassisFetchButton,
    VahanTruckFetchButton,
    type VahanDocumentSuggestion,
} from '@/components/ulip/vahan-lookup';
import {
    LrfPage,
    LrfSection,
} from '@/pages/branch/lorry-receipts/lr-form-sections';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatDisplayDate } from '@/lib/dates';
import {
    CREATE_FORM_KEYS,
    namedFormChecked,
    snapshotNamedForm,
    type NamedFormFields,
} from '@/lib/create-form-draft';
import {
    useCreateFormDraftAutosave,
    useRestoredCreateFormDraft,
} from '@/hooks/use-create-form-draft';
import {
    isValidVehicleRegistration,
    normalizeVehicleRegistration,
    vehicleRegistrationInvalidMessage,
} from '@/lib/vehicle-registration';

const VEHICLE_FORM_ID = 'vehicle-master-form';

type VehicleFormDraft = Record<string, string | boolean>;

/** Technical specifications captured only for Own (OwnFleet) vehicles. */
const OWN_FLEET_FIELDS = [
    ['vehicle_type', 'Vehicle type'],
    ['make', 'Make'],
    ['model', 'Model'],
    ['manufacture_year', 'Manufacture year'],
    ['chassis_number', 'Chassis number'],
    ['engine_number', 'Engine number'],
    ['capacity_mt', 'Capacity (MT)'],
    ['default_mileage_km_per_liter', 'Default Mileage (KM/LTR)'],
    ['fuel_tank_capacity_ltr', 'Fuel Tank Capacity (LTR)'],
] as const;

type OwnFleetFieldName = (typeof OWN_FLEET_FIELDS)[number][0];

type VehicleCreateDraft = {
    fields: NamedFormFields;
    ownership: string;
    truckTypeId: string;
    tyreLayoutId: string;
    ownerPartyId: string;
    registrationNumber: string;
    registrationDate: string;
    ownFleetValues: Record<OwnFleetFieldName, string>;
    primaryDriverPartyId: string;
};

type Vehicle = {
    id: string;
    registration_number: string;
    registration_date: string | null;
    vehicle_type: string | null;
    make: string | null;
    model: string | null;
    manufacture_year: number | null;
    chassis_number: string | null;
    engine_number: string | null;
    capacity_mt: string | number | null;
    default_mileage_km_per_liter?: string | number | null;
    fuel_tank_capacity_ltr?: string | number | null;
    is_active: boolean;
    ownership: string | null;
    truck_type_id: string | null;
    tyre_layout_id: string | null;
    owner_party_id: string | null;
    primary_driver_party_id: string | null;
};

type Option = { id: string; name: string };

type OwnershipOption = { value: string; label: string };

type Props = {
    company: { id: string; name: string; status: string };
    branch: { id: string; name: string; status: string };
    mode: 'create' | 'edit';
    vehicle: Vehicle | null;
    driversEnabled?: boolean;
    canFetchVehicleDocuments?: boolean;
    canFetchTgvahanDocuments?: boolean;
    canFetchVahanChassisDocuments?: boolean;
    formOptions: {
        ownershipOptions: OwnershipOption[];
        truckTypesAvailable: boolean;
        truckTypes: Option[];
        tyreLayouts: Option[];
        truckOwners: PartyOption[];
        drivers: PartyOption[];
    };
    links: {
        hub: string;
        dashboard: string;
        index: string;
        store?: string;
        update?: string;
        show?: string;
        truckTypesStoreUrl?: string | null;
        tyreLayoutsStoreUrl?: string | null;
        partiesOptionsUrl?: string;
        partiesStoreUrl?: string | null;
    };
};

export default function VehicleForm({
    mode,
    vehicle,
    driversEnabled = true,
    canFetchVehicleDocuments = false,
    canFetchTgvahanDocuments = false,
    canFetchVahanChassisDocuments = false,
    formOptions,
    links,
}: Props) {
    const action = mode === 'create' ? links.store! : links.update!;
    const restored = useRestoredCreateFormDraft<VehicleCreateDraft>(
        mode === 'create',
        CREATE_FORM_KEYS.vehicles,
    );
    const singleOwnership =
        formOptions.ownershipOptions.length === 1
            ? formOptions.ownershipOptions[0]
            : null;
    const [ownership, setOwnership] = useState(
        restored?.ownership ??
            singleOwnership?.value ??
            vehicle?.ownership ??
            formOptions.ownershipOptions[0]?.value ??
            'own',
    );
    const [truckTypes, setTruckTypes] = useState(formOptions.truckTypes);
    const [tyreLayouts, setTyreLayouts] = useState(formOptions.tyreLayouts);
    const [truckTypeId, setTruckTypeId] = useState(
        restored?.truckTypeId ?? vehicle?.truck_type_id ?? '',
    );
    const [tyreLayoutId, setTyreLayoutId] = useState(
        restored?.tyreLayoutId ?? vehicle?.tyre_layout_id ?? '',
    );
    const [ownerPartyId, setOwnerPartyId] = useState(
        restored?.ownerPartyId ?? vehicle?.owner_party_id ?? '',
    );
    const [registrationNumber, setRegistrationNumber] = useState(
        restored?.registrationNumber ?? vehicle?.registration_number ?? '',
    );
    const [registrationDate, setRegistrationDate] = useState(
        restored?.registrationDate ?? vehicle?.registration_date ?? '',
    );
    const [ownFleetValues, setOwnFleetValues] = useState<
        Record<OwnFleetFieldName, string>
    >(() => {
        const initial = {
            vehicle_type: vehicle?.vehicle_type ?? '',
            make: vehicle?.make ?? '',
            model: vehicle?.model ?? '',
            manufacture_year: vehicle?.manufacture_year?.toString() ?? '',
            chassis_number: vehicle?.chassis_number ?? '',
            engine_number: vehicle?.engine_number ?? '',
            capacity_mt: vehicle?.capacity_mt?.toString() ?? '',
            default_mileage_km_per_liter:
                vehicle?.default_mileage_km_per_liter?.toString() ?? '',
            fuel_tank_capacity_ltr:
                vehicle?.fuel_tank_capacity_ltr?.toString() ?? '',
        };

        return restored?.ownFleetValues
            ? { ...initial, ...restored.ownFleetValues }
            : initial;
    });
    const [registrationClientError, setRegistrationClientError] = useState<
        string | null
    >(null);
    const [vahanLoading, setVahanLoading] = useState(false);
    const [vahanChassisLoading, setVahanChassisLoading] = useState(false);
    const [lastTruckLookupNumber, setLastTruckLookupNumber] = useState<
        string | null
    >(null);
    const [vahanMessage, setVahanMessage] = useState<string | null>(null);
    const [vahanDocuments, setVahanDocuments] = useState<Record<
        string,
        VahanDocumentSuggestion
    > | null>(null);
    const [selectedVahanDocuments, setSelectedVahanDocuments] = useState<
        Record<string, boolean>
    >({});
    const vahanRequestId = useVahanRequestGuard();
    const [vahanLookupSource, setVahanLookupSource] = useState<
        'vahan' | 'tgvahan' | 'vahan05'
    >('vahan');
    const [primaryDriverPartyId, setPrimaryDriverPartyId] = useState(
        restored?.primaryDriverPartyId ??
            vehicle?.primary_driver_party_id ??
            '',
    );
    const [quickCreate, setQuickCreate] = useState<'truck' | 'tyre' | null>(
        null,
    );
    const [selectedParties, setSelectedParties] = useState<PartyOption[]>([]);
    const [draft, setDraft] = useState<VehicleFormDraft>({});
    const confirmation = useFormConfirmation(VEHICLE_FORM_ID, (data) => {
        const next: VehicleFormDraft = {
            is_active: data.get('is_active') === '1',
        };
        data.forEach((value, key) => {
            if (key !== 'is_active' && typeof value === 'string') {
                next[key] = value.trim();
            }
        });
        setDraft(next);
    });
    const createDraft = useCreateFormDraftAutosave({
        enabled: mode === 'create',
        formKey: CREATE_FORM_KEYS.vehicles,
        formId: VEHICLE_FORM_ID,
        watch: {
            ownership,
            truckTypeId,
            tyreLayoutId,
            ownerPartyId,
            registrationNumber,
            registrationDate,
            ownFleetValues,
            primaryDriverPartyId,
        },
        getSnapshot: () =>
            ({
                fields: snapshotNamedForm(VEHICLE_FORM_ID),
                ownership,
                truckTypeId,
                tyreLayoutId,
                ownerPartyId,
                registrationNumber,
                registrationDate,
                ownFleetValues,
                primaryDriverPartyId,
            }) satisfies VehicleCreateDraft,
    });
    const isOwn = ownership === 'own';
    const isMarket = ownership === 'market';
    const availableDocumentTypes = useMemo(
        () => availableVahanDocumentTypes(vahanDocuments),
        [vahanDocuments],
    );
    const canShowFetchedDocuments =
        vahanLookupSource === 'tgvahan'
            ? canFetchTgvahanDocuments
            : vahanLookupSource === 'vahan05'
              ? canFetchVahanChassisDocuments
              : canFetchVehicleDocuments;
    const documentTypeFieldName =
        vahanLookupSource === 'tgvahan'
            ? 'tgvahan_document_types[]'
            : 'vahan_document_types[]';

    const clearVahanLookup = () => {
        setVahanDocuments(null);
        setSelectedVahanDocuments({});
        setVahanMessage(null);
        setVahanLookupSource('vahan');
    };

    const clearFetchedTruckFields = () => {
        setRegistrationDate('');
        setOwnFleetValues((current) => ({
            ...current,
            vehicle_type: '',
            make: '',
            model: '',
            manufacture_year: '',
            chassis_number: '',
            engine_number: '',
        }));
        setLastTruckLookupNumber(null);
    };

    const resetFetchedTruckFieldsIfNumberChanged = (nextNumber: string) => {
        if (
            lastTruckLookupNumber !== null &&
            normalizeVehicleRegistration(nextNumber) !== lastTruckLookupNumber
        ) {
            clearFetchedTruckFields();
        }
    };

    const rememberParty = (party: PartyOption | null) => {
        if (party) {
            setSelectedParties((current) => [...current, party]);
        }
    };
    const partyById = (id: string): PartyOption | undefined =>
        [
            ...selectedParties,
            ...formOptions.truckOwners,
            ...formOptions.drivers,
        ].find((party) => party.id === id);
    const optionName = (options: Option[], id: unknown): string =>
        options.find((option) => option.id === id)?.name ?? '';
    const ownershipLabel = (value: unknown): string =>
        formOptions.ownershipOptions.find((option) => option.value === value)
            ?.label ?? '';

    const applyVahanFields = (fields: ReturnType<typeof truckReviewFields>) => {
        fields.forEach((field) => {
            if (field.key === 'registration_number') {
                setRegistrationNumber(field.next);
                return;
            }
            if (field.key === 'registration_date') {
                setRegistrationDate(field.next);
                return;
            }
            if (
                field.key === 'vehicle_type' ||
                field.key === 'make' ||
                field.key === 'model' ||
                field.key === 'manufacture_year' ||
                field.key === 'chassis_number' ||
                field.key === 'engine_number'
            ) {
                setOwnFleetValues((current) => ({
                    ...current,
                    [field.key]: field.next,
                }));
            }
        });
        setVahanMessage(null);
    };

    const fetchVahanDetails = async () => {
        if (mode !== 'create' || vahanLoading || vahanChassisLoading) {
            return;
        }

        const id = ++vahanRequestId.current;
        setVahanLoading(true);
        setVahanMessage(null);
        setVahanDocuments(null);
        setSelectedVahanDocuments({});
        setVahanLookupSource('vahan');

        try {
            const lookupSource = truckCreateLookupSource(registrationNumber);
            const result = await fetchTruckCreateSuggestion({
                vehicleNumber: registrationNumber,
            });
            if (id !== vahanRequestId.current) {
                return;
            }
            if (result.status !== 'success' || !result.suggestion) {
                setVahanMessage(
                    result.message || 'VAHAN lookup could not be completed.',
                );
                return;
            }

            const fields = truckReviewFields(result.suggestion, {
                registrationDate,
                vehicleType: ownFleetValues.vehicle_type,
                make: ownFleetValues.make,
                model: ownFleetValues.model,
                manufactureYear: ownFleetValues.manufacture_year,
                chassisNumber: ownFleetValues.chassis_number,
                engineNumber: ownFleetValues.engine_number,
                includeOwnFleet: isOwn,
            });
            const documentTypes = availableVahanDocumentTypes(
                result.suggestion.documents,
            );
            if (fields.length === 0 && documentTypes.length === 0) {
                setVahanMessage(
                    'VAHAN returned no details that match this Truck Create form.',
                );
                return;
            }

            setVahanLookupSource(lookupSource);
            setVahanDocuments(result.suggestion.documents);
            setLastTruckLookupNumber(
                normalizeVehicleRegistration(registrationNumber),
            );

            if (fields.length === 0) {
                return;
            }

            applyVahanFields(fields);
        } catch {
            if (id === vahanRequestId.current) {
                setVahanMessage('VAHAN lookup could not be completed.');
            }
        } finally {
            if (id === vahanRequestId.current) {
                setVahanLoading(false);
            }
        }
    };

    const fetchVahanChassisDetails = async () => {
        if (mode !== 'create' || vahanLoading || vahanChassisLoading) {
            return;
        }

        const id = ++vahanRequestId.current;
        setVahanChassisLoading(true);
        setVahanMessage(null);
        setVahanDocuments(null);
        setSelectedVahanDocuments({});
        setVahanLookupSource('vahan05');

        try {
            const result = await fetchVahanChassisSuggestion({
                chassisNumber: ownFleetValues.chassis_number,
                engineNumber: ownFleetValues.engine_number,
            });
            if (id !== vahanRequestId.current) {
                return;
            }
            if (result.status !== 'success' || !result.suggestion) {
                setVahanMessage(
                    result.message || 'VAHAN lookup could not be completed.',
                );
                return;
            }

            const returnedNumber = normalizeVehicleRegistration(
                result.suggestion.vehicle_number,
            );
            const currentNumber =
                normalizeVehicleRegistration(registrationNumber);
            if (
                currentNumber !== '' &&
                returnedNumber !== '' &&
                currentNumber !== returnedNumber
            ) {
                setVahanMessage(
                    'VAHAN returned a different truck number for this chassis and engine.',
                );
                return;
            }

            const fields = truckReviewFields(result.suggestion, {
                registrationDate,
                vehicleType: ownFleetValues.vehicle_type,
                make: ownFleetValues.make,
                model: ownFleetValues.model,
                manufactureYear: ownFleetValues.manufacture_year,
                chassisNumber: ownFleetValues.chassis_number,
                engineNumber: ownFleetValues.engine_number,
                includeOwnFleet: isOwn,
            });
            if (
                registrationNumber.trim() === '' &&
                result.suggestion.truck.registration_number
            ) {
                fields.unshift({
                    key: 'registration_number',
                    label: 'Truck Number',
                    next: result.suggestion.truck.registration_number,
                    current: '',
                });
            }
            const documentTypes = availableVahanDocumentTypes(
                result.suggestion.documents,
            );
            if (fields.length === 0 && documentTypes.length === 0) {
                setVahanMessage(
                    'VAHAN returned no details that match this Truck Create form.',
                );
                return;
            }

            setVahanLookupSource('vahan05');
            setVahanDocuments(result.suggestion.documents);
            setLastTruckLookupNumber(
                returnedNumber !== '' ? returnedNumber : currentNumber,
            );

            if (fields.length === 0) {
                return;
            }

            applyVahanFields(fields);
        } catch {
            if (id === vahanRequestId.current) {
                setVahanMessage('VAHAN lookup could not be completed.');
            }
        } finally {
            if (id === vahanRequestId.current) {
                setVahanChassisLoading(false);
            }
        }
    };

    const draftText = (key: string): string => {
        const value = draft[key];
        return typeof value === 'string' ? value : '';
    };
    const driver = partyById(primaryDriverPartyId);
    const review: VehicleReview = {
        truckNumber: draftText('registration_number'),
        ownership: isOwn ? 'own' : 'market',
        truckType: optionName(truckTypes, truckTypeId) || null,
        truckOwner: isMarket ? (partyById(ownerPartyId)?.name ?? null) : null,
        driver: driver?.name ?? null,
        driverLicenceExpiry: driver?.license_expiry ?? null,
        registrationDate: draftText('registration_date') || null,
        vehicleType: draftText('vehicle_type') || null,
        capacityMt: draftText('capacity_mt') || null,
        tyreLayout: optionName(tyreLayouts, tyreLayoutId) || null,
    };
    const partyName = (id: unknown): string =>
        typeof id === 'string' && id !== '' ? (partyById(id)?.name ?? '') : '';
    const changes: ChangeReview[] =
        mode === 'edit' && vehicle
            ? diffScalarFields<VehicleFormDraft>(
                  {
                      registration_number: vehicle.registration_number,
                      ownership: vehicle.ownership ?? '',
                      truck_type_id: vehicle.truck_type_id ?? '',
                      tyre_layout_id: vehicle.tyre_layout_id ?? '',
                      owner_party_id: vehicle.owner_party_id ?? '',
                      primary_driver_party_id:
                          vehicle.primary_driver_party_id ?? '',
                      registration_date: vehicle.registration_date ?? '',
                      ...Object.fromEntries(
                          OWN_FLEET_FIELDS.map(([name]) => [
                              name,
                              vehicle[name]?.toString() ?? '',
                          ]),
                      ),
                      is_active: vehicle.is_active,
                  },
                  {
                      ...draft,
                      ownership,
                      truck_type_id: truckTypeId,
                      tyre_layout_id: isOwn ? tyreLayoutId : '',
                      owner_party_id: isMarket ? ownerPartyId : '',
                      primary_driver_party_id: primaryDriverPartyId,
                  },
                  [
                      { key: 'registration_number', label: 'Truck Number' },
                      {
                          key: 'ownership',
                          label: 'Ownership',
                          format: ownershipLabel,
                      },
                      {
                          key: 'truck_type_id',
                          label: 'Truck Type',
                          format: (id) => optionName(truckTypes, id),
                      },
                      {
                          key: 'tyre_layout_id',
                          label: 'Tyre Layout',
                          format: (id) => optionName(tyreLayouts, id),
                      },
                      {
                          key: 'owner_party_id',
                          label: 'Truck Owner',
                          format: partyName,
                      },
                      {
                          key: 'primary_driver_party_id',
                          label: isMarket ? 'Driver' : 'Primary Driver',
                          format: partyName,
                      },
                      {
                          key: 'registration_date',
                          label: 'Registration Date',
                          format: (value) =>
                              typeof value === 'string' && value !== ''
                                  ? formatDisplayDate(value)
                                  : '',
                      },
                      ...(isOwn
                          ? OWN_FLEET_FIELDS.map(([key, label]) => ({
                                key,
                                label,
                            }))
                          : []),
                      {
                          key: 'is_active',
                          label: 'Status',
                          format: (value) => (value ? 'Active' : 'Inactive'),
                      },
                  ],
              )
            : [];

    return (
        <>
            <Head
                title={
                    mode === 'create'
                        ? 'Create vehicle'
                        : `Edit ${vehicle?.registration_number}`
                }
            />
            <LrfPage
                title={
                    mode === 'create'
                        ? 'Create vehicle'
                        : `Edit ${vehicle?.registration_number}`
                }
                subtitle="Market vehicles need only the Truck Number; Own vehicles also carry fleet specifications."
                backHref={links.index}
                backLabel="Vehicles"
            >
                <Form
                    {...confirmation.formProps}
                    action={action}
                    method={mode === 'create' ? 'post' : 'patch'}
                    className="space-y-3"
                    onSuccess={() => {
                        createDraft.markSubmittedSuccessfully();
                        confirmation.formProps.onSuccess();
                    }}
                >
                    {({ errors, processing }) => (
                        <>
                            <LrfSection
                                step={1}
                                title="Registration & ownership"
                                description="Fleet identity, ownership, and specifications."
                                tone="receipt"
                            >
                                <div className="grid gap-3 md:grid-cols-2">
                                    <div className="space-y-2">
                                        <Label
                                            htmlFor="registration_number"
                                            required
                                        >
                                            Truck Number
                                        </Label>
                                        <div className="flex flex-col gap-2 sm:flex-row">
                                            <Input
                                                id="registration_number"
                                                name="registration_number"
                                                value={registrationNumber}
                                                onChange={(event) => {
                                                    setRegistrationNumber(
                                                        event.target.value,
                                                    );
                                                    setRegistrationClientError(
                                                        null,
                                                    );
                                                    clearVahanLookup();
                                                    resetFetchedTruckFieldsIfNumberChanged(
                                                        event.target.value,
                                                    );
                                                }}
                                                onBlur={() => {
                                                    const normalized =
                                                        normalizeVehicleRegistration(
                                                            registrationNumber,
                                                        );
                                                    setRegistrationNumber(
                                                        normalized,
                                                    );
                                                    resetFetchedTruckFieldsIfNumberChanged(
                                                        normalized,
                                                    );
                                                    if (
                                                        normalized !== '' &&
                                                        !isValidVehicleRegistration(
                                                            normalized,
                                                        )
                                                    ) {
                                                        setRegistrationClientError(
                                                            vehicleRegistrationInvalidMessage,
                                                        );
                                                    }
                                                }}
                                                required
                                                aria-invalid={
                                                    registrationClientError
                                                        ? true
                                                        : undefined
                                                }
                                            />
                                            {mode === 'create' ? (
                                                <VahanTruckFetchButton
                                                    vehicleNumber={
                                                        registrationNumber
                                                    }
                                                    loading={
                                                        vahanLoading ||
                                                        vahanChassisLoading
                                                    }
                                                    onClick={() => {
                                                        void fetchVahanDetails();
                                                    }}
                                                />
                                            ) : null}
                                        </div>
                                        <InputError
                                            message={
                                                errors.registration_number ??
                                                registrationClientError
                                            }
                                        />
                                        {vahanMessage ? (
                                            <p className="text-xs text-destructive">
                                                {vahanMessage}
                                            </p>
                                        ) : null}
                                        {mode === 'create' &&
                                        isOwn &&
                                        canShowFetchedDocuments &&
                                        availableDocumentTypes.length > 0 ? (
                                            <div className="space-y-2 rounded-md border border-border p-3">
                                                <p className="text-sm font-medium">
                                                    Vehicle Documents from VAHAN
                                                </p>
                                                <p className="text-xs text-muted-foreground">
                                                    Select the documents to
                                                    create after this truck is
                                                    saved.
                                                </p>
                                                {vahanLookupSource ===
                                                'vahan05' ? (
                                                    <input
                                                        type="hidden"
                                                        name="vahan_lookup_source"
                                                        value="vahan05"
                                                    />
                                                ) : null}
                                                <ul className="space-y-2">
                                                    {availableDocumentTypes.map(
                                                        ({ code, label }) => {
                                                            const checked =
                                                                selectedVahanDocuments[
                                                                    code
                                                                ] ?? false;
                                                            const preview =
                                                                vahanDocuments?.[
                                                                    code
                                                                ]
                                                                    ? vahanDocumentPreviewLines(
                                                                          vahanDocuments[
                                                                              code
                                                                          ],
                                                                      )
                                                                    : [];

                                                            return (
                                                                <li
                                                                    key={code}
                                                                    className="space-y-1"
                                                                >
                                                                    <label className="flex items-start gap-2 text-sm">
                                                                        <input
                                                                            type="checkbox"
                                                                            className="mt-0.5"
                                                                            checked={
                                                                                checked
                                                                            }
                                                                            onChange={(
                                                                                event,
                                                                            ) =>
                                                                                setSelectedVahanDocuments(
                                                                                    (
                                                                                        current,
                                                                                    ) => ({
                                                                                        ...current,
                                                                                        [code]: event
                                                                                            .target
                                                                                            .checked,
                                                                                    }),
                                                                                )
                                                                            }
                                                                        />
                                                                        <span>
                                                                            {
                                                                                label
                                                                            }
                                                                        </span>
                                                                    </label>
                                                                    {checked ? (
                                                                        <>
                                                                            <input
                                                                                type="hidden"
                                                                                name={
                                                                                    documentTypeFieldName
                                                                                }
                                                                                value={
                                                                                    code
                                                                                }
                                                                            />
                                                                            {preview.length >
                                                                            0 ? (
                                                                                <ul className="ml-6 space-y-0.5 text-xs text-muted-foreground">
                                                                                    {preview.map(
                                                                                        (
                                                                                            line,
                                                                                        ) => (
                                                                                            <li
                                                                                                key={
                                                                                                    line
                                                                                                }
                                                                                            >
                                                                                                {
                                                                                                    line
                                                                                                }
                                                                                            </li>
                                                                                        ),
                                                                                    )}
                                                                                </ul>
                                                                            ) : null}
                                                                        </>
                                                                    ) : null}
                                                                </li>
                                                            );
                                                        },
                                                    )}
                                                </ul>
                                            </div>
                                        ) : null}
                                    </div>
                                    <div className="space-y-2">
                                        <Label htmlFor="ownership" required>
                                            Ownership
                                        </Label>
                                        {singleOwnership ? (
                                            <>
                                                <input
                                                    type="hidden"
                                                    name="ownership"
                                                    value={
                                                        singleOwnership.value
                                                    }
                                                />
                                                <div
                                                    id="ownership"
                                                    className="flex h-9 w-full items-center rounded-md border border-input bg-muted/40 px-3 text-sm font-medium text-foreground"
                                                >
                                                    {singleOwnership.label}
                                                </div>
                                            </>
                                        ) : (
                                            <select
                                                id="ownership"
                                                name="ownership"
                                                className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                                value={ownership}
                                                onChange={(e) => {
                                                    setOwnership(
                                                        e.target.value,
                                                    );
                                                    setOwnerPartyId('');
                                                    setTruckTypeId('');
                                                    setTyreLayoutId('');
                                                    setPrimaryDriverPartyId('');
                                                }}
                                                required
                                            >
                                                {formOptions.ownershipOptions.map(
                                                    (option) => (
                                                        <option
                                                            key={option.value}
                                                            value={option.value}
                                                        >
                                                            {option.label}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                        )}
                                        <InputError
                                            message={errors.ownership}
                                        />
                                    </div>
                                    {isMarket ? (
                                        <div className="space-y-2 md:col-span-2">
                                            <SearchablePartySelect
                                                id="owner_party_id"
                                                name="owner_party_id"
                                                label="Truck Owner"
                                                options={
                                                    formOptions.truckOwners
                                                }
                                                searchUrl={
                                                    links.partiesOptionsUrl
                                                }
                                                role="truck_owner"
                                                createStoreUrl={
                                                    links.partiesStoreUrl ??
                                                    undefined
                                                }
                                                createLabel="Add"
                                                createRole="truck_owner"
                                                value={ownerPartyId}
                                                onValueChange={setOwnerPartyId}
                                                onPartyChange={rememberParty}
                                                emptyMessage="Search Truck Owners…"
                                                error={errors.owner_party_id}
                                            />
                                        </div>
                                    ) : null}
                                    {isOwn ||
                                    formOptions.truckTypesAvailable ? (
                                        <div className="space-y-2">
                                            <div className="flex items-center justify-between gap-2">
                                                <Label
                                                    htmlFor="truck_type_id"
                                                    required={isOwn}
                                                >
                                                    Truck Type
                                                </Label>
                                                {links.truckTypesStoreUrl ? (
                                                    <button
                                                        type="button"
                                                        className="text-xs font-medium text-[#2D8CFF] hover:underline"
                                                        onClick={() =>
                                                            setQuickCreate(
                                                                'truck',
                                                            )
                                                        }
                                                    >
                                                        + Add
                                                    </button>
                                                ) : null}
                                            </div>
                                            <select
                                                id="truck_type_id"
                                                name="truck_type_id"
                                                className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                                value={truckTypeId}
                                                onChange={(event) =>
                                                    setTruckTypeId(
                                                        event.target.value,
                                                    )
                                                }
                                                required={isOwn}
                                            >
                                                <option value="">
                                                    Select…
                                                </option>
                                                {truckTypes.map((item) => (
                                                    <option
                                                        key={item.id}
                                                        value={item.id}
                                                    >
                                                        {item.name}
                                                    </option>
                                                ))}
                                            </select>
                                            <InputError
                                                message={errors.truck_type_id}
                                            />
                                        </div>
                                    ) : null}
                                    {isOwn ? (
                                        <div className="space-y-2">
                                            <div className="flex items-center justify-between gap-2">
                                                <Label
                                                    htmlFor="tyre_layout_id"
                                                    required
                                                >
                                                    Tyre Layout
                                                </Label>
                                                {links.tyreLayoutsStoreUrl ? (
                                                    <button
                                                        type="button"
                                                        className="text-xs font-medium text-[#2D8CFF] hover:underline"
                                                        onClick={() =>
                                                            setQuickCreate(
                                                                'tyre',
                                                            )
                                                        }
                                                    >
                                                        + Add
                                                    </button>
                                                ) : null}
                                            </div>
                                            <select
                                                id="tyre_layout_id"
                                                name="tyre_layout_id"
                                                className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                                value={tyreLayoutId}
                                                onChange={(event) =>
                                                    setTyreLayoutId(
                                                        event.target.value,
                                                    )
                                                }
                                                required
                                            >
                                                <option value="">
                                                    Select…
                                                </option>
                                                {tyreLayouts.map((item) => (
                                                    <option
                                                        key={item.id}
                                                        value={item.id}
                                                    >
                                                        {item.name}
                                                    </option>
                                                ))}
                                            </select>
                                            <InputError
                                                message={errors.tyre_layout_id}
                                            />
                                        </div>
                                    ) : null}
                                    {isMarket || driversEnabled ? (
                                        <div className="space-y-2 md:col-span-2">
                                            <SearchablePartySelect
                                                id="primary_driver_party_id"
                                                name="primary_driver_party_id"
                                                label={
                                                    isMarket
                                                        ? 'Driver'
                                                        : 'Primary Driver'
                                                }
                                                options={formOptions.drivers}
                                                searchUrl={
                                                    links.partiesOptionsUrl
                                                }
                                                role="driver"
                                                createStoreUrl={
                                                    links.partiesStoreUrl ??
                                                    undefined
                                                }
                                                createLabel="Add"
                                                createRole="driver"
                                                driverModule={
                                                    isMarket
                                                        ? 'broker'
                                                        : 'ownfleet'
                                                }
                                                value={primaryDriverPartyId}
                                                onValueChange={
                                                    setPrimaryDriverPartyId
                                                }
                                                onPartyChange={rememberParty}
                                                emptyMessage="Search eligible Driver parties…"
                                                error={
                                                    errors.primary_driver_party_id
                                                }
                                            />
                                        </div>
                                    ) : null}
                                    <div className="space-y-2">
                                        <Label htmlFor="registration_date">
                                            Registration Date
                                        </Label>
                                        <Input
                                            id="registration_date"
                                            name="registration_date"
                                            type="date"
                                            value={registrationDate}
                                            onChange={(event) =>
                                                setRegistrationDate(
                                                    event.target.value,
                                                )
                                            }
                                        />
                                        <InputError
                                            message={errors.registration_date}
                                        />
                                    </div>
                                    {isOwn
                                        ? OWN_FLEET_FIELDS.map(
                                              ([name, label]) => (
                                                  <Fragment key={name}>
                                                      <div className="space-y-2">
                                                          <Label htmlFor={name}>
                                                              {label}
                                                          </Label>
                                                          <Input
                                                              id={name}
                                                              name={name}
                                                              value={
                                                                  ownFleetValues[
                                                                      name
                                                                  ]
                                                              }
                                                              onChange={(
                                                                  event,
                                                              ) => {
                                                                  setOwnFleetValues(
                                                                      (
                                                                          current,
                                                                      ) => ({
                                                                          ...current,
                                                                          [name]: event
                                                                              .target
                                                                              .value,
                                                                      }),
                                                                  );
                                                                  if (
                                                                      name ===
                                                                          'chassis_number' ||
                                                                      name ===
                                                                          'engine_number'
                                                                  ) {
                                                                      clearVahanLookup();
                                                                  }
                                                              }}
                                                          />
                                                          <InputError
                                                              message={
                                                                  errors[name]
                                                              }
                                                          />
                                                      </div>
                                                      {mode === 'create' &&
                                                      name ===
                                                          'engine_number' ? (
                                                          <div className="flex flex-col gap-2 sm:flex-row sm:items-center md:col-span-2">
                                                              <VahanChassisFetchButton
                                                                  chassisNumber={
                                                                      ownFleetValues.chassis_number
                                                                  }
                                                                  engineNumber={
                                                                      ownFleetValues.engine_number
                                                                  }
                                                                  loading={
                                                                      vahanLoading ||
                                                                      vahanChassisLoading
                                                                  }
                                                                  onClick={() => {
                                                                      void fetchVahanChassisDetails();
                                                                  }}
                                                              />
                                                              <p className="text-xs text-muted-foreground">
                                                                  Fetch RC
                                                                  details from
                                                                  VAHAN using
                                                                  the chassis
                                                                  number and
                                                                  engine number.
                                                              </p>
                                                          </div>
                                                      ) : null}
                                                  </Fragment>
                                              ),
                                          )
                                        : null}
                                </div>
                            </LrfSection>
                            <LrfSection
                                step={2}
                                title="Status"
                                description={
                                    mode === 'edit'
                                        ? 'Active flag and audit remark for this change.'
                                        : 'Set whether this vehicle is active.'
                                }
                                tone="optional"
                            >
                                <div className="space-y-3">
                                    <label className="flex items-center gap-2 text-sm">
                                        <input
                                            type="checkbox"
                                            name="is_active"
                                            value="1"
                                            defaultChecked={namedFormChecked(
                                                restored?.fields,
                                                'is_active',
                                                vehicle?.is_active ?? true,
                                            )}
                                        />
                                        Active
                                    </label>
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
                                            onClear={
                                                createDraft.clearDraftAndReload
                                            }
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
                            <VehicleConfirmationDialog
                                open={confirmation.open}
                                onOpenChange={confirmation.setOpen}
                                vehicle={review}
                                edit={
                                    mode === 'edit'
                                        ? {
                                              changes,
                                              remark: draftText('remark'),
                                          }
                                        : undefined
                                }
                                description={
                                    mode === 'edit'
                                        ? 'Review the changed fields before updating this vehicle.'
                                        : 'Review the vehicle before saving. Back to Edit keeps every entered value.'
                                }
                                processing={processing}
                                errors={confirmation.errors}
                                onConfirm={confirmation.confirm}
                            />
                        </>
                    )}
                </Form>
            </LrfPage>

            {quickCreate === 'truck' && links.truckTypesStoreUrl ? (
                <QuickCreateCatalogueSheet
                    open
                    onOpenChange={(next) => {
                        if (!next) {
                            setQuickCreate(null);
                        }
                    }}
                    title="Truck Type"
                    storeUrl={links.truckTypesStoreUrl}
                    onCreated={(item) => {
                        setTruckTypes((current) =>
                            current.some((entry) => entry.id === item.id)
                                ? current
                                : [...current, item],
                        );
                        setTruckTypeId(item.id);
                        setQuickCreate(null);
                    }}
                />
            ) : null}

            {quickCreate === 'tyre' && links.tyreLayoutsStoreUrl ? (
                <QuickCreateTyreLayoutSheet
                    open
                    onOpenChange={(next) => {
                        if (!next) {
                            setQuickCreate(null);
                        }
                    }}
                    storeUrl={links.tyreLayoutsStoreUrl}
                    onCreated={(item) => {
                        setTyreLayouts((current) =>
                            current.some((entry) => entry.id === item.id)
                                ? current
                                : [...current, item],
                        );
                        setTyreLayoutId(item.id);
                        setQuickCreate(null);
                    }}
                />
            ) : null}
        </>
    );
}
