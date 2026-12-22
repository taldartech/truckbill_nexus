import { PartyConfirmationDialog } from '@/components/masters/party-master/party-confirmation-dialog';
import { PartyMasterFormFields } from '@/components/masters/party-master/party-master-form-fields';
import type { PartyReviewInput } from '@/components/masters/party-master/party-master-review';
import { derivePartyFieldModel } from '@/components/masters/party-master/party-role-field-model';
import { useTransporterTdsPreview } from '@/components/masters/party-master/use-transporter-tds-preview';
import {
    buildPartyStorePayload,
    EMPTY_PARTY_BASIC,
    initialDriver,
    initialTransporter,
    roleIndexMap,
    type DriverAttrs,
    type PartyBasicValues,
    type TransporterAttrs,
} from '@/components/masters/party-master/party-master-types';
import { QuickAddSheet } from '@/components/quick-add-sheet';
import type { PartyOption } from '@/components/searchable-party-select';
import type { DriverModule } from '@/lib/driver-type';
import { readCanQuickCreateGeography } from '@/lib/geography-permissions';
import { useQuickAddRequest } from '@/hooks/use-quick-add-request';
import type { WorkspaceShare } from '@/types/workspace';
import { usePage } from '@inertiajs/react';
import { useMemo, useState } from 'react';

export type QuickCreatePartyRole =
    | 'customer'
    | 'consignor'
    | 'consignee'
    | 'transporter'
    | 'truck_owner'
    | 'driver'
    | 'pump_vendor'
    | 'general_vendor';

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    storeUrl: string;
    role: QuickCreatePartyRole;
    onCreated: (party: PartyOption) => void;
    tdsPreviewUrl?: string;
    /** Operation creating the driver; Broker drivers are always Temporary. */
    driverModule?: DriverModule;
};

const DEFAULT_TDS_PREVIEW_URL = '/parties/tds-preview';

const ROLE_TITLES: Record<QuickCreatePartyRole, string> = {
    customer: 'Customer',
    consignor: 'Consignor',
    consignee: 'Consignee',
    transporter: 'Agency / Transporter',
    truck_owner: 'Truck Owner',
    driver: 'Driver',
    pump_vendor: 'Pump Vendor',
    general_vendor: 'General Vendor',
};

function parseCreatedParty(json: unknown): PartyOption | null {
    const created = (json as { data?: PartyOption } | null)?.data;
    if (!created?.id) {
        return null;
    }

    return {
        id: created.id,
        name: created.name,
        short_name: created.short_name ?? null,
        city: created.city ?? null,
        state: created.state ?? null,
        contact_number: created.contact_number ?? null,
        gstin: created.gstin ?? null,
        is_gst_applicable: created.is_gst_applicable ?? null,
    };
}

/**
 * Inline Party master create for Bilty / Hire selectors (legacy quick-add modal equivalent).
 * Posts JSON so the parent operational form stays mounted.
 */
export function QuickCreatePartySheet({
    open,
    onOpenChange,
    storeUrl,
    role,
    onCreated,
    tdsPreviewUrl = DEFAULT_TDS_PREVIEW_URL,
    driverModule,
}: Props) {
    const pageProps = usePage<{ workspace?: WorkspaceShare }>().props;
    const canQuickCreateGeography = readCanQuickCreateGeography(pageProps);
    const ownFleetDriversEnabled =
        pageProps.workspace?.capabilities?.ownfleet_drivers_enabled ?? true;
    const driverTypeSelectable =
        ownFleetDriversEnabled && driverModule !== 'broker';
    const defaultDriverAttrs = (): DriverAttrs => ({
        ...initialDriver(undefined),
        driver_type: driverTypeSelectable ? 'permanent' : 'temporary',
    });
    const masterRole: QuickCreatePartyRole =
        role === 'consignor' || role === 'consignee' ? 'customer' : role;
    const title = ROLE_TITLES[masterRole];
    const selectedRoles = useMemo(() => [masterRole], [masterRole]);
    const roleIndex = useMemo(
        () => roleIndexMap(selectedRoles),
        [selectedRoles],
    );
    const fieldModel = derivePartyFieldModel(selectedRoles);

    const [basic, setBasic] = useState<PartyBasicValues>(EMPTY_PARTY_BASIC);
    const [transporter, setTransporter] = useState<TransporterAttrs>(() =>
        initialTransporter(undefined),
    );
    const [selectedDriver, setDriver] =
        useState<DriverAttrs>(defaultDriverAttrs);
    // The module can change after mount (e.g. Vehicle ownership), so a hidden type is derived, not stored.
    const driver = useMemo<DriverAttrs>(
        () =>
            driverTypeSelectable
                ? selectedDriver
                : { ...selectedDriver, driver_type: 'temporary' },
        [driverTypeSelectable, selectedDriver],
    );
    const [pan, setPan] = useState('');
    const [stateId, setStateId] = useState('');
    const [cityId, setCityId] = useState('');
    const [state, setState] = useState('');
    const [city, setCity] = useState('');
    const [confirmOpen, setConfirmOpen] = useState(false);
    const request = useQuickAddRequest(title.toLowerCase());

    const roleOptions = useMemo(
        () => [{ value: masterRole, label: title }],
        [masterRole, title],
    );

    const tdsPreview = useTransporterTdsPreview({
        url: tdsPreviewUrl,
        enabled: open && fieldModel.needsTransporter,
        pan,
        transporter,
    });

    const review = useMemo<PartyReviewInput>(
        () => ({
            selectedRoles,
            roleLabel: () => title,
            basic,
            state,
            city,
            pan,
            transporter,
            driver,
            tds: {
                rate: tdsPreview.applicableRate,
                loading: tdsPreview.ready && tdsPreview.loading,
            },
        }),
        [
            selectedRoles,
            title,
            basic,
            state,
            city,
            pan,
            transporter,
            driver,
            tdsPreview.applicableRate,
            tdsPreview.ready,
            tdsPreview.loading,
        ],
    );

    const reset = () => {
        setBasic(EMPTY_PARTY_BASIC);
        setTransporter(initialTransporter(undefined));
        setDriver(defaultDriverAttrs());
        setPan('');
        setStateId('');
        setCityId('');
        setState('');
        setCity('');
        setConfirmOpen(false);
        request.reset();
    };

    const handleOpenChange = (next: boolean) => {
        if (!next) {
            reset();
        }
        onOpenChange(next);
    };

    const openConfirm = () => {
        request.reset();
        setConfirmOpen(true);
    };

    const submit = async () => {
        const payload = buildPartyStorePayload(
            selectedRoles,
            basic,
            transporter,
            driver,
            pan,
            {
                state,
                city,
                state_id: stateId,
                city_id: cityId,
            },
            fieldModel,
        );

        const created = await request.create(
            storeUrl,
            {
                ...payload,
                ...(role === 'driver' && driverModule
                    ? { module_context: driverModule }
                    : {}),
            },
            parseCreatedParty,
        );
        if (created) {
            onCreated(created);
            handleOpenChange(false);
        }
    };

    const isDriver = role === 'driver';

    return (
        <>
            <QuickAddSheet
                open={open}
                onOpenChange={handleOpenChange}
                title={`Add ${title}`}
                description={`Create a branch-visible ${title.toLowerCase()} and return to the current form with it selected.`}
                size={isDriver ? 'driver' : 'party'}
                onSubmit={openConfirm}
                submitLabel="Review & Create"
                processing={request.processing}
                formError={request.failure?.message}
            >
                <PartyMasterFormFields
                    idPrefix="quick-party-"
                    variant="sheet"
                    nativeForm={false}
                    errors={request.fieldErrors}
                    roleOptions={roleOptions}
                    selectedRoles={selectedRoles}
                    rolesLocked
                    basic={basic}
                    onBasicChange={(patch) =>
                        setBasic((current) => ({
                            ...current,
                            ...patch,
                        }))
                    }
                    stateId={stateId}
                    cityId={cityId}
                    state={state}
                    city={city}
                    onGeographyChange={(next) => {
                        setStateId(next.state_id);
                        setCityId(next.city_id);
                        setState(next.state);
                        setCity(next.city);
                    }}
                    canQuickCreateGeography={canQuickCreateGeography}
                    roleIndex={roleIndex}
                    pan={pan}
                    setPan={setPan}
                    transporter={transporter}
                    setTransporter={setTransporter}
                    driver={driver}
                    setDriver={setDriver}
                    driverTypeSelectable={driverTypeSelectable}
                    tdsPreview={
                        fieldModel.needsTransporter ? tdsPreview : undefined
                    }
                />
            </QuickAddSheet>

            <PartyConfirmationDialog
                open={confirmOpen}
                onOpenChange={setConfirmOpen}
                subject={title}
                review={review}
                description={`Create this ${title.toLowerCase()} and select it on the form.`}
                warnings={
                    fieldModel.needsTransporter ? tdsPreview.warnings : []
                }
                processing={request.processing}
                errors={request.failure?.messages ?? []}
                onConfirm={() => {
                    void submit();
                }}
            />
        </>
    );
}
