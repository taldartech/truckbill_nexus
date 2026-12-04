<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Reminders;

use App\Domains\Communications\OperationalNotificationBridge;
use App\Domains\OwnFleetAssets\Documents\VehicleDocumentReminderService;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\StoreStockBalance;
use App\Models\VehicleDocument;
use App\Models\VehicleServiceSchedule;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;

/**
 * Idempotent Phase 10 fleet reminder dispatcher (§113–§116).
 */
final class FleetAssetReminderDispatcher
{
    public function __construct(
        private readonly VehicleDocumentReminderService $documentReminders = new VehicleDocumentReminderService,
        private readonly OperationalNotificationBridge $bridge = new OperationalNotificationBridge,
        private readonly CompanyCapabilityResolver $capabilities = new CompanyCapabilityResolver,
    ) {}

    /**
     * @return array{documents: int, services: int, low_stock: int}
     */
    public function dispatchForCompany(Company $company): array
    {
        $docs = 0;
        $services = 0;
        $lowStock = 0;

        if ($this->capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS)) {
            $result = $this->documentReminders->dispatchDueForCompany($company);
            foreach ($result as $row) {
                $docs++;
                /** @var VehicleDocument $doc */
                $doc = $row['document'];
                $branch = $doc->branch_id !== null
                    ? Branch::query()->find($doc->branch_id)
                    : $company->branches()->whereNull('deleted_at')->first();
                $leadDays = (int) $row['lead_days'];
                $vehicle = $doc->vehicle()->first();
                $docType = $doc->documentType()->first();
                $this->bridge->fleetDocumentExpiring(
                    company: $company,
                    branch: $branch,
                    documentId: $doc->id,
                    vehicleNumber: $vehicle !== null ? $vehicle->registration_number : 'Vehicle',
                    documentType: $docType !== null ? $docType->name : 'Document',
                    expiryDate: $doc->expiry_date !== null ? $doc->expiry_date->toDateString() : '',
                    leadDays: $leadDays,
                    expired: ((int) $row['days_until_expiry']) < 0 || $leadDays === 0,
                );
            }
        }

        if ($this->capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_MAINTENANCE)) {
            $services = $this->dispatchServiceReminders($company);
        }

        if ($this->capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_INVENTORY)) {
            $lowStock = $this->dispatchLowStock($company);
        }

        return [
            'documents' => $docs,
            'services' => $services,
            'low_stock' => $lowStock,
        ];
    }

    private function dispatchServiceReminders(Company $company): int
    {
        $today = CompanyBusinessClock::today($company);
        $todayDate = CarbonImmutable::parse($today);
        $count = 0;

        $schedules = VehicleServiceSchedule::query()
            ->with(['vehicle'])
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->get();

        foreach ($schedules as $schedule) {
            $prefs = is_array($schedule->reminder_preferences) ? $schedule->reminder_preferences : [];
            $severity = $this->resolveServiceSeverity($schedule, $todayDate);
            if ($severity === null) {
                continue;
            }

            $prefKey = match ($severity) {
                'overdue' => 'notify_overdue',
                'due' => 'notify_due',
                default => 'notify_upcoming',
            };
            if (array_key_exists($prefKey, $prefs) && $prefs[$prefKey] === false) {
                continue;
            }

            $branch = filled($schedule->branch_id)
                ? Branch::query()->find($schedule->branch_id)
                : Branch::query()->where('company_id', $company->id)->whereNull('deleted_at')->first();
            if ($branch === null) {
                continue;
            }

            $this->bridge->fleetServiceReminder(
                company: $company,
                branch: $branch,
                scheduleId: $schedule->id,
                vehicleNumber: $schedule->vehicle->registration_number,
                scheduleTitle: $schedule->schedule_title,
                severity: $severity,
                nextDueDate: $schedule->next_due_date !== null ? $schedule->next_due_date->toDateString() : null,
                nextDueOdometer: $schedule->next_due_odometer_km !== null ? (string) $schedule->next_due_odometer_km : null,
            );
            $count++;
        }

        return $count;
    }

    private function resolveServiceSeverity(VehicleServiceSchedule $schedule, CarbonImmutable $today): ?string
    {
        $dueDate = $schedule->next_due_date;
        if ($dueDate !== null) {
            if ($dueDate->startOfDay()->lessThan($today->startOfDay())) {
                return 'overdue';
            }
            if ($dueDate->startOfDay()->equalTo($today->startOfDay())) {
                return 'due';
            }
            if ($dueDate->startOfDay()->lessThanOrEqualTo($today->addDays(7)->startOfDay())) {
                return 'upcoming';
            }
        }

        if ($schedule->next_due_odometer_km !== null) {
            $current = FleetDecimal::scale($schedule->vehicle->current_odometer_km ?? '0', 1);
            $due = FleetDecimal::scale($schedule->next_due_odometer_km, 1);
            if (bccomp($current, $due, 1) === 1) {
                return 'overdue';
            }
            if (bccomp($current, $due, 1) === 0) {
                return 'due';
            }
            $remaining = bcsub($due, $current, 1);
            if (bccomp($remaining, '1000.0', 1) !== 1) {
                return 'upcoming';
            }
        }

        return null;
    }

    private function dispatchLowStock(Company $company): int
    {
        $rows = StoreStockBalance::query()
            ->with(['store', 'sparePart'])
            ->where('store_stock_balances.company_id', $company->id)
            ->join('spare_parts', 'spare_parts.id', '=', 'store_stock_balances.spare_part_id')
            ->whereNull('spare_parts.deleted_at')
            ->where('spare_parts.reorder_level', '>', 0)
            ->whereColumn('store_stock_balances.physical_qty', '<=', 'spare_parts.reorder_level')
            ->select('store_stock_balances.*')
            ->limit(200)
            ->get();

        $count = 0;
        foreach ($rows as $balance) {
            $store = $balance->store;
            $part = $balance->sparePart;
            if ($store === null || $part === null) {
                continue;
            }

            $branch = filled($store->branch_id)
                ? Branch::query()->find($store->branch_id)
                : Branch::query()->where('company_id', $company->id)->whereNull('deleted_at')->first();
            if ($branch === null) {
                continue;
            }

            $this->bridge->fleetStockLow(
                company: $company,
                branch: $branch,
                balanceId: $balance->id,
                partCode: $part->part_code,
                partName: $part->name,
                storeName: $store->name,
                quantity: FleetDecimal::scale($balance->physical_qty, 3),
            );
            $count++;
        }

        return $count;
    }
}
