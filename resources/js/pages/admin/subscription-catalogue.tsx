import { Head, Link, useForm, usePage } from '@inertiajs/react';
import {
    Calculator,
    CalendarClock,
    Pencil,
    Plus,
    Search,
    Tag,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import { PortalFlashBanner } from '@/components/admin/portal-feedback';
import {
    CatalogueItemDialog,
    PeriodPricesDialog,
    type CatalogueEditTarget,
} from '@/components/admin/subscription-catalogue/catalogue-dialogs';
import {
    BillingPeriodsSection,
    CapacityRulesSection,
    CatalogueVersionsSection,
    DiscountPolicyAndRulesSection,
    LifecyclePolicySection,
} from '@/components/admin/subscription-catalogue/commercial-rules-sections';
import type {
    AddonRow,
    ModuleOption,
    PlanRow,
    SubscriptionCatalogueProps,
} from '@/components/admin/subscription-catalogue/types';
import {
    ResponsiveDataTable,
    type DataTableColumn,
} from '@/components/data-table';
import { ChangeComparisonTable } from '@/components/form-confirmation/change-comparison-table';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    ConfirmationEditRemark,
    ConfirmationErrorSummary,
    ConfirmationNotice,
} from '@/components/form-confirmation/confirmation-layout';
import { errorMessages } from '@/components/form-confirmation/use-confirmation-visit';
import { FormSection } from '@/components/form-section';
import InputError from '@/components/input-error';
import { PageShell } from '@/components/page-shell';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatPercent, formatQuantity } from '@/lib/display-format';
import { formatInr } from '@/lib/money';

type SectionTab =
    | 'all'
    | 'plans_addons'
    | 'billing_periods'
    | 'capacity'
    | 'discounts'
    | 'lifecycle_versions';

export default function SubscriptionCatalogue(
    props: SubscriptionCatalogueProps,
) {
    const {
        canManage,
        catalogue,
        catalogueVersions,
        activeDraft,
        modules,
        plans,
        addons,
        billingPeriods,
        capacityRules,
        capacityOptions,
        discountRules,
        discountOptions,
        pricingPolicy,
        lifecyclePolicy,
        pricingRules,
        gst,
        links,
    } = props;

    const { flash } = usePage<{ flash?: { success?: string | null } }>().props;
    const [editTarget, setEditTarget] = useState<CatalogueEditTarget | null>(
        null,
    );
    const [periodPricesTarget, setPeriodPricesTarget] = useState<{
        name: string;
        url: string;
        period_prices: Record<string, string>;
    } | null>(null);
    const [activeSection, setActiveSection] = useState<SectionTab>('all');
    const [addonSearch, setAddonSearch] = useState('');

    const filteredAddons = useMemo(() => {
        const q = addonSearch.trim().toLowerCase();
        if (!q) {
            return addons;
        }

        return addons.filter(
            (a) =>
                a.name.toLowerCase().includes(q) ||
                a.code.toLowerCase().includes(q) ||
                a.addon_type.toLowerCase().includes(q),
        );
    }, [addons, addonSearch]);

    const showSection = (tab: Exclude<SectionTab, 'all'>) =>
        activeSection === 'all' || activeSection === tab;

    const isDraftView = catalogue?.status === 'draft';

    return (
        <>
            <Head title="Subscription Catalogue" />
            <PageShell
                title="Subscription Catalogue"
                description={
                    catalogue
                        ? `${isDraftView ? 'Draft' : 'Active'} catalogue ${catalogue.name}. Changes apply to future quotes and renewals; existing contracts and invoices keep their pinned prices.`
                        : 'No active subscription catalogue is configured.'
                }
                actions={
                    <div className="flex flex-wrap gap-2">
                        {links.promo_codes ? (
                            <Button asChild variant="outline" size="sm">
                                <Link href={links.promo_codes}>
                                    <Tag className="size-4" aria-hidden />
                                    Promo Codes
                                </Link>
                            </Button>
                        ) : null}
                        <Button asChild variant="outline" size="sm">
                            <Link href={links.calculator}>
                                <Calculator className="size-4" aria-hidden />
                                Open Simulator
                            </Link>
                        </Button>
                    </div>
                }
            >
                <PortalFlashBanner message={flash?.success} />

                {isDraftView ? (
                    <div
                        role="status"
                        className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-500/40 bg-amber-500/10 px-4 py-3 text-sm"
                    >
                        <span>
                            Inspecting Draft Version{' '}
                            <strong>{catalogue.name}</strong> — customer
                            checkouts are unaffected until published.
                        </span>
                        <Button asChild size="sm" variant="outline">
                            <Link href={links.live_catalogue}>
                                Return to Live Catalogue
                            </Link>
                        </Button>
                    </div>
                ) : activeDraft ? (
                    <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-border bg-muted/40 px-4 py-2.5 text-sm">
                        <span>
                            Unpublished draft open:{' '}
                            <strong>{activeDraft.name}</strong>
                        </span>
                        <Button asChild size="sm" variant="outline">
                            <Link href={activeDraft.inspect_url}>
                                Edit Draft Version
                            </Link>
                        </Button>
                    </div>
                ) : null}

                <nav
                    aria-label="Catalogue sections"
                    className="flex flex-wrap gap-2"
                >
                    {(
                        [
                            ['all', 'All Controls'],
                            ['plans_addons', 'Plans & Add-ons'],
                            ['billing_periods', 'Billing Periods'],
                            ['capacity', 'Included Capacity'],
                            ['discounts', 'Discounts & Policy'],
                            ['lifecycle_versions', 'Lifecycle & Versions'],
                        ] as const
                    ).map(([key, label]) => (
                        <Button
                            key={key}
                            type="button"
                            size="sm"
                            variant={
                                activeSection === key ? 'default' : 'outline'
                            }
                            onClick={() => setActiveSection(key)}
                        >
                            {label}
                        </Button>
                    ))}
                </nav>

                {showSection('plans_addons') ? (
                    <>
                        <SubscriptionGstSection
                            gst={gst}
                            canManage={canManage}
                        />

                        {modules.map((module) => (
                            <PlanTable
                                key={module.value}
                                module={module}
                                plans={plans.filter(
                                    (p) => p.module === module.value,
                                )}
                                canCreate={links.store_plan !== null}
                                onEdit={(row) =>
                                    setEditTarget({ kind: 'plan', row, module })
                                }
                                onCreate={() =>
                                    setEditTarget({ kind: 'new-plan', module })
                                }
                                onEditPeriodPrices={(row) =>
                                    row.period_prices_url &&
                                    setPeriodPricesTarget({
                                        name: row.name,
                                        url: row.period_prices_url,
                                        period_prices: row.period_prices,
                                    })
                                }
                            />
                        ))}

                        <AddonTable
                            addons={filteredAddons}
                            search={addonSearch}
                            onSearchChange={setAddonSearch}
                            canCreate={links.store_addon !== null}
                            onCreate={() =>
                                setEditTarget({ kind: 'new-addon' })
                            }
                            onEdit={(row) =>
                                setEditTarget({ kind: 'addon', row })
                            }
                            onEditPeriodPrices={(row) =>
                                row.period_prices_url &&
                                setPeriodPricesTarget({
                                    name: row.name,
                                    url: row.period_prices_url,
                                    period_prices: row.period_prices,
                                })
                            }
                        />
                    </>
                ) : null}

                {showSection('billing_periods') ? (
                    <BillingPeriodsSection
                        periods={billingPeriods}
                        canManage={canManage}
                        storeUrl={links.store_billing_period}
                    />
                ) : null}

                {showSection('capacity') ? (
                    <CapacityRulesSection
                        rules={capacityRules}
                        options={capacityOptions}
                        catalogueId={catalogue?.id ?? null}
                        canManage={canManage}
                        storeUrl={links.store_capacity_rule}
                    />
                ) : null}

                {showSection('discounts') ? (
                    <>
                        <DiscountPolicyAndRulesSection
                            pricingPolicy={pricingPolicy}
                            discountRules={discountRules}
                            discountOptions={discountOptions}
                            periods={billingPeriods}
                            catalogueId={catalogue?.id ?? null}
                            canManage={canManage}
                            storeRuleUrl={links.store_discount_rule}
                        />
                        <PricingRules rules={pricingRules} />
                    </>
                ) : null}

                {showSection('lifecycle_versions') ? (
                    <>
                        <LifecyclePolicySection
                            policy={lifecyclePolicy}
                            canManage={canManage}
                        />
                        <CatalogueVersionsSection
                            versions={catalogueVersions}
                            inspectedCatalogueId={catalogue?.id ?? null}
                            activeDraft={activeDraft}
                            canManage={canManage}
                            createDraftUrl={links.create_draft_version}
                        />
                    </>
                ) : null}
            </PageShell>

            {editTarget ? (
                <CatalogueItemDialog
                    key={
                        editTarget.kind === 'new-plan'
                            ? `new-plan-${editTarget.module.value}`
                            : editTarget.kind === 'new-addon'
                              ? 'new-addon'
                              : editTarget.row.id
                    }
                    target={editTarget}
                    catalogueId={catalogue?.id ?? null}
                    allAddons={addons}
                    storePlanUrl={links.store_plan}
                    storeAddonUrl={links.store_addon}
                    onClose={() => setEditTarget(null)}
                />
            ) : null}

            {periodPricesTarget ? (
                <PeriodPricesDialog
                    item={periodPricesTarget}
                    periods={billingPeriods}
                    onClose={() => setPeriodPricesTarget(null)}
                />
            ) : null}
        </>
    );
}

function SubscriptionGstSection({
    gst,
    canManage,
}: {
    gst: SubscriptionCatalogueProps['gst'];
    canManage: boolean;
}) {
    const form = useForm({ gst_rate_id: gst.gst_rate_id ?? '', remark: '' });
    const isConfigured = gst.gst_rate_id !== null;
    const changed = form.data.gst_rate_id !== (gst.gst_rate_id ?? '');
    const [confirmOpen, setConfirmOpen] = useState(false);
    const rateLabel = (id: string | null) =>
        gst.options.find((option) => option.id === id)?.label ??
        'Not configured';
    const save = () => {
        form.put(gst.update_url ?? '', {
            preserveScroll: true,
            onSuccess: () => {
                setConfirmOpen(false);
                form.setData('remark', '');
            },
        });
    };

    return (
        <FormSection
            title="Subscription GST"
            description="One GST rate from the GST Master applies to every subscription purchase, upgrade, add-on and renewal. The Billing Profile supplies the supplier GSTIN and state for the CGST/SGST or IGST split."
            columns={2}
        >
            <div className="space-y-1.5">
                <Label htmlFor="gst_rate_id" required>
                    GST Rate
                </Label>
                <select
                    id="gst_rate_id"
                    value={form.data.gst_rate_id}
                    disabled={!canManage || gst.update_url === null}
                    onChange={(e) =>
                        form.setData('gst_rate_id', e.target.value)
                    }
                    aria-invalid={form.errors.gst_rate_id ? true : undefined}
                    className="flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm aria-invalid:border-destructive"
                >
                    <option value="">Select GST rate</option>
                    {gst.options.map((option) => (
                        <option key={option.id} value={option.id}>
                            {option.label}
                        </option>
                    ))}
                </select>
                <InputError message={form.errors.gst_rate_id} />
                <p className="text-xs text-muted-foreground">
                    {isConfigured
                        ? `Current rate: ${formatPercent(gst.gst_rate_percent)}`
                        : 'Not configured — subscription quotes carry no GST until a rate is selected.'}
                </p>
            </div>
            {canManage && gst.update_url ? (
                <div className="space-y-1.5">
                    {isConfigured ? (
                        <>
                            <Label htmlFor="gst_remark" required>
                                Edit Remark
                            </Label>
                            <Input
                                id="gst_remark"
                                value={form.data.remark}
                                onChange={(e) =>
                                    form.setData('remark', e.target.value)
                                }
                                placeholder="Reason for changing the subscription GST rate"
                                aria-invalid={
                                    form.errors.remark ? true : undefined
                                }
                            />
                            <InputError message={form.errors.remark} />
                        </>
                    ) : null}
                    <Button
                        type="button"
                        className="mt-2"
                        disabled={form.processing || !changed}
                        onClick={() => {
                            form.clearErrors();
                            setConfirmOpen(true);
                        }}
                    >
                        Save GST Rate
                    </Button>
                </div>
            ) : null}
            <ConfirmationDialog
                open={confirmOpen}
                onOpenChange={setConfirmOpen}
                tone="update"
                size="compact"
                title="Change Subscription GST Rate"
                description="Applies to every subscription purchase, upgrade, add-on and renewal from now on."
                processing={form.processing}
                error={
                    Object.keys(form.errors).length > 0 ? (
                        <ConfirmationErrorSummary
                            subject="The GST rate"
                            errors={errorMessages(form.errors)}
                        />
                    ) : undefined
                }
                onConfirm={save}
            >
                <ChangeComparisonTable
                    changes={[
                        {
                            label: 'GST Rate',
                            previous: rateLabel(gst.gst_rate_id),
                            next: rateLabel(form.data.gst_rate_id),
                            changeType: isConfigured ? 'modified' : 'added',
                            nextTone: 'info',
                            bold: true,
                        },
                    ]}
                />
                {isConfigured ? (
                    <ConfirmationEditRemark remark={form.data.remark} />
                ) : null}
                <ConfirmationNotice
                    tone="info"
                    items={[
                        'New quotes and checkouts use the new rate.',
                        'Paid and invoiced amounts keep their original rate.',
                    ]}
                    testId="confirmation-consequences"
                />
            </ConfirmationDialog>
        </FormSection>
    );
}

function PlanTable({
    module,
    plans,
    canCreate,
    onEdit,
    onCreate,
    onEditPeriodPrices,
}: {
    module: ModuleOption;
    plans: PlanRow[];
    canCreate: boolean;
    onEdit: (row: PlanRow) => void;
    onCreate: () => void;
    onEditPeriodPrices: (row: PlanRow) => void;
}) {
    const columns = useMemo<DataTableColumn<PlanRow>[]>(
        () => [
            {
                id: 'name',
                header: 'Plan',
                priority: 0,
                cell: (row) => <span className="font-medium">{row.name}</span>,
            },
            {
                id: 'price',
                header: 'Annual Price',
                priority: 0,
                cell: (row) => (
                    <div>
                        <span>{formatInr(row.annual_price)}</span>
                        {Object.keys(row.period_prices).length > 0 ? (
                            <span className="block text-xs text-muted-foreground">
                                {Object.keys(row.period_prices).length} custom
                                period price(s)
                            </span>
                        ) : null}
                    </div>
                ),
            },
            {
                id: 'capacity',
                header: `Included ${module.capacity_label}`,
                priority: 1,
                cell: (row) => formatQuantity(row.capacity_units),
            },
            {
                id: 'status',
                header: 'Availability',
                priority: 1,
                cell: (row) => (
                    <WorkspaceStatusBadge
                        status={row.is_active ? 'active' : 'inactive'}
                    />
                ),
            },
        ],
        [module.capacity_label],
    );

    return (
        <section
            aria-labelledby={`module-${module.value}`}
            className="overflow-hidden rounded-xl border border-border bg-card shadow-xs"
        >
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-3">
                <h2 id={`module-${module.value}`} className="font-semibold">
                    {module.label} Plans
                </h2>
                {canCreate ? (
                    <Button size="sm" variant="outline" onClick={onCreate}>
                        <Plus className="size-4" aria-hidden />
                        Add Plan
                    </Button>
                ) : null}
            </div>
            <ResponsiveDataTable
                caption={`${module.label} plans`}
                columns={columns}
                rows={plans}
                rowKey={(row) => row.id}
                emptyTitle="No plans"
                emptyDescription="No plans are configured for this module."
                actions={(row) => (
                    <div className="flex items-center gap-1">
                        {row.period_prices_url ? (
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() => onEditPeriodPrices(row)}
                                aria-label={`Period prices for ${row.name}`}
                            >
                                <CalendarClock className="size-4" aria-hidden />
                                Periods
                            </Button>
                        ) : null}
                        {row.update_url ? (
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() => onEdit(row)}
                                aria-label={`Edit ${row.name}`}
                            >
                                <Pencil className="size-4" aria-hidden />
                                Edit
                            </Button>
                        ) : null}
                    </div>
                )}
            />
        </section>
    );
}

function AddonTable({
    addons,
    search,
    onSearchChange,
    canCreate,
    onCreate,
    onEdit,
    onEditPeriodPrices,
}: {
    addons: AddonRow[];
    search: string;
    onSearchChange: (v: string) => void;
    canCreate: boolean;
    onCreate: () => void;
    onEdit: (row: AddonRow) => void;
    onEditPeriodPrices: (row: AddonRow) => void;
}) {
    const columns = useMemo<DataTableColumn<AddonRow>[]>(
        () => [
            {
                id: 'name',
                header: 'Add-on',
                priority: 0,
                cell: (row) => (
                    <div>
                        <span className="font-medium">{row.name}</span>
                        <div className="mt-0.5 flex flex-wrap gap-1">
                            <Badge variant="outline" className="text-[11px]">
                                {row.addon_type}
                            </Badge>
                            {row.parent_mode !== 'none' ? (
                                <Badge
                                    variant="secondary"
                                    className="text-[11px]"
                                >
                                    {row.parent_mode === 'parent_addon'
                                        ? `Depends: ${row.required_parent_addon_codes.join(', ')}`
                                        : `${row.parent_mode}: ${row.required_parent_modules.join(', ')}`}
                                </Badge>
                            ) : (
                                <Badge
                                    variant="outline"
                                    className="text-[11px]"
                                >
                                    Global
                                </Badge>
                            )}
                        </div>
                    </div>
                ),
            },
            {
                id: 'price',
                header: 'Annual Price',
                priority: 0,
                cell: (row) => (
                    <div>
                        <span>
                            {`${formatInr(row.annual_price)}${row.unit_label ? ` / ${row.unit_label}` : ''}`}
                        </span>
                        {row.is_quantifiable ? (
                            <span className="block text-xs text-muted-foreground">
                                Min {row.min_quantity}
                                {row.max_quantity
                                    ? ` · Max ${row.max_quantity}`
                                    : ''}
                                {row.quantity_increment > 1
                                    ? ` · Step ${row.quantity_increment}`
                                    : ''}
                            </span>
                        ) : null}
                    </div>
                ),
            },
            {
                id: 'pack',
                header: 'Pack / Eligibility',
                priority: 2,
                cell: (row) =>
                    row.credit_units_per_unit
                        ? `${formatQuantity(row.credit_units_per_unit)} credits`
                        : row.storage_gb_per_unit
                          ? `${row.storage_gb_per_unit} GB`
                          : [
                                row.available_on_new_purchase ? 'New' : null,
                                row.available_on_renewal ? 'Renewal' : null,
                            ]
                                .filter(Boolean)
                                .join(' · ') || '—',
            },
            {
                id: 'status',
                header: 'Availability',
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
            aria-labelledby="addons-heading"
            className="overflow-hidden rounded-xl border border-border bg-card shadow-xs"
        >
            <div className="flex flex-wrap items-center justify-between gap-3 border-b border-border px-4 py-3">
                <h2 id="addons-heading" className="font-semibold">
                    Add-ons
                </h2>
                <div className="flex flex-wrap items-center gap-2">
                    <div className="relative">
                        <Search className="pointer-events-none absolute top-2.5 left-2.5 size-4 text-muted-foreground" />
                        <Input
                            aria-label="Filter add-ons"
                            placeholder="Search add-ons..."
                            value={search}
                            onChange={(e) => onSearchChange(e.target.value)}
                            className="h-8 w-48 pl-8 text-sm"
                        />
                    </div>
                    {canCreate ? (
                        <Button size="sm" variant="outline" onClick={onCreate}>
                            <Plus className="size-4" aria-hidden />
                            Add Add-on
                        </Button>
                    ) : null}
                </div>
            </div>
            <ResponsiveDataTable
                caption="Subscription add-ons"
                columns={columns}
                rows={addons}
                rowKey={(row) => row.id}
                emptyTitle="No add-ons"
                emptyDescription="No add-ons match your filter."
                actions={(row) => (
                    <div className="flex items-center gap-1">
                        {row.period_prices_url ? (
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() => onEditPeriodPrices(row)}
                                aria-label={`Period prices for ${row.name}`}
                            >
                                <CalendarClock className="size-4" aria-hidden />
                                Periods
                            </Button>
                        ) : null}
                        {row.update_url ? (
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() => onEdit(row)}
                                aria-label={`Edit ${row.name}`}
                            >
                                <Pencil className="size-4" aria-hidden />
                                Edit
                            </Button>
                        ) : null}
                    </div>
                )}
            />
        </section>
    );
}

function PricingRules({
    rules,
}: {
    rules: SubscriptionCatalogueProps['pricingRules'];
}) {
    return (
        <FormSection
            title="Effective Pricing & Capacity Snapshot"
            description="Summary of rules currently active on this catalogue version."
            columns={3}
        >
            <div className="text-sm">
                <p className="font-medium">Included capacity</p>
                <p className="text-muted-foreground">
                    {rules.included_branches} branches,{' '}
                    {rules.included_branches * rules.seats_per_included_branch}{' '}
                    users, {rules.included_storage_gb} GB storage
                </p>
            </div>
            <div className="text-sm">
                <p className="font-medium">Multi-module discounts</p>
                <ul className="text-muted-foreground">
                    {rules.bundle_discounts.map((d) => (
                        <li key={d.label}>
                            {d.label}: {formatPercent(d.percent)}
                        </li>
                    ))}
                </ul>
            </div>
            <div className="text-sm">
                <p className="font-medium">Active billing periods</p>
                <ul className="text-muted-foreground">
                    {rules.tenures.map((t) => (
                        <li key={t.value}>
                            {t.label}: {formatPercent(t.discount_percent)} off
                        </li>
                    ))}
                </ul>
            </div>
        </FormSection>
    );
}
