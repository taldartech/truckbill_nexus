import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import {
    PortalErrorList,
    PortalFlashBanner,
} from '@/components/admin/portal-feedback';
import { AppIconAction } from '@/components/app-icon-action';
import { FormSection } from '@/components/form-section';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatAmount } from '@/lib/display-format';

type PlanOption = {
    id: string;
    code: string;
    name: string;
    annual_price: string;
    capacity_units: number;
};

type ModuleOption = {
    value: string;
    label: string;
    plans: PlanOption[];
};

type AddonOption = {
    id: string;
    code: string;
    name: string;
    annual_price: string;
    addon_type: string | null;
    parent_mode: string | null;
    required_parent_modules: string[];
    required_parent_addon_codes: string[];
};

type PaymentMode = {
    label: string;
    requires_reference: boolean;
    requires_cheque: boolean;
    enabled: boolean;
};

type QuoteGst = {
    total_tax_amount?: string;
    cgst_amount?: string;
    sgst_amount?: string;
    igst_amount?: string;
    gst_rate_percent?: string | number;
    configured?: boolean;
    is_inter_state?: boolean;
};

type QuoteSummary = {
    total_payable?: string;
    taxable_amount?: string;
    discount_amount?: string;
    coupon_discount_amount?: string;
    currency?: string;
    purpose?: string;
    billing_profile_configured?: boolean;
    gst?: QuoteGst;
    catalogue_name?: string | null;
    catalogue_code?: string | null;
    service_period_start?: string | null;
    service_period_end?: string | null;
    mode?: string;
    [key: string]: unknown;
};

type Props = {
    company: {
        id: string;
        name: string;
        status: string;
        owner: { id: number; name: string; email: string } | null;
        active_modules: string[];
        active_addons: string[];
    } | null;
    lead: {
        id: string;
        contact_name: string;
        email: string | null;
        mobile: string | null;
        company_name: string | null;
        status: string;
    } | null;
    subscription: {
        id: string;
        status: string;
        tenure: string | null;
        common_renewal_date: string | null;
        items: { code: string; name: string; item_type: string }[];
    } | null;
    modules: ModuleOption[];
    addons: AddonOption[];
    payment_modes: Record<string, PaymentMode>;
    receiving_accounts: {
        id: string;
        label: string;
        bank_name: string | null;
        bank_account_number: string | null;
        bank_ifsc: string | null;
    }[];
    companies: { id: string; name: string }[];
    tenures: { value: string; label: string }[];
    can_verify: boolean;
    today: string;
    urls: { store: string; quote: string; index: string };
};

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

const textareaClass =
    'min-h-20 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

function parentsSatisfied(
    addon: AddonOption,
    selectedModules: string[],
    selectedAddonCodes: string[],
    activeModules: string[],
    activeAddons: string[],
): boolean {
    const modules = new Set([...activeModules, ...selectedModules]);
    const codes = new Set([...activeAddons, ...selectedAddonCodes]);
    for (const mod of addon.required_parent_modules ?? []) {
        if (!modules.has(mod)) {
            return false;
        }
    }
    for (const code of addon.required_parent_addon_codes ?? []) {
        if (!codes.has(code)) {
            return false;
        }
    }
    return true;
}

export default function AdminDirectPaymentCreate({
    company: initialCompany,
    lead,
    subscription,
    modules,
    addons,
    payment_modes,
    receiving_accounts,
    companies,
    tenures,
    can_verify,
    today,
    urls,
}: Props) {
    const { flash, errors } = usePage<{
        flash?: { success?: string | null };
        errors?: Record<string, string>;
    }>().props;

    const [companyId, setCompanyId] = useState(initialCompany?.id ?? '');
    const [planIds, setPlanIds] = useState<string[]>([]);
    const [addonIds, setAddonIds] = useState<string[]>([]);
    const [tenure, setTenure] = useState(tenures[0]?.value ?? 'yearly');
    const [quote, setQuote] = useState<QuoteSummary | null>(null);
    const [quoteError, setQuoteError] = useState<string | null>(null);
    const [quoting, setQuoting] = useState(false);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [promoDraft, setPromoDraft] = useState('');

    const form = useForm({
        customer_company: initialCompany?.id ?? '',
        crm_lead: lead?.id ?? '',
        plan_ids: [] as string[],
        addon_ids: [] as string[],
        tenure: tenures[0]?.value ?? 'yearly',
        payment_mode: Object.keys(payment_modes)[0] ?? 'neft',
        platform_billing_profile_id: receiving_accounts[0]?.id ?? '',
        subscription_start_date: today,
        payment_date: today,
        invoice_date: today,
        transaction_reference: '',
        cheque_number: '',
        cheque_cleared_on: '',
        payer_name: '',
        remark: '',
        promo_code: '',
        proof: null as File | null,
        activate_immediately: false,
        confirm_funds_received: false,
    });

    const selectedMode = payment_modes[form.data.payment_mode];
    const selectedModules = useMemo(() => {
        const values: string[] = [];
        for (const module of modules) {
            if (module.plans.some((plan) => planIds.includes(plan.id))) {
                values.push(module.value);
            }
        }
        return values;
    }, [modules, planIds]);

    const selectedAddonCodes = useMemo(
        () =>
            addons
                .filter((addon) => addonIds.includes(addon.id))
                .map((addon) => addon.code),
        [addons, addonIds],
    );

    const eligibleAddons = useMemo(
        () =>
            addons.filter((addon) =>
                parentsSatisfied(
                    addon,
                    selectedModules,
                    selectedAddonCodes,
                    initialCompany?.active_modules ?? [],
                    initialCompany?.active_addons ?? [],
                ),
            ),
        [
            addons,
            selectedModules,
            selectedAddonCodes,
            initialCompany?.active_modules,
            initialCompany?.active_addons,
        ],
    );

    useEffect(() => {
        form.setData((current) => ({
            ...current,
            customer_company: companyId,
            plan_ids: planIds,
            addon_ids: addonIds,
            tenure,
        }));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [companyId, planIds, addonIds, tenure]);

    useEffect(() => {
        if (!companyId || planIds.length === 0) {
            setQuote(null);
            return;
        }

        const timer = window.setTimeout(async () => {
            setQuoting(true);
            setQuoteError(null);
            try {
                const response = await fetch(urls.quote, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN':
                            document
                                .querySelector('meta[name="csrf-token"]')
                                ?.getAttribute('content') ?? '',
                    },
                    body: JSON.stringify({
                        customer_company: companyId,
                        plan_ids: planIds,
                        addon_ids: addonIds,
                        tenure,
                        promo_code: form.data.promo_code || null,
                        subscription_start_date:
                            form.data.subscription_start_date || today,
                    }),
                });
                const payload = await response.json();
                if (!response.ok) {
                    setQuote(null);
                    setQuoteError(
                        payload.message ?? 'Unable to calculate quote.',
                    );
                    return;
                }
                setQuote(payload.quote ?? null);
            } catch {
                setQuoteError('Unable to calculate quote.');
                setQuote(null);
            } finally {
                setQuoting(false);
            }
        }, 350);

        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [
        companyId,
        planIds,
        addonIds,
        tenure,
        form.data.promo_code,
        form.data.subscription_start_date,
        today,
        urls.quote,
    ]);

    const applyPromoCode = () => {
        const code = promoDraft.trim();
        if (code === '') {
            return;
        }
        form.setData('promo_code', code);
    };

    const removePromoCode = () => {
        setPromoDraft('');
        form.setData('promo_code', '');
    };

    const togglePlan = (moduleValue: string, planId: string) => {
        setPlanIds((current) => {
            const withoutModule = current.filter((id) => {
                const module = modules.find((entry) =>
                    entry.plans.some((plan) => plan.id === id),
                );
                return module?.value !== moduleValue;
            });
            if (current.includes(planId)) {
                return withoutModule;
            }
            return [...withoutModule, planId];
        });
    };

    const toggleAddon = (addonId: string) => {
        setAddonIds((current) =>
            current.includes(addonId)
                ? current.filter((id) => id !== addonId)
                : [...current, addonId],
        );
    };

    const submit = (activate: boolean) => {
        form.transform((data) => ({
            ...data,
            activate_immediately: activate,
            confirm_funds_received: activate
                ? data.confirm_funds_received
                : false,
        }));
        form.post(urls.store, { forceFormData: true });
    };

    const companyMissing = !companyId;
    const taxConfigurationBlocked =
        quote != null &&
        (quote.billing_profile_configured === false ||
            quote.gst?.configured === false);
    const totalPayableValue = Number.parseFloat(
        String(quote?.total_payable ?? '0'),
    );
    const hasPositivePayable =
        Number.isFinite(totalPayableValue) && totalPayableValue > 0;
    const taxConfigurationReady =
        quote != null &&
        quote.gst?.configured === true &&
        quote.billing_profile_configured !== false;
    const isBackdated =
        form.data.subscription_start_date < today ||
        form.data.payment_date < today ||
        form.data.invoice_date < today;
    const canSubmit =
        !companyMissing &&
        planIds.length > 0 &&
        form.data.platform_billing_profile_id !== '' &&
        taxConfigurationReady &&
        hasPositivePayable &&
        !quoting &&
        !form.processing &&
        (!isBackdated || form.data.remark.trim().length >= 5);

    return (
        <>
            <Head title="Record payment & activate subscription" />
            <PageShell
                title="Record payment"
                actions={
                    <AppIconAction
                        icon={ArrowLeft}
                        label="Back to register"
                        href={urls.index}
                        variant="outline"
                    />
                }
            >
                <PortalFlashBanner message={flash?.success} />
                <PortalErrorList errors={errors} />

                <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_20rem]">
                    <div className="space-y-4">
                        <FormSection title="1. Customer & Company">
                            <div className="grid gap-3 sm:grid-cols-2">
                                {lead ? (
                                    <div className="space-y-1 text-sm sm:col-span-2">
                                        <div className="text-muted-foreground">
                                            CRM lead
                                        </div>
                                        <div className="font-medium">
                                            {lead.contact_name}
                                        </div>
                                        <div className="text-xs text-muted-foreground">
                                            {[lead.mobile, lead.email]
                                                .filter(Boolean)
                                                .join(' · ') || '—'}
                                        </div>
                                    </div>
                                ) : null}
                                <div className="space-y-1 sm:col-span-2">
                                    <Label htmlFor="company_id">Company</Label>
                                    {initialCompany ? (
                                        <div className="rounded-md border px-3 py-2 text-sm">
                                            <div className="font-medium">
                                                {initialCompany.name}
                                            </div>
                                            <div className="mt-1 flex flex-wrap gap-2 text-xs text-muted-foreground">
                                                <WorkspaceStatusBadge
                                                    status={
                                                        initialCompany.status
                                                    }
                                                />
                                                {initialCompany.owner ? (
                                                    <span>
                                                        Owner:{' '}
                                                        {
                                                            initialCompany.owner
                                                                .name
                                                        }
                                                    </span>
                                                ) : null}
                                            </div>
                                        </div>
                                    ) : (
                                        <select
                                            id="company_id"
                                            className={selectClass}
                                            value={companyId}
                                            onChange={(e) => {
                                                const next = e.target.value;
                                                setCompanyId(next);
                                                if (!next) {
                                                    return;
                                                }
                                                router.get(
                                                    `/admin/direct-payments/create?customer_company=${next}`,
                                                    {},
                                                    { preserveState: false },
                                                );
                                            }}
                                        >
                                            <option value="">
                                                Select company…
                                            </option>
                                            {companies.map((entry) => (
                                                <option
                                                    key={entry.id}
                                                    value={entry.id}
                                                >
                                                    {entry.name}
                                                </option>
                                            ))}
                                        </select>
                                    )}
                                </div>
                                {subscription ? (
                                    <div className="space-y-1 text-sm sm:col-span-2">
                                        <div className="text-muted-foreground">
                                            Existing subscription
                                        </div>
                                        <div className="flex flex-wrap gap-2">
                                            <WorkspaceStatusBadge
                                                status={subscription.status}
                                            />
                                            {subscription.common_renewal_date ? (
                                                <span className="text-xs text-muted-foreground">
                                                    Renews{' '}
                                                    {
                                                        subscription.common_renewal_date
                                                    }
                                                </span>
                                            ) : null}
                                        </div>
                                        <div className="text-xs text-muted-foreground">
                                            Active items:{' '}
                                            {subscription.items
                                                .map((item) => item.name)
                                                .join(', ') || '—'}
                                        </div>
                                    </div>
                                ) : null}
                                {initialCompany ? (
                                    <div className="text-xs text-muted-foreground sm:col-span-2">
                                        Contracted modules:{' '}
                                        {initialCompany.active_modules.join(
                                            ', ',
                                        ) || 'none'}{' '}
                                        · Add-ons:{' '}
                                        {initialCompany.active_addons.join(
                                            ', ',
                                        ) || 'none'}
                                    </div>
                                ) : null}
                            </div>
                        </FormSection>

                        <FormSection title="2. Subscription Selection">
                            <div className="space-y-3">
                                <div className="space-y-1">
                                    <Label htmlFor="subscription_start_date">
                                        Subscription start date
                                    </Label>
                                    <Input
                                        id="subscription_start_date"
                                        type="date"
                                        max={today}
                                        value={
                                            form.data.subscription_start_date
                                        }
                                        onChange={(e) =>
                                            form.setData(
                                                'subscription_start_date',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="tenure">
                                        Billing period
                                    </Label>
                                    <select
                                        id="tenure"
                                        className={selectClass}
                                        value={tenure}
                                        onChange={(e) =>
                                            setTenure(e.target.value)
                                        }
                                    >
                                        {tenures.map((entry) => (
                                            <option
                                                key={entry.value}
                                                value={entry.value}
                                            >
                                                {entry.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                {modules.map((module) => (
                                    <div
                                        key={module.value}
                                        data-testid="direct-payment-module"
                                        data-module={module.value}
                                        data-module-label={module.label}
                                        className="space-y-2 rounded-md border p-3"
                                    >
                                        <div className="text-sm font-medium">
                                            {module.label}
                                        </div>
                                        <div className="grid gap-2 sm:grid-cols-2">
                                            {module.plans.map((plan) => {
                                                const checked =
                                                    planIds.includes(plan.id);
                                                return (
                                                    <label
                                                        key={plan.id}
                                                        data-testid="direct-payment-plan"
                                                        data-plan-id={plan.id}
                                                        data-plan-name={
                                                            plan.name
                                                        }
                                                        className="flex cursor-pointer items-start gap-2 rounded-md border px-2.5 py-2 text-sm"
                                                    >
                                                        <input
                                                            type="checkbox"
                                                            checked={checked}
                                                            onChange={() =>
                                                                togglePlan(
                                                                    module.value,
                                                                    plan.id,
                                                                )
                                                            }
                                                            className="mt-0.5"
                                                        />
                                                        <span>
                                                            <span className="font-medium">
                                                                {plan.name}
                                                            </span>
                                                            <span className="mt-0.5 block text-xs text-muted-foreground">
                                                                ₹
                                                                {
                                                                    plan.annual_price
                                                                }{' '}
                                                                / year ·{' '}
                                                                {
                                                                    plan.capacity_units
                                                                }{' '}
                                                                capacity
                                                            </span>
                                                        </span>
                                                    </label>
                                                );
                                            })}
                                        </div>
                                    </div>
                                ))}
                                {eligibleAddons.length > 0 ? (
                                    <div
                                        data-testid="direct-payment-addons"
                                        className="space-y-2"
                                    >
                                        <div className="text-sm font-medium">
                                            Eligible add-ons
                                        </div>
                                        <div className="grid gap-2 sm:grid-cols-2">
                                            {eligibleAddons.map((addon) => (
                                                <label
                                                    key={addon.id}
                                                    data-testid="direct-payment-addon"
                                                    data-addon-code={addon.code}
                                                    data-addon-name={addon.name}
                                                    className="flex cursor-pointer items-start gap-2 rounded-md border px-2.5 py-2 text-sm"
                                                >
                                                    <input
                                                        type="checkbox"
                                                        checked={addonIds.includes(
                                                            addon.id,
                                                        )}
                                                        onChange={() =>
                                                            toggleAddon(
                                                                addon.id,
                                                            )
                                                        }
                                                        className="mt-0.5"
                                                    />
                                                    <span>
                                                        <span className="font-medium">
                                                            {addon.name}
                                                        </span>
                                                        <span className="mt-0.5 block text-xs text-muted-foreground">
                                                            ₹
                                                            {addon.annual_price}{' '}
                                                            · {addon.code}
                                                        </span>
                                                    </span>
                                                </label>
                                            ))}
                                        </div>
                                    </div>
                                ) : (
                                    <p className="text-xs text-muted-foreground">
                                        Select a plan to reveal eligible
                                        add-ons.
                                    </p>
                                )}
                            </div>
                        </FormSection>

                        <FormSection title="3. Payment Details">
                            <div className="grid gap-3 sm:grid-cols-2">
                                <div className="space-y-1">
                                    <Label htmlFor="payment_mode">
                                        Payment mode
                                    </Label>
                                    <select
                                        id="payment_mode"
                                        className={selectClass}
                                        value={form.data.payment_mode}
                                        onChange={(e) =>
                                            form.setData(
                                                'payment_mode',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        {Object.entries(payment_modes).map(
                                            ([code, mode]) => (
                                                <option key={code} value={code}>
                                                    {mode.label}
                                                </option>
                                            ),
                                        )}
                                    </select>
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="receiving_account">
                                        Receiving bank account
                                    </Label>
                                    <select
                                        id="receiving_account"
                                        className={selectClass}
                                        value={
                                            form.data
                                                .platform_billing_profile_id
                                        }
                                        onChange={(e) =>
                                            form.setData(
                                                'platform_billing_profile_id',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        <option value="">
                                            Select account…
                                        </option>
                                        {receiving_accounts.map((account) => (
                                            <option
                                                key={account.id}
                                                value={account.id}
                                            >
                                                {account.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="payment_date">
                                        Payment date
                                    </Label>
                                    <Input
                                        id="payment_date"
                                        type="date"
                                        max={today}
                                        value={form.data.payment_date}
                                        onChange={(e) =>
                                            form.setData(
                                                'payment_date',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="invoice_date">
                                        Invoice date
                                    </Label>
                                    <Input
                                        id="invoice_date"
                                        type="date"
                                        max={today}
                                        value={form.data.invoice_date}
                                        onChange={(e) =>
                                            form.setData(
                                                'invoice_date',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="final_payable">
                                        Final payable
                                    </Label>
                                    <div
                                        id="final_payable"
                                        className="flex h-9 items-center rounded-md border border-input bg-muted/30 px-3 text-sm"
                                    >
                                        {quote?.total_payable
                                            ? formatAmount(
                                                  String(quote.total_payable),
                                              )
                                            : '—'}
                                    </div>
                                </div>
                                {selectedMode?.requires_reference !== false ? (
                                    <div className="space-y-1">
                                        <Label htmlFor="transaction_reference">
                                            UTR / transaction reference
                                        </Label>
                                        <Input
                                            id="transaction_reference"
                                            value={
                                                form.data.transaction_reference
                                            }
                                            onChange={(e) =>
                                                form.setData(
                                                    'transaction_reference',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                    </div>
                                ) : null}
                                {selectedMode?.requires_cheque ? (
                                    <>
                                        <div className="space-y-1">
                                            <Label htmlFor="cheque_number">
                                                Cheque number
                                            </Label>
                                            <Input
                                                id="cheque_number"
                                                value={form.data.cheque_number}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'cheque_number',
                                                        e.target.value,
                                                    )
                                                }
                                            />
                                        </div>
                                        <div className="space-y-1">
                                            <Label htmlFor="cheque_cleared_on">
                                                Cheque clearance date
                                            </Label>
                                            <Input
                                                id="cheque_cleared_on"
                                                type="date"
                                                value={
                                                    form.data.cheque_cleared_on
                                                }
                                                onChange={(e) =>
                                                    form.setData(
                                                        'cheque_cleared_on',
                                                        e.target.value,
                                                    )
                                                }
                                            />
                                        </div>
                                    </>
                                ) : null}
                                <div className="space-y-1">
                                    <Label htmlFor="payer_name">
                                        Payer name
                                    </Label>
                                    <Input
                                        id="payer_name"
                                        value={form.data.payer_name}
                                        onChange={(e) =>
                                            form.setData(
                                                'payer_name',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-1 sm:col-span-2">
                                    <Label htmlFor="proof">Payment proof</Label>
                                    <Input
                                        id="proof"
                                        type="file"
                                        accept=".pdf,.png,.jpg,.jpeg,.webp"
                                        onChange={(e) =>
                                            form.setData(
                                                'proof',
                                                e.target.files?.[0] ?? null,
                                            )
                                        }
                                    />
                                </div>
                                {isBackdated ? (
                                    <p
                                        role="alert"
                                        className="rounded-md border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-sm text-amber-900 sm:col-span-2 dark:text-amber-100"
                                    >
                                        You are creating a backdated
                                        transaction. Please verify the selected
                                        dates before proceeding.
                                    </p>
                                ) : null}
                                <div className="space-y-1 sm:col-span-2">
                                    <Label htmlFor="remark">Remarks</Label>
                                    <textarea
                                        id="remark"
                                        className={textareaClass}
                                        value={form.data.remark}
                                        onChange={(e) =>
                                            form.setData(
                                                'remark',
                                                e.target.value,
                                            )
                                        }
                                        placeholder={
                                            isBackdated
                                                ? 'Required for backdated transactions'
                                                : 'Optional notes'
                                        }
                                    />
                                </div>
                            </div>
                        </FormSection>

                        <FormSection title="4. Payment Summary & Confirmation">
                            <div className="flex flex-wrap gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={!canSubmit}
                                    onClick={() => submit(false)}
                                >
                                    Record Payment
                                </Button>
                                {can_verify ? (
                                    <Button
                                        type="button"
                                        disabled={!canSubmit}
                                        onClick={() => {
                                            form.setData(
                                                'confirm_funds_received',
                                                false,
                                            );
                                            setConfirmOpen(true);
                                        }}
                                    >
                                        Verify Payment & Activate Subscription
                                    </Button>
                                ) : null}
                                <Button asChild variant="ghost">
                                    <Link href={urls.index}>Cancel</Link>
                                </Button>
                            </div>
                        </FormSection>
                    </div>

                    <aside className="space-y-3 lg:sticky lg:top-4 lg:self-start">
                        <div className="rounded-lg border p-4">
                            <div className="text-sm font-medium">
                                Authoritative pricing
                            </div>
                            {quoting ? (
                                <p className="mt-2 text-xs text-muted-foreground">
                                    Calculating…
                                </p>
                            ) : quoteError ? (
                                <p className="mt-2 text-xs text-destructive">
                                    {quoteError}
                                </p>
                            ) : quote ? (
                                <>
                                    {taxConfigurationBlocked ? (
                                        <p className="mt-2 rounded-md border border-amber-500/40 bg-amber-500/10 px-2.5 py-2 text-xs text-amber-900 dark:text-amber-100">
                                            Platform billing profile or GST
                                            configuration is incomplete. Pricing
                                            cannot be submitted until billing
                                            and tax settings are configured.
                                        </p>
                                    ) : null}
                                    <div className="mt-3 space-y-2 border-b pb-3">
                                        <Label htmlFor="promo_code">
                                            Coupon code
                                        </Label>
                                        {form.data.promo_code !== '' ? (
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="text-sm font-medium">
                                                    {form.data.promo_code}
                                                </span>
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={removePromoCode}
                                                >
                                                    Remove
                                                </Button>
                                            </div>
                                        ) : (
                                            <div className="flex gap-2">
                                                <Input
                                                    id="promo_code"
                                                    value={promoDraft}
                                                    onChange={(e) =>
                                                        setPromoDraft(
                                                            e.target.value,
                                                        )
                                                    }
                                                    placeholder="Enter code"
                                                    className="h-9"
                                                />
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    className="shrink-0"
                                                    disabled={
                                                        promoDraft.trim() ===
                                                            '' || quoting
                                                    }
                                                    onClick={applyPromoCode}
                                                >
                                                    Apply
                                                </Button>
                                            </div>
                                        )}
                                    </div>
                                    <dl className="mt-3 space-y-2 text-sm">
                                        <div className="flex justify-between gap-2">
                                            <dt className="text-muted-foreground">
                                                Catalogue
                                            </dt>
                                            <dd>
                                                {quote.catalogue_name ||
                                                    quote.catalogue_code ||
                                                    '—'}
                                            </dd>
                                        </div>
                                        <div className="flex justify-between gap-2">
                                            <dt className="text-muted-foreground">
                                                Service period
                                            </dt>
                                            <dd>
                                                {quote.service_period_start ||
                                                quote.service_period_end
                                                    ? `${quote.service_period_start ?? '—'} to ${quote.service_period_end ?? '—'}`
                                                    : '—'}
                                            </dd>
                                        </div>
                                        <div className="flex justify-between gap-2">
                                            <dt className="text-muted-foreground">
                                                Taxable
                                            </dt>
                                            <dd>
                                                {formatAmount(
                                                    String(
                                                        quote.taxable_amount ??
                                                            '0',
                                                    ),
                                                )}
                                            </dd>
                                        </div>
                                        <div className="flex justify-between gap-2">
                                            <dt className="text-muted-foreground">
                                                Discount
                                            </dt>
                                            <dd>
                                                {formatAmount(
                                                    String(
                                                        quote.discount_amount ??
                                                            '0',
                                                    ),
                                                )}
                                            </dd>
                                        </div>
                                        {quote.coupon_discount_amount &&
                                        Number.parseFloat(
                                            String(
                                                quote.coupon_discount_amount,
                                            ),
                                        ) > 0 ? (
                                            <div className="flex justify-between gap-2">
                                                <dt className="text-muted-foreground">
                                                    Coupon
                                                </dt>
                                                <dd>
                                                    {formatAmount(
                                                        String(
                                                            quote.coupon_discount_amount,
                                                        ),
                                                    )}
                                                </dd>
                                            </div>
                                        ) : null}
                                        {quote.gst?.is_inter_state ? (
                                            <div className="flex justify-between gap-2">
                                                <dt className="text-muted-foreground">
                                                    IGST
                                                    {quote.gst
                                                        .gst_rate_percent !=
                                                    null
                                                        ? ` (${String(quote.gst.gst_rate_percent)}%)`
                                                        : ''}
                                                </dt>
                                                <dd>
                                                    {formatAmount(
                                                        String(
                                                            quote.gst
                                                                .igst_amount ??
                                                                quote.gst
                                                                    .total_tax_amount ??
                                                                '0',
                                                        ),
                                                    )}
                                                </dd>
                                            </div>
                                        ) : (
                                            <>
                                                <div className="flex justify-between gap-2">
                                                    <dt className="text-muted-foreground">
                                                        CGST
                                                        {quote.gst
                                                            ?.gst_rate_percent !=
                                                        null
                                                            ? ` (${String(Number(quote.gst.gst_rate_percent) / 2)}%)`
                                                            : ''}
                                                    </dt>
                                                    <dd>
                                                        {formatAmount(
                                                            String(
                                                                quote.gst
                                                                    ?.cgst_amount ??
                                                                    '0',
                                                            ),
                                                        )}
                                                    </dd>
                                                </div>
                                                <div className="flex justify-between gap-2">
                                                    <dt className="text-muted-foreground">
                                                        SGST
                                                        {quote.gst
                                                            ?.gst_rate_percent !=
                                                        null
                                                            ? ` (${String(Number(quote.gst.gst_rate_percent) / 2)}%)`
                                                            : ''}
                                                    </dt>
                                                    <dd>
                                                        {formatAmount(
                                                            String(
                                                                quote.gst
                                                                    ?.sgst_amount ??
                                                                    '0',
                                                            ),
                                                        )}
                                                    </dd>
                                                </div>
                                            </>
                                        )}
                                        <div className="flex justify-between gap-2 border-t pt-2 font-medium">
                                            <dt>Final payable</dt>
                                            <dd>
                                                {formatAmount(
                                                    String(
                                                        quote.total_payable ??
                                                            '0',
                                                    ),
                                                )}
                                            </dd>
                                        </div>
                                    </dl>
                                </>
                            ) : (
                                <p className="mt-2 text-xs text-muted-foreground">
                                    Select company and plans to load pricing.
                                </p>
                            )}
                        </div>
                    </aside>
                </div>

                {confirmOpen ? (
                    <div
                        className="fixed inset-0 z-50 flex items-end justify-center bg-black/40 p-4 sm:items-center"
                        data-testid="direct-payment-confirm-overlay"
                    >
                        <div
                            className="w-full max-w-lg rounded-lg border bg-background p-4 shadow-lg"
                            data-testid="direct-payment-confirm-dialog"
                            role="dialog"
                            aria-modal="true"
                            aria-labelledby="direct-payment-confirm-title"
                        >
                            <h2
                                id="direct-payment-confirm-title"
                                className="text-base font-semibold"
                            >
                                Confirm funds received
                            </h2>
                            <dl className="mt-3 grid gap-2 text-sm sm:grid-cols-2">
                                <div>
                                    <dt className="text-muted-foreground">
                                        Company
                                    </dt>
                                    <dd>
                                        {initialCompany?.name ||
                                            companies.find(
                                                (c) => c.id === companyId,
                                            )?.name ||
                                            '—'}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">
                                        Mode
                                    </dt>
                                    <dd className="uppercase">
                                        {form.data.payment_mode.replaceAll(
                                            '_',
                                            ' ',
                                        )}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">
                                        Reference
                                    </dt>
                                    <dd>
                                        {form.data.transaction_reference ||
                                            form.data.cheque_number ||
                                            '—'}
                                    </dd>
                                </div>
                                <div className="rounded-md border bg-muted/30 p-3 sm:col-span-2">
                                    <dt className="text-muted-foreground">
                                        Final payable received
                                    </dt>
                                    <dd className="mt-1 text-lg font-semibold">
                                        {formatAmount(
                                            String(quote?.total_payable ?? '0'),
                                        )}
                                    </dd>
                                    <p className="mt-1 text-xs text-muted-foreground">
                                        Confirm that this exact amount was
                                        received in the selected account.
                                    </p>
                                </div>
                            </dl>
                            <label className="mt-4 flex items-start gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    checked={form.data.confirm_funds_received}
                                    onChange={(e) =>
                                        form.setData(
                                            'confirm_funds_received',
                                            e.target.checked,
                                        )
                                    }
                                    className="mt-0.5"
                                />
                                <span>
                                    I confirm that the payment has been received
                                    and verified in the selected account.
                                </span>
                            </label>
                            <div className="mt-4 flex flex-wrap justify-end gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => setConfirmOpen(false)}
                                >
                                    Cancel
                                </Button>
                                <Button
                                    type="button"
                                    disabled={
                                        !form.data.confirm_funds_received ||
                                        form.processing
                                    }
                                    onClick={() => {
                                        setConfirmOpen(false);
                                        submit(true);
                                    }}
                                >
                                    Verify Payment & Activate Subscription
                                </Button>
                            </div>
                        </div>
                    </div>
                ) : null}
            </PageShell>
        </>
    );
}
