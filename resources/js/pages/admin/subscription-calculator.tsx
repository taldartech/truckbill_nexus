import { Head, Link } from '@inertiajs/react';
import { CheckCircle2, Copy, Printer, RotateCcw, XCircle } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { toast } from 'sonner';
import { FormSection } from '@/components/form-section';
import { PageShell } from '@/components/page-shell';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { getCsrfToken } from '@/lib/csrf';
import { formatPercent, formatQuantity } from '@/lib/display-format';
import { formatInr } from '@/lib/money';

type PlanOption = {
    id: string;
    name: string;
    annual_price: string;
    capacity_units: number;
};

type AddonOption = {
    id: string;
    code: string;
    name: string;
    annual_price: string;
    parent_mode?: string;
    required_parent_modules?: string[];
    required_parent_addon_codes?: string[];
    available_on_new_purchase?: boolean;
    available_on_renewal?: boolean;
};

type ModuleGroup = { value: string; label: string; plans: PlanOption[] };

type VersionOption = {
    id: string;
    code: string;
    name: string;
    status: string;
    is_active: boolean;
    modules: ModuleGroup[];
    addons: AddonOption[];
};

type TenureOption = {
    value: string;
    label: string;
    discount_percent: string;
    allow_new_purchase?: boolean;
    allow_renewal?: boolean;
};

type Props = {
    modules: ModuleGroup[];
    addons: AddonOption[];
    tenures: TenureOption[];
    catalogueVersions?: VersionOption[];
    activeCatalogueId?: string | null;
    companies?: { id: string; name: string; state_id: string | null }[];
    pricingPolicy?: {
        stacking_mode: string;
        monetary_cap_enabled: boolean;
        monetary_cap_percent: string;
    };
    states: { id: string; name: string }[];
    included: {
        branches: number;
        branches_unlimited?: boolean;
        users: number;
        seats_unlimited?: boolean;
        storage_gb: number;
        storage_unlimited?: boolean;
    };
    links: { quote: string; catalogue: string };
};

type Inputs = {
    catalogue_version_id: string;
    mode: 'initial' | 'renewal' | 'upgrade';
    as_of_date: string;
    company_id: string;
    plans: Record<string, string>;
    addon_ids: string[];
    tenure: string;
    total_branches: string;
    total_users: string;
    broker_lr_credits: string;
    partload_lr_credits: string;
    total_storage_gb: string;
    state_id: string;
    promo_code: string;
};

type LineItem = {
    item_type: 'plan' | 'addon';
    code: string;
    name: string;
    description: string;
    quantity: number;
    amount: string;
};

type AppliedRule = {
    id: string | null;
    code: string;
    name: string;
    rule_type: string;
    discount_method: string;
    discount_value: string;
    reason: string;
};

type RejectedRule = {
    id: string | null;
    code: string;
    name: string;
    rule_type: string;
    reason: string;
};

type CalculationResult = {
    quote: {
        mode: string;
        payable: boolean;
        validation_message: string | null;
        tenure_label: string;
        common_renewal_date: string;
        line_items: LineItem[];
        subtotal_amount: string;
        discount_amount: string;
        taxable_amount: string;
        total_payable: string;
        discount_details: {
            bundle_percent: string;
            tenure_percent: string;
            renewal_percent: string;
            mid_term_discount_percent: string;
            prorated: boolean;
            proration_days: number | null;
        };
        applied_rules?: AppliedRule[];
        rejected_rules?: RejectedRule[];
        effective_policy?: {
            stacking_mode: string;
            monetary_cap_enabled: boolean;
            monetary_cap_percent: string;
        };
        included_capacity: {
            included_branches: number;
            branches_unlimited?: boolean;
            included_seats: number;
            seats_unlimited?: boolean;
            purchased_branches: number;
            purchased_seats: number;
            total_branches: number | null;
            total_users: number | null;
            lr_credits_broker: number;
            lr_credits_partload: number;
            storage_gb: number | null;
            storage_unlimited?: boolean;
            ownfleet_vehicles: number | null;
        };
        gst: {
            configured: boolean;
            gst_rate_percent: string;
            cgst_amount: string;
            sgst_amount: string;
            igst_amount: string;
            total_tax_amount: string;
            is_inter_state: boolean;
        };
    };
    derived: { code: string; name: string; quantity: number }[];
    additional_charges: string;
    subscription_amount: string;
};

export default function SubscriptionCalculator({
    modules,
    addons,
    tenures,
    catalogueVersions = [],
    activeCatalogueId = null,
    companies = [],
    pricingPolicy,
    states,
    included,
    links,
}: Props) {
    const defaults: Inputs = useMemo(
        () => ({
            catalogue_version_id: activeCatalogueId ?? '',
            mode: 'initial',
            as_of_date: '',
            company_id: '',
            plans: {},
            addon_ids: [],
            tenure:
                tenures.find((t) => t.value === 'yearly')?.value ??
                tenures[0]?.value ??
                'yearly',
            total_branches: String(included.branches),
            total_users: String(included.users),
            broker_lr_credits: '',
            partload_lr_credits: '',
            total_storage_gb: String(included.storage_gb),
            state_id: '',
            promo_code: '',
        }),
        [included, activeCatalogueId, tenures],
    );
    const [inputs, setInputs] = useState<Inputs>(defaults);
    const [result, setResult] = useState<CalculationResult | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [loading, setLoading] = useState(false);

    const activeVersion = useMemo(
        () =>
            catalogueVersions.find(
                (v) => v.id === inputs.catalogue_version_id,
            ) ?? null,
        [catalogueVersions, inputs.catalogue_version_id],
    );

    const visibleModules = activeVersion ? activeVersion.modules : modules;
    const visibleAddons = activeVersion ? activeVersion.addons : addons;

    const selectedModules = useMemo(
        () =>
            Object.entries(inputs.plans)
                .filter(([, id]) => Boolean(id))
                .map(([mod]) => mod),
        [inputs.plans],
    );
    const selectedPlanIds = Object.values(inputs.plans).filter(Boolean);
    const hasBroker = Boolean(inputs.plans.broker);
    const hasPartload = Boolean(inputs.plans.partload);

    const visibleTenures = useMemo(
        () =>
            tenures.filter((t) =>
                inputs.mode === 'renewal'
                    ? t.allow_renewal !== false
                    : t.allow_new_purchase !== false,
            ),
        [tenures, inputs.mode],
    );

    useEffect(() => {
        if (selectedPlanIds.length === 0 && !inputs.company_id) {
            setResult(null);
            setError(null);

            return;
        }

        const controller = new AbortController();
        const timer = window.setTimeout(() => {
            setLoading(true);
            void fetch(links.quote, {
                method: 'POST',
                signal: controller.signal,
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({
                    plan_ids: selectedPlanIds,
                    addon_ids: inputs.addon_ids,
                    tenure: inputs.tenure,
                    mode: inputs.mode,
                    as_of_date: inputs.as_of_date || null,
                    simulated_company_id: inputs.company_id || null,
                    catalogue_version_id: inputs.catalogue_version_id || null,
                    total_branches: toInt(inputs.total_branches),
                    total_users: toInt(inputs.total_users),
                    broker_lr_credits: hasBroker
                        ? toInt(inputs.broker_lr_credits)
                        : null,
                    partload_lr_credits: hasPartload
                        ? toInt(inputs.partload_lr_credits)
                        : null,
                    total_storage_gb: toInt(inputs.total_storage_gb),
                    state_id: inputs.state_id || null,
                    promo_code: inputs.promo_code.trim() || null,
                }),
            })
                .then(async (response) => {
                    const payload = (await response.json()) as
                        | CalculationResult
                        | {
                              message?: string;
                              errors?: Record<string, string[]>;
                          };
                    if (!response.ok) {
                        const failure = payload as {
                            message?: string;
                            errors?: Record<string, string[]>;
                        };
                        const firstError = failure.errors
                            ? Object.values(failure.errors)[0]?.[0]
                            : undefined;
                        setError(
                            firstError ??
                                failure.message ??
                                'Unable to calculate.',
                        );
                        setResult(null);

                        return;
                    }
                    setError(null);
                    setResult(payload as CalculationResult);
                })
                .catch((reason: unknown) => {
                    if (
                        reason instanceof DOMException &&
                        reason.name === 'AbortError'
                    ) {
                        return;
                    }
                    setError('Connection error. Check your network and retry.');
                })
                .finally(() => setLoading(false));
        }, 220);

        return () => {
            controller.abort();
            window.clearTimeout(timer);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [JSON.stringify(inputs)]);

    const update = <K extends keyof Inputs>(key: K, value: Inputs[K]) =>
        setInputs((current) => ({ ...current, [key]: value }));

    const isAddonSatisfied = (addon: AddonOption): boolean => {
        const mode = addon.parent_mode ?? 'none';
        const reqMods = addon.required_parent_modules ?? [];
        if (mode === 'single' || mode === 'all_of') {
            return reqMods.every((m) => selectedModules.includes(m));
        }
        if (mode === 'any_of') {
            return reqMods.some((m) => selectedModules.includes(m));
        }

        return true;
    };

    const copySummary = () => {
        if (!result) {
            return;
        }
        void navigator.clipboard
            .writeText(summaryText(result))
            .then(() => toast.success('Summary copied.'))
            .catch(() => toast.error('Unable to copy the summary.'));
    };

    return (
        <>
            <Head title="Subscription Simulator & Calculator" />
            <PageShell
                title="Subscription Simulator"
                description="Simulate initial, mid-term upgrade, and renewal quotes across effective dates and draft or live catalogue versions. Zero persistence or payment side effects."
                actions={
                    <Button asChild variant="outline" size="sm">
                        <Link href={links.catalogue}>
                            Subscription Catalogue
                        </Link>
                    </Button>
                }
            >
                <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(340px,440px)] print:block">
                    <div className="space-y-6 print:hidden">
                        <FormSection
                            title="Simulation Context"
                            description="Test effective-dated rules, draft catalogues, or an existing company scenario."
                            columns={2}
                        >
                            <div className="space-y-1.5">
                                <Label htmlFor="sim_mode">Pricing Flow</Label>
                                <select
                                    id="sim_mode"
                                    value={inputs.mode}
                                    onChange={(e) =>
                                        update(
                                            'mode',
                                            e.target.value as Inputs['mode'],
                                        )
                                    }
                                    className="flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                >
                                    <option value="initial">
                                        Initial Purchase
                                    </option>
                                    <option value="renewal">Renewal</option>
                                    <option value="upgrade">
                                        Mid-Term Upgrade (Company required)
                                    </option>
                                </select>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="sim_as_of_date">
                                    Effective Pricing Date
                                </Label>
                                <Input
                                    id="sim_as_of_date"
                                    type="date"
                                    value={inputs.as_of_date}
                                    onChange={(e) =>
                                        update('as_of_date', e.target.value)
                                    }
                                />
                            </div>
                            {catalogueVersions.length > 0 ? (
                                <div className="space-y-1.5">
                                    <Label htmlFor="sim_version">
                                        Catalogue Version
                                    </Label>
                                    <select
                                        id="sim_version"
                                        value={inputs.catalogue_version_id}
                                        onChange={(e) =>
                                            setInputs((curr) => ({
                                                ...curr,
                                                catalogue_version_id:
                                                    e.target.value,
                                                plans: {},
                                                addon_ids: [],
                                            }))
                                        }
                                        className="flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    >
                                        {catalogueVersions.map((v) => (
                                            <option key={v.id} value={v.id}>
                                                {v.name} (
                                                {v.is_active
                                                    ? 'Live'
                                                    : v.status}
                                                )
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            ) : null}
                            {companies.length > 0 ? (
                                <div className="space-y-1.5">
                                    <Label htmlFor="sim_company_id">
                                        Existing Company (optional)
                                    </Label>
                                    <select
                                        id="sim_company_id"
                                        value={inputs.company_id}
                                        onChange={(e) =>
                                            update('company_id', e.target.value)
                                        }
                                        className="flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    >
                                        <option value="">
                                            Prospect (No Company)
                                        </option>
                                        {companies.map((c) => (
                                            <option key={c.id} value={c.id}>
                                                {c.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            ) : null}
                        </FormSection>

                        <FormSection title="Modules" columns={3}>
                            {visibleModules.map((module) => (
                                <div key={module.value} className="space-y-1.5">
                                    <Label htmlFor={`plan_${module.value}`}>
                                        {module.label}
                                    </Label>
                                    <select
                                        id={`plan_${module.value}`}
                                        value={inputs.plans[module.value] ?? ''}
                                        onChange={(e) =>
                                            update('plans', {
                                                ...inputs.plans,
                                                [module.value]: e.target.value,
                                            })
                                        }
                                        className="flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    >
                                        <option value="">Not included</option>
                                        {module.plans.map((plan) => (
                                            <option
                                                key={plan.id}
                                                value={plan.id}
                                            >
                                                {plan.name} ·{' '}
                                                {formatInr(plan.annual_price)}
                                                /yr
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            ))}
                        </FormSection>

                        <FormSection title="Add-ons" columns={3}>
                            {visibleAddons.map((addon) => {
                                const satisfied = isAddonSatisfied(addon);
                                const reqLabel =
                                    addon.required_parent_modules &&
                                    addon.required_parent_modules.length > 0
                                        ? addon.required_parent_modules.join(
                                              ', ',
                                          )
                                        : null;

                                return (
                                    <label
                                        key={addon.id}
                                        className={`flex items-start gap-2 text-sm ${
                                            satisfied ? '' : 'opacity-50'
                                        }`}
                                    >
                                        <input
                                            type="checkbox"
                                            className="mt-0.5 size-4 rounded border border-input"
                                            disabled={!satisfied}
                                            checked={inputs.addon_ids.includes(
                                                addon.id,
                                            )}
                                            onChange={(e) =>
                                                update(
                                                    'addon_ids',
                                                    e.target.checked
                                                        ? [
                                                              ...inputs.addon_ids,
                                                              addon.id,
                                                          ]
                                                        : inputs.addon_ids.filter(
                                                              (id) =>
                                                                  id !==
                                                                  addon.id,
                                                          ),
                                                )
                                            }
                                        />
                                        <span>
                                            {addon.name}
                                            <span className="block text-xs text-muted-foreground">
                                                {formatInr(addon.annual_price)}
                                                /yr
                                                {!satisfied && reqLabel
                                                    ? ` · Requires ${reqLabel}`
                                                    : ''}
                                            </span>
                                        </span>
                                    </label>
                                );
                            })}
                        </FormSection>

                        <FormSection
                            title="Requirements"
                            description={`Included baseline: ${included.branches_unlimited ? 'Unlimited' : included.branches} branches, ${included.seats_unlimited ? 'Unlimited' : included.users} users and ${included.storage_unlimited ? 'Unlimited' : `${included.storage_gb} GB`} storage.`}
                            columns={3}
                        >
                            <div className="space-y-1.5">
                                <Label htmlFor="tenure" required>
                                    Billing Period
                                </Label>
                                <select
                                    id="tenure"
                                    value={inputs.tenure}
                                    onChange={(e) =>
                                        update('tenure', e.target.value)
                                    }
                                    className="flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                >
                                    {visibleTenures.map((tenure) => (
                                        <option
                                            key={tenure.value}
                                            value={tenure.value}
                                        >
                                            {tenure.label}
                                            {Number(tenure.discount_percent) > 0
                                                ? ` (${formatPercent(tenure.discount_percent)} off)`
                                                : ''}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <NumberField
                                id="total_branches"
                                label="Total Branches"
                                value={inputs.total_branches}
                                onChange={(v) => update('total_branches', v)}
                            />
                            <NumberField
                                id="total_users"
                                label="Total Users"
                                value={inputs.total_users}
                                onChange={(v) => update('total_users', v)}
                            />
                            {hasBroker ? (
                                <NumberField
                                    id="broker_lr_credits"
                                    label="Broker LR Credits / year"
                                    value={inputs.broker_lr_credits}
                                    onChange={(v) =>
                                        update('broker_lr_credits', v)
                                    }
                                />
                            ) : null}
                            {hasPartload ? (
                                <NumberField
                                    id="partload_lr_credits"
                                    label="Partload LR Credits / year"
                                    value={inputs.partload_lr_credits}
                                    onChange={(v) =>
                                        update('partload_lr_credits', v)
                                    }
                                />
                            ) : null}
                            <NumberField
                                id="total_storage_gb"
                                label="Total Storage (GB)"
                                value={inputs.total_storage_gb}
                                onChange={(v) => update('total_storage_gb', v)}
                            />
                            <div className="space-y-1.5">
                                <Label htmlFor="state_id">Customer State</Label>
                                <select
                                    id="state_id"
                                    value={inputs.state_id}
                                    onChange={(e) =>
                                        update('state_id', e.target.value)
                                    }
                                    className="flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                >
                                    <option value="">Same as supplier</option>
                                    {states.map((state) => (
                                        <option key={state.id} value={state.id}>
                                            {state.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="promo_code">
                                    Promo Code (optional)
                                </Label>
                                <Input
                                    id="promo_code"
                                    value={inputs.promo_code}
                                    onChange={(e) =>
                                        update(
                                            'promo_code',
                                            e.target.value.toUpperCase(),
                                        )
                                    }
                                    placeholder="e.g. TRUCK10"
                                />
                            </div>
                        </FormSection>
                    </div>

                    <aside
                        aria-labelledby="calculator-summary-heading"
                        aria-busy={loading}
                        className="h-fit space-y-4 rounded-xl border border-border bg-card p-5 shadow-xs lg:sticky lg:top-4"
                    >
                        <div className="flex items-center justify-between gap-2">
                            <h2
                                id="calculator-summary-heading"
                                className="font-semibold"
                            >
                                Simulation Breakdown
                            </h2>
                            {loading ? <Spinner className="size-4" /> : null}
                        </div>

                        {pricingPolicy ? (
                            <div className="flex flex-wrap gap-1.5 text-xs">
                                <Badge variant="outline">
                                    Stacking: {pricingPolicy.stacking_mode}
                                </Badge>
                                <Badge variant="outline">
                                    Cap:{' '}
                                    {pricingPolicy.monetary_cap_enabled
                                        ? `${pricingPolicy.monetary_cap_percent}%`
                                        : 'Off'}
                                </Badge>
                            </div>
                        ) : null}

                        <SummaryBody result={result} error={error} />

                        <div className="flex flex-wrap gap-2 print:hidden">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => setInputs(defaults)}
                            >
                                <RotateCcw className="size-4" aria-hidden />
                                Reset
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={!result}
                                onClick={copySummary}
                            >
                                <Copy className="size-4" aria-hidden />
                                Copy Summary
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={!result}
                                onClick={() => window.print()}
                            >
                                <Printer className="size-4" aria-hidden />
                                Print
                            </Button>
                        </div>
                    </aside>
                </div>
            </PageShell>
        </>
    );
}

function NumberField({
    id,
    label,
    value,
    onChange,
}: {
    id: string;
    label: string;
    value: string;
    onChange: (value: string) => void;
}) {
    return (
        <div className="space-y-1.5">
            <Label htmlFor={id}>{label}</Label>
            <NumericInput
                decimals={2}
                min={0}
                id={id}
                value={value}
                onChange={onChange}
            />
        </div>
    );
}

function SummaryBody({
    result,
    error,
}: {
    result: CalculationResult | null;
    error: string | null;
}) {
    if (error) {
        return (
            <p role="alert" className="text-sm text-destructive">
                {error}
            </p>
        );
    }
    if (!result) {
        return (
            <p className="text-sm text-muted-foreground">
                Select at least one module to see the price and rule trace.
            </p>
        );
    }

    const { quote } = result;
    const capacity = quote.included_capacity;
    const gst = quote.gst;
    const plans = quote.line_items.filter((i) => i.item_type === 'plan');
    const addonItems = quote.line_items.filter((i) => i.item_type === 'addon');
    const appliedRules = quote.applied_rules ?? [];
    const rejectedRules = quote.rejected_rules ?? [];

    return (
        <div className="space-y-4 text-sm" data-testid="calculator-summary">
            <SummaryList title="Modules" items={plans} />
            {addonItems.length > 0 ? (
                <SummaryList
                    title="Add-ons & Additional Capacity"
                    items={addonItems}
                />
            ) : null}
            <div>
                <h3 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                    Effective Capacity
                </h3>
                <dl className="mt-1 grid grid-cols-2 gap-x-3 gap-y-1">
                    <dt>Branches</dt>
                    <dd className="text-right">
                        {capacity.branches_unlimited
                            ? 'Unlimited'
                            : `${capacity.included_branches} included + ${capacity.purchased_branches} additional`}
                    </dd>
                    <dt>Users</dt>
                    <dd className="text-right">
                        {capacity.seats_unlimited
                            ? 'Unlimited'
                            : `${capacity.included_seats} included + ${capacity.purchased_seats} additional`}
                    </dd>
                    {capacity.lr_credits_broker > 0 ? (
                        <>
                            <dt>Broker LR credits</dt>
                            <dd className="text-right">
                                {formatQuantity(capacity.lr_credits_broker)}
                            </dd>
                        </>
                    ) : null}
                    {capacity.lr_credits_partload > 0 ? (
                        <>
                            <dt>Partload LR credits</dt>
                            <dd className="text-right">
                                {formatQuantity(capacity.lr_credits_partload)}
                            </dd>
                        </>
                    ) : null}
                    {capacity.ownfleet_vehicles ? (
                        <>
                            <dt>OwnFleet vehicles</dt>
                            <dd className="text-right">
                                {capacity.ownfleet_vehicles}
                            </dd>
                        </>
                    ) : null}
                    <dt>Storage</dt>
                    <dd className="text-right">
                        {capacity.storage_unlimited
                            ? 'Unlimited'
                            : `${capacity.storage_gb ?? 0} GB`}
                    </dd>
                </dl>
            </div>

            <dl className="space-y-1 border-t border-border pt-3">
                <Row
                    label="Subscription Amount"
                    value={result.subscription_amount}
                />
                <Row
                    label="Additional Charges"
                    value={result.additional_charges}
                />
                <Row
                    label={`Discounts (multi-module ${formatPercent(quote.discount_details.bundle_percent)}, period ${formatPercent(quote.discount_details.tenure_percent)}${Number(quote.discount_details.renewal_percent) > 0 ? `, renewal ${formatPercent(quote.discount_details.renewal_percent)}` : ''})`}
                    value={`-${quote.discount_amount}`}
                />
                <Row label="Taxable Amount" value={quote.taxable_amount} />
                <div className="flex justify-between gap-3">
                    <dt>GST Rate</dt>
                    <dd>{formatPercent(gst.gst_rate_percent)}</dd>
                </div>
                {gst.is_inter_state ? (
                    <Row label="IGST" value={gst.igst_amount} />
                ) : (
                    <>
                        <Row label="CGST" value={gst.cgst_amount} />
                        <Row label="SGST" value={gst.sgst_amount} />
                    </>
                )}
                <Row label="GST Amount" value={gst.total_tax_amount} />
                <div className="flex justify-between gap-3 border-t border-border pt-2 text-base font-semibold">
                    <dt>Total Payable ({quote.tenure_label})</dt>
                    <dd data-testid="calculator-total">
                        {formatInr(quote.total_payable)}
                    </dd>
                </div>
            </dl>

            {appliedRules.length > 0 || rejectedRules.length > 0 ? (
                <div className="space-y-2 border-t border-border pt-3">
                    <h3 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                        Discount Rule Trace
                    </h3>
                    {appliedRules.map((r, idx) => (
                        <div
                            key={`${r.code}-${idx}`}
                            className="flex items-start gap-1.5 text-xs text-emerald-700 dark:text-emerald-400"
                        >
                            <CheckCircle2 className="mt-0.5 size-3.5 shrink-0" />
                            <span>
                                <strong>{r.name}</strong> ({r.discount_value}
                                {r.discount_method === 'percentage' ? '%' : ''})
                            </span>
                        </div>
                    ))}
                    {rejectedRules.map((r, idx) => (
                        <div
                            key={`${r.code}-rej-${idx}`}
                            className="flex items-start gap-1.5 text-xs text-muted-foreground"
                        >
                            <XCircle className="mt-0.5 size-3.5 shrink-0" />
                            <span>
                                <strong>{r.name}:</strong> {r.reason}
                            </span>
                        </div>
                    ))}
                </div>
            ) : null}

            {!gst.configured ? (
                <p className="text-xs text-muted-foreground">
                    No active Billing Profile — GST is not applied.
                </p>
            ) : null}
            {quote.validation_message ? (
                <p className="text-xs text-destructive">
                    {quote.validation_message}
                </p>
            ) : null}
        </div>
    );
}

function SummaryList({ title, items }: { title: string; items: LineItem[] }) {
    return (
        <div>
            <h3 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                {title}
            </h3>
            <ul className="mt-1 space-y-1">
                {items.map((item) => (
                    <li
                        key={`${item.code}-${item.description}`}
                        className="flex justify-between gap-3"
                    >
                        <span>{item.description}</span>
                        <span className="shrink-0">
                            {formatInr(item.amount)}
                        </span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

function Row({ label, value }: { label: string; value: string }) {
    const negative = value.startsWith('-');

    return (
        <div className="flex justify-between gap-3">
            <dt>{label}</dt>
            <dd>
                {negative ? '−' : ''}
                {formatInr(negative ? value.slice(1) : value)}
            </dd>
        </div>
    );
}

function toInt(value: string): number | null {
    const parsed = Number.parseInt(value, 10);

    return Number.isNaN(parsed) ? null : Math.max(0, parsed);
}

function summaryText(result: CalculationResult): string {
    const { quote } = result;
    const lines = [
        `TruckBill subscription estimate (${quote.tenure_label})`,
        ...quote.line_items.map(
            (item) => `- ${item.description}: ${formatInr(item.amount)}`,
        ),
        `Subscription amount: ${formatInr(result.subscription_amount)}`,
        `Additional charges: ${formatInr(result.additional_charges)}`,
        `Discounts: -${formatInr(quote.discount_amount)}`,
        `Taxable amount: ${formatInr(quote.taxable_amount)}`,
        `GST (${formatPercent(quote.gst.gst_rate_percent)}): ${formatInr(quote.gst.total_tax_amount)}`,
        `Total payable: ${formatInr(quote.total_payable)}`,
    ];

    return lines.join('\n');
}
