<?php

namespace App\Domains\Subscription\Entitlement;

use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Subscription\Catalogue\AddonDependencyResolver;
use App\Domains\Subscription\Enums\SubscriptionLifecycleStatus;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Subscription\Lifecycle\LeadTrialEntitlementSyncService;
use App\Domains\Subscription\Lifecycle\LifecyclePolicyService;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\CompanySubscriptionTrial;
use App\Models\SubscriptionAddon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Resolves catalogue core-module and add-on entitlements from active/historical
 * subscription items and first-company trial coverage.
 *
 * Operational mutations strictly require Active or active Trial status.
 * Historical read-only access during PaidGrace / Restricted / Cancelled preserves
 * only the modules actually subscribed or trialed by that Company.
 */
final class CoreModuleEntitlementResolver
{
    private readonly SubscriptionEntitlementGate $gate;

    private readonly SubscriptionClock $clock;

    private readonly AddonDependencyResolver $addonDependencies;

    public function __construct(
        ?SubscriptionEntitlementGate $gate = null,
        ?SubscriptionClock $clock = null,
        ?AddonDependencyResolver $addonDependencies = null,
    ) {
        $this->gate = $gate ?? app(SubscriptionEntitlementGate::class);
        $this->clock = $clock ?? app(SubscriptionClock::class);
        $this->addonDependencies = $addonDependencies ?? new AddonDependencyResolver;
    }

    /**
     * Operationally entitled core modules (Active paid subscription or active Trial).
     *
     * @return list<SubscriptionModule>
     */
    public function entitledModules(Company $company): array
    {
        $decision = $this->gate->evaluate($company);
        if (! $decision['company_admin_active'] || ! $decision['branch_mutations_allowed']) {
            return [];
        }

        if ($decision['status'] === SubscriptionLifecycleStatus::Active) {
            return $this->orderModules($this->modulesFromSubscription($company, ['active']));
        }

        if ($this->trialGrantsCoreModules($company, $decision)) {
            return $this->orderModules($this->modulesFromActiveTrial($company));
        }

        return [];
    }

    /**
     * Modules available for historical read-only views (Active/Trial modules plus
     * previously activated/trialed modules during PaidGrace/Restricted/Cancelled).
     *
     * @return list<SubscriptionModule>
     */
    public function historicalModules(Company $company): array
    {
        $decision = $this->gate->evaluate($company);
        if (! $decision['company_admin_active'] || ! $decision['branch_view_allowed']) {
            return [];
        }

        $active = $this->entitledModules($company);
        if ($active !== []) {
            return $active;
        }

        if (! in_array($decision['status'], [
            SubscriptionLifecycleStatus::PaidGrace,
            SubscriptionLifecycleStatus::Restricted,
            SubscriptionLifecycleStatus::Cancelled,
        ], true)) {
            return [];
        }

        $fromSubscription = $this->modulesFromSubscription($company, ['active', 'cancelled'], requireActivated: true);
        if ($fromSubscription !== []) {
            return $this->orderModules($fromSubscription);
        }

        if (! $decision['has_activated_paid_contract']) {
            $trialModules = $this->modulesFromTrialRecord($company);
            if ($trialModules !== []) {
                return $this->orderModules($trialModules);
            }
        }

        return [];
    }

    /**
     * Active subscription add-on codes (e.g., accounting) whose parent dependencies
     * are currently active and entitled. Parent expiry suspends dependent add-ons
     * from operational entitlements without deleting historical contract items.
     *
     * @return list<string>
     */
    public function activeAddonCodes(Company $company): array
    {
        $decision = $this->gate->evaluate($company);
        if (! $decision['company_admin_active'] || ! $decision['branch_mutations_allowed']) {
            return [];
        }

        if ($decision['status'] === SubscriptionLifecycleStatus::Active) {
            $activeModuleCodes = array_map(
                static fn (SubscriptionModule $m): string => $m->value,
                $this->entitledModules($company),
            );
            $addons = $this->addonsFromSubscription($company, ['active']);
            if ($addons->isEmpty()) {
                return $this->addonCodesFromSubscription($company, ['active']);
            }

            $eligible = $this->addonDependencies->filterTransitivelyEligibleCodes($addons, $activeModuleCodes);
            $rawCodes = $this->addonCodesFromSubscription($company, ['active']);

            return array_values(array_intersect($rawCodes, $eligible));
        }

        if ($this->trialGrantsCoreModules($company, $decision)) {
            return $this->trialFeatureAddonCodesForModules(
                array_keys($this->modulesFromActiveTrial($company)),
            );
        }

        return [];
    }

    /**
     * Add-ons present on an active subscription whose required parent module/add-on
     * is currently inactive or missing.
     *
     * @return list<array{code: string, name: string, reason: ?string}>
     */
    public function suspendedAddonDetails(Company $company): array
    {
        $decision = $this->gate->evaluate($company);
        if ($decision['status'] !== SubscriptionLifecycleStatus::Active) {
            return [];
        }

        $activeModuleCodes = array_map(
            static fn (SubscriptionModule $m): string => $m->value,
            $this->entitledModules($company),
        );
        $activeCodes = $this->activeAddonCodes($company);
        $addons = $this->addonsFromSubscription($company, ['active']);

        $suspended = [];
        foreach ($addons as $addon) {
            if (in_array($addon->code, $activeCodes, true)) {
                continue;
            }
            $result = $this->addonDependencies->resolveEligibility($addon, $activeModuleCodes, $activeCodes);
            if (! $result['eligible']) {
                $suspended[] = [
                    'code' => $addon->code,
                    'name' => $addon->name,
                    'reason' => $result['reason'],
                ];
            }
        }

        return $suspended;
    }

    /**
     * Historical subscription add-on codes (includes PaidGrace/Restricted/Cancelled).
     *
     * @return list<string>
     */
    public function historicalAddonCodes(Company $company): array
    {
        $decision = $this->gate->evaluate($company);
        if (! $decision['company_admin_active'] || ! $decision['branch_view_allowed']) {
            return [];
        }

        $active = $this->activeAddonCodes($company);
        $historical = $this->addonCodesFromSubscription($company, ['active', 'cancelled'], requireActivated: true);
        $trialModules = $decision['has_activated_paid_contract']
            ? []
            : $this->modulesFromTrialRecord($company);
        $trialHistorical = $historical === [] && $trialModules !== []
            ? array_values(array_filter(
                $this->trialFeatureAddonCodesForModules(
                    array_map(
                        static fn (SubscriptionModule $module): string => $module->value,
                        array_values($trialModules),
                    ),
                ),
                static fn (string $code): bool => $code !== 'accounting',
            ))
            : [];

        return array_values(array_unique([...$active, ...$historical, ...$trialHistorical]));
    }

    public function isEntitled(Company $company, SubscriptionModule|LrWorkflowContext $module): bool
    {
        $target = $module instanceof LrWorkflowContext
            ? $this->toSubscriptionModule($module)
            : $module;

        return in_array($target, $this->entitledModules($company), true);
    }

    public function isHistoricallyEntitled(Company $company, SubscriptionModule|LrWorkflowContext $module): bool
    {
        $target = $module instanceof LrWorkflowContext
            ? $this->toSubscriptionModule($module)
            : $module;

        return in_array($target, $this->historicalModules($company), true);
    }

    public function toSubscriptionModule(LrWorkflowContext $context): SubscriptionModule
    {
        return match ($context) {
            LrWorkflowContext::Broker => SubscriptionModule::Broker,
            LrWorkflowContext::OwnFleet => SubscriptionModule::OwnFleet,
            LrWorkflowContext::Partload => SubscriptionModule::Partload,
        };
    }

    public function toWorkflowContext(SubscriptionModule $module): LrWorkflowContext
    {
        return match ($module) {
            SubscriptionModule::Broker => LrWorkflowContext::Broker,
            SubscriptionModule::OwnFleet => LrWorkflowContext::OwnFleet,
            SubscriptionModule::Partload => LrWorkflowContext::Partload,
        };
    }

    /**
     * @param  list<string>  $statuses
     * @return array<string, SubscriptionModule>
     */
    private function modulesFromSubscription(
        Company $company,
        array $statuses,
        bool $requireActivated = false,
    ): array {
        $today = $this->clock->now()->toDateString();

        $subscriptions = CompanySubscription::query()
            ->where('company_id', $company->id)
            ->whereIn('status', $statuses)
            ->when($requireActivated, fn ($q) => $q->whereNotNull('activated_at'))
            ->when(
                $statuses === ['active'] && ! $requireActivated,
                fn ($q) => $q->where(fn ($sub) => $sub
                    ->whereNull('paid_through_date')
                    ->orWhereDate('paid_through_date', '>=', $today)),
            )
            ->whereNull('deleted_at')
            ->with('items')
            ->orderByDesc('activated_at')
            ->orderByDesc('created_at')
            ->get();

        if ($subscriptions->isEmpty()) {
            return [];
        }

        $modules = [];
        foreach ($subscriptions as $subscription) {
            foreach ($subscription->items as $item) {
                if (! is_string($item->module) || $item->module === '') {
                    continue;
                }

                $module = SubscriptionModule::tryFrom($item->module);
                if ($module !== null) {
                    $modules[$module->value] = $module;
                }
            }
        }

        return $modules;
    }

    /**
     * @param  list<string>  $statuses
     * @return Collection<int, SubscriptionAddon>
     */
    private function addonsFromSubscription(
        Company $company,
        array $statuses,
        bool $requireActivated = false,
    ): Collection {
        $today = $this->clock->now()->toDateString();

        $subscriptions = CompanySubscription::query()
            ->where('company_id', $company->id)
            ->whereIn('status', $statuses)
            ->when($requireActivated, fn ($q) => $q->whereNotNull('activated_at'))
            ->when(
                $statuses === ['active'] && ! $requireActivated,
                fn ($q) => $q->where(fn ($sub) => $sub
                    ->whereNull('paid_through_date')
                    ->orWhereDate('paid_through_date', '>=', $today)),
            )
            ->whereNull('deleted_at')
            ->with(['items.addon'])
            ->orderByDesc('activated_at')
            ->orderByDesc('created_at')
            ->get();

        if ($subscriptions->isEmpty()) {
            return collect();
        }

        $addons = [];
        $fallbackCodes = [];
        foreach ($subscriptions as $subscription) {
            foreach ($subscription->items as $item) {
                if ($item->item_type !== 'addon' && $item->addon_id === null) {
                    continue;
                }
                if ($item->addon !== null) {
                    $resolvedAddon = $item->addon;
                    if ($item->parent_mode_snapshot !== null) {
                        // Overlay pinned contractual dependency snapshot onto an in-memory clone so
                        // subsequent catalogue rule edits never revoke already-contracted add-ons.
                        $clone = clone $resolvedAddon;
                        $clone->parent_mode = $item->parent_mode_snapshot;
                        $clone->required_parent_modules = $item->required_parent_modules_snapshot ?? [];
                        $clone->required_parent_addon_codes = $item->required_parent_addon_codes_snapshot ?? [];
                        $resolvedAddon = $clone;
                    }
                    $addons[$resolvedAddon->code] = $resolvedAddon;
                } elseif ($item->code !== '') {
                    $fallbackCodes[] = $item->code;
                }
            }
        }

        if ($fallbackCodes !== []) {
            $missing = array_values(array_diff(array_unique($fallbackCodes), array_keys($addons)));
            if ($missing !== []) {
                foreach (SubscriptionAddon::query()->whereIn('code', $missing)->get() as $fallback) {
                    $addons[$fallback->code] = $fallback;
                }
            }
        }

        return collect(array_values($addons));
    }

    /**
     * @param  list<string>  $statuses
     * @return list<string>
     */
    private function addonCodesFromSubscription(
        Company $company,
        array $statuses,
        bool $requireActivated = false,
    ): array {
        $today = $this->clock->now()->toDateString();

        $subscriptions = CompanySubscription::query()
            ->where('company_id', $company->id)
            ->whereIn('status', $statuses)
            ->when($requireActivated, fn ($q) => $q->whereNotNull('activated_at'))
            ->when(
                $statuses === ['active'] && ! $requireActivated,
                fn ($q) => $q->where(fn ($sub) => $sub
                    ->whereNull('paid_through_date')
                    ->orWhereDate('paid_through_date', '>=', $today)),
            )
            ->whereNull('deleted_at')
            ->with(['items.addon'])
            ->orderByDesc('activated_at')
            ->orderByDesc('created_at')
            ->get();

        if ($subscriptions->isEmpty()) {
            return [];
        }

        $codes = [];
        foreach ($subscriptions as $subscription) {
            foreach ($subscription->items as $item) {
                if ($item->item_type !== 'addon' && $item->addon_id === null) {
                    continue;
                }
                $code = $item->code !== ''
                    ? $item->code
                    : ($item->addon !== null ? $item->addon->code : '');
                if ($code !== '') {
                    $codes[$code] = $code;
                }
            }
        }

        return array_values($codes);
    }

    /**
     * @param  array<string, SubscriptionModule>  $modules
     * @return list<SubscriptionModule>
     */
    private function orderModules(array $modules): array
    {
        $ordered = [];
        foreach (SubscriptionModule::cases() as $module) {
            if (isset($modules[$module->value])) {
                $ordered[] = $module;
            }
        }

        return $ordered;
    }

    /**
     * @param  array{
     *     status: SubscriptionLifecycleStatus,
     *     branch_mutations_allowed: bool,
     *     has_activated_paid_contract: bool,
     *     ...
     * }  $decision
     */
    private function trialGrantsCoreModules(Company $company, array $decision): bool
    {
        if (! $decision['branch_mutations_allowed']) {
            return false;
        }

        if (! $this->hasActiveTrial($company)) {
            return false;
        }

        // Paid conversion is permanent: historical trial rows must not restore access.
        if ($decision['has_activated_paid_contract']
            || in_array($decision['status'], [
                SubscriptionLifecycleStatus::Active,
                SubscriptionLifecycleStatus::PaidGrace,
            ], true)) {
            return false;
        }

        // Trial status, or draft/pending_payment kept open by an active first-company trial.
        return in_array($decision['status'], [
            SubscriptionLifecycleStatus::Trial,
            SubscriptionLifecycleStatus::Draft,
            SubscriptionLifecycleStatus::PendingPayment,
        ], true);
    }

    private function hasActiveTrial(Company $company): bool
    {
        $trial = CompanySubscriptionTrial::query()->where('company_id', $company->id)->first();
        if ($trial === null) {
            return false;
        }

        $ends = CarbonImmutable::parse($trial->ends_at)->timezone(config('subscription.timezone', 'UTC'));

        return $this->clock->now()->lessThanOrEqualTo($ends);
    }

    /**
     * Modules granted by an active trial — authoritative source is the linked CRM Lead.
     *
     * @return array<string, SubscriptionModule>
     */
    private function modulesFromActiveTrial(Company $company): array
    {
        if (! $this->hasActiveTrial($company)) {
            return [];
        }

        return $this->moduleMapFromCodes(
            app(LeadTrialEntitlementSyncService::class)->resolveActiveTrialModuleCodes($company)
        );
    }

    /**
     * Historical / stored trial modules (last synchronized snapshot).
     * Does not re-expand legacy null to all modules.
     *
     * @return array<string, SubscriptionModule>
     */
    private function modulesFromTrialRecord(Company $company): array
    {
        $trial = CompanySubscriptionTrial::query()->where('company_id', $company->id)->first();
        if ($trial === null) {
            return [];
        }

        // Active trials prefer the live Lead selection.
        if ($this->hasActiveTrial($company)) {
            return $this->modulesFromActiveTrial($company);
        }

        $raw = $trial->trialed_modules;
        if ($raw === null || $raw === []) {
            return [];
        }

        return $this->moduleMapFromCodes($raw);
    }

    /**
     * @param  list<string>|array<int, mixed>  $codes
     * @return array<string, SubscriptionModule>
     */
    private function moduleMapFromCodes(array $codes): array
    {
        $modules = [];
        foreach ($codes as $code) {
            $module = SubscriptionModule::tryFrom(strtolower(trim((string) $code)));
            if ($module !== null) {
                $modules[$module->value] = $module;
            }
        }

        return $modules;
    }

    /**
     * Feature add-ons unlocked during an active first-company trial for the
     * approved parent modules only. Independent add-ons (e.g. accounting) follow
     * the existing trial policy without inventing new commercial benefits.
     *
     * @param  list<string>  $moduleCodes
     * @return list<string>
     */
    private function trialFeatureAddonCodesForModules(array $moduleCodes): array
    {
        if ($moduleCodes === []) {
            $independent = [];
            if ((new LifecyclePolicyService)->trialIncludeAccounting()) {
                $independent[] = 'accounting';
            }

            return $independent;
        }

        $filtered = [];
        foreach ($this->trialFeatureAddonCatalog() as $code => $parents) {
            if ($parents === []) {
                $filtered[] = $code;

                continue;
            }

            if (array_intersect($parents, $moduleCodes) !== []) {
                $filtered[] = $code;
            }
        }

        return $filtered;
    }

    /**
     * Catalogue of trial feature add-ons keyed by code with required parent modules.
     * Mirrors SubscriptionCatalogueSeeder parent bindings — do not invent extras.
     *
     * @return array<string, list<string>>
     */
    private function trialFeatureAddonCatalog(): array
    {
        $catalog = [
            'lorry_hire_voucher' => ['broker'],
            'invoice' => ['broker'],
            'advanced_expense' => ['ownfleet'],
            'vehicle_documents' => ['ownfleet'],
            'tyre' => ['ownfleet'],
            'battery' => ['ownfleet'],
            'vehicle_maintenance' => ['ownfleet'],
            'spare_parts_store' => ['ownfleet'],
            'workshop_job_cards' => ['ownfleet'],
            'challan_main_challan' => ['partload'],
            'inward_dr' => ['partload'],
        ];

        if ((new LifecyclePolicyService)->trialIncludeAccounting()) {
            $catalog['accounting'] = [];
        }

        return $catalog;
    }
}
