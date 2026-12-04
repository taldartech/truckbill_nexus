<?php

namespace App\Domains\Subscription\Catalogue;

use App\Domains\Subscription\Capacity\CommercialCapacityResolver;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Purchase\SubscriptionPurchaseService;
use App\Domains\Subscription\Support\DecimalMath;
use App\Models\Company;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionPlan;

/**
 * Internal Admin/CRM subscription simulator. Converts total requirements into catalogue
 * add-on quantities (after included allowances) and prices them with the Owner checkout engine.
 * Never persists anything.
 */
final class SubscriptionCalculatorService
{
    public function __construct(
        private readonly SubscriptionPurchaseService $purchase = new SubscriptionPurchaseService,
        private readonly SubscriptionCatalogueAdminService $catalogue = new SubscriptionCatalogueAdminService,
        private readonly AddonDependencyResolver $addonDependencies = new AddonDependencyResolver,
        private readonly CommercialCapacityResolver $capacityResolver = new CommercialCapacityResolver,
    ) {}

    /**
     * @param  array{
     *     plan_ids?: list<string>,
     *     addon_ids?: list<string>,
     *     tenure?: string|null,
     *     mode?: string|null,
     *     as_of_date?: string|null,
     *     simulated_company_id?: string|null,
     *     company_id?: string|null,
     *     catalogue_version_id?: string|null,
     *     total_branches?: int|null,
     *     total_users?: int|null,
     *     broker_lr_credits?: int|null,
     *     partload_lr_credits?: int|null,
     *     total_storage_gb?: int|null,
     *     state_id?: string|null,
     *     promo_code?: string|null
     * }  $requirements
     * @return array{quote: array<string, mixed>, derived: list<array{code: string, name: string, quantity: int}>, additional_charges: string, subscription_amount: string}
     */
    public function calculate(array $requirements): array
    {
        $catalogue = ! empty($requirements['catalogue_version_id'])
            ? SubscriptionCatalogueVersion::query()->find((string) $requirements['catalogue_version_id'])
            : $this->catalogue->activeCatalogue();

        $planIds = array_map('strval', $requirements['plan_ids'] ?? []);
        $plans = $catalogue === null ? collect() : SubscriptionPlan::query()
            ->where('catalogue_version_id', $catalogue->id)
            ->where('is_active', true)
            ->whereIn('id', $planIds)
            ->get();
        $addons = $catalogue === null ? collect() : SubscriptionAddon::query()
            ->where('catalogue_version_id', $catalogue->id)
            ->where('is_active', true)
            ->get()
            ->keyBy('code');

        $resolvedCapacity = $this->capacityResolver->resolve($catalogue, $plans);
        $includedBranches = $resolvedCapacity['branches_unlimited'] ? PHP_INT_MAX : $resolvedCapacity['included_branches'];
        $includedUsers = $resolvedCapacity['seats_unlimited'] ? PHP_INT_MAX : $resolvedCapacity['included_seats'];
        $includedStorageGb = $resolvedCapacity['storage_unlimited'] ? PHP_INT_MAX : $resolvedCapacity['included_storage_gb'];
        $includedBrokerCredits = $resolvedCapacity['broker_credits_unlimited'] ? PHP_INT_MAX : $resolvedCapacity['lr_credits_broker'];
        $includedPartloadCredits = $resolvedCapacity['partload_credits_unlimited'] ? PHP_INT_MAX : $resolvedCapacity['lr_credits_partload'];

        $quantities = array_filter([
            'extra_branch' => max(0, (int) ($requirements['total_branches'] ?? 0) - $includedBranches),
            'extra_user' => max(0, (int) ($requirements['total_users'] ?? 0) - $includedUsers),
            'lr_credits_broker' => $this->packsFor($addons->get('lr_credits_broker'), (int) ($requirements['broker_lr_credits'] ?? 0), $includedBrokerCredits, 'credit'),
            'lr_credits_partload' => $this->packsFor($addons->get('lr_credits_partload'), (int) ($requirements['partload_lr_credits'] ?? 0), $includedPartloadCredits, 'credit'),
            'extra_storage' => $this->packsFor($addons->get('extra_storage'), (int) ($requirements['total_storage_gb'] ?? 0), $includedStorageGb, 'storage'),
        ]);

        $selectedModules = array_values($plans->pluck('module')->unique()->map(static fn (mixed $m): string => (string) $m)->all());

        $addonIds = [];
        $addonQuantities = [];
        $derived = [];
        foreach ($quantities as $code => $quantity) {
            $addon = $addons->get($code);
            if ($addon === null || ! $this->addonDependencies->isEligible($addon, $selectedModules)) {
                continue;
            }
            $addonQuantities[(string) $addon->id] = $quantity;
            $derived[] = ['code' => $code, 'name' => $addon->name, 'quantity' => $quantity];
        }

        $selectedAddonModels = collect();
        foreach (array_map('strval', $requirements['addon_ids'] ?? []) as $addonId) {
            $addon = $addons->firstWhere('id', $addonId);
            if ($addon !== null && ! $addon->is_quantifiable) {
                $selectedAddonModels->push($addon);
                $addonIds[] = $addon->id;
            }
        }

        $selectedAddonCodes = array_values(array_unique(array_merge(
            array_column($derived, 'code'),
            $selectedAddonModels->pluck('code')->map(static fn (mixed $c): string => (string) $c)->all(),
        )));

        $requestedMode = (string) ($requirements['mode'] ?? 'initial');
        $context = $requestedMode === 'renewal' ? 'renewal' : ($requestedMode === 'upgrade' ? 'upgrade' : 'initial');

        foreach ($selectedAddonModels as $addon) {
            $eligibility = $this->addonDependencies->resolveEligibility(
                addon: $addon,
                moduleCodes: $selectedModules,
                addonCodes: $selectedAddonCodes,
                context: $context,
            );
            if (! $eligibility['eligible']) {
                throw new SubscriptionDomainException((string) $eligibility['reason']);
            }
        }

        $quoteInput = [
            'plan_ids' => array_values($plans->map(fn (SubscriptionPlan $plan): string => (string) $plan->id)->all()),
            'addon_ids' => $addonIds,
            'addon_quantities' => $addonQuantities,
            'tenure' => $requirements['tenure'] ?? null,
            'mode' => $context,
            'as_of_date' => $requirements['as_of_date'] ?? null,
            'catalogue_version_id' => $catalogue?->id,
            '_allow_non_live_catalogue' => ! empty($requirements['catalogue_version_id']),
            'promo_code' => $requirements['promo_code'] ?? null,
            'skip_quote_persist' => true,
        ];

        $companyId = $requirements['simulated_company_id'] ?? $requirements['company_id'] ?? null;
        $company = ! empty($companyId)
            ? Company::query()->find((string) $companyId)
            : null;

        if ($company !== null) {
            $quote = $this->purchase->quote($company, $quoteInput);
        } else {
            $quote = $this->purchase->quoteForProspect($quoteInput, $requirements['state_id'] ?? null);
        }

        $additionalCharges = '0.00';
        foreach ($quote['line_items'] as $item) {
            if (isset($quantities[(string) $item['code']]) && $item['item_type'] === 'addon') {
                $additionalCharges = DecimalMath::add($additionalCharges, (string) $item['amount'], 2);
            }
        }

        return [
            'quote' => $quote,
            'derived' => $derived,
            'additional_charges' => $additionalCharges,
            'subscription_amount' => DecimalMath::sub((string) $quote['subtotal_amount'], $additionalCharges, 2),
        ];
    }

    private function packsFor(?SubscriptionAddon $addon, int $required, int $included, string $unit): int
    {
        if ($addon === null || $included === PHP_INT_MAX) {
            return 0;
        }

        $perPack = $unit === 'credit'
            ? (int) $addon->credit_units_per_unit
            : intdiv((int) $addon->storage_bytes_per_unit, SubscriptionCatalogueAdminService::BYTES_PER_GB);
        $shortfall = $required - $included;

        return $perPack > 0 && $shortfall > 0 ? (int) ceil($shortfall / $perPack) : 0;
    }
}
