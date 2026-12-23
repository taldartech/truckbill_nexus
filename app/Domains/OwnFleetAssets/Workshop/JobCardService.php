<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Workshop;

use App\Domains\Document\DocumentAttachmentService;
use App\Domains\Document\DocumentParentTypes;
use App\Domains\Master\Support\MasterAccess;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\OwnFleet\Driver\DriverAdvanceService;
use App\Domains\OwnFleetAssets\Accounting\FleetAssetAccountingPoster;
use App\Domains\OwnFleetAssets\Batteries\BatteryService;
use App\Domains\OwnFleetAssets\Enums\JobCardStatus;
use App\Domains\OwnFleetAssets\Enums\JobCardTaskStatus;
use App\Domains\OwnFleetAssets\Enums\StockTransactionType;
use App\Domains\OwnFleetAssets\Enums\VehicleOperationalStatus;
use App\Domains\OwnFleetAssets\Enums\WorkshopType;
use App\Domains\OwnFleetAssets\Inventory\StockLedgerService;
use App\Domains\OwnFleetAssets\Maintenance\ServiceScheduleService;
use App\Domains\OwnFleetAssets\Odometer\VehicleOdometerService;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use App\Domains\OwnFleetAssets\Support\FleetDocumentNumberGenerator;
use App\Domains\OwnFleetAssets\Tyres\TyreService;
use App\Domains\Rbac\PermissionCodes;
use App\Models\BankCashAccount;
use App\Models\Battery;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FleetStore;
use App\Models\JobCard;
use App\Models\JobCardAssetOperation;
use App\Models\JobCardLabourCharge;
use App\Models\JobCardPartItem;
use App\Models\JobCardTask;
use App\Models\MaintenanceCategory;
use App\Models\MaintenanceTaskMaster;
use App\Models\Party;
use App\Models\PaymentMode;
use App\Models\SparePart;
use App\Models\Trip;
use App\Models\Tyre;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceRecord;
use App\Models\VehicleServiceSchedule;
use App\Models\VendorExpensePayment;
use App\Models\Workshop;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Workshop Job Card Engine — create, tasks, parts (reserve/issue/return), labour,
 * tyre/battery ops (authoritative services), completion + next service, cancellation (§57–§69).
 */
final class JobCardService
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
        private readonly TyreService $tyres = new TyreService,
        private readonly BatteryService $batteries = new BatteryService,
        private readonly DriverAdvanceService $driverAdvances = new DriverAdvanceService,
        private readonly DocumentAttachmentService $attachments = new DocumentAttachmentService,
        private readonly FleetAssetAccountingPoster $accounting = new FleetAssetAccountingPoster,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, JobCard>
     */
    public function paginate(User $actor, Company $company, ?Branch $branch, array $filters = []): LengthAwarePaginator
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_MAINTENANCE_VIEW,
            'workshop_job_cards',
            requireMutation: false,
        );

        return $this->jobCardsQuery($actor, $company, $resolvedBranch, $filters)
            ->paginate(max(1, min(100, (int) ($filters['per_page'] ?? 25))));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<JobCard>
     */
    public function jobCardsQuery(User $actor, Company $company, Branch $resolvedBranch, array $filters = []): Builder
    {
        $accessibleBranches = $this->fleetAccess->accessibleBranchIds($actor, $company);

        $query = JobCard::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->with(['vehicle', 'workshop', 'category', 'driver', 'trip.lorryReceipt']);

        if ($accessibleBranches !== null) {
            $query->whereIn('branch_id', $accessibleBranches);
        } else {
            $query->where('branch_id', $resolvedBranch->id);
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('status', (string) $filters['status']);
        }
        if (filled($filters['vehicle_id'] ?? null)) {
            $query->where('vehicle_id', (string) $filters['vehicle_id']);
        }
        if (filled($filters['workshop_id'] ?? null)) {
            $query->where('workshop_id', (string) $filters['workshop_id']);
        }
        if (filled($filters['search'] ?? null)) {
            $term = '%'.trim((string) $filters['search']).'%';
            $query->where(static function ($q) use ($term): void {
                $q->where('job_card_number', 'like', $term)
                    ->orWhere('reported_issues', 'like', $term)
                    ->orWhereHas('vehicle', static fn ($vq) => $vq->where('registration_number', 'like', $term));
            });
        }

        return $query->orderByDesc('start_date')
            ->orderByDesc('created_at');
    }

    public function findForCompany(Company $company, string $jobCardId): JobCard
    {
        return JobCard::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->with([
                'vehicle',
                'workshop.vendor',
                'workshop.associatedStore',
                'category',
                'driver',
                'trip.lorryReceipt',
                'tasks.taskMaster',
                'partItems.sparePart',
                'partItems.store',
                'labourCharges.vendor',
                'assetOperations',
                'nextServiceSchedule',
                'vendorPayments',
            ])
            ->whereKey($jobCardId)
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<UploadedFile>  $files
     */
    public function create(User $actor, Company $company, Branch $branch, array $payload, array $files = []): JobCard
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_JOB_CARD_CREATE,
            'workshop_job_cards',
            requireMutation: true,
        );

        /** @var Vehicle $vehicle */
        $vehicle = Vehicle::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey((string) $payload['vehicle_id'])->firstOrFail();
        if ($vehicle->ownership !== VehicleOwnership::Own) {
            throw ValidationException::withMessages(['vehicle_id' => 'Job Cards apply only to Company-owned vehicles.']);
        }

        /** @var Workshop $workshop */
        $workshop = Workshop::query()->where('company_id', $company->id)->where('is_active', true)->whereNull('deleted_at')->whereKey((string) $payload['workshop_id'])->firstOrFail();

        $odo = FleetDecimal::scale((string) $payload['opening_odometer_km'], 1);
        $current = $this->odometer->currentOdometer($vehicle);
        if ($current !== null && bccomp($odo, $current, 1) === -1) {
            throw ValidationException::withMessages(['opening_odometer_km' => "Opening odometer ({$odo}) cannot be below vehicle odometer ({$current})."]);
        }

        $startDate = CarbonImmutable::parse((string) ($payload['start_date'] ?? CompanyBusinessClock::today($company)))->toDateString();
        $categoryId = null;
        if (filled($payload['maintenance_category_id'] ?? null)) {
            $categoryId = MaintenanceCategory::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey((string) $payload['maintenance_category_id'])->firstOrFail()->id;
        }

        $scheduleId = null;
        if (filled($payload['service_schedule_id'] ?? null)) {
            $scheduleId = VehicleServiceSchedule::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey((string) $payload['service_schedule_id'])->firstOrFail()->id;
        }

        $tripId = null;
        if (filled($payload['trip_id'] ?? null)) {
            $tripId = Trip::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey((string) $payload['trip_id'])->firstOrFail()->id;
        }

        $driverId = null;
        if (filled($payload['driver_party_id'] ?? null)) {
            $driverId = Party::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey((string) $payload['driver_party_id'])->firstOrFail()->id;
        }

        $sourceMaintId = null;
        if (filled($payload['source_maintenance_record_id'] ?? null)) {
            $sourceMaintId = VehicleMaintenanceRecord::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey((string) $payload['source_maintenance_record_id'])->firstOrFail()->id;
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use (
            $actor, $company, $resolvedBranch, $vehicle, $workshop, $odo, $startDate, $categoryId, $scheduleId, $tripId, $driverId, $sourceMaintId, $payload, $files,
        ): JobCard {
            return $this->auditedTransaction->run(function () use (
                $actor, $company, $resolvedBranch, $vehicle, $workshop, $odo, $startDate, $categoryId, $scheduleId, $tripId, $driverId, $sourceMaintId, $payload, $files,
            ): JobCard {
                $number = $this->numbers->next(
                    $company->id,
                    DocumentNumberType::JobCard,
                    $resolvedBranch->id,
                    documentDate: $startDate,
                );
                $jobCard = JobCard::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $vehicle->branch_id ?? $resolvedBranch->id,
                    'vehicle_id' => $vehicle->id,
                    'workshop_id' => $workshop->id,
                    'job_card_number' => $number,
                    'workflow_type' => (string) ($payload['workflow_type'] ?? 'corrective'),
                    'status' => JobCardStatus::Pending->value,
                    'priority' => (string) ($payload['priority'] ?? 'normal'),
                    'maintenance_category_id' => $categoryId,
                    'service_schedule_id' => $scheduleId,
                    'source_maintenance_record_id' => $sourceMaintId,
                    'trip_id' => $tripId,
                    'driver_party_id' => $driverId,
                    'assigned_to_name' => filled($payload['assigned_to_name'] ?? null) ? trim((string) $payload['assigned_to_name']) : null,
                    'reported_issues' => trim((string) $payload['reported_issues']),
                    'opening_odometer_km' => $odo,
                    'start_date' => $startDate,
                    'expected_completion_date' => filled($payload['expected_completion_date'] ?? null)
                        ? CarbonImmutable::parse((string) $payload['expected_completion_date'])->toDateString()
                        : null,
                    'estimated_parts_cost' => FleetDecimal::scale((string) ($payload['estimated_parts_cost'] ?? '0'), 2),
                    'estimated_labour_cost' => FleetDecimal::scale((string) ($payload['estimated_labour_cost'] ?? '0'), 2),
                    'estimated_external_cost' => FleetDecimal::scale((string) ($payload['estimated_external_cost'] ?? '0'), 2),
                    'expense_attribution' => (string) ($payload['expense_attribution'] ?? ($tripId !== null ? 'trip_attributed' : 'company_direct')),
                    'remarks' => filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : null,
                    'created_by_user_id' => (int) $actor->id,
                ]);

                foreach ((array) ($payload['tasks'] ?? []) as $i => $taskRow) {
                    if (! is_array($taskRow) || ! filled($taskRow['task_title'] ?? null)) {
                        continue;
                    }
                    $this->createTaskRow($actor, $company, $jobCard, $taskRow, $i + 1);
                }

                if ($sourceMaintId !== null) {
                    VehicleMaintenanceRecord::query()->whereKey($sourceMaintId)->update(['job_card_id' => $jobCard->id]);
                }

                $this->syncVehicleOperationalStatus($vehicle);

                foreach ($files as $file) {
                    $this->attachments->uploadAndAttach(
                        actor: $actor,
                        company: $company,
                        branch: $resolvedBranch,
                        parentType: DocumentParentTypes::JOB_CARD,
                        parentId: $jobCard->id,
                        upload: $file,
                        documentType: 'workshop_evidence',
                        label: 'Job Card Opening Evidence',
                        remark: "Uploaded with Job Card {$jobCard->job_card_number}",
                    );
                }

                $this->audit->write(
                    AuditAction::Created,
                    JobCard::class,
                    $jobCard->id,
                    remark: "Created Job Card {$jobCard->job_card_number} for {$vehicle->registration_number}",
                    after: $jobCard->toArray(),
                );

                return $jobCard->fresh(['tasks', 'workshop', 'vehicle']) ?? $jobCard;
            });
        });
    }

    public function startWork(User $actor, Company $company, Branch $branch, JobCard $jobCard): JobCard
    {
        $this->assertManageable($actor, $company, $branch, $jobCard);

        return $this->auditedTransaction->run(function () use ($company, $jobCard): JobCard {
            $locked = $this->lockJobCardForUpdate($company, $jobCard->id);
            if ($locked->status->isTerminal()) {
                throw ValidationException::withMessages(['status' => 'Cannot start a terminal Job Card.']);
            }

            $before = $locked->toArray();
            $locked->forceFill(['status' => JobCardStatus::InProgress->value])->save();
            $this->audit->write(AuditAction::Updated, JobCard::class, $locked->id, remark: 'Job Card started', before: $before, after: $locked->toArray());
            $this->syncVehicleOperationalStatus($locked->vehicle()->firstOrFail());

            return $locked;
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function addTask(User $actor, Company $company, Branch $branch, JobCard $jobCard, array $payload): JobCardTask
    {
        $this->assertManageable($actor, $company, $branch, $jobCard);

        return $this->auditedTransaction->run(function () use ($actor, $company, $jobCard, $payload): JobCardTask {
            $locked = $this->lockJobCardForUpdate($company, $jobCard->id);
            $this->assertNotFinanciallyLocked($locked);

            $seq = ((int) JobCardTask::query()->where('job_card_id', $locked->id)->whereNull('deleted_at')->max('sequence_no')) + 1;

            return $this->createTaskRow($actor, $company, $locked, $payload, $seq);
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function completeTask(User $actor, Company $company, Branch $branch, JobCard $jobCard, JobCardTask $task, array $payload): JobCardTask
    {
        $this->assertManageable($actor, $company, $branch, $jobCard);
        if ($task->job_card_id !== $jobCard->id) {
            throw ValidationException::withMessages(['task' => 'Task does not belong to this Job Card.']);
        }

        return $this->auditedTransaction->run(function () use ($actor, $company, $jobCard, $task, $payload): JobCardTask {
            $lockedJobCard = $this->lockJobCardForUpdate($company, $jobCard->id);
            $this->assertNotFinanciallyLocked($lockedJobCard);

            $lockedTask = JobCardTask::query()
                ->where('job_card_id', $lockedJobCard->id)
                ->whereNull('deleted_at')
                ->whereKey($task->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedTask->status === JobCardTaskStatus::Completed && $lockedJobCard->is_financially_finalized) {
                throw ValidationException::withMessages(['task' => 'Completed tasks cannot be changed after financial finalization.']);
            }

            $before = $lockedTask->toArray();
            $lockedTask->forceFill([
                'status' => JobCardTaskStatus::Completed->value,
                'observations' => filled($payload['observations'] ?? null) ? trim((string) $payload['observations']) : $lockedTask->observations,
                'actual_work_done' => filled($payload['actual_work_done'] ?? null) ? trim((string) $payload['actual_work_done']) : $lockedTask->actual_work_done,
                'actual_hours' => filled($payload['actual_hours'] ?? null) ? FleetDecimal::scale((string) $payload['actual_hours'], 2) : $lockedTask->actual_hours,
                'completed_at' => CarbonImmutable::now(),
                'completed_by_user_id' => (int) $actor->id,
            ])->save();
            $this->audit->write(AuditAction::Updated, JobCardTask::class, $lockedTask->id, remark: "Completed task [{$lockedTask->task_title}]", before: $before, after: $lockedTask->toArray());

            return $lockedTask;
        });
    }

    /**
     * Reserve and/or issue spare parts to Job Card using weighted-average valuation (§64).
     *
     * @param  array{store_id: string, spare_part_id: string, quantity: numeric-string|float|int, reserve_only?: bool, remarks?: string|null}  $payload
     */
    public function issuePart(User $actor, Company $company, Branch $branch, JobCard $jobCard, array $payload): JobCardPartItem
    {
        $resolvedBranch = $this->assertManageable($actor, $company, $branch, $jobCard);
        $this->fleetAccess->assertCapabilityAndPermission($actor, $company, $resolvedBranch, PermissionCodes::FLEET_INVENTORY_ISSUE, 'spare_parts_inventory', true);

        /** @var FleetStore $store */
        $store = FleetStore::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey((string) $payload['store_id'])->firstOrFail();
        /** @var SparePart $part */
        $part = SparePart::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey((string) $payload['spare_part_id'])->firstOrFail();
        $qty = FleetDecimal::scale((string) $payload['quantity'], 3);
        if (bccomp($qty, '0.000', 3) !== 1) {
            throw ValidationException::withMessages(['quantity' => 'Quantity must be greater than zero.']);
        }

        $reserveOnly = (bool) ($payload['reserve_only'] ?? false);
        $issueDate = CompanyBusinessClock::today($company);

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $jobCard, $store, $part, $qty, $reserveOnly, $issueDate, $payload): JobCardPartItem {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $jobCard, $store, $part, $qty, $reserveOnly, $issueDate, $payload): JobCardPartItem {
                $locked = $this->lockJobCardForUpdate($company, $jobCard->id);
                $this->assertNotFinanciallyLocked($locked);

                $reservation = $this->stockLedger->reserve(
                    $actor,
                    $company,
                    $resolvedBranch,
                    $store,
                    $part,
                    $qty,
                    JobCard::class,
                    $locked->id,
                    "Reserved for {$locked->job_card_number}",
                );

                $item = JobCardPartItem::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $resolvedBranch->id,
                    'job_card_id' => $locked->id,
                    'store_id' => $store->id,
                    'spare_part_id' => $part->id,
                    'stock_reservation_id' => $reservation->id,
                    'requested_qty' => $qty,
                    'reserved_qty' => $qty,
                    'issued_qty' => '0.000',
                    'returned_qty' => '0.000',
                    'consumed_qty' => '0.000',
                    'unit_cost' => '0.000000',
                    'total_cost' => '0.00',
                    'remarks' => filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : null,
                    'created_by_user_id' => (int) $actor->id,
                ]);

                if (! $reserveOnly) {
                    $movement = $this->stockLedger->postOutbound(
                        actor: $actor,
                        company: $company,
                        branch: $resolvedBranch,
                        store: $store,
                        part: $part,
                        transactionType: StockTransactionType::JobCardIssue,
                        quantity: $qty,
                        transactionDate: $issueDate,
                        sourceType: JobCard::class,
                        sourceId: $locked->id,
                        sourceDocumentNumber: $locked->job_card_number,
                        remarks: "Issued to {$locked->job_card_number}",
                        reservationId: $reservation->id,
                    );

                    $trip = $locked->trip_id !== null
                        ? Trip::query()->where('company_id', $company->id)->whereKey($locked->trip_id)->first()
                        : null;
                    $this->accounting->postStockConsumption(
                        movement: $movement,
                        actor: $actor,
                        vehicleId: $locked->vehicle_id,
                        trip: $trip,
                    );

                    $item->forceFill([
                        'issued_qty' => $qty,
                        'consumed_qty' => $qty,
                        'reserved_qty' => '0.000',
                        'unit_cost' => FleetDecimal::scale((string) $movement->unit_cost, 6),
                        'total_cost' => FleetDecimal::scale((string) $movement->total_value, 2),
                        'issue_movement_id' => $movement->id,
                    ])->save();
                }

                if ($locked->status === JobCardStatus::Pending) {
                    $locked->forceFill(['status' => JobCardStatus::InProgress->value])->save();
                }

                $this->recalculateCosts($locked);
                $this->audit->write(AuditAction::Created, JobCardPartItem::class, $item->id, remark: "Parts for {$locked->job_card_number}", after: $item->toArray());

                return $item->fresh(['sparePart', 'store']) ?? $item;
            });
        });
    }

    /**
     * Return unused issued parts at original issue valuation (§64, §92).
     *
     * @param  array{quantity: numeric-string|float|int, remarks?: string|null}  $payload
     */
    public function returnPart(User $actor, Company $company, Branch $branch, JobCard $jobCard, JobCardPartItem $item, array $payload): JobCardPartItem
    {
        $resolvedBranch = $this->assertManageable($actor, $company, $branch, $jobCard);
        if ($item->job_card_id !== $jobCard->id) {
            throw ValidationException::withMessages(['item' => 'Part line does not belong to this Job Card.']);
        }

        $qty = FleetDecimal::scale((string) $payload['quantity'], 3);
        if (bccomp($qty, '0.000', 3) !== 1) {
            throw ValidationException::withMessages(['quantity' => 'Return quantity must be greater than zero.']);
        }

        /** @var FleetStore $store */
        $store = FleetStore::query()->findOrFail($item->store_id);
        /** @var SparePart $part */
        $part = SparePart::query()->findOrFail($item->spare_part_id);
        $issueDate = CompanyBusinessClock::today($company);

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $jobCard, $item, $store, $part, $qty, $issueDate, $payload): JobCardPartItem {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $jobCard, $item, $store, $part, $qty, $issueDate, $payload): JobCardPartItem {
                $lockedJobCard = $this->lockJobCardForUpdate($company, $jobCard->id);
                $this->assertNotFinanciallyLocked($lockedJobCard);

                $lockedItem = JobCardPartItem::query()
                    ->where('job_card_id', $lockedJobCard->id)
                    ->whereKey($item->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $returnable = bcsub(
                    FleetDecimal::scale((string) $lockedItem->issued_qty, 3),
                    FleetDecimal::scale((string) $lockedItem->returned_qty, 3),
                    3,
                );
                if (bccomp($qty, $returnable, 3) === 1) {
                    throw ValidationException::withMessages(['quantity' => "Return quantity must be between 0.001 and {$returnable}."]);
                }

                $movement = $this->stockLedger->postInbound(
                    actor: $actor,
                    company: $company,
                    branch: $resolvedBranch,
                    store: $store,
                    part: $part,
                    transactionType: StockTransactionType::JobCardReturn,
                    quantity: $qty,
                    unitCost: FleetDecimal::scale((string) $lockedItem->unit_cost, 6),
                    transactionDate: $issueDate,
                    sourceType: JobCard::class,
                    sourceId: $lockedJobCard->id,
                    sourceDocumentNumber: $lockedJobCard->job_card_number,
                    remarks: filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : "Returned from {$lockedJobCard->job_card_number}",
                );

                $trip = $lockedJobCard->trip_id !== null
                    ? Trip::query()->where('company_id', $company->id)->whereKey($lockedJobCard->trip_id)->first()
                    : null;
                $this->accounting->postStockReturn(
                    movement: $movement,
                    actor: $actor,
                    vehicleId: $lockedJobCard->vehicle_id,
                    trip: $trip,
                );

                $newReturned = bcadd(FleetDecimal::scale((string) $lockedItem->returned_qty, 3), $qty, 3);
                $newConsumed = bcsub(FleetDecimal::scale((string) $lockedItem->issued_qty, 3), $newReturned, 3);
                $newTotal = FleetDecimal::round(bcmul($newConsumed, FleetDecimal::scale((string) $lockedItem->unit_cost, 6), 10), 2);

                $lockedItem->forceFill([
                    'returned_qty' => $newReturned,
                    'consumed_qty' => $newConsumed,
                    'total_cost' => $newTotal,
                    'return_movement_id' => $movement->id,
                ])->save();

                $this->recalculateCosts($lockedJobCard);
                $this->audit->write(AuditAction::Updated, JobCardPartItem::class, $lockedItem->id, remark: "Returned {$qty} to store from {$lockedJobCard->job_card_number}", after: $lockedItem->toArray());

                return $lockedItem;
            });
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function addLabourCharge(User $actor, Company $company, Branch $branch, JobCard $jobCard, array $payload): JobCardLabourCharge
    {
        $this->assertManageable($actor, $company, $branch, $jobCard);

        $type = (string) $payload['charge_type'];
        if (! in_array($type, ['internal_labour', 'external_labour', 'external_service', 'other'], true)) {
            throw ValidationException::withMessages(['charge_type' => 'Invalid labour/service charge type.']);
        }

        $isEstimate = (bool) ($payload['is_estimated_only'] ?? false);
        $actual = FleetDecimal::scale((string) ($payload['actual_amount'] ?? ($isEstimate ? '0' : ($payload['estimated_amount'] ?? '0'))), 2);
        $estimated = FleetDecimal::scale((string) ($payload['estimated_amount'] ?? $actual), 2);

        $vendorId = null;
        if (filled($payload['vendor_party_id'] ?? null)) {
            $vendorId = Party::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey((string) $payload['vendor_party_id'])->firstOrFail()->id;
        }

        return $this->auditedTransaction->run(function () use ($actor, $company, $jobCard, $type, $estimated, $actual, $isEstimate, $vendorId, $payload): JobCardLabourCharge {
            $locked = $this->lockJobCardForUpdate($company, $jobCard->id);
            $this->assertNotFinanciallyLocked($locked);

            $charge = JobCardLabourCharge::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'job_card_id' => $locked->id,
                'charge_type' => $type,
                'description' => trim((string) $payload['description']),
                'technician_or_vendor_name' => filled($payload['technician_or_vendor_name'] ?? null) ? trim((string) $payload['technician_or_vendor_name']) : null,
                'vendor_party_id' => $vendorId,
                'hours' => filled($payload['hours'] ?? null) ? FleetDecimal::scale((string) $payload['hours'], 2) : null,
                'rate' => FleetDecimal::scale((string) ($payload['rate'] ?? '0'), 2),
                'estimated_amount' => $estimated,
                'actual_amount' => $isEstimate ? '0.00' : $actual,
                'is_estimated_only' => $isEstimate,
                'created_by_user_id' => (int) $actor->id,
            ]);

            $this->recalculateCosts($locked);
            $this->audit->write(AuditAction::Created, JobCardLabourCharge::class, $charge->id, remark: "Labour/service on {$locked->job_card_number}", after: $charge->toArray());

            return $charge;
        });
    }

    /**
     * Perform tyre/battery lifecycle ops through authoritative services and record Job Card bridge (§65).
     *
     * @param  array<string, mixed>  $payload
     */
    public function performAssetOperation(User $actor, Company $company, Branch $branch, JobCard $jobCard, array $payload): JobCardAssetOperation
    {
        $resolvedBranch = $this->assertManageable($actor, $company, $branch, $jobCard);

        $domain = (string) $payload['asset_domain'];
        $op = (string) $payload['operation_type'];
        $odo = FleetDecimal::scale((string) ($payload['odometer_km'] ?? $jobCard->opening_odometer_km), 1);

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $jobCard, $domain, $op, $odo, $payload): JobCardAssetOperation {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $jobCard, $domain, $op, $odo, $payload): JobCardAssetOperation {
                $locked = $this->lockJobCardForUpdate($company, $jobCard->id);
                $this->assertNotFinanciallyLocked($locked);

                /** @var Vehicle $vehicle */
                $vehicle = $locked->vehicle()->firstOrFail();
                $assetId = (string) $payload['asset_id'];
                $secondaryId = filled($payload['secondary_asset_id'] ?? null) ? (string) $payload['secondary_asset_id'] : null;
                $position = (string) ($payload['position_key'] ?? '');
                $summary = '';

                if ($domain === 'tyre') {
                    /** @var Tyre $tyre */
                    $tyre = Tyre::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey($assetId)->firstOrFail();
                    $summary = match ($op) {
                        'install' => (function () use ($actor, $company, $resolvedBranch, $tyre, $vehicle, $position, $odo, $payload): string {
                            $this->tyres->install($actor, $company, $resolvedBranch, $tyre, $vehicle, $position, [
                                'installed_at' => (string) ($payload['event_date'] ?? CompanyBusinessClock::today($company)),
                                'odometer_km' => $odo,
                                'condition' => $payload['condition'] ?? null,
                                'remarks' => $payload['remarks'] ?? null,
                            ]);

                            return "Installed tyre {$tyre->internal_number} at {$position}";
                        })(),
                        'remove' => (function () use ($actor, $company, $resolvedBranch, $tyre, $odo, $payload): string {
                            $this->tyres->remove($actor, $company, $resolvedBranch, $tyre, [
                                'removed_at' => (string) ($payload['event_date'] ?? CompanyBusinessClock::today($company)),
                                'odometer_km' => $odo,
                                'removal_reason' => (string) ($payload['removal_reason'] ?? 'Job Card Removal'),
                                'next_destination' => (string) ($payload['destination'] ?? 'in_stock'),
                                'return_store_id' => $payload['return_store_id'] ?? null,
                                'condition' => $payload['condition'] ?? null,
                                'remarks' => $payload['remarks'] ?? null,
                            ]);

                            return "Removed tyre {$tyre->internal_number}";
                        })(),
                        'replace' => (function () use ($actor, $company, $resolvedBranch, $tyre, $vehicle, $odo, $payload, $secondaryId): string {
                            if ($secondaryId === null) {
                                throw ValidationException::withMessages(['secondary_asset_id' => 'Replacement tyre is required.']);
                            }
                            /** @var Tyre $replacement */
                            $replacement = Tyre::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey($secondaryId)->firstOrFail();
                            $this->tyres->replace(
                                $actor,
                                $company,
                                $resolvedBranch,
                                $vehicle,
                                $tyre,
                                $replacement,
                                [
                                    'removed_at' => (string) ($payload['event_date'] ?? CompanyBusinessClock::today($company)),
                                    'odometer_km' => $odo,
                                    'removal_reason' => (string) ($payload['removal_reason'] ?? 'Job Card Replacement'),
                                    'next_destination' => (string) ($payload['destination'] ?? 'in_stock'),
                                    'return_store_id' => $payload['return_store_id'] ?? null,
                                    'condition' => $payload['condition'] ?? null,
                                    'remarks' => $payload['remarks'] ?? null,
                                ],
                                [
                                    'installed_at' => (string) ($payload['event_date'] ?? CompanyBusinessClock::today($company)),
                                    'odometer_km' => $odo,
                                    'condition' => $payload['condition'] ?? null,
                                    'remarks' => $payload['remarks'] ?? null,
                                ],
                            );

                            return "Replaced tyre {$tyre->internal_number} with {$replacement->internal_number}";
                        })(),
                        'rotate' => (function () use ($actor, $company, $resolvedBranch, $vehicle, $odo, $payload): string {
                            $this->tyres->rotate($actor, $company, $resolvedBranch, $vehicle, [
                                'from_position_key' => (string) ($payload['from_position_key'] ?? ''),
                                'to_position_key' => (string) ($payload['to_position_key'] ?? ''),
                                'rotation_date' => (string) ($payload['event_date'] ?? CompanyBusinessClock::today($company)),
                                'odometer_km' => $odo,
                                'condition' => $payload['condition'] ?? null,
                                'remarks' => $payload['remarks'] ?? null,
                            ]);

                            return 'Rotated tyres on vehicle via Job Card';
                        })(),
                        default => throw ValidationException::withMessages(['operation_type' => 'Unsupported tyre operation.']),
                    };
                } elseif ($domain === 'battery') {
                    /** @var Battery $battery */
                    $battery = Battery::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey($assetId)->firstOrFail();
                    $summary = match ($op) {
                        'install' => (function () use ($actor, $company, $resolvedBranch, $battery, $vehicle, $position, $odo, $payload): string {
                            $this->batteries->install($actor, $company, $resolvedBranch, $battery, $vehicle, $position, [
                                'installed_at' => (string) ($payload['event_date'] ?? CompanyBusinessClock::today($company)),
                                'odometer_km' => $odo,
                                'condition' => $payload['condition'] ?? null,
                                'remarks' => $payload['remarks'] ?? null,
                            ]);

                            return "Installed battery {$battery->internal_number} at {$position}";
                        })(),
                        'remove' => (function () use ($actor, $company, $resolvedBranch, $battery, $odo, $payload): string {
                            $this->batteries->remove($actor, $company, $resolvedBranch, $battery, [
                                'removed_at' => (string) ($payload['event_date'] ?? CompanyBusinessClock::today($company)),
                                'odometer_km' => $odo,
                                'removal_reason' => (string) ($payload['removal_reason'] ?? 'Job Card Removal'),
                                'next_destination' => (string) ($payload['destination'] ?? 'in_stock'),
                                'return_store_id' => $payload['return_store_id'] ?? null,
                                'condition' => $payload['condition'] ?? null,
                                'remarks' => $payload['remarks'] ?? null,
                            ]);

                            return "Removed battery {$battery->internal_number}";
                        })(),
                        'replace' => (function () use ($actor, $company, $resolvedBranch, $battery, $vehicle, $odo, $payload, $secondaryId): string {
                            if ($secondaryId === null) {
                                throw ValidationException::withMessages(['secondary_asset_id' => 'Replacement battery is required.']);
                            }
                            /** @var Battery $replacement */
                            $replacement = Battery::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey($secondaryId)->firstOrFail();
                            $this->batteries->replace(
                                $actor,
                                $company,
                                $resolvedBranch,
                                $vehicle,
                                $battery,
                                $replacement,
                                [
                                    'removed_at' => (string) ($payload['event_date'] ?? CompanyBusinessClock::today($company)),
                                    'odometer_km' => $odo,
                                    'removal_reason' => (string) ($payload['removal_reason'] ?? 'Job Card Replacement'),
                                    'next_destination' => (string) ($payload['destination'] ?? 'in_stock'),
                                    'return_store_id' => $payload['return_store_id'] ?? null,
                                    'condition' => $payload['condition'] ?? null,
                                    'remarks' => $payload['remarks'] ?? null,
                                ],
                                [
                                    'installed_at' => (string) ($payload['event_date'] ?? CompanyBusinessClock::today($company)),
                                    'odometer_km' => $odo,
                                    'condition' => $payload['condition'] ?? null,
                                    'remarks' => $payload['remarks'] ?? null,
                                ],
                            );

                            return "Replaced battery {$battery->internal_number} with {$replacement->internal_number}";
                        })(),
                        default => throw ValidationException::withMessages(['operation_type' => 'Unsupported battery operation.']),
                    };
                } else {
                    throw ValidationException::withMessages(['asset_domain' => 'Asset domain must be tyre or battery.']);
                }

                $bridge = JobCardAssetOperation::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'job_card_id' => $locked->id,
                    'asset_domain' => $domain,
                    'operation_type' => $op,
                    'asset_id' => $assetId,
                    'secondary_asset_id' => $secondaryId,
                    'vehicle_id' => $vehicle->id,
                    'position_key' => $position !== '' ? $position : 'n/a',
                    'odometer_km' => $odo,
                    'summary' => $summary,
                    'performed_by_user_id' => (int) $actor->id,
                ]);

                $this->audit->write(AuditAction::Created, JobCardAssetOperation::class, $bridge->id, remark: $summary, after: $bridge->toArray());

                return $bridge;
            });
        });
    }

    /**
     * Complete Job Card with consolidated checks + mandatory next-service prompt (§67, §52).
     *
     * @param  array<string, mixed>  $payload
     * @param  list<UploadedFile>  $files
     */
    public function complete(User $actor, Company $company, Branch $branch, JobCard $jobCard, array $payload, array $files = []): JobCard
    {
        $resolvedBranch = $this->assertManageable($actor, $company, $branch, $jobCard, PermissionCodes::FLEET_MAINTENANCE_COMPLETE);
        $closingOdo = FleetDecimal::scale((string) $payload['closing_odometer_km'], 1);
        $completedDate = CarbonImmutable::parse((string) ($payload['completed_date'] ?? CompanyBusinessClock::today($company)))->toDateString();

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $jobCard, $closingOdo, $completedDate, $payload, $files): JobCard {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $jobCard, $closingOdo, $completedDate, $payload, $files): JobCard {
                $locked = $this->lockJobCardForUpdate($company, $jobCard->id);

                if ($locked->status === JobCardStatus::Completed) {
                    throw ValidationException::withMessages(['status' => 'Job Card is already completed.']);
                }
                if ($locked->status === JobCardStatus::Cancelled) {
                    throw ValidationException::withMessages(['status' => 'Cancelled Job Cards cannot be completed.']);
                }

                $openTasks = JobCardTask::query()
                    ->where('job_card_id', $locked->id)
                    ->whereNull('deleted_at')
                    ->whereNotIn('status', [JobCardTaskStatus::Completed->value, JobCardTaskStatus::Skipped->value])
                    ->count();
                if ($openTasks > 0 && ! (bool) ($payload['force_incomplete_tasks'] ?? false)) {
                    throw ValidationException::withMessages(['tasks' => 'Complete or skip all maintenance tasks before Job Card completion.']);
                }

                $unreturned = JobCardPartItem::query()
                    ->where('job_card_id', $locked->id)
                    ->whereColumn('reserved_qty', '>', 'issued_qty')
                    ->count();
                if ($unreturned > 0) {
                    throw ValidationException::withMessages(['parts' => 'Release or issue all reserved spare parts before completion.']);
                }

                /** @var Vehicle $vehicle */
                $vehicle = $locked->vehicle()->firstOrFail();
                $current = $this->odometer->currentOdometer($vehicle);
                if ($current !== null && bccomp($closingOdo, $current, 1) === -1) {
                    throw ValidationException::withMessages(['closing_odometer_km' => "Closing odometer ({$closingOdo}) cannot be below vehicle odometer ({$current})."]);
                }

                // Finalize any estimated-only charges that now have actual amounts
                foreach ((array) ($payload['finalize_charges'] ?? []) as $row) {
                    if (! is_array($row) || ! filled($row['id'] ?? null)) {
                        continue;
                    }
                    $charge = JobCardLabourCharge::query()->where('job_card_id', $locked->id)->whereKey((string) $row['id'])->first();
                    if ($charge === null) {
                        continue;
                    }
                    $charge->forceFill([
                        'actual_amount' => FleetDecimal::scale((string) ($row['actual_amount'] ?? $charge->estimated_amount), 2),
                        'is_estimated_only' => false,
                    ])->save();
                }

                if (filled($payload['vendor_invoice_number'] ?? null)) {
                    $locked->forceFill([
                        'vendor_invoice_number' => trim((string) $payload['vendor_invoice_number']),
                        'vendor_invoice_date' => filled($payload['vendor_invoice_date'] ?? null)
                            ? CarbonImmutable::parse((string) $payload['vendor_invoice_date'])->toDateString()
                            : $completedDate,
                        'warranty_months' => isset($payload['warranty_months']) ? max(0, (int) $payload['warranty_months']) : $locked->warranty_months,
                        'warranty_notes' => filled($payload['warranty_notes'] ?? null) ? trim((string) $payload['warranty_notes']) : $locked->warranty_notes,
                    ])->save();
                }

                $this->lockJobCardPartItems($locked->id);
                $locked = $locked->fresh() ?? $locked;
                $this->recalculateCosts($locked);

                // Release leftover active reservations
                foreach ($locked->partItems()->with('stockReservation')->get() as $item) {
                    if ($item->stockReservation !== null && $item->stockReservation->status === 'active') {
                        $this->stockLedger->releaseReservation($actor, $company, $resolvedBranch, $item->stockReservation, 'Released on Job Card completion');
                        $item->forceFill(['reserved_qty' => '0.000'])->save();
                    }
                }

                $scheduleNext = (bool) ($payload['schedule_next_service'] ?? false);
                $nextSchedule = $this->schedules->completeAndScheduleNext(
                    $actor,
                    $company,
                    $resolvedBranch,
                    $vehicle,
                    $completedDate,
                    $closingOdo,
                    $locked->serviceSchedule,
                    $locked->id,
                    $scheduleNext,
                    is_array($payload['next_service'] ?? null) ? $payload['next_service'] : [],
                );

                $before = $locked->toArray();
                $locked->forceFill([
                    'status' => JobCardStatus::Completed->value,
                    'completed_date' => $completedDate,
                    'closing_odometer_km' => $closingOdo,
                    'next_service_schedule_id' => $nextSchedule?->id,
                    'completion_remarks' => filled($payload['completion_remarks'] ?? null) ? trim((string) $payload['completion_remarks']) : null,
                    'is_financially_finalized' => true,
                ])->save();

                $this->odometer->recordReading(
                    company: $company,
                    branch: $resolvedBranch,
                    vehicle: $vehicle,
                    actor: $actor,
                    odometerKm: $closingOdo,
                    eventType: 'job_card_complete',
                    sourceType: JobCard::class,
                    sourceId: $locked->id,
                    remark: "Job Card {$locked->job_card_number} completion",
                );
                $this->recordFinancialSettlementIfApplicable($actor, $company, $resolvedBranch, $locked->fresh() ?? $locked, $completedDate, $payload);
                $this->syncVehicleOperationalStatus($vehicle);

                foreach ($files as $file) {
                    $this->attachments->uploadAndAttach(
                        actor: $actor,
                        company: $company,
                        branch: $resolvedBranch,
                        parentType: DocumentParentTypes::JOB_CARD,
                        parentId: $locked->id,
                        upload: $file,
                        documentType: 'workshop_invoice',
                        label: 'Job Card Completion Document',
                        remark: "Uploaded on completion of {$locked->job_card_number}",
                    );
                }

                $this->audit->write(AuditAction::Updated, JobCard::class, $locked->id, remark: "Completed Job Card {$locked->job_card_number}", before: $before, after: $locked->toArray());

                return $locked->fresh(['tasks', 'partItems', 'labourCharges', 'assetOperations', 'nextServiceSchedule']) ?? $locked;
            });
        });
    }

    /**
     * Cancel an incomplete Job Card without inventing phantom stock (P10-INV-001).
     *
     * Inventory states are preserved distinctly: reserved → released; issued unused → returned;
     * consumed / scrapped → not restored. Completed or financially finalized cards cannot be
     * cancelled here — use an authorized correction/reversal. Asset operations require force
     * plus a corrective note so physical tyre/battery assignments are not left inconsistent.
     *
     * @param  array{force?: bool, corrective_note?: string|null}  $payload
     */
    public function cancel(User $actor, Company $company, Branch $branch, JobCard $jobCard, string $reason, array $payload = []): JobCard
    {
        $resolvedBranch = $this->assertManageable($actor, $company, $branch, $jobCard);
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['cancelled_reason' => 'Cancellation remarks are mandatory.']);
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $jobCard, $reason, $payload): JobCard {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $jobCard, $reason, $payload): JobCard {
                $locked = $this->lockJobCardForUpdate($company, $jobCard->id);

                if ($locked->status === JobCardStatus::Cancelled) {
                    return $locked;
                }

                if ($locked->status === JobCardStatus::Completed || $locked->is_financially_finalized) {
                    throw ValidationException::withMessages([
                        'job_card' => 'Completed or financially finalized Job Cards cannot be cancelled. Use authorized correction or reversal instead.',
                    ]);
                }

                $hasAssetOps = JobCardAssetOperation::query()->where('job_card_id', $locked->id)->exists();
                $forceCancel = (bool) ($payload['force'] ?? false);
                if ($hasAssetOps && ! $forceCancel) {
                    throw ValidationException::withMessages([
                        'asset_operations' => 'Reverse tyre/battery asset operations before cancelling this Job Card, or submit an authorized force cancellation.',
                    ]);
                }
                if ($forceCancel && trim((string) ($payload['corrective_note'] ?? '')) === '') {
                    throw ValidationException::withMessages([
                        'corrective_note' => 'A corrective note is required when force-cancelling a Job Card with asset operations.',
                    ]);
                }

                $today = CompanyBusinessClock::today($company);
                $cancelRemark = trim($reason);
                if ($forceCancel) {
                    $cancelRemark .= ' | Force cancel corrective note: '.trim((string) ($payload['corrective_note'] ?? ''));
                }

                foreach ($locked->partItems()->with(['sparePart', 'store', 'stockReservation'])->orderBy('id')->lockForUpdate()->get() as $item) {
                    if ($item->stockReservation !== null && $item->stockReservation->status === 'active') {
                        $this->stockLedger->releaseReservation($actor, $company, $resolvedBranch, $item->stockReservation, 'Released on Job Card cancellation');
                        $item->forceFill(['reserved_qty' => '0.000'])->save();
                    }

                    $returnable = $this->unusedIssuedReturnableQty($item);
                    if (bccomp($returnable, '0.000', 3) !== 1) {
                        continue;
                    }

                    $movement = $this->stockLedger->postInbound(
                        actor: $actor,
                        company: $company,
                        branch: $resolvedBranch,
                        store: $item->store,
                        part: $item->sparePart,
                        transactionType: StockTransactionType::JobCardReturn,
                        quantity: $returnable,
                        unitCost: FleetDecimal::scale((string) $item->unit_cost, 6),
                        transactionDate: $today,
                        sourceType: JobCard::class,
                        sourceId: $locked->id,
                        sourceDocumentNumber: $locked->job_card_number,
                        remarks: "Returned unused parts on cancel {$locked->job_card_number}",
                    );

                    $trip = $locked->trip_id !== null
                        ? Trip::query()->where('company_id', $company->id)->whereKey($locked->trip_id)->first()
                        : null;
                    $this->accounting->postStockReturn(
                        movement: $movement,
                        actor: $actor,
                        vehicleId: $locked->vehicle_id,
                        trip: $trip,
                    );

                    $newReturned = bcadd(FleetDecimal::scale((string) $item->returned_qty, 3), $returnable, 3);
                    $newConsumed = bcsub(FleetDecimal::scale((string) $item->issued_qty, 3), $newReturned, 3);
                    $newTotal = FleetDecimal::round(bcmul($newConsumed, FleetDecimal::scale((string) $item->unit_cost, 6), 10), 2);

                    $item->forceFill([
                        'returned_qty' => $newReturned,
                        'consumed_qty' => $newConsumed,
                        'total_cost' => $newTotal,
                        'return_movement_id' => $movement->id,
                        'reserved_qty' => '0.000',
                    ])->save();
                }

                $before = $locked->toArray();
                $this->accounting->reverseJobCard($locked, $actor, "Cancelled Job Card: {$cancelRemark}");
                $locked->forceFill([
                    'status' => JobCardStatus::Cancelled->value,
                    'cancelled_reason' => $cancelRemark,
                    'cancelled_at' => CarbonImmutable::now(),
                    'actual_parts_cost' => '0.00',
                    'actual_internal_labour_cost' => '0.00',
                    'actual_external_service_cost' => '0.00',
                    'actual_other_cost' => '0.00',
                    'actual_total_cost' => '0.00',
                    'is_financially_finalized' => false,
                ])->save();

                $this->syncVehicleOperationalStatus($locked->vehicle()->firstOrFail());
                $this->audit->write(AuditAction::Updated, JobCard::class, $locked->id, remark: "Cancelled Job Card: {$cancelRemark}", before: $before, after: $locked->toArray());

                return $locked;
            });
        });
    }

    /**
     * Build UnifiedPdfRenderer document payload for Job Card / Task Sheet / Parts Issue / Completion Summary.
     *
     * @return array<string, mixed>
     */
    public function printDocument(Company $company, Branch $branch, JobCard $jobCard, string $variant = 'job_card'): array
    {
        $jobCard->loadMissing(['vehicle', 'workshop.vendor', 'tasks', 'partItems.sparePart', 'partItems.store', 'labourCharges', 'assetOperations']);

        $title = match ($variant) {
            'job_card_task_sheet' => 'Maintenance Task Sheet',
            'spare_parts_issue' => 'Spare Parts Issue',
            'service_completion' => 'Service Completion Summary',
            default => 'Job Card',
        };

        $meta = [
            ['label' => 'Job Card No', 'value' => $jobCard->job_card_number],
            ['label' => 'Vehicle', 'value' => $jobCard->vehicle->registration_number],
            ['label' => 'Workshop', 'value' => $jobCard->workshop->name],
            ['label' => 'Status', 'value' => $jobCard->status->label()],
            ['label' => 'Start Date', 'value' => $jobCard->start_date->toDateString()],
            ['label' => 'Opening Odo', 'value' => (string) $jobCard->opening_odometer_km.' km'],
        ];

        $tables = [];
        if ($variant !== 'spare_parts_issue') {
            $taskRows = [];
            foreach ($jobCard->tasks as $task) {
                $taskRows[] = [
                    (string) $task->sequence_no,
                    $task->task_title,
                    $task->status->label(),
                    $task->actual_work_done ?? $task->observations ?? '',
                ];
            }
            $tables[] = [
                'title' => 'Maintenance Tasks',
                'columns' => [
                    ['label' => '#', 'width' => 0.08],
                    ['label' => 'Task', 'width' => 0.42],
                    ['label' => 'Status', 'width' => 0.15],
                    ['label' => 'Work / Observations', 'width' => 0.35],
                ],
                'rows' => $taskRows,
            ];
        }

        if ($variant !== 'job_card_task_sheet') {
            $partRows = [];
            foreach ($jobCard->partItems as $item) {
                $partRows[] = [
                    $item->sparePart->part_code,
                    $item->sparePart->name,
                    $item->store->name,
                    (string) $item->issued_qty,
                    (string) $item->returned_qty,
                    (string) $item->consumed_qty,
                    '₹'.number_format((float) $item->total_cost, 2),
                ];
            }
            $tables[] = [
                'title' => 'Spare Parts',
                'columns' => [
                    ['label' => 'Code', 'width' => 0.12],
                    ['label' => 'Part', 'width' => 0.28],
                    ['label' => 'Store', 'width' => 0.16],
                    ['label' => 'Issued', 'width' => 0.1],
                    ['label' => 'Returned', 'width' => 0.1],
                    ['label' => 'Consumed', 'width' => 0.1],
                    ['label' => 'Cost', 'width' => 0.14],
                ],
                'rows' => $partRows,
            ];
        }

        $summary = [
            ['label' => 'Parts Cost', 'value' => '₹'.number_format((float) $jobCard->actual_parts_cost, 2)],
            ['label' => 'Internal Labour', 'value' => '₹'.number_format((float) $jobCard->actual_internal_labour_cost, 2)],
            ['label' => 'External Services', 'value' => '₹'.number_format((float) $jobCard->actual_external_service_cost, 2)],
            ['label' => 'Other', 'value' => '₹'.number_format((float) $jobCard->actual_other_cost, 2)],
            ['label' => 'Total', 'value' => '₹'.number_format((float) $jobCard->actual_total_cost, 2)],
        ];

        return [
            'document_type' => $variant,
            'template_key' => 'standard',
            'paper_size' => 'A4',
            'orientation' => 'portrait',
            'company' => [
                'name' => $company->name,
                'gstin' => $company->gstin,
                'address' => $company->registered_address,
            ],
            'branch' => ['name' => $branch->name],
            'pages' => [[
                'header_banner' => $title.' — '.$jobCard->job_card_number,
                'meta_pairs' => $meta,
                'tables' => $tables,
                'summary_rows' => $summary,
                'notes' => array_values(array_filter([
                    $jobCard->reported_issues,
                    $jobCard->completion_remarks,
                    $jobCard->remarks,
                ])),
                'footer_left' => 'TruckBill Fleet Workshop Document',
                'footer_right' => 'For '.$company->name,
            ]],
        ];
    }

    private function lockJobCardForUpdate(Company $company, string $jobCardId): JobCard
    {
        /** @var JobCard $locked */
        $locked = JobCard::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->whereKey($jobCardId)
            ->lockForUpdate()
            ->firstOrFail();

        return $locked;
    }

    /**
     * @return Collection<int, JobCardPartItem>
     */
    private function lockJobCardPartItems(string $jobCardId): Collection
    {
        return JobCardPartItem::query()
            ->where('job_card_id', $jobCardId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * @return numeric-string
     */
    private function unusedIssuedReturnableQty(JobCardPartItem $item): string
    {
        $issued = FleetDecimal::scale((string) $item->issued_qty, 3);
        $returned = FleetDecimal::scale((string) $item->returned_qty, 3);
        $consumed = FleetDecimal::scale((string) $item->consumed_qty, 3);

        return bcsub(bcsub($issued, $returned, 3), $consumed, 3);
    }

    private function assertManageable(User $actor, Company $company, Branch $branch, JobCard $jobCard, string $permission = PermissionCodes::FLEET_JOB_CARD_MANAGE): Branch
    {
        $resolved = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            $permission,
            'workshop_job_cards',
            requireMutation: true,
        );

        $this->fleetAccess->assertJobCardAccessible($actor, $company, $resolved, $jobCard);

        return $resolved;
    }

    private function assertNotFinanciallyLocked(JobCard $jobCard): void
    {
        if ($jobCard->is_financially_finalized || $jobCard->status === JobCardStatus::Completed) {
            throw ValidationException::withMessages(['job_card' => 'Completed/financially finalized Job Cards cannot be mutated. Cancel and reverse instead.']);
        }
        if ($jobCard->status === JobCardStatus::Cancelled) {
            throw ValidationException::withMessages(['job_card' => 'Cancelled Job Cards cannot be mutated.']);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createTaskRow(User $actor, Company $company, JobCard $jobCard, array $payload, int $sequence): JobCardTask
    {
        $taskMasterId = null;
        $title = trim((string) ($payload['task_title'] ?? ''));
        $instructions = filled($payload['instructions'] ?? null) ? trim((string) $payload['instructions']) : null;

        if (filled($payload['maintenance_task_id'] ?? null)) {
            $master = MaintenanceTaskMaster::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey((string) $payload['maintenance_task_id'])->firstOrFail();
            $taskMasterId = $master->id;
            if ($title === '') {
                $title = $master->name;
            }
            $instructions ??= $master->standard_instructions;
        }

        if ($title === '') {
            throw ValidationException::withMessages(['task_title' => 'Task title is required.']);
        }

        return JobCardTask::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $company->id,
            'job_card_id' => $jobCard->id,
            'sequence_no' => $sequence,
            'maintenance_task_id' => $taskMasterId,
            'task_title' => $title,
            'instructions' => $instructions,
            'status' => JobCardTaskStatus::Pending->value,
            'assigned_technician' => filled($payload['assigned_technician'] ?? null) ? trim((string) $payload['assigned_technician']) : null,
            'estimated_hours' => filled($payload['estimated_hours'] ?? null) ? FleetDecimal::scale((string) $payload['estimated_hours'], 2) : null,
        ]);
    }

    private function recalculateCosts(JobCard $jobCard): void
    {
        $parts = (string) JobCardPartItem::query()->where('job_card_id', $jobCard->id)->sum('total_cost');
        $internal = (string) JobCardLabourCharge::query()->where('job_card_id', $jobCard->id)->whereNull('deleted_at')->where('charge_type', 'internal_labour')->where('is_estimated_only', false)->sum('actual_amount');
        $external = (string) JobCardLabourCharge::query()->where('job_card_id', $jobCard->id)->whereNull('deleted_at')->whereIn('charge_type', ['external_labour', 'external_service'])->where('is_estimated_only', false)->sum('actual_amount');
        $other = (string) JobCardLabourCharge::query()->where('job_card_id', $jobCard->id)->whereNull('deleted_at')->where('charge_type', 'other')->where('is_estimated_only', false)->sum('actual_amount');

        $partsScaled = FleetDecimal::scale($parts, 2);
        $internalScaled = FleetDecimal::scale($internal, 2);
        $externalScaled = FleetDecimal::scale($external, 2);
        $otherScaled = FleetDecimal::scale($other, 2);
        $total = bcadd(bcadd(bcadd($partsScaled, $internalScaled, 2), $externalScaled, 2), $otherScaled, 2);

        $jobCard->forceFill([
            'actual_parts_cost' => $partsScaled,
            'actual_internal_labour_cost' => $internalScaled,
            'actual_external_service_cost' => $externalScaled,
            'actual_other_cost' => $otherScaled,
            'actual_total_cost' => $total,
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function recordFinancialSettlementIfApplicable(User $actor, Company $company, Branch $branch, JobCard $jobCard, string $paymentDate, array $payload): void
    {
        $payable = bcadd(FleetDecimal::scale((string) $jobCard->actual_external_service_cost, 2), FleetDecimal::scale((string) $jobCard->actual_other_cost, 2), 2);
        // External labour is also payable when not estimated-only
        $externalLabour = FleetDecimal::scale((string) JobCardLabourCharge::query()
            ->where('job_card_id', $jobCard->id)
            ->whereNull('deleted_at')
            ->where('charge_type', 'external_labour')
            ->where('is_estimated_only', false)
            ->sum('actual_amount'), 2);
        $payable = bcadd($payable, $externalLabour, 2);

        if (bccomp($payable, '0.00', 2) !== 1) {
            return;
        }

        if ($jobCard->expense_attribution === 'driver_paid' && $jobCard->driver_party_id !== null && $jobCard->driver_advance_entry_id === null) {
            $entry = $this->driverAdvances->record($company, $branch, $actor, [
                'driver_party_id' => $jobCard->driver_party_id,
                'trip_id' => $jobCard->trip_id,
                'entry_date' => $paymentDate,
                'entry_type' => 'settlement',
                'amount' => FleetDecimal::scale($payable, 2),
                'payment_mode' => 'adjustment',
                'reference' => $jobCard->job_card_number,
                'remark' => "Driver-paid Job Card {$jobCard->job_card_number}",
                'skip_accounting' => true,
            ]);
            $jobCard->forceFill([
                'driver_advance_entry_id' => $entry->id,
                'payment_status' => 'paid',
                'paid_amount' => FleetDecimal::scale($payable, 2),
            ])->save();

            $this->accounting->postJobCardExternalCharges($jobCard->fresh() ?? $jobCard, $actor);

            return;
        }

        $this->accounting->postJobCardExternalCharges($jobCard, $actor);

        $workshop = $jobCard->workshop()->firstOrFail();
        $vendorId = $workshop->vendor_party_id;
        $paidInput = FleetDecimal::scale((string) ($payload['paid_amount'] ?? '0'), 2);
        if ($vendorId !== null && bccomp($paidInput, '0.00', 2) === 1 && filled($payload['bank_cash_account_id'] ?? null)) {
            /** @var BankCashAccount $acct */
            $acct = BankCashAccount::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey((string) $payload['bank_cash_account_id'])->firstOrFail();
            $modeLabel = str_contains(strtolower((string) $acct->account_kind), 'cash') ? 'cash' : 'bank';
            if (filled($payload['payment_mode_id'] ?? null)) {
                $pm = PaymentMode::query()->where('is_active', true)->whereKey((string) $payload['payment_mode_id'])->first();
                if ($pm !== null) {
                    $modeLabel = str_contains(strtolower($pm->name), 'cash') ? 'cash' : 'bank';
                }
            }

            $payment = VendorExpensePayment::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'vendor_party_id' => $vendorId,
                'job_card_id' => $jobCard->id,
                'payment_date' => $paymentDate,
                'amount' => $paidInput,
                'payment_mode' => $modeLabel,
                'bank_cash_account_id' => $acct->id,
                'reference' => $jobCard->vendor_invoice_number ?? $jobCard->job_card_number,
                'remark' => "Payment for Job Card {$jobCard->job_card_number}",
                'created_by_user_id' => (int) $actor->id,
            ]);
            $this->accounting->postVendorPayment($payment, $actor);

            $jobCard->forceFill([
                'paid_amount' => $paidInput,
                'payment_status' => bccomp($paidInput, FleetDecimal::scale($payable, 2), 2) >= 0 ? 'paid' : 'partial',
            ])->save();
        } elseif ($vendorId !== null && $workshop->workshop_type === WorkshopType::External) {
            $jobCard->forceFill(['payment_status' => 'credit'])->save();
        }
    }

    private function syncVehicleOperationalStatus(Vehicle $vehicle): void
    {
        $hasOpenJc = JobCard::query()
            ->where('vehicle_id', $vehicle->id)
            ->whereNull('deleted_at')
            ->whereIn('status', [
                JobCardStatus::Pending->value,
                JobCardStatus::InProgress->value,
                JobCardStatus::AwaitingParts->value,
                JobCardStatus::OnHold->value,
            ])
            ->exists();

        $hasOpenMaint = false;
        if (Schema::hasTable('vehicle_maintenance_records')) {
            $hasOpenMaint = VehicleMaintenanceRecord::query()
                ->where('vehicle_id', $vehicle->id)
                ->whereNull('deleted_at')
                ->whereIn('status', ['reported', 'in_progress', 'awaiting_parts'])
                ->exists();
        }

        $status = match (true) {
            $hasOpenJc || $hasOpenMaint => VehicleOperationalStatus::UnderMaintenance,
            default => VehicleOperationalStatus::Available,
        };

        if ($vehicle->operational_status !== $status) {
            $vehicle->forceFill(['operational_status' => $status->value])->save();
        }
    }
}
