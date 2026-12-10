import {
    QuickCreateCatalogueSheet,
    type QuickCreatedCatalogueItem,
} from '@/components/masters/quick-create-catalogue-sheet';
import {
    QuickCreateTyreLayoutSheet,
    type QuickCreatedTyreLayout,
} from '@/components/masters/quick-create-tyre-layout-sheet';
import {
    VehicleConfirmationDialog,
    type VehicleReview,
} from '@/components/masters/vehicle-confirmation-dialog';
import {
    QUICK_ADD_SELECT_CLASS,
    QuickAddField,
    QuickAddGrid,
    QuickAddInlineAction,
    QuickAddSection,
    QuickAddSheet,
} from '@/components/quick-add-sheet';
import {
    SearchablePartySelect,
    type PartyOption,
} from '@/components/searchable-party-select';
import type { VehicleSelectOption } from '@/components/searchable-vehicle-select';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { RadioGroup } from '@/components/ui/radio-group';
import { usePage } from '@inertiajs/react';
import { useQuickAddRequest } from '@/hooks/use-quick-add-request';
import { normalizeVehicleRegistration } from '@/lib/vehicle-registration';
import type { WorkspaceShare } from '@/types/workspace';
import { useEffect, useMemo, useState } from 'react';

export type VehicleQuickCreateCatalogues = {
    /** Truck Types catalogue entitlement — Market vehicles show Truck Type only when available. */
    truckTypesAvailable?: boolean;
    truckTypes: Array<{ id: string; name: string }>;
    tyreLayouts: Array<{ id: string; name: string }>;
    drivers: Array<{ id: string; name: string }>;
    truckTypesStoreUrl?: string;
    tyreLayoutsStoreUrl?: string;
};

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    storeUrl: string;
    onCreated: (vehicle: VehicleSelectOption) => void;
    partiesOptionsUrl?: string;
    partiesStoreUrl?: string | null;
    catalogues?: VehicleQuickCreateCatalogues;
    defaultOwnership?: 'market' | 'own';
    allowOwn?: boolean;
    allowMarket?: boolean;
};

type Draft = {
    registration_number: string;
    registration_date: string;
    ownership: 'market' | 'own';
    vehicle_type: string;
    capacity_mt: string;
    owner_party_id: string;
    truck_type_id: string;
    tyre_layout_id: string;
    primary_driver_party_id: string;
};

const EMPTY: Draft = {
    registration_number: '',
    registration_date: '',
    ownership: 'market',
    vehicle_type: '',
    capacity_mt: '',
    owner_party_id: '',
    truck_type_id: '',
    tyre_layout_id: '',
    primary_driver_party_id: '',
};

const OWNERSHIP_OPTIONS = [
    { value: 'market', label: 'Market' },
    { value: 'own', label: 'Own' },
] as const;

function parseCreatedVehicle(json: unknown): VehicleSelectOption | null {
    const data = (json as { data?: VehicleSelectOption } | null)?.data;

    return data?.id ? data : null;
}

/**
 * Inline Vehicle master create for operational selectors (Market + Own).
 */
export function QuickCreateVehicleSheet({
    open,
    onOpenChange,
    storeUrl,
    onCreated,
    partiesOptionsUrl,
    partiesStoreUrl,
    catalogues,
    defaultOwnership = 'market',
    allowOwn = true,
    allowMarket = true,
}: Props) {
    const page = usePage<{ workspace?: WorkspaceShare }>();
    const workspaceCaps = page.props.workspace?.capabilities;
    const allowedFromWorkspace = workspaceCaps?.allowed_vehicle_ownerships;
    const effectiveAllowOwn =
        allowOwn &&
        (allowedFromWorkspace === undefined ||
            allowedFromWorkspace.includes('own'));
    const effectiveAllowMarket =
        allowMarket &&
        (allowedFromWorkspace === undefined ||
            allowedFromWorkspace.includes('market'));
    const driversEnabled = workspaceCaps?.ownfleet_drivers_enabled !== false;

    const initialOwnership: 'market' | 'own' =
        defaultOwnership === 'own' && effectiveAllowOwn
            ? 'own'
            : effectiveAllowMarket
              ? 'market'
              : 'own';

    const onlyOneOwnership =
        (effectiveAllowOwn && !effectiveAllowMarket) ||
        (!effectiveAllowOwn && effectiveAllowMarket);

    const [draft, setDraft] = useState<Draft>({
        ...EMPTY,
        ownership: initialOwnership,
    });
    useEffect(() => {
        if (open) {
            setDraft((current) => {
                if (
                    (current.ownership === 'own' && !effectiveAllowOwn) ||
                    (current.ownership === 'market' && !effectiveAllowMarket)
                ) {
                    return { ...current, ownership: initialOwnership };
                }
                return current;
            });
        }
    }, [open, effectiveAllowOwn, effectiveAllowMarket, initialOwnership]);
    const [ownerParty, setOwnerParty] = useState<PartyOption | null>(null);
    const [driverParty, setDriverParty] = useState<PartyOption | null>(null);
    const [formError, setFormError] = useState<string | null>(null);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const request = useQuickAddRequest('truck');
    const errors = request.fieldErrors;

    const [truckTypes, setTruckTypes] = useState(
        () => catalogues?.truckTypes ?? [],
    );
    const [tyreLayouts, setTyreLayouts] = useState(
        () => catalogues?.tyreLayouts ?? [],
    );
    const drivers = catalogues?.drivers ?? [];
    const truckTypesStoreUrl = catalogues?.truckTypesStoreUrl;
    const tyreLayoutsStoreUrl = catalogues?.tyreLayoutsStoreUrl;
    const [catalogueQuickCreate, setCatalogueQuickCreate] = useState<
        'truck' | 'tyre' | null
    >(null);
    const isOwn = draft.ownership === 'own';
    const isMarket = draft.ownership === 'market';
    const showTruckType = isOwn || catalogues?.truckTypesAvailable === true;
    const showDriver = isMarket || driversEnabled;

    const review = useMemo((): VehicleReview => {
        const selectedDriver = driverParty?.id
            ? driverParty
            : drivers.find((item) => item.id === draft.primary_driver_party_id);

        return {
            truckNumber: normalizeVehicleRegistration(
                draft.registration_number,
            ),
            ownership: draft.ownership,
            truckType:
                truckTypes.find((item) => item.id === draft.truck_type_id)
                    ?.name ?? null,
            truckOwner: ownerParty?.name ?? null,
            driver: selectedDriver?.name ?? null,
            driverLicenceExpiry: driverParty?.license_expiry ?? null,
            registrationDate: draft.registration_date || null,
            vehicleType: draft.vehicle_type.trim() || null,
            capacityMt: draft.capacity_mt.trim() || null,
            tyreLayout:
                tyreLayouts.find((item) => item.id === draft.tyre_layout_id)
                    ?.name ?? null,
        };
    }, [draft, driverParty, drivers, ownerParty, truckTypes, tyreLayouts]);

    const reset = () => {
        setDraft({ ...EMPTY, ownership: initialOwnership });
        setOwnerParty(null);
        setDriverParty(null);
        setFormError(null);
        setConfirmOpen(false);
        request.reset();
    };

    const handleOpenChange = (next: boolean) => {
        if (!next) {
            reset();
        }
        onOpenChange(next);
    };

    const update = <K extends keyof Draft>(key: K, value: Draft[K]) => {
        setDraft((current) => ({ ...current, [key]: value }));
    };

    const changeOwnership = (next: Draft['ownership']) => {
        setOwnerParty(null);
        setDriverParty(null);
        setDraft((current) => ({
            ...current,
            ownership: next,
            owner_party_id: '',
            truck_type_id: '',
            tyre_layout_id: '',
            primary_driver_party_id: '',
        }));
    };

    const openConfirm = () => {
        setFormError(null);
        request.reset();
        if (
            isOwn &&
            (draft.truck_type_id === '' || draft.tyre_layout_id === '')
        ) {
            setFormError(
                'Truck Type and Tyre Layout are required for Own vehicles.',
            );
            return;
        }
        setConfirmOpen(true);
    };

    const submit = async () => {
        const common = {
            registration_number: normalizeVehicleRegistration(
                draft.registration_number,
            ),
            registration_date: draft.registration_date || null,
            truck_type_id: draft.truck_type_id || null,
            primary_driver_party_id: draft.primary_driver_party_id || null,
            is_active: true,
        };
        const payload = isMarket
            ? {
                  ...common,
                  ownership: 'market',
                  owner_party_id: draft.owner_party_id || null,
                  remark: 'Quick create market vehicle',
              }
            : {
                  ...common,
                  ownership: 'own',
                  tyre_layout_id: draft.tyre_layout_id,
                  vehicle_type: draft.vehicle_type.trim() || null,
                  capacity_mt: draft.capacity_mt.trim() || null,
                  remark: 'Quick create own vehicle',
              };

        const created = await request.create(
            storeUrl,
            payload,
            parseCreatedVehicle,
        );
        if (created) {
            onCreated(created);
            handleOpenChange(false);
        }
    };

    const truckNumberField = (
        <QuickAddField
            label="Truck Number"
            htmlFor="quick-vehicle-reg"
            required
            error={errors.registration_number}
        >
            <Input
                id="quick-vehicle-reg"
                value={draft.registration_number}
                onChange={(event) =>
                    update('registration_number', event.target.value)
                }
                onBlur={() =>
                    update(
                        'registration_number',
                        normalizeVehicleRegistration(draft.registration_number),
                    )
                }
                className="uppercase"
                required
                autoFocus
            />
        </QuickAddField>
    );

    const truckTypeField = showTruckType ? (
        <QuickAddField
            label="Truck Type"
            htmlFor="quick-truck-type"
            required={isOwn}
            error={errors.truck_type_id}
            action={
                truckTypesStoreUrl ? (
                    <QuickAddInlineAction
                        onClick={() => setCatalogueQuickCreate('truck')}
                    />
                ) : null
            }
        >
            <select
                id="quick-truck-type"
                className={QUICK_ADD_SELECT_CLASS}
                value={draft.truck_type_id}
                onChange={(event) =>
                    update('truck_type_id', event.target.value)
                }
                required={isOwn}
            >
                <option value="">Select</option>
                {truckTypes.map((item) => (
                    <option key={item.id} value={item.id}>
                        {item.name}
                    </option>
                ))}
            </select>
        </QuickAddField>
    ) : null;

    const registrationDateField = (
        <QuickAddField
            label="Registration Date"
            htmlFor="quick-vehicle-registration-date"
            error={errors.registration_date}
        >
            <Input
                id="quick-vehicle-registration-date"
                type="date"
                value={draft.registration_date}
                onChange={(event) =>
                    update('registration_date', event.target.value)
                }
            />
        </QuickAddField>
    );

    const driverField = showDriver ? (
        <SearchablePartySelect
            id="quick-primary-driver"
            name="quick_primary_driver"
            label={isMarket ? 'Driver' : 'Primary Driver'}
            options={
                driverParty
                    ? [
                          driverParty,
                          ...drivers.filter((d) => d.id !== driverParty.id),
                      ]
                    : drivers
            }
            searchUrl={partiesOptionsUrl}
            role="driver"
            createStoreUrl={partiesStoreUrl}
            createLabel="Add"
            createRole="driver"
            driverModule={isMarket ? 'broker' : 'ownfleet'}
            value={draft.primary_driver_party_id}
            onValueChange={(value) => update('primary_driver_party_id', value)}
            onPartyChange={setDriverParty}
            emptyMessage="Search eligible Driver parties…"
            error={errors.primary_driver_party_id}
            className="min-w-0"
        />
    ) : null;

    return (
        <>
            <QuickAddSheet
                open={open}
                onOpenChange={handleOpenChange}
                title="Add Truck"
                description="Create a branch-visible vehicle and return to the current form with it selected."
                size="truck"
                onSubmit={openConfirm}
                submitLabel="Review & Create"
                processing={request.processing}
                formError={formError ?? request.failure?.message}
            >
                <div className="flex min-h-9 flex-wrap items-center gap-x-4 gap-y-1">
                    <span
                        id="quick-vehicle-ownership-label"
                        className="text-sm font-medium"
                    >
                        Ownership
                    </span>
                    {onlyOneOwnership ? (
                        <span
                            id="quick-vehicle-ownership"
                            className="rounded-md border border-input bg-muted/40 px-2.5 py-1 text-sm font-medium text-foreground"
                        >
                            {isOwn ? 'Own' : 'Market'}
                        </span>
                    ) : (
                        <RadioGroup
                            name="quick-vehicle-ownership"
                            labelledBy="quick-vehicle-ownership-label"
                            required
                            options={OWNERSHIP_OPTIONS.filter(
                                (option) =>
                                    (option.value === 'market' &&
                                        effectiveAllowMarket) ||
                                    (option.value === 'own' &&
                                        effectiveAllowOwn),
                            )}
                            value={draft.ownership}
                            onValueChange={(value) =>
                                changeOwnership(value as Draft['ownership'])
                            }
                        />
                    )}
                </div>

                {isMarket ? (
                    <QuickAddGrid cols={2}>
                        {truckNumberField}
                        {truckTypeField}
                        <SearchablePartySelect
                            id="quick-vehicle-owner"
                            name="quick_vehicle_owner"
                            label="Truck Owner"
                            options={ownerParty ? [ownerParty] : []}
                            searchUrl={partiesOptionsUrl}
                            role="truck_owner"
                            createStoreUrl={partiesStoreUrl}
                            createLabel="Add"
                            createRole="truck_owner"
                            value={draft.owner_party_id}
                            onValueChange={(value) =>
                                update('owner_party_id', value)
                            }
                            onPartyChange={setOwnerParty}
                            emptyMessage="Search Truck Owners…"
                            error={errors.owner_party_id}
                            className="min-w-0"
                        />
                        {driverField}
                        {registrationDateField}
                    </QuickAddGrid>
                ) : (
                    <>
                        <QuickAddSection title="Vehicle Information">
                            <QuickAddGrid cols={2}>
                                {truckNumberField}
                                {truckTypeField}
                            </QuickAddGrid>
                        </QuickAddSection>
                        <div className="grid gap-x-4 gap-y-4 @xl:grid-cols-2">
                            {driverField ? (
                                <QuickAddSection title="Driver Assignment">
                                    {driverField}
                                </QuickAddSection>
                            ) : null}
                            <QuickAddSection title="Registration Details">
                                {registrationDateField}
                            </QuickAddSection>
                            <QuickAddSection title="Vehicle Specifications">
                                <QuickAddGrid cols={2}>
                                    <QuickAddField
                                        label="Vehicle type"
                                        htmlFor="quick-vehicle-type"
                                    >
                                        <Input
                                            id="quick-vehicle-type"
                                            value={draft.vehicle_type}
                                            onChange={(event) =>
                                                update(
                                                    'vehicle_type',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                    </QuickAddField>
                                    <QuickAddField
                                        label="Capacity (MT)"
                                        htmlFor="quick-vehicle-capacity"
                                    >
                                        <NumericInput
                                            decimals={3}
                                            min={0}
                                            id="quick-vehicle-capacity"
                                            value={draft.capacity_mt}
                                            onChange={(value) =>
                                                update('capacity_mt', value)
                                            }
                                        />
                                    </QuickAddField>
                                </QuickAddGrid>
                            </QuickAddSection>
                            <QuickAddSection title="Tyre Layout">
                                <QuickAddField
                                    label="Tyre Layout"
                                    htmlFor="quick-tyre-layout"
                                    required
                                    error={errors.tyre_layout_id}
                                    action={
                                        tyreLayoutsStoreUrl ? (
                                            <QuickAddInlineAction
                                                onClick={() =>
                                                    setCatalogueQuickCreate(
                                                        'tyre',
                                                    )
                                                }
                                            />
                                        ) : null
                                    }
                                >
                                    <select
                                        id="quick-tyre-layout"
                                        className={QUICK_ADD_SELECT_CLASS}
                                        value={draft.tyre_layout_id}
                                        onChange={(event) =>
                                            update(
                                                'tyre_layout_id',
                                                event.target.value,
                                            )
                                        }
                                        required
                                    >
                                        <option value="">Select</option>
                                        {tyreLayouts.map((item) => (
                                            <option
                                                key={item.id}
                                                value={item.id}
                                            >
                                                {item.name}
                                            </option>
                                        ))}
                                    </select>
                                </QuickAddField>
                            </QuickAddSection>
                        </div>
                    </>
                )}
            </QuickAddSheet>

            <VehicleConfirmationDialog
                open={confirmOpen}
                onOpenChange={setConfirmOpen}
                vehicle={review}
                processing={request.processing}
                errors={request.failure?.messages ?? []}
                onConfirm={() => {
                    void submit();
                }}
            />

            {catalogueQuickCreate === 'truck' ? (
                <QuickCreateCatalogueSheet
                    open
                    onOpenChange={(next) => {
                        if (!next) {
                            setCatalogueQuickCreate(null);
                        }
                    }}
                    title="Truck Type"
                    storeUrl={truckTypesStoreUrl ?? ''}
                    onCreated={(item: QuickCreatedCatalogueItem) => {
                        const option = { id: item.id, name: item.name };
                        setTruckTypes((current) =>
                            current.some((entry) => entry.id === item.id)
                                ? current
                                : [...current, option],
                        );
                        update('truck_type_id', item.id);
                        setCatalogueQuickCreate(null);
                    }}
                />
            ) : null}

            {catalogueQuickCreate === 'tyre' ? (
                <QuickCreateTyreLayoutSheet
                    open
                    onOpenChange={(next) => {
                        if (!next) {
                            setCatalogueQuickCreate(null);
                        }
                    }}
                    storeUrl={tyreLayoutsStoreUrl ?? ''}
                    onCreated={(item: QuickCreatedTyreLayout) => {
                        const option = { id: item.id, name: item.name };
                        setTyreLayouts((current) =>
                            current.some((entry) => entry.id === item.id)
                                ? current
                                : [...current, option],
                        );
                        update('tyre_layout_id', item.id);
                        setCatalogueQuickCreate(null);
                    }}
                />
            ) : null}
        </>
    );
}
