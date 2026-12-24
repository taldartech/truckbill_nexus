import { Link, router, useForm } from '@inertiajs/react';
import {
    Eye,
    GitBranch,
    Pencil,
    Plus,
    Rocket,
    ShieldCheck,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import {
    ResponsiveDataTable,
    type DataTableColumn,
} from '@/components/data-table';
import { FormSection } from '@/components/form-section';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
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
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatPercent, formatQuantity } from '@/lib/display-format';
import { formatInr } from '@/lib/money';
import type {
    BillingPeriodRow,
    CapacityRuleRow,
    CatalogueVersionSummary,
    DiscountRuleRow,
    LifecyclePolicyState,
    PricingPolicyState,
} from './types';

type ImpactReport = {
    draft: { id: string; code: string; name: string; status: string };
    live_catalogue: { id: string; code: string; name: string } | null;
    active_subscriptions_unaffected: number;
    plan_changes: {
        module: string;
        name: string;
        old_price: string | null;
        new_price: string;
    }[];
    addon_changes: {
        code: string;
        name: string;
        old_price: string | null;
        new_price: string;
    }[];
    period_price_changes?: {
        item_type: string;
        code: string;
        name: string;
        billing_period_code: string;
        old_price: string | null;
        new_price: string | null;
    }[];
    billing_period_changes?: {
        code: string;
        name: string;
        old_discount_percent: string | null;
        new_discount_percent: string;
        old_active: boolean | null;
        new_active: boolean;
    }[];
    addon_dependency_changes?: {
        code: string;
        name: string;
        old_dependencies: {
            parent_mode: string;
            required_parent_modules: string[];
            required_parent_addon_codes: string[];
        } | null;
        new_dependencies: {
            parent_mode: string;
            required_parent_modules: string[];
            required_parent_addon_codes: string[];
        };
    }[];
    capacity_rule_changes?: {
        code: string;
        name: string;
        resource_type: string;
        old_quantity: number | null;
        new_quantity: number;
        old_strategy: string | null;
        new_strategy: string;
    }[];
    discount_rule_changes: {
        code: string;
        name: string;
        old_value: string | null;
        new_value: string;
        old_enabled?: boolean | null;
        new_enabled?: boolean;
    }[];
    contract_protection_summary?: {
        active_subscriptions_count: number;
        snapshot_protected_count: number;
        legacy_contract_count: number;
        verified_contracts_unaffected: boolean;
    };
    sample_quotes: {
        scenario: string;
        live_total: string;
        draft_total: string;
        delta: string;
    }[];
};

export function BillingPeriodsSection({
    periods,
    canManage,
    storeUrl,
}: {
    periods: BillingPeriodRow[];
    canManage: boolean;
    storeUrl: string | null;
}) {
    const [dialogTarget, setDialogTarget] = useState<
        { mode: 'create' } | { mode: 'edit'; row: BillingPeriodRow } | null
    >(null);

    const columns = useMemo<DataTableColumn<BillingPeriodRow>[]>(
        () => [
            {
                id: 'name',
                header: 'Billing Period',
                priority: 0,
                cell: (row) => <span className="font-medium">{row.name}</span>,
            },
            {
                id: 'discount',
                header: 'Discount',
                priority: 0,
                cell: (row) => formatPercent(row.discount_percent),
            },
            {
                id: 'status',
                header: 'Status',
                priority: 1,
                cell: (row) => (
                    <WorkspaceStatusBadge
                        status={row.is_active ? 'active' : 'inactive'}
                    />
                ),
            },
        ],
        [],
    );

    return (
        <section
            id="section-billing-periods"
            aria-labelledby="billing-periods-heading"
            className="overflow-hidden rounded-xl border border-border bg-card shadow-xs"
        >
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-3">
                <div>
                    <h2 id="billing-periods-heading" className="font-semibold">
                        Billing Period Configuration
                    </h2>
                    <p className="text-xs text-muted-foreground">
                        Set the discount and availability of each billing
                        period. Inactive periods stay valid on existing
                        subscriptions and are hidden from new selections.
                    </p>
                </div>
                {canManage && storeUrl ? (
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => setDialogTarget({ mode: 'create' })}
                    >
                        <Plus className="size-4" aria-hidden />
                        Add Billing Period
                    </Button>
                ) : null}
            </div>
            <ResponsiveDataTable
                caption="Billing periods"
                columns={columns}
                rows={periods}
                rowKey={(r) => r.id}
                emptyTitle="No billing periods"
                emptyDescription="Add at least one billing period so customers can subscribe."
                actions={(row) =>
                    canManage && row.update_url ? (
                        <Button
                            size="sm"
                            variant="ghost"
                            onClick={() =>
                                setDialogTarget({ mode: 'edit', row })
                            }
                        >
                            <Pencil className="size-4" aria-hidden />
                            Edit
                        </Button>
                    ) : null
                }
            />

            {dialogTarget ? (
                <BillingPeriodDialog
                    target={dialogTarget}
                    storeUrl={storeUrl}
                    onClose={() => setDialogTarget(null)}
                />
            ) : null}
        </section>
    );
}

function BillingPeriodDialog({
    target,
    storeUrl,
    onClose,
}: {
    target: { mode: 'create' } | { mode: 'edit'; row: BillingPeriodRow };
    storeUrl: string | null;
    onClose: () => void;
}) {
    const isCreate = target.mode === 'create';
    const form = useForm({
        name: isCreate ? '' : target.row.name,
        code: isCreate ? '' : target.row.code,
        duration_value: isCreate ? '1' : String(target.row.duration_value),
        duration_unit: isCreate ? 'year' : target.row.duration_unit,
        instalment_count: isCreate ? '1' : String(target.row.instalment_count),
        discount_percent: isCreate ? '0' : target.row.discount_percent,
        is_active: isCreate ? true : target.row.is_active,
        allow_new_purchase: isCreate ? true : target.row.allow_new_purchase,
        allow_renewal: isCreate ? true : target.row.allow_renewal,
        sort_order: isCreate ? '70' : String(target.row.sort_order),
        remark: '',
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            duration_value: Number(d.duration_value),
            instalment_count: Number(d.instalment_count || 1),
            discount_percent: Number(d.discount_percent || 0),
            sort_order: Number(d.sort_order || 100),
        }));
        if (isCreate && storeUrl) {
            form.post(storeUrl, { preserveScroll: true, onSuccess: onClose });
        } else if (!isCreate && target.row.update_url) {
            form.put(target.row.update_url, {
                preserveScroll: true,
                onSuccess: onClose,
            });
        }
    };

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="max-w-lg">
                <DialogHeader>
                    <DialogTitle>
                        {isCreate
                            ? 'Add Billing Period'
                            : `Edit ${target.row.name}`}
                    </DialogTitle>
                    <DialogDescription>
                        Change the discount or status independently. Advanced
                        options keep duration and eligibility settings.
                    </DialogDescription>
                </DialogHeader>
                <form
                    id="billing-period-form"
                    className="grid gap-3"
                    onSubmit={submit}
                >
                    {isCreate ? (
                        <div className="space-y-1">
                            <Label htmlFor="bp_name" required>
                                Billing Period
                            </Label>
                            <Input
                                id="bp_name"
                                required
                                value={form.data.name}
                                onChange={(e) =>
                                    form.setData('name', e.target.value)
                                }
                            />
                            <InputError message={form.errors.name} />
                        </div>
                    ) : null}
                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="space-y-1">
                            <Label htmlFor="bp_discount" required>
                                Discount (%)
                            </Label>
                            <NumericInput
                                decimals={2}
                                min={0}
                                max={100}
                                id="bp_discount"
                                required
                                value={form.data.discount_percent}
                                onChange={(value) =>
                                    form.setData('discount_percent', value)
                                }
                            />
                            <InputError
                                message={form.errors.discount_percent}
                            />
                        </div>
                        <label className="flex items-center gap-1.5 self-end pb-2 text-sm">
                            <input
                                type="checkbox"
                                checked={form.data.is_active}
                                onChange={(e) =>
                                    form.setData('is_active', e.target.checked)
                                }
                            />
                            Active
                        </label>
                    </div>
                    <details className="rounded-md border border-border px-3 py-2">
                        <summary className="cursor-pointer text-sm font-medium">
                            Advanced options
                        </summary>
                        <div className="mt-3 grid gap-3">
                            {!isCreate ? (
                                <div className="space-y-1">
                                    <Label htmlFor="bp_name" required>
                                        Display Name
                                    </Label>
                                    <Input
                                        id="bp_name"
                                        required
                                        value={form.data.name}
                                        onChange={(e) =>
                                            form.setData('name', e.target.value)
                                        }
                                    />
                                    <InputError message={form.errors.name} />
                                </div>
                            ) : (
                                <div className="space-y-1">
                                    <Label htmlFor="bp_code">
                                        Code (optional)
                                    </Label>
                                    <Input
                                        id="bp_code"
                                        value={form.data.code}
                                        onChange={(e) =>
                                            form.setData('code', e.target.value)
                                        }
                                        placeholder="e.g. bi_annual"
                                    />
                                    <InputError message={form.errors.code} />
                                </div>
                            )}
                            <div className="grid gap-3 sm:grid-cols-2">
                                <div className="space-y-1">
                                    <Label htmlFor="bp_dur_val" required>
                                        Duration Value
                                    </Label>
                                    <NumericInput
                                        decimals={2}
                                        min={1}
                                        id="bp_dur_val"
                                        required
                                        value={form.data.duration_value}
                                        onChange={(value) =>
                                            form.setData(
                                                'duration_value',
                                                value,
                                            )
                                        }
                                    />
                                    <InputError
                                        message={form.errors.duration_value}
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="bp_dur_unit" required>
                                        Duration Unit
                                    </Label>
                                    <select
                                        id="bp_dur_unit"
                                        value={form.data.duration_unit}
                                        onChange={(e) =>
                                            form.setData(
                                                'duration_unit',
                                                e.target.value,
                                            )
                                        }
                                        className="flex h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                    >
                                        <option value="day">Day(s)</option>
                                        <option value="month">Month(s)</option>
                                        <option value="year">Year(s)</option>
                                    </select>
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="bp_instalments">
                                        Instalment Count
                                    </Label>
                                    <NumericInput
                                        decimals={0}
                                        min={1}
                                        id="bp_instalments"
                                        value={form.data.instalment_count}
                                        onChange={(value) =>
                                            form.setData(
                                                'instalment_count',
                                                value,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="bp_sort">Sort Order</Label>
                                    <NumericInput
                                        decimals={2}
                                        min={0}
                                        id="bp_sort"
                                        value={form.data.sort_order}
                                        onChange={(value) =>
                                            form.setData('sort_order', value)
                                        }
                                    />
                                </div>
                            </div>
                            <div className="flex flex-wrap gap-4 text-sm">
                                <label className="flex items-center gap-1.5">
                                    <input
                                        type="checkbox"
                                        checked={form.data.allow_new_purchase}
                                        onChange={(e) =>
                                            form.setData(
                                                'allow_new_purchase',
                                                e.target.checked,
                                            )
                                        }
                                    />
                                    Allow New Purchase
                                </label>
                                <label className="flex items-center gap-1.5">
                                    <input
                                        type="checkbox"
                                        checked={form.data.allow_renewal}
                                        onChange={(e) =>
                                            form.setData(
                                                'allow_renewal',
                                                e.target.checked,
                                            )
                                        }
                                    />
                                    Allow Renewal
                                </label>
                            </div>
                        </div>
                    </details>
                    <InputError message={form.errors.is_active} />
                    <div className="space-y-1">
                        <Label htmlFor="bp_remark" required>
                            Audit Remark
                        </Label>
                        <Input
                            id="bp_remark"
                            required
                            value={form.data.remark}
                            onChange={(e) =>
                                form.setData('remark', e.target.value)
                            }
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
                        form="billing-period-form"
                        disabled={form.processing}
                    >
                        Save Billing Period
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export function CapacityRulesSection({
    rules,
    options,
    catalogueId,
    canManage,
    storeUrl,
}: {
    rules: CapacityRuleRow[];
    options: { resource_types: string[]; aggregation_strategies: string[] };
    catalogueId: string | null;
    canManage: boolean;
    storeUrl: string | null;
}) {
    const [dialogTarget, setDialogTarget] = useState<
        { mode: 'create' } | { mode: 'edit'; row: CapacityRuleRow } | null
    >(null);

    const columns = useMemo<DataTableColumn<CapacityRuleRow>[]>(
        () => [
            {
                id: 'name',
                header: 'Capacity Rule',
                priority: 0,
                cell: (row) => (
                    <div>
                        <span className="font-medium">{row.name}</span>
                        <span className="block font-mono text-xs text-muted-foreground">
                            {row.resource_type} · {row.scope_type}
                            {row.module ? ` (${row.module})` : ''}
                        </span>
                    </div>
                ),
            },
            {
                id: 'qty',
                header: 'Allowance',
                priority: 0,
                cell: (row) =>
                    !row.is_enabled
                        ? 'Disabled (0)'
                        : row.is_unlimited
                          ? 'Unlimited'
                          : row.aggregation_strategy === 'plan_units'
                            ? 'From Selected Plan'
                            : formatQuantity(row.included_quantity),
            },
            {
                id: 'strategy',
                header: 'Aggregation',
                priority: 1,
                cell: (row) => (
                    <Badge variant="outline">{row.aggregation_strategy}</Badge>
                ),
            },
            {
                id: 'status',
                header: 'Status',
                priority: 1,
                cell: (row) => (
                    <WorkspaceStatusBadge
                        status={row.is_enabled ? 'active' : 'inactive'}
                    />
                ),
            },
        ],
        [],
    );

    return (
        <section
            id="section-capacity-rules"
            aria-labelledby="capacity-rules-heading"
            className="overflow-hidden rounded-xl border border-border bg-card shadow-xs"
        >
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-3">
                <div>
                    <h2 id="capacity-rules-heading" className="font-semibold">
                        Included Capacity Rules
                    </h2>
                    <p className="text-xs text-muted-foreground">
                        Control included branches, user seats, storage, LR/Bilty
                        credits, and vehicle limits per company or module.
                    </p>
                </div>
                {canManage && storeUrl ? (
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => setDialogTarget({ mode: 'create' })}
                    >
                        <Plus className="size-4" aria-hidden />
                        Add Capacity Rule
                    </Button>
                ) : null}
            </div>
            <ResponsiveDataTable
                caption="Included capacity rules"
                columns={columns}
                rows={rules}
                rowKey={(r) => r.id}
                emptyTitle="No capacity rules"
                emptyDescription="Fallback defaults apply until rules are configured."
                actions={(row) =>
                    canManage && row.update_url ? (
                        <Button
                            size="sm"
                            variant="ghost"
                            onClick={() =>
                                setDialogTarget({ mode: 'edit', row })
                            }
                        >
                            <Pencil className="size-4" aria-hidden />
                            Edit
                        </Button>
                    ) : null
                }
            />

            {dialogTarget ? (
                <CapacityRuleDialog
                    target={dialogTarget}
                    options={options}
                    catalogueId={catalogueId}
                    storeUrl={storeUrl}
                    onClose={() => setDialogTarget(null)}
                />
            ) : null}
        </section>
    );
}

function CapacityRuleDialog({
    target,
    options,
    catalogueId,
    storeUrl,
    onClose,
}: {
    target: { mode: 'create' } | { mode: 'edit'; row: CapacityRuleRow };
    options: { resource_types: string[]; aggregation_strategies: string[] };
    catalogueId: string | null;
    storeUrl: string | null;
    onClose: () => void;
}) {
    const isCreate = target.mode === 'create';
    const form = useForm({
        catalogue_version_id: catalogueId ?? '',
        name: isCreate ? '' : target.row.name,
        resource_type: isCreate
            ? (options.resource_types[0] ?? 'branches')
            : target.row.resource_type,
        scope_type: isCreate ? 'global' : target.row.scope_type,
        module: isCreate ? '' : (target.row.module ?? ''),
        aggregation_strategy: isCreate
            ? 'shared'
            : target.row.aggregation_strategy,
        is_enabled: isCreate ? true : target.row.is_enabled,
        is_unlimited: isCreate ? false : target.row.is_unlimited,
        included_quantity: isCreate
            ? '0'
            : String(target.row.included_quantity),
        effective_from:
            isCreate || !target.row.effective_from
                ? ''
                : target.row.effective_from.slice(0, 10),
        effective_until:
            isCreate || !target.row.effective_until
                ? ''
                : target.row.effective_until.slice(0, 10),
        remark: '',
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            module: d.scope_type === 'module' && d.module ? d.module : null,
            included_quantity: Number(d.included_quantity || 0),
            effective_from: d.effective_from || null,
            effective_until: d.effective_until || null,
        }));
        if (isCreate && storeUrl) {
            form.post(storeUrl, { preserveScroll: true, onSuccess: onClose });
        } else if (!isCreate && target.row.update_url) {
            form.put(target.row.update_url, {
                preserveScroll: true,
                onSuccess: onClose,
            });
        }
    };

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="max-w-lg">
                <DialogHeader>
                    <DialogTitle>
                        {isCreate
                            ? 'Add Included Capacity Rule'
                            : `Edit ${target.row.name}`}
                    </DialogTitle>
                </DialogHeader>
                <form
                    id="capacity-rule-form"
                    className="grid gap-3"
                    onSubmit={submit}
                >
                    <div className="space-y-1">
                        <Label htmlFor="cap_name" required>
                            Rule Name
                        </Label>
                        <Input
                            id="cap_name"
                            required
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                        />
                        <InputError message={form.errors.name} />
                    </div>
                    <div className="grid gap-3 sm:grid-cols-2">
                        {isCreate ? (
                            <div className="space-y-1">
                                <Label htmlFor="cap_resource" required>
                                    Resource Type
                                </Label>
                                <select
                                    id="cap_resource"
                                    value={form.data.resource_type}
                                    onChange={(e) =>
                                        form.setData(
                                            'resource_type',
                                            e.target.value,
                                        )
                                    }
                                    className="flex h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                >
                                    {options.resource_types.map((rt) => (
                                        <option key={rt} value={rt}>
                                            {rt}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        ) : null}
                        <div className="space-y-1">
                            <Label htmlFor="cap_strategy" required>
                                Aggregation Strategy
                            </Label>
                            <select
                                id="cap_strategy"
                                value={form.data.aggregation_strategy}
                                onChange={(e) =>
                                    form.setData(
                                        'aggregation_strategy',
                                        e.target.value,
                                    )
                                }
                                className="flex h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                            >
                                {options.aggregation_strategies.map((st) => (
                                    <option key={st} value={st}>
                                        {st}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="cap_scope">Scope</Label>
                            <select
                                id="cap_scope"
                                value={form.data.scope_type}
                                onChange={(e) =>
                                    form.setData('scope_type', e.target.value)
                                }
                                className="flex h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                            >
                                <option value="global">Global</option>
                                <option value="module">Module-Specific</option>
                            </select>
                        </div>
                        {form.data.scope_type === 'module' ? (
                            <div className="space-y-1">
                                <Label htmlFor="cap_module">Module</Label>
                                <select
                                    id="cap_module"
                                    value={form.data.module}
                                    onChange={(e) =>
                                        form.setData('module', e.target.value)
                                    }
                                    className="flex h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                >
                                    <option value="broker">Broker</option>
                                    <option value="ownfleet">OwnFleet</option>
                                    <option value="partload">Partload</option>
                                </select>
                            </div>
                        ) : null}
                        <div className="space-y-1">
                            <Label htmlFor="cap_qty" required>
                                Included Quantity
                            </Label>
                            <NumericInput
                                decimals={2}
                                min={0}
                                id="cap_qty"
                                disabled={form.data.is_unlimited}
                                value={form.data.included_quantity}
                                onChange={(value) =>
                                    form.setData('included_quantity', value)
                                }
                            />
                        </div>
                    </div>
                    <div className="flex flex-wrap gap-4 text-sm">
                        <label className="flex items-center gap-1.5">
                            <input
                                type="checkbox"
                                checked={form.data.is_enabled}
                                onChange={(e) =>
                                    form.setData('is_enabled', e.target.checked)
                                }
                            />
                            Rule Enabled
                        </label>
                        <label className="flex items-center gap-1.5">
                            <input
                                type="checkbox"
                                checked={form.data.is_unlimited}
                                onChange={(e) =>
                                    form.setData(
                                        'is_unlimited',
                                        e.target.checked,
                                    )
                                }
                            />
                            Unlimited Allowance
                        </label>
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="cap_remark" required>
                            Audit Remark
                        </Label>
                        <Input
                            id="cap_remark"
                            required
                            value={form.data.remark}
                            onChange={(e) =>
                                form.setData('remark', e.target.value)
                            }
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
                        form="capacity-rule-form"
                        disabled={form.processing}
                    >
                        Save Capacity Rule
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export function DiscountPolicyAndRulesSection({
    pricingPolicy,
    discountRules,
    discountOptions,
    periods,
    catalogueId,
    canManage,
    storeRuleUrl,
}: {
    pricingPolicy: PricingPolicyState;
    discountRules: DiscountRuleRow[];
    discountOptions: {
        rule_types: string[];
        discount_methods: string[];
        stacking_policies: string[];
        stacking_modes: string[];
    };
    periods: BillingPeriodRow[];
    catalogueId: string | null;
    canManage: boolean;
    storeRuleUrl: string | null;
}) {
    const policyForm = useForm({
        bundle_discount_enabled: pricingPolicy.bundle_discount_enabled,
        period_discount_enabled: pricingPolicy.period_discount_enabled,
        renewal_discount_enabled: pricingPolicy.renewal_discount_enabled,
        mid_term_discount_enabled: pricingPolicy.mid_term_discount_enabled,
        promo_codes_enabled: pricingPolicy.promo_codes_enabled,
        proration_enabled: pricingPolicy.proration_enabled,
        monetary_cap_enabled: pricingPolicy.monetary_cap_enabled,
        monetary_cap_percent: pricingPolicy.monetary_cap_percent,
        stacking_mode: pricingPolicy.stacking_mode,
        quote_expiry_minutes: String(pricingPolicy.quote_expiry_minutes),
        remark: '',
    });

    const [ruleTarget, setRuleTarget] = useState<
        { mode: 'create' } | { mode: 'edit'; row: DiscountRuleRow } | null
    >(null);

    const savePolicy = (e: React.FormEvent) => {
        e.preventDefault();
        if (!pricingPolicy.update_url) {
            return;
        }
        policyForm.transform((d) => ({
            ...d,
            monetary_cap_percent: Number(d.monetary_cap_percent || 0),
            quote_expiry_minutes: Number(d.quote_expiry_minutes || 60),
        }));
        policyForm.put(pricingPolicy.update_url, {
            preserveScroll: true,
            onSuccess: () => policyForm.setData('remark', ''),
        });
    };

    const columns = useMemo<DataTableColumn<DiscountRuleRow>[]>(
        () => [
            {
                id: 'name',
                header: 'Discount Type',
                priority: 0,
                cell: (row) => <span className="font-medium">{row.name}</span>,
            },
            {
                id: 'value',
                header: 'Discount',
                priority: 0,
                cell: (row) =>
                    row.discount_method === 'extra_months'
                        ? `+${row.extra_months} months`
                        : row.discount_method === 'fixed_amount'
                          ? formatInr(row.discount_value)
                          : formatPercent(row.discount_value),
            },
            {
                id: 'status',
                header: 'Status',
                priority: 1,
                cell: (row) => (
                    <WorkspaceStatusBadge
                        status={row.is_enabled ? 'active' : 'inactive'}
                    />
                ),
            },
        ],
        [],
    );

    return (
        <div id="section-discounts-policy" className="space-y-4">
            <FormSection
                title="Discount Switches"
                description="Turn discount types on or off for checkout, renewals, upgrades, and the simulator."
                columns={3}
            >
                <form onSubmit={savePolicy} className="col-span-full space-y-4">
                    <div className="grid gap-3 sm:grid-cols-3 lg:grid-cols-4">
                        {(
                            [
                                ['bundle_discount_enabled', 'Bundle Discounts'],
                                ['period_discount_enabled', 'Period Discounts'],
                                [
                                    'renewal_discount_enabled',
                                    'Renewal Discounts',
                                ],
                                [
                                    'mid_term_discount_enabled',
                                    'Mid-Term Add Discounts',
                                ],
                                ['promo_codes_enabled', 'Promo Codes'],
                                ['proration_enabled', 'Day Proration'],
                                [
                                    'monetary_cap_enabled',
                                    'Monetary Discount Cap',
                                ],
                            ] as const
                        ).map(([field, label]) => (
                            <label
                                key={field}
                                className="flex items-center gap-2 rounded-md border border-border px-3 py-2 text-sm"
                            >
                                <input
                                    type="checkbox"
                                    disabled={!canManage}
                                    checked={policyForm.data[field]}
                                    onChange={(e) =>
                                        policyForm.setData(
                                            field,
                                            e.target.checked,
                                        )
                                    }
                                />
                                {label}
                            </label>
                        ))}
                    </div>

                    <div className="grid gap-4 sm:grid-cols-3">
                        <div className="space-y-1">
                            <Label htmlFor="pol_cap_pct">
                                Monetary Cap (%)
                            </Label>
                            <NumericInput
                                decimals={2}
                                min={0}
                                max={100}
                                id="pol_cap_pct"
                                disabled={
                                    !canManage ||
                                    !policyForm.data.monetary_cap_enabled
                                }
                                value={policyForm.data.monetary_cap_percent}
                                onChange={(value) =>
                                    policyForm.setData(
                                        'monetary_cap_percent',
                                        value,
                                    )
                                }
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="pol_quote_expiry">
                                Quote Validity (minutes)
                            </Label>
                            <NumericInput
                                decimals={2}
                                min={5}
                                max={1440}
                                id="pol_quote_expiry"
                                disabled={!canManage}
                                value={policyForm.data.quote_expiry_minutes}
                                onChange={(value) =>
                                    policyForm.setData(
                                        'quote_expiry_minutes',
                                        value,
                                    )
                                }
                            />
                        </div>
                    </div>

                    <details className="rounded-md border border-border px-3 py-2">
                        <summary className="cursor-pointer text-sm font-medium">
                            Advanced options
                        </summary>
                        <div className="mt-3 max-w-sm space-y-1">
                            <Label htmlFor="pol_stack_mode">
                                How discounts combine
                            </Label>
                            <select
                                id="pol_stack_mode"
                                disabled={!canManage}
                                value={policyForm.data.stacking_mode}
                                onChange={(e) =>
                                    policyForm.setData(
                                        'stacking_mode',
                                        e.target.value,
                                    )
                                }
                                className="flex h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                            >
                                {discountOptions.stacking_modes.map((m) => (
                                    <option key={m} value={m}>
                                        {m}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </details>

                    {canManage && pricingPolicy.update_url ? (
                        <div className="flex flex-wrap items-end gap-3">
                            <div className="flex-1 space-y-1">
                                <Label htmlFor="pol_remark" required>
                                    Audit Remark
                                </Label>
                                <Input
                                    id="pol_remark"
                                    required
                                    value={policyForm.data.remark}
                                    onChange={(e) =>
                                        policyForm.setData(
                                            'remark',
                                            e.target.value,
                                        )
                                    }
                                    placeholder="Reason for updating global pricing policy"
                                />
                                <InputError
                                    message={policyForm.errors.remark}
                                />
                            </div>
                            <Button
                                type="submit"
                                disabled={policyForm.processing}
                            >
                                Save Pricing Policy
                            </Button>
                        </div>
                    ) : null}
                </form>
            </FormSection>

            <section
                aria-labelledby="discount-rules-heading"
                className="overflow-hidden rounded-xl border border-border bg-card shadow-xs"
            >
                <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-3">
                    <div>
                        <h2
                            id="discount-rules-heading"
                            className="font-semibold"
                        >
                            Discount Configuration
                        </h2>
                        <p className="text-xs text-muted-foreground">
                            Set the discount percentage and whether each
                            discount is active. Existing quotes and invoices
                            keep their recorded amounts.
                        </p>
                    </div>
                    {canManage && storeRuleUrl ? (
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => setRuleTarget({ mode: 'create' })}
                        >
                            <Plus className="size-4" aria-hidden />
                            Add Discount Rule
                        </Button>
                    ) : null}
                </div>
                <ResponsiveDataTable
                    caption="Discount configuration"
                    columns={columns}
                    rows={discountRules}
                    rowKey={(r) => r.id}
                    emptyTitle="No discounts configured"
                    emptyDescription="Add a supported discount when a new commercial offer is required."
                    actions={(row) =>
                        canManage && row.update_url ? (
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() =>
                                    setRuleTarget({ mode: 'edit', row })
                                }
                            >
                                <Pencil className="size-4" aria-hidden />
                                Edit
                            </Button>
                        ) : null
                    }
                />
            </section>

            {ruleTarget ? (
                <DiscountRuleDialog
                    target={ruleTarget}
                    options={discountOptions}
                    periods={periods}
                    catalogueId={catalogueId}
                    storeUrl={storeRuleUrl}
                    onClose={() => setRuleTarget(null)}
                />
            ) : null}
        </div>
    );
}

function DiscountRuleDialog({
    target,
    options,
    periods,
    catalogueId,
    storeUrl,
    onClose,
}: {
    target: { mode: 'create' } | { mode: 'edit'; row: DiscountRuleRow };
    options: {
        rule_types: string[];
        discount_methods: string[];
        stacking_policies: string[];
    };
    periods: BillingPeriodRow[];
    catalogueId: string | null;
    storeUrl: string | null;
    onClose: () => void;
}) {
    const isCreate = target.mode === 'create';
    const form = useForm({
        catalogue_version_id: catalogueId ?? '',
        name: isCreate ? '' : target.row.name,
        code: isCreate ? '' : target.row.code,
        rule_type: isCreate ? 'custom_promotional' : target.row.rule_type,
        discount_method: isCreate ? 'percentage' : target.row.discount_method,
        discount_value: isCreate ? '10' : target.row.discount_value,
        extra_months: isCreate ? '0' : String(target.row.extra_months),
        stacking_policy: isCreate ? 'combine' : target.row.stacking_policy,
        priority: isCreate ? '100' : String(target.row.priority),
        is_enabled: isCreate ? true : target.row.is_enabled,
        allow_initial: isCreate ? true : target.row.allow_initial,
        allow_upgrade: isCreate ? false : target.row.allow_upgrade,
        allow_renewal: isCreate ? true : target.row.allow_renewal,
        min_modules:
            isCreate || target.row.min_modules === null
                ? ''
                : String(target.row.min_modules),
        max_modules:
            isCreate || target.row.max_modules === null
                ? ''
                : String(target.row.max_modules),
        billing_period_code:
            isCreate || !target.row.billing_period_code
                ? ''
                : target.row.billing_period_code,
        effective_from:
            isCreate || !target.row.effective_from
                ? ''
                : target.row.effective_from,
        effective_until:
            isCreate || !target.row.effective_until
                ? ''
                : target.row.effective_until,
        remark: '',
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            discount_value: Number(d.discount_value || 0),
            extra_months: Number(d.extra_months || 0),
            priority: Number(d.priority || 100),
            min_modules: d.min_modules ? Number(d.min_modules) : null,
            max_modules: d.max_modules ? Number(d.max_modules) : null,
            billing_period_code: d.billing_period_code || null,
            effective_from: d.effective_from || null,
            effective_until: d.effective_until || null,
        }));
        if (isCreate && storeUrl) {
            form.post(storeUrl, { preserveScroll: true, onSuccess: onClose });
        } else if (!isCreate && target.row.update_url) {
            form.put(target.row.update_url, {
                preserveScroll: true,
                onSuccess: onClose,
            });
        }
    };

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="max-h-[90vh] max-w-xl overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>
                        {isCreate ? 'Add Discount' : `Edit ${target.row.name}`}
                    </DialogTitle>
                    <DialogDescription>
                        Update the discount and status. Advanced options keep
                        dates, eligibility, and calculation behaviour.
                    </DialogDescription>
                </DialogHeader>
                <form
                    id="discount-rule-form"
                    className="grid gap-3"
                    onSubmit={submit}
                >
                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="space-y-1">
                            <Label htmlFor="dr_name" required>
                                Discount Type
                            </Label>
                            <Input
                                id="dr_name"
                                required
                                value={form.data.name}
                                onChange={(e) =>
                                    form.setData('name', e.target.value)
                                }
                            />
                            <InputError message={form.errors.name} />
                        </div>
                        {isCreate ? (
                            <div className="space-y-1">
                                <Label htmlFor="dr_type" required>
                                    Supported Discount
                                </Label>
                                <select
                                    id="dr_type"
                                    value={form.data.rule_type}
                                    onChange={(e) =>
                                        form.setData(
                                            'rule_type',
                                            e.target.value,
                                        )
                                    }
                                    className="flex h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                >
                                    {options.rule_types.map((t) => (
                                        <option key={t} value={t}>
                                            {discountRuleTypeLabel(t)}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        ) : null}
                        <div className="space-y-1">
                            <Label htmlFor="dr_val" required>
                                {form.data.discount_method === 'percentage'
                                    ? 'Discount (%)'
                                    : form.data.discount_method ===
                                        'extra_months'
                                      ? 'Extra Months'
                                      : 'Discount Amount'}
                            </Label>
                            <NumericInput
                                decimals={2}
                                min={0}
                                max={
                                    form.data.discount_method === 'percentage'
                                        ? 100
                                        : undefined
                                }
                                id="dr_val"
                                required
                                value={form.data.discount_value}
                                onChange={(value) =>
                                    form.setData('discount_value', value)
                                }
                            />
                            <InputError message={form.errors.discount_value} />
                        </div>
                        <label className="flex items-center gap-1.5 self-end pb-2 text-sm">
                            <input
                                type="checkbox"
                                checked={form.data.is_enabled}
                                onChange={(e) =>
                                    form.setData('is_enabled', e.target.checked)
                                }
                            />
                            Active
                        </label>
                    </div>
                    <details className="rounded-md border border-border px-3 py-2">
                        <summary className="cursor-pointer text-sm font-medium">
                            Advanced options
                        </summary>
                        <div className="mt-3 grid gap-3 sm:grid-cols-2">
                            <div className="space-y-1">
                                <Label htmlFor="dr_method" required>
                                    Calculation Method
                                </Label>
                                <select
                                    id="dr_method"
                                    value={form.data.discount_method}
                                    onChange={(e) =>
                                        form.setData(
                                            'discount_method',
                                            e.target.value,
                                        )
                                    }
                                    className="flex h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                >
                                    {options.discount_methods.map((m) => (
                                        <option key={m} value={m}>
                                            {discountMethodLabel(m)}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="dr_stack" required>
                                    Combine With Other Discounts
                                </Label>
                                <select
                                    id="dr_stack"
                                    value={form.data.stacking_policy}
                                    onChange={(e) =>
                                        form.setData(
                                            'stacking_policy',
                                            e.target.value,
                                        )
                                    }
                                    className="flex h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                >
                                    {options.stacking_policies.map((s) => (
                                        <option key={s} value={s}>
                                            {discountStackingLabel(s)}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="dr_priority" required>
                                    Application Order
                                </Label>
                                <NumericInput
                                    decimals={0}
                                    min={1}
                                    id="dr_priority"
                                    required
                                    value={form.data.priority}
                                    onChange={(value) =>
                                        form.setData('priority', value)
                                    }
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="dr_period">
                                    Restrict to Billing Period
                                </Label>
                                <select
                                    id="dr_period"
                                    value={form.data.billing_period_code}
                                    onChange={(e) =>
                                        form.setData(
                                            'billing_period_code',
                                            e.target.value,
                                        )
                                    }
                                    className="flex h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                >
                                    <option value="">Any billing period</option>
                                    {periods.map((p) => (
                                        <option key={p.code} value={p.code}>
                                            {p.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="dr_from">Effective From</Label>
                                <Input
                                    id="dr_from"
                                    type="date"
                                    value={form.data.effective_from}
                                    onChange={(e) =>
                                        form.setData(
                                            'effective_from',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="dr_until">
                                    Effective Until
                                </Label>
                                <Input
                                    id="dr_until"
                                    type="date"
                                    value={form.data.effective_until}
                                    onChange={(e) =>
                                        form.setData(
                                            'effective_until',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="col-span-full flex flex-wrap gap-4 text-sm">
                                <label className="flex items-center gap-1.5">
                                    <input
                                        type="checkbox"
                                        checked={form.data.allow_initial}
                                        onChange={(e) =>
                                            form.setData(
                                                'allow_initial',
                                                e.target.checked,
                                            )
                                        }
                                    />
                                    New Purchase
                                </label>
                                <label className="flex items-center gap-1.5">
                                    <input
                                        type="checkbox"
                                        checked={form.data.allow_upgrade}
                                        onChange={(e) =>
                                            form.setData(
                                                'allow_upgrade',
                                                e.target.checked,
                                            )
                                        }
                                    />
                                    Mid-Term Add
                                </label>
                                <label className="flex items-center gap-1.5">
                                    <input
                                        type="checkbox"
                                        checked={form.data.allow_renewal}
                                        onChange={(e) =>
                                            form.setData(
                                                'allow_renewal',
                                                e.target.checked,
                                            )
                                        }
                                    />
                                    Renewal
                                </label>
                            </div>
                        </div>
                    </details>
                    <div className="space-y-1">
                        <Label htmlFor="dr_remark" required>
                            Audit Remark
                        </Label>
                        <Input
                            id="dr_remark"
                            required
                            value={form.data.remark}
                            onChange={(e) =>
                                form.setData('remark', e.target.value)
                            }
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
                        form="discount-rule-form"
                        disabled={form.processing}
                    >
                        Save Discount
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export function LifecyclePolicySection({
    policy,
    canManage,
}: {
    policy: LifecyclePolicyState;
    canManage: boolean;
}) {
    const form = useForm({
        trial_days: String(policy.trial_days),
        trial_enabled: policy.trial_enabled,
        trial_include_accounting: policy.trial_include_accounting,
        paid_grace_days: String(policy.paid_grace_days),
        owner_is_billable_seat: policy.owner_is_billable_seat,
        storage_alert_percent: String(policy.storage_alert_percent),
        storage_block_percent: String(policy.storage_block_percent),
        quota_alert_percent: String(policy.quota_alert_percent),
        quota_block_percent: String(policy.quota_block_percent),
        remark: '',
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        if (!policy.update_url) {
            return;
        }
        form.transform((d) => ({
            ...d,
            trial_days: Number(d.trial_days),
            paid_grace_days: Number(d.paid_grace_days),
            storage_alert_percent: Number(d.storage_alert_percent),
            storage_block_percent: Number(d.storage_block_percent),
            quota_alert_percent: Number(d.quota_alert_percent),
            quota_block_percent: Number(d.quota_block_percent),
        }));
        form.put(policy.update_url, {
            preserveScroll: true,
            onSuccess: () => form.setData('remark', ''),
        });
    };

    return (
        <div id="section-lifecycle-policy">
            <FormSection
                title="Trial, Grace & Quota Threshold Policy"
                description="Configure default trial length, paid grace days, owner seat billing, and storage/quota warning thresholds."
                columns={3}
            >
                <form onSubmit={submit} className="col-span-full space-y-4">
                    <div className="grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
                        <div className="space-y-1">
                            <Label htmlFor="lc_trial_days">Trial Days</Label>
                            <NumericInput
                                decimals={2}
                                min={0}
                                id="lc_trial_days"
                                disabled={!canManage}
                                value={form.data.trial_days}
                                onChange={(value) =>
                                    form.setData('trial_days', value)
                                }
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="lc_grace_days">Grace Days</Label>
                            <NumericInput
                                decimals={2}
                                min={0}
                                id="lc_grace_days"
                                disabled={!canManage}
                                value={form.data.paid_grace_days}
                                onChange={(value) =>
                                    form.setData('paid_grace_days', value)
                                }
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="lc_sa">Storage Alert %</Label>
                            <NumericInput
                                decimals={2}
                                min={1}
                                max={100}
                                id="lc_sa"
                                disabled={!canManage}
                                value={form.data.storage_alert_percent}
                                onChange={(value) =>
                                    form.setData('storage_alert_percent', value)
                                }
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="lc_sb">Storage Block %</Label>
                            <NumericInput
                                decimals={2}
                                min={1}
                                max={100}
                                id="lc_sb"
                                disabled={!canManage}
                                value={form.data.storage_block_percent}
                                onChange={(value) =>
                                    form.setData('storage_block_percent', value)
                                }
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="lc_qa">Quota Alert %</Label>
                            <NumericInput
                                decimals={2}
                                min={1}
                                max={100}
                                id="lc_qa"
                                disabled={!canManage}
                                value={form.data.quota_alert_percent}
                                onChange={(value) =>
                                    form.setData('quota_alert_percent', value)
                                }
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="lc_qb">Quota Block %</Label>
                            <NumericInput
                                decimals={2}
                                min={1}
                                max={100}
                                id="lc_qb"
                                disabled={!canManage}
                                value={form.data.quota_block_percent}
                                onChange={(value) =>
                                    form.setData('quota_block_percent', value)
                                }
                            />
                        </div>
                    </div>
                    <div className="flex flex-wrap gap-4 text-sm">
                        <label className="flex items-center gap-1.5">
                            <input
                                type="checkbox"
                                disabled={!canManage}
                                checked={form.data.trial_enabled}
                                onChange={(e) =>
                                    form.setData(
                                        'trial_enabled',
                                        e.target.checked,
                                    )
                                }
                            />
                            Enable 1st-Company Trial
                        </label>
                        <label className="flex items-center gap-1.5">
                            <input
                                type="checkbox"
                                disabled={!canManage}
                                checked={form.data.trial_include_accounting}
                                onChange={(e) =>
                                    form.setData(
                                        'trial_include_accounting',
                                        e.target.checked,
                                    )
                                }
                            />
                            Include Accounting in Trial
                        </label>
                        <label className="flex items-center gap-1.5">
                            <input
                                type="checkbox"
                                disabled={!canManage}
                                checked={form.data.owner_is_billable_seat}
                                onChange={(e) =>
                                    form.setData(
                                        'owner_is_billable_seat',
                                        e.target.checked,
                                    )
                                }
                            />
                            Count Owner as Billable Seat
                        </label>
                    </div>
                    {canManage && policy.update_url ? (
                        <div className="flex flex-wrap items-end gap-3">
                            <div className="flex-1 space-y-1">
                                <Label htmlFor="lc_remark" required>
                                    Audit Remark
                                </Label>
                                <Input
                                    id="lc_remark"
                                    required
                                    value={form.data.remark}
                                    onChange={(e) =>
                                        form.setData('remark', e.target.value)
                                    }
                                    placeholder="Reason for updating lifecycle policy"
                                />
                                <InputError message={form.errors.remark} />
                            </div>
                            <Button type="submit" disabled={form.processing}>
                                Save Lifecycle Policy
                            </Button>
                        </div>
                    ) : null}
                </form>
            </FormSection>
        </div>
    );
}

export function CatalogueVersionsSection({
    versions,
    inspectedCatalogueId,
    activeDraft,
    canManage,
    createDraftUrl,
}: {
    versions: CatalogueVersionSummary[];
    inspectedCatalogueId: string | null;
    activeDraft: {
        id: string;
        code: string;
        name: string;
        effective_from: string | null;
        inspect_url: string;
        impact_url: string;
        publish_url: string | null;
    } | null;
    canManage: boolean;
    createDraftUrl: string | null;
}) {
    const [createOpen, setCreateOpen] = useState(false);
    const [impactData, setImpactData] = useState<ImpactReport | null>(null);
    const [impactLoading, setImpactLoading] = useState(false);
    const [publishTarget, setPublishTarget] = useState<{
        name: string;
        url: string;
        effective_from: string;
    } | null>(null);

    const openImpact = async (impactUrl: string) => {
        setImpactLoading(true);
        try {
            const res = await fetch(impactUrl, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });
            if (res.ok) {
                setImpactData((await res.json()) as ImpactReport);
            }
        } finally {
            setImpactLoading(false);
        }
    };

    return (
        <section
            id="section-versions"
            aria-labelledby="versions-heading"
            className="overflow-hidden rounded-xl border border-border bg-card shadow-xs"
        >
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-3">
                <div>
                    <h2 id="versions-heading" className="font-semibold">
                        Catalogue Versions & Publishing
                    </h2>
                    <p className="text-xs text-muted-foreground">
                        Draft a new version from live pricing, preview customer
                        impact, and publish cleanly without affecting existing
                        pinned contracts.
                    </p>
                </div>
                {canManage && createDraftUrl && !activeDraft ? (
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => setCreateOpen(true)}
                    >
                        <GitBranch className="size-4" aria-hidden />
                        Create Draft Version
                    </Button>
                ) : null}
            </div>

            <div className="divide-y divide-border">
                {versions.map((v) => (
                    <div
                        key={v.id}
                        className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm"
                    >
                        <div className="space-y-0.5">
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="font-medium">{v.name}</span>
                                <Badge
                                    variant={
                                        v.is_live
                                            ? 'default'
                                            : v.status === 'draft' ||
                                                v.is_scheduled
                                              ? 'secondary'
                                              : 'outline'
                                    }
                                >
                                    {v.is_live
                                        ? 'Live Published'
                                        : v.is_scheduled
                                          ? 'Scheduled'
                                          : v.status}
                                </Badge>
                                {inspectedCatalogueId === v.id ? (
                                    <Badge variant="outline">
                                        Currently Inspecting
                                    </Badge>
                                ) : null}
                            </div>
                            <p className="text-xs text-muted-foreground">
                                {v.code} · {v.plans_count} plans ·{' '}
                                {v.addons_count} add-ons ·{' '}
                                {v.discount_rules_count} discount rules
                                {v.effective_from
                                    ? ` · Effective ${v.effective_from}`
                                    : ''}
                            </p>
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                            {inspectedCatalogueId !== v.id ? (
                                <Button asChild size="sm" variant="outline">
                                    <Link href={v.inspect_url}>
                                        <Eye className="size-4" aria-hidden />
                                        Inspect
                                    </Link>
                                </Button>
                            ) : null}
                            {v.status === 'draft' ? (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={impactLoading}
                                    onClick={() =>
                                        void openImpact(v.impact_url)
                                    }
                                >
                                    Preview Impact
                                </Button>
                            ) : null}
                            {canManage && v.publish_url ? (
                                <Button
                                    size="sm"
                                    onClick={() =>
                                        setPublishTarget({
                                            name: v.name,
                                            url: v.publish_url!,
                                            effective_from:
                                                v.effective_from ?? '',
                                        })
                                    }
                                >
                                    <Rocket className="size-4" aria-hidden />
                                    Publish
                                </Button>
                            ) : null}
                        </div>
                    </div>
                ))}
            </div>

            {createOpen && createDraftUrl ? (
                <CreateDraftDialog
                    url={createDraftUrl}
                    onClose={() => setCreateOpen(false)}
                />
            ) : null}

            {impactData ? (
                <ImpactPreviewDialog
                    impact={impactData}
                    onClose={() => setImpactData(null)}
                />
            ) : null}

            {publishTarget ? (
                <PublishDraftDialog
                    target={publishTarget}
                    onClose={() => setPublishTarget(null)}
                />
            ) : null}
        </section>
    );
}

function CreateDraftDialog({
    url,
    onClose,
}: {
    url: string;
    onClose: () => void;
}) {
    const form = useForm({
        name: 'Next Commercial Revision',
        effective_from: '',
        remark: '',
    });

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="max-w-md">
                <DialogHeader>
                    <DialogTitle>Create Draft Catalogue Version</DialogTitle>
                    <DialogDescription>
                        Clones active plans, add-ons, period overrides, capacity
                        rules, and discount rules into an isolated draft.
                    </DialogDescription>
                </DialogHeader>
                <form
                    id="create-draft-form"
                    className="space-y-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post(url, { onSuccess: onClose });
                    }}
                >
                    <div className="space-y-1">
                        <Label htmlFor="draft_name" required>
                            Version Name
                        </Label>
                        <Input
                            id="draft_name"
                            required
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                        />
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="draft_eff">
                            Target Effective Date (optional)
                        </Label>
                        <Input
                            id="draft_eff"
                            type="date"
                            value={form.data.effective_from}
                            onChange={(e) =>
                                form.setData('effective_from', e.target.value)
                            }
                        />
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="draft_remark" required>
                            Audit Remark
                        </Label>
                        <Input
                            id="draft_remark"
                            required
                            value={form.data.remark}
                            onChange={(e) =>
                                form.setData('remark', e.target.value)
                            }
                        />
                    </div>
                </form>
                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        form="create-draft-form"
                        disabled={form.processing}
                    >
                        Create Draft
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function ImpactPreviewDialog({
    impact,
    onClose,
}: {
    impact: ImpactReport;
    onClose: () => void;
}) {
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="max-h-[90vh] max-w-2xl overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>
                        Catalogue Impact Preview · {impact.draft.name}
                    </DialogTitle>
                    <DialogDescription>
                        Comparing draft prices & rules against{' '}
                        {impact.live_catalogue?.name ?? 'current catalogue'}.
                    </DialogDescription>
                </DialogHeader>
                <div className="space-y-4 text-sm">
                    <div className="flex items-center gap-2 rounded-lg border border-emerald-500/30 bg-emerald-500/10 p-3 text-xs">
                        <ShieldCheck className="size-4 shrink-0 text-emerald-700 dark:text-emerald-400" />
                        <span>
                            <strong>
                                {impact.active_subscriptions_unaffected}
                            </strong>{' '}
                            active customer subscriptions remain pinned to their
                            contracted snapshot prices.
                        </span>
                    </div>

                    <div>
                        <p className="mb-1 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                            Sample Checkout Impact (Yearly)
                        </p>
                        <div className="divide-y divide-border rounded-lg border border-border">
                            {impact.sample_quotes.map((sq) => (
                                <div
                                    key={sq.scenario}
                                    className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-xs"
                                >
                                    <span className="font-medium">
                                        {sq.scenario}
                                    </span>
                                    <span>
                                        Live: {formatInr(sq.live_total)} →
                                        Draft:{' '}
                                        <strong>
                                            {formatInr(sq.draft_total)}
                                        </strong>
                                    </span>
                                </div>
                            ))}
                        </div>
                    </div>

                    {impact.plan_changes.length > 0 ? (
                        <div>
                            <p className="mb-1 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                Plan Price Changes ({impact.plan_changes.length}
                                )
                            </p>
                            <ul className="space-y-1 text-xs">
                                {impact.plan_changes.map((c) => (
                                    <li key={`${c.module}-${c.name}`}>
                                        {c.name}:{' '}
                                        {c.old_price
                                            ? formatInr(c.old_price)
                                            : 'New'}{' '}
                                        → {formatInr(c.new_price)}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    ) : null}

                    {impact.addon_changes.length > 0 ? (
                        <div>
                            <p className="mb-1 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                Add-on Changes ({impact.addon_changes.length})
                            </p>
                            <ul className="space-y-1 text-xs">
                                {impact.addon_changes.map((c) => (
                                    <li key={c.code}>
                                        {c.name}:{' '}
                                        {c.old_price
                                            ? formatInr(c.old_price)
                                            : 'New'}{' '}
                                        → {formatInr(c.new_price)}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    ) : null}

                    {impact.period_price_changes &&
                    impact.period_price_changes.length > 0 ? (
                        <div>
                            <p className="mb-1 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                Period Price Overrides (
                                {impact.period_price_changes.length})
                            </p>
                            <ul className="space-y-1 text-xs">
                                {impact.period_price_changes.map((c) => (
                                    <li
                                        key={`${c.item_type}-${c.code}-${c.billing_period_code}`}
                                    >
                                        {c.name} ({c.billing_period_code}):{' '}
                                        {c.old_price
                                            ? formatInr(c.old_price)
                                            : 'Scaled'}{' '}
                                        →{' '}
                                        {c.new_price
                                            ? formatInr(c.new_price)
                                            : 'Removed'}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    ) : null}

                    {impact.capacity_rule_changes &&
                    impact.capacity_rule_changes.length > 0 ? (
                        <div>
                            <p className="mb-1 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                Included Capacity Rules (
                                {impact.capacity_rule_changes.length})
                            </p>
                            <ul className="space-y-1 text-xs">
                                {impact.capacity_rule_changes.map((c) => (
                                    <li key={c.code}>
                                        {c.name} ({c.resource_type}):{' '}
                                        {c.old_quantity ?? 'New'} (
                                        {c.old_strategy ?? '-'}) →{' '}
                                        {c.new_quantity} ({c.new_strategy})
                                    </li>
                                ))}
                            </ul>
                        </div>
                    ) : null}

                    {impact.addon_dependency_changes &&
                    impact.addon_dependency_changes.length > 0 ? (
                        <div>
                            <p className="mb-1 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                Add-on Dependencies (
                                {impact.addon_dependency_changes.length})
                            </p>
                            <ul className="space-y-1 text-xs">
                                {impact.addon_dependency_changes.map((c) => (
                                    <li key={c.code}>
                                        {c.name}:{' '}
                                        {c.old_dependencies?.parent_mode ??
                                            'new'}{' '}
                                        → {c.new_dependencies.parent_mode}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    ) : null}

                    {impact.discount_rule_changes.length > 0 ? (
                        <div>
                            <p className="mb-1 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                Discount Rules (
                                {impact.discount_rule_changes.length})
                            </p>
                            <ul className="space-y-1 text-xs">
                                {impact.discount_rule_changes.map((c) => (
                                    <li key={c.code}>
                                        {c.name}: {c.old_value ?? 'New'} →{' '}
                                        {c.new_value}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    ) : null}

                    {impact.contract_protection_summary ? (
                        <p className="text-xs text-muted-foreground">
                            Contract snapshot protection:{' '}
                            {
                                impact.contract_protection_summary
                                    .snapshot_protected_count
                            }
                            /
                            {
                                impact.contract_protection_summary
                                    .active_subscriptions_count
                            }{' '}
                            active contracts pinned to immutable snapshots.
                        </p>
                    ) : null}
                </div>
                <DialogFooter>
                    <Button type="button" onClick={onClose}>
                        Close Preview
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function PublishDraftDialog({
    target,
    onClose,
}: {
    target: { name: string; url: string; effective_from: string };
    onClose: () => void;
}) {
    const [effectiveFrom, setEffectiveFrom] = useState(target.effective_from);
    const [remark, setRemark] = useState('');
    const [processing, setProcessing] = useState(false);

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        setProcessing(true);
        router.post(
            target.url,
            {
                effective_from: effectiveFrom || null,
                remark,
            },
            {
                onFinish: () => setProcessing(false),
                onSuccess: onClose,
            },
        );
    };

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="max-w-md">
                <DialogHeader>
                    <DialogTitle>Publish {target.name}</DialogTitle>
                    <DialogDescription>
                        Activates this draft catalogue for future quotes and
                        renewals while preserving all existing contracted
                        subscriptions.
                    </DialogDescription>
                </DialogHeader>
                <form
                    id="publish-draft-form"
                    className="space-y-3"
                    onSubmit={submit}
                >
                    <div className="space-y-1">
                        <Label htmlFor="pub_eff">
                            Effective Date (blank = immediate)
                        </Label>
                        <Input
                            id="pub_eff"
                            type="date"
                            value={effectiveFrom}
                            onChange={(e) => setEffectiveFrom(e.target.value)}
                        />
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="pub_remark" required>
                            Publish Remark
                        </Label>
                        <Input
                            id="pub_remark"
                            required
                            value={remark}
                            onChange={(e) => setRemark(e.target.value)}
                            placeholder="Approval reference for publishing"
                        />
                    </div>
                </form>
                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        form="publish-draft-form"
                        disabled={processing || !remark.trim()}
                    >
                        Confirm & Publish
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function discountRuleTypeLabel(type: string): string {
    return (
        {
            bundle_tier: 'Bundle',
            billing_period: 'Billing Period',
            renewal: 'Renewal',
            capacity_tier: 'Capacity',
            mid_term_module: 'Mid-Term Module',
            custom_promotional: 'Custom',
        }[type] ?? type
    );
}

function discountMethodLabel(method: string): string {
    return (
        {
            percentage: 'Percentage',
            fixed_amount: 'Fixed Amount',
            extra_months: 'Extra Months',
        }[method] ?? method
    );
}

function discountStackingLabel(policy: string): string {
    return (
        {
            combine: 'Combine',
            mutually_exclusive: 'Use only one',
            highest_only: 'Highest only',
        }[policy] ?? policy
    );
}
