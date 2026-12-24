import { Head, router, useForm, usePage } from '@inertiajs/react';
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
    required_parent_modules: string[];
    required_parent_addon_codes: string[];
};

type QuoteSummary = {
    total_payable?: string;
    taxable_amount?: string;
    discount_amount?: string;
    billing_profile_configured?: boolean;
    gst?: { total_tax_amount?: string; configured?: boolean };
    catalogue_name?: string | null;
    included_capacity?: {
        purchased_branches?: number;
        purchased_seats?: number;
    };
};

type ExistingPreInvoice = {
    id: string;
    customer_name: string;
    billing_address: string | null;
    gstin: string | null;
    email: string | null;
    contact_number: string | null;
    state_id: string | null;
    company_id: string | null;
    lead_id: string | null;
    quote_input: {
        plan_ids?: string[];
        addon_ids?: string[];
        tenure?: string | null;
        promo_code?: string | null;
    };
    authorized_discount_amount: string;
    pre_invoice_date: string;
    valid_until: string | null;
    platform_billing_profile_id: string | null;
    terms: string | null;
    remarks: string | null;
};

type Props = {
    company: {
        id: string;
        name: string;
        gstin: string | null;
        registered_address: string | null;
        email: string | null;
        mobile: string | null;
        state_id: string | null;
    } | null;
    lead: {
        id: string;
        contact_name: string;
        email: string | null;
        mobile: string | null;
        company_name: string | null;
        state: string | null;
        city: string | null;
    } | null;
    modules: ModuleOption[];
    addons: AddonOption[];
    receiving_accounts: {
        id: string;
        label: string;
        notes_terms?: string | null;
    }[];
    companies: { id: string; name: string }[];
    leads: { id: string; label: string }[];
    states: { id: string; name: string; code: string }[];
    tenures: { value: string; label: string }[];
    today: string;
    urls: { store: string; quote: string; index: string; update?: string };
    pre_invoice?: ExistingPreInvoice;
};

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

const textareaClass =
    'min-h-20 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

function parentsSatisfied(
    addon: AddonOption,
    selectedModules: string[],
    selectedAddonCodes: string[],
): boolean {
    const modules = new Set(selectedModules);
    const codes = new Set(selectedAddonCodes);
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

export default function AdminPreInvoiceCreate({
    company,
    lead,
    modules,
    addons,
    receiving_accounts,
    companies,
    leads,
    states,
    tenures,
    today,
    urls,
    pre_invoice,
}: Props) {
    const { flash, errors } = usePage<{
        flash?: { success?: string | null };
        errors?: Record<string, string>;
    }>().props;

    const [planIds, setPlanIds] = useState<string[]>(
        pre_invoice?.quote_input.plan_ids ?? [],
    );
    const [addonIds, setAddonIds] = useState<string[]>(
        pre_invoice?.quote_input.addon_ids ?? [],
    );
    const [tenure, setTenure] = useState(
        pre_invoice?.quote_input.tenure ?? 'yearly',
    );
    const [quote, setQuote] = useState<QuoteSummary | null>(null);
    const [quoteError, setQuoteError] = useState<string | null>(null);
    const [quoting, setQuoting] = useState(false);

    const defaultAccount = receiving_accounts[0]?.id ?? '';
    const form = useForm({
        customer_company: pre_invoice?.company_id ?? company?.id ?? '',
        crm_lead: pre_invoice?.lead_id ?? lead?.id ?? '',
        customer_name:
            pre_invoice?.customer_name ??
            company?.name ??
            lead?.company_name ??
            lead?.contact_name ??
            '',
        billing_address:
            pre_invoice?.billing_address ??
            company?.registered_address ??
            [lead?.city, lead?.state].filter(Boolean).join(', '),
        gstin: pre_invoice?.gstin ?? company?.gstin ?? '',
        email: pre_invoice?.email ?? company?.email ?? lead?.email ?? '',
        contact_number:
            pre_invoice?.contact_number ??
            company?.mobile ??
            lead?.mobile ??
            '',
        state_id: pre_invoice?.state_id ?? company?.state_id ?? '',
        plan_ids: planIds,
        addon_ids: addonIds,
        tenure,
        promo_code: pre_invoice?.quote_input.promo_code ?? '',
        authorized_discount_amount:
            pre_invoice?.authorized_discount_amount ?? '0',
        pre_invoice_date: pre_invoice?.pre_invoice_date ?? today,
        valid_until: pre_invoice?.valid_until ?? '',
        platform_billing_profile_id:
            pre_invoice?.platform_billing_profile_id ?? defaultAccount,
        terms:
            pre_invoice?.terms ??
            receiving_accounts.find((row) => row.id === defaultAccount)
                ?.notes_terms ??
            '',
        remarks: pre_invoice?.remarks ?? '',
        finalize: false,
    });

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
                parentsSatisfied(addon, selectedModules, selectedAddonCodes),
            ),
        [addons, selectedModules, selectedAddonCodes],
    );

    useEffect(() => {
        form.setData((current) => ({
            ...current,
            plan_ids: planIds,
            addon_ids: addonIds,
            tenure,
        }));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [planIds, addonIds, tenure]);

    useEffect(() => {
        if (planIds.length === 0) {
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
                        customer_company: form.data.customer_company || null,
                        crm_lead: form.data.crm_lead || null,
                        state_id: form.data.state_id || null,
                        plan_ids: planIds,
                        addon_ids: addonIds,
                        tenure,
                        promo_code: form.data.promo_code || null,
                        authorized_discount_amount:
                            form.data.authorized_discount_amount || 0,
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
        form.data.customer_company,
        form.data.crm_lead,
        form.data.state_id,
        form.data.promo_code,
        form.data.authorized_discount_amount,
        planIds,
        addonIds,
        tenure,
        urls.quote,
    ]);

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

    const submit = (finalize: boolean) => {
        form.transform((data) => ({ ...data, finalize }));
        if (pre_invoice && urls.update) {
            form.put(urls.update);
            return;
        }
        form.post(urls.store);
    };

    const canSubmit =
        form.data.customer_name.trim() !== '' &&
        planIds.length > 0 &&
        form.data.platform_billing_profile_id !== '' &&
        quote != null &&
        quote.billing_profile_configured !== false &&
        !quoting &&
        !form.processing;

    return (
        <>
            <Head
                title={pre_invoice ? 'Edit Pre-Invoice' : 'Create Pre-Invoice'}
            />
            <PageShell
                title={pre_invoice ? 'Edit Pre-Invoice' : 'Create Pre-Invoice'}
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
                        <FormSection title="Customer details">
                            <div className="grid gap-3 sm:grid-cols-2">
                                <div className="space-y-1">
                                    <Label htmlFor="customer_company">
                                        Existing company
                                    </Label>
                                    <select
                                        id="customer_company"
                                        className={selectClass}
                                        value={form.data.customer_company}
                                        onChange={(e) => {
                                            const next = e.target.value;
                                            form.setData(
                                                'customer_company',
                                                next,
                                            );
                                            if (next) {
                                                router.get(
                                                    `/admin/pre-invoices/create?customer_company=${next}${form.data.crm_lead ? `&crm_lead=${form.data.crm_lead}` : ''}`,
                                                );
                                            }
                                        }}
                                    >
                                        <option value="">
                                            Prospective / none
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
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="crm_lead">CRM lead</Label>
                                    <select
                                        id="crm_lead"
                                        className={selectClass}
                                        value={form.data.crm_lead}
                                        onChange={(e) => {
                                            const next = e.target.value;
                                            form.setData('crm_lead', next);
                                            if (next) {
                                                router.get(
                                                    `/admin/pre-invoices/create?crm_lead=${next}`,
                                                );
                                            }
                                        }}
                                    >
                                        <option value="">None</option>
                                        {leads.map((entry) => (
                                            <option
                                                key={entry.id}
                                                value={entry.id}
                                            >
                                                {entry.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="space-y-1 sm:col-span-2">
                                    <Label htmlFor="customer_name">
                                        Company name
                                    </Label>
                                    <Input
                                        id="customer_name"
                                        value={form.data.customer_name}
                                        onChange={(e) =>
                                            form.setData(
                                                'customer_name',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-1 sm:col-span-2">
                                    <Label htmlFor="billing_address">
                                        Billing address
                                    </Label>
                                    <textarea
                                        id="billing_address"
                                        className={textareaClass}
                                        value={form.data.billing_address}
                                        onChange={(e) =>
                                            form.setData(
                                                'billing_address',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="gstin">GSTIN</Label>
                                    <Input
                                        id="gstin"
                                        value={form.data.gstin}
                                        onChange={(e) =>
                                            form.setData(
                                                'gstin',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="state_id">State</Label>
                                    <select
                                        id="state_id"
                                        className={selectClass}
                                        value={form.data.state_id}
                                        onChange={(e) =>
                                            form.setData(
                                                'state_id',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        <option value="">Select state…</option>
                                        {states.map((state) => (
                                            <option
                                                key={state.id}
                                                value={state.id}
                                            >
                                                {state.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="email">Email</Label>
                                    <Input
                                        id="email"
                                        type="email"
                                        value={form.data.email}
                                        onChange={(e) =>
                                            form.setData(
                                                'email',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="contact_number">
                                        Contact number
                                    </Label>
                                    <Input
                                        id="contact_number"
                                        value={form.data.contact_number}
                                        onChange={(e) =>
                                            form.setData(
                                                'contact_number',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                            </div>
                        </FormSection>

                        <FormSection title="Subscription details">
                            <div className="space-y-3">
                                {modules.map((module) => (
                                    <div
                                        key={module.value}
                                        className="space-y-2"
                                    >
                                        <div className="text-sm font-medium">
                                            {module.label}
                                        </div>
                                        <div className="grid gap-2 sm:grid-cols-2">
                                            {module.plans.map((plan) => (
                                                <label
                                                    key={plan.id}
                                                    className="flex items-center gap-2 rounded-md border px-3 py-2 text-sm"
                                                >
                                                    <input
                                                        type="radio"
                                                        name={`plan-${module.value}`}
                                                        checked={planIds.includes(
                                                            plan.id,
                                                        )}
                                                        onChange={() =>
                                                            togglePlan(
                                                                module.value,
                                                                plan.id,
                                                            )
                                                        }
                                                    />
                                                    <span>
                                                        {plan.name}
                                                        <span className="ml-1 text-xs text-muted-foreground">
                                                            {formatAmount(
                                                                plan.annual_price,
                                                            )}
                                                        </span>
                                                    </span>
                                                </label>
                                            ))}
                                        </div>
                                    </div>
                                ))}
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
                                <div className="space-y-2">
                                    <div className="text-sm font-medium">
                                        Add-ons
                                    </div>
                                    {eligibleAddons.map((addon) => (
                                        <label
                                            key={addon.id}
                                            className="flex items-center gap-2 text-sm"
                                        >
                                            <input
                                                type="checkbox"
                                                checked={addonIds.includes(
                                                    addon.id,
                                                )}
                                                onChange={() =>
                                                    setAddonIds((current) =>
                                                        current.includes(
                                                            addon.id,
                                                        )
                                                            ? current.filter(
                                                                  (id) =>
                                                                      id !==
                                                                      addon.id,
                                                              )
                                                            : [
                                                                  ...current,
                                                                  addon.id,
                                                              ],
                                                    )
                                                }
                                            />
                                            {addon.name}
                                        </label>
                                    ))}
                                </div>
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <div className="space-y-1">
                                        <Label htmlFor="promo_code">
                                            Promo code
                                        </Label>
                                        <Input
                                            id="promo_code"
                                            value={form.data.promo_code}
                                            onChange={(e) =>
                                                form.setData(
                                                    'promo_code',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="authorized_discount_amount">
                                            Additional authorized discount
                                        </Label>
                                        <Input
                                            id="authorized_discount_amount"
                                            type="number"
                                            min="0"
                                            step="0.01"
                                            value={
                                                form.data
                                                    .authorized_discount_amount
                                            }
                                            onChange={(e) =>
                                                form.setData(
                                                    'authorized_discount_amount',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                    </div>
                                </div>
                            </div>
                        </FormSection>

                        <FormSection title="Document details">
                            <div className="grid gap-3 sm:grid-cols-2">
                                <div className="space-y-1">
                                    <Label htmlFor="pre_invoice_date">
                                        Pre-invoice date
                                    </Label>
                                    <Input
                                        id="pre_invoice_date"
                                        type="date"
                                        value={form.data.pre_invoice_date}
                                        onChange={(e) =>
                                            form.setData(
                                                'pre_invoice_date',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="valid_until">
                                        Valid until
                                    </Label>
                                    <Input
                                        id="valid_until"
                                        type="date"
                                        value={form.data.valid_until}
                                        onChange={(e) =>
                                            form.setData(
                                                'valid_until',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-1 sm:col-span-2">
                                    <Label htmlFor="platform_billing_profile_id">
                                        Receiving bank account
                                    </Label>
                                    <select
                                        id="platform_billing_profile_id"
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
                                <div className="space-y-1 sm:col-span-2">
                                    <Label htmlFor="terms">
                                        Terms & conditions
                                    </Label>
                                    <textarea
                                        id="terms"
                                        className={textareaClass}
                                        value={form.data.terms}
                                        onChange={(e) =>
                                            form.setData(
                                                'terms',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-1 sm:col-span-2">
                                    <Label htmlFor="remarks">Remarks</Label>
                                    <textarea
                                        id="remarks"
                                        className={textareaClass}
                                        value={form.data.remarks}
                                        onChange={(e) =>
                                            form.setData(
                                                'remarks',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                            </div>
                        </FormSection>
                    </div>

                    <aside className="space-y-3 rounded-lg border p-4">
                        <div className="text-sm font-medium">Quote summary</div>
                        {quoting ? (
                            <p className="text-xs text-muted-foreground">
                                Calculating…
                            </p>
                        ) : null}
                        {quoteError ? (
                            <p className="text-xs text-destructive">
                                {quoteError}
                            </p>
                        ) : null}
                        {quote ? (
                            <dl className="space-y-1 text-sm">
                                <div className="flex justify-between">
                                    <dt>Discount</dt>
                                    <dd>
                                        {formatAmount(
                                            quote.discount_amount ?? '0',
                                        )}
                                    </dd>
                                </div>
                                <div className="flex justify-between">
                                    <dt>Taxable</dt>
                                    <dd>
                                        {formatAmount(
                                            quote.taxable_amount ?? '0',
                                        )}
                                    </dd>
                                </div>
                                <div className="flex justify-between">
                                    <dt>GST</dt>
                                    <dd>
                                        {formatAmount(
                                            quote.gst?.total_tax_amount ?? '0',
                                        )}
                                    </dd>
                                </div>
                                <div className="flex justify-between font-medium">
                                    <dt>Payable</dt>
                                    <dd>
                                        {formatAmount(
                                            quote.total_payable ?? '0',
                                        )}
                                    </dd>
                                </div>
                            </dl>
                        ) : (
                            <p className="text-xs text-muted-foreground">
                                Select a plan to calculate catalogue pricing.
                            </p>
                        )}
                        <div className="flex flex-col gap-2 pt-2">
                            <Button
                                type="button"
                                variant="outline"
                                disabled={!canSubmit}
                                onClick={() => submit(false)}
                            >
                                Save draft
                            </Button>
                            <Button
                                type="button"
                                disabled={!canSubmit}
                                onClick={() => submit(true)}
                            >
                                Finalize pre-invoice
                            </Button>
                        </div>
                    </aside>
                </div>
            </PageShell>
        </>
    );
}
