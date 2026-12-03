<?php

namespace App\Http\Controllers\Admin;

use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Subscription\Capacity\CommercialCapacityResolver;
use App\Domains\Subscription\Catalogue\BillingPeriodService;
use App\Domains\Subscription\Catalogue\SubscriptionCalculatorService;
use App\Domains\Subscription\Catalogue\SubscriptionCatalogueAdminService;
use App\Domains\Subscription\Enums\SubscriptionTenure;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Pricing\CommercialPricingPolicyService;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\State;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionBillingPeriod;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Internal Admin/CRM subscription simulator — pricing only, no company, contract or payment mutation.
 */
class SubscriptionCalculatorController extends Controller
{
    private const PRICED_BY_REQUIREMENT = ['extra_branch', 'extra_user', 'lr_credits_broker', 'lr_credits_partload', 'extra_storage'];

    public function __construct(
        private readonly SubscriptionCalculatorService $calculator = new SubscriptionCalculatorService,
        private readonly SubscriptionCatalogueAdminService $catalogue = new SubscriptionCatalogueAdminService,
        private readonly InternalAuthorization $internalAuth = new InternalAuthorization,
        private readonly BillingPeriodService $periods = new BillingPeriodService,
        private readonly CommercialCapacityResolver $capacityResolver = new CommercialCapacityResolver,
        private readonly CommercialPricingPolicyService $pricingPolicy = new CommercialPricingPolicyService,
    ) {}

    public function index(Request $request): Response
    {
        $this->internalAuth->authorizeAnyOrAbort($request, SubscriptionCatalogueController::VIEW_PERMISSIONS);
        $catalogue = $this->catalogue->activeCatalogue();

        $versions = SubscriptionCatalogueVersion::query()
            ->whereIn('status', [SubscriptionCatalogueVersion::STATUS_PUBLISHED, SubscriptionCatalogueVersion::STATUS_DRAFT])
            ->orderByDesc('is_active')
            ->orderByDesc('created_at')
            ->get();

        if ($versions->isEmpty() && $catalogue !== null) {
            $versions = collect([$catalogue]);
        }

        $versionCatalogues = $versions->map(function (SubscriptionCatalogueVersion $version): array {
            $plans = SubscriptionPlan::query()
                ->where('catalogue_version_id', $version->id)
                ->where('is_active', true)
                ->orderBy('module')
                ->orderBy('sort_order')
                ->get();
            $featureAddons = SubscriptionAddon::query()
                ->where('catalogue_version_id', $version->id)
                ->where('is_active', true)
                ->whereNotIn('code', self::PRICED_BY_REQUIREMENT)
                ->orderBy('sort_order')
                ->get();

            return [
                'id' => $version->id,
                'code' => $version->code,
                'name' => $version->name,
                'status' => $version->status ?? ($version->is_active ? 'published' : 'archived'),
                'is_active' => (bool) $version->is_active,
                'modules' => $this->mapModules($plans),
                'addons' => $this->mapAddons($featureAddons),
            ];
        })->values()->all();

        $plans = $catalogue === null ? collect() : SubscriptionPlan::query()
            ->where('catalogue_version_id', $catalogue->id)
            ->where('is_active', true)
            ->orderBy('module')
            ->orderBy('sort_order')
            ->get();
        $featureAddons = $catalogue === null ? collect() : SubscriptionAddon::query()
            ->where('catalogue_version_id', $catalogue->id)
            ->where('is_active', true)
            ->whereNotIn('code', self::PRICED_BY_REQUIREMENT)
            ->orderBy('sort_order')
            ->get();

        $activePeriods = $this->periods->listActive();
        $tenures = $activePeriods->isNotEmpty()
            ? $activePeriods->map(fn (SubscriptionBillingPeriod $period): array => [
                'value' => $period->code,
                'label' => $period->name,
                'discount_percent' => $period->formattedDiscountPercent(),
                'months' => $this->periods->effectiveMonths($period),
                'duration_unit' => $period->duration_unit,
                'duration_value' => (int) $period->duration_value,
                'duration_days' => $period->duration_days !== null ? (int) $period->duration_days : null,
                'allow_new_purchase' => (bool) $period->allow_new_purchase,
                'allow_renewal' => (bool) $period->allow_renewal,
            ])->values()->all()
            : array_map(fn (SubscriptionTenure $tenure): array => [
                'value' => $tenure->value,
                'label' => SubscriptionCatalogueController::tenureLabel($tenure),
                'discount_percent' => $tenure->discountPercent(),
                'months' => $tenure->months(),
                'duration_unit' => $tenure->months() >= 12 ? 'year' : 'month',
                'duration_value' => $tenure->months() >= 12 ? intdiv($tenure->months(), 12) : $tenure->months(),
                'duration_days' => null,
                'allow_new_purchase' => true,
                'allow_renewal' => true,
            ], SubscriptionTenure::cases());

        $included = $this->capacityResolver->resolve($catalogue, collect());
        $policy = $this->pricingPolicy->currentPolicy();

        $companies = Company::query()
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->limit(100)
            ->get(['id', 'name', 'state_id'])
            ->map(fn (Company $c): array => [
                'id' => $c->id,
                'name' => $c->name,
                'state_id' => $c->state_id,
            ])->values()->all();

        return Inertia::render('admin/subscription-calculator', [
            'modules' => $this->mapModules($plans),
            'addons' => $this->mapAddons($featureAddons),
            'tenures' => $tenures,
            'catalogueVersions' => $versionCatalogues,
            'activeCatalogueId' => $catalogue?->id,
            'companies' => $companies,
            'pricingPolicy' => [
                'bundle_discount_enabled' => (bool) $policy->bundle_discount_enabled,
                'period_discount_enabled' => (bool) $policy->period_discount_enabled,
                'renewal_discount_enabled' => (bool) $policy->renewal_discount_enabled,
                'mid_term_discount_enabled' => (bool) $policy->mid_term_discount_enabled,
                'promo_codes_enabled' => (bool) $policy->promo_codes_enabled,
                'proration_enabled' => (bool) $policy->proration_enabled,
                'monetary_cap_enabled' => (bool) $policy->monetary_cap_enabled,
                'monetary_cap_percent' => (string) $policy->monetary_cap_percent,
                'stacking_mode' => (string) $policy->stacking_mode,
            ],
            'states' => State::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                ->map(fn (State $state): array => ['id' => $state->id, 'name' => $state->name])->values()->all(),
            'included' => [
                'branches' => $included['included_branches'],
                'branches_unlimited' => $included['branches_unlimited'],
                'users' => $included['included_seats'],
                'seats_unlimited' => $included['seats_unlimited'],
                'storage_gb' => $included['included_storage_gb'],
                'storage_unlimited' => $included['storage_unlimited'],
            ],
            'links' => [
                'quote' => route('admin.subscription-calculator.quote'),
                'catalogue' => route('admin.subscription-catalogue'),
            ],
        ]);
    }

    public function quote(Request $request): JsonResponse
    {
        $this->internalAuth->authorizeAnyOrAbort($request, SubscriptionCatalogueController::VIEW_PERMISSIONS);
        $validated = $request->validate([
            'plan_ids' => ['nullable', 'array', 'max:3'],
            'plan_ids.*' => ['uuid'],
            'addon_ids' => ['nullable', 'array'],
            'addon_ids.*' => ['uuid'],
            'tenure' => ['required', 'string', 'max:64'],
            'mode' => ['nullable', Rule::in(['initial', 'renewal', 'upgrade'])],
            'as_of_date' => ['nullable', 'date'],
            'simulated_company_id' => ['nullable', 'uuid'],
            'catalogue_version_id' => ['nullable', 'uuid'],
            'total_branches' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'total_users' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'broker_lr_credits' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'partload_lr_credits' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'total_storage_gb' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'state_id' => ['nullable', 'uuid'],
            'promo_code' => ['nullable', 'string', 'max:64'],
        ]);

        try {
            return response()->json($this->calculator->calculate($validated));
        } catch (SubscriptionDomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * @param  Collection<int, SubscriptionPlan>  $plans
     * @return list<array<string, mixed>>
     */
    private function mapModules(Collection $plans): array
    {
        return array_values(collect(['broker', 'ownfleet', 'partload'])->map(fn (string $module): array => [
            'value' => $module,
            'label' => SubscriptionCatalogueController::moduleLabel($module),
            'plans' => array_values($plans->where('module', $module)->map(fn (SubscriptionPlan $plan): array => [
                'id' => $plan->id,
                'name' => $plan->name,
                'annual_price' => (string) $plan->annual_price,
                'capacity_units' => (int) $plan->capacity_units,
            ])->all()),
        ])->all());
    }

    /**
     * @param  Collection<int, SubscriptionAddon>  $featureAddons
     * @return list<array<string, mixed>>
     */
    private function mapAddons(Collection $featureAddons): array
    {
        return array_values($featureAddons->map(fn (SubscriptionAddon $addon): array => [
            'id' => $addon->id,
            'code' => $addon->code,
            'name' => $addon->name,
            'annual_price' => (string) $addon->annual_price,
            'parent_mode' => $addon->parentMode(),
            'required_parent_modules' => $addon->requiredModules(),
            'required_parent_addon_codes' => $addon->requiredAddonCodes(),
            'available_on_new_purchase' => (bool) ($addon->available_on_new_purchase ?? true),
            'available_on_renewal' => (bool) ($addon->available_on_renewal ?? true),
        ])->all());
    }
}
