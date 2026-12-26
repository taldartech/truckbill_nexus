import { Form, Head, Link, usePage } from '@inertiajs/react';
import { BranchContextEnterControl } from '@/components/workspace/branch-context-enter-control';
import { useMemo, useState } from 'react';
import OwnerBranchesController from '@/actions/App/Http/Controllers/Owner/OwnerBranchesController';
import { ownerCompanyBranchUpdate } from '@/lib/owner-explicit-routes';
import InputError from '@/components/input-error';
import { FormSection } from '@/components/form-section';
import { diffScalarFields } from '@/components/form-confirmation/diff';
import type { ConfirmationInfoItem } from '@/components/form-confirmation/confirmation-layout';
import type { ChangeReview } from '@/components/form-confirmation/types';
import {
    OwnerBranchDeactivateDialog,
    OwnerBranchEditConfirmationDialog,
    OwnerBranchReactivateDialog,
} from '@/components/owner/owner-branch-confirmation-dialogs';
import type { OwnerBranchMemberAccess } from '@/components/owner/owner-branch-confirmation-dialogs';
import { GstinLookup } from '@/components/gst/gstin-lookup';
import { StateCityFields } from '@/components/geography/state-city-fields';
import { readCanQuickCreateGeography } from '@/lib/geography-permissions';
import { OwnerPageHeader } from '@/components/owner/owner-page-header';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { MobileNumberInput } from '@/components/ui/mobile-number-input';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatDisplayDateSmart } from '@/lib/dates';
import { formatPercent } from '@/lib/display-format';

type GstRateOption = {
    id: string;
    label?: string;
    rate_percent: string;
};

type OwnerBranchesShowProps = {
    company: { id: string; name: string; status: string };
    ownerPanelScope?: string;
    canManage: boolean;
    canEnterBranch: boolean;
    canDeactivate: boolean;
    canReactivate: boolean;
    unresolved: {
        blocked: boolean;
        message: string | null;
        records: Array<{
            type: string;
            id: string;
            label: string;
            status: string;
            view_path: string | null;
        }>;
    };
    branch: {
        id: string;
        name: string;
        contact_number: string | null;
        use_company_logo?: boolean;
        has_logo?: boolean;
        logo_url?: string | null;
        company_logo_url?: string | null;
        is_head_office: boolean;
        address: string | null;
        state: string | null;
        state_id: string | null;
        city: string | null;
        city_id: string | null;
        pin: string | null;
        gst_mode: string;
        gst_registration_type: string | null;
        tax_liability: string | null;
        gstin: string | null;
        gst_rate_id: string | null;
        effective_gstin: string | null;
        status: string;
        created_at: string | null;
        updated_at: string | null;
        deactivated_at: string | null;
    };
    effective_gst: {
        mode: string;
        inherits_company: boolean;
        gst_registration_type: string | null;
        tax_liability: string | null;
        gstin: string | null;
        gst_rate_snapshot: {
            code?: string;
            name?: string;
            rate_percent?: string;
        } | null;
        supplier_state: string | null;
    };
    company_gst: {
        gst_registration_type: string | null;
        tax_liability: string | null;
        gstin: string | null;
        gst_rate_id: string | null;
    };
    gst_options: {
        registration_types: Array<{ value: string; label: string }>;
        tax_liabilities: Array<{ value: string; label: string }>;
        gst_rates: GstRateOption[];
    };
    existing_head_office: { id: string; name: string } | null;
    assignments: Array<{
        id: string;
        user: {
            id: number | null;
            name: string | null;
            email: string | null;
        };
    }>;
    roleAssignments: Array<{
        id: string;
        role: { id: string | null; name: string | null; slug: string | null };
        user: {
            id: number | null;
            name: string | null;
            email: string | null;
        };
    }>;
    audit: Array<{
        id: number;
        action: string;
        remark: string | null;
        created_at: string | null;
        actor_id: string | null;
    }>;
    links: {
        index: string;
        update: string;
        deactivate: string;
        reactivate: string;
        enter: string;
        users: string;
    };
};

type FlashPageProps = {
    flash?: { success?: string | null };
    errors?: Record<string, string>;
};

function formatTimestamp(value: string | null): string {
    return value ? formatDisplayDateSmart(value) : '—';
}

export default function OwnerBranchesShow({
    company,
    ownerPanelScope: _ownerPanelScope,
    canManage,
    canEnterBranch,
    canDeactivate,
    canReactivate,
    unresolved,
    branch,
    effective_gst,
    company_gst,
    gst_options,
    existing_head_office,
    assignments,
    roleAssignments,
    audit,
    links,
}: OwnerBranchesShowProps) {
    const page = usePage<FlashPageProps>();
    const { flash, errors } = page.props;
    const canQuickCreateGeography = readCanQuickCreateGeography(page.props);
    const [confirmDeactivate, setConfirmDeactivate] = useState(false);
    const [confirmReactivate, setConfirmReactivate] = useState(false);

    const [branchName, setBranchName] = useState(branch.name);
    const [contactNumber, setContactNumber] = useState(
        branch.contact_number ?? '',
    );
    const [useCompanyLogo, setUseCompanyLogo] = useState<boolean>(
        branch.use_company_logo ?? true,
    );
    const [isHeadOffice, setIsHeadOffice] = useState(
        branch.is_head_office ? '1' : '0',
    );
    const [address, setAddress] = useState(branch.address ?? '');
    const [stateId, setStateId] = useState(branch.state_id ?? '');
    const [cityId, setCityId] = useState(branch.city_id ?? '');
    const [state, setState] = useState(branch.state ?? '');
    const [city, setCity] = useState(branch.city ?? '');
    const [pin, setPin] = useState(branch.pin ?? '');
    const [inheritGst, setInheritGst] = useState(
        branch.gst_mode !== 'independent',
    );
    const [gstRegistrationType, setGstRegistrationType] = useState(
        branch.gst_registration_type ?? company_gst.gst_registration_type ?? '',
    );
    const [taxLiability, setTaxLiability] = useState(
        branch.tax_liability ?? company_gst.tax_liability ?? '',
    );
    const [gstin, setGstin] = useState(branch.gstin ?? company_gst.gstin ?? '');
    const [gstRateId, setGstRateId] = useState(
        branch.gst_rate_id ?? company_gst.gst_rate_id ?? '',
    );
    const [remark, setRemark] = useState('');
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [reviewChanges, setReviewChanges] = useState<ChangeReview[]>([]);
    const submitAllowed = useMemo(() => ({ current: false }), []);

    const locationLabel = [branch.city, branch.state]
        .map((part) => part?.trim() ?? '')
        .filter(Boolean)
        .join(', ');

    const branchIdentity: ConfirmationInfoItem[] = [
        { label: 'Company', value: company.name },
        { label: 'Branch', value: branch.name },
        { label: 'Location', value: locationLabel || '—' },
    ];

    const affectedMembers = useMemo<OwnerBranchMemberAccess[]>(() => {
        const members = new Map<string, OwnerBranchMemberAccess>();
        const memberFor = (user: {
            id: number | null;
            name: string | null;
            email: string | null;
        }): OwnerBranchMemberAccess => {
            const key = String(user.id ?? user.email);
            const member = members.get(key) ?? {
                key,
                name: user.name ?? user.email ?? '—',
                roles: [],
            };
            members.set(key, member);

            return member;
        };
        assignments.forEach((assignment) => memberFor(assignment.user));
        roleAssignments.forEach((assignment) =>
            memberFor(assignment.user).roles.push(
                assignment.role.name ?? 'Role',
            ),
        );

        return [...members.values()];
    }, [assignments, roleAssignments]);

    const openConfirmation = () => {
        const optionLabel = (
            options: Array<{ value: string; label: string }>,
            value: string | null,
        ): string =>
            options.find((option) => option.value === value)?.label ??
            value ??
            '';
        const rateLabel = (rateId: string | null): string => {
            const rate = gst_options.gst_rates.find(
                (option) => option.id === rateId,
            );

            return rate ? (rate.label ?? formatPercent(rate.rate_percent)) : '';
        };
        const gstSnapshot = (
            inherits: boolean,
            registration: string | null,
            liability: string | null,
            branchGstin: string | null,
            rateId: string | null,
        ) =>
            inherits
                ? {
                      registration: company_gst.gst_registration_type,
                      liability: company_gst.tax_liability,
                      gstin: company_gst.gstin,
                      rateId: company_gst.gst_rate_id,
                  }
                : {
                      registration,
                      liability,
                      gstin: branchGstin,
                      rateId,
                  };
        const snapshot = (values: {
            name: string;
            contact: string;
            headOffice: boolean;
            address: string;
            state: string;
            city: string;
            pin: string;
            inherits: boolean;
            registration: string | null;
            liability: string | null;
            gstin: string | null;
            rateId: string | null;
        }) => {
            const gst = gstSnapshot(
                values.inherits,
                values.registration,
                values.liability,
                values.gstin,
                values.rateId,
            );

            return {
                name: values.name,
                contact: values.contact,
                headOffice: values.headOffice ? 'Yes' : 'No',
                address: values.address,
                state: values.state,
                city: values.city,
                pin: values.pin,
                gstMode: values.inherits
                    ? 'Inherit from Company'
                    : 'Independent Branch GST',
                registration: optionLabel(
                    gst_options.registration_types,
                    gst.registration,
                ),
                liability: optionLabel(
                    gst_options.tax_liabilities,
                    gst.liability,
                ),
                gstin: gst.gstin ?? '',
                rate: rateLabel(gst.rateId),
            };
        };

        setReviewChanges(
            diffScalarFields(
                snapshot({
                    name: branch.name,
                    contact: branch.contact_number ?? '',
                    headOffice: branch.is_head_office,
                    address: branch.address ?? '',
                    state: branch.state ?? '',
                    city: branch.city ?? '',
                    pin: branch.pin ?? '',
                    inherits: branch.gst_mode !== 'independent',
                    registration: branch.gst_registration_type,
                    liability: branch.tax_liability,
                    gstin: branch.gstin,
                    rateId: branch.gst_rate_id,
                }),
                snapshot({
                    name: branchName,
                    contact: contactNumber,
                    headOffice: isHeadOffice === '1',
                    address,
                    state,
                    city,
                    pin,
                    inherits: inheritGst,
                    registration: gstRegistrationType,
                    liability: taxLiability,
                    gstin,
                    rateId: gstRateId,
                }),
                [
                    { key: 'name', label: 'Branch Name' },
                    { key: 'contact', label: 'Contact Number' },
                    { key: 'headOffice', label: 'Head Office' },
                    { key: 'address', label: 'Address' },
                    { key: 'state', label: 'State' },
                    { key: 'city', label: 'City' },
                    { key: 'pin', label: 'Pincode' },
                    { key: 'gstMode', label: 'GST Configuration' },
                    { key: 'registration', label: 'GST Registration Type' },
                    { key: 'liability', label: 'Tax Liability' },
                    { key: 'gstin', label: 'Effective GSTIN' },
                    { key: 'rate', label: 'GST Rate' },
                ],
            ),
        );
        setConfirmOpen(true);
    };

    return (
        <>
            <Head title={`${branch.name} · Branches`} />
            <OwnerPageHeader
                title={branch.name}
                badges={<WorkspaceStatusBadge status={branch.status} />}
            >
                {flash?.success ? (
                    <p
                        role="status"
                        className="rounded-xl border border-border bg-muted/40 px-4 py-3 text-sm"
                    >
                        {flash.success}
                    </p>
                ) : null}

                <div className="flex flex-wrap gap-2">
                    <Button variant="outline" asChild>
                        <Link href={links.index}>Back to branches</Link>
                    </Button>
                    <Button variant="outline" asChild>
                        <Link href={links.users}>Manage users</Link>
                    </Button>
                    {canEnterBranch ? (
                        <BranchContextEnterControl
                            company={company}
                            branch={branch}
                            redirect="/operations"
                            label={
                                branch.status === 'Deactivated'
                                    ? 'Resolve existing work'
                                    : 'Enter Branch Panel'
                            }
                            className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                        />
                    ) : null}
                </div>

                <FormSection
                    title="Branch detail"
                    description="Register snapshot — effective GST is resolved server-side for documents."
                    columns={3}
                >
                    <DetailItem label="Contact" value={branch.contact_number} />
                    <DetailItem
                        label="Head Office"
                        value={branch.is_head_office ? 'Yes' : 'No'}
                    />
                    <DetailItem
                        label="City / State"
                        value={locationLabel || '—'}
                    />
                    <DetailItem label="Pincode" value={branch.pin} />
                    <DetailItem
                        label="GST mode"
                        value={
                            branch.gst_mode === 'independent'
                                ? 'Independent'
                                : 'Inherit company'
                        }
                    />
                    <DetailItem
                        label="Effective GSTIN"
                        value={effective_gst.gstin ?? '—'}
                        mono
                    />
                    <DetailItem
                        label="GST scheme"
                        value={
                            effective_gst.tax_liability?.toUpperCase() ?? '—'
                        }
                    />
                    <DetailItem
                        label="Supplier state"
                        value={effective_gst.supplier_state ?? '—'}
                    />
                    <DetailItem
                        label="Created"
                        value={formatTimestamp(branch.created_at)}
                    />
                    {branch.address ? (
                        <div className="space-y-1 md:col-span-3">
                            <dt className="text-xs font-medium text-muted-foreground uppercase">
                                Address
                            </dt>
                            <dd className="text-sm whitespace-pre-wrap">
                                {branch.address}
                            </dd>
                        </div>
                    ) : null}
                </FormSection>

                {canManage ? (
                    <Form
                        id="owner-branch-edit-form"
                        {...OwnerBranchesController.update[
                            ownerCompanyBranchUpdate
                        ].form({
                            company: company.id,
                            branch: branch.id,
                        })}
                        className="space-y-6 rounded-xl border border-border p-4"
                        onBefore={() => {
                            if (!submitAllowed.current) {
                                openConfirmation();
                                return false;
                            }
                            submitAllowed.current = false;
                            return true;
                        }}
                        onSuccess={() => setConfirmOpen(false)}
                    >
                        {({ processing, errors: formErrors }) => (
                            <>
                                <div className="space-y-1">
                                    <h2 className="font-medium">Edit branch</h2>
                                    <p className="text-sm text-muted-foreground">
                                        Update identity, address, and GST mode.
                                        User assignments remain under Users.
                                    </p>
                                </div>

                                <FormSection title="Identity" columns={2}>
                                    <div className="space-y-2 sm:col-span-2">
                                        <Label htmlFor="edit-name" required>
                                            Branch name
                                        </Label>
                                        <Input
                                            id="edit-name"
                                            name="name"
                                            required
                                            maxLength={255}
                                            value={branchName}
                                            onChange={(event) =>
                                                setBranchName(
                                                    event.target.value,
                                                )
                                            }
                                        />
                                        <InputError
                                            message={
                                                formErrors.name ?? errors?.name
                                            }
                                        />
                                    </div>
                                    <div className="space-y-2">
                                        <Label htmlFor="contact_number">
                                            Contact number
                                        </Label>
                                        <MobileNumberInput
                                            id="contact_number"
                                            name="contact_number"
                                            placeholder="10-digit mobile"
                                            value={contactNumber}
                                            onChange={(event) =>
                                                setContactNumber(
                                                    event.target.value,
                                                )
                                            }
                                        />
                                        <InputError
                                            message={
                                                formErrors.contact_number ??
                                                errors?.contact_number
                                            }
                                        />
                                    </div>
                                    <div className="space-y-3 rounded-lg border border-border p-4 md:col-span-2">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div>
                                                <p className="text-sm font-medium">
                                                    Branch logo
                                                </p>
                                                <p className="text-xs text-muted-foreground">
                                                    Use the company logo or
                                                    upload a branch-specific
                                                    logo for printed documents.
                                                </p>
                                            </div>
                                            <label className="flex items-center gap-2 text-sm font-medium">
                                                <input
                                                    type="hidden"
                                                    name="use_company_logo"
                                                    value={
                                                        useCompanyLogo
                                                            ? '1'
                                                            : '0'
                                                    }
                                                />
                                                <input
                                                    type="checkbox"
                                                    checked={useCompanyLogo}
                                                    onChange={(event) =>
                                                        setUseCompanyLogo(
                                                            event.target
                                                                .checked,
                                                        )
                                                    }
                                                    className="rounded border-input"
                                                />
                                                Same as company logo
                                            </label>
                                        </div>

                                        {useCompanyLogo ? (
                                            branch.company_logo_url ? (
                                                <div className="space-y-1.5">
                                                    <p className="text-xs font-medium text-muted-foreground">
                                                        Using company logo
                                                    </p>
                                                    <div className="inline-block rounded-md border border-border bg-background p-2">
                                                        <img
                                                            src={
                                                                branch.company_logo_url
                                                            }
                                                            alt="Company logo"
                                                            className="max-h-16 object-contain"
                                                        />
                                                    </div>
                                                </div>
                                            ) : (
                                                <p className="text-xs text-muted-foreground">
                                                    No company logo configured.
                                                </p>
                                            )
                                        ) : (
                                            <div className="grid gap-4 sm:grid-cols-2">
                                                <div className="space-y-2">
                                                    <Label htmlFor="branch_logo_file">
                                                        Branch logo (PNG, JPG,
                                                        WEBP)
                                                    </Label>
                                                    <Input
                                                        id="branch_logo_file"
                                                        name="logo_file"
                                                        type="file"
                                                        accept="image/png,image/jpeg,image/webp"
                                                    />
                                                    <InputError
                                                        message={
                                                            formErrors.logo_file ??
                                                            errors?.logo_file
                                                        }
                                                    />
                                                </div>
                                                {branch.has_logo &&
                                                branch.logo_url ? (
                                                    <div className="space-y-2">
                                                        <p className="text-xs font-medium text-muted-foreground">
                                                            Current branch logo
                                                        </p>
                                                        <div className="rounded-md border border-border bg-background p-2">
                                                            <img
                                                                src={
                                                                    branch.logo_url
                                                                }
                                                                alt="Branch logo"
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
                                        )}
                                    </div>
                                    <div className="space-y-2">
                                        <Label htmlFor="head_office" required>
                                            Head Office
                                        </Label>
                                        <select
                                            id="head_office"
                                            name="is_head_office"
                                            className="flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                                            value={isHeadOffice}
                                            onChange={(event) =>
                                                setIsHeadOffice(
                                                    event.target.value,
                                                )
                                            }
                                            required
                                        >
                                            <option value="0">No</option>
                                            <option
                                                value="1"
                                                disabled={
                                                    existing_head_office !==
                                                    null
                                                }
                                            >
                                                Yes
                                            </option>
                                        </select>
                                        {existing_head_office ? (
                                            <p className="text-xs text-amber-700">
                                                Existing Head Office:{' '}
                                                {existing_head_office.name}
                                            </p>
                                        ) : null}
                                    </div>
                                </FormSection>

                                <FormSection title="Address" columns={2}>
                                    <div className="space-y-2 sm:col-span-2">
                                        <Label htmlFor="address">Address</Label>
                                        <textarea
                                            id="address"
                                            name="address"
                                            rows={3}
                                            className="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm"
                                            value={address}
                                            onChange={(event) =>
                                                setAddress(event.target.value)
                                            }
                                        />
                                    </div>
                                    <div className="sm:col-span-2">
                                        <StateCityFields
                                            canQuickCreate={
                                                canQuickCreateGeography
                                            }
                                            stateId={stateId}
                                            cityId={cityId}
                                            stateName={state}
                                            cityName={city}
                                            stateError={
                                                formErrors.state_id ??
                                                errors?.state_id
                                            }
                                            cityError={
                                                formErrors.city_id ??
                                                errors?.city_id
                                            }
                                            onChange={(next) => {
                                                setStateId(next.state_id);
                                                setCityId(next.city_id);
                                                setState(next.state);
                                                setCity(next.city);
                                            }}
                                        />
                                    </div>
                                    <div className="space-y-2">
                                        <Label htmlFor="pin">Pincode</Label>
                                        <Input
                                            id="pin"
                                            name="pin"
                                            value={pin}
                                            onChange={(event) =>
                                                setPin(event.target.value)
                                            }
                                        />
                                    </div>
                                </FormSection>

                                <FormSection
                                    title="GST configuration"
                                    columns={1}
                                >
                                    <label className="flex items-center gap-2 text-sm font-medium">
                                        <input
                                            type="checkbox"
                                            checked={inheritGst}
                                            onChange={(event) =>
                                                setInheritGst(
                                                    event.target.checked,
                                                )
                                            }
                                        />
                                        Inherit GST from Company
                                    </label>
                                    <input
                                        type="hidden"
                                        name="gst_mode"
                                        value={
                                            inheritGst
                                                ? 'inherit_company'
                                                : 'independent'
                                        }
                                    />
                                    {inheritGst ? (
                                        <dl className="grid gap-2 text-sm sm:grid-cols-2">
                                            <div>
                                                <dt className="text-xs text-muted-foreground">
                                                    GSTIN
                                                </dt>
                                                <dd>
                                                    {company_gst.gstin ?? '—'}
                                                </dd>
                                            </div>
                                            <div>
                                                <dt className="text-xs text-muted-foreground">
                                                    Scheme
                                                </dt>
                                                <dd>
                                                    {company_gst.tax_liability?.toUpperCase() ??
                                                        '—'}
                                                </dd>
                                            </div>
                                        </dl>
                                    ) : (
                                        <div className="grid gap-3 sm:grid-cols-2">
                                            <div className="space-y-2">
                                                <Label
                                                    htmlFor="gst_registration_type"
                                                    required
                                                >
                                                    GST registration type
                                                </Label>
                                                <select
                                                    id="gst_registration_type"
                                                    name="gst_registration_type"
                                                    className="flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                                                    value={gstRegistrationType}
                                                    onChange={(event) =>
                                                        setGstRegistrationType(
                                                            event.target.value,
                                                        )
                                                    }
                                                    required
                                                >
                                                    <option value="">
                                                        Select…
                                                    </option>
                                                    {gst_options.registration_types.map(
                                                        (option) => (
                                                            <option
                                                                key={
                                                                    option.value
                                                                }
                                                                value={
                                                                    option.value
                                                                }
                                                            >
                                                                {option.label}
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                            </div>
                                            <div className="space-y-2">
                                                <Label
                                                    htmlFor="tax_liability"
                                                    required
                                                >
                                                    GST scheme
                                                </Label>
                                                <select
                                                    id="tax_liability"
                                                    name="tax_liability"
                                                    className="flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                                                    value={taxLiability}
                                                    onChange={(event) =>
                                                        setTaxLiability(
                                                            event.target.value,
                                                        )
                                                    }
                                                    required
                                                >
                                                    <option value="">
                                                        Select…
                                                    </option>
                                                    {gst_options.tax_liabilities.map(
                                                        (option) => (
                                                            <option
                                                                key={
                                                                    option.value
                                                                }
                                                                value={
                                                                    option.value
                                                                }
                                                            >
                                                                {option.label}
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                            </div>
                                            <div className="space-y-2">
                                                <Label htmlFor="gstin">
                                                    GST number
                                                </Label>
                                                <GstinLookup
                                                    gstin={gstin}
                                                    companyId={company.id}
                                                    profile="branch"
                                                    current={{
                                                        gstin,
                                                        gstRegistrationType,
                                                    }}
                                                    onApply={(applied) => {
                                                        if (applied.gstin) {
                                                            setGstin(
                                                                applied.gstin,
                                                            );
                                                        }
                                                        if (
                                                            applied.gstRegistrationType
                                                        ) {
                                                            setGstRegistrationType(
                                                                applied.gstRegistrationType,
                                                            );
                                                        }
                                                    }}
                                                >
                                                    <Input
                                                        id="gstin"
                                                        name="gstin"
                                                        value={gstin}
                                                        onChange={(event) =>
                                                            setGstin(
                                                                event.target.value.toUpperCase(),
                                                            )
                                                        }
                                                        maxLength={15}
                                                    />
                                                </GstinLookup>
                                            </div>
                                            <div className="space-y-2">
                                                <Label htmlFor="gst_rate_id">
                                                    GST rate
                                                </Label>
                                                <select
                                                    id="gst_rate_id"
                                                    name="gst_rate_id"
                                                    className="flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                                                    value={gstRateId}
                                                    onChange={(event) =>
                                                        setGstRateId(
                                                            event.target.value,
                                                        )
                                                    }
                                                >
                                                    <option value="">
                                                        Select…
                                                    </option>
                                                    {gst_options.gst_rates.map(
                                                        (rate) => (
                                                            <option
                                                                key={rate.id}
                                                                value={rate.id}
                                                            >
                                                                {rate.label ??
                                                                    formatPercent(
                                                                        rate.rate_percent,
                                                                    )}
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                            </div>
                                        </div>
                                    )}
                                </FormSection>

                                <div className="space-y-2">
                                    <Label htmlFor="edit-remark" required>
                                        Remark
                                    </Label>
                                    <Input
                                        id="edit-remark"
                                        name="remark"
                                        required
                                        maxLength={1000}
                                        value={remark}
                                        onChange={(event) =>
                                            setRemark(event.target.value)
                                        }
                                        placeholder="Reason for this update"
                                    />
                                    <InputError
                                        message={
                                            formErrors.remark ?? errors?.remark
                                        }
                                    />
                                </div>

                                <Button
                                    type="submit"
                                    disabled={processing}
                                    className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                                >
                                    Save changes
                                </Button>

                                <OwnerBranchEditConfirmationDialog
                                    open={confirmOpen}
                                    onOpenChange={setConfirmOpen}
                                    branch={branchIdentity}
                                    changes={reviewChanges}
                                    remark={remark}
                                    processing={processing}
                                    errors={Object.values(formErrors)}
                                    onConfirm={() => {
                                        submitAllowed.current = true;
                                        const form = document.getElementById(
                                            'owner-branch-edit-form',
                                        ) as HTMLFormElement | null;
                                        form?.requestSubmit();
                                    }}
                                />
                            </>
                        )}
                    </Form>
                ) : null}

                <FormSection title="Assigned members" columns={1}>
                    {assignments.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No explicit branch assignments (Owner access is
                            automatic).
                        </p>
                    ) : (
                        <ul className="space-y-2" role="list">
                            {assignments.map((assignment) => (
                                <li key={assignment.id} className="text-sm">
                                    {assignment.user.name} (
                                    {assignment.user.email})
                                </li>
                            ))}
                        </ul>
                    )}
                </FormSection>

                <FormSection title="Active roles" columns={1}>
                    {roleAssignments.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No active Customer roles on this branch.
                        </p>
                    ) : (
                        <ul className="space-y-2" role="list">
                            {roleAssignments.map((assignment) => (
                                <li key={assignment.id} className="text-sm">
                                    {assignment.user.name} —{' '}
                                    {assignment.role.name}
                                </li>
                            ))}
                        </ul>
                    )}
                </FormSection>

                <FormSection title="Audit history" columns={1}>
                    {audit.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No audit entries for this branch yet.
                        </p>
                    ) : (
                        <ul className="space-y-2" role="list">
                            {audit.map((entry) => (
                                <li
                                    key={entry.id}
                                    className="rounded-lg border border-border px-3 py-2 text-sm"
                                >
                                    <div className="font-medium">
                                        {entry.action}
                                    </div>
                                    <div className="text-muted-foreground">
                                        {entry.remark ?? '—'}
                                    </div>
                                    <div className="text-xs text-muted-foreground">
                                        {formatTimestamp(entry.created_at)}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </FormSection>

                {unresolved.blocked ? (
                    <FormSection
                        title="Unresolved transactions"
                        description="Complete, cancel, or delete these records using existing branch rules before deactivating this branch."
                        columns={1}
                    >
                        {unresolved.message ? (
                            <p
                                role="status"
                                className="rounded-lg border border-border bg-muted/40 px-3 py-2 text-sm"
                            >
                                {unresolved.message}
                            </p>
                        ) : null}
                        <ul className="space-y-2" role="list">
                            {unresolved.records.map((record) => (
                                <li
                                    key={`${record.type}-${record.id}`}
                                    className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border px-3 py-2 text-sm"
                                >
                                    <div>
                                        <div className="font-medium">
                                            {record.label}
                                        </div>
                                        <div className="text-muted-foreground">
                                            {record.status}
                                        </div>
                                    </div>
                                    {canEnterBranch && record.view_path ? (
                                        <BranchContextEnterControl
                                            company={company}
                                            branch={branch}
                                            redirect={record.view_path}
                                            label="View"
                                            buttonVariant="outline"
                                        />
                                    ) : null}
                                </li>
                            ))}
                        </ul>
                    </FormSection>
                ) : null}

                {canDeactivate ? (
                    <FormSection
                        title="Deactivate branch"
                        description="Soft deactivation with audit trail. The last active branch cannot be deactivated. Unresolved operational work must be completed or cancelled first."
                        columns={1}
                    >
                        {unresolved.blocked ? (
                            <p className="text-sm text-muted-foreground">
                                {unresolved.message}
                            </p>
                        ) : (
                            <div>
                                <Button
                                    type="button"
                                    variant="destructive"
                                    onClick={() => setConfirmDeactivate(true)}
                                >
                                    Deactivate…
                                </Button>
                            </div>
                        )}
                        <OwnerBranchDeactivateDialog
                            open={confirmDeactivate}
                            onOpenChange={setConfirmDeactivate}
                            url={links.deactivate}
                            branch={branchIdentity}
                            affectedMembers={affectedMembers}
                        />
                    </FormSection>
                ) : null}

                {canReactivate ? (
                    <FormSection
                        title="Reactivate branch"
                        description="Reactivation resumes branch operations subject to subscription capacity. It is not a restore of a deleted branch."
                        columns={1}
                    >
                        <div>
                            <Button
                                type="button"
                                onClick={() => setConfirmReactivate(true)}
                            >
                                Reactivate…
                            </Button>
                        </div>
                        <OwnerBranchReactivateDialog
                            open={confirmReactivate}
                            onOpenChange={setConfirmReactivate}
                            url={links.reactivate}
                            branch={branchIdentity}
                        />
                    </FormSection>
                ) : null}
            </OwnerPageHeader>
        </>
    );
}

function DetailItem({
    label,
    value,
    mono = false,
}: {
    label: string;
    value: string | null | undefined;
    mono?: boolean;
}) {
    return (
        <div className="space-y-1">
            <dt className="text-xs font-medium text-muted-foreground uppercase">
                {label}
            </dt>
            <dd className={`text-sm ${mono ? 'font-mono text-xs' : ''}`}>
                {value?.trim() ? value : '—'}
            </dd>
        </div>
    );
}
