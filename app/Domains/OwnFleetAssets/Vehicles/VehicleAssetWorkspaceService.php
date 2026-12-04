<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Vehicles;

use App\Domains\OwnFleetAssets\Batteries\BatteryService;
use App\Domains\OwnFleetAssets\Catalogues\FleetAssetCatalogueService;
use App\Domains\OwnFleetAssets\Documents\VehicleDocumentComplianceService;
use App\Domains\OwnFleetAssets\Enums\BatteryStatus;
use App\Domains\OwnFleetAssets\Enums\MaintenanceStatus;
use App\Domains\OwnFleetAssets\Enums\ServiceScheduleStatus;
use App\Domains\OwnFleetAssets\Enums\TyreStatus;
use App\Domains\OwnFleetAssets\Maintenance\ServiceScheduleService;
use App\Domains\OwnFleetAssets\Odometer\VehicleOdometerService;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use App\Domains\OwnFleetAssets\Tyres\TyreService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Battery;
use App\Models\BatteryFitment;
use App\Models\BatteryLifecycleEvent;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FleetStore;
use App\Models\Tyre;
use App\Models\TyreFitment;
use App\Models\TyreLifecycleEvent;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\VehicleDriverAssignment;
use App\Models\VehicleMaintenanceRecord;
use App\Models\VehicleOdometerLog;
use App\Models\VehicleServiceSchedule;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;

/**
 * Unified Vehicle Asset Workspace & chronological Asset Timeline (§12–§14, §25).
 */
final class VehicleAssetWorkspaceService
{
    public function __construct(
        private readonly VehicleOdometerService $odometer = new VehicleOdometerService,
        private readonly VehicleDocumentComplianceService $docCompliance = new VehicleDocumentComplianceService,
        private readonly TyreService $tyres = new TyreService,
        private readonly BatteryService $batteries = new BatteryService,
        private readonly ServiceScheduleService $schedules = new ServiceScheduleService,
        private readonly FleetAssetCatalogueService $catalogues = new FleetAssetCatalogueService,
        private readonly FleetAssetAccess $fleetAccess = new FleetAssetAccess,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly CompanyCapabilityResolver $capabilities = new CompanyCapabilityResolver,
        private readonly FreightAmountPresentation $freightPresentation = new FreightAmountPresentation,
    ) {}

    /**
     * Build the full Vehicle Asset Workspace payload for `vehicles/show` and `/fleet/asset-history`.
     *
     * @return array<string, mixed>
     */
    public function buildForVehicle(
        User $actor,
        Company $company,
        Branch $branch,
        Vehicle $vehicle,
    ): array {
        $today = CompanyBusinessClock::today($company);
        $maySeeAmounts = $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_VIEW_FREIGHT, $company, $branch)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_EXPENSE_VIEW, $company, $branch);

        $canViewDocs = $this->capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS)
            && $this->fleetAccess->hasPermission($actor, $company, $branch, PermissionCodes::FLEET_DOCUMENT_VIEW);
        $canViewTyres = $this->capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_TYRES)
            && $this->fleetAccess->hasPermission($actor, $company, $branch, PermissionCodes::FLEET_TYRE_VIEW);
        $canManageTyres = $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_TYRES)
            && $this->fleetAccess->hasPermission($actor, $company, $branch, PermissionCodes::FLEET_TYRE_MANAGE);
        $canViewBatteries = $this->capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_BATTERIES)
            && $this->fleetAccess->hasPermission($actor, $company, $branch, PermissionCodes::FLEET_BATTERY_VIEW);
        $canManageBatteries = $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_BATTERIES)
            && $this->fleetAccess->hasPermission($actor, $company, $branch, PermissionCodes::FLEET_BATTERY_MANAGE);
        $canViewMaintenance = $this->capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_MAINTENANCE)
            && $this->fleetAccess->hasPermission($actor, $company, $branch, PermissionCodes::FLEET_MAINTENANCE_VIEW);
        $canScheduleMaintenance = $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_MAINTENANCE)
            && $this->fleetAccess->hasPermission($actor, $company, $branch, PermissionCodes::FLEET_MAINTENANCE_SCHEDULE);

        $todayCarbon = CarbonImmutable::parse($today);
        $currentOdo = $this->odometer->currentOdometer($vehicle);
        $docComplianceEval = $canViewDocs ? ($this->docCompliance->evaluateForVehicles($company, [$vehicle->id])[$vehicle->id] ?? null) : null;
        $docWarnings = [];
        if ($docComplianceEval !== null) {
            foreach ($docComplianceEval['blocking_issues'] as $msg) {
                $docWarnings[] = ['document_id' => $vehicle->id, 'type_name' => 'Compliance', 'status' => 'expired', 'message' => $msg];
            }
            foreach ($docComplianceEval['warnings'] as $msg) {
                $docWarnings[] = ['document_id' => $vehicle->id, 'type_name' => 'Compliance', 'status' => 'expiring_soon', 'message' => $msg];
            }
        }

        // Documents summary
        $currentDocs = $canViewDocs
            ? VehicleDocument::query()
                ->where('company_id', $company->id)
                ->where('vehicle_id', $vehicle->id)
                ->where('is_current', true)
                ->whereNull('deleted_at')
                ->with(['documentType', 'vendor'])
                ->orderBy('expiry_date')
                ->get()
            : collect();

        $upcomingExpiry = $currentDocs
            ->filter(static fn (VehicleDocument $d): bool => $d->expiry_date !== null)
            ->sortBy(static fn (VehicleDocument $d): string => $d->expiry_date?->toDateString() ?? '9999-12-31')
            ->first();

        // Tyre Layout & active fitments
        $positions = $this->tyres->positionsForVehicle($vehicle);
        $activeFitments = $canViewTyres
            ? TyreFitment::query()
                ->where('company_id', $company->id)
                ->where('vehicle_id', $vehicle->id)
                ->whereNull('removed_at')
                ->whereNull('deleted_at')
                ->with('tyre')
                ->get()
                ->keyBy('position_key')
            : collect();

        $tyreSlots = [];
        $installedCount = 0;
        $totalTyreInvestment = '0.00';

        foreach ($positions as $pos) {
            /** @var TyreFitment|null $fit */
            $fit = $activeFitments->get($pos['position_key']);
            $tyre = $fit?->tyre;
            if ($fit !== null && $tyre !== null) {
                $installedCount++;
                $analytics = $this->tyres->lifecycleAnalytics($tyre, $today);
                $totalTyreInvestment = bcadd($totalTyreInvestment, $analytics['total_lifecycle_cost'], 2);

                $installOdo = FleetDecimal::scale((string) $fit->install_odometer_km, 1);
                $slotKm = $currentOdo !== null && bccomp($currentOdo, $installOdo, 1) === 1
                    ? bcsub($currentOdo, $installOdo, 1)
                    : '0.0';

                $tyreSlots[] = [
                    'position_id' => $pos['id'],
                    'position_key' => $pos['position_key'],
                    'label' => $pos['label'],
                    'axle_sequence' => $pos['axle_sequence'],
                    'side' => $pos['side'],
                    'ring' => $pos['ring'],
                    'occupied' => true,
                    'fitment' => [
                        'id' => $fit->id,
                        'tyre_id' => $tyre->id,
                        'internal_number' => $tyre->internal_number,
                        'serial_number' => $tyre->serial_number,
                        'brand' => $tyre->brand,
                        'size' => $tyre->size,
                        'installed_at' => $fit->installed_at->toDateString(),
                        'install_odometer_km' => $installOdo,
                        'km_on_position' => $slotKm,
                        'total_tyre_km' => $analytics['total_km'],
                        'current_condition' => $tyre->current_condition,
                        'retread_count' => $tyre->retread_count,
                        'cost_per_km' => $this->freightPresentation->presentAmount($analytics['cost_per_km'], $maySeeAmounts),
                    ],
                ];
            } else {
                $tyreSlots[] = [
                    'position_id' => $pos['id'],
                    'position_key' => $pos['position_key'],
                    'label' => $pos['label'],
                    'axle_sequence' => $pos['axle_sequence'],
                    'side' => $pos['side'],
                    'ring' => $pos['ring'],
                    'occupied' => false,
                    'fitment' => null,
                ];
            }
        }

        $inStockTyres = $canManageTyres
            ? Tyre::query()
                ->where('company_id', $company->id)
                ->where('status', TyreStatus::InStock->value)
                ->whereNull('deleted_at')
                ->with('store')
                ->orderBy('internal_number')
                ->limit(150)
                ->get()
                ->map(static fn (Tyre $t): array => [
                    'id' => $t->id,
                    'internal_number' => $t->internal_number,
                    'serial_number' => $t->serial_number,
                    'brand' => $t->brand,
                    'size' => $t->size,
                    'condition' => $t->current_condition,
                    'store_name' => $t->store !== null ? $t->store->name : 'Unassigned',
                ])->values()->all()
            : [];

        $stores = ($canManageTyres || $canManageBatteries)
            ? FleetStore::query()
                ->where('company_id', $company->id)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->orderBy('name')
                ->get()
                ->map(static fn (FleetStore $s): array => ['id' => $s->id, 'store_code' => $s->store_code, 'name' => $s->name])
                ->values()
                ->all()
            : [];

        $tyreCatalogues = $canManageTyres ? $this->catalogues->groupedForDomain($company, 'tyre', true) : [];

        // Battery Slots & Active Fitments
        $batPositions = $this->batteries->positionsForVehicle($vehicle);
        $activeBatFitments = $canViewBatteries
            ? BatteryFitment::query()
                ->where('company_id', $company->id)
                ->where('vehicle_id', $vehicle->id)
                ->whereNull('removed_at')
                ->whereNull('deleted_at')
                ->with('battery')
                ->get()
                ->keyBy('position_key')
            : collect();

        $batterySlots = [];
        $batInstalledCount = 0;
        $totalBatteryInvestment = '0.00';

        foreach ($batPositions as $pos) {
            /** @var BatteryFitment|null $fit */
            $fit = $activeBatFitments->get($pos['position_key']);
            $bat = $fit?->battery;
            if ($fit !== null && $bat !== null) {
                $batInstalledCount++;
                $batAnalytics = $this->batteries->lifecycleAnalytics($bat, $today);
                $totalBatteryInvestment = bcadd($totalBatteryInvestment, $batAnalytics['total_lifecycle_cost'], 2);

                $batterySlots[] = [
                    'position_key' => $pos['position_key'],
                    'label' => $pos['label'],
                    'occupied' => true,
                    'fitment' => [
                        'id' => $fit->id,
                        'battery_id' => $bat->id,
                        'internal_number' => $bat->internal_number,
                        'serial_number' => $bat->serial_number,
                        'brand' => $bat->brand,
                        'voltage' => $bat->voltage,
                        'capacity_ah' => $bat->capacity_ah,
                        'installed_at' => $fit->installed_at->toDateString(),
                        'install_odometer_km' => FleetDecimal::scale((string) $fit->install_odometer_km, 1),
                        'current_condition' => $bat->current_condition,
                        'warranty_status_label' => $batAnalytics['warranty_status_label'],
                        'warranty_expiry_date' => $bat->warranty_expiry_date?->toDateString(),
                    ],
                ];
            } else {
                $batterySlots[] = [
                    'position_key' => $pos['position_key'],
                    'label' => $pos['label'],
                    'occupied' => false,
                    'fitment' => null,
                ];
            }
        }

        $inStockBatteries = $canManageBatteries
            ? Battery::query()
                ->where('company_id', $company->id)
                ->where('status', BatteryStatus::InStock->value)
                ->whereNull('deleted_at')
                ->with('store')
                ->orderBy('internal_number')
                ->limit(150)
                ->get()
                ->map(static fn (Battery $b): array => [
                    'id' => $b->id,
                    'internal_number' => $b->internal_number,
                    'serial_number' => $b->serial_number,
                    'brand' => $b->brand,
                    'voltage' => $b->voltage,
                    'capacity_ah' => $b->capacity_ah,
                    'condition' => $b->current_condition,
                    'store_name' => $b->store !== null ? $b->store->name : 'Unassigned',
                ])->values()->all()
            : [];

        $batteryCatalogues = $canManageBatteries ? $this->catalogues->groupedForDomain($company, 'battery', true) : [];

        // Maintenance & Service Schedules (§12–§13, §44–§56)
        $maintRecords = $canViewMaintenance
            ? VehicleMaintenanceRecord::query()
                ->where('company_id', $company->id)
                ->where('vehicle_id', $vehicle->id)
                ->whereNull('deleted_at')
                ->with(['category', 'task', 'vendor'])
                ->orderByDesc('reported_date')
                ->orderByDesc('created_at')
                ->limit(40)
                ->get()
            : collect();

        $lastCompletedService = $maintRecords->firstWhere('status', MaintenanceStatus::Completed);
        $maintenanceExpenseTotal = '0.00';
        foreach ($maintRecords as $mr) {
            if ($mr->status !== MaintenanceStatus::Cancelled) {
                $maintenanceExpenseTotal = bcadd($maintenanceExpenseTotal, FleetDecimal::scale((string) $mr->total_cost, 2), 2);
            }
        }

        $serviceSchedules = $canViewMaintenance
            ? VehicleServiceSchedule::query()
                ->where('company_id', $company->id)
                ->where('vehicle_id', $vehicle->id)
                ->whereIn('status', [ServiceScheduleStatus::Upcoming->value, ServiceScheduleStatus::Due->value, ServiceScheduleStatus::Overdue->value])
                ->whereNull('deleted_at')
                ->with(['category', 'task'])
                ->orderBy('next_due_date')
                ->get()
                ->map(fn (VehicleServiceSchedule $s): VehicleServiceSchedule => $this->schedules->syncDerivedStatus($s, $today))
            : collect();

        $nextService = $serviceSchedules->first();

        // Chronological Asset Timeline (§14)
        $timeline = $this->vehicleTimeline($company, $vehicle, $canViewDocs, $canViewTyres, $canViewBatteries, $canViewMaintenance, $maySeeAmounts);

        return [
            'overview' => [
                'operational_status' => $vehicle->operational_status->value,
                'operational_status_label' => $vehicle->operational_status->label(),
                'current_odometer_km' => $currentOdo,
                'odometer_updated_at' => $vehicle->odometer_updated_at?->toDateTimeString(),
                'upcoming_document' => $upcomingExpiry !== null ? [
                    'type_name' => $upcomingExpiry->documentType->name,
                    'expiry_date' => $upcomingExpiry->expiry_date?->toDateString(),
                    'status' => $upcomingExpiry->derivedStatus($todayCarbon)->value,
                    'status_label' => $upcomingExpiry->derivedStatus($todayCarbon)->label(),
                ] : null,
                'document_warnings' => $docWarnings,
                'tyre_summary' => [
                    'total_slots' => count($tyreSlots),
                    'installed_count' => $installedCount,
                    'vacant_count' => count($tyreSlots) - $installedCount,
                ],
                'battery_summary' => [
                    'configured_slots' => max(1, (int) $vehicle->battery_slot_count),
                    'installed_count' => $batInstalledCount,
                    'vacant_count' => count($batterySlots) - $batInstalledCount,
                ],
                'open_job_cards_count' => 0,
                'last_service' => $lastCompletedService !== null ? [
                    'record_number' => $lastCompletedService->record_number,
                    'date' => ($lastCompletedService->completed_date ?? $lastCompletedService->maintenance_date)?->toDateString(),
                    'odometer_km' => (string) ($lastCompletedService->closing_odometer_km ?? $lastCompletedService->odometer_km),
                    'description' => $lastCompletedService->work_description,
                ] : null,
                'next_service' => $nextService !== null ? [
                    'title' => $nextService->schedule_title,
                    'due_date' => $nextService->next_due_date?->toDateString(),
                    'due_odometer_km' => $nextService->next_due_odometer_km !== null ? (string) $nextService->next_due_odometer_km : null,
                    'status' => $nextService->status->value,
                    'status_label' => $nextService->status->label(),
                ] : null,
                'maintenance_expense_total' => $this->freightPresentation->presentAmount($maintenanceExpenseTotal, $maySeeAmounts),
                'tyre_lifecycle_total' => $this->freightPresentation->presentAmount($totalTyreInvestment, $maySeeAmounts),
                'battery_lifecycle_total' => $this->freightPresentation->presentAmount($totalBatteryInvestment, $maySeeAmounts),
            ],
            'documents' => [
                'enabled' => $canViewDocs,
                'items' => $currentDocs->map(function (VehicleDocument $d) use ($todayCarbon, $maySeeAmounts): array {
                    $st = $d->derivedStatus($todayCarbon);

                    return [
                        'id' => $d->id,
                        'document_type_name' => $d->documentType->name,
                        'document_number' => $d->document_number,
                        'issue_date' => $d->issue_date?->toDateString(),
                        'expiry_date' => $d->expiry_date?->toDateString(),
                        'status' => $st->value,
                        'status_label' => $st->label(),
                        'version' => $d->version,
                        'amount' => $this->freightPresentation->presentAmount($d->document_amount, $maySeeAmounts),
                    ];
                })->values()->all(),
                'manage_url' => $canViewDocs ? route('branch.fleet.documents.index', ['vehicle_id' => $vehicle->id], absolute: false) : null,
            ],
            'tyres' => [
                'enabled' => $canViewTyres,
                'can_manage' => $canManageTyres,
                'slots' => $tyreSlots,
                'in_stock_options' => $inStockTyres,
                'stores' => $stores,
                'catalogues' => $tyreCatalogues,
                'routes' => [
                    'index' => $canViewTyres ? route('branch.fleet.tyres.index', ['vehicle_id' => $vehicle->id], absolute: false) : null,
                    'install' => $canManageTyres ? route('branch.fleet.tyres.install', absolute: false) : null,
                    'replace' => $canManageTyres ? route('branch.fleet.tyres.replace', absolute: false) : null,
                    'rotate' => $canManageTyres ? route('branch.fleet.tyres.rotate', absolute: false) : null,
                ],
            ],
            'batteries' => [
                'enabled' => $canViewBatteries,
                'can_manage' => $canManageBatteries,
                'slot_count' => max(1, (int) $vehicle->battery_slot_count),
                'slots' => $batterySlots,
                'in_stock_options' => $inStockBatteries,
                'stores' => $stores,
                'catalogues' => $batteryCatalogues,
                'routes' => [
                    'index' => $canViewBatteries ? route('branch.fleet.batteries.index', ['vehicle_id' => $vehicle->id], absolute: false) : null,
                    'install' => $canManageBatteries ? route('branch.fleet.batteries.install', absolute: false) : null,
                    'replace' => $canManageBatteries ? route('branch.fleet.batteries.replace', absolute: false) : null,
                    'slot_config' => $canManageBatteries ? route('branch.fleet.batteries.vehicle-slots', [$vehicle], absolute: false) : null,
                ],
            ],
            'maintenance' => [
                'enabled' => $canViewMaintenance,
                'can_manage' => $canScheduleMaintenance,
                'records' => $maintRecords->map(fn (VehicleMaintenanceRecord $r): array => [
                    'id' => $r->id,
                    'record_number' => $r->record_number,
                    'workflow_mode' => $r->workflow_mode->label(),
                    'status' => $r->status->value,
                    'status_label' => $r->status->label(),
                    'date' => ($r->maintenance_date ?? $r->reported_date)->toDateString(),
                    'odometer_km' => (string) $r->odometer_km,
                    'category_name' => $r->category?->name,
                    'work_description' => $r->work_description,
                    'vendor_name' => $r->vendor?->name,
                    'total_cost' => $this->freightPresentation->presentAmount($r->total_cost, $maySeeAmounts),
                ])->values()->all(),
                'schedules' => $serviceSchedules->map(static fn (VehicleServiceSchedule $s): array => [
                    'id' => $s->id,
                    'schedule_title' => $s->schedule_title,
                    'schedule_basis' => $s->schedule_basis,
                    'next_due_date' => $s->next_due_date?->toDateString(),
                    'next_due_odometer_km' => $s->next_due_odometer_km !== null ? (string) $s->next_due_odometer_km : null,
                    'status' => $s->status->value,
                    'status_label' => $s->status->label(),
                ])->values()->all(),
                'manage_url' => $canViewMaintenance ? route('branch.fleet.maintenance.index', ['vehicle_id' => $vehicle->id], absolute: false) : null,
                'schedules_url' => $canViewMaintenance ? route('branch.fleet.service-schedules.index', ['vehicle_id' => $vehicle->id], absolute: false) : null,
            ],
            'timeline' => $timeline,
            'today' => $today,
            'may_see_amounts' => $maySeeAmounts,
            'can_update_odometer' => $this->fleetAccess->hasPermission($actor, $company, $branch, PermissionCodes::FLEET_TYRE_MANAGE)
                || $this->fleetAccess->hasPermission($actor, $company, $branch, PermissionCodes::FLEET_MAINTENANCE_COMPLETE),
            'odometer_route' => route('branch.vehicles.odometer.store', [$vehicle], absolute: false),
        ];
    }

    /**
     * Chronological vehicle asset timeline combining documents, tyres, driver assignments, and odometer logs (§14).
     *
     * @return list<array{
     *     id: string,
     *     category: string,
     *     title: string,
     *     description: string,
     *     event_date: string,
     *     odometer_km: string|null,
     *     amount: string|null,
     *     url: string|null
     * }>
     */
    public function vehicleTimeline(
        Company $company,
        Vehicle $vehicle,
        bool $includeDocs = true,
        bool $includeTyres = true,
        bool $includeBatteries = true,
        bool $includeMaintenance = true,
        bool $maySeeAmounts = true,
    ): array {
        $entries = [];

        if ($includeDocs) {
            $docs = VehicleDocument::query()
                ->where('company_id', $company->id)
                ->where('vehicle_id', $vehicle->id)
                ->whereNull('deleted_at')
                ->with('documentType')
                ->orderByDesc('created_at')
                ->limit(40)
                ->get();

            foreach ($docs as $doc) {
                $entries[] = [
                    'id' => 'doc-'.$doc->id,
                    'category' => 'Document',
                    'title' => "{$doc->documentType->name} (v{$doc->version})",
                    'description' => ($doc->document_number ? "#{$doc->document_number} · " : '')
                        .($doc->expiry_date ? "Exp {$doc->expiry_date->toDateString()}" : 'No expiry'),
                    'event_date' => $doc->effective_date?->toDateString() ?? $doc->issue_date?->toDateString() ?? ($doc->created_at?->toDateString() ?? ''),
                    'odometer_km' => null,
                    'amount' => $this->freightPresentation->presentAmount($doc->document_amount, $maySeeAmounts),
                    'url' => route('branch.fleet.documents.index', ['vehicle_id' => $vehicle->id], absolute: false),
                ];
            }
        }

        if ($includeTyres) {
            $events = TyreLifecycleEvent::query()
                ->where('company_id', $company->id)
                ->where('vehicle_id', $vehicle->id)
                ->with('tyre')
                ->orderByDesc('event_date')
                ->orderByDesc('created_at')
                ->limit(60)
                ->get();

            foreach ($events as $ev) {
                $entries[] = [
                    'id' => 'tyre-'.$ev->id,
                    'category' => 'Tyre',
                    'title' => strtoupper(str_replace('_', ' ', $ev->event_type))." · {$ev->tyre->internal_number}",
                    'description' => $ev->remarks ?? "{$ev->tyre->brand} {$ev->tyre->size}",
                    'event_date' => $ev->event_date->toDateString(),
                    'odometer_km' => $ev->odometer_km !== null ? (string) $ev->odometer_km : null,
                    'amount' => $ev->amount !== null ? $this->freightPresentation->presentAmount($ev->amount, $maySeeAmounts) : null,
                    'url' => route('branch.fleet.tyres.index', ['vehicle_id' => $vehicle->id], absolute: false),
                ];
            }
        }

        if ($includeBatteries) {
            $batEvents = BatteryLifecycleEvent::query()
                ->where('company_id', $company->id)
                ->where('vehicle_id', $vehicle->id)
                ->with('battery')
                ->orderByDesc('event_date')
                ->orderByDesc('created_at')
                ->limit(60)
                ->get();

            foreach ($batEvents as $ev) {
                $entries[] = [
                    'id' => 'bat-'.$ev->id,
                    'category' => 'Battery',
                    'title' => strtoupper(str_replace('_', ' ', $ev->event_type))." · {$ev->battery->internal_number}",
                    'description' => $ev->remarks ?? "{$ev->battery->brand} {$ev->battery->voltage} {$ev->battery->capacity_ah}",
                    'event_date' => $ev->event_date->toDateString(),
                    'odometer_km' => $ev->odometer_km !== null ? (string) $ev->odometer_km : null,
                    'amount' => $ev->amount !== null ? $this->freightPresentation->presentAmount($ev->amount, $maySeeAmounts) : null,
                    'url' => route('branch.fleet.batteries.index', ['vehicle_id' => $vehicle->id], absolute: false),
                ];
            }
        }

        if ($includeMaintenance) {
            $maintEvents = VehicleMaintenanceRecord::query()
                ->where('company_id', $company->id)
                ->where('vehicle_id', $vehicle->id)
                ->whereNull('deleted_at')
                ->orderByDesc('reported_date')
                ->limit(60)
                ->get();

            foreach ($maintEvents as $mr) {
                $entries[] = [
                    'id' => 'mnt-'.$mr->id,
                    'category' => $mr->workflow_mode->value === 'breakdown' ? 'Breakdown' : 'Maintenance',
                    'title' => "{$mr->record_number} · {$mr->workflow_mode->label()} ({$mr->status->label()})",
                    'description' => $mr->work_description,
                    'event_date' => ($mr->completed_date ?? $mr->maintenance_date ?? $mr->reported_date)->toDateString(),
                    'odometer_km' => (string) ($mr->closing_odometer_km ?? $mr->odometer_km),
                    'amount' => $this->freightPresentation->presentAmount($mr->total_cost, $maySeeAmounts),
                    'url' => route('branch.fleet.maintenance.index', ['vehicle_id' => $vehicle->id], absolute: false),
                ];
            }
        }

        $odoLogs = VehicleOdometerLog::query()
            ->where('company_id', $company->id)
            ->where('vehicle_id', $vehicle->id)
            ->where('is_meter_correction', true)
            ->orderByDesc('recorded_at')
            ->limit(20)
            ->get();

        foreach ($odoLogs as $log) {
            $entries[] = [
                'id' => 'odo-'.$log->id,
                'category' => 'Odometer Correction',
                'title' => "Meter Adjusted -> {$log->odometer_km} km",
                'description' => $log->remark ?? 'Authorized odometer correction',
                'event_date' => $log->recorded_at->toDateString(),
                'odometer_km' => (string) $log->odometer_km,
                'amount' => null,
                'url' => null,
            ];
        }

        $drivers = VehicleDriverAssignment::query()
            ->where('company_id', $company->id)
            ->where('vehicle_id', $vehicle->id)
            ->whereNull('deleted_at')
            ->with('driver')
            ->orderByDesc('assigned_from')
            ->limit(20)
            ->get();

        foreach ($drivers as $da) {
            $entries[] = [
                'id' => 'drv-'.$da->id,
                'category' => 'Driver',
                'title' => 'Assigned Driver: '.$da->driver->name,
                'description' => 'From '.$da->assigned_from->toDateString().($da->assigned_to ? ' to '.$da->assigned_to->toDateString() : ' (Active)'),
                'event_date' => $da->assigned_from->toDateString(),
                'odometer_km' => null,
                'amount' => null,
                'url' => null,
            ];
        }

        usort($entries, static fn (array $a, array $b): int => strcmp($b['event_date'], $a['event_date']));

        return $entries;
    }
}
