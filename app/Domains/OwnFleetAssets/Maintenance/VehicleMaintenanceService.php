<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Maintenance;

use App\Domains\Document\DocumentAttachmentService;
use App\Domains\Document\DocumentParentTypes;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Support\MasterAccess;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\OwnFleet\Driver\DriverAdvanceService;
use App\Domains\OwnFleetAssets\Accounting\FleetAssetAccountingPoster;
use App\Domains\OwnFleetAssets\Enums\MaintenanceStatus;
use App\Domains\OwnFleetAssets\Enums\MaintenanceWorkflowMode;
use App\Domains\OwnFleetAssets\Enums\StockTransactionType;
use App\Domains\OwnFleetAssets\Enums\VehicleOperationalStatus;
use App\Domains\OwnFleetAssets\Inventory\StockLedgerService;
use App\Domains\OwnFleetAssets\Odometer\VehicleOdometerService;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use App\Domains\OwnFleetAssets\Support\FleetDocumentNumberGenerator;
use App\Domains\Rbac\PermissionCodes;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FleetStore;
use App\Models\MaintenanceCategory;
use App\Models\MaintenanceTaskMaster;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\PaymentMode;
use App\Models\SparePart;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenancePart;
use App\Models\VehicleMaintenanceRecord;
use App\Models\VehicleServiceSchedule;
use App\Models\VendorExpensePayment;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Unified Vehicle Maintenance Engine — Quick Entry, Preventive, Corrective, Breakdown & Completion (§44–§56, §100–§102).
 */
final class VehicleMaintenanceService
{
    public function __construct(
        private readonly FleetAssetAccess $fleetAccess = new FleetAssetAccess,
        private readonly MasterAccess $masterAccess = new MasterAccess,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly FleetDocumentNumberGenerator $numbers = new FleetDocumentNumberGenerator,
        private readonly VehicleOdometerService $odometer = new VehicleOdometerService,
        private readonly StockLedgerService $stockLedger = new StockLedgerService,
        private readonly ServiceScheduleService $schedules = new ServiceScheduleService,
        private readonly MaintenanceMasterService $masters = new MaintenanceMasterService,
        private readonly DriverAdvanceService $driverAdvances = new DriverAdvanceService,
        private readonly DocumentAttachmentService $attachments = new DocumentAttachmentService,
        private readonly FleetAssetAccountingPoster $accounting = new FleetAssetAccountingPoster,
    ) {}

    /**
     * @param  array{
     *     search?: string|null,
     *     workflow_mode?: string|null,
     *     status?: string|null,
     *     vehicle_id?: string|null,
     *     per_page?: int|null,
     * }  $filters
     * @return LengthAwarePaginator<int, VehicleMaintenanceRecord>
     */
    public function paginate(User $actor, Company $company, ?Branch $branch, array $filters = []): LengthAwarePaginator
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_MAINTENANCE_VIEW,
            'maintenance_management',
            requireMutation: false,
        );

        $accessibleBranches = $this->fleetAccess->accessibleBranchIds($actor, $company);

        $query = VehicleMaintenanceRecord::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->with(['vehicle', 'category', 'task', 'vendor', 'driver', 'trip.lorryReceipt', 'parts.sparePart', 'parts.store', 'nextServiceSchedule']);

        if ($accessibleBranches !== null) {
            $query->whereIn('branch_id', $accessibleBranches);
        } elseif ($branch !== null) {
            $query->where('branch_id', $resolvedBranch->id);
        }

        if (filled($filters['workflow_mode'] ?? null)) {
            $query->where('workflow_mode', (string) $filters['workflow_mode']);
        }
        if (filled($filters['status'] ?? null)) {
            $query->where('status', (string) $filters['status']);
        }
        if (filled($filters['vehicle_id'] ?? null)) {
            $query->where('vehicle_id', (string) $filters['vehicle_id']);
        }
        if (filled($filters['search'] ?? null)) {
            $term = '%'.trim((string) $filters['search']).'%';
            $query->where(static function ($q) use ($term): void {
                $q->where('record_number', 'like', $term)
                    ->orWhere('work_description', 'like', $term)
                    ->orWhere('vendor_invoice_number', 'like', $term)
                    ->orWhereHas('vehicle', static fn ($vq) => $vq->where('registration_number', 'like', $term));
            });
        }

        return $query->orderByDesc('reported_date')
            ->orderByDesc('created_at')
            ->paginate(max(1, min(100, (int) ($filters['per_page'] ?? 25))));
    }

    /**
     * Records Quick Maintenance, Preventive Service, Corrective Fault, or Breakdown (§47–§52).
     *
     * @param  array{
     *     vehicle_id: string,
     *     workflow_mode?: string|null,
     *     priority?: string|null,
     *     complete_immediately?: bool|null,
     *     awaiting_parts?: bool|null,
     *     maintenance_category_id?: string|null,
     *     maintenance_task_id?: string|null,
     *     service_schedule_id?: string|null,
     *     workshop_id?: string|null,
     *     reported_date?: string|null,
     *     maintenance_date?: string|null,
     *     odometer_km: numeric-string|float|int,
     *     reported_by_name?: string|null,
     *     work_description: string,
     *     fault_description?: string|null,
     *     breakdown_location?: string|null,
     *     driver_party_id?: string|null,
     *     trip_id?: string|null,
     *     assistance_required?: string|null,
     *     downtime_hours?: numeric-string|float|int|null,
     *     resolution_notes?: string|null,
     *     vendor_party_id?: string|null,
     *     vendor_invoice_number?: string|null,
     *     labour_charges?: numeric-string|float|int|null,
     *     external_service_charges?: numeric-string|float|int|null,
     *     other_charges?: numeric-string|float|int|null,
     *     expense_attribution?: string|null,
     *     payment_status?: string|null,
     *     paid_amount?: numeric-string|float|int|null,
     *     payment_mode_id?: string|null,
     *     bank_cash_account_id?: string|null,
     *     parts?: list<array{store_id: string, spare_part_id: string, quantity: numeric-string|float|int, remarks?: string|null}>,
     *     schedule_next_service?: bool|null,
     *     next_service?: array<string, mixed>,
     *     remarks?: string|null,
     * }  $payload
     * @param  list<UploadedFile>  $supportingFiles
     */
    public function recordMaintenance(
        User $actor,
        Company $company,
        ?Branch $branch,
        array $payload,
        array $supportingFiles = [],
    ): VehicleMaintenanceRecord {
        $completeImmediately = filter_var($payload['complete_immediately'] ?? false, FILTER_VALIDATE_BOOL);

        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            $completeImmediately ? PermissionCodes::FLEET_MAINTENANCE_COMPLETE : PermissionCodes::FLEET_MAINTENANCE_SCHEDULE,
            'maintenance_management',
            requireMutation: true,
        );

        $mode = MaintenanceWorkflowMode::tryFrom((string) ($payload['workflow_mode'] ?? 'quick')) ?? MaintenanceWorkflowMode::Quick;
        if ($completeImmediately && ! $this->fleetAccess->hasPermission($actor, $company, $resolvedBranch, PermissionCodes::FLEET_MAINTENANCE_COMPLETE)) {
            throw ValidationException::withMessages(['complete_immediately' => 'Missing Complete Maintenance permission.']);
        }

        $this->masters->ensureDefaultsSeeded($company, $actor);

        /** @var Vehicle $vehicle */
        $vehicle = Vehicle::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey((string) $payload['vehicle_id'])->firstOrFail();
        if ($vehicle->ownership !== VehicleOwnership::Own) {
            throw ValidationException::withMessages(['vehicle_id' => 'Maintenance & service records apply to Company-owned vehicles only.']);
        }

        $today = CompanyBusinessClock::today($company);
        $reportedDate = filled($payload['reported_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['reported_date'])->toDateString()
            : $today;
        $maintenanceDate = filled($payload['maintenance_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['maintenance_date'])->toDateString()
            : $reportedDate;
        $odoKm = FleetDecimal::scale((string) $payload['odometer_km'], 1);

        $categoryId = null;
        if (filled($payload['maintenance_category_id'] ?? null)) {
            $cat = MaintenanceCategory::query()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->whereKey((string) $payload['maintenance_category_id'])
                ->firstOrFail();
            $categoryId = $cat->id;
        }

        $taskId = null;
        if (filled($payload['maintenance_task_id'] ?? null)) {
            $task = MaintenanceTaskMaster::query()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->whereKey((string) $payload['maintenance_task_id'])
                ->firstOrFail();
            $taskId = $task->id;
            $categoryId ??= $task->maintenance_category_id;
        }

        $schedule = null;
        if (filled($payload['service_schedule_id'] ?? null)) {
            $schedule = VehicleServiceSchedule::query()
                ->where('company_id', $company->id)
                ->where('vehicle_id', $vehicle->id)
                ->whereNull('deleted_at')
                ->whereKey((string) $payload['service_schedule_id'])
                ->firstOrFail();
            $categoryId ??= $schedule->maintenance_category_id;
            $taskId ??= $schedule->maintenance_task_id;
        }

        $trip = null;
        if (filled($payload['trip_id'] ?? null)) {
            /** @var Trip $trip */
            $trip = Trip::query()
                ->where('company_id', $company->id)
                ->where('vehicle_id', $vehicle->id)
                ->whereNull('deleted_at')
                ->whereKey((string) $payload['trip_id'])
                ->firstOrFail();
        }

        $driverId = null;
        if (filled($payload['driver_party_id'] ?? null)) {
            $driver = Party::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey((string) $payload['driver_party_id'])->firstOrFail();
            if (! PartyRole::query()->where('party_id', $driver->id)->where('role', PartyRoleType::Driver->value)->exists()) {
                throw ValidationException::withMessages(['driver_party_id' => 'Selected driver party does not hold Driver role.']);
            }
            $driverId = $driver->id;
        } elseif ($trip !== null) {
            $driverId = $trip->driver_party_id;
        }

        $vendorId = null;
        if (filled($payload['vendor_party_id'] ?? null)) {
            $vendor = Party::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey((string) $payload['vendor_party_id'])->firstOrFail();
            if (! PartyRole::query()->where('party_id', $vendor->id)->where('role', PartyRoleType::GeneralVendor->value)->exists()) {
                throw ValidationException::withMessages(['vendor_party_id' => 'Selected workshop/vendor must hold General Vendor role.']);
            }
            $vendorId = $vendor->id;
        }

        $labour = FleetDecimal::scale((string) ($payload['labour_charges'] ?? '0'), 2);
        $external = FleetDecimal::scale((string) ($payload['external_service_charges'] ?? '0'), 2);
        $other = FleetDecimal::scale((string) ($payload['other_charges'] ?? '0'), 2);
        foreach ([$labour, $external, $other] as $charge) {
            if (bccomp($charge, '0.00', 2) === -1) {
                throw ValidationException::withMessages(['labour_charges' => 'Charges cannot be negative.']);
            }
        }

        $attribution = (string) ($payload['expense_attribution'] ?? ($trip !== null ? 'trip_attributed' : ($vendorId !== null ? 'vendor_credit' : 'company_direct')));
        if (! in_array($attribution, ['company_direct', 'vendor_credit', 'driver_paid', 'trip_attributed'], true)) {
            throw ValidationException::withMessages(['expense_attribution' => 'Invalid expense attribution mode.']);
        }
        if ($attribution === 'driver_paid' && $driverId === null) {
            throw ValidationException::withMessages(['driver_party_id' => 'Select the Driver who paid for this maintenance expense.']);
        }

        $partsPayload = (array) ($payload['parts'] ?? []);
        if ($partsPayload !== [] && ! $this->fleetAccess->hasPermission($actor, $company, $resolvedBranch, PermissionCodes::FLEET_INVENTORY_ISSUE)) {
            throw ValidationException::withMessages(['parts' => 'Missing Issue Inventory permission to consume spare parts.']);
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use (
            $actor,
            $company,
            $resolvedBranch,
            $vehicle,
            $mode,
            $completeImmediately,
            $reportedDate,
            $maintenanceDate,
            $odoKm,
            $categoryId,
            $taskId,
            $schedule,
            $trip,
            $driverId,
            $vendorId,
            $labour,
            $external,
            $other,
            $attribution,
            $partsPayload,
            $supportingFiles,
            $payload,
        ): VehicleMaintenanceRecord {
            return $this->auditedTransaction->run(function () use (
                $actor,
                $company,
                $resolvedBranch,
                $vehicle,
                $mode,
                $completeImmediately,
                $reportedDate,
                $maintenanceDate,
                $odoKm,
                $categoryId,
                $taskId,
                $schedule,
                $trip,
                $driverId,
                $vendorId,
                $labour,
                $external,
                $other,
                $attribution,
                $partsPayload,
                $supportingFiles,
                $payload,
            ): VehicleMaintenanceRecord {
                /** @var Vehicle $lockedVehicle */
                $lockedVehicle = Vehicle::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($vehicle->id);

                $this->odometer->recordReading(
                    company: $company,
                    branch: $resolvedBranch,
                    vehicle: $lockedVehicle,
                    actor: $actor,
                    odometerKm: $odoKm,
                    eventType: $mode === MaintenanceWorkflowMode::Breakdown ? 'breakdown_report' : 'maintenance_service',
                    sourceType: VehicleMaintenanceRecord::class,
                    remark: trim((string) $payload['work_description']),
                );

                $numType = $mode === MaintenanceWorkflowMode::Breakdown
                    ? DocumentNumberType::VehicleBreakdown
                    : DocumentNumberType::VehicleMaintenance;
                $recordNumber = $this->numbers->next($company->id, $numType, $resolvedBranch->id);

                $initialStatus = match (true) {
                    $completeImmediately => MaintenanceStatus::Completed,
                    filter_var($payload['awaiting_parts'] ?? false, FILTER_VALIDATE_BOOL) => MaintenanceStatus::AwaitingParts,
                    $mode === MaintenanceWorkflowMode::Corrective || $mode === MaintenanceWorkflowMode::Breakdown => MaintenanceStatus::Reported,
                    default => MaintenanceStatus::InProgress,
                };

                $record = VehicleMaintenanceRecord::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $resolvedBranch->id,
                    'vehicle_id' => $lockedVehicle->id,
                    'record_number' => $recordNumber,
                    'workflow_mode' => $mode->value,
                    'status' => $initialStatus->value,
                    'priority' => (string) ($payload['priority'] ?? ($mode === MaintenanceWorkflowMode::Breakdown ? 'critical' : 'normal')),
                    'maintenance_category_id' => $categoryId,
                    'maintenance_task_id' => $taskId,
                    'service_schedule_id' => $schedule?->id,
                    'workshop_id' => filled($payload['workshop_id'] ?? null) ? (string) $payload['workshop_id'] : null,
                    'reported_date' => $reportedDate,
                    'maintenance_date' => $maintenanceDate,
                    'completed_date' => $completeImmediately ? $maintenanceDate : null,
                    'odometer_km' => $odoKm,
                    'closing_odometer_km' => $completeImmediately ? $odoKm : null,
                    'reported_by_name' => filled($payload['reported_by_name'] ?? null) ? trim((string) $payload['reported_by_name']) : $actor->name,
                    'work_description' => trim((string) $payload['work_description']),
                    'fault_description' => filled($payload['fault_description'] ?? null) ? trim((string) $payload['fault_description']) : null,
                    'breakdown_location' => filled($payload['breakdown_location'] ?? null) ? trim((string) $payload['breakdown_location']) : null,
                    'driver_party_id' => $driverId,
                    'trip_id' => $trip?->id,
                    'assistance_required' => filled($payload['assistance_required'] ?? null) ? trim((string) $payload['assistance_required']) : null,
                    'downtime_hours' => filled($payload['downtime_hours'] ?? null) ? FleetDecimal::scale((string) $payload['downtime_hours'], 2) : null,
                    'resolution_notes' => filled($payload['resolution_notes'] ?? null) ? trim((string) $payload['resolution_notes']) : null,
                    'vendor_party_id' => $vendorId,
                    'vendor_invoice_number' => filled($payload['vendor_invoice_number'] ?? null) ? trim((string) $payload['vendor_invoice_number']) : null,
                    'parts_cost_total' => '0.00',
                    'labour_charges' => $labour,
                    'external_service_charges' => $external,
                    'other_charges' => $other,
                    'total_cost' => bcadd(bcadd($labour, $external, 2), $other, 2),
                    'expense_attribution' => $attribution,
                    'payment_status' => (string) ($payload['payment_status'] ?? ($vendorId !== null ? 'credit' : 'paid')),
                    'paid_amount' => '0.00',
                    'payment_mode_id' => filled($payload['payment_mode_id'] ?? null) ? (string) $payload['payment_mode_id'] : null,
                    'bank_cash_account_id' => filled($payload['bank_cash_account_id'] ?? null) ? (string) $payload['bank_cash_account_id'] : null,
                    'schedule_next_service' => false,
                    'vehicle_returned_to_service' => $completeImmediately,
                    'remarks' => filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : null,
                    'created_by_user_id' => (int) $actor->id,
                    'completed_by_user_id' => $completeImmediately ? (int) $actor->id : null,
                ]);

                // Direct Spare Parts Issue using weighted-average StockLedgerService (§47, §90)
                $partsCostTotal = $this->issuePartsForRecord($actor, $company, $resolvedBranch, $record, $maintenanceDate, $partsPayload);
                $totalCost = bcadd(bcadd(bcadd($partsCostTotal, $labour, 2), $external, 2), $other, 2);

                $record->forceFill([
                    'parts_cost_total' => $partsCostTotal,
                    'total_cost' => $totalCost,
                ])->save();

                // Payment / Vendor / Driver Settlement linkage (zero duplicate TripExpense!)
                $this->recordFinancialSettlementIfApplicable($actor, $company, $resolvedBranch, $record, $maintenanceDate, $payload);

                // Mandatory Next Service prompt on immediate completion (§52–§53)
                if ($completeImmediately) {
                    $scheduleNext = filter_var($payload['schedule_next_service'] ?? false, FILTER_VALIDATE_BOOL);
                    $nextSchedule = $this->schedules->completeAndScheduleNext(
                        actor: $actor,
                        company: $company,
                        branch: $resolvedBranch,
                        vehicle: $lockedVehicle,
                        completedDate: $maintenanceDate,
                        completedOdometerKm: $odoKm,
                        completedSchedule: $schedule,
                        sourceMaintenanceId: $record->id,
                        scheduleNext: $scheduleNext,
                        nextPayload: (array) ($payload['next_service'] ?? []),
                    );
                    $record->forceFill([
                        'schedule_next_service' => $scheduleNext,
                        'next_service_schedule_id' => $nextSchedule?->id,
                    ])->save();
                }

                // Upload supporting invoices / breakdown photos (§47, §49)
                foreach ($supportingFiles as $upload) {
                    $this->attachments->uploadAndAttach(
                        actor: $actor,
                        company: $company,
                        branch: $resolvedBranch,
                        parentType: DocumentParentTypes::VEHICLE_MAINTENANCE,
                        parentId: $record->id,
                        upload: $upload,
                        documentType: 'maintenance_attachment',
                        label: "{$record->record_number} attachment",
                        remark: "Uploaded with maintenance {$record->record_number}",
                    );
                }

                $this->syncVehicleOperationalStatus($company, $lockedVehicle);

                $this->audit->write(
                    AuditAction::Created,
                    VehicleMaintenanceRecord::class,
                    $record->id,
                    remark: "Recorded {$mode->label()} {$record->record_number} on {$lockedVehicle->registration_number}",
                    after: $record->toArray(),
                );

                return $record->fresh(['vehicle', 'category', 'task', 'parts.sparePart', 'nextServiceSchedule']) ?? $record;
            });
        });
    }

    /**
     * Completes an open Preventive/Corrective/Breakdown maintenance record and executes Next Service prompt (§52–§54).
     *
     * @param  array{
     *     completed_date?: string|null,
     *     closing_odometer_km: numeric-string|float|int,
     *     resolution_notes?: string|null,
     *     downtime_hours?: numeric-string|float|int|null,
     *     labour_charges?: numeric-string|float|int|null,
     *     external_service_charges?: numeric-string|float|int|null,
     *     other_charges?: numeric-string|float|int|null,
     *     vendor_party_id?: string|null,
     *     vendor_invoice_number?: string|null,
     *     payment_status?: string|null,
     *     paid_amount?: numeric-string|float|int|null,
     *     payment_mode_id?: string|null,
     *     bank_cash_account_id?: string|null,
     *     parts?: list<array{store_id: string, spare_part_id: string, quantity: numeric-string|float|int, remarks?: string|null}>,
     *     schedule_next_service?: bool|null,
     *     next_service?: array<string, mixed>,
     *     return_vehicle_to_service?: bool|null,
     * }  $payload
     * @param  list<UploadedFile>  $supportingFiles
     */
    public function complete(
        User $actor,
        Company $company,
        ?Branch $branch,
        VehicleMaintenanceRecord $record,
        array $payload,
        array $supportingFiles = [],
    ): VehicleMaintenanceRecord {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_MAINTENANCE_COMPLETE,
            'maintenance_management',
            requireMutation: true,
        );

        if ($record->company_id !== $company->id) {
            throw ValidationException::withMessages(['record' => 'Maintenance record does not belong to company.']);
        }

        if ($record->status === MaintenanceStatus::Completed || $record->status === MaintenanceStatus::Cancelled) {
            throw ValidationException::withMessages(['record' => 'Only open maintenance records can be completed.']);
        }

        $completedDate = filled($payload['completed_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['completed_date'])->toDateString()
            : CompanyBusinessClock::today($company);
        $closingOdo = FleetDecimal::scale((string) $payload['closing_odometer_km'], 1);

        $partsPayload = (array) ($payload['parts'] ?? []);
        if ($partsPayload !== [] && ! $this->fleetAccess->hasPermission($actor, $company, $resolvedBranch, PermissionCodes::FLEET_INVENTORY_ISSUE)) {
            throw ValidationException::withMessages(['parts' => 'Missing Issue Inventory permission to consume spare parts.']);
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use (
            $actor,
            $company,
            $resolvedBranch,
            $record,
            $completedDate,
            $closingOdo,
            $partsPayload,
            $supportingFiles,
            $payload,
        ): VehicleMaintenanceRecord {
            return $this->auditedTransaction->run(function () use (
                $actor,
                $company,
                $resolvedBranch,
                $record,
                $completedDate,
                $closingOdo,
                $partsPayload,
                $supportingFiles,
                $payload,
            ): VehicleMaintenanceRecord {
                /** @var VehicleMaintenanceRecord $locked */
                $locked = VehicleMaintenanceRecord::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($record->id);
                if ($locked->status === MaintenanceStatus::Completed || $locked->status === MaintenanceStatus::Cancelled) {
                    throw ValidationException::withMessages(['record' => 'Maintenance record is already finalized.']);
                }

                /** @var Vehicle $vehicle */
                $vehicle = Vehicle::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($locked->vehicle_id);

                if (bccomp($closingOdo, FleetDecimal::scale((string) $locked->odometer_km, 1), 1) === -1) {
                    throw ValidationException::withMessages([
                        'closing_odometer_km' => "Closing odometer ({$closingOdo} km) cannot be below maintenance start odometer ({$locked->odometer_km} km).",
                    ]);
                }

                $this->odometer->recordReading(
                    company: $company,
                    branch: $resolvedBranch,
                    vehicle: $vehicle,
                    actor: $actor,
                    odometerKm: $closingOdo,
                    eventType: 'maintenance_completed',
                    sourceType: VehicleMaintenanceRecord::class,
                    sourceId: $locked->id,
                    remark: "Completed {$locked->record_number}",
                );

                $before = $locked->toArray();

                $addedPartsCost = $this->issuePartsForRecord($actor, $company, $resolvedBranch, $locked, $completedDate, $partsPayload);
                $partsCostTotal = bcadd(FleetDecimal::scale((string) $locked->parts_cost_total, 2), $addedPartsCost, 2);

                $labour = filled($payload['labour_charges'] ?? null)
                    ? FleetDecimal::scale((string) $payload['labour_charges'], 2)
                    : FleetDecimal::scale((string) $locked->labour_charges, 2);
                $external = filled($payload['external_service_charges'] ?? null)
                    ? FleetDecimal::scale((string) $payload['external_service_charges'], 2)
                    : FleetDecimal::scale((string) $locked->external_service_charges, 2);
                $other = filled($payload['other_charges'] ?? null)
                    ? FleetDecimal::scale((string) $payload['other_charges'], 2)
                    : FleetDecimal::scale((string) $locked->other_charges, 2);

                $totalCost = bcadd(bcadd(bcadd($partsCostTotal, $labour, 2), $external, 2), $other, 2);

                $schedule = $locked->service_schedule_id !== null
                    ? VehicleServiceSchedule::query()->where('company_id', $company->id)->find($locked->service_schedule_id)
                    : null;

                $scheduleNext = filter_var($payload['schedule_next_service'] ?? false, FILTER_VALIDATE_BOOL);
                $nextSchedule = $this->schedules->completeAndScheduleNext(
                    actor: $actor,
                    company: $company,
                    branch: $resolvedBranch,
                    vehicle: $vehicle,
                    completedDate: $completedDate,
                    completedOdometerKm: $closingOdo,
                    completedSchedule: $schedule,
                    sourceMaintenanceId: $locked->id,
                    scheduleNext: $scheduleNext,
                    nextPayload: (array) ($payload['next_service'] ?? []),
                );

                $locked->forceFill([
                    'status' => MaintenanceStatus::Completed->value,
                    'completed_date' => $completedDate,
                    'closing_odometer_km' => $closingOdo,
                    'downtime_hours' => filled($payload['downtime_hours'] ?? null)
                        ? FleetDecimal::scale((string) $payload['downtime_hours'], 2)
                        : $locked->downtime_hours,
                    'resolution_notes' => filled($payload['resolution_notes'] ?? null)
                        ? trim((string) $payload['resolution_notes'])
                        : $locked->resolution_notes,
                    'vendor_party_id' => filled($payload['vendor_party_id'] ?? null) ? (string) $payload['vendor_party_id'] : $locked->vendor_party_id,
                    'vendor_invoice_number' => filled($payload['vendor_invoice_number'] ?? null) ? trim((string) $payload['vendor_invoice_number']) : $locked->vendor_invoice_number,
                    'parts_cost_total' => $partsCostTotal,
                    'labour_charges' => $labour,
                    'external_service_charges' => $external,
                    'other_charges' => $other,
                    'total_cost' => $totalCost,
                    'schedule_next_service' => $scheduleNext,
                    'next_service_schedule_id' => $nextSchedule?->id,
                    'vehicle_returned_to_service' => filter_var($payload['return_vehicle_to_service'] ?? true, FILTER_VALIDATE_BOOL),
                    'completed_by_user_id' => (int) $actor->id,
                ])->save();

                $this->recordFinancialSettlementIfApplicable($actor, $company, $resolvedBranch, $locked, $completedDate, $payload);

                foreach ($supportingFiles as $upload) {
                    $this->attachments->uploadAndAttach(
                        actor: $actor,
                        company: $company,
                        branch: $resolvedBranch,
                        parentType: DocumentParentTypes::VEHICLE_MAINTENANCE,
                        parentId: $locked->id,
                        upload: $upload,
                        documentType: 'maintenance_completion_attachment',
                        label: "{$locked->record_number} completion",
                        remark: "Uploaded on completion of {$locked->record_number}",
                    );
                }

                $this->syncVehicleOperationalStatus($company, $vehicle);

                $this->audit->write(
                    AuditAction::Updated,
                    VehicleMaintenanceRecord::class,
                    $locked->id,
                    remark: "Completed maintenance {$locked->record_number}",
                    before: $before,
                    after: $locked->toArray(),
                );

                return $locked->fresh(['vehicle', 'category', 'task', 'parts.sparePart', 'nextServiceSchedule']) ?? $locked;
            });
        });
    }

    /**
     * Cancels a maintenance record with mandatory remark, reversing issued spare parts at original valuation (§92, §142).
     */
    public function cancel(User $actor, Company $company, ?Branch $branch, VehicleMaintenanceRecord $record, string $reason): VehicleMaintenanceRecord
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_MAINTENANCE_SCHEDULE,
            'maintenance_management',
            requireMutation: true,
        );

        if ($record->company_id !== $company->id) {
            throw ValidationException::withMessages(['record' => 'Maintenance record does not belong to company.']);
        }
        if ($record->status === MaintenanceStatus::Cancelled) {
            throw ValidationException::withMessages(['record' => 'Maintenance record is already cancelled.']);
        }

        $today = CompanyBusinessClock::today($company);

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $record, $reason, $today): VehicleMaintenanceRecord {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $record, $reason, $today): VehicleMaintenanceRecord {
                /** @var VehicleMaintenanceRecord $locked */
                $locked = VehicleMaintenanceRecord::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($record->id);
                if ($locked->status === MaintenanceStatus::Cancelled) {
                    throw ValidationException::withMessages(['record' => 'Already cancelled.']);
                }

                $before = $locked->toArray();

                $issuedParts = VehicleMaintenancePart::query()
                    ->where('company_id', $company->id)
                    ->where('maintenance_record_id', $locked->id)
                    ->whereNull('deleted_at')
                    ->get();

                foreach ($issuedParts as $line) {
                    $qtyNet = bcsub(FleetDecimal::scale((string) $line->quantity, 3), FleetDecimal::scale((string) $line->returned_qty, 3), 3);
                    if (bccomp($qtyNet, '0.000', 3) !== 1) {
                        continue;
                    }
                    $store = FleetStore::query()->where('company_id', $company->id)->findOrFail($line->store_id);
                    $part = SparePart::query()->where('company_id', $company->id)->findOrFail($line->spare_part_id);

                    $this->stockLedger->postInbound(
                        actor: $actor,
                        company: $company,
                        branch: $resolvedBranch,
                        store: $store,
                        part: $part,
                        transactionType: StockTransactionType::Reversal,
                        quantity: $qtyNet,
                        unitCost: FleetDecimal::scale((string) $line->unit_cost, 6),
                        transactionDate: $today,
                        sourceType: VehicleMaintenanceRecord::class,
                        sourceId: $locked->id,
                        sourceDocumentNumber: $locked->record_number,
                        remarks: "Reversed parts on cancellation of {$locked->record_number}: {$reason}",
                    );

                    $line->forceFill(['returned_qty' => $line->quantity])->save();
                }

                $locked->forceFill([
                    'status' => MaintenanceStatus::Cancelled->value,
                    'cancelled_reason' => trim($reason),
                    'vehicle_returned_to_service' => true,
                ])->save();

                /** @var Vehicle $vehicle */
                $vehicle = Vehicle::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($locked->vehicle_id);
                $this->syncVehicleOperationalStatus($company, $vehicle);

                $this->audit->write(
                    AuditAction::Updated,
                    VehicleMaintenanceRecord::class,
                    $locked->id,
                    remark: "Cancelled maintenance {$locked->record_number}: {$reason}",
                    before: $before,
                    after: $locked->toArray(),
                );

                return $locked;
            });
        });
    }

    /**
     * Authoritatively derives and updates Vehicle operational availability from open Maintenance, Breakdown, and Job Cards (§51).
     */
    public function syncVehicleOperationalStatus(Company $company, Vehicle $vehicle): VehicleOperationalStatus
    {
        $hasBreakdown = VehicleMaintenanceRecord::query()
            ->where('company_id', $company->id)
            ->where('vehicle_id', $vehicle->id)
            ->where('workflow_mode', MaintenanceWorkflowMode::Breakdown->value)
            ->whereIn('status', [MaintenanceStatus::Reported->value, MaintenanceStatus::InProgress->value, MaintenanceStatus::AwaitingParts->value])
            ->whereNull('deleted_at')
            ->exists();

        $hasAwaitingParts = VehicleMaintenanceRecord::query()
            ->where('company_id', $company->id)
            ->where('vehicle_id', $vehicle->id)
            ->where('status', MaintenanceStatus::AwaitingParts->value)
            ->whereNull('deleted_at')
            ->exists();

        $hasOpenMaintenance = VehicleMaintenanceRecord::query()
            ->where('company_id', $company->id)
            ->where('vehicle_id', $vehicle->id)
            ->whereIn('status', [MaintenanceStatus::Reported->value, MaintenanceStatus::InProgress->value])
            ->whereNull('deleted_at')
            ->exists();

        $hasOpenJobCard = false;
        if (Schema::hasTable('job_cards')) {
            $hasOpenJobCard = DB::table('job_cards')
                ->where('company_id', $company->id)
                ->where('vehicle_id', $vehicle->id)
                ->whereIn('status', ['pending', 'in_progress', 'awaiting_parts'])
                ->whereNull('deleted_at')
                ->exists();
        }

        $target = match (true) {
            $hasBreakdown => VehicleOperationalStatus::UnderBreakdown,
            $hasAwaitingParts => VehicleOperationalStatus::AwaitingParts,
            $hasOpenMaintenance || $hasOpenJobCard => VehicleOperationalStatus::UnderMaintenance,
            default => VehicleOperationalStatus::Available,
        };

        if ($vehicle->operational_status !== $target) {
            $vehicle->forceFill(['operational_status' => $target->value])->save();
        }

        return $target;
    }

    /**
     * @param  list<array{store_id: string, spare_part_id: string, quantity: numeric-string|float|int, remarks?: string|null}>  $partsPayload
     * @return numeric-string
     */
    private function issuePartsForRecord(
        User $actor,
        Company $company,
        Branch $branch,
        VehicleMaintenanceRecord $record,
        string $issueDate,
        array $partsPayload,
    ): string {
        $total = '0.00';

        foreach ($partsPayload as $item) {
            $storeId = trim((string) $item['store_id']);
            $partId = trim((string) $item['spare_part_id']);
            if ($storeId === '' || $partId === '') {
                continue;
            }
            $qty = FleetDecimal::scale((string) $item['quantity'], 3);
            if (bccomp($qty, '0.000', 3) !== 1) {
                throw ValidationException::withMessages(['parts' => 'Issued spare part quantity must be greater than zero.']);
            }

            /** @var FleetStore $store */
            $store = FleetStore::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey($storeId)->firstOrFail();
            /** @var SparePart $part */
            $part = SparePart::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey($partId)->firstOrFail();

            $movement = $this->stockLedger->postOutbound(
                actor: $actor,
                company: $company,
                branch: $branch,
                store: $store,
                part: $part,
                transactionType: StockTransactionType::DirectMaintenanceIssue,
                quantity: $qty,
                transactionDate: $issueDate,
                sourceType: VehicleMaintenanceRecord::class,
                sourceId: $record->id,
                sourceDocumentNumber: $record->record_number,
                remarks: filled($item['remarks'] ?? null) ? trim((string) $item['remarks']) : "Issued to maintenance {$record->record_number}",
            );

            $trip = $record->trip_id !== null
                ? Trip::query()->where('company_id', $company->id)->whereKey($record->trip_id)->first()
                : null;
            $this->accounting->postStockConsumption(
                movement: $movement,
                actor: $actor,
                vehicleId: $record->vehicle_id,
                trip: $trip,
            );

            $lineTotal = FleetDecimal::scale((string) $movement->total_value, 2);
            VehicleMaintenancePart::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'maintenance_record_id' => $record->id,
                'store_id' => $store->id,
                'spare_part_id' => $part->id,
                'quantity' => $qty,
                'returned_qty' => '0.000',
                'unit_cost' => FleetDecimal::scale((string) $movement->unit_cost, 6),
                'total_cost' => $lineTotal,
                'stock_movement_id' => $movement->id,
                'remarks' => filled($item['remarks'] ?? null) ? trim((string) $item['remarks']) : null,
                'created_by_user_id' => (int) $actor->id,
            ]);

            $total = bcadd($total, $lineTotal, 2);
        }

        return FleetDecimal::scale($total, 2);
    }

    /**
     * Links vendor cash/bank payment OR driver advance settlement cleanly without duplicating expenses (§100–§102).
     *
     * @param  array<string, mixed>  $payload
     */
    private function recordFinancialSettlementIfApplicable(
        User $actor,
        Company $company,
        Branch $branch,
        VehicleMaintenanceRecord $record,
        string $paymentDate,
        array $payload,
    ): void {
        $payableServiceCost = bcadd(
            bcadd(FleetDecimal::scale((string) $record->labour_charges, 2), FleetDecimal::scale((string) $record->external_service_charges, 2), 2),
            FleetDecimal::scale((string) $record->other_charges, 2),
            2,
        );

        if (bccomp($payableServiceCost, '0.00', 2) !== 1) {
            return;
        }

        if ($record->expense_attribution === 'driver_paid'
            && $record->driver_party_id !== null
            && $record->driver_advance_entry_id === null
            && $record->status === MaintenanceStatus::Completed) {
            $entry = $this->driverAdvances->record($company, $branch, $actor, [
                'driver_party_id' => $record->driver_party_id,
                'trip_id' => $record->trip_id,
                'entry_date' => $paymentDate,
                'entry_type' => 'settlement',
                'amount' => $payableServiceCost,
                'payment_mode' => 'adjustment',
                'reference' => $record->record_number,
                'remark' => "Driver-paid maintenance {$record->record_number} (single source settlement)",
                'skip_accounting' => true,
            ]);

            $record->forceFill([
                'driver_advance_entry_id' => $entry->id,
                'payment_status' => 'paid',
                'paid_amount' => $payableServiceCost,
            ])->save();

            $this->accounting->postVehicleMaintenanceFinalized($record->fresh() ?? $record, $actor);

            return;
        }

        $this->accounting->postVehicleMaintenanceFinalized($record, $actor);

        $paidInput = FleetDecimal::scale((string) ($payload['paid_amount'] ?? ($record->payment_status === 'paid' ? $payableServiceCost : '0')), 2);
        if ($record->vendor_party_id !== null && bccomp($paidInput, '0.00', 2) === 1 && filled($payload['bank_cash_account_id'] ?? null)) {
            $alreadyPaid = (string) VendorExpensePayment::query()
                ->where('company_id', $company->id)
                ->where('maintenance_record_id', $record->id)
                ->whereNull('deleted_at')
                ->sum('amount');

            $remaining = bcsub($payableServiceCost, FleetDecimal::scale($alreadyPaid, 2), 2);
            if (bccomp($paidInput, $remaining, 2) === 1) {
                throw ValidationException::withMessages(['paid_amount' => 'Paid amount exceeds remaining external maintenance charges.']);
            }

            /** @var BankCashAccount $acct */
            $acct = BankCashAccount::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey((string) $payload['bank_cash_account_id'])->firstOrFail();
            $modeLabel = 'bank';
            if (filled($payload['payment_mode_id'] ?? null)) {
                /** @var PaymentMode $pm */
                $pm = PaymentMode::query()->where('is_active', true)->whereKey((string) $payload['payment_mode_id'])->firstOrFail();
                $modeLabel = str_contains(strtolower($pm->name), 'cash') ? 'cash' : 'bank';
            } elseif (str_contains(strtolower((string) $acct->account_kind), 'cash')) {
                $modeLabel = 'cash';
            }

            $payment = VendorExpensePayment::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'vendor_party_id' => $record->vendor_party_id,
                'maintenance_record_id' => $record->id,
                'payment_date' => $paymentDate,
                'amount' => $paidInput,
                'payment_mode' => $modeLabel,
                'bank_cash_account_id' => $acct->id,
                'reference' => $record->vendor_invoice_number ?? $record->record_number,
                'remark' => "Payment for maintenance {$record->record_number}",
                'created_by_user_id' => (int) $actor->id,
            ]);
            $this->accounting->postVendorPayment($payment, $actor);

            $newPaid = bcadd(FleetDecimal::scale($alreadyPaid, 2), $paidInput, 2);
            $record->forceFill([
                'paid_amount' => $newPaid,
                'payment_status' => bccomp($newPaid, $payableServiceCost, 2) >= 0 ? 'paid' : 'partial',
            ])->save();
        }
    }
}
