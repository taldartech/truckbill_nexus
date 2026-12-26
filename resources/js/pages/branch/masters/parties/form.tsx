import { Form, Head, Link, usePage } from '@inertiajs/react';
import { useMemo, useRef, useState } from 'react';
import { CreateFormDraftClearButton } from '@/components/create-form-draft-actions';
import {
    AppFormCard,
    AppFormPage,
    AppFormSection,
} from '@/components/app-form-page';
import type { ChangeReview } from '@/components/form-confirmation/types';
import { errorMessages } from '@/components/form-confirmation/use-confirmation-visit';
import InputError from '@/components/input-error';
import { PartyConfirmationDialog } from '@/components/masters/party-master/party-confirmation-dialog';
import { PartyMasterFormFields } from '@/components/masters/party-master/party-master-form-fields';
import {
    buildPartyEditReview,
    type PartyReviewInput,
} from '@/components/masters/party-master/party-master-review';
import {
    EMPTY_PARTY_BASIC,
    initialDriver,
    initialTransporter,
    roleIndexMap,
    storedApplicableTdsRate,
    type DriverAttrs,
    type PartyBasicValues,
    type RolePayload,
    type TransporterAttrs,
} from '@/components/masters/party-master/party-master-types';
import { derivePartyFieldModel } from '@/components/masters/party-master/party-role-field-model';
import { useTransporterTdsPreview } from '@/components/masters/party-master/use-transporter-tds-preview';
import type { TdsRefreshInfo } from '@/components/masters/party-master/transporter-tds-panel';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import type { DriverType } from '@/lib/driver-type';
import {
    CREATE_FORM_KEYS,
    mergeCreateFormDraft,
    namedFormText,
    snapshotNamedForm,
    type NamedFormFields,
} from '@/lib/create-form-draft';
import { readCanQuickCreateGeography } from '@/lib/geography-permissions';
import {
    useCreateFormDraftAutosave,
    useRestoredCreateFormDraft,
} from '@/hooks/use-create-form-draft';

type Party = {
    id: string;
    name: string;
    short_name: string | null;
    contact_person: string | null;
    contact_number: string | null;
    email: string | null;
    gstin: string | null;
    pan: string | null;
    is_gst_applicable: boolean;
    bank_name: string | null;
    bank_account_holder_name: string | null;
    bank_account_number_masked: string | null;
    bank_ifsc: string | null;
    bank_short_name: string | null;
    bank_beneficiary_id: string | null;
    default_bilty_charge?: string | null;
    default_bilty_charge_type?: string | null;
    default_surcharge?: string | null;
    default_surcharge_type?: string | null;
    default_handling_charge?: string | null;
    default_handling_charge_type?: string | null;
    state: string | null;
    city: string | null;
    state_id?: string | null;
    city_id?: string | null;
    address: string | null;
    scope: string;
    roles: RolePayload[];
};

type Props = {
    mode: 'create' | 'edit';
    party: Party | null;
    canEditDefaultCharges?: boolean;
    roleOptions: { value: string; label: string }[];
    defaultRoles?: string[] | null;
    defaultDriverType?: DriverType;
    driverTypeSelectable?: boolean;
    driverMasterContext?: boolean;
    returnTo?: string | null;
    tdsRefresh?: TdsRefreshInfo | null;
    links: {
        hub: string;
        dashboard: string;
        index: string;
        store?: string;
        update?: string;
        show?: string;
        tdsPreview?: string;
        refresh_tds?: string | null;
    };
};

const TDS_PREVIEW_URL = '/parties/tds-preview';
const PARTY_FORM_ID = 'party-master-form';
const PARTY_DRAFT_CHARGE_FIELD_NAMES = [
    'default_bilty_charge',
    'default_bilty_charge_type',
    'default_surcharge',
    'default_surcharge_type',
    'default_handling_charge',
    'default_handling_charge_type',
] as const;

type PartyCreateDraft = {
    fields?: NamedFormFields;
    selectedRoles: string[];
    basic: PartyBasicValues;
    transporter: TransporterAttrs;
    driver: DriverAttrs;
    stateId: string;
    cityId: string;
};

function partyDraftContext(defaultRoles?: string[] | null): string | null {
    const roles = (defaultRoles ?? [])
        .map((role) => role.trim())
        .filter((role) => role !== '')
        .sort();

    return roles.length > 0 ? roles.join(',') : null;
}

function sanitizePartyDraftBasic(basic: PartyBasicValues): PartyBasicValues {
    return {
        ...basic,
        contact_number: '',
        email: '',
        address: '',
        gstin: '',
        pan: '',
        bank_account_number: '',
        bank_ifsc: '',
    };
}

function sanitizePartyDraftDriver(driver: DriverAttrs): DriverAttrs {
    return {
        ...driver,
        license_number: '',
        aadhaar: '',
        pan: '',
        emergency_contact_mobile: '',
    };
}

function partyDraftChargeFields(formId: string): NamedFormFields {
    const snapshot = snapshotNamedForm(formId);
    const charges: NamedFormFields = {};

    for (const name of PARTY_DRAFT_CHARGE_FIELD_NAMES) {
        const value = snapshot[name];
        if (typeof value === 'string' && value.trim() !== '') {
            charges[name] = value;
        }
    }

    return charges;
}

function initialBasic(party: Party | null): PartyBasicValues {
    if (party === null) {
        return EMPTY_PARTY_BASIC;
    }

    return {
        name: party.name,
        short_name: party.short_name ?? party.name,
        contact_person: party.contact_person ?? '',
        contact_number: party.contact_number ?? '',
        email: party.email ?? '',
        address: party.address ?? '',
        gstin: party.gstin ?? '',
        pan: party.pan ?? '',
        is_gst_applicable:
            party.is_gst_applicable === true
                ? '1'
                : party.is_gst_applicable === false
                  ? '0'
                  : '',
        bank_name: party.bank_name ?? '',
        bank_account_holder_name: party.bank_account_holder_name ?? '',
        bank_account_number: '',
        bank_ifsc: party.bank_ifsc ?? '',
        bank_short_name: party.bank_short_name ?? '',
        bank_beneficiary_id: party.bank_beneficiary_id ?? '',
    };
}

function initialRoles(
    mode: Props['mode'],
    party: Party | null,
    defaultRoles?: string[] | null,
): string[] {
    if (mode === 'edit' && party?.roles?.length) {
        return party.roles
            .filter((role) => role.is_active !== false)
            .map((role) => role.role);
    }

    if (defaultRoles && defaultRoles.length > 0) {
        return defaultRoles;
    }

    return ['customer'];
}

export default function PartyForm({
    mode,
    party,
    canEditDefaultCharges = false,
    roleOptions,
    defaultRoles,
    defaultDriverType = 'permanent',
    driverTypeSelectable = true,
    driverMasterContext = false,
    returnTo = null,
    tdsRefresh = null,
    links,
}: Props) {
    const canQuickCreateGeography = readCanQuickCreateGeography(
        usePage().props,
    );
    const draftFormKey = driverMasterContext
        ? CREATE_FORM_KEYS.drivers
        : CREATE_FORM_KEYS.parties;
    const draftContext = driverMasterContext
        ? null
        : partyDraftContext(defaultRoles);
    const restored = useRestoredCreateFormDraft<PartyCreateDraft>(
        mode === 'create',
        draftFormKey,
        draftContext,
    );
    const submitAllowed = useRef(false);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [reviewRemark, setReviewRemark] = useState('');
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);

    const [selectedRoles, setSelectedRoles] = useState<string[]>(
        () =>
            restored?.selectedRoles ?? initialRoles(mode, party, defaultRoles),
    );
    const [basic, setBasic] = useState<PartyBasicValues>(() =>
        mergeCreateFormDraft(
            initialBasic(party),
            restored?.basic ? sanitizePartyDraftBasic(restored.basic) : null,
        ),
    );
    const [transporter, setTransporter] = useState<TransporterAttrs>(() =>
        mergeCreateFormDraft(
            initialTransporter(party?.roles),
            restored?.transporter,
        ),
    );
    const [driver, setDriver] = useState<DriverAttrs>(() => {
        const initial = initialDriver(party?.roles);
        const fallback =
            mode === 'create'
                ? { ...initial, driver_type: defaultDriverType }
                : initial;
        return mergeCreateFormDraft(
            fallback,
            restored?.driver ? sanitizePartyDraftDriver(restored.driver) : null,
        );
    });
    const [pan, setPan] = useState(party?.pan ?? '');
    const [stateId, setStateId] = useState(
        restored?.stateId ?? party?.state_id ?? '',
    );
    const [cityId, setCityId] = useState(
        restored?.cityId ?? party?.city_id ?? '',
    );
    const [state, setState] = useState(party?.state ?? '');
    const [city, setCity] = useState(party?.city ?? '');

    const roleIndex = useMemo(
        () => roleIndexMap(selectedRoles),
        [selectedRoles],
    );

    const fieldModel = derivePartyFieldModel(selectedRoles);

    const toggleRole = (value: string) => {
        setSelectedRoles((current) =>
            current.includes(value)
                ? current.filter((role) => role !== value)
                : [...current, value],
        );
    };

    const action = mode === 'create' ? links.store! : links.update!;
    const method = mode === 'create' ? 'post' : 'patch';
    const tdsPreviewUrl = links.tdsPreview ?? TDS_PREVIEW_URL;

    const roleLabel = (code: string): string =>
        roleOptions.find((option) => option.value === code)?.label ?? code;

    const tdsPreview = useTransporterTdsPreview({
        url: tdsPreviewUrl,
        enabled: fieldModel.needsTransporter,
        pan,
        transporter,
    });

    const reviewInput = (): PartyReviewInput => ({
        selectedRoles,
        roleLabel,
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
        maskedAccountNumber: party?.bank_account_number_masked,
    });

    const originalReviewInput = (): PartyReviewInput => ({
        selectedRoles: initialRoles(mode, party, defaultRoles),
        roleLabel,
        basic: initialBasic(party),
        state: party?.state ?? '',
        city: party?.city ?? '',
        pan: party?.pan ?? '',
        transporter: initialTransporter(party?.roles),
        driver: initialDriver(party?.roles),
        tds: {
            rate: storedApplicableTdsRate(party?.roles),
            loading: false,
        },
        maskedAccountNumber: party?.bank_account_number_masked,
    });

    // Recomputed while the dialog is open so the engine answer stays current.
    const reviewChanges: ChangeReview[] =
        confirmOpen && mode === 'edit'
            ? buildPartyEditReview(originalReviewInput(), reviewInput())
            : [];

    const openConfirmation = (form: HTMLFormElement) => {
        if (mode === 'edit') {
            const remark = form.querySelector<HTMLInputElement>('#remark');
            setReviewRemark(remark?.value.trim() ?? '');
        }
        setConfirmErrors([]);
        setConfirmOpen(true);
    };

    const handleBeforeSubmit = (): boolean => {
        if (!submitAllowed.current) {
            const form = document.getElementById(PARTY_FORM_ID);
            if (form instanceof HTMLFormElement) {
                openConfirmation(form);
            }
            return false;
        }
        submitAllowed.current = false;
        return true;
    };

    const handleConfirm = () => {
        submitAllowed.current = true;
        setConfirmErrors([]);
        const form = document.getElementById(PARTY_FORM_ID);
        if (form instanceof HTMLFormElement) {
            form.requestSubmit();
        }
    };

    const draft = useCreateFormDraftAutosave({
        enabled: mode === 'create',
        formKey: draftFormKey,
        contextId: draftContext,
        formId: PARTY_FORM_ID,
        watch: {
            selectedRoles,
            basic,
            transporter,
            driver,
            stateId,
            cityId,
        },
        getSnapshot: () =>
            ({
                fields: partyDraftChargeFields(PARTY_FORM_ID),
                selectedRoles,
                basic: sanitizePartyDraftBasic(basic),
                transporter,
                driver: sanitizePartyDraftDriver(driver),
                stateId,
                cityId,
            }) satisfies PartyCreateDraft,
    });

    const title = driverMasterContext
        ? mode === 'create'
            ? 'Add Driver'
            : `Edit ${party?.name}`
        : mode === 'create'
          ? 'Create party'
          : `Edit ${party?.name}`;

    return (
        <>
            <Head title={title} />
            <AppFormPage
                title={title}
                description={
                    driverMasterContext
                        ? 'Enter driver contact details, licence information, and location.'
                        : 'Choose roles first, then enter contact details and only the information that applies to those roles.'
                }
                actions={
                    <Button asChild variant="outline">
                        <Link href={links.index}>
                            {driverMasterContext
                                ? 'Back to drivers'
                                : 'Back to parties'}
                        </Link>
                    </Button>
                }
            >
                <Form
                    id="party-master-form"
                    action={action}
                    method={method}
                    className="space-y-6"
                    onBefore={handleBeforeSubmit}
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
                            {returnTo ? (
                                <input
                                    type="hidden"
                                    name="return_to"
                                    value={returnTo}
                                />
                            ) : null}
                            <PartyMasterFormFields
                                errors={errors}
                                roleOptions={roleOptions}
                                selectedRoles={selectedRoles}
                                onToggleRole={toggleRole}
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
                                canQuickCreateGeography={
                                    canQuickCreateGeography
                                }
                                roleIndex={roleIndex}
                                pan={pan}
                                setPan={setPan}
                                transporter={transporter}
                                setTransporter={setTransporter}
                                driver={driver}
                                setDriver={setDriver}
                                driverTypeSelectable={driverTypeSelectable}
                                tdsPreview={tdsPreview}
                                tdsRefresh={tdsRefresh}
                                refreshTdsUrl={links.refresh_tds ?? null}
                                partyGstApplicable={party?.is_gst_applicable}
                                maskedAccountNumber={
                                    party?.bank_account_number_masked
                                }
                            />

                            {!fieldModel.showGstBusinessTax &&
                            !fieldModel.needsTransporter &&
                            pan !== '' ? (
                                <input type="hidden" name="pan" value={pan} />
                            ) : null}

                            {canEditDefaultCharges &&
                            !driverMasterContext &&
                            selectedRoles.includes('customer') ? (
                                <AppFormCard>
                                    <AppFormSection
                                        title="Partload Default Charges"
                                        description="Admin-only defaults prefilled when booking Partload Bilties."
                                    >
                                        <div className="grid gap-4 md:grid-cols-3">
                                            <div className="space-y-1">
                                                <Label htmlFor="default_bilty_charge">
                                                    Bilty Charge
                                                </Label>
                                                <div className="flex gap-2">
                                                    <NumericInput
                                                        decimals={2}
                                                        min={0}
                                                        id="default_bilty_charge"
                                                        name="default_bilty_charge"
                                                        defaultValue={namedFormText(
                                                            restored?.fields,
                                                            'default_bilty_charge',
                                                            party?.default_bilty_charge ??
                                                                '',
                                                        )}
                                                    />
                                                    <select
                                                        name="default_bilty_charge_type"
                                                        defaultValue={namedFormText(
                                                            restored?.fields,
                                                            'default_bilty_charge_type',
                                                            party?.default_bilty_charge_type ??
                                                                'fixed',
                                                        )}
                                                        className="h-9 rounded-md border border-input bg-background px-2 text-sm"
                                                    >
                                                        <option value="fixed">
                                                            Fixed
                                                        </option>
                                                        <option value="percentage">
                                                            %
                                                        </option>
                                                    </select>
                                                </div>
                                            </div>
                                            <div className="space-y-1">
                                                <Label htmlFor="default_surcharge">
                                                    Surcharge
                                                </Label>
                                                <div className="flex gap-2">
                                                    <NumericInput
                                                        decimals={2}
                                                        min={0}
                                                        id="default_surcharge"
                                                        name="default_surcharge"
                                                        defaultValue={namedFormText(
                                                            restored?.fields,
                                                            'default_surcharge',
                                                            party?.default_surcharge ??
                                                                '',
                                                        )}
                                                    />
                                                    <select
                                                        name="default_surcharge_type"
                                                        defaultValue={namedFormText(
                                                            restored?.fields,
                                                            'default_surcharge_type',
                                                            party?.default_surcharge_type ??
                                                                'fixed',
                                                        )}
                                                        className="h-9 rounded-md border border-input bg-background px-2 text-sm"
                                                    >
                                                        <option value="fixed">
                                                            Fixed
                                                        </option>
                                                        <option value="percentage">
                                                            %
                                                        </option>
                                                    </select>
                                                </div>
                                            </div>
                                            <div className="space-y-1">
                                                <Label htmlFor="default_handling_charge">
                                                    Handling Charge
                                                </Label>
                                                <div className="flex gap-2">
                                                    <NumericInput
                                                        decimals={2}
                                                        min={0}
                                                        id="default_handling_charge"
                                                        name="default_handling_charge"
                                                        defaultValue={namedFormText(
                                                            restored?.fields,
                                                            'default_handling_charge',
                                                            party?.default_handling_charge ??
                                                                '',
                                                        )}
                                                    />
                                                    <select
                                                        name="default_handling_charge_type"
                                                        defaultValue={namedFormText(
                                                            restored?.fields,
                                                            'default_handling_charge_type',
                                                            party?.default_handling_charge_type ??
                                                                'fixed',
                                                        )}
                                                        className="h-9 rounded-md border border-input bg-background px-2 text-sm"
                                                    >
                                                        <option value="fixed">
                                                            Fixed
                                                        </option>
                                                        <option value="percentage">
                                                            %
                                                        </option>
                                                    </select>
                                                </div>
                                            </div>
                                        </div>
                                    </AppFormSection>
                                </AppFormCard>
                            ) : null}

                            {mode === 'edit' ? (
                                <AppFormCard>
                                    <AppFormSection
                                        title="Remark"
                                        description="Audit remark required when editing an existing party."
                                    >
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
                                    </AppFormSection>
                                </AppFormCard>
                            ) : null}

                            <div className="sticky bottom-0 z-10 flex flex-wrap items-center justify-end gap-3 border-t border-border bg-background/95 py-3 backdrop-blur supports-backdrop-filter:bg-background/80">
                                <CreateFormDraftClearButton
                                    enabled={mode === 'create'}
                                    disabled={processing}
                                    onClear={draft.clearDraftAndReload}
                                />
                                <Button asChild variant="outline">
                                    <Link href={links.show ?? links.index}>
                                        Cancel
                                    </Link>
                                </Button>
                                <Button
                                    type="submit"
                                    variant="primary"
                                    disabled={
                                        processing || selectedRoles.length === 0
                                    }
                                >
                                    {processing ? 'Saving…' : 'Save'}
                                </Button>
                            </div>

                            <PartyConfirmationDialog
                                open={confirmOpen}
                                onOpenChange={setConfirmOpen}
                                subject={
                                    driverMasterContext ? 'Driver' : 'Party'
                                }
                                review={reviewInput()}
                                edit={
                                    mode === 'edit'
                                        ? {
                                              changes: reviewChanges,
                                              remark: reviewRemark,
                                          }
                                        : undefined
                                }
                                description={
                                    mode === 'create'
                                        ? 'Review the details before saving. Back to Edit keeps every entered value.'
                                        : 'Review the changed fields before updating this record.'
                                }
                                warnings={
                                    fieldModel.needsTransporter
                                        ? tdsPreview.warnings
                                        : []
                                }
                                processing={processing}
                                errors={confirmErrors}
                                onConfirm={handleConfirm}
                            />
                        </>
                    )}
                </Form>
            </AppFormPage>
        </>
    );
}
