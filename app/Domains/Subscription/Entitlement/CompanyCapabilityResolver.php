<?php

namespace App\Domains\Subscription\Entitlement;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionLifecycleStatus;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\AccountingVoucher;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanySubscriptionTrial;
use App\Models\User;
use App\Support\Cache\RequestScopedMemo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Single authoritative per-Company capability matrix.
 * Never resolves entitlements Owner-wide when an Owner holds multiple Companies.
 */
final class CompanyCapabilityResolver
{
    private readonly CoreModuleEntitlementResolver $modules;

    private readonly SubscriptionEntitlementGate $gate;

    private readonly SubscriptionClock $clock;

    public function __construct(
        ?CoreModuleEntitlementResolver $modules = null,
        ?SubscriptionEntitlementGate $gate = null,
        ?SubscriptionClock $clock = null,
    ) {
        $this->modules = $modules ?? app(CoreModuleEntitlementResolver::class);
        $this->gate = $gate ?? app(SubscriptionEntitlementGate::class);
        $this->clock = $clock ?? app(SubscriptionClock::class);
    }

    public static function invalidate(Company|string $company): void
    {
        $companyId = $company instanceof Company ? $company->id : $company;
        $versionKey = self::versionCacheKey($companyId);
        $current = (int) Cache::get($versionKey, 1);
        Cache::forever($versionKey, $current + 1);
        app(RequestScopedMemo::class)->forgetByPrefix(self::memoKeyPrefix($companyId));
    }

    /**
     * @return array{
     *     company_id: string,
     *     lifecycle_status: string,
     *     mutations_allowed: bool,
     *     historical_view_allowed: bool,
     *     is_read_only_grace_or_restricted: bool,
     *     active_modules: list<string>,
     *     historical_modules: list<string>,
     *     capabilities: array<string, array{read: bool, mutate: bool}>
     * }
     */
    public function resolve(Company $company): array
    {
        $dayKey = $this->clock->now()->toDateString();
        $memoKey = self::memoKeyPrefix($company->id).$dayKey;
        $entry = $this->memoizedResolution($company, $memoKey, $dayKey);

        $cached = $entry['resolution'];
        $trialEndsTs = $cached['trial_ends_at_ts'] ?? null;
        if ($cached['payload']['lifecycle_status'] === SubscriptionLifecycleStatus::Trial->value
            && $trialEndsTs !== null
            && $this->clock->now()->getTimestamp() > $trialEndsTs
        ) {
            Cache::forget($entry['cache_key']);
            app(RequestScopedMemo::class)->forget($memoKey);
            $cached = $this->memoizedResolution($company, $memoKey, $dayKey)['resolution'];
        }

        return $cached['payload'];
    }

    /**
     * @return array{
     *     cache_key: string,
     *     resolution: array{
     *         payload: array{
     *             company_id: string,
     *             lifecycle_status: string,
     *             mutations_allowed: bool,
     *             historical_view_allowed: bool,
     *             is_read_only_grace_or_restricted: bool,
     *             active_modules: list<string>,
     *             historical_modules: list<string>,
     *             capabilities: array<string, array{read: bool, mutate: bool}>
     *         },
     *         trial_ends_at_ts: int|null
     *     }
     * }
     */
    private function memoizedResolution(Company $company, string $memoKey, string $dayKey): array
    {
        return app(RequestScopedMemo::class)->remember($memoKey, function () use ($company, $dayKey): array {
            $version = (int) Cache::get(self::versionCacheKey($company->id), 1);
            $cacheKey = "company_capabilities:{$company->id}:v{$version}:{$dayKey}";

            /** @var array{payload: array{
             *     company_id: string,
             *     lifecycle_status: string,
             *     mutations_allowed: bool,
             *     historical_view_allowed: bool,
             *     is_read_only_grace_or_restricted: bool,
             *     active_modules: list<string>,
             *     historical_modules: list<string>,
             *     capabilities: array<string, array{read: bool, mutate: bool}>
             * }, trial_ends_at_ts: int|null} $resolution */
            $resolution = Cache::remember($cacheKey, now()->addMinutes(5), fn (): array => $this->buildCachedResolution($company));

            return ['cache_key' => $cacheKey, 'resolution' => $resolution];
        });
    }

    /**
     * @return array{
     *     payload: array{
     *         company_id: string,
     *         lifecycle_status: string,
     *         mutations_allowed: bool,
     *         historical_view_allowed: bool,
     *         is_read_only_grace_or_restricted: bool,
     *         active_modules: list<string>,
     *         historical_modules: list<string>,
     *         capabilities: array<string, array{read: bool, mutate: bool}>
     *     },
     *     trial_ends_at_ts: int|null
     * }
     */
    private function buildCachedResolution(Company $company): array
    {
        $decision = $this->gate->evaluate($company);
        $activeModules = $this->modules->entitledModules($company);
        $historicalModules = $this->modules->historicalModules($company);
        $activeAddons = $this->modules->activeAddonCodes($company);
        $historicalAddons = $this->modules->historicalAddonCodes($company);

        $activeSet = array_fill_keys(array_map(fn (SubscriptionModule $m): string => $m->value, $activeModules), true);
        $historicalSet = array_fill_keys(array_map(fn (SubscriptionModule $m): string => $m->value, $historicalModules), true);

        $mutationsAllowed = $decision['branch_mutations_allowed'];
        $historicalViewAllowed = $decision['branch_view_allowed'];

        $hasBroker = isset($activeSet[SubscriptionModule::Broker->value]);
        $hasOwnFleet = isset($activeSet[SubscriptionModule::OwnFleet->value]);
        $hasPartload = isset($activeSet[SubscriptionModule::Partload->value]);

        $hasBrokerRead = $historicalViewAllowed && isset($historicalSet[SubscriptionModule::Broker->value]);
        $hasOwnFleetRead = $historicalViewAllowed && isset($historicalSet[SubscriptionModule::OwnFleet->value]);
        $hasPartloadRead = $historicalViewAllowed && isset($historicalSet[SubscriptionModule::Partload->value]);

        $hasAnyCore = $hasBroker || $hasOwnFleet || $hasPartload;
        $hasAnyCoreRead = $hasBrokerRead || $hasOwnFleetRead || $hasPartloadRead;

        $hasAccounting = $mutationsAllowed && in_array('accounting', $activeAddons, true);
        $hasAccountingRead = $historicalViewAllowed && (
            in_array('accounting', $historicalAddons, true)
            || $this->hasHistoricalAccountingVouchers($company)
        );

        // Broker feature add-ons (separately priced — never implied by Broker module alone).
        $hasLorryHireVoucher = $mutationsAllowed && $hasBroker && in_array('lorry_hire_voucher', $activeAddons, true);
        $hasLorryHireVoucherRead = $hasBrokerRead && (in_array('lorry_hire_voucher', $historicalAddons, true) || $hasLorryHireVoucher);

        $hasBrokerInvoiceAddon = $mutationsAllowed && $hasBroker && in_array('invoice', $activeAddons, true);
        $hasBrokerInvoiceAddonRead = $hasBrokerRead && (in_array('invoice', $historicalAddons, true) || $hasBrokerInvoiceAddon);

        // Partload feature add-ons.
        $hasChallanAddon = $mutationsAllowed && $hasPartload && in_array('challan_main_challan', $activeAddons, true);
        $hasChallanAddonRead = $hasPartloadRead && (in_array('challan_main_challan', $historicalAddons, true) || $hasChallanAddon);

        $hasInwardDrAddon = $mutationsAllowed && $hasPartload && in_array('inward_dr', $activeAddons, true);
        $hasInwardDrAddonRead = $hasPartloadRead && (in_array('inward_dr', $historicalAddons, true) || $hasInwardDrAddon);

        // OwnFleet Phase 10 fleet-asset add-ons.
        $hasVehicleDocuments = $mutationsAllowed && $hasOwnFleet && in_array('vehicle_documents', $activeAddons, true);
        $hasVehicleDocumentsRead = $hasOwnFleetRead && (in_array('vehicle_documents', $historicalAddons, true) || $hasVehicleDocuments);

        $hasTyres = $mutationsAllowed && $hasOwnFleet && in_array('tyre', $activeAddons, true);
        $hasTyresRead = $hasOwnFleetRead && (in_array('tyre', $historicalAddons, true) || $hasTyres);

        $hasBatteries = $mutationsAllowed && $hasOwnFleet && in_array('battery', $activeAddons, true);
        $hasBatteriesRead = $hasOwnFleetRead && (in_array('battery', $historicalAddons, true) || $hasBatteries);

        $hasMaintenance = $mutationsAllowed && $hasOwnFleet && in_array('vehicle_maintenance', $activeAddons, true);
        $hasMaintenanceRead = $hasOwnFleetRead && (in_array('vehicle_maintenance', $historicalAddons, true) || $hasMaintenance);

        $hasInventory = $mutationsAllowed && $hasOwnFleet && in_array('spare_parts_store', $activeAddons, true);
        $hasInventoryRead = $hasOwnFleetRead && (in_array('spare_parts_store', $historicalAddons, true) || $hasInventory);

        $hasWorkshopJobCards = $mutationsAllowed && $hasOwnFleet && in_array('workshop_job_cards', $activeAddons, true);
        $hasWorkshopJobCardsRead = $hasOwnFleetRead && (in_array('workshop_job_cards', $historicalAddons, true) || $hasWorkshopJobCards);

        // Module-scoped invoicing: Broker requires the invoice add-on; OwnFleet/Partload include base invoicing.
        $hasBrokerInvoices = $hasBrokerInvoiceAddon;
        $hasBrokerInvoicesRead = $hasBrokerInvoiceAddonRead;
        $hasOwnFleetInvoices = $mutationsAllowed && $hasOwnFleet;
        $hasOwnFleetInvoicesRead = $hasOwnFleetRead;
        $hasPartloadInvoices = $mutationsAllowed && $hasPartload;
        $hasPartloadInvoicesRead = $hasPartloadRead;
        $hasAnyCustomerInvoices = $hasBrokerInvoices || $hasOwnFleetInvoices || $hasPartloadInvoices;
        $hasAnyCustomerInvoicesRead = $hasBrokerInvoicesRead || $hasOwnFleetInvoicesRead || $hasPartloadInvoicesRead;

        $isReadOnlyLifecycle = in_array($decision['status'], [
            SubscriptionLifecycleStatus::PaidGrace,
            SubscriptionLifecycleStatus::Restricted,
            SubscriptionLifecycleStatus::Cancelled,
        ], true);

        /** @var array<string, array{read: bool, mutate: bool}> $capabilities */
        $capabilities = [
            // Broker (base: LR/deliveries/linked; hire/voucher/invoice require purchased add-ons)
            CompanyCapabilities::BROKER_LR => ['read' => $hasBrokerRead, 'mutate' => $mutationsAllowed && $hasBroker],
            CompanyCapabilities::BROKER_LORRY_HIRE => ['read' => $hasLorryHireVoucherRead, 'mutate' => $hasLorryHireVoucher],
            CompanyCapabilities::BROKER_VOUCHERS => ['read' => $hasLorryHireVoucherRead, 'mutate' => $hasLorryHireVoucher],
            CompanyCapabilities::BROKER_DAILY_PAYMENTS => ['read' => $hasLorryHireVoucherRead, 'mutate' => $hasLorryHireVoucher],
            CompanyCapabilities::BROKER_DELIVERIES => ['read' => $hasBrokerRead, 'mutate' => $mutationsAllowed && $hasBroker],
            CompanyCapabilities::BROKER_LINKED_BILTIES => ['read' => $hasBrokerRead, 'mutate' => $mutationsAllowed && $hasBroker],
            CompanyCapabilities::BROKER_BOOK_BALANCE => ['read' => $hasLorryHireVoucherRead, 'mutate' => $hasLorryHireVoucher],
            CompanyCapabilities::BROKER_INVOICES => ['read' => $hasBrokerInvoicesRead, 'mutate' => $hasBrokerInvoices],

            // OwnFleet
            CompanyCapabilities::OWNFLEET_LR => ['read' => $hasOwnFleetRead, 'mutate' => $mutationsAllowed && $hasOwnFleet],
            CompanyCapabilities::OWNFLEET_TRIPS => ['read' => $hasOwnFleetRead, 'mutate' => $mutationsAllowed && $hasOwnFleet],
            CompanyCapabilities::OWNFLEET_TRIP_EXPENSES => ['read' => $hasOwnFleetRead, 'mutate' => $mutationsAllowed && $hasOwnFleet],
            CompanyCapabilities::OWNFLEET_DIESEL => ['read' => $hasOwnFleetRead, 'mutate' => $mutationsAllowed && $hasOwnFleet],
            CompanyCapabilities::OWNFLEET_INVOICES => ['read' => $hasOwnFleetInvoicesRead, 'mutate' => $hasOwnFleetInvoices],
            CompanyCapabilities::OWNFLEET_VEHICLE_DRIVERS => ['read' => $hasOwnFleetRead, 'mutate' => $mutationsAllowed && $hasOwnFleet],
            CompanyCapabilities::OWNFLEET_TRUCK_TYPES => ['read' => $hasOwnFleetRead, 'mutate' => $mutationsAllowed && $hasOwnFleet],
            CompanyCapabilities::OWNFLEET_TYRE_LAYOUTS => ['read' => $hasOwnFleetRead, 'mutate' => $mutationsAllowed && $hasOwnFleet],
            CompanyCapabilities::OWNFLEET_EXPENSE_CATEGORIES => ['read' => $hasOwnFleetRead, 'mutate' => $mutationsAllowed && $hasOwnFleet],
            CompanyCapabilities::OWNFLEET_GENERAL_EXPENSES => ['read' => $hasOwnFleetRead, 'mutate' => $mutationsAllowed && $hasOwnFleet],
            CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS => ['read' => $hasVehicleDocumentsRead, 'mutate' => $hasVehicleDocuments],
            CompanyCapabilities::OWNFLEET_TYRES => ['read' => $hasTyresRead, 'mutate' => $hasTyres],
            CompanyCapabilities::OWNFLEET_BATTERIES => ['read' => $hasBatteriesRead, 'mutate' => $hasBatteries],
            CompanyCapabilities::OWNFLEET_MAINTENANCE => ['read' => $hasMaintenanceRead, 'mutate' => $hasMaintenance],
            CompanyCapabilities::OWNFLEET_INVENTORY => ['read' => $hasInventoryRead, 'mutate' => $hasInventory],
            CompanyCapabilities::OWNFLEET_WORKSHOP_JOB_CARDS => ['read' => $hasWorkshopJobCardsRead, 'mutate' => $hasWorkshopJobCards],

            // Partload (base: LR/pipeline; challan/inward/DR require purchased add-ons)
            CompanyCapabilities::PARTLOAD_LR => ['read' => $hasPartloadRead, 'mutate' => $mutationsAllowed && $hasPartload],
            CompanyCapabilities::PARTLOAD_PENDING_LOADING => ['read' => $hasPartloadRead, 'mutate' => $mutationsAllowed && $hasPartload],
            CompanyCapabilities::PARTLOAD_IN_TRANSIT => ['read' => $hasPartloadRead, 'mutate' => $mutationsAllowed && $hasPartload],
            CompanyCapabilities::PARTLOAD_PENDING_DELIVERY => ['read' => $hasPartloadRead, 'mutate' => $mutationsAllowed && $hasPartload],
            CompanyCapabilities::PARTLOAD_CHALLANS => ['read' => $hasChallanAddonRead, 'mutate' => $hasChallanAddon],
            CompanyCapabilities::PARTLOAD_MAIN_CHALLANS => ['read' => $hasChallanAddonRead, 'mutate' => $hasChallanAddon],
            CompanyCapabilities::PARTLOAD_INWARDS => ['read' => $hasInwardDrAddonRead, 'mutate' => $hasInwardDrAddon],
            CompanyCapabilities::PARTLOAD_DELIVERY_RECEIPTS => ['read' => $hasInwardDrAddonRead, 'mutate' => $hasInwardDrAddon],
            CompanyCapabilities::PARTLOAD_INVOICES => ['read' => $hasPartloadInvoicesRead, 'mutate' => $hasPartloadInvoices],

            // Vehicle ownership
            CompanyCapabilities::VEHICLE_OWNERSHIP_OWN => ['read' => $hasOwnFleetRead, 'mutate' => $mutationsAllowed && $hasOwnFleet],
            CompanyCapabilities::VEHICLE_OWNERSHIP_MARKET => [
                'read' => $hasBrokerRead || $hasPartloadRead,
                'mutate' => $mutationsAllowed && ($hasBroker || $hasPartload),
            ],

            // Shared / Core / Accounting (Unified FTL Bilty belongs strictly to Broker & OwnFleet; Partload uses dedicated routes)
            CompanyCapabilities::LR_UNIFIED => [
                'read' => $hasBrokerRead || $hasOwnFleetRead,
                'mutate' => $mutationsAllowed && ($hasBroker || $hasOwnFleet),
            ],
            CompanyCapabilities::CUSTOMER_INVOICES => [
                'read' => $hasAnyCustomerInvoicesRead,
                'mutate' => $hasAnyCustomerInvoices,
            ],
            CompanyCapabilities::CUSTOMER_PAYMENTS => [
                'read' => $hasAnyCustomerInvoicesRead,
                'mutate' => $hasAnyCustomerInvoices,
            ],
            CompanyCapabilities::ENQUIRIES => ['read' => $hasAnyCoreRead, 'mutate' => $mutationsAllowed && $hasAnyCore],
            CompanyCapabilities::ACCOUNTING => ['read' => $hasAccountingRead, 'mutate' => $hasAccounting],

            // Shared Masters (accessible when company has historical/active branch panel view;
            // mutations obey subscription gate + module ownership rules)
            CompanyCapabilities::MASTERS_PARTIES => ['read' => $historicalViewAllowed, 'mutate' => $mutationsAllowed],
            CompanyCapabilities::MASTERS_PARTIES_DRIVER_ROLE => [
                'read' => $hasBrokerRead || $hasOwnFleetRead || $hasPartloadRead,
                'mutate' => $mutationsAllowed && ($hasBroker || $hasOwnFleet || $hasPartload),
            ],
            CompanyCapabilities::MASTERS_VEHICLES => ['read' => $hasAnyCoreRead, 'mutate' => $mutationsAllowed && $hasAnyCore],
            CompanyCapabilities::MASTERS_BANK_CASH => ['read' => $historicalViewAllowed, 'mutate' => $mutationsAllowed],
            CompanyCapabilities::MASTERS_STATIONS => ['read' => $historicalViewAllowed, 'mutate' => $mutationsAllowed],
            CompanyCapabilities::MASTERS_GOODS_TYPES => ['read' => $historicalViewAllowed, 'mutate' => $mutationsAllowed],
            CompanyCapabilities::MASTERS_PACKAGE_TYPES => ['read' => $historicalViewAllowed, 'mutate' => $mutationsAllowed],
            CompanyCapabilities::MASTERS_DOCUMENT_TYPES => ['read' => $historicalViewAllowed, 'mutate' => $mutationsAllowed],
            CompanyCapabilities::DOCUMENTS => ['read' => $historicalViewAllowed, 'mutate' => $mutationsAllowed],
            CompanyCapabilities::PLATFORM_SUPPORT => [
                'read' => $historicalViewAllowed,
                'mutate' => $decision['company_admin_active'],
            ],
        ];

        $trialEndsTs = null;
        if ($decision['status'] === SubscriptionLifecycleStatus::Trial) {
            $trialEndsAt = CompanySubscriptionTrial::query()->where('company_id', $company->id)->value('ends_at');
            if ($trialEndsAt !== null) {
                $trialEndsTs = CarbonImmutable::parse($trialEndsAt)->timezone(config('subscription.timezone', 'Asia/Kolkata'))->getTimestamp();
            }
        }

        return [
            'payload' => [
                'company_id' => $company->id,
                'lifecycle_status' => $decision['status']->value,
                'mutations_allowed' => $mutationsAllowed,
                'historical_view_allowed' => $historicalViewAllowed,
                'is_read_only_grace_or_restricted' => $isReadOnlyLifecycle,
                'active_modules' => array_keys($activeSet),
                'historical_modules' => array_keys($historicalSet),
                'capabilities' => $capabilities,
            ],
            'trial_ends_at_ts' => $trialEndsTs,
        ];
    }

    public function allowsRead(Company $company, string $capability): bool
    {
        $resolved = $this->resolve($company);

        return (bool) ($resolved['capabilities'][$capability]['read'] ?? false);
    }

    public function allowsMutate(Company $company, string $capability): bool
    {
        $resolved = $this->resolve($company);

        return (bool) ($resolved['capabilities'][$capability]['mutate'] ?? false);
    }

    /**
     * Allowed Vehicle ownership options for creation/mutation.
     *
     * @return list<VehicleOwnership>
     */
    public function allowedVehicleOwnerships(Company $company, bool $forMutation = true): array
    {
        $allowed = [];

        $check = fn (string $cap): bool => $forMutation
            ? $this->allowsMutate($company, $cap)
            : $this->allowsRead($company, $cap);

        if ($check(CompanyCapabilities::VEHICLE_OWNERSHIP_OWN)) {
            $allowed[] = VehicleOwnership::Own;
        }

        if ($check(CompanyCapabilities::VEHICLE_OWNERSHIP_MARKET)) {
            $allowed[] = VehicleOwnership::Market;
        }

        return $allowed;
    }

    public function allowsVehicleOwnership(
        Company $company,
        VehicleOwnership $ownership,
        bool $forMutation = true,
    ): bool {
        return in_array($ownership, $this->allowedVehicleOwnerships($company, $forMutation), true);
    }

    /**
     * Party roles selectable in Party Master / Quick Add for the Company's subscribed workflow.
     *
     * @return list<PartyRoleType>
     */
    public function allowedPartyRoles(Company $company): array
    {
        $roles = [
            PartyRoleType::Customer,
        ];

        $canTransporter = $this->allowsRead($company, CompanyCapabilities::BROKER_LR)
            || $this->allowsRead($company, CompanyCapabilities::PARTLOAD_LR)
            || $this->allowsRead($company, CompanyCapabilities::ENQUIRIES);
        if ($canTransporter) {
            $roles[] = PartyRoleType::Transporter;
        }

        if ($this->allowsRead($company, CompanyCapabilities::VEHICLE_OWNERSHIP_MARKET)) {
            $roles[] = PartyRoleType::TruckOwner;
        }

        if ($this->allowsRead($company, CompanyCapabilities::MASTERS_PARTIES_DRIVER_ROLE)) {
            $roles[] = PartyRoleType::Driver;
        }

        $roles[] = PartyRoleType::GeneralVendor;
        $roles[] = PartyRoleType::PumpVendor;

        return $roles;
    }

    public function denyMessage(Company $company, string $capability): string
    {
        $resolved = $this->resolve($company);

        if (! $company->isActive()) {
            return 'This Company is deactivated.';
        }

        $readAllowed = (bool) ($resolved['capabilities'][$capability]['read'] ?? false);
        if ($readAllowed && $resolved['is_read_only_grace_or_restricted']) {
            return $resolved['lifecycle_status'] === SubscriptionLifecycleStatus::PaidGrace->value
                ? 'This Company subscription is in a view-only grace period. Renew the subscription to continue creating or modifying records.'
                : 'This Company subscription has expired or is restricted. Renew the subscription to continue creating or modifying records.';
        }

        $module = CompanyCapabilities::moduleLabel($capability);
        $addon = CompanyCapabilities::requiredAddonLabel($capability);

        if ($resolved['lifecycle_status'] === SubscriptionLifecycleStatus::None->value) {
            return 'No active subscription covers this Company. Activate a subscription plan to continue.';
        }

        $activeModules = $resolved['active_modules'];
        $parentActive = match (true) {
            str_starts_with($capability, 'broker.') => in_array('broker', $activeModules, true),
            str_starts_with($capability, 'ownfleet.') => in_array('ownfleet', $activeModules, true),
            str_starts_with($capability, 'partload.') => in_array('partload', $activeModules, true),
            $capability === CompanyCapabilities::ACCOUNTING => true,
            default => false,
        };

        if ($addon !== null && $parentActive) {
            return "The {$addon} add-on is not included in this Company's subscription. Purchase the add-on to continue.";
        }

        if ($module !== 'this module') {
            return "{$module} is not included in this Company's subscription.";
        }

        return 'This feature is not included in this Company\'s subscription.';
    }

    /**
     * Navigation and feature visibility for the authenticated user within an active Branch Panel.
     * Intersects Company capability + RBAC permission + branch/company status.
     *
     * @return array<string, bool>
     */
    public function navigationForUser(
        User $user,
        Company $company,
        Branch $branch,
        PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        CompanyAccessService $access = new CompanyAccessService,
    ): array {
        $perm = fn (string $code): bool => $authorizer->allowsCustomer($user, $code, $company, $branch);

        $capRead = fn (string $cap): bool => $this->allowsRead($company, $cap);
        $capMutate = fn (string $cap): bool => $this->allowsMutate($company, $cap);

        $canBrokerLr = $capRead(CompanyCapabilities::BROKER_LR);
        $canOwnFleet = $capRead(CompanyCapabilities::OWNFLEET_LR);
        $canPartload = $capRead(CompanyCapabilities::PARTLOAD_LR);

        return [
            // Operations sidebar
            'bilty_register' => $capRead(CompanyCapabilities::LR_UNIFIED) && $perm(PermissionCodes::LR_VIEW),
            'quick_bilty_search' => $perm(PermissionCodes::LR_VIEW) && (
                $capRead(CompanyCapabilities::LR_UNIFIED) || $canPartload
            ),
            'create_bilty' => $capMutate(CompanyCapabilities::LR_UNIFIED) && $perm(PermissionCodes::LR_CREATE),
            'ownfleet_trips' => $capRead(CompanyCapabilities::OWNFLEET_TRIPS) && $perm(PermissionCodes::TRIP_VIEW),
            'general_expenses' => $capRead(CompanyCapabilities::OWNFLEET_GENERAL_EXPENSES) && $perm(PermissionCodes::GENERAL_EXPENSE_VIEW),
            'bulk_expense_upload' => $capRead(CompanyCapabilities::OWNFLEET_TRIP_EXPENSES) && $perm(PermissionCodes::TRIP_VIEW),
            'archived_trips' => ($capRead(CompanyCapabilities::OWNFLEET_TRIPS) && $perm(PermissionCodes::TRIP_VIEW))
                || ($capRead(CompanyCapabilities::BROKER_LR) && $perm(PermissionCodes::LR_VIEW))
                || ($canPartload && $perm(PermissionCodes::LR_VIEW)),
            'partload_bilties' => $canPartload && $perm(PermissionCodes::LR_VIEW),
            'partload_create_bilty' => $canPartload && $capMutate(CompanyCapabilities::PARTLOAD_LR) && $perm(PermissionCodes::LR_CREATE),
            'partload_inwards' => $capRead(CompanyCapabilities::PARTLOAD_INWARDS) && $perm(PermissionCodes::PARTLOAD_INWARD_VIEW),
            'partload_reports' => $canPartload && (
                $perm(PermissionCodes::LR_VIEW)
                || ($capRead(CompanyCapabilities::PARTLOAD_CHALLANS) && $perm(PermissionCodes::PARTLOAD_CHALLAN_VIEW))
                || ($capRead(CompanyCapabilities::PARTLOAD_DELIVERY_RECEIPTS) && $perm(PermissionCodes::PARTLOAD_DR_VIEW))
            ),
            'broker_lorry_hires' => $capRead(CompanyCapabilities::BROKER_LORRY_HIRE) && $perm(PermissionCodes::BROKER_LORRY_HIRE_VIEW),
            'broker_vouchers' => $capRead(CompanyCapabilities::BROKER_VOUCHERS) && $perm(PermissionCodes::BROKER_VOUCHER_VIEW),
            'broker_daily_payments' => $capRead(CompanyCapabilities::BROKER_DAILY_PAYMENTS) && $perm(PermissionCodes::BROKER_VOUCHER_VIEW),
            'broker_linked_bilties' => $capRead(CompanyCapabilities::BROKER_LINKED_BILTIES) && $perm(PermissionCodes::BROKER_LINKED_BILTY_VIEW),
            'broker_transporter_balances' => $capRead(CompanyCapabilities::BROKER_BOOK_BALANCE) && $perm(PermissionCodes::BROKER_BOOK_BALANCE_VIEW),
            'broker_reports' => $canBrokerLr && (
                $perm(PermissionCodes::LR_VIEW)
                || ($capRead(CompanyCapabilities::BROKER_LORRY_HIRE) && $perm(PermissionCodes::BROKER_LORRY_HIRE_VIEW))
                || ($capRead(CompanyCapabilities::BROKER_VOUCHERS) && $perm(PermissionCodes::BROKER_VOUCHER_VIEW))
                || ($capRead(CompanyCapabilities::BROKER_INVOICES) && $perm(PermissionCodes::BROKER_INVOICE_VIEW))
            ),
            'customer_invoices' => $capRead(CompanyCapabilities::CUSTOMER_INVOICES)
                && (($canOwnFleet && $perm(PermissionCodes::INVOICE_VIEW))
                    || ($capRead(CompanyCapabilities::BROKER_INVOICES) && $perm(PermissionCodes::BROKER_INVOICE_VIEW))
                    || ($canPartload && ($perm(PermissionCodes::INVOICE_VIEW) || $perm(PermissionCodes::PARTLOAD_DR_VIEW)))),
            'customer_payments' => $capRead(CompanyCapabilities::CUSTOMER_PAYMENTS)
                && (($canOwnFleet && $perm(PermissionCodes::PAYMENT_VIEW))
                    || ($capRead(CompanyCapabilities::BROKER_INVOICES) && $perm(PermissionCodes::BROKER_INVOICE_VIEW))
                    || ($canPartload && ($perm(PermissionCodes::PAYMENT_VIEW) || $perm(PermissionCodes::PARTLOAD_DR_VIEW)))),
            'enquiries' => $capRead(CompanyCapabilities::ENQUIRIES) && $perm(PermissionCodes::ENQUIRY_VIEW),
            'support' => $capRead(CompanyCapabilities::PLATFORM_SUPPORT) && $perm(PermissionCodes::SUPPORT_VIEW),
            'ownfleet_vehicle_drivers' => $capRead(CompanyCapabilities::OWNFLEET_VEHICLE_DRIVERS)
                && ($perm(PermissionCodes::TRIP_VIEW) || $perm(PermissionCodes::PLATFORM_VIEW)),
            'partload_pending_loading' => $canPartload && $perm(PermissionCodes::LR_VIEW),
            'partload_loading_reports' => $capRead(CompanyCapabilities::PARTLOAD_CHALLANS) && $perm(PermissionCodes::PARTLOAD_CHALLAN_VIEW),
            'partload_in_transit' => $capRead(CompanyCapabilities::PARTLOAD_CHALLANS) && $perm(PermissionCodes::PARTLOAD_CHALLAN_VIEW),
            'partload_pending_delivery' => $capRead(CompanyCapabilities::PARTLOAD_INWARDS) && $perm(PermissionCodes::PARTLOAD_INWARD_VIEW),
            'partload_delivery_receipts' => $capRead(CompanyCapabilities::PARTLOAD_DELIVERY_RECEIPTS) && $perm(PermissionCodes::PARTLOAD_DR_VIEW),
            'partload_challans' => $capRead(CompanyCapabilities::PARTLOAD_CHALLANS) && $perm(PermissionCodes::PARTLOAD_CHALLAN_VIEW),
            'partload_main_challans' => $capRead(CompanyCapabilities::PARTLOAD_MAIN_CHALLANS) && $perm(PermissionCodes::PARTLOAD_CHALLAN_VIEW),
            'partload_invoices' => $canPartload
                && $capRead(CompanyCapabilities::PARTLOAD_INVOICES)
                && $perm(PermissionCodes::INVOICE_VIEW),
            'accounting' => $capRead(CompanyCapabilities::ACCOUNTING)
                && $perm(PermissionCodes::BRANCH_ACCOUNTING_VIEW)
                && $perm(PermissionCodes::PLATFORM_VIEW_FREIGHT),
            'accounting_financial' => $capRead(CompanyCapabilities::ACCOUNTING)
                && $perm(PermissionCodes::BRANCH_ACCOUNTING_REPORT_VIEW)
                && $perm(PermissionCodes::BRANCH_ACCOUNTING_VIEW_FINANCIAL)
                && $perm(PermissionCodes::PLATFORM_VIEW_FREIGHT),
            'accounting_tally_export' => $capRead(CompanyCapabilities::ACCOUNTING)
                && $perm(PermissionCodes::BRANCH_ACCOUNTING_TALLY_EXPORT)
                && $perm(PermissionCodes::PLATFORM_VIEW_FREIGHT),

            // Masters sidebar
            'masters_parties' => $capRead(CompanyCapabilities::MASTERS_PARTIES) && $perm(PermissionCodes::PLATFORM_VIEW),
            'masters_drivers' => $capRead(CompanyCapabilities::MASTERS_PARTIES_DRIVER_ROLE)
                && $capRead(CompanyCapabilities::MASTERS_PARTIES)
                && $perm(PermissionCodes::PLATFORM_VIEW),
            'masters_vehicles' => $capRead(CompanyCapabilities::MASTERS_VEHICLES) && $perm(PermissionCodes::PLATFORM_VIEW),
            'masters_vehicle_drivers' => $capRead(CompanyCapabilities::OWNFLEET_VEHICLE_DRIVERS) && $perm(PermissionCodes::PLATFORM_VIEW),
            'masters_bank_cash' => $capRead(CompanyCapabilities::MASTERS_BANK_CASH) && $perm(PermissionCodes::PLATFORM_VIEW),
            'masters_stations' => $capRead(CompanyCapabilities::MASTERS_STATIONS) && $perm(PermissionCodes::PLATFORM_VIEW),
            'masters_goods_types' => $capRead(CompanyCapabilities::MASTERS_GOODS_TYPES) && $perm(PermissionCodes::PLATFORM_VIEW),
            'masters_truck_types' => $capRead(CompanyCapabilities::OWNFLEET_TRUCK_TYPES) && $perm(PermissionCodes::PLATFORM_VIEW),
            'masters_tyre_layouts' => $capRead(CompanyCapabilities::OWNFLEET_TYRE_LAYOUTS) && $perm(PermissionCodes::PLATFORM_VIEW),
            'masters_document_types' => $capRead(CompanyCapabilities::MASTERS_DOCUMENT_TYPES) && $perm(PermissionCodes::PLATFORM_VIEW),
            'masters_expense_categories' => $capRead(CompanyCapabilities::OWNFLEET_EXPENSE_CATEGORIES) && $perm(PermissionCodes::PLATFORM_VIEW),
            'masters_package_types' => $capRead(CompanyCapabilities::MASTERS_PACKAGE_TYPES) && $perm(PermissionCodes::PLATFORM_VIEW),

            // Phase 10 OwnFleet Assets, Maintenance, Workshop & Inventory navigation
            'fleet_documents' => $capRead(CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS) && $perm(PermissionCodes::FLEET_DOCUMENT_VIEW),
            'fleet_tyres' => $capRead(CompanyCapabilities::OWNFLEET_TYRES) && $perm(PermissionCodes::FLEET_TYRE_VIEW),
            'fleet_batteries' => $capRead(CompanyCapabilities::OWNFLEET_BATTERIES) && $perm(PermissionCodes::FLEET_BATTERY_VIEW),
            'fleet_asset_history' => (
                $capRead(CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS)
                || $capRead(CompanyCapabilities::OWNFLEET_TYRES)
                || $capRead(CompanyCapabilities::OWNFLEET_BATTERIES)
                || $capRead(CompanyCapabilities::OWNFLEET_MAINTENANCE)
            ) && (
                $perm(PermissionCodes::FLEET_DOCUMENT_VIEW)
                || $perm(PermissionCodes::FLEET_TYRE_VIEW)
                || $perm(PermissionCodes::FLEET_BATTERY_VIEW)
                || $perm(PermissionCodes::FLEET_MAINTENANCE_VIEW)
            ),
            'fleet_maintenance' => $capRead(CompanyCapabilities::OWNFLEET_MAINTENANCE) && $perm(PermissionCodes::FLEET_MAINTENANCE_VIEW),
            'fleet_service_schedules' => $capRead(CompanyCapabilities::OWNFLEET_MAINTENANCE) && $perm(PermissionCodes::FLEET_MAINTENANCE_VIEW),
            'fleet_job_cards' => $capRead(CompanyCapabilities::OWNFLEET_WORKSHOP_JOB_CARDS)
                && ($perm(PermissionCodes::FLEET_MAINTENANCE_VIEW) || $perm(PermissionCodes::FLEET_JOB_CARD_CREATE) || $perm(PermissionCodes::FLEET_JOB_CARD_MANAGE)),
            'fleet_workshops' => ($capRead(CompanyCapabilities::OWNFLEET_WORKSHOP_JOB_CARDS) || $capRead(CompanyCapabilities::OWNFLEET_MAINTENANCE))
                && ($perm(PermissionCodes::FLEET_MAINTENANCE_VIEW) || $perm(PermissionCodes::FLEET_JOB_CARD_MANAGE)),
            'fleet_spare_parts' => $capRead(CompanyCapabilities::OWNFLEET_INVENTORY) && $perm(PermissionCodes::FLEET_INVENTORY_VIEW),
            'fleet_stores' => $capRead(CompanyCapabilities::OWNFLEET_INVENTORY) && $perm(PermissionCodes::FLEET_INVENTORY_VIEW),
            'fleet_purchases' => $capRead(CompanyCapabilities::OWNFLEET_INVENTORY)
                && ($perm(PermissionCodes::FLEET_INVENTORY_VIEW) || $perm(PermissionCodes::FLEET_INVENTORY_PURCHASE)),
            'fleet_stock_register' => $capRead(CompanyCapabilities::OWNFLEET_INVENTORY) && $perm(PermissionCodes::FLEET_INVENTORY_VIEW),
            'fleet_stock_transfers' => $capRead(CompanyCapabilities::OWNFLEET_INVENTORY)
                && ($perm(PermissionCodes::FLEET_INVENTORY_VIEW) || $perm(PermissionCodes::FLEET_INVENTORY_TRANSFER)),
            'fleet_stock_adjustments' => $capRead(CompanyCapabilities::OWNFLEET_INVENTORY)
                && ($perm(PermissionCodes::FLEET_INVENTORY_VIEW) || $perm(PermissionCodes::FLEET_INVENTORY_ADJUST)),
            'fleet_reports' => (
                $capRead(CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS)
                || $capRead(CompanyCapabilities::OWNFLEET_TYRES)
                || $capRead(CompanyCapabilities::OWNFLEET_BATTERIES)
                || $capRead(CompanyCapabilities::OWNFLEET_MAINTENANCE)
                || $capRead(CompanyCapabilities::OWNFLEET_INVENTORY)
            ) && $perm(PermissionCodes::FLEET_REPORT_VIEW),
            'ownfleet_reports' => $capRead(CompanyCapabilities::OWNFLEET_TRIPS) && $perm(PermissionCodes::REPORTS_VIEW),
            'fleet_report_documents' => $capRead(CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS) && $perm(PermissionCodes::FLEET_REPORT_VIEW),
            'fleet_report_tyres' => $capRead(CompanyCapabilities::OWNFLEET_TYRES) && $perm(PermissionCodes::FLEET_REPORT_VIEW),
            'fleet_report_batteries' => $capRead(CompanyCapabilities::OWNFLEET_BATTERIES) && $perm(PermissionCodes::FLEET_REPORT_VIEW),
            'fleet_report_maintenance' => ($capRead(CompanyCapabilities::OWNFLEET_MAINTENANCE) || $capRead(CompanyCapabilities::OWNFLEET_WORKSHOP_JOB_CARDS))
                && $perm(PermissionCodes::FLEET_REPORT_VIEW),
            'fleet_report_vehicle_costs' => $capRead(CompanyCapabilities::OWNFLEET_LR)
                && $perm(PermissionCodes::FLEET_REPORT_VIEW)
                && $perm(PermissionCodes::FLEET_EXPENSE_VIEW)
                && $perm(PermissionCodes::PLATFORM_VIEW_FREIGHT),
            'fleet_report_inventory' => $capRead(CompanyCapabilities::OWNFLEET_INVENTORY) && $perm(PermissionCodes::FLEET_REPORT_VIEW),
        ];
    }

    private function hasHistoricalAccountingVouchers(Company $company): bool
    {
        return AccountingVoucher::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->exists();
    }

    private static function versionCacheKey(string $companyId): string
    {
        return "company_capabilities:ver:{$companyId}";
    }

    private static function memoKeyPrefix(string $companyId): string
    {
        return "company_capabilities:memo:{$companyId}:";
    }
}
