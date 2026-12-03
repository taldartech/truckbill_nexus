<?php

namespace App\Http\Controllers\Admin;

use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Billing\PlatformBillingProfileService;
use App\Domains\Subscription\Capacity\CommercialCapacityResolver;
use App\Domains\Subscription\Catalogue\AddonDependencyResolver;
use App\Domains\Subscription\Catalogue\BillingPeriodService;
use App\Domains\Subscription\Catalogue\CommercialCatalogueConfigService;
use App\Domains\Subscription\Catalogue\CommercialVersioningService;
use App\Domains\Subscription\Catalogue\SubscriptionCatalogueAdminService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Subscription\Enums\SubscriptionTenure;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Lifecycle\LifecyclePolicyService;
use App\Domains\Subscription\Pricing\CommercialPricingPolicyService;
use App\Domains\Tax\GstRateService;
use App\Http\Controllers\Controller;
use App\Models\GstRate;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionBillingPeriod;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionDiscountRule;
use App\Models\SubscriptionIncludedCapacityRule;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPricingPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Internal Admin/CRM Subscription Catalogue: module plans, add-ons, billing periods,
 * included capacity rules, discount rules, pricing policy, versioning, lifecycle policy, and GST rate.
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
        private readonly CommercialPricingPolicyService $pricingPolicy = new CommercialPricingPolicyService,
        private readonly CommercialVersioningService $versioning = new CommercialVersioningService,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->internalAuth->authorizeAnyOrAbort($request, self::VIEW_PERMISSIONS);
        $canManage = $this->internalAuth->allows($actor, PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE);

        $activeCatalogue = $this->catalogue->activeCatalogue();
        $requestedVersionId = is_string($request->query('catalogue_version_id')) ? $request->query('catalogue_version_id') : null;
        $inspectedCatalogue = ($requestedVersionId !== null && $requestedVersionId !== '')
            ? (SubscriptionCatalogueVersion::query()->find($requestedVersionId) ?? $activeCatalogue)
            : $activeCatalogue;

        $plans = $inspectedCatalogue === null ? collect() : SubscriptionPlan::query()
            ->where('catalogue_version_id', $inspectedCatalogue->id)
            ->with('periodPrices')
            ->orderBy('module')
            ->orderBy('sort_order')
            ->get();
        $addons = $inspectedCatalogue === null ? collect() : SubscriptionAddon::query()
            ->where('catalogue_version_id', $inspectedCatalogue->id)
            ->with('periodPrices')
            ->orderBy('sort_order')
            ->get();
        $billingPeriods = $this->periods->listAll();
        $capacityRules = $inspectedCatalogue === null ? collect() : SubscriptionIncludedCapacityRule::query()
            ->where('catalogue_version_id', $inspectedCatalogue->id)
            ->orderBy('sort_order')
            ->get();
        $discountRules = $inspectedCatalogue === null ? collect() : SubscriptionDiscountRule::query()
            ->where('catalogue_version_id', $inspectedCatalogue->id)
            ->orderBy('priority')
            ->orderBy('name')
            ->get();

        $policy = $this->lifecyclePolicy->current();
        $globalPricingPolicy = $this->pricingPolicy->currentPolicy();
        $versions = $this->versioning->listVersions();
        $activeDraft = $versions->firstWhere('status', SubscriptionCatalogueVersion::STATUS_DRAFT);
        $resolvedIncluded = $this->capacityResolver->resolve($inspectedCatalogue, collect());
        $taxSetting = $this->billingProfiles->subscriptionTaxSetting();

        return Inertia::render('admin/subscription-catalogue', [
            'canManage' => $canManage,
            'catalogue' => $inspectedCatalogue === null ? null : [
                'id' => $inspectedCatalogue->id,
                'code' => $inspectedCatalogue->code,
                'name' => $inspectedCatalogue->name,
                'status' => $inspectedCatalogue->status ?? ($inspectedCatalogue->is_active ? 'published' : 'archived'),
                'is_active' => (bool) $inspectedCatalogue->is_active,
                'effective_from' => $inspectedCatalogue->effective_from?->toDateString(),
                'published_at' => $inspectedCatalogue->published_at?->toIso8601String(),
                'publish_remark' => $inspectedCatalogue->publish_remark,
            ],
            'catalogueVersions' => $versions->map(fn (SubscriptionCatalogueVersion $v): array => [
                'id' => $v->id,
                'code' => $v->code,
                'name' => $v->name,
                'status' => $v->status ?? ($v->is_active ? 'published' : 'archived'),
                'is_active' => (bool) $v->is_active,
                'is_live' => $activeCatalogue !== null && $v->id === $activeCatalogue->id,
                'is_scheduled' => (bool) $v->is_active
                    && $v->status === SubscriptionCatalogueVersion::STATUS_PUBLISHED
                    && $v->effective_from !== null
                    && $v->effective_from->isFuture()
                    && ($activeCatalogue === null || $v->id !== $activeCatalogue->id),
                'effective_from' => $v->effective_from?->toDateString(),
                'published_at' => $v->published_at?->toIso8601String(),
                'publish_remark' => $v->publish_remark,
                'plans_count' => (int) ($v->plans_count ?? 0),
                'addons_count' => (int) ($v->addons_count ?? 0),
                'discount_rules_count' => (int) ($v->discount_rules_count ?? 0),
                'inspect_url' => route('admin.subscription-catalogue', ['catalogue_version_id' => $v->id]),
                'impact_url' => route('admin.subscription-catalogue.versions.impact', $v),
                'publish_url' => $canManage && $v->status === SubscriptionCatalogueVersion::STATUS_DRAFT
                    ? route('admin.subscription-catalogue.versions.publish', $v)
                    : null,
            ])->values()->all(),
            'activeDraft' => $activeDraft === null ? null : [
                'id' => $activeDraft->id,
                'code' => $activeDraft->code,
                'name' => $activeDraft->name,
                'effective_from' => $activeDraft->effective_from?->toDateString(),
                'inspect_url' => route('admin.subscription-catalogue', ['catalogue_version_id' => $activeDraft->id]),
                'impact_url' => route('admin.subscription-catalogue.versions.impact', $activeDraft),
                'publish_url' => $canManage ? route('admin.subscription-catalogue.versions.publish', $activeDraft) : null,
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
            'discountRules' => $discountRules->map(fn (SubscriptionDiscountRule $rule): array => [
                'id' => $rule->id,
                'code' => $rule->code,
                'name' => $rule->name,
                'rule_type' => $rule->rule_type,
                'discount_method' => $rule->discount_method,
                'discount_value' => $rule->formattedValue(),
                'extra_months' => (int) $rule->extra_months,
                'stacking_policy' => $rule->stacking_policy,
                'priority' => (int) $rule->priority,
                'is_enabled' => (bool) $rule->is_enabled,
                'allow_initial' => (bool) $rule->allow_initial,
                'allow_upgrade' => (bool) $rule->allow_upgrade,
                'allow_renewal' => (bool) $rule->allow_renewal,
                'min_modules' => $rule->min_modules !== null ? (int) $rule->min_modules : null,
                'max_modules' => $rule->max_modules !== null ? (int) $rule->max_modules : null,
                'billing_period_code' => $rule->billing_period_code,
                'min_capacity_units' => $rule->min_capacity_units !== null ? (int) $rule->min_capacity_units : null,
                'target_scope' => $rule->target_scope,
                'target_modules' => $rule->target_modules ?? [],
                'effective_from' => $rule->effective_from?->toDateString(),
                'effective_until' => $rule->effective_until?->toDateString(),
                'update_url' => $canManage ? route('admin.subscription-catalogue.discount-rules.update', $rule) : null,
            ])->values()->all(),
            'discountOptions' => [
                'rule_types' => [
                    SubscriptionDiscountRule::TYPE_BUNDLE_TIER,
                    SubscriptionDiscountRule::TYPE_BILLING_PERIOD,
                    SubscriptionDiscountRule::TYPE_RENEWAL,
                    SubscriptionDiscountRule::TYPE_CAPACITY_TIER,
                    SubscriptionDiscountRule::TYPE_MID_TERM_MODULE,
                    SubscriptionDiscountRule::TYPE_CUSTOM_PROMOTIONAL,
                ],
                'discount_methods' => [
                    SubscriptionDiscountRule::METHOD_PERCENTAGE,
                    SubscriptionDiscountRule::METHOD_FIXED_AMOUNT,
                    SubscriptionDiscountRule::METHOD_EXTRA_MONTHS,
                ],
                'stacking_policies' => [
                    SubscriptionDiscountRule::STACK_COMBINE,
                    SubscriptionDiscountRule::STACK_MUTUALLY_EXCLUSIVE,
                    SubscriptionDiscountRule::STACK_HIGHEST_ONLY,
                ],
                'stacking_modes' => [
                    SubscriptionPricingPolicy::STACKING_COMPOUND,
                    SubscriptionPricingPolicy::STACKING_ADDITIVE,
                    SubscriptionPricingPolicy::STACKING_HIGHEST_ONLY,
                ],
            ],
            'pricingPolicy' => [
                'bundle_discount_enabled' => (bool) $globalPricingPolicy->bundle_discount_enabled,
                'period_discount_enabled' => (bool) $globalPricingPolicy->period_discount_enabled,
                'renewal_discount_enabled' => (bool) $globalPricingPolicy->renewal_discount_enabled,
                'mid_term_discount_enabled' => (bool) $globalPricingPolicy->mid_term_discount_enabled,
                'promo_codes_enabled' => (bool) $globalPricingPolicy->promo_codes_enabled,
                'proration_enabled' => (bool) $globalPricingPolicy->proration_enabled,
                'monetary_cap_enabled' => (bool) $globalPricingPolicy->monetary_cap_enabled,
                'monetary_cap_percent' => (string) $globalPricingPolicy->monetary_cap_percent,
                'stacking_mode' => (string) $globalPricingPolicy->stacking_mode,
                'quote_expiry_minutes' => (int) $globalPricingPolicy->quote_expiry_minutes,
                'update_url' => $canManage ? route('admin.subscription-catalogue.pricing-policy.update') : null,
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
                'bundle_discounts' => $discountRules
                    ->where('rule_type', SubscriptionDiscountRule::TYPE_BUNDLE_TIER)
                    ->where('is_enabled', true)
                    ->map(fn (SubscriptionDiscountRule $r): array => [
                        'label' => $r->name,
                        'percent' => $r->formattedValue(),
                    ])->values()->all() ?: [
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
                'live_catalogue' => route('admin.subscription-catalogue'),
                'store_plan' => $canManage ? route('admin.subscription-catalogue.plans.store') : null,
                'store_addon' => $canManage ? route('admin.subscription-catalogue.addons.store') : null,
                'store_billing_period' => $canManage ? route('admin.subscription-catalogue.billing-periods.store') : null,
                'store_capacity_rule' => $canManage ? route('admin.subscription-catalogue.capacity-rules.store') : null,
                'store_discount_rule' => $canManage ? route('admin.subscription-catalogue.discount-rules.store') : null,
                'create_draft_version' => $canManage ? route('admin.subscription-catalogue.versions.draft') : null,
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
            'catalogue_version_id' => ['nullable', 'uuid'],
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
            'catalogue_version_id' => ['nullable', 'uuid'],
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
        $validated = $request->validate([
            'catalogue_version_id' => ['nullable', 'uuid'],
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

        $catalogue = $this->catalogue->resolveEditableCatalogue($validated['catalogue_version_id'] ?? null);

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

    public function updatePricingPolicy(Request $request): RedirectResponse
    {
        $actor = $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE);
        $validated = $request->validate([
            'bundle_discount_enabled' => ['required', 'boolean'],
            'period_discount_enabled' => ['required', 'boolean'],
            'renewal_discount_enabled' => ['required', 'boolean'],
            'mid_term_discount_enabled' => ['required', 'boolean'],
            'promo_codes_enabled' => ['required', 'boolean'],
            'proration_enabled' => ['required', 'boolean'],
            'monetary_cap_enabled' => ['required', 'boolean'],
            'monetary_cap_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'stacking_mode' => ['required', Rule::in([
                SubscriptionPricingPolicy::STACKING_COMPOUND,
                SubscriptionPricingPolicy::STACKING_ADDITIVE,
                SubscriptionPricingPolicy::STACKING_HIGHEST_ONLY,
            ])],
            'quote_expiry_minutes' => ['nullable', 'integer', 'min:5', 'max:1440'],
            'remark' => ['required', 'string', 'max:500'],
        ]);

        return $this->respond(
            fn () => $this->commercialConfig->updatePricingPolicy($actor, $validated, $validated['remark']),
            'Global pricing policy updated.',
        );
    }

    public function storeDiscountRule(Request $request): RedirectResponse
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE);
        $validated = $request->validate([
            'catalogue_version_id' => ['nullable', 'uuid'],
            'name' => ['required', 'string', 'max:120'],
            'code' => ['nullable', 'string', 'max:64'],
            'rule_type' => ['required', Rule::in([
                SubscriptionDiscountRule::TYPE_BUNDLE_TIER,
                SubscriptionDiscountRule::TYPE_BILLING_PERIOD,
                SubscriptionDiscountRule::TYPE_RENEWAL,
                SubscriptionDiscountRule::TYPE_CAPACITY_TIER,
                SubscriptionDiscountRule::TYPE_MID_TERM_MODULE,
                SubscriptionDiscountRule::TYPE_CUSTOM_PROMOTIONAL,
            ])],
            'discount_method' => ['required', Rule::in([
                SubscriptionDiscountRule::METHOD_PERCENTAGE,
                SubscriptionDiscountRule::METHOD_FIXED_AMOUNT,
                SubscriptionDiscountRule::METHOD_EXTRA_MONTHS,
            ])],
            'discount_value' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'extra_months' => ['nullable', 'integer', 'min:0', 'max:36'],
            'stacking_policy' => ['required', Rule::in([
                SubscriptionDiscountRule::STACK_COMBINE,
                SubscriptionDiscountRule::STACK_MUTUALLY_EXCLUSIVE,
                SubscriptionDiscountRule::STACK_HIGHEST_ONLY,
            ])],
            'priority' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'is_enabled' => ['required', 'boolean'],
            'allow_initial' => ['required', 'boolean'],
            'allow_upgrade' => ['required', 'boolean'],
            'allow_renewal' => ['required', 'boolean'],
            'min_modules' => ['nullable', 'integer', 'min:1', 'max:10'],
            'max_modules' => ['nullable', 'integer', 'min:1', 'max:10'],
            'billing_period_code' => ['nullable', 'string', 'max:64'],
            'min_capacity_units' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'target_scope' => ['nullable', 'string', 'max:40'],
            'target_modules' => ['nullable', 'array'],
            'target_modules.*' => ['string'],
            'effective_from' => ['nullable', 'date'],
            'effective_until' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'remark' => ['required', 'string', 'max:500'],
        ]);

        $catalogue = $this->catalogue->resolveEditableCatalogue($validated['catalogue_version_id'] ?? null);

        return $this->respond(
            fn () => $this->commercialConfig->createDiscountRule($catalogue, $validated, $validated['remark']),
            'Discount rule created.',
        );
    }

    public function updateDiscountRule(Request $request, SubscriptionDiscountRule $rule): RedirectResponse
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'discount_method' => ['nullable', Rule::in([
                SubscriptionDiscountRule::METHOD_PERCENTAGE,
                SubscriptionDiscountRule::METHOD_FIXED_AMOUNT,
                SubscriptionDiscountRule::METHOD_EXTRA_MONTHS,
            ])],
            'discount_value' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'extra_months' => ['nullable', 'integer', 'min:0', 'max:36'],
            'stacking_policy' => ['required', Rule::in([
                SubscriptionDiscountRule::STACK_COMBINE,
                SubscriptionDiscountRule::STACK_MUTUALLY_EXCLUSIVE,
                SubscriptionDiscountRule::STACK_HIGHEST_ONLY,
            ])],
            'priority' => ['required', 'integer', 'min:1', 'max:10000'],
            'is_enabled' => ['required', 'boolean'],
            'allow_initial' => ['required', 'boolean'],
            'allow_upgrade' => ['required', 'boolean'],
            'allow_renewal' => ['required', 'boolean'],
            'min_modules' => ['nullable', 'integer', 'min:1', 'max:10'],
            'max_modules' => ['nullable', 'integer', 'min:1', 'max:10'],
            'billing_period_code' => ['nullable', 'string', 'max:64'],
            'min_capacity_units' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'target_scope' => ['nullable', 'string', 'max:40'],
            'target_modules' => ['nullable', 'array'],
            'target_modules.*' => ['string'],
            'effective_from' => ['nullable', 'date'],
            'effective_until' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'remark' => ['required', 'string', 'max:500'],
        ]);

        return $this->respond(
            fn () => $this->commercialConfig->updateDiscountRule($rule, $validated, $validated['remark']),
            'Discount rule updated.',
        );
    }

    public function createDraftVersion(Request $request): RedirectResponse
    {
        $actor = $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'effective_from' => ['nullable', 'date'],
            'remark' => ['required', 'string', 'max:500'],
        ]);

        try {
            $draft = $this->versioning->createDraftFromActive(
                actor: $actor,
                name: $validated['name'],
                effectiveFrom: ! empty($validated['effective_from']) ? CarbonImmutable::parse((string) $validated['effective_from']) : null,
                remark: $validated['remark'],
            );
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['catalogue' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.subscription-catalogue', ['catalogue_version_id' => $draft->id])
            ->with('success', 'Draft catalogue created from active version. Edit safely before publishing.');
    }

    public function previewVersionImpact(Request $request, SubscriptionCatalogueVersion $version): JsonResponse
    {
        $this->internalAuth->authorizeAnyOrAbort($request, self::VIEW_PERMISSIONS);

        return response()->json($this->versioning->previewImpact($version));
    }

    public function publishVersion(Request $request, SubscriptionCatalogueVersion $version): RedirectResponse
    {
        $actor = $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE);
        $validated = $request->validate([
            'effective_from' => ['nullable', 'date'],
            'remark' => ['required', 'string', 'max:500'],
        ]);

        try {
            $this->versioning->publish(
                actor: $actor,
                draft: $version,
                effectiveFrom: ! empty($validated['effective_from']) ? CarbonImmutable::parse((string) $validated['effective_from']) : null,
                remark: $validated['remark'],
            );
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['catalogue' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.subscription-catalogue')
            ->with('success', 'Catalogue version published. Existing active contracts keep their original pinned prices.');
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
