<?php

declare(strict_types=1);

namespace App\Domains\Subscription\Contract;

use App\Domains\Subscription\Capacity\CommercialCapacityResolver;
use App\Domains\Subscription\Catalogue\BillingPeriodService;
use App\Domains\Subscription\Catalogue\EffectiveCatalogueResolver;
use App\Domains\Subscription\Lifecycle\LifecyclePolicyService;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\CompanySubscription;
use App\Models\SubscriptionBillingPeriod;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionPlan;
use Carbon\CarbonImmutable;

/**
 * Builds and preserves immutable contracted entitlement, pricing, period, lifecycle,
 * and tax snapshots on CompanySubscription so subsequent commercial edits never alter
 * active customer contracts or historical invoices.
 */
final class ContractSnapshotService
{
    public function __construct(
        private readonly CommercialCapacityResolver $capacityResolver = new CommercialCapacityResolver,
        private readonly BillingPeriodService $periods = new BillingPeriodService,
        private readonly LifecyclePolicyService $lifecyclePolicies = new LifecyclePolicyService,
        private readonly SubscriptionClock $clock = new SubscriptionClock,
        private readonly EffectiveCatalogueResolver $catalogueResolver = new EffectiveCatalogueResolver,
    ) {}

    /**
     * @param  array<string, mixed>|null  $quote
     * @return array<string, mixed>
     */
    public function capture(
        CompanySubscription $subscription,
        ?array $quote = null,
        ?SubscriptionBillingPeriod $period = null,
        ?SubscriptionCatalogueVersion $catalogue = null,
        string $mode = 'initial',
    ): array {
        $subscription->loadMissing('items.addon');
        $existing = is_array($subscription->contract_snapshot) ? $subscription->contract_snapshot : [];

        $resolvedCatalogue = $catalogue ?? $this->catalogueResolver->resolveForCompanyContract(
            $subscription,
            CarbonImmutable::instance($this->clock->now()),
        );

        $periodSnapshot = $this->resolvePeriodSnapshot($subscription, $existing, $quote, $period, $mode);
        $includedCapacity = $this->resolveIncludedCapacity($subscription, $existing, $quote, $resolvedCatalogue, $mode);
        $lifecycleTerms = $this->resolveLifecycleTerms($existing, $mode);

        $modules = [];
        $addons = [];
        foreach ($subscription->items as $item) {
            if ($item->item_type === 'plan') {
                $modules[] = [
                    'plan_id' => $item->plan_id,
                    'module' => $item->module,
                    'code' => $item->code,
                    'name' => $item->name,
                    'annual_price_snapshot' => (string) $item->annual_price_snapshot,
                    'period_price_snapshot' => $item->period_price_snapshot !== null ? (string) $item->period_price_snapshot : null,
                    'capacity_units_snapshot' => $item->capacity_units_snapshot !== null ? (int) $item->capacity_units_snapshot : null,
                ];
            } elseif ($item->item_type === 'addon' || $item->addon_id !== null) {
                $addons[] = [
                    'addon_id' => $item->addon_id,
                    'code' => $item->code,
                    'name' => $item->name,
                    'quantity' => max(1, (int) ($item->quantity ?? 1)),
                    'annual_price_snapshot' => (string) $item->annual_price_snapshot,
                    'period_price_snapshot' => $item->period_price_snapshot !== null ? (string) $item->period_price_snapshot : null,
                    'storage_bytes_per_unit_snapshot' => $item->storage_bytes_per_unit_snapshot !== null
                        ? (int) $item->storage_bytes_per_unit_snapshot
                        : ($item->addon !== null ? (int) $item->addon->storage_bytes_per_unit : null),
                    'credit_units_per_unit_snapshot' => $item->credit_units_per_unit_snapshot !== null
                        ? (int) $item->credit_units_per_unit_snapshot
                        : ($item->addon !== null ? (int) $item->addon->credit_units_per_unit : null),
                    'parent_mode_snapshot' => $item->parent_mode_snapshot ?? $item->addon?->parentMode(),
                    'required_parent_modules_snapshot' => $item->required_parent_modules_snapshot ?? $item->addon?->requiredModules() ?? [],
                    'required_parent_addon_codes_snapshot' => $item->required_parent_addon_codes_snapshot ?? $item->addon?->requiredAddonCodes() ?? [],
                ];
            }
        }

        $existingDiscounts = is_array($existing['applied_discounts'] ?? null) ? $existing['applied_discounts'] : [];
        $quoteDiscounts = $quote !== null ? [
            'bundle_percent' => (string) ($quote['discount_details']['bundle_percent'] ?? '0'),
            'period_percent' => (string) ($quote['discount_details']['tenure_percent'] ?? '0'),
            'renewal_percent' => (string) ($quote['discount_details']['renewal_percent'] ?? '0'),
            'mid_term_percent' => (string) ($quote['discount_details']['mid_term_percent'] ?? '0'),
            'extra_percent' => (string) ($quote['discount_details']['extra_percent'] ?? '0'),
            'extra_fixed' => (string) ($quote['discount_details']['extra_fixed'] ?? '0.00'),
            'extra_months' => (int) ($quote['discount_details']['extra_months'] ?? 0),
            'discount_amount' => (string) ($quote['discount_amount'] ?? '0.00'),
            'promo_code' => $quote['promo']['code'] ?? null,
            'promo_discount_amount' => (string) ($quote['promo']['discount_amount'] ?? '0.00'),
            'applied_rules' => is_array($quote['applied_rules'] ?? null) ? $quote['applied_rules'] : [],
        ] : $existingDiscounts;

        $existingTaxes = is_array($existing['taxes'] ?? null) ? $existing['taxes'] : [];
        $quoteTaxes = $quote !== null ? [
            'tax_mode' => $quote['gst']['tax_mode'] ?? null,
            'taxable_amount' => (string) ($quote['taxable_amount'] ?? '0.00'),
            'cgst_rate' => (string) ($quote['gst']['cgst_rate'] ?? '0.00'),
            'sgst_rate' => (string) ($quote['gst']['sgst_rate'] ?? '0.00'),
            'igst_rate' => (string) ($quote['gst']['igst_rate'] ?? '0.00'),
            'total_tax_amount' => (string) ($quote['gst']['total_tax_amount'] ?? '0.00'),
            'grand_total' => (string) ($quote['total_payable'] ?? '0.00'),
        ] : $existingTaxes;

        $termHistory = is_array($existing['modification_history'] ?? null) ? $existing['modification_history'] : [];
        if ($quote !== null) {
            $termHistory[] = [
                'mode' => $mode,
                'recorded_at' => $this->clock->now()->toIso8601String(),
                'grand_total' => (string) ($quote['total_payable'] ?? '0.00'),
                'billing_period_code' => (string) ($periodSnapshot['code'] ?? $subscription->tenure),
            ];
        }

        return [
            'snapshot_version' => 1,
            'captured_at' => $this->clock->now()->toIso8601String(),
            'catalogue_version_id' => $subscription->catalogue_version_id,
            'catalogue_code' => $resolvedCatalogue?->code,
            'billing_period' => $periodSnapshot,
            'dates' => [
                'activated_at' => $subscription->activated_at?->toIso8601String(),
                'paid_through_date' => $subscription->paid_through_date?->toDateString(),
                'common_renewal_date' => $subscription->common_renewal_date?->toDateString(),
                'grace_ends_on' => $subscription->grace_ends_on?->toDateString(),
            ],
            'lifecycle_terms' => $lifecycleTerms,
            'included_capacity' => $includedCapacity,
            'modules' => $modules,
            'addons' => $addons,
            'applied_discounts' => $quoteDiscounts,
            'taxes' => $quoteTaxes,
            'modification_history' => array_slice($termHistory, -25),
        ];
    }

    /**
     * Synchronize pinned dates & grace terms onto an existing contract snapshot during activation or renewal.
     *
     * @return array<string, mixed>
     */
    public function syncDatesAndGrace(
        CompanySubscription $subscription,
        int $paidGraceDays,
        bool $refreshLifecycleTerms = false,
    ): array {
        $snapshot = is_array($subscription->contract_snapshot) && $subscription->contract_snapshot !== []
            ? $subscription->contract_snapshot
            : $this->capture($subscription, mode: $refreshLifecycleTerms ? 'renewal' : 'initial');

        $terms = is_array($snapshot['lifecycle_terms'] ?? null) ? $snapshot['lifecycle_terms'] : [];
        if ($refreshLifecycleTerms || ! isset($terms['paid_grace_days'])) {
            $current = $this->lifecyclePolicies->current();
            $terms = [
                'paid_grace_days' => max(0, $paidGraceDays),
                'owner_is_billable_seat' => (bool) ($refreshLifecycleTerms
                    ? $current->owner_is_billable_seat
                    : ($terms['owner_is_billable_seat'] ?? $current->owner_is_billable_seat)),
                'storage_alert_percent' => (int) ($terms['storage_alert_percent'] ?? $current->storage_alert_percent),
                'storage_block_percent' => (int) ($terms['storage_block_percent'] ?? $current->storage_block_percent),
                'quota_alert_percent' => (int) ($terms['quota_alert_percent'] ?? $current->quota_alert_percent),
                'quota_block_percent' => (int) ($terms['quota_block_percent'] ?? $current->quota_block_percent),
            ];
        }

        $snapshot['lifecycle_terms'] = $terms;
        $snapshot['dates'] = [
            'activated_at' => $subscription->activated_at?->toIso8601String(),
            'paid_through_date' => $subscription->paid_through_date?->toDateString(),
            'common_renewal_date' => $subscription->common_renewal_date?->toDateString(),
            'grace_ends_on' => $subscription->grace_ends_on?->toDateString(),
        ];

        return $snapshot;
    }

    /**
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>|null  $quote
     * @return array<string, mixed>
     */
    private function resolvePeriodSnapshot(
        CompanySubscription $subscription,
        array $existing,
        ?array $quote,
        ?SubscriptionBillingPeriod $period,
        string $mode,
    ): array {
        $existingPeriod = is_array($existing['billing_period'] ?? null) ? $existing['billing_period'] : [];
        $periodCodeFromArg = $period !== null ? $period->code : null;
        $code = (string) ($quote['tenure'] ?? $periodCodeFromArg ?? $subscription->tenure ?? 'yearly');

        // For an active contract undergoing a mid-term upgrade/addon addition, keep the originally
        // contracted billing period metadata immutable even if Admin edited/disabled the period row.
        if (in_array($mode, ['upgrade', 'addon_add'], true) && $existingPeriod !== [] && ($existingPeriod['code'] ?? '') === $code) {
            return $existingPeriod;
        }

        $resolvedPeriod = $period;
        if ($resolvedPeriod === null) {
            $resolvedPeriod = $this->periods->resolveOrFail($code, null, allowInactiveFallback: true);
        }

        return [
            'code' => $resolvedPeriod->code,
            'name' => $resolvedPeriod->name,
            'duration_value' => (int) $resolvedPeriod->duration_value,
            'duration_unit' => (string) $resolvedPeriod->duration_unit,
            'billing_months' => $this->periods->effectiveMonths($resolvedPeriod),
            'duration_days' => $resolvedPeriod->duration_days !== null ? (int) $resolvedPeriod->duration_days : null,
            'instalment_count' => max(1, (int) $resolvedPeriod->instalment_count),
            'discount_percent' => $resolvedPeriod->formattedDiscountPercent(),
        ];
    }

    /**
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>|null  $quote
     * @return array<string, mixed>
     */
    private function resolveIncludedCapacity(
        CompanySubscription $subscription,
        array $existing,
        ?array $quote,
        ?SubscriptionCatalogueVersion $catalogue,
        string $mode,
    ): array {
        $planIds = $subscription->items
            ->where('item_type', 'plan')
            ->pluck('plan_id')
            ->filter()
            ->values()
            ->all();
        $plans = $planIds === []
            ? collect()
            : SubscriptionPlan::query()->whereIn('id', $planIds)->get();

        $freshResolved = $this->capacityResolver->resolve(
            $catalogue,
            $plans,
            CarbonImmutable::instance($this->clock->now()),
        );

        $fromQuote = is_array($quote['included_capacity'] ?? null) ? $quote['included_capacity'] : [];
        $resolved = [
            'included_branches' => (int) ($fromQuote['included_branches'] ?? $freshResolved['included_branches']),
            'branches_unlimited' => (bool) ($fromQuote['branches_unlimited'] ?? $freshResolved['branches_unlimited']),
            'included_seats' => (int) ($fromQuote['included_seats'] ?? $freshResolved['included_seats']),
            'seats_unlimited' => (bool) ($fromQuote['seats_unlimited'] ?? $freshResolved['seats_unlimited']),
            'seats_per_included_branch' => (int) ($fromQuote['seats_per_included_branch'] ?? $freshResolved['seats_per_included_branch']),
            'included_storage_gb' => (int) ($fromQuote['included_storage_gb'] ?? $freshResolved['included_storage_gb']),
            'included_storage_bytes' => (int) ($fromQuote['included_storage_bytes'] ?? $freshResolved['included_storage_bytes']),
            'storage_unlimited' => (bool) ($fromQuote['storage_unlimited'] ?? $freshResolved['storage_unlimited']),
            'ownfleet_vehicles' => $fromQuote['ownfleet_vehicles'] ?? $freshResolved['ownfleet_vehicles'],
            'vehicles_unlimited' => (bool) ($fromQuote['vehicles_unlimited'] ?? $freshResolved['vehicles_unlimited']),
            'lr_credits_broker' => (int) ($fromQuote['lr_credits_broker'] ?? $freshResolved['lr_credits_broker']),
            'broker_credits_unlimited' => (bool) ($fromQuote['broker_credits_unlimited'] ?? $freshResolved['broker_credits_unlimited']),
            'lr_credits_partload' => (int) ($fromQuote['lr_credits_partload'] ?? $freshResolved['lr_credits_partload']),
            'partload_credits_unlimited' => (bool) ($fromQuote['partload_credits_unlimited'] ?? $freshResolved['partload_credits_unlimited']),
            'sms_credits' => $freshResolved['sms_credits'],
            'sms_credits_unlimited' => $freshResolved['sms_credits_unlimited'],
            'aggregation_strategies' => $freshResolved['aggregation_strategies'],
        ];

        $existingCap = is_array($existing['included_capacity'] ?? null) ? $existing['included_capacity'] : [];
        if (in_array($mode, ['upgrade', 'addon_add'], true) && $existingCap !== []) {
            // Never permit mid-term add-on or module upgrade to shrink already-contracted capacities
            // if an Admin subsequently reduced rules on the catalogue.
            $resolved['branches_unlimited'] = (bool) ($existingCap['branches_unlimited'] ?? false) || $resolved['branches_unlimited'];
            $resolved['seats_unlimited'] = (bool) ($existingCap['seats_unlimited'] ?? false) || $resolved['seats_unlimited'];
            $resolved['storage_unlimited'] = (bool) ($existingCap['storage_unlimited'] ?? false) || $resolved['storage_unlimited'];
            $resolved['vehicles_unlimited'] = (bool) ($existingCap['vehicles_unlimited'] ?? false) || $resolved['vehicles_unlimited'];
            $resolved['broker_credits_unlimited'] = (bool) ($existingCap['broker_credits_unlimited'] ?? false) || $resolved['broker_credits_unlimited'];
            $resolved['partload_credits_unlimited'] = (bool) ($existingCap['partload_credits_unlimited'] ?? false) || $resolved['partload_credits_unlimited'];
            $resolved['sms_credits_unlimited'] = (bool) ($existingCap['sms_credits_unlimited'] ?? false) || $resolved['sms_credits_unlimited'];

            foreach ([
                'included_branches',
                'included_seats',
                'seats_per_included_branch',
                'included_storage_gb',
                'included_storage_bytes',
                'lr_credits_broker',
                'lr_credits_partload',
                'sms_credits',
            ] as $intKey) {
                $resolved[$intKey] = max((int) ($existingCap[$intKey] ?? 0), $resolved[$intKey]);
            }

            $existingVehicles = $existingCap['ownfleet_vehicles'] ?? null;
            $newVehicles = $resolved['ownfleet_vehicles'] ?? null;
            if ($existingVehicles !== null || $newVehicles !== null) {
                $resolved['ownfleet_vehicles'] = max((int) ($existingVehicles ?? 0), (int) ($newVehicles ?? 0));
            }
        }

        // Also enforce plan capacity_units_snapshot floor for ownfleet vehicles.
        $planVehicleUnits = 0;
        foreach ($subscription->items as $item) {
            if ($item->item_type === 'plan' && $item->module === 'ownfleet' && (int) ($item->capacity_units_snapshot ?? 0) > 0) {
                $planVehicleUnits += (int) $item->capacity_units_snapshot;
            }
        }
        if ($planVehicleUnits > 0 && ! $resolved['vehicles_unlimited']) {
            $resolved['ownfleet_vehicles'] = max($planVehicleUnits, (int) ($resolved['ownfleet_vehicles'] ?? 0));
        }

        return $resolved;
    }

    /**
     * @param  array<string, mixed>  $existing
     * @return array<string, mixed>
     */
    private function resolveLifecycleTerms(array $existing, string $mode): array
    {
        $existingTerms = is_array($existing['lifecycle_terms'] ?? null) ? $existing['lifecycle_terms'] : [];
        if (in_array($mode, ['upgrade', 'addon_add'], true) && $existingTerms !== []) {
            return $existingTerms;
        }

        $current = $this->lifecyclePolicies->current();

        return [
            'paid_grace_days' => max(0, (int) $current->paid_grace_days),
            'owner_is_billable_seat' => (bool) $current->owner_is_billable_seat,
            'storage_alert_percent' => (int) $current->storage_alert_percent,
            'storage_block_percent' => (int) $current->storage_block_percent,
            'quota_alert_percent' => (int) $current->quota_alert_percent,
            'quota_block_percent' => (int) $current->quota_block_percent,
        ];
    }
}
