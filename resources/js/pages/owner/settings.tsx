import { Form, Head, Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import OwnerSettingsController from '@/actions/App/Http/Controllers/Owner/OwnerSettingsController';
import { ownerCompanySettingsUpdate } from '@/lib/owner-explicit-routes';
import {
    AppFormCard,
    AppFormGrid,
    AppFormSection,
} from '@/components/app-form-page';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { MobileNumberInput } from '@/components/ui/mobile-number-input';
import { GstinLookup } from '@/components/gst/gstin-lookup';
import {
    UdyamLookup,
    type UdyamAppliedValues,
} from '@/components/udyam/udyam-lookup';
import { StateCityFields } from '@/components/geography/state-city-fields';
import { readCanQuickCreateGeography } from '@/lib/geography-permissions';
import { CompanyOwnerPageShell } from '@/components/owner/owner-page-header';
import { formatPercent } from '@/lib/display-format';

type DeferredSection = {
    key: string;
    title: string;
    message: string;
};

type Option = { value: string; label: string };
type GstRateOption = {
    id: string;
    label?: string;
    rate_percent: string;
};

type OwnerSettingsProps = {
    company: {
        id: string;
        name: string;
        status: string;
        pan: string | null;
        registered_address: string | null;
        state: string | null;
        city: string | null;
        state_id?: string | null;
        city_id?: string | null;
        pin: string | null;
        contact_person: string | null;
        mobile: string | null;
        email: string | null;
        gst_registration_type: string | null;
        tax_liability: string | null;
        gstin: string | null;
        gst_rate_id: string | null;
        data_visibility: string | null;
        timezone: string;
        logo_url?: string | null;
        has_logo?: boolean;
        signature_url?: string | null;
        has_signature?: boolean;
        owner: { id: number; name: string; email: string } | null;
        updated_at: string | null;
    };
    gstRates: GstRateOption[];
    options: {
        gst_registration_types: Option[];
        tax_liabilities: Option[];
        data_visibilities: Option[];
    };
    ownerPanelScope: string;
    canEditProfile: boolean;
    gstSchemeLocked?: boolean;
    gstSchemeLockReason?: string;
    gstRegistrationUpgradeAllowed?: boolean;
    gstRegistrationUpgradeReason?: string;
    deferredSections: DeferredSection[];
    links: {
        dashboard: string;
        update: string;
        signature?: string;
        logo?: string;
        document_number_configuration?: string;
        print_configuration?: string;
    };
};

type FlashPageProps = {
    flash?: { success?: string | null };
};

export default function OwnerSettings({
    company,
    gstRates,
    options,
    ownerPanelScope,
    canEditProfile,
    gstSchemeLocked = false,
    gstSchemeLockReason = 'Cannot change GST scheme. Invoices have been created for the current financial year.',
    gstRegistrationUpgradeAllowed = false,
    gstRegistrationUpgradeReason = 'This company is GST Unregistered. You may register for GST now. The update applies to future invoices only.',
    deferredSections,
    links,
}: OwnerSettingsProps) {
    const page = usePage<FlashPageProps>();
    const { flash } = page.props;
    const canQuickCreateGeography = readCanQuickCreateGeography(page.props);
    const [gstType, setGstType] = useState(
        company.gst_registration_type ?? 'regular',
    );
    const [stateId, setStateId] = useState(company.state_id ?? '');
    const [cityId, setCityId] = useState(company.city_id ?? '');
    const [stateName, setStateName] = useState(company.state ?? '');
    const [cityName, setCityName] = useState(company.city ?? '');
    const [companyName, setCompanyName] = useState(company.name);
    const [pan, setPan] = useState(company.pan ?? '');
    const [registeredAddress, setRegisteredAddress] = useState(
        company.registered_address ?? '',
    );
    const [pin, setPin] = useState(company.pin ?? '');
    const [contactPerson, setContactPerson] = useState(
        company.contact_person ?? '',
    );
    const [email, setEmail] = useState(company.email ?? '');
    const [gstin, setGstin] = useState(company.gstin ?? '');
    const needsGstin = gstType !== 'unregistered';

    function applyUdyam(applied: UdyamAppliedValues): void {
        if (applied.name) {
            setCompanyName(applied.name);
        }
        if (applied.contactPerson) {
            setContactPerson(applied.contactPerson);
        }
        if (applied.email) {
            setEmail(applied.email);
        }
        if (applied.address) {
            setRegisteredAddress(applied.address);
        }
        if (applied.pincode) {
            setPin(applied.pincode);
        }
        if (applied.stateId) {
            setStateId(applied.stateId);
            setStateName(applied.stateName ?? '');
            setCityId(applied.cityId ?? '');
            setCityName(applied.cityName ?? '');
        } else if (applied.cityId) {
            setCityId(applied.cityId);
            setCityName(applied.cityName ?? '');
        }
    }

    return (
        <>
            <Head title={`Settings · ${company.name}`} />
            <CompanyOwnerPageShell
                company={company}
                ownerPanelScope={ownerPanelScope}
                section="Company settings"
                width="full"
            >
                {flash?.success ? (
                    <p
                        role="status"
                        className="rounded-xl border border-border bg-muted/40 px-4 py-3 text-sm"
                    >
                        {flash.success}
                    </p>
                ) : null}

                <div className="flex flex-wrap items-center gap-x-6 gap-y-1 rounded-xl border border-border bg-muted/30 px-4 py-3 text-sm">
                    <span className="text-muted-foreground">Owner</span>
                    <span className="font-medium">
                        {company.owner
                            ? `${company.owner.name} (${company.owner.email})`
                            : '—'}
                    </span>
                </div>

                <AppFormCard>
                    <AppFormSection title="Company profile">
                        {canEditProfile ? (
                            <Form
                                {...OwnerSettingsController.update[
                                    ownerCompanySettingsUpdate
                                ].form({ company: company.id })}
                                options={{ preserveScroll: true }}
                                className="space-y-6"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <UdyamLookup
                                            current={{
                                                name: companyName,
                                                contactPerson,
                                                email,
                                                address: registeredAddress,
                                                pincode: pin,
                                                stateName,
                                                cityName,
                                            }}
                                            showPincode
                                            onApply={applyUdyam}
                                        />
                                        <AppFormGrid cols={3}>
                                            <Field
                                                id="name"
                                                label="Company name"
                                                name="name"
                                                value={companyName}
                                                onChange={setCompanyName}
                                                error={errors.name}
                                                required
                                            />
                                            <Field
                                                id="pan"
                                                label="PAN"
                                                name="pan"
                                                value={pan}
                                                onChange={setPan}
                                                error={errors.pan}
                                                required
                                                maxLength={10}
                                            />
                                            <Field
                                                id="pin"
                                                label="PIN"
                                                name="pin"
                                                value={pin}
                                                onChange={setPin}
                                                error={errors.pin}
                                                required
                                                maxLength={6}
                                            />
                                            <div className="space-y-2 md:col-span-3">
                                                <Label
                                                    htmlFor="registered_address"
                                                    required
                                                >
                                                    Registered address
                                                </Label>
                                                <textarea
                                                    id="registered_address"
                                                    name="registered_address"
                                                    required
                                                    rows={3}
                                                    value={registeredAddress}
                                                    onChange={(event) =>
                                                        setRegisteredAddress(
                                                            event.target.value,
                                                        )
                                                    }
                                                    className="flex w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs"
                                                />
                                                <InputError
                                                    message={
                                                        errors.registered_address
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
                                                    stateName={stateName}
                                                    cityName={cityName}
                                                    stateError={
                                                        errors.state_id ??
                                                        errors.state
                                                    }
                                                    cityError={
                                                        errors.city_id ??
                                                        errors.city
                                                    }
                                                    onChange={(next) => {
                                                        setStateId(
                                                            next.state_id,
                                                        );
                                                        setCityId(next.city_id);
                                                        setStateName(
                                                            next.state,
                                                        );
                                                        setCityName(next.city);
                                                    }}
                                                />
                                            </div>
                                            <Field
                                                id="contact_person"
                                                label="Contact person"
                                                name="contact_person"
                                                value={contactPerson}
                                                onChange={setContactPerson}
                                                error={errors.contact_person}
                                            />
                                            <div className="space-y-2">
                                                <Label
                                                    htmlFor="mobile"
                                                    required
                                                >
                                                    Mobile
                                                </Label>
                                                <MobileNumberInput
                                                    id="mobile"
                                                    name="mobile"
                                                    required
                                                    defaultValue={
                                                        company.mobile ?? ''
                                                    }
                                                    aria-invalid={
                                                        Boolean(
                                                            errors.mobile,
                                                        ) || undefined
                                                    }
                                                />
                                                <InputError
                                                    message={errors.mobile}
                                                />
                                            </div>
                                            <Field
                                                id="email"
                                                label="Email"
                                                name="email"
                                                type="email"
                                                value={email}
                                                onChange={setEmail}
                                                error={errors.email}
                                            />
                                        </AppFormGrid>

                                        <AppFormSection title="GST & visibility">
                                            {gstSchemeLocked ? (
                                                <p
                                                    role="note"
                                                    className="mb-3 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200"
                                                >
                                                    {gstSchemeLockReason}
                                                </p>
                                            ) : null}
                                            {gstRegistrationUpgradeAllowed ? (
                                                <p
                                                    role="note"
                                                    className="mb-3 rounded-lg border border-sky-300 bg-sky-50 px-3 py-2 text-xs text-sky-900 dark:border-sky-800 dark:bg-sky-950/40 dark:text-sky-200"
                                                >
                                                    {
                                                        gstRegistrationUpgradeReason
                                                    }
                                                </p>
                                            ) : null}
                                            <AppFormGrid cols={4}>
                                                <SelectField
                                                    id="gst_registration_type"
                                                    label="GST registration type"
                                                    name={
                                                        gstSchemeLocked
                                                            ? 'gst_registration_type_display'
                                                            : 'gst_registration_type'
                                                    }
                                                    value={gstType}
                                                    options={
                                                        options.gst_registration_types
                                                    }
                                                    onChange={setGstType}
                                                    error={
                                                        errors.gst_registration_type
                                                    }
                                                    disabled={gstSchemeLocked}
                                                    required
                                                />
                                                {gstSchemeLocked ? (
                                                    <input
                                                        type="hidden"
                                                        name="gst_registration_type"
                                                        value={
                                                            company.gst_registration_type ??
                                                            'regular'
                                                        }
                                                    />
                                                ) : null}
                                                <SelectField
                                                    id="tax_liability"
                                                    label="Tax liability"
                                                    name={
                                                        gstSchemeLocked
                                                            ? 'tax_liability_display'
                                                            : 'tax_liability'
                                                    }
                                                    defaultValue={
                                                        company.tax_liability ??
                                                        'fcm'
                                                    }
                                                    options={
                                                        options.tax_liabilities
                                                    }
                                                    error={errors.tax_liability}
                                                    disabled={gstSchemeLocked}
                                                    required
                                                />
                                                {gstSchemeLocked ? (
                                                    <input
                                                        type="hidden"
                                                        name="tax_liability"
                                                        value={
                                                            company.tax_liability ??
                                                            'fcm'
                                                        }
                                                    />
                                                ) : null}
                                                {needsGstin ? (
                                                    <GstinLookup
                                                        gstin={gstin}
                                                        companyId={company.id}
                                                        profile="company"
                                                        allowRegistrationType={
                                                            !gstSchemeLocked
                                                        }
                                                        current={{
                                                            name: companyName,
                                                            pan,
                                                            gstin,
                                                            address:
                                                                registeredAddress,
                                                            stateName,
                                                            cityName,
                                                            pincode: pin,
                                                            gstRegistrationType:
                                                                gstType,
                                                        }}
                                                        onApply={(applied) => {
                                                            if (applied.name) {
                                                                setCompanyName(
                                                                    applied.name,
                                                                );
                                                            }
                                                            if (applied.pan) {
                                                                setPan(
                                                                    applied.pan,
                                                                );
                                                            }
                                                            if (applied.gstin) {
                                                                setGstin(
                                                                    applied.gstin,
                                                                );
                                                            }
                                                            if (
                                                                applied.address
                                                            ) {
                                                                setRegisteredAddress(
                                                                    applied.address,
                                                                );
                                                            }
                                                            if (
                                                                applied.pincode
                                                            ) {
                                                                setPin(
                                                                    applied.pincode,
                                                                );
                                                            }
                                                            if (
                                                                applied.gstRegistrationType &&
                                                                !gstSchemeLocked
                                                            ) {
                                                                setGstType(
                                                                    applied.gstRegistrationType,
                                                                );
                                                            }
                                                            if (
                                                                applied.stateId
                                                            ) {
                                                                setStateId(
                                                                    applied.stateId,
                                                                );
                                                                setStateName(
                                                                    applied.stateName ??
                                                                        '',
                                                                );
                                                                setCityId(
                                                                    applied.cityId ??
                                                                        '',
                                                                );
                                                                setCityName(
                                                                    applied.cityName ??
                                                                        '',
                                                                );
                                                            } else if (
                                                                applied.cityId
                                                            ) {
                                                                setCityId(
                                                                    applied.cityId,
                                                                );
                                                                setCityName(
                                                                    applied.cityName ??
                                                                        '',
                                                                );
                                                            }
                                                        }}
                                                    >
                                                        <Field
                                                            id="gstin"
                                                            label="GSTIN"
                                                            name="gstin"
                                                            value={gstin}
                                                            onChange={setGstin}
                                                            error={errors.gstin}
                                                            required
                                                            maxLength={15}
                                                        />
                                                    </GstinLookup>
                                                ) : null}
                                                {needsGstin ? (
                                                    <div className="space-y-2">
                                                        <Label
                                                            htmlFor="gst_rate_id"
                                                            required
                                                        >
                                                            GST rate
                                                        </Label>
                                                        <select
                                                            id="gst_rate_id"
                                                            name="gst_rate_id"
                                                            required
                                                            className="flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs"
                                                            defaultValue={
                                                                company.gst_rate_id ??
                                                                gstRates[0]
                                                                    ?.id ??
                                                                ''
                                                            }
                                                        >
                                                            {gstRates.map(
                                                                (rate) => (
                                                                    <option
                                                                        key={
                                                                            rate.id
                                                                        }
                                                                        value={
                                                                            rate.id
                                                                        }
                                                                    >
                                                                        {rate.label ??
                                                                            formatPercent(
                                                                                rate.rate_percent,
                                                                            )}
                                                                    </option>
                                                                ),
                                                            )}
                                                        </select>
                                                        <InputError
                                                            message={
                                                                errors.gst_rate_id
                                                            }
                                                        />
                                                    </div>
                                                ) : null}
                                                <SelectField
                                                    id="data_visibility"
                                                    label="Data visibility"
                                                    name="data_visibility"
                                                    defaultValue={
                                                        company.data_visibility ??
                                                        'shared_data'
                                                    }
                                                    options={
                                                        options.data_visibilities
                                                    }
                                                    error={
                                                        errors.data_visibility
                                                    }
                                                    required
                                                />
                                            </AppFormGrid>
                                        </AppFormSection>

                                        <AppFormSection
                                            title="Company logo"
                                            description="Optional company logo shown on printed documents and PDFs when enabled in Print Configuration."
                                        >
                                            <div className="grid max-w-xl gap-4 sm:grid-cols-2">
                                                <div className="space-y-2">
                                                    <Label htmlFor="logo_file">
                                                        Logo image (PNG, JPG,
                                                        WEBP)
                                                    </Label>
                                                    <Input
                                                        id="logo_file"
                                                        name="logo_file"
                                                        type="file"
                                                        accept="image/png,image/jpeg,image/webp"
                                                    />
                                                    <InputError
                                                        message={
                                                            errors.logo_file
                                                        }
                                                    />
                                                </div>
                                                {company.logo_url ? (
                                                    <div className="space-y-2">
                                                        <p className="text-xs font-medium text-muted-foreground">
                                                            Current logo
                                                        </p>
                                                        <div className="rounded-md border border-border bg-background p-2">
                                                            <img
                                                                src={
                                                                    company.logo_url
                                                                }
                                                                alt="Company logo"
                                                                className="max-h-16 object-contain"
                                                            />
                                                        </div>
                                                        <label className="flex items-center gap-2 text-xs">
                                                            <input
                                                                type="checkbox"
                                                                name="remove_logo"
                                                                value="1"
                                                                className="rounded border-input"
                                                            />
                                                            Remove current logo
                                                        </label>
                                                    </div>
                                                ) : null}
                                            </div>
                                        </AppFormSection>

                                        <AppFormSection
                                            title="Digital signature"
                                            description="Optional signature image shown on printed Lorry Receipts and invoices when configured."
                                        >
                                            <div className="grid max-w-xl gap-4 sm:grid-cols-2">
                                                <div className="space-y-2">
                                                    <Label htmlFor="signature_file">
                                                        Signature image (PNG,
                                                        JPG, WEBP)
                                                    </Label>
                                                    <Input
                                                        id="signature_file"
                                                        name="signature_file"
                                                        type="file"
                                                        accept="image/png,image/jpeg,image/webp"
                                                    />
                                                    <InputError
                                                        message={
                                                            errors.signature_file
                                                        }
                                                    />
                                                </div>
                                                {company.signature_url ? (
                                                    <div className="space-y-2">
                                                        <p className="text-xs font-medium text-muted-foreground">
                                                            Current signature
                                                        </p>
                                                        <div className="rounded-md border border-border bg-background p-2">
                                                            <img
                                                                src={
                                                                    company.signature_url
                                                                }
                                                                alt="Company digital signature"
                                                                className="max-h-16 object-contain"
                                                            />
                                                        </div>
                                                        <label className="flex items-center gap-2 text-xs">
                                                            <input
                                                                type="checkbox"
                                                                name="remove_signature"
                                                                value="1"
                                                                className="rounded border-input"
                                                            />
                                                            Remove current
                                                            signature
                                                        </label>
                                                    </div>
                                                ) : null}
                                            </div>
                                        </AppFormSection>

                                        <input
                                            type="hidden"
                                            name="timezone"
                                            value={company.timezone}
                                        />
                                        <div className="max-w-xl space-y-2">
                                            <Label htmlFor="remark" required>
                                                Remark
                                            </Label>
                                            <Input
                                                id="remark"
                                                name="remark"
                                                required
                                                maxLength={1000}
                                                placeholder="Reason for this change"
                                            />
                                            <InputError
                                                message={errors.remark}
                                            />
                                        </div>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                            data-test="update-company-profile"
                                        >
                                            Save profile
                                        </Button>
                                    </>
                                )}
                            </Form>
                        ) : (
                            <p className="text-sm text-muted-foreground">
                                Profile editing is read-only while the company
                                is deactivated.
                            </p>
                        )}
                    </AppFormSection>
                </AppFormCard>

                {deferredSections.length > 0 ? (
                    <section className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        {deferredSections.map((section) => (
                            <div
                                key={section.key}
                                className="rounded-xl border border-dashed border-border p-4"
                            >
                                <h2 className="font-medium">{section.title}</h2>
                                <p className="mt-2 text-sm text-muted-foreground">
                                    {section.message}
                                </p>
                            </div>
                        ))}
                    </section>
                ) : null}

                {links.document_number_configuration ? (
                    <div>
                        <Button asChild variant="secondary">
                            <Link href={links.document_number_configuration}>
                                Document Number Configuration
                            </Link>
                        </Button>
                    </div>
                ) : null}

                {links.print_configuration ? (
                    <div>
                        <Button asChild variant="secondary">
                            <Link href={links.print_configuration}>
                                Print Configurations · Invoice Terms &
                                Conditions
                            </Link>
                        </Button>
                    </div>
                ) : null}

                <div>
                    <Button asChild variant="secondary">
                        <Link href={links.dashboard}>Back to Owner Panel</Link>
                    </Button>
                </div>
            </CompanyOwnerPageShell>
        </>
    );
}

function Field({
    id,
    label,
    name,
    error,
    type = 'text',
    required = false,
    defaultValue,
    value,
    onChange,
    maxLength,
}: {
    id: string;
    label: string;
    name: string;
    error?: string;
    type?: string;
    required?: boolean;
    defaultValue?: string;
    value?: string;
    onChange?: (value: string) => void;
    maxLength?: number;
}) {
    return (
        <div className="space-y-2">
            <Label htmlFor={id} required={required}>
                {label}
            </Label>
            <Input
                id={id}
                name={name}
                type={type}
                required={required}
                defaultValue={value === undefined ? defaultValue : undefined}
                value={value}
                onChange={
                    onChange
                        ? (event) => onChange(event.target.value)
                        : undefined
                }
                maxLength={maxLength}
            />
            <InputError message={error} />
        </div>
    );
}

function SelectField({
    id,
    label,
    name,
    options,
    error,
    defaultValue,
    value,
    onChange,
    disabled = false,
    required = false,
}: {
    id: string;
    label: string;
    name: string;
    options: Option[];
    error?: string;
    defaultValue?: string;
    value?: string;
    onChange?: (value: string) => void;
    disabled?: boolean;
    required?: boolean;
}) {
    return (
        <div className="space-y-2">
            <Label htmlFor={id} required={required}>
                {label}
            </Label>
            <select
                id={id}
                name={name}
                required={required}
                disabled={disabled}
                className="flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs disabled:cursor-not-allowed disabled:opacity-60"
                defaultValue={value === undefined ? defaultValue : undefined}
                value={value}
                onChange={
                    onChange
                        ? (event) => onChange(event.target.value)
                        : undefined
                }
            >
                {options.map((option) => (
                    <option key={option.value} value={option.value}>
                        {option.label}
                    </option>
                ))}
            </select>
            <InputError message={error} />
        </div>
    );
}
