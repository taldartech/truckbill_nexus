<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Maintenance;

use App\Domains\Master\Support\MasterAccess;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleetAssets\Enums\ServiceScheduleStatus;
use App\Domains\OwnFleetAssets\Odometer\VehicleOdometerService;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use App\Domains\Rbac\PermissionCodes;
use App\Models\Branch;
use App\Models\Company;
use App\Models\MaintenanceCategory;
use App\Models\MaintenanceTaskMaster;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleServiceSchedule;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Multi-Schedule Vehicle Preventive Service Planning & Derived Status Engine (§48, §52–§56).
 */
final class ServiceScheduleService
{
    public function __construct(
        private readonly FleetAssetAccess $fleetAccess = new FleetAssetAccess,
        private readonly MasterAccess $masterAccess = new MasterAccess,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly VehicleOdometerService $odometer = new VehicleOdometerService,
    ) {}

    /**
     * @param  array{
     *     search?: string|null,
     *     vehicle_id?: string|null,
     *     status?: string|null,
     *     per_page?: int|null,
     * }  $filters
     * @return LengthAwarePaginator<int, VehicleServiceSchedule>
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

        $query = VehicleServiceSchedule::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->with(['vehicle', 'category', 'task']);

        if ($accessibleBranches !== null) {
            $query->where(static function ($q) use ($accessibleBranches): void {
                $q->whereNull('branch_id')->orWhereIn('branch_id', $accessibleBranches);
            });
        } elseif ($branch !== null) {
            $query->where(static function ($q) use ($resolvedBranch): void {
                $q->whereNull('branch_id')->orWhere('branch_id', $resolvedBranch->id);
            });
        }

        if (filled($filters['vehicle_id'] ?? null)) {
            $query->where('vehicle_id', (string) $filters['vehicle_id']);
        }

        if (filled($filters['search'] ?? null)) {
            $term = '%'.trim((string) $filters['search']).'%';
            $query->where(static function ($q) use ($term): void {
                $q->where('schedule_title', 'like', $term)
                    ->orWhereHas('vehicle', static fn ($vq) => $vq->where('registration_number', 'like', $term));
            });
        }

        $today = CompanyBusinessClock::today($company);
        $paginator = $query->orderByRaw('CASE WHEN next_due_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('next_due_date')
            ->orderByDesc('created_at')
            ->paginate(max(1, min(100, (int) ($filters['per_page'] ?? 25))));

        foreach ($paginator->items() as $schedule) {
            $this->syncDerivedStatus($schedule, $today);
        }

        return $paginator;
    }

    /**
     * Evaluates authoritative due/overdue state without mutating unrelated schedules (§54–§55).
     */
    public function evaluateStatus(VehicleServiceSchedule $schedule, string $today): ServiceScheduleStatus
    {
        if (in_array($schedule->status, [ServiceScheduleStatus::Completed, ServiceScheduleStatus::Cancelled], true)) {
            return $schedule->status;
        }

        $todayDate = CarbonImmutable::parse($today)->startOfDay();
        $vehicle = $schedule->relationLoaded('vehicle') ? $schedule->vehicle : Vehicle::query()->find($schedule->vehicle_id);
        $currentOdo = $vehicle !== null ? $this->odometer->currentOdometer($vehicle) : null;

        $isDateOverdue = $schedule->next_due_date !== null && $schedule->next_due_date->startOfDay()->lessThan($todayDate);
        $isDateDue = $schedule->next_due_date !== null
            && ! $isDateOverdue
            && $schedule->next_due_date->startOfDay()->lessThanOrEqualTo($todayDate->addDays(max(0, $schedule->lead_days)));

        $isKmOverdue = false;
        $isKmDue = false;
        if ($schedule->next_due_odometer_km !== null && $currentOdo !== null) {
            $nextOdo = FleetDecimal::scale((string) $schedule->next_due_odometer_km, 1);
            $leadThreshold = bcsub($nextOdo, FleetDecimal::scale((string) $schedule->lead_km, 1), 1);
            if (bccomp($currentOdo, $nextOdo, 1) >= 0) {
                $isKmOverdue = true;
            } elseif (bccomp($currentOdo, $leadThreshold, 1) >= 0) {
                $isKmDue = true;
            }
        }

        if ($schedule->schedule_basis === 'both') {
            if ($isDateOverdue && $isKmOverdue) {
                return ServiceScheduleStatus::Overdue;
            }
            if (($isDateOverdue || $isDateDue) && ($isKmOverdue || $isKmDue)) {
                return ServiceScheduleStatus::Due;
            }
            // Also if either threshold is already breached past due, report Due so operators aren't blind
            if ($isDateOverdue || $isKmOverdue) {
                return ServiceScheduleStatus::Due;
            }

            return ServiceScheduleStatus::Upcoming;
        }

        if ($isDateOverdue || $isKmOverdue) {
            return ServiceScheduleStatus::Overdue;
        }

        if ($isDateDue || $isKmDue) {
            return ServiceScheduleStatus::Due;
        }

        return ServiceScheduleStatus::Upcoming;
    }

    public function syncDerivedStatus(VehicleServiceSchedule $schedule, string $today): VehicleServiceSchedule
    {
        $derived = $this->evaluateStatus($schedule, $today);
        if ($schedule->status !== $derived) {
            $schedule->forceFill(['status' => $derived->value])->save();
        }

        return $schedule;
    }

    /**
     * @param  array{
     *     vehicle_id: string,
     *     maintenance_category_id?: string|null,
     *     maintenance_task_id?: string|null,
     *     schedule_title: string,
     *     schedule_basis?: string|null,
     *     interval_days?: int|null,
     *     interval_km?: numeric-string|float|int|null,
     *     lead_days?: int|null,
     *     lead_km?: numeric-string|float|int|null,
     *     last_service_date?: string|null,
     *     last_service_odometer_km?: numeric-string|float|int|null,
     *     next_due_date?: string|null,
     *     next_due_odometer_km?: numeric-string|float|int|null,
     *     service_instructions?: string|null,
     *     reminder_preferences?: array<string, bool>|null,
     * }  $payload
     */
    public function create(User $actor, Company $company, ?Branch $branch, array $payload): VehicleServiceSchedule
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_MAINTENANCE_SCHEDULE,
            'maintenance_management',
            requireMutation: true,
        );

        /** @var Vehicle $vehicle */
        $vehicle = Vehicle::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey((string) $payload['vehicle_id'])->firstOrFail();
        if ($vehicle->ownership !== VehicleOwnership::Own) {
            throw ValidationException::withMessages(['vehicle_id' => 'Service schedules apply only to Owned vehicles.']);
        }

        $basis = (string) ($payload['schedule_basis'] ?? 'first_of');
        if (! in_array($basis, ['date', 'kilometres', 'both', 'first_of'], true)) {
            throw ValidationException::withMessages(['schedule_basis' => 'Invalid schedule basis.']);
        }

        [$categoryId, $taskId] = $this->resolveCategoryAndTask($company, $payload);

        $today = CompanyBusinessClock::today($company);
        $lastDate = filled($payload['last_service_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['last_service_date'])->toDateString()
            : null;
        $lastOdo = filled($payload['last_service_odometer_km'] ?? null)
            ? FleetDecimal::scale((string) $payload['last_service_odometer_km'], 1)
            : null;

        $intervalDays = isset($payload['interval_days']) && (int) $payload['interval_days'] > 0
            ? (int) $payload['interval_days']
            : null;
        $rawIntervalKm = $payload['interval_km'] ?? null;
        $intervalKm = filled($rawIntervalKm) && bccomp(FleetDecimal::scale((string) $rawIntervalKm, 1), '0.0', 1) === 1
            ? FleetDecimal::scale((string) $rawIntervalKm, 1)
            : null;

        $nextDate = filled($payload['next_due_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['next_due_date'])->toDateString()
            : ($intervalDays !== null && $lastDate !== null
                ? CarbonImmutable::parse($lastDate)->addDays($intervalDays)->toDateString()
                : ($intervalDays !== null ? CarbonImmutable::parse($today)->addDays($intervalDays)->toDateString() : null));

        $baseOdo = $lastOdo ?? $this->odometer->currentOdometer($vehicle);
        $nextOdo = filled($payload['next_due_odometer_km'] ?? null)
            ? FleetDecimal::scale((string) $payload['next_due_odometer_km'], 1)
            : ($intervalKm !== null && $baseOdo !== null
                ? bcadd($baseOdo, $intervalKm, 1)
                : null);

        if ($nextDate === null && $nextOdo === null) {
            throw ValidationException::withMessages([
                'next_due_date' => 'Provide either a Next Due Date / Interval Days or Next Due Odometer / Interval KM.',
            ]);
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use (
            $actor,
            $company,
            $resolvedBranch,
            $vehicle,
            $categoryId,
            $taskId,
            $basis,
            $intervalDays,
            $intervalKm,
            $lastDate,
            $lastOdo,
            $nextDate,
            $nextOdo,
            $today,
            $payload,
        ): VehicleServiceSchedule {
            return $this->auditedTransaction->run(function () use (
                $actor,
                $company,
                $resolvedBranch,
                $vehicle,
                $categoryId,
                $taskId,
                $basis,
                $intervalDays,
                $intervalKm,
                $lastDate,
                $lastOdo,
                $nextDate,
                $nextOdo,
                $today,
                $payload,
            ): VehicleServiceSchedule {
                $schedule = VehicleServiceSchedule::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $vehicle->branch_id ?? $resolvedBranch->id,
                    'vehicle_id' => $vehicle->id,
                    'maintenance_category_id' => $categoryId,
                    'maintenance_task_id' => $taskId,
                    'schedule_title' => trim((string) $payload['schedule_title']),
                    'schedule_basis' => $basis,
                    'interval_days' => $intervalDays,
                    'interval_km' => $intervalKm,
                    'lead_days' => max(0, (int) ($payload['lead_days'] ?? 7)),
                    'lead_km' => FleetDecimal::scale((string) ($payload['lead_km'] ?? '500.0'), 1),
                    'last_service_date' => $lastDate,
                    'last_service_odometer_km' => $lastOdo,
                    'next_due_date' => $nextDate,
                    'next_due_odometer_km' => $nextOdo,
                    'service_instructions' => filled($payload['service_instructions'] ?? null) ? trim((string) $payload['service_instructions']) : null,
                    'reminder_preferences' => $payload['reminder_preferences'] ?? [
                        'notify_upcoming' => true,
                        'notify_due' => true,
                        'notify_overdue' => true,
                    ],
                    'status' => ServiceScheduleStatus::Upcoming->value,
                    'created_by_user_id' => (int) $actor->id,
                ]);

                $schedule->setRelation('vehicle', $vehicle);
                $this->syncDerivedStatus($schedule, $today);

                $this->audit->write(
                    AuditAction::Created,
                    VehicleServiceSchedule::class,
                    $schedule->id,
                    remark: "Scheduled [{$schedule->schedule_title}] for {$vehicle->registration_number}",
                    after: $schedule->toArray(),
                );

                return $schedule;
            });
        });
    }

    /**
     * Marks ONLY the completed schedule closed and creates the next schedule cleanly using authoritative completion date/odo (§52–§54).
     *
     * @param  array<string, mixed>  $nextPayload
     */
    public function completeAndScheduleNext(
        User $actor,
        Company $company,
        Branch $branch,
        Vehicle $vehicle,
        string $completedDate,
        string $completedOdometerKm,
        ?VehicleServiceSchedule $completedSchedule,
        string $sourceMaintenanceId,
        bool $scheduleNext,
        array $nextPayload = [],
    ): ?VehicleServiceSchedule {
        if ($completedSchedule !== null && $completedSchedule->company_id === $company->id && ! in_array($completedSchedule->status, [ServiceScheduleStatus::Completed, ServiceScheduleStatus::Cancelled], true)) {
            $before = $completedSchedule->toArray();
            $completedSchedule->forceFill([
                'status' => ServiceScheduleStatus::Completed->value,
                'completed_at' => CarbonImmutable::parse($completedDate),
                'completed_by_maintenance_id' => $sourceMaintenanceId,
            ])->save();

            $this->audit->write(
                AuditAction::Updated,
                VehicleServiceSchedule::class,
                $completedSchedule->id,
                remark: "Completed schedule via maintenance [{$sourceMaintenanceId}]",
                before: $before,
                after: $completedSchedule->toArray(),
            );
        }

        if (! $scheduleNext) {
            return null;
        }

        $intervalDays = isset($nextPayload['interval_days']) && (int) $nextPayload['interval_days'] > 0
            ? (int) $nextPayload['interval_days']
            : $completedSchedule?->interval_days;

        $rawNextIntervalKm = $nextPayload['interval_km'] ?? null;
        $intervalKm = filled($rawNextIntervalKm) && bccomp(FleetDecimal::scale((string) $rawNextIntervalKm, 1), '0.0', 1) === 1
            ? FleetDecimal::scale((string) $rawNextIntervalKm, 1)
            : ($completedSchedule !== null && $completedSchedule->interval_km !== null
                ? FleetDecimal::scale((string) $completedSchedule->interval_km, 1)
                : null);

        $nextDate = filled($nextPayload['next_due_date'] ?? null)
            ? CarbonImmutable::parse((string) $nextPayload['next_due_date'])->toDateString()
            : ($intervalDays !== null ? CarbonImmutable::parse($completedDate)->addDays($intervalDays)->toDateString() : null);

        $nextOdo = filled($nextPayload['next_due_odometer_km'] ?? null)
            ? FleetDecimal::scale((string) $nextPayload['next_due_odometer_km'], 1)
            : ($intervalKm !== null ? bcadd(FleetDecimal::scale($completedOdometerKm, 1), $intervalKm, 1) : null);

        if ($nextDate === null && $nextOdo === null) {
            throw ValidationException::withMessages([
                'next_due_date' => 'Provide Next Service Date/Interval Days or Next Service Odometer/Interval KM when scheduling next service.',
            ]);
        }

        $title = filled($nextPayload['schedule_title'] ?? null)
            ? trim((string) $nextPayload['schedule_title'])
            : ($completedSchedule !== null ? $completedSchedule->schedule_title : 'Next Scheduled Service');

        $next = VehicleServiceSchedule::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $company->id,
            'branch_id' => $vehicle->branch_id ?? $branch->id,
            'vehicle_id' => $vehicle->id,
            'maintenance_category_id' => $nextPayload['maintenance_category_id'] ?? $completedSchedule?->maintenance_category_id,
            'maintenance_task_id' => $nextPayload['maintenance_task_id'] ?? $completedSchedule?->maintenance_task_id,
            'schedule_title' => $title,
            'schedule_basis' => (string) ($nextPayload['schedule_basis'] ?? ($completedSchedule !== null ? $completedSchedule->schedule_basis : 'first_of')),
            'interval_days' => $intervalDays,
            'interval_km' => $intervalKm,
            'lead_days' => max(0, (int) ($nextPayload['lead_days'] ?? ($completedSchedule !== null ? $completedSchedule->lead_days : 7))),
            'lead_km' => FleetDecimal::scale((string) ($nextPayload['lead_km'] ?? ($completedSchedule !== null ? $completedSchedule->lead_km : '500.0')), 1),
            'last_service_date' => CarbonImmutable::parse($completedDate),
            'last_service_odometer_km' => $completedOdometerKm,
            'next_due_date' => $nextDate !== null ? CarbonImmutable::parse($nextDate) : null,
            'next_due_odometer_km' => $nextOdo,
            'service_instructions' => filled($nextPayload['service_instructions'] ?? null)
                ? trim((string) $nextPayload['service_instructions'])
                : $completedSchedule?->service_instructions,
            'reminder_preferences' => $nextPayload['reminder_preferences'] ?? ($completedSchedule !== null ? $completedSchedule->reminder_preferences : null) ?? [
                'notify_upcoming' => true,
                'notify_due' => true,
                'notify_overdue' => true,
            ],
            'status' => ServiceScheduleStatus::Upcoming->value,
            'created_by_user_id' => (int) $actor->id,
        ]);

        $next->setRelation('vehicle', $vehicle);
        $this->syncDerivedStatus($next, CompanyBusinessClock::today($company));

        $this->audit->write(
            AuditAction::Created,
            VehicleServiceSchedule::class,
            $next->id,
            remark: "Next service scheduled on completion of [{$sourceMaintenanceId}]",
            after: $next->toArray(),
        );

        return $next;
    }

    public function cancel(User $actor, Company $company, ?Branch $branch, VehicleServiceSchedule $schedule, string $reason): VehicleServiceSchedule
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_MAINTENANCE_SCHEDULE,
            'maintenance_management',
            requireMutation: true,
        );

        if ($schedule->company_id !== $company->id) {
            throw ValidationException::withMessages(['schedule' => 'Schedule does not belong to company.']);
        }
        if ($schedule->status === ServiceScheduleStatus::Completed) {
            throw ValidationException::withMessages(['schedule' => 'Completed schedules cannot be cancelled.']);
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($schedule, $reason): VehicleServiceSchedule {
            return $this->auditedTransaction->run(function () use ($schedule, $reason): VehicleServiceSchedule {
                $before = $schedule->toArray();
                $schedule->forceFill([
                    'status' => ServiceScheduleStatus::Cancelled->value,
                    'cancelled_reason' => trim($reason),
                ])->save();

                $this->audit->write(
                    AuditAction::Updated,
                    VehicleServiceSchedule::class,
                    $schedule->id,
                    remark: "Cancelled service schedule: {$reason}",
                    before: $before,
                    after: $schedule->toArray(),
                );

                return $schedule;
            });
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: string|null, 1: string|null}
     */
    private function resolveCategoryAndTask(Company $company, array $payload): array
    {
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

        return [$categoryId, $taskId];
    }
}
