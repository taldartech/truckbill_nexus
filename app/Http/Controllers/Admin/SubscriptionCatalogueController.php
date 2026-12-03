<?php

namespace App\Http\Controllers\Admin;

use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Billing\PlatformBillingProfileService;
use App\Domains\Subscription\Capacity\CommercialCapacityResolver;
use App\Domains\Subscription\Catalogue\AddonDependencyResolver;
use App\Domains\Subscription\Catalogue\BillingPeriodService;
use App\Domains\Subscription\Catalogue\CommercialCatalogueConfigService;
use App\Domains\Subscription\Catalogue\SubscriptionCatalogueAdminService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Subscription\Enums\SubscriptionTenure;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Lifecycle\LifecyclePolicyService;
use App\Domains\Tax\GstRateService;
use App\Http\Controllers\Controller;
use App\Models\GstRate;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionBillingPeriod;
use App\Models\SubscriptionIncludedCapacityRule;
use App\Models\SubscriptionPlan;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Internal Admin/CRM Subscription Catalogue: module plans, add-ons, billing periods,
 * included capacity rules, lifecycle policy, and the common subscription GST rate.
 */
class SubscriptionCatalogueController extends Controller
{
    /** Sales (CRM) users may view pricing; only subscription billing managers may edit. */
    public const VIEW_PERMISSIONS = [
        PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_VIEW,
        PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE,
        PermissionCodes::INTERNAL_CRM_VIEW,
    ];

    public function __construct(
        private readonly SubscriptionCatalogueAdminService $catalogue = new SubscriptionCatalogueAdminService,
        private readonly PlatformBillingProfileService $billingProfiles = new PlatformBillingProfileService,
        private readonly GstRateService $gstRates = new GstRateService,
        private readonly InternalAuthorization $internalAuth = new InternalAuthorization,
        private readonly BillingPeriodService $periods = new BillingPeriodService,
        private readonly CommercialCatalogueConfigService $commercialConfig = new CommercialCatalogueConfigService,
        private readonly CommercialCapacityResolver $capacityResolver = new CommercialCapacityResolver,
        private readonly LifecyclePolicyService $lifecyclePolicy = new LifecyclePolicyService,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->internalAuth->authorizeAnyOrAbort($request, self::VIEW_PERMISSIONS);
        $canManage = $this->internalAuth->allows($actor, PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE);
        $catalogue = $this->catalogue->activeCatalogue();

        $plans = $catalogue === null ? collect() : SubscriptionPlan::query()
            ->where('catalogue_version_id', $catalogue->id)
            ->with('periodPrices')
            ->orderBy('module')
            ->orderBy('sort_order')
            ->get();
        $addons = $catalogue === null ? collect() : SubscriptionAddon::query()
            ->where('catalogue_version_id', $catalogue->id)
            ->with('periodPrices')
            ->orderBy('sort_order')
            ->get();
        $billingPeriods = $this->periods->listAll();
        $capacityRules = $catalogue === null ? collect() : SubscriptionIncludedCapacityRule::query()
            ->where('catalogue_version_id', $catalogue->id)
            ->orderBy('sort_order')
            ->get();
        $policy = $this->lifecyclePolicy->current();
        $resolvedIncluded = $this->capacityResolver->resolve($catalogue, collect());
        $taxSetting = $this->billingProfiles->subscriptionTaxSetting();

        return Inertia::render('admin/subscription-catalogue', [
            'canManage' => $canManage,
            'catalogue' => $catalogue === null ? null : [
                'code' => $catalogue->code,
                'name' => $catalogue->name,
                'effective_from' => $catalogue->effective_from?->toDateString(),
            ],
            'modules' => array_map(fn (SubscriptionModule $module): array => [
                'value' => $module->value,
                'label' => self::moduleLabel($module->value),
                'capacity_label' => self::capacityLabel($module->value),
            ], SubscriptionModule::cases()),
            'plans' => $plans->map(fn (SubscriptionPlan $plan): array => [
                'id' => $plan->id,
                'module' => $plan->module,
                'name' => $plan->name,
                'annual_price' => (string) $plan->annual_price,
                'period_prices' => $plan->periodPrices
                    ->where('is_active', true)
                    ->mapWithKeys(fn ($pp): array => [$pp->billing_period_code => (string) $pp->price])
                    ->all(),
                'capacity_units' => (int) $plan->capacity_units,
                'is_active' => (bool) $plan->is_active,
                'update_url' => $canManage ? route('admin.subscription-catalogue.plans.update', $plan) : null,
                'period_prices_url' => $canManage ? route('admin.subscription-catalogue.plans.period-prices', $plan) : null,
            ])->values()->all(),
            'addons' => $addons->map(fn (SubscriptionAddon $addon): array => [
                'id' => $addon->id,
                'code' => $addon->code,
                'addon_type' => $addon->addon_type ?? 'feature',
                'parent_mode' => $addon->parentMode(),
                'required_parent_modules' => $addon->requiredModules(),
                'required_parent_addon_codes' => $addon->requiredAddonCodes(),
                'charge_type' => $addon->charge_type ?? 'recurring',
                'name' => $addon->name,
                'description' => $addon->description,
                'annual_price' => (string) $addon->annual_price,
                'period_prices' => $addon->periodPrices
                    ->where('is_active', true)
                    ->mapWithKeys(fn ($pp): array => [$pp->billing_period_code => (string) $pp->price])
                    ->all(),
                'unit_label' => $addon->unit_label,
                'is_quantifiable' => (bool) $addon->is_quantifiable,
                'min_quantity' => (int) ($addon->min_quantity ?? 1),
                'max_quantity' => $addon->max_quantity !== null ? (int) $addon->max_quantity : null,
                'quantity_increment' => (int) ($addon->quantity_increment ?? 1),
                'available_on_new_purchase' => (bool) ($addon->available_on_new_purchase ?? true),
                'available_on_renewal' => (bool) ($addon->available_on_renewal ?? true),
                'credit_units_per_unit' => (int) $addon->credit_units_per_unit > 0 ? (int) $addon->credit_units_per_unit : null,
                'storage_gb_per_unit' => (int) $addon->storage_bytes_per_unit > 0
                    ? intdiv((int) $addon->storage_bytes_per_unit, SubscriptionCatalogueAdminService::BYTES_PER_GB)
                    : null,
                'is_active' => (bool) $addon->is_active,
                'update_url' => $canManage ? route('admin.subscription-catalogue.addons.update', $addon) : null,
                'period_prices_url' => $canManage ? route('admin.subscription-catalogue.addons.period-prices', $addon) : null,
            ])->values()->all(),
            'billingPeriods' => $billingPeriods->map(fn (SubscriptionBillingPeriod $period): array => [
                'id' => $period->id,
                'code' => $period->code,
                'name' => $period->name,
                'duration_value' => (int) $period->duration_value,
                'duration_unit' => $period->duration_unit,
                'billing_months' => $this->periods->effectiveMonths($period),
                'duration_days' => $period->duration_days !== null ? (int) $period->duration_days : null,
                'instalment_count' => (int) $period->instalment_count,
                'discount_percent' => $period->formattedDiscountPercent(),
                'is_active' => (bool) $period->is_active,
                'allow_new_purchase' => (bool) $period->allow_new_purchase,
                'allow_renewal' => (bool) $period->allow_renewal,
                'sort_order' => (int) $period->sort_order,
                'update_url' => $canManage ? route('admin.subscription-catalogue.billing-periods.update', $period) : null,
            ])->values()->all(),
            'capacityRules' => $capacityRules->map(fn (SubscriptionIncludedCapacityRule $rule): array => [
                'id' => $rule->id,
                'code' => $rule->code,
                'name' => $rule->name,
                'resource_type' => $rule->resource_type,
                'scope_type' => $rule->scope_type,
                'module' => $rule->module,
                'aggregation_strategy' => $rule->aggregation_strategy,
                'is_enabled' => (bool) $rule->is_enabled,
                'is_unlimited' => (bool) $rule->is_unlimited,
                'included_quantity' => (int) $rule->included_quantity,
                'effective_from' => $rule->effective_from?->toIso8601String(),
                'effective_until' => $rule->effective_until?->toIso8601String(),
                'is_active' => (bool) $rule->is_active,
                'update_url' => $canManage ? route('admin.subscription-catalogue.capacity-rules.update', $rule) : null,
            ])->values()->all(),
            'capacityOptions' => [
                'resource_types' => CommercialCatalogueConfigService::RESOURCE_TYPES,
                'aggregation_strategies' => CommercialCatalogueConfigService::AGGREGATION_STRATEGIES,
            ],
            'lifecyclePolicy' => [
                'trial_days' => (int) $policy->trial_days,
                'trial_enabled' => (bool) $policy->trial_enabled,
                'trial_include_accounting' => (bool) $policy->trial_include_accounting,
                'paid_grace_days' => (int) $policy->paid_grace_days,
                'owner_is_billable_seat' => (bool) $policy->owner_is_billable_seat,
                'storage_alert_percent' => (int) $policy->storage_alert_percent,
                'storage_block_percent' => (int) $policy->storage_block_percent,
                'quota_alert_percent' => (int) $policy->quota_alert_percent,
                'quota_block_percent' => (int) $policy->quota_block_percent,
                'update_url' => $canManage ? route('admin.subscription-catalogue.lifecycle-policy.update') : null,
            ],
            'pricingRules' => [
                'included_branches' => $resolvedIncluded['included_branches'],
                'seats_per_included_branch' => $resolvedIncluded['seats_per_included_branch'],
                'included_storage_gb' => $resolvedIncluded['included_storage_gb'],
                'bundle_discounts' => [
                    ['label' => '1 module', 'percent' => '0'],
                    ['label' => '2 modules', 'percent' => '10'],
                    ['label' => '3 modules', 'percent' => '15'],
                ],
                'tenures' => $billingPeriods->where('is_active', true)->isNotEmpty()
                    ? $billingPeriods->where('is_active', true)->map(fn (SubscriptionBillingPeriod $period): array => [
                        'value' => $period->code,
                        'label' => $period->name,
                        'discount_percent' => $period->formattedDiscountPercent(),
                    ])->values()->all()
                    : array_map(fn (SubscriptionTenure $tenure): array => [
                        'value' => $tenure->value,
                        'label' => self::tenureLabel($tenure),
                        'discount_percent' => $tenure->discountPercent(),
                    ], SubscriptionTenure::cases()),
            ],
            'gst' => [
                'gst_rate_id' => $taxSetting?->gst_rate_id,
                'gst_rate_percent' => $taxSetting !== null ? (string) $taxSetting->gst_rate_percent : null,
                'updated_at' => $taxSetting?->updated_at?->toIso8601String(),
                'options' => $this->gstRates->listActive()->map(fn (GstRate $rate): array => [
                    'id' => $rate->id,
                    'label' => $rate->displayLabel(),
                ])->values()->all(),
                'update_url' => $canManage ? route('admin.subscription-catalogue.gst.update') : null,
            ],
            'links' => [
                'calculator' => route('admin.subscription-calculator'),
                'store_plan' => $canManage ? route('admin.subscription-catalogue.plans.store') : null,
                'store_addon' => $canManage ? route('admin.subscription-catalogue.addons.store') : null,
                'store_billing_period' => $canManage ? route('admin.subscription-catalogue.billing-periods.store') : null,
                'store_capacity_rule' => $canManage ? route('admin.subscription-catalogue.capacity-rules.store') : null,
                'promo_codes' => $this->internalAuth->allowsAny($actor, SubscriptionPromoCodeController::VIEW_PERMISSIONS)
                    ? route('admin.subscription-promo-codes.index')
                    : null,
            ],
        ]);
    }

    public function storePlan(Request $request): RedirectResponse
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE);
        $validated = $request->validate([
            'module' => ['required', Rule::enum(SubscriptionModule::class)],
            'name' => ['required', 'string', 'max:120'],
            'annual_price' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'capacity_units' => ['required', 'integer', 'min:0', 'max:10000000'],
        ]);

        return $this->respond(
            fn () => $this->catalogue->createPlan($validated),
            'Plan created. It is available for new purchases.',
        );
    }

    public function updatePlan(Request $request, SubscriptionPlan $plan): RedirectResponse
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'annual_price' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'capacity_units' => ['required', 'integer', 'min:0', 'max:10000000'],
            'is_active' => ['required', 'boolean'],
            'remark' => ['required', 'string', 'max:500'],
        ]);

        return $this->respond(
            fn () => $this->catalogue->updatePlan($plan, $validated, $validated['remark']),
            'Plan updated. Existing contracts and invoices keep their original prices.',
        );
    }

    public function storeAddon(Request $request): RedirectResponse
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => ['nullable', 'string', 'max:64'],
            'addon_type' => ['nullable', Rule::in(AddonDependencyResolver::ADDON_TYPES)],
            'parent_mode' => ['nullable', Rule::in(AddonDependencyResolver::PARENT_MODES)],
            'required_parent_modules' => ['nullable', 'array'],
            'required_parent_modules.*' => ['string'],
            'required_parent_addon_codes' => ['nullable', 'array'],
            'required_parent_addon_codes.*' => ['string'],
            'charge_type' => ['nullable', Rule::in(AddonDependencyResolver::CHARGE_TYPES)],
            'unit_label' => ['nullable', 'string', 'max:64'],
            'description' => ['nullable', 'string', 'max:500'],
            'annual_price' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'is_quantifiable' => ['nullable', 'boolean'],
            'min_quantity' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'max_quantity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'quantity_increment' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'available_on_new_purchase' => ['nullable', 'boolean'],
            'available_on_renewal' => ['nullable', 'boolean'],
            'credit_units_per_unit' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'storage_gb_per_unit' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'is_active' => ['nullable', 'boolean'],
            'remark' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->respond(
            fn () => $this->catalogue->createAddon($validated, (string) ($validated['remark'] ?? '')),
            'Add-on created and dependency rules verified.',
        );
    }

    public function updateAddon(Request $request, SubscriptionAddon $addon): RedirectResponse
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'annual_price' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'addon_type' => ['nullable', Rule::in(AddonDependencyResolver::ADDON_TYPES)],
            'parent_mode' => ['nullable', Rule::in(AddonDependencyResolver::PARENT_MODES)],
            'required_parent_modules' => ['nullable', 'array'],
            'required_parent_modules.*' => ['string'],
            'required_parent_addon_codes' => ['nullable', 'array'],
            'required_parent_addon_codes.*' => ['string'],
            'charge_type' => ['nullable', Rule::in(AddonDependencyResolver::CHARGE_TYPES)],
            'unit_label' => ['nullable', 'string', 'max:64'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_quantifiable' => ['nullable', 'boolean'],
            'min_quantity' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'max_quantity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'quantity_increment' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'available_on_new_purchase' => ['nullable', 'boolean'],
            'available_on_renewal' => ['nullable', 'boolean'],
            'credit_units_per_unit' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'storage_gb_per_unit' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'is_active' => ['required', 'boolean'],
            'remark' => ['required', 'string', 'max:500'],
        ]);

        return $this->respond(
            fn () => $this->catalogue->updateAddon($addon, $validated, $validated['remark']),
            'Add-on updated. Existing contracts and invoices keep their original prices.',
        );
    }

    public function updateGst(Request $request): RedirectResponse
    {
        $actor = $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE);
        $validated = $request->validate([
            'gst_rate_id' => ['required', 'uuid'],
            'remark' => ['nullable', 'string', 'max:500'],
        ]);

        $this->billingProfiles->updateSubscriptionGstRate($actor, $validated['gst_rate_id'], (string) ($validated['remark'] ?? ''));

        return back()->with('success', 'Subscription GST rate saved. It applies to future purchases only.');
    }

    public function storeBillingPeriod(Request $request): RedirectResponse
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'code' => ['nullable', 'string', 'max:64'],
            'duration_value' => ['required', 'integer', 'min:1', 'max:3650'],
            'duration_unit' => ['required', Rule::in(CommercialCatalogueConfigService::DURATION_UNITS)],
            'instalment_count' => ['nullable', 'integer', 'min:1', 'max:36'],
            'discount_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
            'allow_new_purchase' => ['nullable', 'boolean'],
            'allow_renewal' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'remark' => ['required', 'string', 'max:500'],
        ]);

        return $this->respond(
            fn () => $this->commercialConfig->createBillingPeriod($validated, $validated['remark']),
            'Billing period created.',
        );
    }

    public function updateBillingPeriod(Request $request, SubscriptionBillingPeriod $period): RedirectResponse
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'duration_value' => ['required', 'integer', 'min:1', 'max:3650'],
            'duration_unit' => ['required', Rule::in(CommercialCatalogueConfigService::DURATION_UNITS)],
            'instalment_count' => ['nullable', 'integer', 'min:1', 'max:36'],
            'discount_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'is_active' => ['required', 'boolean'],
            'allow_new_purchase' => ['required', 'boolean'],
            'allow_renewal' => ['required', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'remark' => ['required', 'string', 'max:500'],
        ]);

        return $this->respond(
            fn () => $this->commercialConfig->updateBillingPeriod($period, $validated, $validated['remark']),
            'Billing period updated.',
        );
    }

    public function syncPlanPeriodPrices(Request $request, SubscriptionPlan $plan): RedirectResponse
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE);
        $validated = $request->validate([
            'period_prices' => ['required', 'array'],
            'period_prices.*' => ['nullable', 'numeric', 'gt:0', 'max:99999999'],
            'remark' => ['required', 'string', 'max:500'],
        ]);

        return $this->respond(
            fn () => $this->commercialConfig->syncPlanPeriodPrices($plan, $validated['period_prices'], $validated['remark']),
            'Plan billing-period prices saved.',
        );
    }

    public function syncAddonPeriodPrices(Request $request, SubscriptionAddon $addon): RedirectResponse
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE);
        $validated = $request->validate([
            'period_prices' => ['required', 'array'],
            'period_prices.*' => ['nullable', 'numeric', 'gt:0', 'max:99999999'],
            'remark' => ['required', 'string', 'max:500'],
        ]);

        return $this->respond(
            fn () => $this->commercialConfig->syncAddonPeriodPrices($addon, $validated['period_prices'], $validated['remark']),
            'Add-on billing-period prices saved.',
        );
    }

    public function storeCapacityRule(Request $request): RedirectResponse
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE);
        $catalogue = $this->catalogue->activeCatalogue();
        if ($catalogue === null) {
            return back()->withErrors(['catalogue' => 'No active catalogue configured.']);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'resource_type' => ['required', Rule::in(CommercialCatalogueConfigService::RESOURCE_TYPES)],
            'scope_type' => ['required', Rule::in(['global', 'module'])],
            'module' => ['nullable', Rule::enum(SubscriptionModule::class)],
            'aggregation_strategy' => ['required', Rule::in(CommercialCatalogueConfigService::AGGREGATION_STRATEGIES)],
            'is_enabled' => ['required', 'boolean'],
            'is_unlimited' => ['required', 'boolean'],
            'included_quantity' => ['required', 'integer', 'min:0', 'max:10000000'],
            'effective_from' => ['nullable', 'date'],
            'effective_until' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'remark' => ['required', 'string', 'max:500'],
        ]);

        return $this->respond(
            fn () => $this->commercialConfig->createCapacityRule($catalogue, $validated, $validated['remark']),
            'Included capacity rule created.',
        );
    }

    public function updateCapacityRule(Request $request, SubscriptionIncludedCapacityRule $rule): RedirectResponse
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'scope_type' => ['nullable', Rule::in(['global', 'module'])],
            'module' => ['nullable', Rule::enum(SubscriptionModule::class)],
            'aggregation_strategy' => ['required', Rule::in(CommercialCatalogueConfigService::AGGREGATION_STRATEGIES)],
            'is_enabled' => ['required', 'boolean'],
            'is_unlimited' => ['required', 'boolean'],
            'included_quantity' => ['required', 'integer', 'min:0', 'max:10000000'],
            'effective_from' => ['nullable', 'date'],
            'effective_until' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'is_active' => ['nullable', 'boolean'],
            'remark' => ['required', 'string', 'max:500'],
        ]);

        return $this->respond(
            fn () => $this->commercialConfig->updateCapacityRule($rule, $validated, $validated['remark']),
            'Included capacity rule updated.',
        );
    }

    public function updateLifecyclePolicy(Request $request): RedirectResponse
    {
        $actor = $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE);
        $validated = $request->validate([
            'trial_days' => ['required', 'integer', 'min:0', 'max:365'],
            'trial_enabled' => ['required', 'boolean'],
            'trial_include_accounting' => ['required', 'boolean'],
            'paid_grace_days' => ['required', 'integer', 'min:0', 'max:365'],
            'owner_is_billable_seat' => ['required', 'boolean'],
            'storage_alert_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'storage_block_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'quota_alert_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'quota_block_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'remark' => ['required', 'string', 'max:500'],
        ]);

        return $this->respond(
            fn () => $this->commercialConfig->updateLifecyclePolicy($actor, $validated, $validated['remark']),
            'Trial, grace, and threshold lifecycle policy updated.',
        );
    }

    public static function moduleLabel(string $module): string
    {
        return match ($module) {
            'broker' => 'Broker',
            'ownfleet' => 'OwnFleet',
            'partload' => 'Partload',
            default => ucfirst($module),
        };
    }

    public static function tenureLabel(SubscriptionTenure $tenure): string
    {
        return match ($tenure) {
            SubscriptionTenure::Monthly => 'Monthly',
            SubscriptionTenure::Quarterly => 'Quarterly',
            SubscriptionTenure::HalfYearly => 'Half-Yearly',
            SubscriptionTenure::Yearly => 'Yearly',
            SubscriptionTenure::ThreeYearFullAdvance => '3-Year Full Advance',
            SubscriptionTenure::ThreeYearAnnualInstalments => '3-Year Annual Instalments',
        };
    }

    private static function capacityLabel(string $module): string
    {
        return $module === 'ownfleet' ? 'Vehicles' : 'LR credits / year';
    }

    private function respond(callable $action, string $successMessage): RedirectResponse
    {
        try {
            $action();
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['catalogue' => $e->getMessage()]);
        }

        return back()->with('success', $successMessage);
    }
}
