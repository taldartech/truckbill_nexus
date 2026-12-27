<?php

declare(strict_types=1);

namespace App\Domains\Company;

use App\Domains\Accounting\Enums\AccountingVoucherStatus;
use App\Domains\Broker\Enums\LorryHireStatus;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Master\Party\PartyService;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleetAssets\Enums\BatteryStatus;
use App\Domains\OwnFleetAssets\Enums\ServiceScheduleStatus;
use App\Domains\OwnFleetAssets\Enums\TyreStatus;
use App\Domains\OwnFleetAssets\Enums\VehicleDocumentStatus;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\CompanySubscriptionTrial;
use App\Models\LorryHire;
use App\Models\User;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Count-only dashboard alerts from existing operational, fleet, and billing registers.
 */
final class DashboardAlertService
{
    public function __construct(
        private readonly DashboardAggregation $aggregation = new DashboardAggregation,
        private readonly CompanyCapabilityResolver $capabilities = new CompanyCapabilityResolver,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly PartyService $parties = new PartyService,
    ) {}

    /**
     * @param  list<string>  $companyIds
     * @param  list<string>  $contexts
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @param  array<string, bool>|null  $customBrokerByCompany
     * @return list<array{key: string, label: string, count: int, href: string|null, tone: string, group: string}>
     */
    public function forScope(
        array $companyIds,
        ?string $branchId,
        array $contexts,
        ?Company $company,
        ?Branch $branch,
        ?User $actor,
        bool $canViewInvoices,
        bool $maySeeFreight,
        bool $ownerPanel,
        bool $includeCustomBroker = false,
        ?array $companyWorkflows = null,
        ?array $customBrokerByCompany = null,
    ): array {
        if ($companyIds === [] || $actor === null) {
            return [];
        }

        $companies = Company::query()->whereIn('id', $companyIds)->whereNull('deleted_at')->get();
        if ($companies->isEmpty()) {
            return [];
        }

        $clockCompany = $company ?? $companies->first();
        $today = CompanyBusinessClock::today($clockCompany);
        $horizon = CompanyBusinessClock::now($clockCompany)->addDays(30)->toDateString();
        $ewayHorizon = CompanyBusinessClock::now($clockCompany)->addDays(2)->toDateString();
        $alerts = [];

        $canViewBilties = $this->allowsAny($actor, $companies, $branch, PermissionCodes::LR_VIEW);

        if (in_array(LrWorkflowContext::Broker->value, $contexts, true)) {
            $hireCompanies = $this->capableCompanyIds($companies, CompanyCapabilities::BROKER_LORRY_HIRE, $actor, $branch, PermissionCodes::BROKER_LORRY_HIRE_VIEW);
            if ($hireCompanies !== []) {
                $this->push($alerts, 'pending_lorry_hire', 'Pending Lorry Hire', $this->aggregation->pendingHireCount($hireCompanies, $branchId), $this->branchHref($branch, 'branch.lorry-receipts.index', [
                    'ownership' => 'market',
                    'status' => LrStatus::Pending->value,
                    'without_lorry_hire' => 1,
                ]), 'warning', 'operational');
            }

            if ($canViewBilties) {
                $this->push($alerts, 'pending_pod', 'Pending POD / Memo', $this->aggregation->pendingPodCount($companyIds, $branchId), $this->branchHref($branch, 'branch.lorry-receipts.index', [
                    'status' => LrStatus::Delivered->value,
                ]), 'warning', 'operational');
            }
        }

        if (in_array(LrWorkflowContext::OwnFleet->value, $contexts, true) && $this->allowsAny($actor, $companies, $branch, PermissionCodes::TRIP_VIEW)) {
            $running = DB::table('trips')
                ->whereIn('company_id', $companyIds)
                ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
                ->whereNull('deleted_at')
                ->where('status', TripStatus::InProgress->value)
                ->count();
            $this->push($alerts, 'trips_pending_closure', 'Running trips pending closure', $running, $this->branchHref($branch, 'branch.trips.index', [
                'status' => TripStatus::InProgress->value,
            ]), 'warning', 'operational');
        }

        if ($canViewInvoices) {
            $pendingInvoices = $this->aggregation->outstandingInvoiceCount(
                $companyIds,
                $branchId,
                $contexts,
                $includeCustomBroker,
                $companyWorkflows,
                $customBrokerByCompany,
            );
            $this->push($alerts, 'pending_invoices', 'Pending invoices', $pendingInvoices, $this->branchHref($branch, 'branch.invoices.index'), 'warning', 'operational');
        }

        if (in_array(LrWorkflowContext::Partload->value, $contexts, true)) {
            $pending = $this->aggregation->partloadPending($companyIds, $branchId);
            $this->push($alerts, 'pending_loading', 'Pending Partload loading', $pending['pending_loading'], $this->branchHref($branch, 'branch.partload.pending-loading.index'), 'warning', 'operational');
            $this->push($alerts, 'pending_forwarding', 'Pending forwarding', $pending['pending_forwarding'], $this->branchHref($branch, 'branch.partload.inwards.index'), 'warning', 'operational');
            $this->push($alerts, 'pending_deliveries', 'Pending deliveries', $pending['pending_deliveries'], $this->branchHref($branch, 'branch.partload.pending-delivery.index'), 'warning', 'operational');
        }

        $documentCompanies = $this->capableCompanyIds($companies, CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS, $actor, $branch, PermissionCodes::FLEET_DOCUMENT_VIEW);
        if ($documentCompanies !== []) {
            $docs = $this->scopeBranch(
                DB::table('vehicle_documents')
                    ->whereIn('company_id', $documentCompanies)
                    ->whereNull('deleted_at')
                    ->where('is_current', true)
                    ->whereNotNull('expiry_date'),
                $branchId,
            );
            $this->push($alerts, 'documents_expired', 'Expired vehicle documents', (clone $docs)->whereDate('expiry_date', '<', $today)->count(), $this->branchHref($branch, 'branch.fleet.documents.index', [
                'status' => VehicleDocumentStatus::Expired->value,
            ]), 'critical', 'fleet');
            $this->push($alerts, 'documents_expiring', 'Documents expiring soon', (clone $docs)->whereDate('expiry_date', '>=', $today)->whereDate('expiry_date', '<=', $horizon)->count(), $this->branchHref($branch, 'branch.fleet.documents.index', [
                'status' => VehicleDocumentStatus::ExpiringSoon->value,
            ]), 'warning', 'fleet');
        }

        $driverCompanies = $this->capableCompanyIds($companies, CompanyCapabilities::MASTERS_PARTIES_DRIVER_ROLE, $actor, $branch, PermissionCodes::MASTERS_VIEW);
        if ($driverCompanies !== []) {
            $licences = 0;
            foreach ($companies as $owned) {
                if (! in_array((string) $owned->id, $driverCompanies, true)) {
                    continue;
                }
                $licences += $this->parties->countDriversWithLicenceExpiringWithin($owned, 30);
            }
            $this->push($alerts, 'licences_expiring', 'Expiring driving licences', $licences, $this->branchHref($branch, 'branch.drivers.index', [
                'expiring_within_days' => 30,
            ]), 'warning', 'fleet');
        }

        if ($canViewBilties) {
            $eway = DB::table('lr_eway_bills')
                ->join('lorry_receipts', 'lorry_receipts.id', '=', 'lr_eway_bills.lorry_receipt_id')
                ->whereIn('lr_eway_bills.company_id', $companyIds)
                ->when($branchId !== null, fn ($query) => $query->where('lorry_receipts.branch_id', $branchId))
                ->whereNull('lr_eway_bills.deleted_at')
                ->whereNull('lorry_receipts.deleted_at')
                ->where('lorry_receipts.status', '!=', LrStatus::Cancelled->value)
                ->whereNotNull('lr_eway_bills.valid_until')
                ->whereDate('lr_eway_bills.valid_until', '<=', $ewayHorizon)
                ->count();
            $this->push($alerts, 'eway_expiring', 'Expiring E-Way Bills', $eway, $this->branchHref($branch, 'branch.lorry-receipts.index'), 'warning', 'fleet');
        }

        $maintenanceCompanies = $this->capableCompanyIds($companies, CompanyCapabilities::OWNFLEET_MAINTENANCE, $actor, $branch, PermissionCodes::FLEET_MAINTENANCE_VIEW);
        if ($maintenanceCompanies !== []) {
            $overdue = $this->scopeBranch(
                DB::table('vehicle_service_schedules')
                    ->whereIn('company_id', $maintenanceCompanies)
                    ->whereNull('deleted_at')
                    ->where('status', ServiceScheduleStatus::Overdue->value),
                $branchId,
            )->count();
            $this->push($alerts, 'maintenance_overdue', 'Overdue maintenance', $overdue, $this->branchHref($branch, 'branch.fleet.maintenance.index', [
                'status' => ServiceScheduleStatus::Overdue->value,
            ]), 'critical', 'fleet');
        }

        $tyreCompanies = $this->capableCompanyIds($companies, CompanyCapabilities::OWNFLEET_TYRES, $actor, $branch, PermissionCodes::FLEET_TYRE_VIEW);
        if ($tyreCompanies !== []) {
            $tyres = $this->scopeBranch(
                DB::table('tyres')
                    ->whereIn('company_id', $tyreCompanies)
                    ->whereNull('deleted_at')
                    ->whereNotIn('status', [TyreStatus::Scrapped->value, TyreStatus::Disposed->value])
                    ->whereNotNull('warranty_expiry_date')
                    ->whereDate('warranty_expiry_date', '<=', $horizon),
                $branchId,
            )->count();
            $this->push($alerts, 'tyre_replacement', 'Tyre replacement requirements', $tyres, $this->branchHref($branch, 'branch.fleet.tyres.index'), 'warning', 'fleet');
        }

        $batteryCompanies = $this->capableCompanyIds($companies, CompanyCapabilities::OWNFLEET_BATTERIES, $actor, $branch, PermissionCodes::FLEET_BATTERY_VIEW);
        if ($batteryCompanies !== []) {
            $batteries = $this->scopeBranch(
                DB::table('batteries')
                    ->whereIn('company_id', $batteryCompanies)
                    ->whereNull('deleted_at')
                    ->whereNotIn('status', [BatteryStatus::Disposed->value, BatteryStatus::Scrapped->value])
                    ->whereNotNull('warranty_expiry_date')
                    ->whereDate('warranty_expiry_date', '<=', $horizon),
                $branchId,
            )->count();
            $this->push($alerts, 'battery_replacement', 'Battery replacement requirements', $batteries, $this->branchHref($branch, 'branch.fleet.batteries.index'), 'warning', 'fleet');
        }

        $inventoryCompanies = $this->capableCompanyIds($companies, CompanyCapabilities::OWNFLEET_INVENTORY, $actor, $branch, PermissionCodes::FLEET_INVENTORY_VIEW);
        if ($inventoryCompanies !== []) {
            $lowStock = DB::table('store_stock_balances')
                ->join('spare_parts', 'spare_parts.id', '=', 'store_stock_balances.spare_part_id')
                ->join('fleet_stores', 'fleet_stores.id', '=', 'store_stock_balances.store_id')
                ->whereIn('store_stock_balances.company_id', $inventoryCompanies)
                ->whereNull('spare_parts.deleted_at')
                ->whereNull('fleet_stores.deleted_at')
                ->when($branchId !== null, function ($query) use ($branchId): void {
                    $query->where(function ($inner) use ($branchId): void {
                        $inner->whereNull('fleet_stores.branch_id')->orWhere('fleet_stores.branch_id', $branchId);
                    });
                })
                ->where('spare_parts.reorder_level', '>', 0)
                ->whereColumn('store_stock_balances.physical_qty', '<=', 'spare_parts.reorder_level')
                ->count();
            $this->push($alerts, 'low_stock', 'Low inventory stock', $lowStock, $this->branchHref($branch, 'branch.fleet.stores.index'), 'warning', 'fleet');
        }

        if ($canViewInvoices && $maySeeFreight) {
            $overdue = $this->aggregation->overdueInvoiceCount(
                $companyIds,
                $branchId,
                $contexts,
                $includeCustomBroker,
                $today,
                $companyWorkflows,
                $customBrokerByCompany,
            );
            $this->push($alerts, 'overdue_payments', 'Overdue customer payments', $overdue, $this->branchHref($branch, 'branch.invoices.index'), 'critical', 'financial');
        }

        if ($maySeeFreight) {
            $hireCompanies = $this->capableCompanyIds($companies, CompanyCapabilities::BROKER_LORRY_HIRE, $actor, $branch, PermissionCodes::BROKER_LORRY_HIRE_VIEW);
            if ($hireCompanies !== []) {
                $outstandingHires = LorryHire::query()
                    ->whereIn('company_id', $hireCompanies)
                    ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
                    ->whereNull('deleted_at')
                    ->where('status', '!=', LorryHireStatus::Cancelled->value)
                    ->where('outstanding_amount', '>', 0)
                    ->count();
                $this->push($alerts, 'transporter_payments', 'Outstanding transporter payments', $outstandingHires, $this->branchHref($branch, 'branch.broker.lorry-hires.index', [
                    'status' => 'open',
                ]), 'warning', 'financial');
            }
        }

        $accountingCompanies = $this->capableCompanyIds($companies, CompanyCapabilities::ACCOUNTING, $actor, $branch, PermissionCodes::BRANCH_ACCOUNTING_VIEW);
        $canSeeAccountingApprovals = $accountingCompanies !== [] && (
            $branch === null
            || ($company !== null && (int) $actor->id === (int) $company->owner_user_id)
            || ($company !== null && $this->allows($actor, $company, $branch, PermissionCodes::BRANCH_ACCOUNTING_APPROVE))
        );
        if ($canSeeAccountingApprovals) {
            $drafts = DB::table('accounting_vouchers')
                ->whereIn('company_id', $accountingCompanies)
                ->when($branchId !== null, function ($query) use ($branchId): void {
                    $query->where(function ($inner) use ($branchId): void {
                        $inner->whereNull('branch_id')->orWhere('branch_id', $branchId);
                    });
                })
                ->whereNull('deleted_at')
                ->where('status', AccountingVoucherStatus::Draft->value)
                ->count();
            $this->push($alerts, 'accounting_approvals', 'Pending accounting approvals', $drafts, $this->branchHref($branch, 'branch.accounting.vouchers.index'), 'warning', 'financial');
        }

        if ($ownerPanel) {
            $renewals = CompanySubscription::query()
                ->whereIn('company_id', $companyIds)
                ->whereNull('deleted_at')
                ->where('status', 'active')
                ->whereNotNull('paid_through_date')
                ->whereDate('paid_through_date', '>=', $today)
                ->whereDate('paid_through_date', '<=', $horizon)
                ->count();
            $this->push($alerts, 'subscription_renewal', 'Upcoming subscription renewal', $renewals, route('owner.subscriptions.index', absolute: false), 'warning', 'subscription');

            $trials = CompanySubscriptionTrial::query()
                ->whereIn('company_id', $companyIds)
                ->where('ends_at', '>=', now())
                ->where('ends_at', '<=', now()->addDays(30))
                ->count();
            $this->push($alerts, 'trial_expiry', 'Trial expiry', $trials, route('owner.subscriptions.index', absolute: false), 'warning', 'subscription');

            $pendingPayments = CompanySubscription::query()
                ->whereIn('company_id', $companyIds)
                ->whereNull('deleted_at')
                ->where('status', 'pending_payment')
                ->count();
            $this->push($alerts, 'subscription_payments', 'Pending subscription payments', $pendingPayments, route('owner.subscriptions.index', absolute: false), 'critical', 'subscription');
        }

        usort($alerts, function (array $left, array $right): int {
            $tone = ['critical' => 0, 'warning' => 1];

            return ($tone[$left['tone']] ?? 2) <=> ($tone[$right['tone']] ?? 2);
        });

        return $alerts;
    }

    /**
     * @param  list<array{key: string, label: string, count: int, href: string|null, tone: string, group: string}>  $alerts
     */
    private function push(array &$alerts, string $key, string $label, int $count, ?string $href, string $tone, string $group): void
    {
        if ($count <= 0) {
            return;
        }

        $alerts[] = [
            'key' => $key,
            'label' => $label,
            'count' => $count,
            'href' => $href,
            'tone' => $tone,
            'group' => $group,
        ];
    }

    /**
     * @param  array<string, scalar>  $query
     */
    private function branchHref(?Branch $branch, string $route, array $query = []): ?string
    {
        if ($branch === null) {
            return null;
        }

        return route($route, $query, absolute: false);
    }

    private function scopeBranch(Builder $query, ?string $branchId): Builder
    {
        if ($branchId === null) {
            return $query;
        }

        return $query->where(function (Builder $inner) use ($branchId): void {
            $inner->whereNull('branch_id')->orWhere('branch_id', $branchId);
        });
    }

    /**
     * @param  Collection<int, Company>  $companies
     * @return list<string>
     */
    private function capableCompanyIds($companies, string $capability, User $actor, ?Branch $branch, string $permission): array
    {
        $ids = [];
        foreach ($companies as $owned) {
            if (! $this->capabilities->allowsRead($owned, $capability)) {
                continue;
            }
            if (! $this->allows($actor, $owned, $branch, $permission)) {
                continue;
            }
            $ids[] = (string) $owned->id;
        }

        return $ids;
    }

    /**
     * @param  Collection<int, Company>  $companies
     */
    private function allowsAny(User $actor, $companies, ?Branch $branch, string $permission): bool
    {
        foreach ($companies as $owned) {
            if ($this->allows($actor, $owned, $branch, $permission)) {
                return true;
            }
        }

        return false;
    }

    private function allows(User $actor, Company $company, ?Branch $branch, string $permission): bool
    {
        if ((int) $actor->id === (int) $company->owner_user_id) {
            return true;
        }
        if ($branch === null) {
            return false;
        }

        return $this->authorizer->allowsCustomer($actor, $permission, $company, $branch);
    }
}
