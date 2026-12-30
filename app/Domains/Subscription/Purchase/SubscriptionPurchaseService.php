<?php

namespace App\Domains\Subscription\Purchase;

use App\Domains\Accounting\AccountingActivationLifecycleService;
use App\Domains\Subscription\Billing\PlatformBillingProfileService;
use App\Domains\Subscription\Capacity\CommercialCapacityResolver;
use App\Domains\Subscription\Capacity\CompanyCapacityService;
use App\Domains\Subscription\Catalogue\AddonDependencyResolver;
use App\Domains\Subscription\Catalogue\BillingPeriodService;
use App\Domains\Subscription\Catalogue\EffectiveCatalogueResolver;
use App\Domains\Subscription\Catalogue\SubscriptionPromoCodeService;
use App\Domains\Subscription\Contract\CompanySubscriptionContractService;
use App\Domains\Subscription\Contract\ContractSnapshotService;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Enums\SubscriptionTenure;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Payments\PaymentIntentService;
use App\Domains\Subscription\Pricing\CommercialPricingPolicyService;
use App\Domains\Subscription\Pricing\SubscriptionPricingCalculator;
use App\Domains\Subscription\Support\DecimalMath;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\CompanySubscriptionItem;
use App\Models\PaymentIntent;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionBillingPeriod;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPromoCode;
use App\Models\SubscriptionQuote;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Authoritative single-flow subscription purchase, mid-term prorated upgrade, and renewal service.
 */
final class SubscriptionPurchaseService
{
    private readonly SubscriptionClock $clock;

    public function __construct(
        private readonly SubscriptionPricingCalculator $pricing = new SubscriptionPricingCalculator,
        private readonly CompanySubscriptionContractService $contracts = new CompanySubscriptionContractService,
        private readonly PlatformBillingProfileService $billingProfiles = new PlatformBillingProfileService,
        private readonly CompanyCapacityService $capacity = new CompanyCapacityService,
        ?SubscriptionClock $clock = null,
        private readonly AuditedTransaction $tx = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly SubscriptionPromoCodeService $promoCodes = new SubscriptionPromoCodeService,
        private readonly AddonDependencyResolver $addonDependencies = new AddonDependencyResolver,
        private readonly BillingPeriodService $periods = new BillingPeriodService,
        private readonly CommercialCapacityResolver $capacityResolver = new CommercialCapacityResolver,
        private readonly CommercialPricingPolicyService $pricingPolicy = new CommercialPricingPolicyService,
    ) {
        $this->clock = $clock ?? app(SubscriptionClock::class);
    }

    /**
     * Build authoritative live purchase/upgrade/renewal quote for a Company.
     *
     * @param  array{
     *     plan_ids?: list<string>,
     *     addon_ids?: list<string>,
     *     addon_quantities?: array<string, int>,
     *     tenure?: string|null,
     *     billing_period?: string|null,
     *     mode?: string|null,
     *     promo_code?: string|null,
     *     as_of_date?: string|null,
     *     historical_as_of?: bool,
     *     catalogue_version_id?: string|null,
     *     skip_quote_persist?: bool,
     *     quote_token?: string|null
     * }  $input
     * @return array<string, mixed>
     */
    public function quote(Company $company, array $input): array
    {
        $historical = (bool) ($input['historical_as_of'] ?? false);
        if (! $historical) {
            unset($input['as_of_date'], $input['historical_as_of']);
            $catalogue = $this->activeCatalogueOrFail();
            if (! empty($input['catalogue_version_id']) && (string) $input['catalogue_version_id'] !== (string) $catalogue->id) {
                throw new SubscriptionDomainException('Only the currently published subscription catalogue may be used for customer checkout.');
            }

            return $this->computeQuote($company, $input, $catalogue);
        }

        $asOf = ! empty($input['as_of_date'])
            ? CarbonImmutable::parse((string) $input['as_of_date'], 'Asia/Kolkata')->startOfDay()
            : $this->clock->now()->timezone('Asia/Kolkata')->startOfDay();
        $catalogue = (new EffectiveCatalogueResolver($this->clock))->resolveLiveOrFail(
            $asOf->timezone('Asia/Kolkata')->endOfDay(),
        );
        $input = $this->remapSelectionToCatalogue($input, $catalogue);

        return $this->computeQuote($company, $input, $catalogue);
    }

    /**
     * Internal Admin/CRM simulator entry point (pricing preview only; never issues persisted checkout quotes).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function simulateForAdmin(
        ?Company $company,
        array $input,
        ?SubscriptionCatalogueVersion $catalogue = null,
        ?string $customerStateId = null,
    ): array {
        $targetCompany = $company ?? new Company;
        if (! $targetCompany->exists && $customerStateId !== null && $customerStateId !== '') {
            $targetCompany->state_id = $customerStateId;
        }

        $targetCatalogue = $catalogue ?? $this->activeCatalogueOrFail();
        $mode = $targetCompany->exists
            ? (string) ($input['mode'] ?? 'initial')
            : (($input['mode'] ?? 'initial') === 'renewal' ? 'renewal' : 'initial');

        return $this->computeQuote($targetCompany, [
            ...$input,
            'mode' => $mode,
            'skip_quote_persist' => true,
        ], $targetCatalogue);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function computeQuote(Company $company, array $input, SubscriptionCatalogueVersion $catalogue): array
    {
        $activeSubscription = $this->activeSubscription($company);
        $requestedMode = (string) ($input['mode'] ?? '');
        $rawPromoCode = trim((string) ($input['promo_code'] ?? ''));

        $mode = match (true) {
            $activeSubscription !== null && $requestedMode === 'renewal' => 'renewal',
            $activeSubscription !== null => 'upgrade',
            ! $company->exists && $requestedMode === 'renewal' => 'renewal',
            default => 'initial',
        };

        $today = ! empty($input['as_of_date'])
            ? CarbonImmutable::parse((string) $input['as_of_date'])->startOfDay()
            : $this->clock->now()->timezone('Asia/Kolkata')->startOfDay();
        $skipPersist = (bool) ($input['skip_quote_persist'] ?? false);
        $requestedTenure = trim((string) ($input['tenure'] ?? ($input['billing_period'] ?? '')));
        $periodContext = $mode === 'upgrade' ? null : $mode;

        if ($requestedTenure !== '') {
            $period = $this->periods->resolveOrFail(
                $requestedTenure,
                $periodContext,
                allowInactiveFallback: $mode === 'upgrade',
            );
        } elseif ($activeSubscription !== null) {
            $preferredCode = (string) $activeSubscription->tenure;
            $activeList = $this->periods->listActive($periodContext);
            $period = $mode === 'upgrade' && $preferredCode !== ''
                ? $this->periods->resolveOrFail($preferredCode, null, allowInactiveFallback: true)
                : ($activeList->firstWhere('code', $preferredCode)
                    ?? $activeList->firstWhere('code', SubscriptionTenure::Yearly->value)
                    ?? $activeList->first()
                    ?? $this->periods->resolveOrFail($preferredCode, $periodContext, allowInactiveFallback: true));
        } else {
            $period = $this->periods->resolveOrFail(null, $periodContext);
        }

        $allPlans = SubscriptionPlan::query()
            ->where('catalogue_version_id', $catalogue->id)
            ->where('is_active', true)
            ->with('periodPrices')
            ->orderBy('module')
            ->orderBy('sort_order')
            ->get()
            ->keyBy('id');

        $allAddons = SubscriptionAddon::query()
            ->where('catalogue_version_id', $catalogue->id)
            ->where('is_active', true)
            ->with('periodPrices')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->keyBy('id');

        $selectedPlanIds = array_values(array_unique(array_map('strval', $input['plan_ids'] ?? [])));
        $selectedAddonIds = array_values(array_unique(array_map('strval', $input['addon_ids'] ?? [])));

        /** @var array<string, int> $addonQuantities */
        $addonQuantities = [];
        foreach (($input['addon_quantities'] ?? []) as $addonId => $qty) {
            $q = (int) $qty;
            if ($q > 0) {
                $addonQuantities[(string) $addonId] = $q;
                if (! in_array((string) $addonId, $selectedAddonIds, true)) {
                    $selectedAddonIds[] = (string) $addonId;
                }
            }
        }

        /** @var Collection<int, SubscriptionPlan> $selectedPlans */
        $selectedPlans = collect();
        foreach ($selectedPlanIds as $id) {
            $plan = $allPlans->get($id);
            if ($plan !== null) {
                $selectedPlans->push($plan);
            }
        }
        // Guarantee at most one plan per module (last selected wins cleanly).
        $selectedPlansByModule = $selectedPlans->keyBy('module');

        /** @var Collection<int, SubscriptionAddon> $selectedAddons */
        $selectedAddons = collect();
        foreach ($selectedAddonIds as $id) {
            $addon = $allAddons->get($id);
            if ($addon !== null) {
                if (DecimalMath::compare((string) $addon->annual_price, '0.00', 2) <= 0) {
                    throw new SubscriptionDomainException(
                        "Add-on {$addon->name} does not have a valid configured commercial price.",
                    );
                }
                $selectedAddons->push($addon);
            }
        }

        $activeModuleSet = [];
        $activePlanIds = [];
        $activeAddonCodes = [];
        if ($activeSubscription !== null) {
            $activeSubscription->loadMissing(['items.addon']);
            foreach ($activeSubscription->items as $item) {
                if ($item->module !== null && $item->module !== '') {
                    $activeModuleSet[$item->module] = true;
                }
                if ($item->plan_id !== null) {
                    $activePlanIds[] = $item->plan_id;
                }
                if ($item->item_type === 'addon' || $item->addon_id !== null) {
                    $code = $item->code !== '' ? $item->code : ($item->addon !== null ? $item->addon->code : '');
                    if ($code !== '') {
                        $activeAddonCodes[$code] = ($activeAddonCodes[$code] ?? 0) + max(1, (int) ($item->quantity ?? 1));
                    }
                }
            }
        }

        if ($mode === 'upgrade') {
            return $this->quoteMidTermUpgrade(
                $company,
                $activeSubscription,
                $today,
                $period,
                $selectedPlansByModule,
                $selectedAddons,
                $addonQuantities,
                $activeModuleSet,
                $activePlanIds,
                $activeAddonCodes,
                $rawPromoCode,
                $catalogue,
                $skipPersist,
            );
        }

        if ($mode === 'renewal') {
            return $this->quoteRenewal(
                $company,
                $activeSubscription,
                $today,
                $period,
                $selectedPlansByModule,
                $selectedAddons,
                $addonQuantities,
                $activeModuleSet,
                $activePlanIds,
                $activeAddonCodes,
                $rawPromoCode,
                $catalogue,
                $skipPersist,
            );
        }

        return $this->quoteInitial(
            $company,
            $today,
            $period,
            $selectedPlansByModule,
            $selectedAddons,
            $addonQuantities,
            $rawPromoCode,
            $catalogue,
            $skipPersist,
        );
    }

    /**
     * Price a prospective initial purchase without any Company, owner, contract or payment record.
     * Runs the exact initial-purchase path used by Owner checkout so identical inputs yield identical totals.
     *
     * @param  array{
     *     plan_ids?: list<string>,
     *     addon_ids?: list<string>,
     *     addon_quantities?: array<string, int>,
     *     tenure?: string|null,
     *     mode?: string|null,
     *     promo_code?: string|null,
     *     as_of_date?: string|null,
     *     catalogue_version_id?: string|null
     * }  $input
     * @return array<string, mixed>
     */
    public function quoteForProspect(array $input, ?string $customerStateId = null): array
    {
        $prospect = new Company;
        $prospect->state_id = $customerStateId;

        return $this->quote($prospect, [
            ...$input,
            'mode' => ($input['mode'] ?? 'initial') === 'renewal' ? 'renewal' : 'initial',
            'skip_quote_persist' => true,
        ]);
    }

    /**
     * Automate draft/contract creation and PaymentIntent creation for checkout.
     *
     * @param  array{
     *     plan_ids?: list<string>,
     *     addon_ids?: list<string>,
     *     addon_quantities?: array<string, int>,
     *     tenure?: string|null,
     *     mode?: string|null,
     *     promo_code?: string|null,
     *     quote_token?: string|null,
     *     as_of_date?: string|null,
     *     historical_as_of?: bool
     * }  $input
     * @return array{intent: PaymentIntent, subscription: CompanySubscription, quote: array<string, mixed>}
     */
    public function initiateCheckout(
        User $actor,
        Company $company,
        array $input,
        PaymentIntentService $paymentIntents,
    ): array {
        $quoteToken = isset($input['quote_token']) ? trim((string) $input['quote_token']) : '';
        $quote = $this->quote($company, [...$input, 'skip_quote_persist' => true]);
        if (! ($quote['payable'] ?? false) || DecimalMath::compare((string) $quote['total_payable'], '0', 2) <= 0) {
            throw new SubscriptionDomainException((string) ($quote['validation_message'] ?? 'Select modules or add-ons with a positive payable total to continue.'));
        }

        if (($quote['mode'] ?? '') === 'initial') {
            $this->assertNoOverlappingPaidPeriod(
                $company,
                (string) ($quote['service_period_start'] ?? ''),
                (string) ($quote['service_period_end'] ?? ''),
            );
        }

        if ($quoteToken !== '') {
            $storedQuote = SubscriptionQuote::query()->where('quote_token', $quoteToken)->first();
            if ($storedQuote === null) {
                throw new SubscriptionDomainException('Pricing quote could not be verified. Please refresh your order summary.');
            }
            if ($storedQuote->company_id !== $company->id) {
                throw new SubscriptionDomainException('Quote token does not match the selected company.');
            }
            if ($storedQuote->consumed_at !== null) {
                throw new SubscriptionDomainException('This quote has already been submitted for payment.');
            }
            if ($storedQuote->expires_at !== null && $storedQuote->expires_at->lessThan($this->clock->now())) {
                throw new SubscriptionDomainException('Your quote expired. Please review the refreshed pricing before proceeding.');
            }
            if (
                $storedQuote->mode !== $quote['mode']
                || $storedQuote->billing_period_code !== $quote['tenure']
                || $storedQuote->catalogue_version_id !== ($quote['catalogue_version_id'] ?? null)
                || $storedQuote->fingerprint_hash !== ($quote['fingerprint_hash'] ?? null)
                || DecimalMath::compare((string) $storedQuote->grand_total, (string) $quote['total_payable'], 2) !== 0
            ) {
                throw new SubscriptionDomainException('Pricing or commercial rules changed while you were reviewing your order. Please confirm the updated summary.');
            }
        }

        $catalogueId = (string) ($quote['catalogue_version_id'] ?? '');
        $catalogue = $catalogueId !== ''
            ? SubscriptionCatalogueVersion::query()->whereKey($catalogueId)->firstOrFail()
            : $this->activeCatalogueOrFail();
        $mode = (string) $quote['mode'];
        $tenureCode = (string) $quote['tenure'];
        $period = $this->periods->resolveOrFail(
            $tenureCode,
            $mode === 'upgrade' ? null : $mode,
            allowInactiveFallback: $mode === 'upgrade',
        );
        $renewalDate = CarbonImmutable::parse((string) $quote['common_renewal_date']);

        $subscription = $this->tx->run(function () use ($actor, $company, $catalogue, $quote, $mode, $period, $tenureCode, $renewalDate, $quoteToken): CompanySubscription {
            if ($quoteToken !== '') {
                $lockedQuote = SubscriptionQuote::query()->where('quote_token', $quoteToken)->lockForUpdate()->firstOrFail();
                if ($lockedQuote->consumed_at !== null) {
                    throw new SubscriptionDomainException('This quote has already been submitted for payment.');
                }
                $lockedQuote->forceFill(['consumed_at' => $this->clock->now()])->save();
            }

            if ($mode === 'initial') {
                $planIds = array_values(array_map('strval', $quote['payable_plan_ids'] ?? []));
                $addonIds = array_values(array_map('strval', $quote['payable_addon_ids'] ?? []));
                $addonQuantities = $quote['payable_addon_quantities'] ?? [];

                $subscription = $this->contracts->createDraftContract(
                    actor: $actor,
                    company: $company,
                    catalogue: $catalogue,
                    planIds: $planIds,
                    addonIds: $addonIds,
                    tenure: $period,
                    renewalEligible: false,
                    commonRenewalDate: $renewalDate,
                );

                // Persist addon quantities and capacity metadata cleanly on internal draft.
                $lineItemsByKey = $this->indexQuoteLineItems($quote['line_items'] ?? []);

                $subscription->loadMissing('items.addon');
                foreach ($subscription->items as $item) {
                    $qty = ($item->addon_id !== null && isset($addonQuantities[$item->addon_id]))
                        ? max(1, (int) $addonQuantities[$item->addon_id])
                        : max(1, (int) ($item->quantity ?? 1));
                    $line = $lineItemsByKey[(string) ($item->plan_id ?? $item->addon_id ?? $item->code)] ?? null;
                    $periodPrice = is_array($line) && isset($line['amount'])
                        ? DecimalMath::of((string) $line['amount'], 2)
                        : $item->period_price_snapshot;
                    $item->forceFill([
                        'quantity' => $qty,
                        'period_price_snapshot' => $periodPrice,
                    ])->save();
                }

                $breakdown = is_array($subscription->pricing_breakdown) ? $subscription->pricing_breakdown : [];
                $breakdown['purchased_branches'] = (int) ($quote['included_capacity']['purchased_branches'] ?? 0);
                $breakdown['purchased_seats'] = (int) ($quote['included_capacity']['purchased_seats'] ?? 0);
                $breakdown['taxable_amount'] = $quote['taxable_amount'];
                $breakdown['total_tax_amount'] = $quote['gst']['total_tax_amount'] ?? '0.00';
                $breakdown['grand_total'] = $quote['total_payable'];
                $breakdown['billing_period_code'] = $tenureCode;

                $contractSnapshot = (new ContractSnapshotService(
                    capacityResolver: $this->capacityResolver,
                    periods: $this->periods,
                    clock: $this->clock,
                ))->capture($subscription, $quote, $period, $catalogue, 'initial');

                $subscription->forceFill([
                    'status' => 'pending_payment',
                    'tenure' => $tenureCode,
                    'discounted_annual_total' => (string) $quote['total_payable'],
                    'pricing_breakdown' => $breakdown,
                    'contract_snapshot' => $contractSnapshot,
                ])->save();

                return $subscription->fresh('items') ?? $subscription;
            }

            $active = $this->activeSubscription($company);
            if ($active === null) {
                throw new SubscriptionDomainException('No active subscription found for upgrade or renewal.');
            }

            return $active;
        });

        $purpose = match ($mode) {
            'renewal' => 'renewal',
            'upgrade' => count($quote['payable_plan_ids'] ?? []) > 0 ? 'upgrade' : 'addon_add',
            default => 'subscription_activation',
        };

        $fingerprint = hash('sha256', json_encode([
            'company_id' => $company->id,
            'subscription_id' => $subscription->id,
            'purpose' => $purpose,
            'plans' => $quote['payable_plan_ids'] ?? [],
            'addons' => $quote['payable_addon_quantities'] ?? [],
            'tenure' => $quote['tenure'],
            'promo' => $quote['promo']['code'] ?? null,
            'total' => $quote['total_payable'],
            'date' => $this->clock->now()->toDateString(),
        ], JSON_THROW_ON_ERROR));

        $intent = $paymentIntents->create(
            company: $company,
            purpose: $purpose,
            amount: (string) $quote['total_payable'],
            idempotencyKey: 'sub_purchase:'.substr($fingerprint, 0, 32),
            subscription: $subscription,
            meta: [
                'quote' => $quote,
                'payable_plan_ids' => $quote['payable_plan_ids'] ?? [],
                'payable_addon_ids' => $quote['payable_addon_ids'] ?? [],
                'payable_addon_quantities' => $quote['payable_addon_quantities'] ?? [],
                'purchase_type' => $quote['purchase_type'] ?? $purpose,
                'promo_code_id' => $quote['promo']['id'] ?? null,
                'promo_code' => $quote['promo']['code'] ?? null,
                'promo_extra_months' => $quote['promo']['extra_months'] ?? 0,
            ],
        );

        return [
            'intent' => $intent,
            'subscription' => $subscription,
            'quote' => $quote,
        ];
    }

    /**
     * Apply verified mid-term module/add-on upgrade or renewal expansion onto an active CompanySubscription.
     * Must be called inside the verified payment transaction.
     */
    public function applyVerifiedPaymentModifications(PaymentIntent $intent, CompanySubscription $subscription): void
    {
        $meta = is_array($intent->meta) ? $intent->meta : [];
        $quote = is_array($meta['quote'] ?? null) ? $meta['quote'] : null;
        $planIds = array_values(array_map('strval', $meta['payable_plan_ids'] ?? []));
        $addonIds = array_values(array_map('strval', $meta['payable_addon_ids'] ?? []));
        /** @var array<string, int> $addonQuantities */
        $addonQuantities = is_array($meta['payable_addon_quantities'] ?? null) ? $meta['payable_addon_quantities'] : [];

        /** @var CompanySubscription $locked */
        $locked = CompanySubscription::query()->whereKey($subscription->id)->lockForUpdate()->with(['items.addon'])->firstOrFail();
        $company = Company::query()->whereKey($locked->company_id)->firstOrFail();

        $tenureCode = (string) ($quote['tenure'] ?? $locked->tenure ?? 'yearly');
        $period = $this->periods->resolveOrFail($tenureCode, null, allowInactiveFallback: true);
        $lineItemsByKey = $this->indexQuoteLineItems(is_array($quote) ? ($quote['line_items'] ?? []) : []);

        if ($intent->purpose === 'renewal' && is_array($quote) && $planIds !== []) {
            // Quote-driven renewal defines the authoritative renewed set of modules and feature/capacity add-ons
            // for the new term; remove un-renewed plans/addons so expired or dropped modules never remain free.
            foreach ($locked->items as $existingItem) {
                if ($existingItem->item_type === 'plan' && ! in_array((string) $existingItem->plan_id, $planIds, true)) {
                    $existingItem->delete();
                } elseif (
                    ($existingItem->item_type === 'addon' || $existingItem->addon_id !== null)
                    && ! in_array((string) $existingItem->addon_id, $addonIds, true)
                ) {
                    $existingItem->delete();
                }
            }
            $locked->load('items.addon');
        }

        if ($planIds !== [] || $addonIds !== []) {
            $plans = SubscriptionPlan::query()->whereIn('id', $planIds)->get()->keyBy('id');
            $addons = SubscriptionAddon::query()->whereIn('id', $addonIds)->get()->keyBy('id');

            foreach ($plans as $plan) {
                $line = $lineItemsByKey[(string) $plan->id] ?? null;
                $periodPrice = is_array($line) && isset($line['amount'])
                    ? DecimalMath::of((string) $line['amount'], 2)
                    : $this->periods->resolvePlanPeriodPrice($plan, $period)['amount'];

                $existingSameModule = $locked->items->firstWhere('module', $plan->module);
                if ($existingSameModule !== null) {
                    if ($existingSameModule->plan_id === $plan->id && $intent->purpose !== 'renewal') {
                        continue;
                    }
                    // Plan tier upgrade or explicit renewal for the same module: replace snapshot on the item cleanly.
                    $existingSameModule->forceFill([
                        'plan_id' => $plan->id,
                        'code' => $plan->code,
                        'name' => $plan->name,
                        'annual_price_snapshot' => $plan->annual_price,
                        'period_price_snapshot' => $periodPrice,
                        'capacity_units_snapshot' => $plan->capacity_units,
                    ])->save();

                    continue;
                }

                CompanySubscriptionItem::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'company_subscription_id' => $locked->id,
                    'item_type' => 'plan',
                    'plan_id' => $plan->id,
                    'addon_id' => null,
                    'module' => $plan->module,
                    'code' => $plan->code,
                    'name' => $plan->name,
                    'annual_price_snapshot' => $plan->annual_price,
                    'period_price_snapshot' => $periodPrice,
                    'capacity_units_snapshot' => $plan->capacity_units,
                    'quantity' => 1,
                ]);
            }

            foreach ($addons as $addon) {
                $qty = max(1, (int) ($addonQuantities[$addon->id] ?? 1));
                $line = $lineItemsByKey[(string) $addon->id] ?? null;
                $periodPrice = is_array($line) && isset($line['amount'])
                    ? DecimalMath::of((string) $line['amount'], 2)
                    : $this->periods->resolveAddonPeriodPrice($addon, $period, $qty)['amount'];

                if ($addon->credit_units_per_unit > 0 && in_array($addon->code, ['lr_credits_broker', 'lr_credits_partload'], true)) {
                    $ledgerType = $addon->code === 'lr_credits_broker' ? 'broker' : 'partload';
                    $units = (string) ($qty * (int) $addon->credit_units_per_unit);
                    $ledger = $this->contracts->ensureCreditLedger($company, $ledgerType);
                    $this->contracts->appendCreditEntry(
                        $ledger,
                        $units,
                        'grant',
                        'Purchased '.$addon->name,
                        'pay:'.$intent->id.':'.$addon->code,
                    );

                    continue;
                }

                $existingAddon = $locked->items->first(fn (CompanySubscriptionItem $item): bool => ($item->addon_id === $addon->id || $item->code === $addon->code));
                if ($existingAddon !== null) {
                    $addonUpdates = [
                        'addon_id' => $addon->id,
                        'period_price_snapshot' => $periodPrice,
                        'storage_bytes_per_unit_snapshot' => (int) $addon->storage_bytes_per_unit > 0 ? (int) $addon->storage_bytes_per_unit : $existingAddon->storage_bytes_per_unit_snapshot,
                        'credit_units_per_unit_snapshot' => (int) $addon->credit_units_per_unit > 0 ? (int) $addon->credit_units_per_unit : $existingAddon->credit_units_per_unit_snapshot,
                        'required_parent_modules_snapshot' => $addon->requiredModules(),
                        'required_parent_addon_codes_snapshot' => $addon->requiredAddonCodes(),
                        'parent_mode_snapshot' => $addon->parentMode(),
                    ];
                    if ($addon->is_quantifiable) {
                        $addonUpdates['quantity'] = in_array($intent->purpose, ['subscription_activation', 'renewal'], true)
                            ? $qty
                            : (int) $existingAddon->quantity + $qty;
                    }
                    $existingAddon->forceFill($addonUpdates)->save();

                    continue;
                }

                CompanySubscriptionItem::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'company_subscription_id' => $locked->id,
                    'item_type' => 'addon',
                    'plan_id' => null,
                    'addon_id' => $addon->id,
                    'module' => null,
                    'code' => $addon->code,
                    'name' => $addon->name,
                    'annual_price_snapshot' => $addon->annual_price,
                    'period_price_snapshot' => $periodPrice,
                    'capacity_units_snapshot' => null,
                    'storage_bytes_per_unit_snapshot' => (int) $addon->storage_bytes_per_unit > 0 ? (int) $addon->storage_bytes_per_unit : null,
                    'credit_units_per_unit_snapshot' => (int) $addon->credit_units_per_unit > 0 ? (int) $addon->credit_units_per_unit : null,
                    'required_parent_modules_snapshot' => $addon->requiredModules(),
                    'required_parent_addon_codes_snapshot' => $addon->requiredAddonCodes(),
                    'parent_mode_snapshot' => $addon->parentMode(),
                    'quantity' => $qty,
                ]);
            }
        }

        $locked->load('items.addon');
        $coreModules = $locked->items
            ->where('item_type', 'plan')
            ->pluck('module')
            ->filter()
            ->unique()
            ->count();

        $extraBranches = 0;
        $extraSeats = 0;
        foreach ($locked->items as $item) {
            $code = $item->code !== '' ? $item->code : ($item->addon !== null ? $item->addon->code : '');
            $qty = max(1, (int) ($item->quantity ?? 1));
            if ($code === 'extra_branch') {
                $extraBranches += $qty;
            } elseif ($code === 'extra_user') {
                $extraSeats += $qty;
            }
        }

        $breakdown = is_array($locked->pricing_breakdown) ? $locked->pricing_breakdown : [];
        $breakdown['purchased_branches'] = $extraBranches;
        $breakdown['purchased_seats'] = $extraSeats;

        $catalogueIdForSnapshot = $intent->purpose === 'renewal' && ! empty($quote['catalogue_version_id'])
            ? (string) $quote['catalogue_version_id']
            : (string) $locked->catalogue_version_id;
        $catalogueForSnapshot = SubscriptionCatalogueVersion::query()->find($catalogueIdForSnapshot);

        if ($intent->purpose === 'renewal' && $catalogueForSnapshot !== null) {
            $locked->catalogue_version_id = $catalogueForSnapshot->id;
        }

        $snapshotMode = match ($intent->purpose) {
            'renewal' => 'renewal',
            'upgrade' => 'upgrade',
            'addon_add' => 'addon_add',
            default => 'initial',
        };

        $contractSnapshot = (new ContractSnapshotService(
            capacityResolver: $this->capacityResolver,
            periods: $this->periods,
            clock: $this->clock,
        ))->capture($locked, $quote, $period, $catalogueForSnapshot, $snapshotMode);

        $locked->forceFill([
            'core_module_count' => $coreModules,
            'pricing_breakdown' => $breakdown,
            'contract_snapshot' => $contractSnapshot,
        ])->save();

        if (in_array($intent->purpose, ['upgrade', 'addon_add'], true)) {
            $this->contracts->writeImmutableSnapshot($locked, null, 'verified_'.$intent->purpose);
        }

        $this->audit->write(
            action: AuditAction::Updated,
            subjectType: 'company_subscription',
            subjectId: $locked->id,
            remark: 'Apply verified '.$intent->purpose.' payment items',
            before: null,
            after: $locked->fresh('items')?->toArray(),
        );

        CompanyCapabilityResolver::invalidate($company);

        if (app(CompanyCapabilityResolver::class)->allowsRead($company, CompanyCapabilities::ACCOUNTING)) {
            app(AccountingActivationLifecycleService::class)->ensureCutoverState($company);
        }
    }

    /**
     * @param  Collection<string, SubscriptionPlan>  $selectedPlansByModule
     * @param  Collection<int, SubscriptionAddon>  $selectedAddons
     * @param  array<string, int>  $addonQuantities
     * @return array<string, mixed>
     */
    private function quoteInitial(
        Company $company,
        CarbonImmutable $today,
        SubscriptionBillingPeriod $period,
        Collection $selectedPlansByModule,
        Collection $selectedAddons,
        array $addonQuantities,
        string $rawPromoCode = '',
        ?SubscriptionCatalogueVersion $catalogue = null,
        bool $skipPersist = false,
    ): array {
        $selectedModules = array_values(array_map('strval', $selectedPlansByModule->keys()->values()->all()));
        $serviceStart = $today->toDateString();
        $renewalDate = $this->periods->addPeriodEnd($today, $period);
        $serviceEnd = $renewalDate->toDateString();

        $totalPlanUnits = (int) $selectedPlansByModule->sum('capacity_units');
        $policyEval = $this->pricingPolicy->evaluate(
            catalogue: $catalogue,
            mode: 'initial',
            moduleCount: $selectedPlansByModule->count(),
            existingModuleCount: 0,
            period: $period,
            selectedModuleCodes: $selectedModules,
            totalCapacityUnits: $totalPlanUnits,
            asOf: $today,
        );

        if ($rawPromoCode !== '' && ! $policyEval['promo_codes_enabled']) {
            throw new SubscriptionDomainException('Promotional coupon codes are currently disabled by platform pricing policy.');
        }

        if ($selectedPlansByModule->isEmpty()) {
            if ($rawPromoCode !== '') {
                $this->promoCodes->validateForQuote($rawPromoCode, [], $today);
            }

            return $this->emptyQuote($company, 'initial', $period, $serviceStart, $serviceEnd, 'Select at least one core module (Broker, OwnFleet, or Partload).', $catalogue, $policyEval);
        }

        $promo = $rawPromoCode !== ''
            ? $this->promoCodes->validateForQuote($rawPromoCode, $selectedModules, $today)
            : null;
        [$couponPercent, $couponFixed, $couponExtraMonths] = $this->promoCalculationArgs($promo);
        $totalExtraMonths = $couponExtraMonths + $policyEval['extra_months'];
        $renewalDate = $this->periods->addPeriodEnd($today, $period, $totalExtraMonths);
        $serviceEnd = $renewalDate->toDateString();

        [
            'calc' => $coreCalc,
            'raw_period' => $rawPeriodBeforeBundle,
            'plan_amounts' => $planAmounts,
        ] = $this->calculateCorePeriod(
            $selectedPlansByModule,
            $period,
            renewalEligible: false,
            couponPercent: $couponPercent,
            couponFixed: $couponFixed,
            couponExtraMonths: $couponExtraMonths,
            policyEval: $policyEval,
        );

        $lineItems = [];
        $subtotal = $rawPeriodBeforeBundle;
        $extraBranches = 0;
        $extraSeats = 0;
        $extraStorageBytes = 0;
        $lrCreditsBroker = 0;
        $lrCreditsPartload = 0;

        foreach ($selectedPlansByModule as $plan) {
            $planPeriod = $planAmounts[$plan->id];
            $lineItems[] = [
                'item_type' => 'plan',
                'id' => $plan->id,
                'module' => $plan->module,
                'code' => $plan->code,
                'name' => $plan->name,
                'description' => $plan->name.' ('.$this->periodLabel($period).')',
                'quantity' => 1,
                'unit_annual_price' => (string) $plan->annual_price,
                'amount' => $planPeriod['amount'],
                'has_period_override' => $planPeriod['is_override'],
                'already_subscribed' => false,
                'currency' => 'INR',
            ];
            if ($plan->module === 'broker' && $plan->capacity_units > 0) {
                $lrCreditsBroker += $plan->capacity_units;
            }
            if ($plan->module === 'partload' && $plan->capacity_units > 0) {
                $lrCreditsPartload += $plan->capacity_units;
            }
        }

        $addonResult = $this->priceSelectedAddons(
            addons: $selectedAddons,
            addonQuantities: $addonQuantities,
            selectedModules: $selectedModules,
            period: $period,
            prorateActivation: null,
            prorateRenewal: null,
            alreadySubscribedAddonCodes: [],
            isRenewal: false,
            context: 'initial',
        );

        foreach ($addonResult['line_items'] as $item) {
            $lineItems[] = $item;
        }

        $subtotal = DecimalMath::add($subtotal, $addonResult['subtotal'], 2);
        $taxableAmount = DecimalMath::add($coreCalc['final_period_amount'], $addonResult['taxable'], 2);
        $totalDiscount = DecimalMath::sub($subtotal, $taxableAmount, 2);
        if (DecimalMath::compare($totalDiscount, '0', 2) < 0) {
            $totalDiscount = '0.00';
        }

        $extraBranches += $addonResult['extra_branches'];
        $extraSeats += $addonResult['extra_seats'];
        $extraStorageBytes += $addonResult['extra_storage_bytes'];
        $lrCreditsBroker += $addonResult['lr_credits_broker'];
        $lrCreditsPartload += $addonResult['lr_credits_partload'];

        $tax = $this->billingProfiles->computeTaxForCompany($company, $taxableAmount);
        $ineligibleAddons = $addonResult['ineligible_addons'];
        $payable = $ineligibleAddons === [];
        $validationMessage = $ineligibleAddons[0]['reason'] ?? null;

        return $this->finalizeQuotePayload(
            company: $company,
            mode: 'initial',
            purchaseType: 'initial',
            period: $period,
            serviceStart: $serviceStart,
            serviceEnd: $serviceEnd,
            renewalDate: $serviceEnd,
            selectedPlans: $selectedPlansByModule->values(),
            selectedAddons: $addonResult['payable_addons'],
            addonQuantities: $addonResult['payable_quantities'],
            alreadyModules: [],
            alreadyAddons: [],
            lineItems: $lineItems,
            subtotalAmount: $subtotal,
            discountAmount: $totalDiscount,
            taxableAmount: $taxableAmount,
            tax: $tax,
            discountDetails: [
                'bundle_percent' => $coreCalc['bundle_percent'],
                'tenure_percent' => $coreCalc['tenure_percent'],
                'renewal_percent' => $coreCalc['renewal_percent'],
                'mid_term_discount_percent' => '0',
                'coupon_percent' => $couponPercent ?? '0',
                'coupon_monetary_applied' => $coreCalc['coupon_monetary_applied'],
                'coupon_extra_months' => $coreCalc['coupon_extra_months'],
                'extra_rule_monetary_applied' => $coreCalc['extra_rule_monetary_applied'],
                'prorated' => false,
                'proration_days' => null,
            ],
            promoSummary: $this->formatPromoSummary($promo, $coreCalc['coupon_monetary_applied'], $coreCalc['coupon_extra_months']),
            includedCapacity: $this->buildIncludedCapacity(
                $company,
                $selectedPlansByModule->values(),
                $extraBranches,
                $extraSeats,
                $extraStorageBytes,
                $lrCreditsBroker,
                $lrCreditsPartload,
                includeExistingCapacity: false,
                catalogue: $catalogue,
            ),
            payable: $payable,
            validationMessage: $validationMessage,
            ineligibleAddons: $ineligibleAddons,
            catalogue: $catalogue,
            policyEval: $policyEval,
            pricingDate: $today,
            skipPersist: $skipPersist,
        );
    }

    /**
     * @param  Collection<string, SubscriptionPlan>  $selectedPlansByModule
     * @param  Collection<int, SubscriptionAddon>  $selectedAddons
     * @param  array<string, int>  $addonQuantities
     * @param  array<string, bool>  $activeModuleSet
     * @param  list<string>  $activePlanIds
     * @param  array<string, int>  $activeAddonCodes
     * @return array<string, mixed>
     */
    private function quoteMidTermUpgrade(
        Company $company,
        CompanySubscription $activeSubscription,
        CarbonImmutable $today,
        SubscriptionBillingPeriod $period,
        Collection $selectedPlansByModule,
        Collection $selectedAddons,
        array $addonQuantities,
        array $activeModuleSet,
        array $activePlanIds,
        array $activeAddonCodes,
        string $rawPromoCode = '',
        ?SubscriptionCatalogueVersion $catalogue = null,
        bool $skipPersist = false,
    ): array {
        $renewalDate = $activeSubscription->common_renewal_date !== null
            ? CarbonImmutable::parse($activeSubscription->common_renewal_date->toDateString())->startOfDay()
            : $today->addYear();

        $effectiveModules = array_values(array_unique(array_map('strval', [
            ...array_keys($activeModuleSet),
            ...$selectedPlansByModule->keys()->all(),
        ])));

        $existingCoreCount = count($activeModuleSet);
        $policyEval = $this->pricingPolicy->evaluate(
            catalogue: $catalogue,
            mode: 'upgrade',
            moduleCount: $selectedPlansByModule->count(),
            existingModuleCount: $existingCoreCount,
            period: $period,
            selectedModuleCodes: $effectiveModules,
            totalCapacityUnits: (int) $selectedPlansByModule->sum('capacity_units'),
            asOf: $today,
        );

        if ($rawPromoCode !== '' && ! $policyEval['promo_codes_enabled']) {
            throw new SubscriptionDomainException('Promotional coupon codes are currently disabled by platform pricing policy.');
        }

        if ($renewalDate->lessThanOrEqualTo($today)) {
            return $this->emptyQuote(
                $company,
                'upgrade',
                $period,
                $today->toDateString(),
                $renewalDate->toDateString(),
                'Your subscription term has reached its renewal date. Use Renew Subscription to extend and upgrade.',
                $catalogue,
                $policyEval,
            );
        }

        $serviceStart = $today->toDateString();
        $serviceEnd = $renewalDate->toDateString();
        $prorationEnabled = (bool) $policyEval['proration_enabled'];
        $remainingDays = $prorationEnabled ? ((int) $today->diffInDays($renewalDate) + 1) : null;
        $midTermDiscount = $policyEval['mid_term_percent'];

        $lineItems = [];
        $payablePlans = collect();
        $subtotal = '0.00';
        $taxableAmount = '0.00';

        foreach ($selectedPlansByModule as $plan) {
            if (in_array($plan->id, $activePlanIds, true)) {
                continue; // Already subscribed — never charge again!
            }

            if (isset($activeModuleSet[$plan->module])) {
                $existingItem = $activeSubscription->items->firstWhere('module', $plan->module);
                $existingPrice = $existingItem !== null ? (string) $existingItem->annual_price_snapshot : '0.00';
                $annualDelta = DecimalMath::sub((string) $plan->annual_price, $existingPrice, 2);
                if (DecimalMath::compare($annualDelta, '0', 2) <= 0) {
                    continue;
                }
                $proratedRaw = $prorationEnabled
                    ? $this->pricing->prorateAnnual($annualDelta, $today, $renewalDate)
                    : DecimalMath::of($annualDelta, 2);
                $discountedAnnual = DecimalMath::applyPercentDiscount($annualDelta, $midTermDiscount, 2);
                $proratedNet = $prorationEnabled
                    ? $this->pricing->prorateAnnual($discountedAnnual, $today, $renewalDate)
                    : $discountedAnnual;
                $desc = $prorationEnabled
                    ? $plan->name.' (Upgrade delta prorated · '.$remainingDays.' days)'
                    : $plan->name.' (Upgrade delta · full term)';
            } else {
                $proratedRaw = $prorationEnabled
                    ? $this->pricing->prorateAnnual((string) $plan->annual_price, $today, $renewalDate)
                    : DecimalMath::of((string) $plan->annual_price, 2);
                $discountedAnnual = DecimalMath::applyPercentDiscount((string) $plan->annual_price, $midTermDiscount, 2);
                $proratedNet = $prorationEnabled
                    ? $this->pricing->prorateAnnual($discountedAnnual, $today, $renewalDate)
                    : $discountedAnnual;
                $desc = $prorationEnabled
                    ? $plan->name.' (Prorated · '.$remainingDays.' days to '.$serviceEnd.')'
                    : $plan->name.' (Mid-term add · full term to '.$serviceEnd.')';
            }

            $payablePlans->push($plan);
            $subtotal = DecimalMath::add($subtotal, $proratedRaw, 2);
            $taxableAmount = DecimalMath::add($taxableAmount, $proratedNet, 2);
            $lineItems[] = [
                'item_type' => 'plan',
                'id' => $plan->id,
                'module' => $plan->module,
                'code' => $plan->code,
                'name' => $plan->name,
                'description' => $desc,
                'quantity' => 1,
                'unit_annual_price' => (string) $plan->annual_price,
                'amount' => $proratedNet,
                'already_subscribed' => false,
                'currency' => 'INR',
            ];
        }

        $promo = $rawPromoCode !== ''
            ? $this->promoCodes->validateForQuote($rawPromoCode, $effectiveModules, $today)
            : null;

        $alreadyEligibleAddonCodes = $this->eligibleExistingAddonCodes($activeSubscription, $effectiveModules);

        $addonResult = $this->priceSelectedAddons(
            addons: $selectedAddons,
            addonQuantities: $addonQuantities,
            selectedModules: $effectiveModules,
            period: $period,
            prorateActivation: $prorationEnabled ? $today : null,
            prorateRenewal: $prorationEnabled ? $renewalDate : null,
            alreadySubscribedAddonCodes: $alreadyEligibleAddonCodes,
            isRenewal: false,
            context: 'upgrade',
        );

        foreach ($addonResult['line_items'] as $item) {
            $lineItems[] = $item;
        }

        $subtotal = DecimalMath::add($subtotal, $addonResult['subtotal'], 2);
        $taxableAmount = DecimalMath::add($taxableAmount, $addonResult['taxable'], 2);
        $discountAmount = DecimalMath::sub($subtotal, $taxableAmount, 2);
        if (DecimalMath::compare($discountAmount, '0', 2) < 0) {
            $discountAmount = '0.00';
        }

        $capEnabled = (bool) $policyEval['cap_enabled'];
        $capPercent = (string) $policyEval['cap_percent'];
        $monetaryCap = $capEnabled ? DecimalMath::percentOf($subtotal, $capPercent, 2) : $subtotal;
        $remainingCap = $capEnabled ? DecimalMath::sub($monetaryCap, $discountAmount, 2) : $taxableAmount;
        if (DecimalMath::compare($remainingCap, '0', 2) < 0) {
            $remainingCap = '0.00';
        }

        $extraRuleMonetaryApplied = '0.00';
        $extraPercent = $policyEval['extra_percent'];
        $extraFixed = $policyEval['extra_fixed'];
        if (DecimalMath::compare($taxableAmount, '0', 2) > 0) {
            if (DecimalMath::compare($extraPercent, '0', 2) > 0) {
                $req = DecimalMath::percentOf($taxableAmount, $extraPercent, 2);
                $app = $capEnabled ? DecimalMath::min($req, $remainingCap, 2) : $req;
                $extraRuleMonetaryApplied = DecimalMath::add($extraRuleMonetaryApplied, $app, 2);
                $taxableAmount = DecimalMath::sub($taxableAmount, $app, 2);
                $discountAmount = DecimalMath::add($discountAmount, $app, 2);
                if ($capEnabled) {
                    $remainingCap = DecimalMath::sub($remainingCap, $app, 2);
                }
            }
            if (DecimalMath::compare($extraFixed, '0', 2) > 0) {
                $req = DecimalMath::of($extraFixed, 2);
                $app = $capEnabled ? DecimalMath::min($req, $remainingCap, 2) : $req;
                $extraRuleMonetaryApplied = DecimalMath::add($extraRuleMonetaryApplied, $app, 2);
                $taxableAmount = DecimalMath::sub($taxableAmount, $app, 2);
                $discountAmount = DecimalMath::add($discountAmount, $app, 2);
                if ($capEnabled) {
                    $remainingCap = DecimalMath::sub($remainingCap, $app, 2);
                }
            }
            if (DecimalMath::compare($taxableAmount, '0', 2) < 0) {
                $taxableAmount = '0.00';
            }
        }

        $couponMonetaryApplied = '0.00';
        [$couponPercent, $couponFixed] = $this->promoCalculationArgs($promo);
        if ($promo !== null && DecimalMath::compare($taxableAmount, '0', 2) > 0 && DecimalMath::compare($remainingCap, '0', 2) > 0) {
            $requested = $couponPercent !== null
                ? DecimalMath::percentOf($taxableAmount, $couponPercent, 2)
                : ($couponFixed !== null ? DecimalMath::of($couponFixed, 2) : '0.00');
            $couponMonetaryApplied = $capEnabled ? DecimalMath::min($requested, $remainingCap, 2) : $requested;
            $taxableAmount = DecimalMath::sub($taxableAmount, $couponMonetaryApplied, 2);
            $discountAmount = DecimalMath::add($discountAmount, $couponMonetaryApplied, 2);
        }

        $tax = $this->billingProfiles->computeTaxForCompany($company, $taxableAmount);

        $activePlans = array_values(
            $activeSubscription->items
                ->where('item_type', 'plan')
                ->map(fn (CompanySubscriptionItem $i): array => [
                    'plan_id' => $i->plan_id,
                    'module' => $i->module,
                    'code' => $i->code,
                    'name' => $i->name,
                ])->all()
        );

        $activeAddonsList = array_values(
            $activeSubscription->items
                ->where('item_type', 'addon')
                ->map(fn (CompanySubscriptionItem $i): array => [
                    'addon_id' => $i->addon_id,
                    'code' => $i->code,
                    'name' => $i->name,
                    'quantity' => (int) ($i->quantity ?? 1),
                ])->all()
        );

        $ineligibleAddons = $addonResult['ineligible_addons'];
        $hasChanges = $payablePlans->isNotEmpty() || $addonResult['payable_addons']->isNotEmpty();
        $payable = $ineligibleAddons === [] && $hasChanges && DecimalMath::compare($tax['grand_total'], '0', 2) > 0;
        $validationMessage = $ineligibleAddons[0]['reason']
            ?? ($hasChanges ? null : 'Select a new module, add-on (e.g. Accounting), or additional capacity to upgrade.');

        $activePlansModels = SubscriptionPlan::query()->whereIn('id', $activePlanIds)->get();
        $effectivePlans = $activePlansModels->concat($payablePlans)->keyBy('module')->values();

        return $this->finalizeQuotePayload(
            company: $company,
            mode: 'upgrade',
            purchaseType: $payablePlans->isNotEmpty() ? ($prorationEnabled ? 'prorated' : 'upgrade') : 'addon',
            period: $period,
            serviceStart: $serviceStart,
            serviceEnd: $serviceEnd,
            renewalDate: $serviceEnd,
            selectedPlans: $payablePlans,
            selectedAddons: $addonResult['payable_addons'],
            addonQuantities: $addonResult['payable_quantities'],
            alreadyModules: $activePlans,
            alreadyAddons: $activeAddonsList,
            lineItems: $lineItems,
            subtotalAmount: $subtotal,
            discountAmount: $discountAmount,
            taxableAmount: $taxableAmount,
            tax: $tax,
            discountDetails: [
                'bundle_percent' => '0',
                'tenure_percent' => '0',
                'renewal_percent' => '0',
                'mid_term_discount_percent' => $midTermDiscount,
                'coupon_percent' => $couponPercent ?? '0',
                'coupon_monetary_applied' => $couponMonetaryApplied,
                'coupon_extra_months' => 0,
                'extra_rule_monetary_applied' => $extraRuleMonetaryApplied,
                'prorated' => $prorationEnabled,
                'proration_days' => $remainingDays,
            ],
            promoSummary: $this->formatPromoSummary($promo, $couponMonetaryApplied, 0),
            includedCapacity: $this->buildIncludedCapacity(
                $company,
                $effectivePlans,
                $addonResult['extra_branches'],
                $addonResult['extra_seats'],
                $addonResult['extra_storage_bytes'],
                $addonResult['lr_credits_broker'],
                $addonResult['lr_credits_partload'],
                includeExistingCapacity: true,
                catalogue: $catalogue,
            ),
            payable: $payable,
            validationMessage: $validationMessage,
            ineligibleAddons: $ineligibleAddons,
            catalogue: $catalogue,
            policyEval: $policyEval,
            pricingDate: $today,
            skipPersist: $skipPersist,
        );
    }

    /**
     * @param  Collection<string, SubscriptionPlan>  $selectedPlansByModule
     * @param  Collection<int, SubscriptionAddon>  $selectedAddons
     * @param  array<string, int>  $addonQuantities
     * @param  array<string, bool>  $activeModuleSet
     * @param  list<string>  $activePlanIds
     * @param  array<string, int>  $activeAddonCodes
     * @return array<string, mixed>
     */
    private function quoteRenewal(
        Company $company,
        ?CompanySubscription $activeSubscription,
        CarbonImmutable $today,
        SubscriptionBillingPeriod $period,
        Collection $selectedPlansByModule,
        Collection $selectedAddons,
        array $addonQuantities,
        array $activeModuleSet,
        array $activePlanIds,
        array $activeAddonCodes,
        string $rawPromoCode = '',
        ?SubscriptionCatalogueVersion $catalogue = null,
        bool $skipPersist = false,
    ): array {
        $baseRenewalStart = ($activeSubscription !== null && $activeSubscription->paid_through_date !== null)
            ? CarbonImmutable::parse($activeSubscription->paid_through_date->toDateString())->addDay()
            : $today;
        if ($baseRenewalStart->lessThan($today)) {
            $baseRenewalStart = $today;
        }
        $newRenewalEnd = $this->periods->addPeriodEnd($baseRenewalStart, $period);

        // If caller did not pass plans explicitly, resolve equivalent plans from the LIVE renewal catalogue
        // (so published tariff updates apply to new renewals without serving stale archived plan IDs).
        if ($selectedPlansByModule->isEmpty() && $activeSubscription !== null) {
            $targetCatalogue = $catalogue ?? $this->activeCatalogueOrFail();
            $liveCataloguePlans = SubscriptionPlan::query()
                ->where('catalogue_version_id', $targetCatalogue->id)
                ->where('is_active', true)
                ->with('periodPrices')
                ->orderBy('sort_order')
                ->get();

            $mapped = collect();
            foreach ($activeSubscription->items->where('item_type', 'plan') as $activeItem) {
                if (! is_string($activeItem->module) || $activeItem->module === '') {
                    continue;
                }
                $liveMatch = $liveCataloguePlans->first(
                    fn (SubscriptionPlan $p): bool => $p->module === $activeItem->module && $p->code === $activeItem->code,
                ) ?? $liveCataloguePlans->firstWhere('module', $activeItem->module);
                if ($liveMatch !== null) {
                    $mapped->put($liveMatch->module, $liveMatch);
                }
            }

            $selectedPlansByModule = $mapped;
        } elseif ($selectedPlansByModule->isEmpty() && $activePlanIds !== []) {
            $plans = SubscriptionPlan::query()->whereIn('id', $activePlanIds)->with('periodPrices')->get()->keyBy('module');
            $selectedPlansByModule = $plans;
        }

        $selectedModuleKeys = array_values($selectedPlansByModule->keys()->map(fn (mixed $k): string => (string) $k)->all());
        $policyEval = $this->pricingPolicy->evaluate(
            catalogue: $catalogue,
            mode: 'renewal',
            moduleCount: $selectedPlansByModule->count(),
            existingModuleCount: count($activeModuleSet),
            period: $period,
            selectedModuleCodes: $selectedModuleKeys,
            totalCapacityUnits: (int) $selectedPlansByModule->sum('capacity_units'),
            asOf: $today,
        );

        if ($rawPromoCode !== '' && ! $policyEval['promo_codes_enabled']) {
            throw new SubscriptionDomainException('Promotional coupon codes are currently disabled by platform pricing policy.');
        }

        if ($selectedPlansByModule->isEmpty()) {
            if ($rawPromoCode !== '') {
                $this->promoCodes->validateForQuote($rawPromoCode, [], $today);
            }

            return $this->emptyQuote($company, 'renewal', $period, $baseRenewalStart->toDateString(), $newRenewalEnd->toDateString(), 'Select at least one core module for renewal.', $catalogue, $policyEval);
        }

        $promo = $rawPromoCode !== ''
            ? $this->promoCodes->validateForQuote($rawPromoCode, $selectedModuleKeys, $today)
            : null;
        [$couponPercent, $couponFixed, $couponExtraMonths] = $this->promoCalculationArgs($promo);
        $totalExtraMonths = $couponExtraMonths + $policyEval['extra_months'];
        $newRenewalEnd = $this->periods->addPeriodEnd($baseRenewalStart, $period, $totalExtraMonths);

        [
            'calc' => $coreCalc,
            'raw_period' => $rawPeriod,
            'plan_amounts' => $planAmounts,
        ] = $this->calculateCorePeriod(
            $selectedPlansByModule,
            $period,
            renewalEligible: true,
            couponPercent: $couponPercent,
            couponFixed: $couponFixed,
            couponExtraMonths: $couponExtraMonths,
            policyEval: $policyEval,
        );

        $lineItems = [];
        $lrCreditsBroker = 0;
        $lrCreditsPartload = 0;
        foreach ($selectedPlansByModule as $plan) {
            $planPeriod = $planAmounts[$plan->id];
            $lineItems[] = [
                'item_type' => 'plan',
                'id' => $plan->id,
                'module' => $plan->module,
                'code' => $plan->code,
                'name' => $plan->name,
                'description' => $plan->name.' (Renewal · '.$this->periodLabel($period).')',
                'quantity' => 1,
                'unit_annual_price' => (string) $plan->annual_price,
                'amount' => $planPeriod['amount'],
                'has_period_override' => $planPeriod['is_override'],
                'already_subscribed' => false,
                'currency' => 'INR',
            ];
            if ($plan->module === 'broker' && $plan->capacity_units > 0) {
                $lrCreditsBroker += $plan->capacity_units;
            }
            if ($plan->module === 'partload' && $plan->capacity_units > 0) {
                $lrCreditsPartload += $plan->capacity_units;
            }
        }

        $addonResult = $this->priceSelectedAddons(
            addons: $selectedAddons,
            addonQuantities: $addonQuantities,
            selectedModules: $selectedModuleKeys,
            period: $period,
            prorateActivation: null,
            prorateRenewal: null,
            alreadySubscribedAddonCodes: [],
            isRenewal: true,
            context: 'renewal',
        );

        foreach ($addonResult['line_items'] as $item) {
            $lineItems[] = $item;
        }

        $subtotal = DecimalMath::add($rawPeriod, $addonResult['subtotal'], 2);
        $taxableAmount = DecimalMath::add($coreCalc['final_period_amount'], $addonResult['taxable'], 2);
        $discountAmount = DecimalMath::sub($subtotal, $taxableAmount, 2);
        if (DecimalMath::compare($discountAmount, '0', 2) < 0) {
            $discountAmount = '0.00';
        }

        $tax = $this->billingProfiles->computeTaxForCompany($company, $taxableAmount);
        $ineligibleAddons = $addonResult['ineligible_addons'];

        return $this->finalizeQuotePayload(
            company: $company,
            mode: 'renewal',
            purchaseType: 'renewal',
            period: $period,
            serviceStart: $baseRenewalStart->toDateString(),
            serviceEnd: $newRenewalEnd->toDateString(),
            renewalDate: $newRenewalEnd->toDateString(),
            selectedPlans: $selectedPlansByModule->values(),
            selectedAddons: $addonResult['payable_addons'],
            addonQuantities: $addonResult['payable_quantities'],
            alreadyModules: [],
            alreadyAddons: [],
            lineItems: $lineItems,
            subtotalAmount: $subtotal,
            discountAmount: $discountAmount,
            taxableAmount: $taxableAmount,
            tax: $tax,
            discountDetails: [
                'bundle_percent' => $coreCalc['bundle_percent'],
                'tenure_percent' => $coreCalc['tenure_percent'],
                'renewal_percent' => $coreCalc['renewal_percent'],
                'mid_term_discount_percent' => '0',
                'coupon_percent' => $couponPercent ?? '0',
                'coupon_monetary_applied' => $coreCalc['coupon_monetary_applied'],
                'coupon_extra_months' => $coreCalc['coupon_extra_months'],
                'extra_rule_monetary_applied' => $coreCalc['extra_rule_monetary_applied'],
                'prorated' => false,
                'proration_days' => null,
            ],
            promoSummary: $this->formatPromoSummary($promo, $coreCalc['coupon_monetary_applied'], $coreCalc['coupon_extra_months']),
            includedCapacity: $this->buildIncludedCapacity(
                $company,
                $selectedPlansByModule->values(),
                $addonResult['extra_branches'],
                $addonResult['extra_seats'],
                $addonResult['extra_storage_bytes'],
                $lrCreditsBroker + $addonResult['lr_credits_broker'],
                $lrCreditsPartload + $addonResult['lr_credits_partload'],
                includeExistingCapacity: false,
                catalogue: $catalogue,
            ),
            payable: $ineligibleAddons === [],
            validationMessage: $ineligibleAddons[0]['reason'] ?? null,
            ineligibleAddons: $ineligibleAddons,
            catalogue: $catalogue,
            policyEval: $policyEval,
            pricingDate: $today,
            skipPersist: $skipPersist,
        );
    }

    /**
     * @param  Collection<string, SubscriptionPlan>  $selectedPlansByModule
     * @param  array<string, mixed>|null  $policyEval
     * @return array{
     *     calc: array<string, mixed>,
     *     raw_period: string,
     *     plan_amounts: array<string, array{amount: string, is_override: bool}>
     * }
     */
    private function calculateCorePeriod(
        Collection $selectedPlansByModule,
        SubscriptionBillingPeriod $period,
        bool $renewalEligible,
        ?string $couponPercent,
        ?string $couponFixed,
        int $couponExtraMonths,
        ?array $policyEval = null,
    ): array {
        $annualSum = '0.00';
        $rawPeriodOverrideSum = '0.00';
        $hasOverride = false;
        $planAmounts = [];

        foreach ($selectedPlansByModule as $plan) {
            $annualSum = DecimalMath::add($annualSum, (string) $plan->annual_price, 2);
            $resolved = $this->periods->resolvePlanPeriodPrice($plan, $period);
            $planAmounts[$plan->id] = $resolved;
            $rawPeriodOverrideSum = DecimalMath::add($rawPeriodOverrideSum, $resolved['amount'], 2);
            if ($resolved['is_override']) {
                $hasOverride = true;
            }
        }

        $bundlePercent = $policyEval !== null
            ? (string) $policyEval['bundle_percent']
            : $this->pricing->bundleDiscountPercent($selectedPlansByModule->count());
        $periodPercent = $policyEval !== null
            ? (string) $policyEval['period_percent']
            : $period->formattedDiscountPercent();
        $renewalPercentOverride = $policyEval !== null ? (string) $policyEval['renewal_percent'] : null;
        $capEnabled = $policyEval !== null ? (bool) $policyEval['cap_enabled'] : true;
        $capPercentOverride = $policyEval !== null ? (string) $policyEval['cap_percent'] : null;
        $stackingMode = $policyEval !== null ? (string) $policyEval['stacking_mode'] : 'compound';
        $extraPercent = $policyEval !== null ? (string) $policyEval['extra_percent'] : '0';
        $extraFixed = $policyEval !== null ? (string) $policyEval['extra_fixed'] : '0.00';
        $extraMonths = $policyEval !== null ? (int) $policyEval['extra_months'] : 0;

        if (! $hasOverride) {
            $rawPeriod = $this->periods->scaleAnnualPrice($annualSum, $period);
            $afterBundle = DecimalMath::applyPercentDiscount($annualSum, $bundlePercent, 2);
            $periodBeforeTenure = $this->periods->scaleAnnualPrice($afterBundle, $period);
        } else {
            $rawPeriod = $rawPeriodOverrideSum;
            $afterBundle = DecimalMath::applyPercentDiscount($rawPeriod, $bundlePercent, 2);
            $periodBeforeTenure = $afterBundle;
        }

        $calc = $this->pricing->calculateFromPeriodAmount(
            baseAnnual: $annualSum,
            afterBundle: $afterBundle,
            bundlePercent: $bundlePercent,
            periodBeforeTenure: $periodBeforeTenure,
            tenurePercent: $periodPercent,
            renewalEligible: $renewalEligible,
            couponPercent: $couponPercent,
            couponFixed: $couponFixed,
            couponExtraMonths: $couponExtraMonths,
            renewalPercentOverride: $renewalPercentOverride,
            capPercentOverride: $capPercentOverride,
            capEnabled: $capEnabled,
            stackingMode: $stackingMode,
            rawPeriodBeforeBundle: $rawPeriod,
            extraPercent: $extraPercent,
            extraFixed: $extraFixed,
            extraRuleMonths: $extraMonths,
        );

        return [
            'calc' => $calc,
            'raw_period' => $rawPeriod,
            'plan_amounts' => $planAmounts,
        ];
    }

    /**
     * @param  Collection<int, SubscriptionAddon>  $addons
     * @param  array<string, int>  $addonQuantities
     * @param  list<string>  $selectedModules
     * @param  list<string>  $alreadySubscribedAddonCodes
     * @return array{
     *     line_items: list<array<string, mixed>>,
     *     subtotal: string,
     *     taxable: string,
     *     payable_addons: Collection<int, SubscriptionAddon>,
     *     payable_quantities: array<string, int>,
     *     extra_branches: int,
     *     extra_seats: int,
     *     extra_storage_bytes: int,
     *     lr_credits_broker: int,
     *     lr_credits_partload: int,
     *     ineligible_addons: list<array{id: string, code: string, name: string, reason: string}>
     * }
     */
    private function priceSelectedAddons(
        Collection $addons,
        array $addonQuantities,
        array $selectedModules,
        SubscriptionBillingPeriod $period,
        ?CarbonImmutable $prorateActivation,
        ?CarbonImmutable $prorateRenewal,
        array $alreadySubscribedAddonCodes,
        bool $isRenewal,
        string $context = 'purchase',
    ): array {
        $lineItems = [];
        $subtotal = '0.00';
        $taxable = '0.00';
        $payableAddons = collect();
        $payableQuantities = [];
        $extraBranches = 0;
        $extraSeats = 0;
        $extraStorageBytes = 0;
        $lrCreditsBroker = 0;
        $lrCreditsPartload = 0;
        $ineligibleAddons = [];

        // Compute verified transitive parent dependency closure so an ineligible parent add-on
        // can NEVER satisfy a child add-on's dependency.
        $quantityValidAddons = $addons->filter(function (SubscriptionAddon $addon) use ($addonQuantities, $context): bool {
            $rawQty = $addon->is_quantifiable
                ? (int) ($addonQuantities[$addon->id] ?? max(1, (int) ($addon->min_quantity ?? 1)))
                : 1;

            return $this->addonDependencies->isEligible(
                addon: $addon,
                moduleCodes: [],
                addonCodes: [],
                context: $context,
                quantity: $addon->is_quantifiable ? $rawQty : null,
            ) || $addon->parentMode() !== AddonDependencyResolver::PARENT_MODE_NONE;
        });
        $transitivelyEligibleCodes = $this->addonDependencies->filterTransitivelyEligibleCodes(
            addons: $quantityValidAddons,
            moduleCodes: $selectedModules,
            context: $context,
            seedAddonCodes: $alreadySubscribedAddonCodes,
        );
        // Refine quantity validity on selected parents in a second pass so quantity-invalid parents are excluded.
        $eligibleParentPool = array_values(array_unique(array_merge($alreadySubscribedAddonCodes, $transitivelyEligibleCodes)));
        $validSelectedParents = collect();
        foreach ($addons as $candidate) {
            $rawQty = $candidate->is_quantifiable
                ? (int) ($addonQuantities[$candidate->id] ?? max(1, (int) ($candidate->min_quantity ?? 1)))
                : 1;
            $check = $this->addonDependencies->resolveEligibility(
                addon: $candidate,
                moduleCodes: $selectedModules,
                addonCodes: $eligibleParentPool,
                context: $context,
                quantity: $candidate->is_quantifiable ? $rawQty : null,
            );
            if ($check['eligible']) {
                $validSelectedParents->push($candidate);
            }
        }
        $effectiveAddonCodes = $this->addonDependencies->filterTransitivelyEligibleCodes(
            addons: $validSelectedParents,
            moduleCodes: $selectedModules,
            context: $context,
            seedAddonCodes: $alreadySubscribedAddonCodes,
        );

        foreach ($addons as $addon) {
            if (! $addon->is_quantifiable && ! $isRenewal && in_array($addon->code, $alreadySubscribedAddonCodes, true)) {
                continue; // Already subscribed non-quantifiable add-on — do not charge again!
            }

            $rawQty = $addon->is_quantifiable
                ? (int) ($addonQuantities[$addon->id] ?? max(1, (int) ($addon->min_quantity ?? 1)))
                : 1;

            $eligibility = $this->addonDependencies->resolveEligibility(
                addon: $addon,
                moduleCodes: $selectedModules,
                addonCodes: $effectiveAddonCodes,
                context: $context,
                quantity: $addon->is_quantifiable ? $rawQty : null,
            );
            if (! $eligibility['eligible']) {
                $ineligibleAddons[] = [
                    'id' => $addon->id,
                    'code' => $addon->code,
                    'name' => $addon->name,
                    'reason' => (string) $eligibility['reason'],
                ];

                continue;
            }

            $annualPrice = (string) $addon->annual_price;
            if (DecimalMath::compare($annualPrice, '0', 2) <= 0) {
                throw new SubscriptionDomainException("Add-on \"{$addon->name}\" does not have a valid configured commercial price.");
            }

            $qty = $addon->is_quantifiable ? max(1, $rawQty) : 1;

            $isCreditPack = $addon->charge_type === 'usage_pack'
                || ($addon->credit_units_per_unit > 0 && in_array($addon->code, ['lr_credits_broker', 'lr_credits_partload'], true));
            $hasOverride = false;

            if ($isCreditPack || $addon->charge_type === 'one_time') {
                $net = DecimalMath::mul($annualPrice, (string) $qty, 2);
                $raw = $net;
                $desc = $addon->name.($qty > 1 ? ' x '.$qty : '');
            } elseif ($prorateActivation !== null && $prorateRenewal !== null) {
                $totalAnnual = DecimalMath::mul($annualPrice, (string) $qty, 2);
                $net = $this->pricing->prorateAnnual($totalAnnual, $prorateActivation, $prorateRenewal);
                $raw = $net;
                $days = $prorateActivation->diffInDays($prorateRenewal) + 1;
                $desc = $addon->name.($qty > 1 ? ' x '.$qty : '')." (Prorated · {$days} days)";
            } else {
                $resolvedAddonPeriod = $this->periods->resolveAddonPeriodPrice($addon, $period, $qty);
                $raw = $resolvedAddonPeriod['amount'];
                $net = $raw;
                $hasOverride = $resolvedAddonPeriod['is_override'];
                $desc = $addon->name.($qty > 1 ? ' x '.$qty : '').' ('.$this->periodLabel($period).')';
            }

            $payableAddons->push($addon);
            $payableQuantities[$addon->id] = $qty;
            $subtotal = DecimalMath::add($subtotal, $raw, 2);
            $taxable = DecimalMath::add($taxable, $net, 2);

            if ($addon->code === 'extra_branch') {
                $extraBranches += $qty;
            } elseif ($addon->code === 'extra_user') {
                $extraSeats += $qty;
            } elseif ($addon->code === 'extra_storage') {
                $extraStorageBytes += $qty * max(0, (int) $addon->storage_bytes_per_unit);
            } elseif ($addon->code === 'lr_credits_broker') {
                $lrCreditsBroker += $qty * (int) $addon->credit_units_per_unit;
            } elseif ($addon->code === 'lr_credits_partload') {
                $lrCreditsPartload += $qty * (int) $addon->credit_units_per_unit;
            }

            $lineItems[] = [
                'item_type' => 'addon',
                'id' => $addon->id,
                'module' => null,
                'code' => $addon->code,
                'name' => $addon->name,
                'description' => $desc,
                'quantity' => $qty,
                'unit_annual_price' => $annualPrice,
                'amount' => $net,
                'has_period_override' => $hasOverride,
                'already_subscribed' => false,
                'currency' => 'INR',
            ];
        }

        return [
            'line_items' => $lineItems,
            'subtotal' => $subtotal,
            'taxable' => $taxable,
            'payable_addons' => $payableAddons,
            'payable_quantities' => $payableQuantities,
            'extra_branches' => $extraBranches,
            'extra_seats' => $extraSeats,
            'extra_storage_bytes' => $extraStorageBytes,
            'lr_credits_broker' => $lrCreditsBroker,
            'lr_credits_partload' => $lrCreditsPartload,
            'ineligible_addons' => $ineligibleAddons,
        ];
    }

    /**
     * @param  Collection<int, SubscriptionPlan>  $plans
     * @return array<string, mixed>
     */
    private function buildIncludedCapacity(
        Company $company,
        Collection $plans,
        int $extraBranches,
        int $extraSeats,
        int $extraStorageBytes,
        int $lrCreditsBroker,
        int $lrCreditsPartload,
        bool $includeExistingCapacity = false,
        ?SubscriptionCatalogueVersion $catalogue = null,
    ): array {
        $resolved = $this->capacityResolver->resolve(
            $catalogue ?? $this->activeCatalogueOrNull(),
            $plans,
        );

        $baseBranches = $resolved['branches_unlimited'] ? 0 : $resolved['included_branches'];
        $baseSeats = $resolved['seats_unlimited'] ? 0 : $resolved['included_seats'];
        $baseStorage = $resolved['storage_unlimited'] ? 0 : $resolved['included_storage_bytes'];

        $existingBranches = 0;
        $existingSeats = 0;
        $existingStorage = 0;
        if ($includeExistingCapacity) {
            [$existingBranches, $existingSeats, $existingStorage] = $this->capacity->activePurchasedExtras($company);
        }

        $totalExtraBranches = $existingBranches + $extraBranches;
        $totalExtraSeats = $existingSeats + $extraSeats;
        $totalStorageBytes = $baseStorage + $existingStorage + $extraStorageBytes;

        $ownFleetVehicles = $resolved['ownfleet_vehicles'];
        $totalBrokerCredits = $resolved['lr_credits_broker'] + $lrCreditsBroker;
        $totalPartloadCredits = $resolved['lr_credits_partload'] + $lrCreditsPartload;
        $planBrokerUnits = (int) $plans->where('module', 'broker')->sum('capacity_units');
        $planPartloadUnits = (int) $plans->where('module', 'partload')->sum('capacity_units');
        if ($lrCreditsBroker >= $planBrokerUnits && $resolved['lr_credits_broker'] >= $planBrokerUnits && $planBrokerUnits > 0) {
            $totalBrokerCredits = $resolved['lr_credits_broker'] + ($lrCreditsBroker - $planBrokerUnits);
        }
        if ($lrCreditsPartload >= $planPartloadUnits && $resolved['lr_credits_partload'] >= $planPartloadUnits && $planPartloadUnits > 0) {
            $totalPartloadCredits = $resolved['lr_credits_partload'] + ($lrCreditsPartload - $planPartloadUnits);
        }

        return [
            'included_branches' => $baseBranches,
            'branches_unlimited' => $resolved['branches_unlimited'],
            'included_seats' => $baseSeats,
            'seats_unlimited' => $resolved['seats_unlimited'],
            'purchased_branches' => $totalExtraBranches,
            'purchased_seats' => $totalExtraSeats,
            'total_branches' => $resolved['branches_unlimited'] ? null : ($baseBranches + $totalExtraBranches),
            'total_users' => $resolved['seats_unlimited'] ? null : ($baseSeats + $totalExtraSeats),
            'ownfleet_vehicles' => $resolved['vehicles_unlimited'] ? null : $ownFleetVehicles,
            'vehicles_unlimited' => $resolved['vehicles_unlimited'],
            'lr_credits_broker' => $totalBrokerCredits,
            'broker_credits_unlimited' => $resolved['broker_credits_unlimited'],
            'lr_credits_partload' => $totalPartloadCredits,
            'partload_credits_unlimited' => $resolved['partload_credits_unlimited'],
            'sms_credits' => $resolved['sms_credits'],
            'sms_credits_unlimited' => $resolved['sms_credits_unlimited'],
            'storage_bytes' => $resolved['storage_unlimited'] ? null : $totalStorageBytes,
            'storage_gb' => $resolved['storage_unlimited'] ? null : round($totalStorageBytes / (1024 * 1024 * 1024), 2),
            'storage_unlimited' => $resolved['storage_unlimited'],
        ];
    }

    /**
     * @param  Collection<int, SubscriptionPlan>  $selectedPlans
     * @param  Collection<int, SubscriptionAddon>  $selectedAddons
     * @param  array<string, int>  $addonQuantities
     * @param  list<array<string, mixed>>  $alreadyModules
     * @param  list<array<string, mixed>>  $alreadyAddons
     * @param  list<array<string, mixed>>  $lineItems
     * @param  array<string, mixed>  $tax
     * @param  array<string, mixed>  $discountDetails
     * @param  array<string, mixed>  $includedCapacity
     * @param  array<string, mixed>|null  $promoSummary
     * @param  list<array{id: string, code: string, name: string, reason: string}>  $ineligibleAddons
     * @param  array<string, mixed>|null  $policyEval
     * @return array<string, mixed>
     */
    private function finalizeQuotePayload(
        Company $company,
        string $mode,
        string $purchaseType,
        SubscriptionBillingPeriod $period,
        string $serviceStart,
        string $serviceEnd,
        string $renewalDate,
        Collection $selectedPlans,
        Collection $selectedAddons,
        array $addonQuantities,
        array $alreadyModules,
        array $alreadyAddons,
        array $lineItems,
        string $subtotalAmount,
        string $discountAmount,
        string $taxableAmount,
        array $tax,
        array $discountDetails,
        array $includedCapacity,
        bool $payable,
        ?string $validationMessage,
        ?array $promoSummary = null,
        array $ineligibleAddons = [],
        ?SubscriptionCatalogueVersion $catalogue = null,
        ?array $policyEval = null,
        ?CarbonImmutable $pricingDate = null,
        bool $skipPersist = false,
    ): array {
        $payablePlanIds = $selectedPlans->pluck('id')->values()->all();
        $payableAddonIds = $selectedAddons->pluck('id')->values()->all();
        $grandTotal = (string) $tax['grand_total'];
        $catalogueVersionId = $catalogue?->id;

        $fingerprint = hash('sha256', json_encode([
            'company_id' => $company->exists ? $company->id : null,
            'catalogue_version_id' => $catalogueVersionId,
            'mode' => $mode,
            'tenure' => $period->code,
            'plans' => $payablePlanIds,
            'addons' => $addonQuantities,
            'promo' => $promoSummary['code'] ?? null,
            'subtotal' => $subtotalAmount,
            'discount' => $discountAmount,
            'taxable' => $taxableAmount,
            'total' => $grandTotal,
            'pricing_date' => ($pricingDate ?? $this->clock->now())->toDateString(),
        ], JSON_THROW_ON_ERROR));

        $payload = [
            'company_id' => $company->exists ? $company->id : null,
            'mode' => $mode,
            'purchase_type' => $purchaseType,
            'payable' => $payable,
            'validation_message' => $validationMessage,
            'ineligible_addons' => $ineligibleAddons,
            'catalogue_version_id' => $catalogueVersionId,
            'catalogue_name' => $catalogue?->name,
            'catalogue_code' => $catalogue?->code,
            'fingerprint_hash' => $fingerprint,
            'currency' => 'INR',
            'tenure' => $period->code,
            'tenure_label' => $this->periodLabel($period),
            'billing_months' => $this->periods->effectiveMonths($period),
            'duration_value' => (int) $period->duration_value,
            'duration_unit' => (string) $period->duration_unit,
            'duration_days' => $period->duration_unit === 'day' ? (int) $period->duration_days : null,
            'instalment_count' => max(1, (int) $period->instalment_count),
            'service_period_start' => $serviceStart,
            'service_period_end' => $serviceEnd,
            'common_renewal_date' => $renewalDate,
            'payable_plan_ids' => $payablePlanIds,
            'payable_addon_ids' => $payableAddonIds,
            'payable_addon_quantities' => $addonQuantities,
            'already_subscribed_modules' => $alreadyModules,
            'already_subscribed_addons' => $alreadyAddons,
            'line_items' => $lineItems,
            'subtotal_amount' => $subtotalAmount,
            'discount_amount' => $discountAmount,
            'taxable_amount' => $taxableAmount,
            'discount_details' => $discountDetails,
            'applied_rules' => $policyEval['applied_rules'] ?? [],
            'rejected_rules' => $policyEval['rejected_rules'] ?? [],
            'effective_policy' => $policyEval['policy'] ?? null,
            'promo' => $promoSummary,
            'included_capacity' => $includedCapacity,
            'gst' => $tax,
            'total_payable' => $grandTotal,
            'billing_profile_configured' => (bool) $tax['configured'],
            'customer_snapshot' => $this->billingProfiles->customerSnapshot($company),
            'breakdown' => array_merge([
                'base_annual' => $subtotalAmount,
                'discount_amount' => $discountAmount,
                'taxable_amount' => $taxableAmount,
                'total_tax_amount' => $tax['total_tax_amount'],
                'final_period_amount' => $grandTotal,
                'purchased_branches' => $includedCapacity['purchased_branches'],
                'purchased_seats' => $includedCapacity['purchased_seats'],
            ], $discountDetails),
            'quote_token' => null,
            'quote_expires_at' => null,
        ];

        if ($company->exists && $payable && ! $skipPersist && DecimalMath::compare($grandTotal, '0', 2) > 0) {
            $expiryMinutes = (int) ($policyEval['quote_expiry_minutes'] ?? 60);
            $expiresAt = $this->clock->now()->addMinutes(max(5, $expiryMinutes));
            $savedQuote = SubscriptionQuote::query()->create([
                'company_id' => $company->id,
                'catalogue_version_id' => $catalogueVersionId,
                'mode' => $mode,
                'billing_period_code' => $period->code,
                'pricing_date' => ($pricingDate ?? $this->clock->now())->toDateString(),
                'fingerprint_hash' => $fingerprint,
                'subtotal_amount' => $subtotalAmount,
                'discount_amount' => $discountAmount,
                'taxable_amount' => $taxableAmount,
                'total_tax_amount' => (string) ($tax['total_tax_amount'] ?? '0.00'),
                'grand_total' => $grandTotal,
                'quote_payload' => [
                    'payable_plan_ids' => $payablePlanIds,
                    'payable_addon_ids' => $payableAddonIds,
                    'payable_addon_quantities' => $addonQuantities,
                    'applied_rules' => $payload['applied_rules'],
                ],
                'expires_at' => $expiresAt,
            ]);
            $payload['quote_token'] = $savedQuote->quote_token;
            $payload['quote_expires_at'] = $expiresAt->toIso8601String();
        }

        return $payload;
    }

    /**
     * @return array{0: string|null, 1: string|null, 2: int}
     */
    private function promoCalculationArgs(?SubscriptionPromoCode $promo): array
    {
        if ($promo === null) {
            return [null, null, 0];
        }

        return [
            $promo->discount_type === SubscriptionPromoCode::TYPE_PERCENTAGE ? (string) $promo->discount_value : null,
            $promo->discount_type === SubscriptionPromoCode::TYPE_FIXED ? (string) $promo->discount_value : null,
            $promo->discount_type === SubscriptionPromoCode::TYPE_EXTRA_MONTHS ? (int) $promo->extra_months : 0,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function formatPromoSummary(?SubscriptionPromoCode $promo, string $monetaryApplied, int $extraMonths): ?array
    {
        if ($promo === null) {
            return null;
        }

        return [
            'id' => $promo->id,
            'code' => $promo->code,
            'discount_type' => $promo->discount_type,
            'discount_value' => (string) $promo->discount_value,
            'coupon_monetary_applied' => $monetaryApplied,
            'extra_months' => $extraMonths,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $policyEval
     * @return array<string, mixed>
     */
    private function emptyQuote(
        Company $company,
        string $mode,
        SubscriptionBillingPeriod $period,
        string $start,
        string $end,
        string $message,
        ?SubscriptionCatalogueVersion $catalogue = null,
        ?array $policyEval = null,
    ): array {
        $tax = $this->billingProfiles->computeTaxForCompany($company, '0.00');

        return $this->finalizeQuotePayload(
            company: $company,
            mode: $mode,
            purchaseType: $mode,
            period: $period,
            serviceStart: $start,
            serviceEnd: $end,
            renewalDate: $end,
            selectedPlans: collect(),
            selectedAddons: collect(),
            addonQuantities: [],
            alreadyModules: [],
            alreadyAddons: [],
            lineItems: [],
            subtotalAmount: '0.00',
            discountAmount: '0.00',
            taxableAmount: '0.00',
            tax: $tax,
            discountDetails: [
                'bundle_percent' => '0',
                'tenure_percent' => $policyEval !== null ? (string) $policyEval['period_percent'] : $period->formattedDiscountPercent(),
                'renewal_percent' => '0',
                'mid_term_discount_percent' => '0',
                'prorated' => false,
                'proration_days' => null,
            ],
            includedCapacity: $this->buildIncludedCapacity($company, collect(), 0, 0, 0, 0, 0, true, $catalogue),
            payable: false,
            validationMessage: $message,
            catalogue: $catalogue,
            policyEval: $policyEval,
            skipPersist: true,
        );
    }

    private function activeCatalogueOrNull(): ?SubscriptionCatalogueVersion
    {
        return (new EffectiveCatalogueResolver($this->clock))->resolveLive();
    }

    private function activeCatalogueOrFail(): SubscriptionCatalogueVersion
    {
        $catalogue = $this->activeCatalogueOrNull();

        if ($catalogue === null) {
            throw new SubscriptionDomainException('No active subscription catalogue is configured.');
        }

        return $catalogue;
    }

    /**
     * Filter existing active add-ons so only those whose parent dependencies remain satisfied
     * by $effectiveModules can act as active parents in upgrades.
     *
     * @param  list<string>  $effectiveModules
     * @return list<string>
     */
    private function eligibleExistingAddonCodes(CompanySubscription $subscription, array $effectiveModules): array
    {
        $subscription->loadMissing('items.addon');
        $addonModels = collect();
        foreach ($subscription->items as $item) {
            if ($item->item_type !== 'addon' && $item->addon_id === null) {
                continue;
            }
            if ($item->addon !== null) {
                $resolved = $item->addon;
                if ($item->parent_mode_snapshot !== null) {
                    $clone = clone $resolved;
                    $clone->parent_mode = $item->parent_mode_snapshot;
                    $clone->required_parent_modules = $item->required_parent_modules_snapshot ?? [];
                    $clone->required_parent_addon_codes = $item->required_parent_addon_codes_snapshot ?? [];
                    $resolved = $clone;
                }
                $addonModels->push($resolved);
            }
        }

        return $this->addonDependencies->filterTransitivelyEligibleCodes($addonModels, $effectiveModules);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function indexQuoteLineItems(mixed $lineItems): array
    {
        $indexed = [];
        if (! is_array($lineItems)) {
            return $indexed;
        }

        foreach ($lineItems as $row) {
            if (! is_array($row)) {
                continue;
            }
            $key = (string) ($row['id'] ?? $row['item_id'] ?? $row['code'] ?? '');
            if ($key !== '') {
                $indexed[$key] = $row;
            }
        }

        return $indexed;
    }

    private function activeSubscription(Company $company): ?CompanySubscription
    {
        if (! $company->exists) {
            return null;
        }

        $today = $this->clock->now()->timezone('Asia/Kolkata')->toDateString();

        return CompanySubscription::query()
            ->where('company_id', $company->id)
            ->where('status', 'active')
            ->whereNotNull('activated_at')
            ->whereNull('deleted_at')
            ->where(function ($query) use ($today): void {
                $query->whereNull('paid_through_date')
                    ->orWhereDate('grace_ends_on', '>=', $today)
                    ->orWhere(function ($inner) use ($today): void {
                        $inner->whereNull('grace_ends_on')
                            ->whereDate('paid_through_date', '>=', $today);
                    });
            })
            ->with(['items.addon'])
            ->orderByDesc('activated_at')
            ->first();
    }

    private function assertNoOverlappingPaidPeriod(Company $company, string $start, string $end): void
    {
        if (! $company->exists || $start === '' || $end === '') {
            return;
        }

        $overlap = CompanySubscription::query()
            ->where('company_id', $company->id)
            ->whereNotNull('activated_at')
            ->whereNull('deleted_at')
            ->where('status', '!=', 'cancelled')
            ->whereDate('activated_at', '<=', $end)
            ->where(function ($query) use ($start): void {
                $query->whereNull('paid_through_date')
                    ->orWhereDate('paid_through_date', '>=', $start);
            })
            ->exists();

        if ($overlap) {
            throw new SubscriptionDomainException(
                'This subscription period overlaps an existing subscription. Choose dates that do not overlap recorded subscription history.'
            );
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function remapSelectionToCatalogue(array $input, SubscriptionCatalogueVersion $catalogue): array
    {
        $plans = SubscriptionPlan::query()
            ->where('catalogue_version_id', $catalogue->id)
            ->where('is_active', true)
            ->get(['id', 'code'])
            ->toBase();
        $addons = SubscriptionAddon::query()
            ->where('catalogue_version_id', $catalogue->id)
            ->where('is_active', true)
            ->get(['id', 'code'])
            ->toBase();

        $input['plan_ids'] = $this->remapCatalogueIds(
            array_values(array_map('strval', $input['plan_ids'] ?? [])),
            $plans,
            SubscriptionPlan::class,
            'plan',
        );
        $input['addon_ids'] = $this->remapCatalogueIds(
            array_values(array_map('strval', $input['addon_ids'] ?? [])),
            $addons,
            SubscriptionAddon::class,
            'add-on',
        );

        $quantities = [];
        foreach (($input['addon_quantities'] ?? []) as $addonId => $qty) {
            $mapped = $this->remapCatalogueIds(
                [(string) $addonId],
                $addons,
                SubscriptionAddon::class,
                'add-on',
            );
            $quantities[$mapped[0]] = $qty;
        }
        $input['addon_quantities'] = $quantities;

        return $input;
    }

    /**
     * @param  list<string>  $ids
     * @param  iterable<int, SubscriptionPlan|SubscriptionAddon>  $catalogueItems
     * @param  class-string<SubscriptionPlan|SubscriptionAddon>  $model
     * @return list<string>
     */
    private function remapCatalogueIds(array $ids, iterable $catalogueItems, string $model, string $label): array
    {
        $items = Collection::make($catalogueItems);
        $byId = $items->keyBy('id');
        $byCode = $items->keyBy('code');
        $mapped = [];

        foreach ($ids as $id) {
            if ($byId->has($id)) {
                $mapped[] = $id;

                continue;
            }

            $source = $model::query()->whereKey($id)->first();
            $code = $source !== null ? (string) $source->code : '';
            $target = $code !== '' ? $byCode->get($code) : null;
            if ($target === null) {
                throw new SubscriptionDomainException(
                    'The selected '.$label.' is not available on the catalogue effective for the chosen subscription start date.'
                );
            }
            $mapped[] = (string) $target->id;
        }

        return array_values(array_unique($mapped));
    }

    private function periodLabel(SubscriptionBillingPeriod $period): string
    {
        if ($period->duration_unit === 'day' && (int) ($period->duration_days ?? 0) > 0) {
            return "{$period->name} ({$period->duration_days} days)";
        }

        $months = $this->periods->effectiveMonths($period);
        if (in_array($period->code, ['three_year_full_advance', 'three_year_annual_instalments'], true)) {
            return $period->name;
        }

        $unit = $months === 1 ? 'month' : 'months';

        return "{$period->name} ({$months} {$unit})";
    }
}
