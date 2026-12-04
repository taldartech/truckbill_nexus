import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    CheckCircle2,
    CreditCard,
    Lock,
    Minus,
    Plus,
    RefreshCw,
    ShieldCheck,
    Sparkles,
} from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { OwnerPageHeader } from '@/components/owner/owner-page-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { getCsrfToken } from '@/lib/csrf';
import { formatDisplayDateSmart } from '@/lib/dates';
import { formatAmount, formatPercent } from '@/lib/display-format';

type Plan = {
    id: string;
    module: string;
    name: string;
    annual_price: string;
    period_prices?: Record<string, string>;
    capacity_units: number | null;
    subscribed: boolean;
};

type Addon = {
    id: string;
    code: string;
    addon_type?: string;
    parent_mode?: string;
    required_parent_modules?: string[];
    required_parent_addon_codes?: string[];
    charge_type?: string;
    name: string;
    description?: string | null;
    annual_price: string;
    period_prices?: Record<string, string>;
    unit_label: string | null;
    is_quantifiable: boolean;
    min_quantity?: number;
    max_quantity?: number | null;
    quantity_increment?: number;
    available_on_new_purchase?: boolean;
    available_on_renewal?: boolean;
    credit_units_per_unit: number;
    storage_bytes_per_unit: number;
    subscribed: boolean;
};

type TenureOption = {
    value: string;
    label: string;
    months: number;
    duration_unit?: string;
    duration_value?: number;
    duration_days?: number | null;
    instalment_count?: number;
    discount_percent: string;
    allow_new_purchase?: boolean;
    allow_renewal?: boolean;
};

type QuoteLineItem = {
    item_type: string;
    id: string;
    code?: string;
    name: string;
    description: string;
    quantity: number;
    amount: string;
    currency: string;
};

type AppliedRule = {
    id: string | null;
    code: string;
    name: string;
    rule_type: string;
    discount_method: string;
    discount_value: string;
    reason?: string;
};

type Quote = {
    mode: 'initial' | 'upgrade' | 'renewal';
    payable: boolean;
    validation_message: string | null;
    currency: string;
    tenure: string;
    tenure_label: string;
    service_period_start: string;
    service_period_end: string;
    common_renewal_date: string;
    quote_token?: string | null;
    quote_expires_at?: string | null;
    already_subscribed_modules: { module: string; name: string }[];
    already_subscribed_addons: {
        code: string;
        name: string;
        quantity: number;
    }[];
    line_items: QuoteLineItem[];
    subtotal_amount: string;
    discount_amount: string;
    taxable_amount: string;
    discount_details: {
        bundle_percent: string;
        tenure_percent: string;
        renewal_percent: string;
        mid_term_discount_percent: string;
        prorated: boolean;
        proration_days: number | null;
    };
    applied_rules?: AppliedRule[];
    effective_policy?: {
        promo_codes_enabled?: boolean;
        stacking_mode?: string;
        proration_enabled?: boolean;
    } | null;
    included_capacity: {
        total_branches: number | null;
        branches_unlimited?: boolean;
        total_users: number | null;
        seats_unlimited?: boolean;
        ownfleet_vehicles: number | null;
        vehicles_unlimited?: boolean;
        lr_credits_broker: number;
        lr_credits_partload: number;
        storage_gb: number | null;
        storage_unlimited?: boolean;
    };
    gst: {
        configured: boolean;
        gst_rate_percent: string;
        cgst_amount: string;
        sgst_amount: string;
        igst_amount: string;
        total_tax_amount: string;
        place_of_supply_state: string | null;
        is_inter_state: boolean;
    };
    total_payable: string;
    billing_profile_configured: boolean;
};

type Props = {
    company: { id: string; name: string; status: string };
    companyOptions: {
        id: string;
        name: string;
        status: string;
        purchase_url: string;
    }[];
    canManage: boolean;
    lifecycle: {
        status: string;
        trial_ends_at: string | null;
        common_renewal_date: string | null;
    };
    plans: Plan[];
    addons: Addon[];
    tenureOptions: TenureOption[];
    initialQuote: Quote | null;
    customerBilling: {
        legal_name: string;
        registered_address: string | null;
        city: string | null;
        state: string | null;
        pin_code: string | null;
        gstin: string | null;
        pan: string | null;
        contact_number: string | null;
        email: string | null;
    };
    onlineCheckoutAvailable?: boolean;
    paymentGateway?: string;
    paymentUnavailableReason?: string | null;
    links: {
        quote: string;
        purchase: string;
        company_settings: string;
        payments: string;
        invoices: string;
        subscriptions: string;
    };
};

const MODULE_META: Record<string, { label: string; subtitle: string }> = {
    broker: {
        label: 'Broker Operations',
        subtitle: 'FTL Bilty, Lorry Hire, Vouchers & Customer Billing',
    },
    ownfleet: {
        label: 'OwnFleet Management',
        subtitle: 'Vehicles, Trips, Fuel, Tyres, Maintenance & Driver Ledgers',
    },
    partload: {
        label: 'Partload Logistics',
        subtitle: 'Consignment Bookings, Hub Manifests, Delivery & Billing',
    },
};

function readXsrfCookie(): string {
    const match = document.cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='));

    return match ? decodeURIComponent(match.split('=')[1] ?? '') : '';
}

function isAddonEligible(
    addon: Addon,
    activeModules: Set<string>,
    activeAddonCodes: Set<string>,
    mode: 'initial' | 'upgrade' | 'renewal',
): { eligible: boolean; reason: string | null } {
    if (mode === 'renewal' && addon.available_on_renewal === false) {
        return { eligible: false, reason: 'Unavailable on renewal' };
    }
    if (mode !== 'renewal' && addon.available_on_new_purchase === false) {
        return { eligible: false, reason: 'Available on renewal only' };
    }

    const parentMode = addon.parent_mode ?? 'none';
    const reqModules = addon.required_parent_modules ?? [];
    const reqAddons = addon.required_parent_addon_codes ?? [];

    if (parentMode === 'single' || parentMode === 'all_of') {
        const missing = reqModules.filter((m) => !activeModules.has(m));
        if (missing.length > 0) {
            return {
                eligible: false,
                reason: `Requires ${missing.map((m) => MODULE_META[m]?.label.split(' ')[0] ?? m).join(' + ')}`,
            };
        }
    } else if (parentMode === 'any_of') {
        if (
            reqModules.length > 0 &&
            !reqModules.some((m) => activeModules.has(m))
        ) {
            return {
                eligible: false,
                reason: `Requires ${reqModules.map((m) => MODULE_META[m]?.label.split(' ')[0] ?? m).join(' or ')}`,
            };
        }
    } else if (parentMode === 'parent_addon') {
        const missingAddons = reqAddons.filter((c) => !activeAddonCodes.has(c));
        if (missingAddons.length > 0) {
            return {
                eligible: false,
                reason: `Requires add-on: ${missingAddons.join(', ')}`,
            };
        }
    }

    return { eligible: true, reason: null };
}

export default function SubscriptionPurchase({
    company,
    companyOptions,
    canManage,
    lifecycle,
    plans,
    addons,
    tenureOptions,
    initialQuote,
    customerBilling,
    onlineCheckoutAvailable = true,
    paymentUnavailableReason = null,
    links,
}: Props) {
    const { flash, errors } = usePage<{
        flash?: { success?: string | null };
        errors?: { purchase?: string };
    }>().props;

    const isActivePaid = Boolean(lifecycle.common_renewal_date);
    const [mode, setMode] = useState<'initial' | 'upgrade' | 'renewal'>(
        initialQuote?.mode ?? (isActivePaid ? 'upgrade' : 'initial'),
    );
    const [selectedPlansByModule, setSelectedPlansByModule] = useState<
        Record<string, string>
    >(() => {
        const init: Record<string, string> = {};
        if (mode === 'renewal') {
            for (const plan of plans) {
                if (plan.subscribed) {
                    init[plan.module] = plan.id;
                }
            }
        }

        return init;
    });
    const [selectedAddonIds, setSelectedAddonIds] = useState<string[]>([]);
    const [addonQuantities, setAddonQuantities] = useState<
        Record<string, number>
    >({});
    const [tenure, setTenure] = useState<string>(
        initialQuote?.tenure ?? tenureOptions[0]?.value ?? 'yearly',
    );
    const [promoCode, setPromoCode] = useState<string>('');
    const [quote, setQuote] = useState<Quote | null>(initialQuote);
    const [loadingQuote, setLoadingQuote] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [quoteError, setQuoteError] = useState<string | null>(null);
    const [refreshTick, setRefreshTick] = useState(0);
    const mountedRef = useRef(false);

    const eligibleTenures = useMemo(() => {
        if (mode === 'upgrade') {
            return tenureOptions;
        }

        const filtered = tenureOptions.filter((opt) =>
            mode === 'renewal'
                ? opt.allow_renewal !== false
                : opt.allow_new_purchase !== false,
        );

        return filtered.length > 0 ? filtered : tenureOptions;
    }, [tenureOptions, mode]);

    useEffect(() => {
        if (eligibleTenures.length === 0) {
            return;
        }
        if (!eligibleTenures.some((t) => t.value === tenure)) {
            setTenure(eligibleTenures[0].value);
        }
    }, [eligibleTenures, tenure]);

    const activeModules = useMemo(() => {
        const set = new Set<string>();
        for (const p of plans) {
            if (p.subscribed) {
                set.add(p.module);
            }
        }
        for (const [mod, planId] of Object.entries(selectedPlansByModule)) {
            if (planId) {
                set.add(mod);
            }
        }

        return set;
    }, [plans, selectedPlansByModule]);

    const activeAddonCodes = useMemo(() => {
        const set = new Set<string>();
        for (const addon of addons) {
            if (addon.subscribed && mode !== 'renewal') {
                set.add(addon.code);
            }
            if (selectedAddonIds.includes(addon.id)) {
                set.add(addon.code);
            }
        }

        return set;
    }, [addons, selectedAddonIds, mode]);

    const plansByModule = useMemo(() => {
        const grouped: Record<string, Plan[]> = {};
        for (const plan of plans) {
            grouped[plan.module] = grouped[plan.module] ?? [];
            grouped[plan.module].push(plan);
        }

        return grouped;
    }, [plans]);

    const selectedPlanIds = useMemo(
        () => Object.values(selectedPlansByModule).filter(Boolean),
        [selectedPlansByModule],
    );

    const addonGroups = useMemo(() => {
        const moduleSpecific: Addon[] = [];
        const globalAndCapacity: Addon[] = [];

        for (const addon of addons) {
            const pMode = addon.parent_mode ?? 'none';
            if (pMode === 'none') {
                globalAndCapacity.push(addon);
            } else {
                moduleSpecific.push(addon);
            }
        }

        return { moduleSpecific, globalAndCapacity };
    }, [addons]);

    // Auto-deselect dependent add-ons cleanly when parent modules or add-ons are deselected.
    useEffect(() => {
        const toDrop = new Set<string>();
        for (const id of selectedAddonIds) {
            const addon = addons.find((a) => a.id === id);
            if (!addon) {
                continue;
            }
            const { eligible } = isAddonEligible(
                addon,
                activeModules,
                activeAddonCodes,
                mode,
            );
            if (!eligible) {
                toDrop.add(id);
            }
        }

        if (toDrop.size > 0) {
            setSelectedAddonIds((prev) => prev.filter((id) => !toDrop.has(id)));
            setAddonQuantities((prev) => {
                const next = { ...prev };
                for (const id of toDrop) {
                    delete next[id];
                }

                return next;
            });
        }
    }, [activeModules, activeAddonCodes, addons, mode, selectedAddonIds]);

    const fetchQuote = useCallback(
        async (signal?: AbortSignal) => {
            setLoadingQuote(true);
            setQuoteError(null);
            try {
                const csrf = getCsrfToken();
                const xsrf = readXsrfCookie();
                const res = await fetch(links.quote, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        ...(csrf ? { 'X-CSRF-TOKEN': csrf } : {}),
                        ...(xsrf ? { 'X-XSRF-TOKEN': xsrf } : {}),
                    },
                    body: JSON.stringify({
                        plan_ids: selectedPlanIds,
                        addon_ids: selectedAddonIds,
                        addon_quantities: addonQuantities,
                        tenure,
                        mode,
                        promo_code: promoCode.trim() || null,
                    }),
                    signal,
                });
                const data = (await res.json()) as Quote & {
                    message?: string;
                };
                if (!res.ok) {
                    setQuoteError(data.message ?? 'Unable to calculate quote.');
                } else {
                    setQuote(data);
                }
            } catch (err) {
                if ((err as Error).name !== 'AbortError') {
                    setQuoteError('Unable to refresh server pricing.');
                }
            } finally {
                setLoadingQuote(false);
            }
        },
        [
            selectedPlanIds,
            selectedAddonIds,
            addonQuantities,
            tenure,
            mode,
            promoCode,
            links.quote,
        ],
    );

    useEffect(() => {
        if (!mountedRef.current) {
            mountedRef.current = true;

            return;
        }

        const controller = new AbortController();
        const timer = window.setTimeout(() => {
            void fetchQuote(controller.signal);
        }, 160);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [fetchQuote, refreshTick]);

    const togglePlan = (plan: Plan) => {
        if (plan.subscribed && mode !== 'renewal') {
            return;
        }
        setSelectedPlansByModule((prev) => {
            const current = prev[plan.module];
            if (current === plan.id) {
                const copy = { ...prev };
                delete copy[plan.module];

                return copy;
            }

            return { ...prev, [plan.module]: plan.id };
        });
    };

    const toggleAddon = (addon: Addon) => {
        if (addon.subscribed && mode !== 'renewal') {
            return;
        }
        setSelectedAddonIds((prev) => {
            if (prev.includes(addon.id)) {
                return prev.filter((id) => id !== addon.id);
            }
            const minQty = Math.max(1, addon.min_quantity ?? 1);
            if (addon.is_quantifiable && !(addon.id in addonQuantities)) {
                setAddonQuantities((q) => ({ ...q, [addon.id]: minQty }));
            }

            return [...prev, addon.id];
        });
    };

    const stepAddonQuantity = (addon: Addon, direction: 'inc' | 'dec') => {
        const minQty = Math.max(1, addon.min_quantity ?? 1);
        const maxQty = addon.max_quantity ?? 500;
        const step = Math.max(1, addon.quantity_increment ?? 1);
        const current = addonQuantities[addon.id] ?? 0;

        let nextQty = 0;
        if (direction === 'inc') {
            nextQty = current <= 0 ? minQty : Math.min(maxQty, current + step);
        } else {
            nextQty = current - step < minQty ? 0 : current - step;
        }

        setAddonQuantities((prev) => ({ ...prev, [addon.id]: nextQty }));
        setSelectedAddonIds((prev) => {
            if (nextQty > 0 && !prev.includes(addon.id)) {
                return [...prev, addon.id];
            }
            if (nextQty <= 0) {
                return prev.filter((id) => id !== addon.id);
            }

            return prev;
        });
    };

    const handleSubmit = () => {
        if (!canManage || !quote?.payable || submitting) {
            return;
        }
        setSubmitting(true);
        router.post(
            links.purchase,
            {
                plan_ids: selectedPlanIds,
                addon_ids: selectedAddonIds,
                addon_quantities: addonQuantities,
                tenure,
                mode,
                promo_code: promoCode.trim() || null,
                quote_token: quote.quote_token ?? null,
            },
            {
                onFinish: () => setSubmitting(false),
            },
        );
    };

    const promoEnabled = quote?.effective_policy?.promo_codes_enabled !== false;
    const singlePeriodOnly = mode !== 'upgrade' && eligibleTenures.length === 1;
    const selectedTenureOption = eligibleTenures.find(
        (opt) => opt.value === tenure,
    );
    const hasDiscount = Number(quote?.discount_amount ?? 0) > 0;

    return (
        <>
            <Head title={`Subscribe · ${company.name}`} />
            <OwnerPageHeader
                title="Subscription Purchase"
                description="Choose modules, period, and optional add-ons. All pricing and GST are calculated authoritatively on the server."
                breadcrumbs={[
                    { label: 'Subscriptions', href: links.subscriptions },
                    { label: company.name },
                    { label: 'Purchase' },
                ]}
                actions={
                    <div className="flex flex-wrap items-center gap-2">
                        <Button asChild variant="outline" size="sm">
                            <Link href={links.payments}>Payment History</Link>
                        </Button>
                        <Button asChild variant="outline" size="sm">
                            <Link href={links.invoices}>Invoices</Link>
                        </Button>
                    </div>
                }
            >
                {flash?.success ? (
                    <p
                        role="status"
                        className="rounded-lg border border-emerald-500/40 bg-emerald-500/10 px-4 py-2.5 text-sm font-medium"
                    >
                        {flash.success}
                    </p>
                ) : null}

                {!onlineCheckoutAvailable ? (
                    <div
                        className="rounded-lg border border-amber-500/40 bg-amber-500/10 px-4 py-2.5 text-sm text-amber-900 dark:text-amber-200"
                        role="status"
                    >
                        {paymentUnavailableReason ??
                            'Online subscription checkout is currently unavailable. Contact support for verified invoice activation.'}
                    </div>
                ) : null}

                {errors?.purchase ? (
                    <div
                        className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-destructive/40 bg-destructive/10 px-4 py-2.5 text-sm text-destructive"
                        role="alert"
                    >
                        <span>{errors.purchase}</span>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => setRefreshTick((n) => n + 1)}
                        >
                            <RefreshCw className="mr-1.5 size-3.5" />
                            Refresh Quote
                        </Button>
                    </div>
                ) : null}

                {/* Explicit Company Selector */}
                <section className="flex flex-col gap-3 rounded-xl border border-border bg-card p-4 shadow-xs sm:flex-row sm:items-center sm:justify-between">
                    <div className="flex flex-1 flex-col gap-1.5 sm:max-w-sm">
                        <Label htmlFor="purchase_company" required>
                            Purchasing Company
                        </Label>
                        <select
                            id="purchase_company"
                            required
                            value={company.id}
                            onChange={(e) => {
                                const target = companyOptions.find(
                                    (c) => c.id === e.target.value,
                                );
                                if (target) {
                                    router.visit(target.purchase_url);
                                }
                            }}
                            className="flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                        >
                            {companyOptions.map((opt) => (
                                <option key={opt.id} value={opt.id}>
                                    {opt.name} ({opt.status})
                                </option>
                            ))}
                        </select>
                    </div>

                    <div className="flex flex-wrap items-center gap-2 text-xs">
                        <Badge variant="outline" className="capitalize">
                            Status: {lifecycle.status.replaceAll('_', ' ')}
                        </Badge>
                        {lifecycle.trial_ends_at ? (
                            <Badge variant="secondary">
                                Trial ends{' '}
                                {formatDisplayDateSmart(
                                    lifecycle.trial_ends_at,
                                )}
                            </Badge>
                        ) : null}
                        {lifecycle.common_renewal_date ? (
                            <Badge variant="secondary">
                                Common Renewal:{' '}
                                {formatDisplayDateSmart(
                                    lifecycle.common_renewal_date,
                                )}
                            </Badge>
                        ) : null}
                        {isActivePaid ? (
                            <div className="inline-flex rounded-md border border-border bg-muted/40 p-0.5">
                                <button
                                    type="button"
                                    onClick={() => setMode('upgrade')}
                                    className={`rounded px-2.5 py-1 text-xs font-medium ${
                                        mode === 'upgrade'
                                            ? 'bg-background shadow-xs'
                                            : 'text-muted-foreground'
                                    }`}
                                >
                                    Add Modules / Add-ons
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setMode('renewal')}
                                    className={`rounded px-2.5 py-1 text-xs font-medium ${
                                        mode === 'renewal'
                                            ? 'bg-background shadow-xs'
                                            : 'text-muted-foreground'
                                    }`}
                                >
                                    Renew Subscription
                                </button>
                            </div>
                        ) : null}
                    </div>
                </section>

                <div className="grid gap-6 lg:grid-cols-12">
                    {/* Left Column: 1. Modules, 2. Billing Period, 3. Contextual Add-ons, 4. Billing Snapshot */}
                    <div className="space-y-6 lg:col-span-7 xl:col-span-8">
                        {/* Step 1: Select Modules */}
                        <section className="space-y-3 rounded-xl border border-border bg-card p-4 shadow-xs">
                            <div>
                                <h2 className="text-base font-semibold">
                                    1. Select Modules
                                </h2>
                                <p className="text-xs text-muted-foreground">
                                    {mode === 'upgrade'
                                        ? 'Active modules stay unlocked. New modules are billed to your common renewal date.'
                                        : 'Pick the operational workflows your team uses.'}
                                </p>
                            </div>

                            <div className="grid gap-3 md:grid-cols-3">
                                {['broker', 'ownfleet', 'partload'].map(
                                    (mod) => {
                                        const modPlans =
                                            plansByModule[mod] ?? [];
                                        if (modPlans.length === 0) {
                                            return null;
                                        }
                                        const meta = MODULE_META[mod] ?? {
                                            label: mod,
                                            subtitle: '',
                                        };

                                        return (
                                            <div
                                                key={mod}
                                                className="flex flex-col gap-2 rounded-lg border border-border/80 bg-muted/15 p-3"
                                            >
                                                <div>
                                                    <p className="text-sm font-semibold">
                                                        {meta.label}
                                                    </p>
                                                    <p className="text-[11px] text-muted-foreground">
                                                        {meta.subtitle}
                                                    </p>
                                                </div>
                                                <div className="space-y-2">
                                                    {modPlans.map((plan) => {
                                                        const checked =
                                                            selectedPlansByModule[
                                                                mod
                                                            ] === plan.id ||
                                                            (plan.subscribed &&
                                                                mode !==
                                                                    'renewal');
                                                        const periodOverride =
                                                            plan
                                                                .period_prices?.[
                                                                tenure
                                                            ];

                                                        return (
                                                            <button
                                                                key={plan.id}
                                                                type="button"
                                                                disabled={
                                                                    plan.subscribed &&
                                                                    mode !==
                                                                        'renewal'
                                                                }
                                                                onClick={() =>
                                                                    togglePlan(
                                                                        plan,
                                                                    )
                                                                }
                                                                className={`flex w-full items-start justify-between gap-2 rounded-md border p-2.5 text-left text-xs transition ${
                                                                    checked
                                                                        ? 'border-primary bg-primary/8'
                                                                        : 'border-border bg-background hover:border-primary/50'
                                                                } ${
                                                                    plan.subscribed &&
                                                                    mode !==
                                                                        'renewal'
                                                                        ? 'cursor-default opacity-80'
                                                                        : ''
                                                                }`}
                                                            >
                                                                <div className="space-y-0.5">
                                                                    <p className="font-medium text-foreground">
                                                                        {
                                                                            plan.name
                                                                        }
                                                                    </p>
                                                                    {plan.capacity_units ? (
                                                                        <p className="text-[11px] text-muted-foreground">
                                                                            {mod ===
                                                                            'ownfleet'
                                                                                ? `Up to ${plan.capacity_units} vehicles`
                                                                                : `${plan.capacity_units} LR credits/yr`}
                                                                        </p>
                                                                    ) : null}
                                                                    {plan.subscribed ? (
                                                                        <span className="inline-flex items-center gap-1 text-[11px] font-medium text-emerald-700 dark:text-emerald-400">
                                                                            <CheckCircle2 className="h-3 w-3" />
                                                                            Subscribed
                                                                        </span>
                                                                    ) : null}
                                                                </div>
                                                                <span className="font-semibold whitespace-nowrap">
                                                                    {periodOverride
                                                                        ? formatAmount(
                                                                              periodOverride,
                                                                          )
                                                                        : `${formatAmount(plan.annual_price)}/yr`}
                                                                </span>
                                                            </button>
                                                        );
                                                    })}
                                                </div>
                                            </div>
                                        );
                                    },
                                )}
                            </div>
                        </section>

                        {/* Step 2: Billing Period */}
                        <section className="space-y-3 rounded-xl border border-border bg-card p-4 shadow-xs">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <h2 className="text-base font-semibold">
                                        2. Billing Period
                                    </h2>
                                    <p className="text-xs text-muted-foreground">
                                        {mode === 'upgrade'
                                            ? 'Aligned automatically to your active common renewal date.'
                                            : singlePeriodOnly
                                              ? 'Only one billing period is enabled for this flow and is selected automatically.'
                                              : 'Select how frequently you would like to be billed.'}
                                    </p>
                                </div>
                                {singlePeriodOnly && selectedTenureOption ? (
                                    <Badge variant="secondary">
                                        {selectedTenureOption.label}
                                    </Badge>
                                ) : null}
                            </div>

                            {mode === 'upgrade' ? (
                                <p className="rounded-md border border-border bg-muted/30 px-3 py-2 text-xs">
                                    Aligned to Common Renewal Date:{' '}
                                    <strong>
                                        {formatDisplayDateSmart(
                                            lifecycle.common_renewal_date,
                                        )}
                                    </strong>
                                </p>
                            ) : !singlePeriodOnly ? (
                                <div className="grid gap-2 sm:grid-cols-3">
                                    {eligibleTenures.map((opt) => (
                                        <button
                                            key={opt.value}
                                            type="button"
                                            onClick={() => setTenure(opt.value)}
                                            className={`flex flex-col items-start rounded-lg border p-2.5 text-left text-xs transition ${
                                                tenure === opt.value
                                                    ? 'border-primary bg-primary/8'
                                                    : 'border-border hover:border-primary/50'
                                            }`}
                                        >
                                            <span className="font-semibold">
                                                {opt.label}
                                            </span>
                                            <span className="text-[11px] text-muted-foreground">
                                                {Number(opt.discount_percent) >
                                                0
                                                    ? `${formatPercent(opt.discount_percent)} period savings`
                                                    : `${opt.months} mo`}
                                            </span>
                                        </button>
                                    ))}
                                </div>
                            ) : null}
                        </section>

                        {/* Step 3: Contextual Add-ons */}
                        <section className="space-y-4 rounded-xl border border-border bg-card p-4 shadow-xs">
                            <div>
                                <h2 className="text-base font-semibold">
                                    3. Add-ons & Extra Capacity
                                </h2>
                                <p className="text-xs text-muted-foreground">
                                    Optional capabilities and capacity packs.
                                    Module add-ons unlock when their parent
                                    module is selected.
                                </p>
                            </div>

                            {addonGroups.moduleSpecific.length > 0 ? (
                                <div className="space-y-2">
                                    <h3 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                        Module-Specific Add-ons
                                    </h3>
                                    <div className="grid gap-3 sm:grid-cols-2">
                                        {addonGroups.moduleSpecific.map(
                                            (addon) => (
                                                <AddonCard
                                                    key={addon.id}
                                                    addon={addon}
                                                    mode={mode}
                                                    tenure={tenure}
                                                    activeModules={
                                                        activeModules
                                                    }
                                                    activeAddonCodes={
                                                        activeAddonCodes
                                                    }
                                                    selected={selectedAddonIds.includes(
                                                        addon.id,
                                                    )}
                                                    qty={
                                                        addonQuantities[
                                                            addon.id
                                                        ] ?? 0
                                                    }
                                                    onToggle={() =>
                                                        toggleAddon(addon)
                                                    }
                                                    onStep={(dir) =>
                                                        stepAddonQuantity(
                                                            addon,
                                                            dir,
                                                        )
                                                    }
                                                />
                                            ),
                                        )}
                                    </div>
                                </div>
                            ) : null}

                            {addonGroups.globalAndCapacity.length > 0 ? (
                                <div className="space-y-2">
                                    <h3 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                        Global & Capacity Add-ons
                                    </h3>
                                    <div className="grid gap-3 sm:grid-cols-2">
                                        {addonGroups.globalAndCapacity.map(
                                            (addon) => (
                                                <AddonCard
                                                    key={addon.id}
                                                    addon={addon}
                                                    mode={mode}
                                                    tenure={tenure}
                                                    activeModules={
                                                        activeModules
                                                    }
                                                    activeAddonCodes={
                                                        activeAddonCodes
                                                    }
                                                    selected={selectedAddonIds.includes(
                                                        addon.id,
                                                    )}
                                                    qty={
                                                        addonQuantities[
                                                            addon.id
                                                        ] ?? 0
                                                    }
                                                    onToggle={() =>
                                                        toggleAddon(addon)
                                                    }
                                                    onStep={(dir) =>
                                                        stepAddonQuantity(
                                                            addon,
                                                            dir,
                                                        )
                                                    }
                                                />
                                            ),
                                        )}
                                    </div>
                                </div>
                            ) : null}
                        </section>

                        {/* Customer Billing Info Snapshot */}
                        <section className="space-y-2 rounded-xl border border-border bg-card p-4 shadow-xs">
                            <div className="flex items-center justify-between gap-2">
                                <h2 className="text-base font-semibold">
                                    4. Billing Entity Review
                                </h2>
                                <Link
                                    href={links.company_settings}
                                    className="text-xs font-medium text-primary hover:underline"
                                >
                                    Edit in Company Settings
                                </Link>
                            </div>
                            <dl className="grid gap-2 text-xs sm:grid-cols-2">
                                <div>
                                    <dt className="text-muted-foreground">
                                        Legal Company Name
                                    </dt>
                                    <dd className="font-medium">
                                        {customerBilling.legal_name}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">
                                        GSTIN / PAN
                                    </dt>
                                    <dd className="font-mono">
                                        {customerBilling.gstin ||
                                            'Unregistered'}
                                        {customerBilling.pan
                                            ? ` · ${customerBilling.pan}`
                                            : ''}
                                    </dd>
                                </div>
                                <div className="sm:col-span-2">
                                    <dt className="text-muted-foreground">
                                        Registered Address
                                    </dt>
                                    <dd>
                                        {[
                                            customerBilling.registered_address,
                                            customerBilling.city,
                                            customerBilling.state,
                                            customerBilling.pin_code,
                                        ]
                                            .filter(Boolean)
                                            .join(', ') ||
                                            'Update company address in Company Settings if needed.'}
                                    </dd>
                                </div>
                            </dl>
                        </section>
                    </div>

                    {/* Right Column: Sticky Authoritative Order Summary */}
                    <aside className="lg:col-span-5 xl:col-span-4">
                        <div className="sticky top-4 space-y-4 rounded-xl border border-border bg-card p-4 shadow-sm">
                            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border pb-3">
                                <h2 className="text-base font-semibold">
                                    Order Summary
                                </h2>
                                {loadingQuote ? (
                                    <span className="text-xs text-muted-foreground">
                                        Updating…
                                    </span>
                                ) : null}
                            </div>

                            {promoEnabled ? (
                                <div className="space-y-1.5 border-b border-border pb-3">
                                    <Label htmlFor="purchase_promo_code">
                                        Promo Code (optional)
                                    </Label>
                                    <input
                                        id="purchase_promo_code"
                                        type="text"
                                        value={promoCode}
                                        onChange={(e) =>
                                            setPromoCode(
                                                e.target.value.toUpperCase(),
                                            )
                                        }
                                        placeholder="Enter coupon code"
                                        className="flex h-8 w-full rounded-md border border-input bg-background px-2.5 font-mono text-xs"
                                    />
                                </div>
                            ) : null}

                            {quoteError ? (
                                <p
                                    className="text-xs text-destructive"
                                    role="alert"
                                >
                                    {quoteError}
                                </p>
                            ) : null}

                            {quote ? (
                                <>
                                    {quote.line_items.length > 0 ? (
                                        <ul className="space-y-2 border-b border-border pb-3 text-xs">
                                            {quote.line_items.map((item) => (
                                                <li
                                                    key={`${item.item_type}-${item.id}`}
                                                    className="flex items-start justify-between gap-2"
                                                >
                                                    <span>
                                                        {item.description}
                                                    </span>
                                                    <span className="font-medium whitespace-nowrap">
                                                        {formatAmount(
                                                            item.amount,
                                                        )}
                                                    </span>
                                                </li>
                                            ))}
                                        </ul>
                                    ) : (
                                        <p className="text-xs text-muted-foreground">
                                            {quote.validation_message ??
                                                'Select modules or add-ons to view pricing.'}
                                        </p>
                                    )}

                                    <dl className="space-y-1.5 border-b border-border pb-3 text-xs">
                                        <div className="flex justify-between">
                                            <dt className="text-muted-foreground">
                                                Billing Period
                                            </dt>
                                            <dd className="font-medium">
                                                {quote.tenure_label}
                                            </dd>
                                        </div>
                                        <div className="flex justify-between">
                                            <dt className="text-muted-foreground">
                                                Common Renewal Date
                                            </dt>
                                            <dd className="font-medium">
                                                {formatDisplayDateSmart(
                                                    quote.common_renewal_date,
                                                )}
                                            </dd>
                                        </div>
                                        <div className="flex justify-between">
                                            <dt className="text-muted-foreground">
                                                Included Capacity
                                            </dt>
                                            <dd className="text-right font-medium">
                                                {quote.included_capacity
                                                    .branches_unlimited
                                                    ? 'Unlimited branches'
                                                    : `${quote.included_capacity.total_branches ?? 0} branches`}
                                                {' · '}
                                                {quote.included_capacity
                                                    .seats_unlimited
                                                    ? 'Unlimited users'
                                                    : `${quote.included_capacity.total_users ?? 0} users`}
                                                {quote.included_capacity
                                                    .vehicles_unlimited
                                                    ? ' · Unlimited vehicles'
                                                    : quote.included_capacity
                                                            .ownfleet_vehicles
                                                      ? ` · ${quote.included_capacity.ownfleet_vehicles} vehicles`
                                                      : ''}
                                            </dd>
                                        </div>
                                        {quote.included_capacity
                                            .lr_credits_broker > 0 ||
                                        quote.included_capacity
                                            .lr_credits_partload > 0 ? (
                                            <div className="flex justify-between">
                                                <dt className="text-muted-foreground">
                                                    LR Credits
                                                </dt>
                                                <dd className="font-medium">
                                                    {quote.included_capacity
                                                        .lr_credits_broker > 0
                                                        ? `Broker ${quote.included_capacity.lr_credits_broker} `
                                                        : ''}
                                                    {quote.included_capacity
                                                        .lr_credits_partload > 0
                                                        ? `Partload ${quote.included_capacity.lr_credits_partload}`
                                                        : ''}
                                                </dd>
                                            </div>
                                        ) : null}
                                    </dl>

                                    <dl className="space-y-1.5 text-xs">
                                        <div className="flex justify-between">
                                            <dt className="text-muted-foreground">
                                                Base Amount
                                            </dt>
                                            <dd>
                                                {formatAmount(
                                                    quote.subtotal_amount,
                                                )}
                                            </dd>
                                        </div>

                                        {hasDiscount ? (
                                            <div className="space-y-1">
                                                <div className="flex justify-between text-emerald-700 dark:text-emerald-400">
                                                    <dt className="flex items-center gap-1 font-medium">
                                                        <Sparkles className="size-3" />
                                                        Savings & Discounts
                                                    </dt>
                                                    <dd className="font-medium">
                                                        -{' '}
                                                        {formatAmount(
                                                            quote.discount_amount,
                                                        )}
                                                    </dd>
                                                </div>
                                                {quote.applied_rules &&
                                                quote.applied_rules.length >
                                                    0 ? (
                                                    <div className="flex flex-wrap gap-1">
                                                        {quote.applied_rules.map(
                                                            (rule, idx) => (
                                                                <Badge
                                                                    key={`${rule.code}-${idx}`}
                                                                    variant="secondary"
                                                                    className="text-[10px]"
                                                                >
                                                                    {rule.name}
                                                                </Badge>
                                                            ),
                                                        )}
                                                    </div>
                                                ) : null}
                                            </div>
                                        ) : null}

                                        <div className="flex justify-between font-medium">
                                            <dt>Taxable Amount</dt>
                                            <dd>
                                                {formatAmount(
                                                    quote.taxable_amount,
                                                )}
                                            </dd>
                                        </div>
                                        {quote.gst.configured ? (
                                            quote.gst.is_inter_state ? (
                                                <div className="flex justify-between">
                                                    <dt className="text-muted-foreground">
                                                        IGST (
                                                        {formatPercent(
                                                            quote.gst
                                                                .gst_rate_percent,
                                                        )}
                                                        )
                                                    </dt>
                                                    <dd>
                                                        {formatAmount(
                                                            quote.gst
                                                                .igst_amount,
                                                        )}
                                                    </dd>
                                                </div>
                                            ) : (
                                                <>
                                                    <div className="flex justify-between">
                                                        <dt className="text-muted-foreground">
                                                            CGST (
                                                            {formatPercent(
                                                                Number(
                                                                    quote.gst
                                                                        .gst_rate_percent,
                                                                ) / 2,
                                                            )}
                                                            )
                                                        </dt>
                                                        <dd>
                                                            {formatAmount(
                                                                quote.gst
                                                                    .cgst_amount,
                                                            )}
                                                        </dd>
                                                    </div>
                                                    <div className="flex justify-between">
                                                        <dt className="text-muted-foreground">
                                                            SGST (
                                                            {formatPercent(
                                                                Number(
                                                                    quote.gst
                                                                        .gst_rate_percent,
                                                                ) / 2,
                                                            )}
                                                            )
                                                        </dt>
                                                        <dd>
                                                            {formatAmount(
                                                                quote.gst
                                                                    .sgst_amount,
                                                            )}
                                                        </dd>
                                                    </div>
                                                </>
                                            )
                                        ) : (
                                            <p className="text-[11px] text-amber-700 dark:text-amber-400">
                                                Platform GST billing profile not
                                                yet configured.
                                            </p>
                                        )}
                                        <div className="flex items-center justify-between border-t border-border pt-2 text-base font-bold">
                                            <dt>Today&apos;s Payable</dt>
                                            <dd>
                                                {formatAmount(
                                                    quote.total_payable,
                                                )}
                                            </dd>
                                        </div>
                                    </dl>

                                    {quote.payable ? (
                                        <p className="rounded-md bg-muted/40 px-2.5 py-1.5 text-[11px] text-muted-foreground">
                                            {mode === 'upgrade'
                                                ? `Prorated charge until ${formatDisplayDateSmart(quote.common_renewal_date)}; future renewals align to one unified date.`
                                                : `Covers ${formatDisplayDateSmart(quote.service_period_start)} to ${formatDisplayDateSmart(quote.common_renewal_date)} (${quote.tenure_label}).`}
                                        </p>
                                    ) : null}
                                </>
                            ) : null}

                            <Button
                                type="button"
                                className="w-full"
                                disabled={
                                    !canManage ||
                                    !onlineCheckoutAvailable ||
                                    !quote?.payable ||
                                    loadingQuote ||
                                    submitting
                                }
                                onClick={handleSubmit}
                            >
                                <CreditCard className="mr-2 h-4 w-4" />
                                {!onlineCheckoutAvailable
                                    ? 'Online Checkout Unavailable'
                                    : submitting
                                      ? 'Preparing Checkout…'
                                      : 'Review & Pay'}
                            </Button>

                            <p className="flex items-start gap-1.5 text-[11px] text-muted-foreground">
                                <ShieldCheck className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                Entitlements activate immediately after server
                                payment verification; your invoice enters
                                Pending Approval until finalized.
                            </p>
                        </div>
                    </aside>
                </div>
            </OwnerPageHeader>
        </>
    );
}

function AddonCard({
    addon,
    mode,
    tenure,
    activeModules,
    activeAddonCodes,
    selected,
    qty,
    onToggle,
    onStep,
}: {
    addon: Addon;
    mode: 'initial' | 'upgrade' | 'renewal';
    tenure: string;
    activeModules: Set<string>;
    activeAddonCodes: Set<string>;
    selected: boolean;
    qty: number;
    onToggle: () => void;
    onStep: (direction: 'inc' | 'dec') => void;
}) {
    const { eligible, reason } = isAddonEligible(
        addon,
        activeModules,
        activeAddonCodes,
        mode,
    );
    const isAlreadyActive = addon.subscribed && mode !== 'renewal';
    const isSelected = selected || isAlreadyActive;
    const priceOverride = addon.period_prices?.[tenure];
    const maxQty = addon.max_quantity ?? 500;
    const step = Math.max(1, addon.quantity_increment ?? 1);
    const minQty = Math.max(1, addon.min_quantity ?? 1);

    return (
        <div
            className={`flex flex-col justify-between gap-2 rounded-lg border p-3 ${
                isSelected ? 'border-primary bg-primary/5' : 'border-border'
            } ${!eligible ? 'opacity-55' : ''}`}
        >
            <div className="flex items-start justify-between gap-2">
                <div className="space-y-0.5">
                    <div className="flex flex-wrap items-center gap-1.5">
                        <p className="text-sm font-medium">{addon.name}</p>
                        {addon.code === 'accounting' ? (
                            <Badge variant="outline" className="text-[10px]">
                                Optional GL
                            </Badge>
                        ) : null}
                        {addon.charge_type === 'one_time' ? (
                            <Badge variant="secondary" className="text-[10px]">
                                One-time
                            </Badge>
                        ) : null}
                    </div>
                    <p className="text-xs text-muted-foreground">
                        {priceOverride
                            ? formatAmount(priceOverride)
                            : `${formatAmount(addon.annual_price)}${
                                  addon.unit_label
                                      ? ` / ${addon.unit_label}`
                                      : '/yr'
                              }`}
                    </p>
                    {addon.is_quantifiable &&
                    (minQty > 1 || step > 1 || addon.max_quantity !== null) ? (
                        <p className="text-[11px] text-muted-foreground">
                            Min {minQty}
                            {addon.max_quantity ? ` · Max ${maxQty}` : ''}
                            {step > 1 ? ` · Step ${step}` : ''}
                        </p>
                    ) : null}
                    {addon.subscribed ? (
                        <span className="inline-flex items-center gap-1 text-[11px] font-medium text-emerald-700 dark:text-emerald-400">
                            <CheckCircle2 className="h-3 w-3" />
                            Already active
                        </span>
                    ) : null}
                    {!eligible && reason ? (
                        <p className="inline-flex items-center gap-1 text-[11px] text-amber-700 dark:text-amber-400">
                            <Lock className="size-3" />
                            {reason}
                        </p>
                    ) : null}
                </div>

                {addon.is_quantifiable ? (
                    <div className="flex items-center gap-1">
                        <Button
                            type="button"
                            variant="outline"
                            size="icon"
                            className="h-7 w-7"
                            aria-label={`Decrease ${addon.name}`}
                            disabled={!eligible || qty <= 0}
                            onClick={() => onStep('dec')}
                        >
                            <Minus className="h-3.5 w-3.5" />
                        </Button>
                        <span className="w-7 text-center text-sm font-medium">
                            {qty}
                        </span>
                        <Button
                            type="button"
                            variant="outline"
                            size="icon"
                            className="h-7 w-7"
                            aria-label={`Increase ${addon.name}`}
                            disabled={!eligible || qty >= maxQty}
                            onClick={() => onStep('inc')}
                        >
                            <Plus className="h-3.5 w-3.5" />
                        </Button>
                    </div>
                ) : (
                    <Button
                        type="button"
                        size="sm"
                        variant={isSelected ? 'default' : 'outline'}
                        disabled={!eligible || isAlreadyActive}
                        onClick={onToggle}
                    >
                        {isAlreadyActive
                            ? 'Active'
                            : isSelected
                              ? 'Selected'
                              : 'Add'}
                    </Button>
                )}
            </div>
        </div>
    );
}
