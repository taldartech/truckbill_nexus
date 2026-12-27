import type { ReactNode } from 'react';
import {
    AppFormCard,
    AppFormGrid,
    AppFormSection,
} from '@/components/app-form-page';
import { GstinLookup } from '@/components/gst/gstin-lookup';
import {
    DrivingLicenceLookup,
    type DrivingLicenceAppliedValues,
} from '@/components/sarathi/driving-licence-lookup';
import { UdyamLookup } from '@/components/udyam/udyam-lookup';
import { StateCityFields } from '@/components/geography/state-city-fields';
import InputError from '@/components/input-error';
import { partyRoleDisplayLabel } from '@/components/masters/party-master/party-role-labels';
import {
    derivePartyFieldModel,
    PAYEE_ROLES,
} from '@/components/masters/party-master/party-role-field-model';
import {
    nameChangePatch,
    PARTY_BANK_FIELDS,
    type DriverAttrs,
    type PartyBasicValues,
    type TransporterAttrs,
} from '@/components/masters/party-master/party-master-types';
import {
    TransporterTdsPanel,
    type TdsRefreshInfo,
} from '@/components/masters/party-master/transporter-tds-panel';
import type { TransporterTdsPreview } from '@/components/masters/party-master/use-transporter-tds-preview';
import {
    QUICK_ADD_SELECT_CLASS,
    QuickAddGrid,
    QuickAddSection,
} from '@/components/quick-add-sheet';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { DRIVER_TYPE_OPTIONS, isDriverType } from '@/lib/driver-type';
import { useUlipFeature } from '@/lib/ulip-availability';
import { MobileNumberInput } from '@/components/ui/mobile-number-input';
import { cn } from '@/lib/utils';

export type PartyMasterFormFieldsProps = {
    idPrefix?: string;
    variant?: 'page' | 'sheet';
    nativeForm?: boolean;
    errors: Record<string, string>;
    roleOptions: { value: string; label: string }[];
    selectedRoles: string[];
    onToggleRole?: (role: string) => void;
    rolesLocked?: boolean;
    basic: PartyBasicValues;
    onBasicChange: (patch: Partial<PartyBasicValues>) => void;
    stateId: string;
    cityId: string;
    state: string;
    city: string;
    onGeographyChange: (next: {
        state_id: string;
        city_id: string;
        state: string;
        city: string;
    }) => void;
    canQuickCreateGeography: boolean;
    roleIndex: Record<string, number>;
    pan: string;
    setPan: (value: string) => void;
    transporter: TransporterAttrs;
    setTransporter: (
        updater: (current: TransporterAttrs) => TransporterAttrs,
    ) => void;
    driver: DriverAttrs;
    setDriver: (updater: (current: DriverAttrs) => DriverAttrs) => void;
    /** Driver Type is chosen only where both types apply (OwnFleet); otherwise it is implied Temporary. */
    driverTypeSelectable?: boolean;
    /** Shared TDS engine preview owned by the page so the confirmation dialog can reuse it. */
    tdsPreview?: TransporterTdsPreview;
    tdsRefresh?: TdsRefreshInfo | null;
    refreshTdsUrl?: string | null;
    /** Existing party GST flag for edit mode display only. */
    partyGstApplicable?: boolean | null;
    /** Stored account number (masked) shown as a hint on edit. */
    maskedAccountNumber?: string | null;
};

type PermanentDriverKey =
    | 'joining_date'
    | 'aadhaar'
    | 'pan'
    | 'emergency_contact_name'
    | 'emergency_contact_mobile'
    | 'monthly_payment_base';

const PERMANENT_DRIVER_FIELDS: ReadonlyArray<
    readonly [PermanentDriverKey, string, 'date' | 'text']
> = [
    ['joining_date', 'Joining date', 'date'],
    ['aadhaar', 'Aadhaar', 'text'],
    ['pan', 'Driver PAN', 'text'],
    ['emergency_contact_name', 'Emergency contact name', 'text'],
    ['emergency_contact_mobile', 'Emergency contact mobile', 'text'],
    ['monthly_payment_base', 'Monthly payment base', 'text'],
];

function payeeRoleIndexes(
    selectedRoles: string[],
    roleIndex: Record<string, number>,
): number[] {
    return PAYEE_ROLES.filter((role) => selectedRoles.includes(role)).map(
        (role) => roleIndex[role],
    );
}

function roleHiddenInput(
    nativeForm: boolean,
    selectedRoles: string[],
    roleIndex: Record<string, number>,
    role: string,
) {
    if (!nativeForm || !selectedRoles.includes(role)) {
        return null;
    }

    return (
        <input
            type="hidden"
            name={`roles[${roleIndex[role]}][role]`}
            value={role}
        />
    );
}

export function PartyMasterFormFields({
    idPrefix = '',
    variant = 'page',
    nativeForm = true,
    errors,
    roleOptions,
    selectedRoles,
    onToggleRole,
    rolesLocked = false,
    basic,
    onBasicChange,
    stateId,
    cityId,
    state,
    city,
    onGeographyChange,
    canQuickCreateGeography,
    roleIndex,
    pan,
    setPan,
    transporter,
    setTransporter,
    driver,
    setDriver,
    driverTypeSelectable = true,
    tdsPreview,
    tdsRefresh = null,
    refreshTdsUrl = null,
    partyGstApplicable,
    maskedAccountNumber,
}: PartyMasterFormFieldsProps) {
    const model = derivePartyFieldModel(selectedRoles);
    const udyamLookupAvailable = useUlipFeature('udyam_lookup');
    const isSheet = variant === 'sheet';
    const sarathiLookupAvailable = useUlipFeature('sarathi_lookup');
    const showDriverLicenceLookup = model.needsDriver && sarathiLookupAvailable;
    const roleLabel = (role: string): string =>
        partyRoleDisplayLabel(
            role,
            roleOptions.find((o) => o.value === role)?.label ?? role,
        );

    const gstSelectValue =
        basic.is_gst_applicable !== ''
            ? basic.is_gst_applicable
            : partyGstApplicable === false
              ? '0'
              : partyGstApplicable === true
                ? '1'
                : '';

    const nameField = (
        <div className="space-y-2">
            <Label htmlFor={`${idPrefix}name`} required>
                {isSheet && model.driverOnly ? 'Driver Name' : 'Party Name'}
            </Label>
            <Input
                id={`${idPrefix}name`}
                name={nativeForm ? 'name' : undefined}
                required
                aria-invalid={errors.name ? true : undefined}
                value={basic.name}
                onChange={(event) =>
                    onBasicChange(nameChangePatch(basic, event.target.value))
                }
            />
            <InputError message={errors.name} />
        </div>
    );

    const shortNameField = (
        <div className="space-y-2">
            <Label htmlFor={`${idPrefix}short_name`}>
                {isSheet ? 'Short Name' : 'Party Short Name'}
            </Label>
            <Input
                id={`${idPrefix}short_name`}
                name={nativeForm ? 'short_name' : undefined}
                value={basic.short_name}
                aria-invalid={errors.short_name ? true : undefined}
                aria-describedby={`${idPrefix}short_name-hint`}
                onChange={(event) =>
                    onBasicChange({
                        short_name: event.target.value,
                    })
                }
            />
            <p
                id={`${idPrefix}short_name-hint`}
                className="text-xs text-muted-foreground"
            >
                {isSheet
                    ? 'Follows the name until changed. Used for search.'
                    : 'Follows the Party Name until you change it. Used for search; documents keep the full name.'}
            </p>
            <InputError message={errors.short_name} />
        </div>
    );

    const contactPersonField = model.showBusinessContact ? (
        <div className="space-y-2">
            <Label
                htmlFor={`${idPrefix}contact_person`}
                required={model.contactPersonRequired}
            >
                Contact person
            </Label>
            <Input
                id={`${idPrefix}contact_person`}
                name={nativeForm ? 'contact_person' : undefined}
                required={model.contactPersonRequired}
                aria-invalid={errors.contact_person ? true : undefined}
                value={basic.contact_person}
                onChange={(event) =>
                    onBasicChange({
                        contact_person: event.target.value,
                    })
                }
            />
            <InputError message={errors.contact_person} />
        </div>
    ) : null;

    const contactNumberField = (
        <div className="space-y-2">
            <Label
                htmlFor={`${idPrefix}contact_number`}
                required={model.contactNumberRequired}
            >
                {model.driverOnly ? 'Mobile number' : 'Contact number'}
            </Label>
            <MobileNumberInput
                id={`${idPrefix}contact_number`}
                name={nativeForm ? 'contact_number' : undefined}
                required={model.contactNumberRequired}
                aria-invalid={errors.contact_number ? true : undefined}
                value={basic.contact_number}
                onChange={(event) =>
                    onBasicChange({
                        contact_number: event.target.value,
                    })
                }
            />
            <InputError message={errors.contact_number} />
        </div>
    );

    const emailField = model.showBusinessContact ? (
        <div className="space-y-2">
            <Label htmlFor={`${idPrefix}email`}>Email</Label>
            <Input
                id={`${idPrefix}email`}
                name={nativeForm ? 'email' : undefined}
                type="email"
                aria-invalid={errors.email ? true : undefined}
                value={basic.email}
                onChange={(event) =>
                    onBasicChange({
                        email: event.target.value,
                    })
                }
            />
            <InputError message={errors.email} />
        </div>
    ) : null;

    const geographyFields = (
        <StateCityFields
            canQuickCreate={canQuickCreateGeography}
            stateId={stateId}
            cityId={cityId}
            stateName={state}
            cityName={city}
            required={model.stateCityRequired}
            stateError={errors.state_id ?? errors.state}
            cityError={errors.city_id ?? errors.city}
            onChange={onGeographyChange}
        />
    );

    const addressField = (
        <div className="col-span-full space-y-2">
            <Label htmlFor={`${idPrefix}address`}>Address</Label>
            <Input
                id={`${idPrefix}address`}
                name={nativeForm ? 'address' : undefined}
                value={basic.address}
                onChange={(event) =>
                    onBasicChange({ address: event.target.value })
                }
            />
        </div>
    );

    const driverTypeField = model.needsDriver ? (
        <>
            {driverTypeSelectable ? (
                <div className="space-y-2">
                    <Label htmlFor={`${idPrefix}driver_type`} required>
                        Driver type
                    </Label>
                    <select
                        id={`${idPrefix}driver_type`}
                        className={
                            isSheet
                                ? QUICK_ADD_SELECT_CLASS
                                : 'h-9 w-full rounded-md border border-input bg-background px-3 text-sm'
                        }
                        value={driver.driver_type}
                        required
                        onChange={(event) =>
                            setDriver((current) => ({
                                ...current,
                                driver_type: isDriverType(event.target.value)
                                    ? event.target.value
                                    : current.driver_type,
                            }))
                        }
                    >
                        {DRIVER_TYPE_OPTIONS.map((option) => (
                            <option key={option.value} value={option.value}>
                                {option.label}
                            </option>
                        ))}
                    </select>
                    <InputError
                        message={errors['roles.attributes.driver_type']}
                    />
                </div>
            ) : null}
            {nativeForm ? (
                <input
                    type="hidden"
                    name={`roles[${roleIndex.driver}][attributes][driver_type]`}
                    value={driver.driver_type}
                />
            ) : null}
        </>
    ) : null;

    const licenseNumberField = (
        <div className="space-y-2">
            <Label
                htmlFor={`${idPrefix}license_number`}
                required={driver.driver_type === 'permanent'}
            >
                License number
            </Label>
            <Input
                id={`${idPrefix}license_number`}
                required={driver.driver_type === 'permanent'}
                value={driver.license_number}
                onChange={(event) =>
                    setDriver((current) => ({
                        ...current,
                        license_number: event.target.value,
                    }))
                }
            />
            {nativeForm && driver.license_number !== '' ? (
                <input
                    type="hidden"
                    name={`roles[${roleIndex.driver}][attributes][license_number]`}
                    value={driver.license_number}
                />
            ) : null}
            <InputError message={errors['roles.attributes.license_number']} />
        </div>
    );

    const licenseExpiryField = (
        <div className="space-y-2">
            <Label htmlFor={`${idPrefix}license_expiry`}>License expiry</Label>
            <Input
                id={`${idPrefix}license_expiry`}
                type="date"
                value={driver.license_expiry}
                onChange={(event) =>
                    setDriver((current) => ({
                        ...current,
                        license_expiry: event.target.value,
                    }))
                }
            />
            {nativeForm && driver.license_expiry !== '' ? (
                <input
                    type="hidden"
                    name={`roles[${roleIndex.driver}][attributes][license_expiry]`}
                    value={driver.license_expiry}
                />
            ) : null}
        </div>
    );

    const isPermanentDriver = driver.driver_type === 'permanent';
    const permanentDriverField = (
        key: PermanentDriverKey,
        label: string,
        type: 'date' | 'text',
    ) => (
        <div key={key} className="space-y-2">
            <Label htmlFor={`${idPrefix}driver_${key}`}>{label}</Label>
            <Input
                id={`${idPrefix}driver_${key}`}
                type={type}
                value={driver[key]}
                onChange={(event) =>
                    setDriver((current) => ({
                        ...current,
                        [key]:
                            key === 'pan'
                                ? event.target.value.toUpperCase()
                                : event.target.value,
                    }))
                }
                className={key === 'pan' ? 'uppercase' : undefined}
            />
            {nativeForm && driver[key] !== '' ? (
                <input
                    type="hidden"
                    name={`roles[${roleIndex.driver}][attributes][${key}]`}
                    value={driver[key]}
                />
            ) : null}
        </div>
    );
    const permanentDriverFields = (keys: PermanentDriverKey[]) =>
        isPermanentDriver
            ? PERMANENT_DRIVER_FIELDS.filter(([key]) => keys.includes(key)).map(
                  ([key, label, type]) =>
                      permanentDriverField(key, label, type),
              )
            : null;

    const gstTaxFields = model.showGstBusinessTax ? (
        <>
            {model.showPartyPanField ? (
                <div className="space-y-2">
                    <Label htmlFor={`${idPrefix}pan`}>PAN</Label>
                    <Input
                        id={`${idPrefix}pan`}
                        name={nativeForm ? 'pan' : undefined}
                        aria-invalid={errors.pan ? true : undefined}
                        value={basic.pan}
                        onChange={(event) =>
                            onBasicChange({
                                pan: event.target.value.toUpperCase(),
                            })
                        }
                        className="uppercase"
                        maxLength={10}
                        autoComplete="off"
                    />
                    <InputError message={errors.pan} />
                </div>
            ) : null}
            <GstinLookup
                gstin={basic.gstin}
                profile="party"
                current={{
                    name: basic.name,
                    pan: basic.pan,
                    gstin: basic.gstin,
                    address: basic.address,
                    stateName: state,
                    cityName: city,
                    gstApplicable:
                        basic.is_gst_applicable === '1'
                            ? true
                            : basic.is_gst_applicable === '0'
                              ? false
                              : (partyGstApplicable ?? null),
                }}
                onApply={(applied) => {
                    onBasicChange({
                        ...(applied.name ? { name: applied.name } : {}),
                        ...(applied.pan ? { pan: applied.pan } : {}),
                        ...(applied.gstin ? { gstin: applied.gstin } : {}),
                        ...(applied.address
                            ? { address: applied.address }
                            : {}),
                        ...(applied.gstApplicable
                            ? { is_gst_applicable: '1' as const }
                            : {}),
                    });
                    if (applied.pan) {
                        setPan(applied.pan);
                    }
                    if (applied.stateId || applied.cityId) {
                        onGeographyChange({
                            state_id: applied.stateId ?? stateId,
                            city_id:
                                applied.cityId ??
                                (applied.stateId ? '' : cityId),
                            state: applied.stateName ?? state,
                            city:
                                applied.cityName ??
                                (applied.stateId ? '' : city),
                        });
                    }
                }}
            >
                <div className="space-y-2">
                    <Label htmlFor={`${idPrefix}gstin`}>GSTIN</Label>
                    <Input
                        id={`${idPrefix}gstin`}
                        name={nativeForm ? 'gstin' : undefined}
                        aria-invalid={errors.gstin ? true : undefined}
                        value={basic.gstin}
                        onChange={(event) =>
                            onBasicChange({
                                gstin: event.target.value.toUpperCase(),
                            })
                        }
                        className="uppercase"
                    />
                    <InputError message={errors.gstin} />
                </div>
            </GstinLookup>
            <div className="space-y-2">
                <Label htmlFor={`${idPrefix}is_gst_applicable`}>
                    GST applicable
                </Label>
                <select
                    id={`${idPrefix}is_gst_applicable`}
                    name={nativeForm ? 'is_gst_applicable' : undefined}
                    className={
                        isSheet
                            ? QUICK_ADD_SELECT_CLASS
                            : 'h-9 w-full rounded-md border border-input bg-background px-3 text-sm'
                    }
                    value={gstSelectValue}
                    onChange={(event) =>
                        onBasicChange({
                            is_gst_applicable: event.target
                                .value as PartyBasicValues['is_gst_applicable'],
                        })
                    }
                >
                    <option value="">Not specified</option>
                    <option value="1">Yes</option>
                    <option value="0">No</option>
                </select>
                <InputError message={errors.is_gst_applicable} />
            </div>
        </>
    ) : null;

    const udyamLookupFields =
        model.driverOnly || !udyamLookupAvailable ? null : (
            <UdyamLookup
                idPrefix={idPrefix}
                current={{
                    name: basic.name,
                    contactPerson: basic.contact_person,
                    email: basic.email,
                    address: basic.address,
                    stateName: state,
                    cityName: city,
                }}
                showContactPerson={model.showBusinessContact}
                showEmail={model.showBusinessContact}
                onApply={(applied) => {
                    onBasicChange({
                        ...(applied.name ? { name: applied.name } : {}),
                        ...(applied.contactPerson
                            ? { contact_person: applied.contactPerson }
                            : {}),
                        ...(applied.email ? { email: applied.email } : {}),
                        ...(applied.address
                            ? { address: applied.address }
                            : {}),
                    });
                    if (applied.stateId || applied.cityId) {
                        onGeographyChange({
                            state_id: applied.stateId ?? stateId,
                            city_id:
                                applied.cityId ??
                                (applied.stateId ? '' : cityId),
                            state: applied.stateName ?? state,
                            city:
                                applied.cityName ??
                                (applied.stateId ? '' : city),
                        });
                    }
                }}
            />
        );

    const tdsPanel = model.needsTransporter ? (
        <TransporterTdsPanel
            roleIndexes={payeeRoleIndexes(selectedRoles, roleIndex)}
            pan={pan}
            setPan={setPan}
            transporter={transporter}
            setTransporter={setTransporter}
            errors={errors}
            preview={tdsPreview}
            tdsRefresh={tdsRefresh}
            refreshTdsUrl={refreshTdsUrl}
            idPrefix={idPrefix}
            nativeForm={nativeForm}
            variant={variant}
        />
    ) : null;

    const bankFields = model.showBankDetails
        ? PARTY_BANK_FIELDS.map(([key, label]) => (
              <div key={key} className="space-y-2">
                  <Label htmlFor={`${idPrefix}${key}`}>{label}</Label>
                  <Input
                      id={`${idPrefix}${key}`}
                      name={nativeForm ? key : undefined}
                      value={basic[key]}
                      autoComplete="off"
                      inputMode={
                          key === 'bank_account_number' ? 'numeric' : undefined
                      }
                      placeholder={
                          key === 'bank_account_number' && maskedAccountNumber
                              ? `${maskedAccountNumber} (leave blank to keep)`
                              : undefined
                      }
                      className={key === 'bank_ifsc' ? 'uppercase' : undefined}
                      onChange={(event) =>
                          onBasicChange({
                              [key]:
                                  key === 'bank_ifsc'
                                      ? event.target.value.toUpperCase()
                                      : event.target.value,
                          })
                      }
                  />
                  <InputError message={errors[key]} />
              </div>
          ))
        : null;

    const roleErrors = (
        <>
            <InputError message={errors.roles} />
            <InputError
                message={errors['roles.attributes'] as string | undefined}
            />
        </>
    );

    const applyDrivingLicence = (values: DrivingLicenceAppliedValues): void => {
        if (values.name || values.address || values.mobile) {
            onBasicChange({
                ...(values.name ? nameChangePatch(basic, values.name) : {}),
                ...(values.address ? { address: values.address } : {}),
                ...(values.mobile ? { contact_number: values.mobile } : {}),
            });
        }
        if (values.stateId || values.cityId) {
            onGeographyChange({
                state_id: values.stateId ?? stateId,
                city_id: values.cityId ?? (values.stateId ? '' : cityId),
                state: values.stateName ?? state,
                city: values.cityName ?? (values.stateId ? '' : city),
            });
        }
        setDriver((current) => ({
            ...current,
            license_number: values.licenseNumber ?? current.license_number,
            license_expiry: values.licenseExpiry ?? current.license_expiry,
        }));
    };

    if (isSheet) {
        const roleField = (
            <div className="space-y-2">
                <Label id={`${idPrefix}role_label`}>Party Role</Label>
                <div
                    aria-labelledby={`${idPrefix}role_label`}
                    className="flex min-h-9 flex-wrap items-center gap-1.5"
                    data-testid="party-role-options"
                >
                    {selectedRoles.map((role) => (
                        <span
                            key={role}
                            className="rounded-md border border-primary bg-accent px-2.5 py-1 text-sm font-medium whitespace-nowrap text-accent-foreground"
                        >
                            {roleLabel(role)}
                        </span>
                    ))}
                </div>
                {roleErrors}
            </div>
        );
        const addressSection = (cols: 2 | 3) => (
            <QuickAddSection title="Address">
                <QuickAddGrid cols={cols}>
                    <div
                        className={
                            cols === 3
                                ? 'col-span-full @xl:col-span-2'
                                : 'col-span-full'
                        }
                    >
                        {geographyFields}
                    </div>
                    {addressField}
                </QuickAddGrid>
            </QuickAddSection>
        );
        const bankSection = bankFields ? (
            <QuickAddSection title="Bank Details">
                <QuickAddGrid cols={3}>{bankFields}</QuickAddGrid>
            </QuickAddSection>
        ) : null;

        if (model.driverOnly) {
            // Columns follow the visible field count so Temporary drivers get full rows.
            return (
                <div className="space-y-4">
                    {roleErrors}
                    <QuickAddSection title="Personal Information">
                        <QuickAddGrid cols={driverTypeSelectable ? 3 : 2}>
                            {nameField}
                            {shortNameField}
                            {driverTypeField}
                            {permanentDriverFields([
                                'joining_date',
                                'aadhaar',
                                'pan',
                                'monthly_payment_base',
                            ])}
                        </QuickAddGrid>
                    </QuickAddSection>
                    <QuickAddSection title="Contact Information">
                        <QuickAddGrid cols={isPermanentDriver ? 3 : 2}>
                            {contactNumberField}
                            {permanentDriverFields([
                                'emergency_contact_name',
                                'emergency_contact_mobile',
                            ])}
                        </QuickAddGrid>
                    </QuickAddSection>
                    <QuickAddSection title="Driving Licence">
                        {showDriverLicenceLookup ? (
                            <div className="space-y-3">
                                <DrivingLicenceLookup
                                    idPrefix={idPrefix}
                                    licenseNumber={driver.license_number}
                                    licenseExpiry={driver.license_expiry}
                                    driverName={basic.name}
                                    driverAddress={basic.address}
                                    driverMobile={basic.contact_number}
                                    stateName={state}
                                    cityName={city}
                                    required={
                                        driver.driver_type === 'permanent'
                                    }
                                    error={
                                        errors[
                                            'roles.attributes.license_number'
                                        ]
                                    }
                                    nativeForm={nativeForm}
                                    licenseFieldName={`roles[${roleIndex.driver}][attributes][license_number]`}
                                    onLicenseNumberChange={(value) =>
                                        setDriver((current) => ({
                                            ...current,
                                            license_number: value,
                                        }))
                                    }
                                    onApply={applyDrivingLicence}
                                />
                                <QuickAddGrid cols={2}>
                                    {licenseExpiryField}
                                </QuickAddGrid>
                            </div>
                        ) : (
                            <QuickAddGrid cols={2}>
                                {licenseNumberField}
                                {licenseExpiryField}
                            </QuickAddGrid>
                        )}
                    </QuickAddSection>
                    {addressSection(2)}
                    {bankSection}
                </div>
            );
        }

        return (
            <div className="space-y-4">
                {udyamLookupFields ? (
                    <QuickAddSection title="Udyam lookup">
                        {udyamLookupFields}
                    </QuickAddSection>
                ) : null}
                <QuickAddSection title="General Information">
                    <QuickAddGrid cols={3}>
                        {nameField}
                        {shortNameField}
                        {roleField}
                    </QuickAddGrid>
                </QuickAddSection>
                <QuickAddSection title="Contact Information">
                    <QuickAddGrid cols={3}>
                        {contactPersonField}
                        {contactNumberField}
                        {emailField}
                    </QuickAddGrid>
                </QuickAddSection>
                {addressSection(3)}
                {gstTaxFields || tdsPanel ? (
                    <QuickAddSection title="Tax and Compliance">
                        {gstTaxFields ? (
                            <QuickAddGrid cols={3}>{gstTaxFields}</QuickAddGrid>
                        ) : null}
                        {tdsPanel}
                    </QuickAddSection>
                ) : null}
                {model.needsDriver ? (
                    <QuickAddSection title="Driver Details">
                        <QuickAddGrid cols={3}>
                            {driverTypeField}
                            {licenseNumberField}
                            {licenseExpiryField}
                            {permanentDriverFields(
                                PERMANENT_DRIVER_FIELDS.map(([key]) => key),
                            )}
                        </QuickAddGrid>
                    </QuickAddSection>
                ) : null}
                {bankSection}
            </div>
        );
    }

    const sectionWrapper = (
        title: string,
        description: string,
        children: ReactNode,
    ) => (
        <AppFormCard>
            <AppFormSection title={title} description={description}>
                {children}
            </AppFormSection>
        </AppFormCard>
    );

    return (
        <div className="space-y-6">
            {sectionWrapper(
                'Roles',
                rolesLocked
                    ? 'Role is fixed for this quick add.'
                    : 'Select every capacity this party serves. Panels below unlock for the selected roles.',
                <>
                    {roleErrors}
                    {rolesLocked ? (
                        <div
                            className="flex flex-wrap gap-1.5 lg:flex-nowrap"
                            data-testid="party-role-options"
                        >
                            {selectedRoles.map((role) => (
                                <span
                                    key={role}
                                    className="shrink-0 rounded-md border border-primary bg-accent px-2.5 py-1.5 text-sm font-medium whitespace-nowrap text-accent-foreground"
                                >
                                    {roleLabel(role)}
                                </span>
                            ))}
                            {selectedRoles.map((role) =>
                                roleHiddenInput(
                                    nativeForm,
                                    selectedRoles,
                                    roleIndex,
                                    role,
                                ),
                            )}
                        </div>
                    ) : (
                        <div
                            className="flex w-full min-w-0 flex-wrap gap-1.5 lg:flex-nowrap"
                            role="group"
                            aria-label="Party roles"
                            data-testid="party-role-options"
                        >
                            {roleOptions.map((option) => {
                                const checked = selectedRoles.includes(
                                    option.value,
                                );

                                return (
                                    <button
                                        key={option.value}
                                        type="button"
                                        role="checkbox"
                                        aria-checked={checked}
                                        onClick={() =>
                                            onToggleRole?.(option.value)
                                        }
                                        className={cn(
                                            'shrink-0 rounded-md border px-2.5 py-1.5 text-left text-sm whitespace-nowrap transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                                            checked
                                                ? 'border-primary bg-accent text-accent-foreground shadow-xs'
                                                : 'border-border bg-background hover:border-primary/40',
                                        )}
                                    >
                                        <span className="font-medium">
                                            {partyRoleDisplayLabel(
                                                option.value,
                                                option.label,
                                            )}
                                        </span>
                                    </button>
                                );
                            })}
                        </div>
                    )}
                    {!rolesLocked
                        ? selectedRoles.map((role) =>
                              roleHiddenInput(
                                  nativeForm,
                                  selectedRoles,
                                  roleIndex,
                                  role,
                              ),
                          )
                        : null}
                </>,
            )}

            {showDriverLicenceLookup
                ? sectionWrapper(
                      'Driving licence',
                      'Verify the licence, then confirm the fetched details.',
                      <DrivingLicenceLookup
                          idPrefix={idPrefix}
                          licenseNumber={driver.license_number}
                          licenseExpiry={driver.license_expiry}
                          driverName={basic.name}
                          driverAddress={basic.address}
                          driverMobile={basic.contact_number}
                          stateName={state}
                          cityName={city}
                          required={driver.driver_type === 'permanent'}
                          error={errors['roles.attributes.license_number']}
                          nativeForm={nativeForm}
                          licenseFieldName={`roles[${roleIndex.driver}][attributes][license_number]`}
                          onLicenseNumberChange={(value) =>
                              setDriver((current) => ({
                                  ...current,
                                  license_number: value,
                              }))
                          }
                          onApply={applyDrivingLicence}
                      />,
                  )
                : null}
            {udyamLookupFields
                ? sectionWrapper(
                      'Udyam lookup',
                      'Fetch business details using the Udyam registration number.',
                      udyamLookupFields,
                  )
                : null}
            {sectionWrapper(
                'Basic information',
                model.driverOnly
                    ? 'Name and mobile used for dispatch.'
                    : 'Legal or trading identity and reachable contact.',
                <div className="space-y-4">
                    <AppFormGrid cols={2}>
                        {nameField}
                        {shortNameField}
                    </AppFormGrid>
                    <AppFormGrid cols={3}>
                        {contactPersonField}
                        {contactNumberField}
                        {emailField}
                    </AppFormGrid>
                </div>,
            )}

            {sectionWrapper(
                'Address',
                'Location used on LR and invoice documents.',
                <AppFormGrid cols={2}>
                    <div className="sm:col-span-2">{geographyFields}</div>
                    {addressField}
                </AppFormGrid>,
            )}

            {model.needsDriver
                ? sectionWrapper(
                      'Driver details',
                      'Shown when the driver role is selected.',
                      <AppFormGrid cols={2}>
                          {driverTypeField}
                          {showDriverLicenceLookup ? null : licenseNumberField}
                          {licenseExpiryField}
                          {permanentDriverFields(
                              PERMANENT_DRIVER_FIELDS.map(([key]) => key),
                          )}
                      </AppFormGrid>,
                  )
                : null}

            {model.showGstBusinessTax
                ? sectionWrapper(
                      'Business & tax',
                      'GST registration for customers and vendors.',
                      <AppFormGrid cols={3}>{gstTaxFields}</AppFormGrid>,
                  )
                : null}

            {tdsPanel ? <AppFormCard>{tdsPanel}</AppFormCard> : null}

            {bankFields
                ? sectionWrapper(
                      'Bank Details',
                      "The Party's beneficiary account for payouts and settlements. Optional.",
                      <AppFormGrid cols={3}>{bankFields}</AppFormGrid>,
                  )
                : null}
        </div>
    );
}
