<?php

namespace App\Http\Controllers\Admin;

use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Subscription\Capacity\CommercialCapacityResolver;
use App\Domains\Subscription\Catalogue\BillingPeriodService;
use App\Domains\Subscription\Catalogue\SubscriptionCalculatorService;
use App\Domains\Subscription\Catalogue\SubscriptionCatalogueAdminService;
use App\Domains\Subscription\Enums\SubscriptionTenure;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Http\Controllers\Controller;
use App\Models\State;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionBillingPeriod;
use App\Models\SubscriptionPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Internal Admin/CRM subscription calculator — pricing only, no company, contract or payment.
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
    ) {}

    public function index(Request $request): Response
    {
        $this->internalAuth->authorizeAnyOrAbort($request, SubscriptionCatalogueController::VIEW_PERMISSIONS);
        $catalogue = $this->catalogue->activeCatalogue();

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

        return Inertia::render('admin/subscription-calculator', [
            'modules' => collect(['broker', 'ownfleet', 'partload'])->map(fn (string $module): array => [
                'value' => $module,
                'label' => SubscriptionCatalogueController::moduleLabel($module),
                'plans' => $plans->where('module', $module)->map(fn (SubscriptionPlan $plan): array => [
                    'id' => $plan->id,
                    'name' => $plan->name,
                    'annual_price' => (string) $plan->annual_price,
                    'capacity_units' => (int) $plan->capacity_units,
                ])->values()->all(),
            ])->values()->all(),
            'addons' => $featureAddons->map(fn (SubscriptionAddon $addon): array => [
                'id' => $addon->id,
                'code' => $addon->code,
                'name' => $addon->name,
                'annual_price' => (string) $addon->annual_price,
            ])->values()->all(),
            'tenures' => $tenures,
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
}
