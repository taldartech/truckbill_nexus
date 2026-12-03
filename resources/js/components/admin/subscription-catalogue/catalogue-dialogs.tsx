import { useForm, usePage } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { ChangeComparisonTable } from '@/components/form-confirmation/change-comparison-table';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import { FinancialValue } from '@/components/form-confirmation/confirmation-financials';
import {
    ConfirmationEditRemark,
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationNotice,
} from '@/components/form-confirmation/confirmation-layout';
import type { ChangeReview } from '@/components/form-confirmation/types';
import { errorMessages } from '@/components/form-confirmation/use-confirmation-visit';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatQuantity } from '@/lib/display-format';
import { formatInr } from '@/lib/money';
import type {
    AddonRow,
    BillingPeriodRow,
    ModuleOption,
    PlanRow,
} from './types';

export type CatalogueEditTarget =
    | { kind: 'plan'; row: PlanRow; module: ModuleOption }
    | { kind: 'new-plan'; module: ModuleOption }
    | { kind: 'addon'; row: AddonRow }
    | { kind: 'new-addon' };

type ItemFormData = {
    catalogue_version_id: string;
    module: string;
    code: string;
    name: string;
    annual_price: string;
    capacity_units: string;
    credit_units_per_unit: string;
    storage_gb_per_unit: string;
    addon_type: string;
    parent_mode: string;
    required_parent_modules: string[];
    required_parent_addon_codes: string[];
    charge_type: string;
    unit_label: string;
    description: string;
    is_quantifiable: boolean;
    min_quantity: string;
    max_quantity: string;
    quantity_increment: string;
    available_on_new_purchase: boolean;
    available_on_renewal: boolean;
    is_active: boolean;
    remark: string;
};

export function CatalogueItemDialog({
    target,
    catalogueId,
    allAddons,
    storePlanUrl,
    storeAddonUrl,
    onClose,
}: {
    target: CatalogueEditTarget;
    catalogueId: string | null;
    allAddons: AddonRow[];
    storePlanUrl: string | null;
    storeAddonUrl: string | null;
    onClose: () => void;
}) {
    const isCreate = target.kind === 'new-plan' || target.kind === 'new-addon';
    const isAddon = target.kind === 'addon' || target.kind === 'new-addon';

    const initial: ItemFormData = {
        catalogue_version_id: catalogueId ?? '',
        module:
            target.kind === 'plan' || target.kind === 'new-plan'
                ? target.module.value
                : '',
        code: target.kind === 'addon' ? target.row.code : '',
        name: isCreate ? '' : target.row.name,
        annual_price: isCreate ? '' : target.row.annual_price,
        capacity_units:
            target.kind === 'plan' ? String(target.row.capacity_units) : '0',
        credit_units_per_unit:
            target.kind === 'addon' && target.row.credit_units_per_unit
                ? String(target.row.credit_units_per_unit)
                : '',
        storage_gb_per_unit:
            target.kind === 'addon' && target.row.storage_gb_per_unit
                ? String(target.row.storage_gb_per_unit)
                : '',
        addon_type: target.kind === 'addon' ? target.row.addon_type : 'feature',
        parent_mode: target.kind === 'addon' ? target.row.parent_mode : 'none',
        required_parent_modules:
            target.kind === 'addon' ? target.row.required_parent_modules : [],
        required_parent_addon_codes:
            target.kind === 'addon'
                ? target.row.required_parent_addon_codes
                : [],
        charge_type:
            target.kind === 'addon' ? target.row.charge_type : 'recurring',
        unit_label:
            target.kind === 'addon' ? (target.row.unit_label ?? '') : '',
        description:
            target.kind === 'addon' ? (target.row.description ?? '') : '',
        is_quantifiable:
            target.kind === 'addon' ? target.row.is_quantifiable : false,
        min_quantity:
            target.kind === 'addon' ? String(target.row.min_quantity) : '1',
        max_quantity:
            target.kind === 'addon' && target.row.max_quantity !== null
                ? String(target.row.max_quantity)
                : '',
        quantity_increment:
            target.kind === 'addon'
                ? String(target.row.quantity_increment)
                : '1',
        available_on_new_purchase:
            target.kind === 'addon'
                ? target.row.available_on_new_purchase
                : true,
        available_on_renewal:
            target.kind === 'addon' ? target.row.available_on_renewal : true,
        is_active: isCreate ? true : target.row.is_active,
        remark: '',
    };

    const form = useForm<ItemFormData>(initial);
    const catalogueError = usePage<{ errors?: Record<string, string> }>().props
        .errors?.catalogue;
    const [step, setStep] = useState<'edit' | 'review'>('edit');

    const changes = useMemo<ChangeReview[]>(() => {
        if (isCreate) {
            return [];
        }
        const labels: [keyof ItemFormData, string][] = [
            ['name', 'Name'],
            ['annual_price', 'Annual Price'],
            ['capacity_units', 'Included Capacity'],
            ['credit_units_per_unit', 'Credits per Pack'],
            ['storage_gb_per_unit', 'Storage per Pack (GB)'],
            ['addon_type', 'Add-on Type'],
            ['parent_mode', 'Parent Requirement Mode'],
            ['required_parent_modules', 'Required Parent Modules'],
            ['required_parent_addon_codes', 'Required Parent Add-ons'],
            ['charge_type', 'Charge Type'],
            ['is_quantifiable', 'Quantifiable'],
            ['min_quantity', 'Min Quantity'],
            ['max_quantity', 'Max Quantity'],
            ['quantity_increment', 'Quantity Step'],
            ['available_on_new_purchase', 'New Purchase Eligible'],
            ['available_on_renewal', 'Renewal Eligible'],
            ['is_active', 'Availability'],
        ];

        return labels
            .filter(([key]) => {
                const a = initial[key];
                const b = form.data[key];
                if (Array.isArray(a) && Array.isArray(b)) {
                    return a.join(',') !== b.join(',');
                }

                return String(a) !== String(b);
            })
            .map(([key, label]) => ({
                label,
                previous: displayValue(key, initial[key]),
                next: displayValue(key, form.data[key]),
                changeType: 'modified' as const,
            }));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [form.data]);

    const title =
        target.kind === 'new-plan'
            ? `Add ${target.module.label} Plan`
            : target.kind === 'new-addon'
              ? 'Add Subscription Add-on'
              : `Edit ${target.row.name}`;

    const submitUrl =
        target.kind === 'new-plan'
            ? storePlanUrl
            : target.kind === 'new-addon'
              ? storeAddonUrl
              : target.row.update_url;

    const submit = () => {
        if (!submitUrl) {
            return;
        }
        form.transform((data) => ({
            ...data,
            max_quantity: data.max_quantity.trim()
                ? Number(data.max_quantity)
                : null,
            min_quantity: Number(data.min_quantity || 1),
            quantity_increment: Number(data.quantity_increment || 1),
            credit_units_per_unit: data.credit_units_per_unit.trim()
                ? Number(data.credit_units_per_unit)
                : undefined,
            storage_gb_per_unit: data.storage_gb_per_unit.trim()
                ? Number(data.storage_gb_per_unit)
                : undefined,
        }));
        const options = { preserveScroll: true, onSuccess: onClose };
        if (isCreate) {
            form.post(submitUrl, options);
        } else {
            form.put(submitUrl, options);
        }
    };

    const showCapacity = !isAddon;
    const capacityLabel =
        target.kind === 'plan' || target.kind === 'new-plan'
            ? `Included ${target.module.capacity_label}`
            : '';

    const itemLabel = isAddon ? 'Add-on' : 'Plan';
    const reviewErrors = [
        ...(catalogueError ? [catalogueError] : []),
        ...errorMessages(form.errors),
    ];

    const toggleArrayField = (
        field: 'required_parent_modules' | 'required_parent_addon_codes',
        val: string,
    ) => {
        const current = form.data[field];
        form.setData(
            field,
            current.includes(val)
                ? current.filter((x) => x !== val)
                : [...current, val],
        );
    };

    const otherAddons = allAddons.filter(
        (a) => target.kind !== 'addon' || a.code !== target.row.code,
    );

    return (
        <>
            <Dialog
                open={step === 'edit'}
                onOpenChange={(open) => !open && onClose()}
            >
                <DialogContent className="max-h-[90vh] max-w-2xl overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>{title}</DialogTitle>
                        <DialogDescription>
                            {isCreate
                                ? 'Created within the inspected catalogue version.'
                                : 'Changes apply to future quotes and renewals only.'}
                        </DialogDescription>
                    </DialogHeader>

                    {catalogueError ? (
                        <p role="alert" className="text-sm text-destructive">
                            {catalogueError}
                        </p>
                    ) : null}

                    <form
                        id="catalogue-item-form"
                        className="grid gap-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            setStep('review');
                        }}
                    >
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label htmlFor="item_name" required>
                                    Name
                                </Label>
                                <Input
                                    id="item_name"
                                    name="name"
                                    required
                                    value={form.data.name}
                                    onChange={(e) =>
                                        form.setData('name', e.target.value)
                                    }
                                    aria-invalid={
                                        form.errors.name ? true : undefined
                                    }
                                />
                                <InputError message={form.errors.name} />
                            </div>

                            {target.kind === 'new-addon' ? (
                                <div className="space-y-1.5">
                                    <Label htmlFor="item_code">
                                        Code (auto if blank)
                                    </Label>
                                    <Input
                                        id="item_code"
                                        value={form.data.code}
                                        onChange={(e) =>
                                            form.setData('code', e.target.value)
                                        }
                                        placeholder="e.g. gps_live_tracking"
                                    />
                                    <InputError message={form.errors.code} />
                                </div>
                            ) : null}

                            <div className="space-y-1.5">
                                <Label htmlFor="item_annual_price" required>
                                    Annual Price (₹)
                                </Label>
                                <Input
                                    id="item_annual_price"
                                    name="annual_price"
                                    type="number"
                                    min="1"
                                    step="0.01"
                                    required
                                    value={form.data.annual_price}
                                    onChange={(e) =>
                                        form.setData(
                                            'annual_price',
                                            e.target.value,
                                        )
                                    }
                                    aria-invalid={
                                        form.errors.annual_price
                                            ? true
                                            : undefined
                                    }
                                />
                                <InputError
                                    message={form.errors.annual_price}
                                />
                            </div>

                            {showCapacity ? (
                                <div className="space-y-1.5">
                                    <Label htmlFor="item_capacity" required>
                                        {capacityLabel}
                                    </Label>
                                    <Input
                                        id="item_capacity"
                                        name="capacity_units"
                                        type="number"
                                        min="0"
                                        required
                                        value={form.data.capacity_units}
                                        onChange={(e) =>
                                            form.setData(
                                                'capacity_units',
                                                e.target.value,
                                            )
                                        }
                                    />
                                    <InputError
                                        message={form.errors.capacity_units}
                                    />
                                </div>
                            ) : null}
                        </div>

                        {isAddon ? (
                            <div className="space-y-4 rounded-lg border border-border bg-muted/20 p-3">
                                <p className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                    Dependency & Quantity Rules
                                </p>
                                <div className="grid gap-3 sm:grid-cols-3">
                                    <div className="space-y-1.5">
                                        <Label htmlFor="addon_type">Type</Label>
                                        <select
                                            id="addon_type"
                                            value={form.data.addon_type}
                                            onChange={(e) =>
                                                form.setData(
                                                    'addon_type',
                                                    e.target.value,
                                                )
                                            }
                                            className="flex h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                        >
                                            <option value="feature">
                                                Feature
                                            </option>
                                            <option value="capacity">
                                                Capacity
                                            </option>
                                            <option value="credit">
                                                Credit Pack
                                            </option>
                                            <option value="storage">
                                                Storage
                                            </option>
                                        </select>
                                    </div>
                                    <div className="space-y-1.5">
                                        <Label htmlFor="charge_type">
                                            Charge Type
                                        </Label>
                                        <select
                                            id="charge_type"
                                            value={form.data.charge_type}
                                            onChange={(e) =>
                                                form.setData(
                                                    'charge_type',
                                                    e.target.value,
                                                )
                                            }
                                            className="flex h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                        >
                                            <option value="recurring">
                                                Recurring
                                            </option>
                                            <option value="usage_pack">
                                                Usage Pack
                                            </option>
                                            <option value="one_time">
                                                One-Time
                                            </option>
                                        </select>
                                    </div>
                                    <div className="space-y-1.5">
                                        <Label htmlFor="parent_mode">
                                            Parent Dependency
                                        </Label>
                                        <select
                                            id="parent_mode"
                                            value={form.data.parent_mode}
                                            onChange={(e) =>
                                                form.setData(
                                                    'parent_mode',
                                                    e.target.value,
                                                )
                                            }
                                            className="flex h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                        >
                                            <option value="none">
                                                Independent / Global
                                            </option>
                                            <option value="single">
                                                Single Module
                                            </option>
                                            <option value="any_of">
                                                Any Selected Module
                                            </option>
                                            <option value="all_of">
                                                All Selected Modules
                                            </option>
                                            <option value="parent_addon">
                                                Depends on Parent Add-on
                                            </option>
                                        </select>
                                        <InputError
                                            message={form.errors.parent_mode}
                                        />
                                    </div>
                                </div>

                                {['single', 'any_of', 'all_of'].includes(
                                    form.data.parent_mode,
                                ) ? (
                                    <div className="space-y-1.5">
                                        <Label>Required Parent Modules</Label>
                                        <div className="flex flex-wrap gap-3 text-sm">
                                            {[
                                                {
                                                    v: 'broker',
                                                    l: 'Broker',
                                                },
                                                {
                                                    v: 'ownfleet',
                                                    l: 'OwnFleet',
                                                },
                                                {
                                                    v: 'partload',
                                                    l: 'Partload',
                                                },
                                            ].map((m) => (
                                                <label
                                                    key={m.v}
                                                    className="flex items-center gap-1.5"
                                                >
                                                    <input
                                                        type="checkbox"
                                                        checked={form.data.required_parent_modules.includes(
                                                            m.v,
                                                        )}
                                                        onChange={() =>
                                                            toggleArrayField(
                                                                'required_parent_modules',
                                                                m.v,
                                                            )
                                                        }
                                                    />
                                                    {m.l}
                                                </label>
                                            ))}
                                        </div>
                                        <InputError
                                            message={
                                                form.errors
                                                    .required_parent_modules
                                            }
                                        />
                                    </div>
                                ) : null}

                                {form.data.parent_mode === 'parent_addon' &&
                                otherAddons.length > 0 ? (
                                    <div className="space-y-1.5">
                                        <Label>Required Parent Add-ons</Label>
                                        <div className="grid max-h-28 grid-cols-2 gap-1.5 overflow-y-auto rounded border border-border bg-background p-2 text-xs">
                                            {otherAddons.map((a) => (
                                                <label
                                                    key={a.code}
                                                    className="flex items-center gap-1.5"
                                                >
                                                    <input
                                                        type="checkbox"
                                                        checked={form.data.required_parent_addon_codes.includes(
                                                            a.code,
                                                        )}
                                                        onChange={() =>
                                                            toggleArrayField(
                                                                'required_parent_addon_codes',
                                                                a.code,
                                                            )
                                                        }
                                                    />
                                                    {a.name}
                                                </label>
                                            ))}
                                        </div>
                                        <InputError
                                            message={
                                                form.errors
                                                    .required_parent_addon_codes
                                            }
                                        />
                                    </div>
                                ) : null}

                                <div className="grid gap-3 sm:grid-cols-3">
                                    <label className="flex items-center gap-2 text-sm">
                                        <input
                                            type="checkbox"
                                            checked={form.data.is_quantifiable}
                                            onChange={(e) =>
                                                form.setData(
                                                    'is_quantifiable',
                                                    e.target.checked,
                                                )
                                            }
                                        />
                                        Quantifiable
                                    </label>
                                    <label className="flex items-center gap-2 text-sm">
                                        <input
                                            type="checkbox"
                                            checked={
                                                form.data
                                                    .available_on_new_purchase
                                            }
                                            onChange={(e) =>
                                                form.setData(
                                                    'available_on_new_purchase',
                                                    e.target.checked,
                                                )
                                            }
                                        />
                                        New Purchase
                                    </label>
                                    <label className="flex items-center gap-2 text-sm">
                                        <input
                                            type="checkbox"
                                            checked={
                                                form.data.available_on_renewal
                                            }
                                            onChange={(e) =>
                                                form.setData(
                                                    'available_on_renewal',
                                                    e.target.checked,
                                                )
                                            }
                                        />
                                        Renewal
                                    </label>
                                </div>

                                {form.data.is_quantifiable ? (
                                    <div className="grid gap-3 sm:grid-cols-4">
                                        <div className="space-y-1">
                                            <Label htmlFor="unit_label">
                                                Unit Label
                                            </Label>
                                            <Input
                                                id="unit_label"
                                                value={form.data.unit_label}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'unit_label',
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="branch / yr"
                                            />
                                        </div>
                                        <div className="space-y-1">
                                            <Label htmlFor="min_qty">Min</Label>
                                            <Input
                                                id="min_qty"
                                                type="number"
                                                min="1"
                                                value={form.data.min_quantity}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'min_quantity',
                                                        e.target.value,
                                                    )
                                                }
                                            />
                                        </div>
                                        <div className="space-y-1">
                                            <Label htmlFor="max_qty">Max</Label>
                                            <Input
                                                id="max_qty"
                                                type="number"
                                                min="1"
                                                value={form.data.max_quantity}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'max_quantity',
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="No limit"
                                            />
                                        </div>
                                        <div className="space-y-1">
                                            <Label htmlFor="step_qty">
                                                Step
                                            </Label>
                                            <Input
                                                id="step_qty"
                                                type="number"
                                                min="1"
                                                value={
                                                    form.data.quantity_increment
                                                }
                                                onChange={(e) =>
                                                    form.setData(
                                                        'quantity_increment',
                                                        e.target.value,
                                                    )
                                                }
                                            />
                                        </div>
                                    </div>
                                ) : null}

                                {target.kind === 'addon' &&
                                target.row.credit_units_per_unit ? (
                                    <div className="space-y-1.5">
                                        <Label htmlFor="item_credits" required>
                                            Credits per Pack
                                        </Label>
                                        <Input
                                            id="item_credits"
                                            name="credit_units_per_unit"
                                            type="number"
                                            min="1"
                                            required
                                            value={
                                                form.data.credit_units_per_unit
                                            }
                                            onChange={(e) =>
                                                form.setData(
                                                    'credit_units_per_unit',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                        <InputError
                                            message={
                                                form.errors
                                                    .credit_units_per_unit
                                            }
                                        />
                                    </div>
                                ) : null}

                                {target.kind === 'addon' &&
                                target.row.storage_gb_per_unit ? (
                                    <div className="space-y-1.5">
                                        <Label htmlFor="item_storage" required>
                                            Storage per Pack (GB)
                                        </Label>
                                        <Input
                                            id="item_storage"
                                            name="storage_gb_per_unit"
                                            type="number"
                                            min="1"
                                            required
                                            value={
                                                form.data.storage_gb_per_unit
                                            }
                                            onChange={(e) =>
                                                form.setData(
                                                    'storage_gb_per_unit',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                        <InputError
                                            message={
                                                form.errors.storage_gb_per_unit
                                            }
                                        />
                                    </div>
                                ) : null}
                            </div>
                        ) : null}

                        {!isCreate ? (
                            <>
                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        name="is_active"
                                        checked={form.data.is_active}
                                        onChange={(e) =>
                                            form.setData(
                                                'is_active',
                                                e.target.checked,
                                            )
                                        }
                                        className="size-4 rounded border border-input"
                                    />
                                    Available for new purchases
                                </label>
                                <div className="space-y-1.5">
                                    <Label htmlFor="item_remark" required>
                                        Edit Remark
                                    </Label>
                                    <Input
                                        id="item_remark"
                                        name="remark"
                                        required
                                        value={form.data.remark}
                                        onChange={(e) =>
                                            form.setData(
                                                'remark',
                                                e.target.value,
                                            )
                                        }
                                        aria-invalid={
                                            form.errors.remark
                                                ? true
                                                : undefined
                                        }
                                    />
                                    <InputError message={form.errors.remark} />
                                </div>
                            </>
                        ) : (
                            <div className="space-y-1.5">
                                <Label htmlFor="item_remark">
                                    Creation Remark
                                </Label>
                                <Input
                                    id="item_remark"
                                    name="remark"
                                    value={form.data.remark}
                                    onChange={(e) =>
                                        form.setData('remark', e.target.value)
                                    }
                                    placeholder="Audit reason for adding item"
                                />
                            </div>
                        )}
                    </form>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            form="catalogue-item-form"
                            disabled={form.processing}
                        >
                            {isCreate
                                ? target.kind === 'new-addon'
                                    ? 'Review & Create Add-on'
                                    : 'Create Plan'
                                : 'Review changes'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <ConfirmationDialog
                open={step === 'review'}
                onOpenChange={(open) => !open && setStep('edit')}
                tone={isCreate ? 'create' : 'update'}
                size="medium"
                title={
                    target.kind === 'new-plan'
                        ? `Confirm New ${target.module.label} Plan`
                        : target.kind === 'new-addon'
                          ? 'Confirm New Add-on'
                          : `Confirm ${itemLabel} Update`
                }
                description={isCreate ? undefined : target.row.name}
                processing={form.processing}
                confirmDisabled={!isCreate && changes.length === 0}
                error={
                    reviewErrors.length > 0 ? (
                        <ConfirmationErrorSummary
                            subject={`The ${itemLabel.toLowerCase()}`}
                            errors={reviewErrors}
                        />
                    ) : undefined
                }
                onConfirm={submit}
            >
                {isCreate ? (
                    <ConfirmationInfoGrid
                        columns={2}
                        items={[
                            {
                                label:
                                    target.kind === 'new-plan'
                                        ? 'Module'
                                        : 'Parent Mode',
                                value:
                                    target.kind === 'new-plan'
                                        ? target.module.label
                                        : form.data.parent_mode,
                            },
                            {
                                label: `${itemLabel} Name`,
                                value: form.data.name,
                            },
                            {
                                label: 'Annual Price',
                                value: (
                                    <FinancialValue
                                        value={form.data.annual_price}
                                        role="total"
                                    />
                                ),
                            },
                            ...(target.kind === 'new-plan'
                                ? [
                                      {
                                          label: capacityLabel,
                                          value: formatQuantity(
                                              form.data.capacity_units,
                                          ),
                                      },
                                  ]
                                : [
                                      {
                                          label: 'Charge Type',
                                          value: form.data.charge_type,
                                      },
                                  ]),
                        ]}
                    />
                ) : (
                    <>
                        {changes.length > 0 ? (
                            <ChangeComparisonTable changes={changes} />
                        ) : (
                            <p className="text-sm text-muted-foreground">
                                No field changes detected.
                            </p>
                        )}
                        <ConfirmationEditRemark remark={form.data.remark} />
                    </>
                )}
                <ConfirmationNotice
                    tone="info"
                    items={
                        isCreate
                            ? [
                                  `The new ${itemLabel.toLowerCase()} is saved in the selected catalogue version.`,
                              ]
                            : [
                                  'Changes apply to future purchases and renewals only.',
                                  'Existing contracts, payments and invoices keep their original prices.',
                              ]
                    }
                    testId="confirmation-consequences"
                />
            </ConfirmationDialog>
        </>
    );
}

export function PeriodPricesDialog({
    item,
    periods,
    onClose,
}: {
    item: { name: string; url: string; period_prices: Record<string, string> };
    periods: BillingPeriodRow[];
    onClose: () => void;
}) {
    const form = useForm({
        period_prices: Object.fromEntries(
            periods.map((p) => [p.code, item.period_prices[p.code] ?? '']),
        ) as Record<string, string>,
        remark: '',
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.put(item.url, { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-w-lg">
                <DialogHeader>
                    <DialogTitle>
                        Period Price Overrides · {item.name}
                    </DialogTitle>
                    <DialogDescription>
                        Leave blank to automatically calculate proportional
                        pricing from the annual price.
                    </DialogDescription>
                </DialogHeader>
                <form
                    id="period-prices-form"
                    className="space-y-3"
                    onSubmit={submit}
                >
                    <div className="grid gap-3 sm:grid-cols-2">
                        {periods.map((p) => (
                            <div key={p.code} className="space-y-1">
                                <Label htmlFor={`pp_${p.code}`}>{p.name}</Label>
                                <Input
                                    id={`pp_${p.code}`}
                                    type="number"
                                    min="0.01"
                                    step="0.01"
                                    placeholder="Proportional fallback"
                                    value={
                                        form.data.period_prices[p.code] ?? ''
                                    }
                                    onChange={(e) =>
                                        form.setData('period_prices', {
                                            ...form.data.period_prices,
                                            [p.code]: e.target.value,
                                        })
                                    }
                                />
                                <InputError
                                    message={
                                        (form.errors as Record<string, string>)[
                                            `period_prices.${p.code}`
                                        ]
                                    }
                                />
                            </div>
                        ))}
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="pp_remark" required>
                            Edit Remark
                        </Label>
                        <Input
                            id="pp_remark"
                            required
                            value={form.data.remark}
                            onChange={(e) =>
                                form.setData('remark', e.target.value)
                            }
                            placeholder="Reason for setting explicit period prices"
                        />
                        <InputError message={form.errors.remark} />
                    </div>
                </form>
                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        form="period-prices-form"
                        disabled={form.processing}
                    >
                        Save Period Prices
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function displayValue(
    key: keyof ItemFormData,
    value: string | boolean | string[],
): string {
    if (Array.isArray(value)) {
        return value.length > 0 ? value.join(', ') : 'None';
    }
    if (key === 'is_active') {
        return value ? 'Available' : 'Unavailable';
    }
    if (
        key === 'is_quantifiable' ||
        key === 'available_on_new_purchase' ||
        key === 'available_on_renewal'
    ) {
        return value ? 'Yes' : 'No';
    }
    if (key === 'annual_price') {
        return formatInr(String(value));
    }

    return String(value) || '—';
}
