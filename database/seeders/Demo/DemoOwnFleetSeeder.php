<?php

namespace Database\Seeders\Demo;

use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleet\Enums\TripTimingPerformance;
use App\Models\LorryReceipt;
use App\Models\Trip;
use App\Models\TripDrop;
use App\Models\TripExpense;
use App\Models\TripPickup;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class DemoOwnFleetSeeder
{
    /**
     * 20-slot deterministic profit distribution:
     * 4 high (20%), 7 normal (35%), 4 low (20%), 2 break_even (10%), 3 loss (15%).
     *
     * @var array<int, string>
     */
    private const PROFIT_BUCKETS = [
        'high', 'high', 'high', 'high',
        'normal', 'normal', 'normal', 'normal', 'normal', 'normal', 'normal',
        'low', 'low', 'low', 'low',
        'break_even', 'break_even',
        'loss', 'loss', 'loss',
    ];

    /**
     * Seed 2 months (previous month + current month to today) of OwnFleet trips,
     * bilties, expenses/diesel, and idle vehicle distributions.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function run(array $context): array
    {
        mt_srand(20261216);

        $today = Carbon::today();
        $periodStart = $today->copy()->subMonthNoOverflow()->startOfMonth();
        $companies = $context['companies'] ?? [];
        $branchesByCompany = $context['branches'] ?? [];
        $masters = $context['masters'] ?? [];

        $createdTrips = [];
        $createdLrs = [];
        $createdExpenses = [];

        $lrCounter = 1;
        $tripCounter = 0;

        foreach ($companies as $companyEntry) {
            $companyId = $this->extractId($companyEntry);
            if (! $companyId || ! $this->hasOwnFleet($companyEntry)) {
                continue;
            }

            $branches = $branchesByCompany[$companyId] ?? $this->extractNested($companyEntry, 'branches', []);
            if (empty($branches)) {
                continue;
            }

            $companyMasters = $masters[$companyId] ?? $masters;
            $vehicles = $this->ownVehicles($companyMasters['vehicles'] ?? []);
            $drivers = $companyMasters['drivers'] ?? [];
            $customers = $companyMasters['customers'] ?? [];
            $stations = $companyMasters['stations'] ?? [];
            $users = $companyMasters['users'] ?? [];
            $expenseCategories = $companyMasters['expense_categories'] ?? [];
            $paymentModes = $companyMasters['payment_modes'] ?? [];
            $bankAccounts = $companyMasters['bank_cash_accounts'] ?? [];

            if (empty($vehicles) || empty($customers) || count($stations) < 2) {
                continue;
            }

            $actorId = $this->extractId($users[0] ?? null);
            $dieselCategoryId = $this->findCategoryId($expenseCategories, 'diesel');
            $otherCategoryId = $this->findCategoryId($expenseCategories, 'toll') ?? $dieselCategoryId;
            $paymentModeId = $this->extractId($paymentModes[0] ?? null);
            $bankAccountId = $this->extractId($bankAccounts[0] ?? null);

            // Partition vehicles into idle buckets: 1-3d, 4-7d, 8-15d, 16-30d, 30+d
            $idleTargetDays = [2, 5, 11, 22, 35];

            foreach ($vehicles as $vIndex => $vehicle) {
                $vehicleId = $this->extractId($vehicle);
                $driverId = $this->extractId($drivers[$vIndex % max(1, count($drivers))] ?? null);
                $branchId = $this->extractId($branches[$vIndex % count($branches)]);
                $idleDays = $idleTargetDays[$vIndex % count($idleTargetDays)];

                // Last completed trip ends $idleDays ago (clamped to periodStart)
                $lastTripEnd = $today->copy()->subDays($idleDays);
                if ($lastTripEnd->lt($periodStart)) {
                    $lastTripEnd = $periodStart->copy()->addDays(2);
                }

                // Generate 3 historical completed trips + 1 recent trip per vehicle
                $tripDates = [
                    $periodStart->copy()->addDays(($vIndex * 3) % 10),
                    $periodStart->copy()->addDays(12 + (($vIndex * 2) % 8)),
                    $lastTripEnd->copy()->subDays(4),
                ];

                foreach ($tripDates as $tOffset => $startAt) {
                    if ($startAt->gt($today)) {
                        continue;
                    }

                    $bucket = self::PROFIT_BUCKETS[$tripCounter % count(self::PROFIT_BUCKETS)];
                    $tripType = match ($tripCounter % 4) {
                        0 => 'one_way',
                        1 => 'round_trip',
                        2 => 'multi_point',
                        default => 'one_way',
                    };
                    $isMultiCustomer = ($tripType === 'multi_point') || ($tripCounter % 5 === 0);

                    $endAt = $startAt->copy()->addDays(2);
                    if ($endAt->gt($lastTripEnd) && $tOffset === 2) {
                        $endAt = $lastTripEnd->copy();
                    }

                    $status = $endAt->gt($today) ? TripStatus::InProgress : TripStatus::Completed;
                    if ($tripCounter % 19 === 0) {
                        $status = TripStatus::Cancelled;
                    }

                    $trip = $this->createTripRecord(
                        $companyId,
                        $branchId,
                        $vehicleId,
                        $driverId,
                        $actorId,
                        $tripType,
                        $status,
                        $startAt,
                        $endAt,
                        $tripCounter
                    );
                    $createdTrips[] = $trip;

                    $lrCount = $isMultiCustomer ? 2 : 1;
                    $totalFreight = 0.0;
                    $primaryLrId = null;

                    for ($l = 0; $l < $lrCount; $l++) {
                        $customer = $customers[($tripCounter + $l) % count($customers)];
                        $fromStation = $stations[($tripCounter + $l) % count($stations)];
                        $toStation = $stations[($tripCounter + $l + 1) % count($stations)];
                        $freight = $this->freightForBucket($bucket, $lrCount);
                        $totalFreight += $freight;

                        $lr = LorryReceipt::create([
                            'id' => (string) Str::uuid(),
                            'company_id' => $companyId,
                            'branch_id' => $branchId,
                            'workflow_context' => LrWorkflowContext::OwnFleet,
                            'lr_number' => sprintf('OF-LR-%05d', $lrCounter++),
                            'lr_date' => $startAt->toDateString(),
                            'from_station_id' => $this->extractId($fromStation),
                            'to_station_id' => $this->extractId($toStation),
                            'consignor_party_id' => $this->extractId($customer),
                            'consignee_party_id' => $this->extractId($customers[($tripCounter + $l + 1) % count($customers)]),
                            'billing_customer_party_id' => $this->extractId($customer),
                            'vehicle_id' => $vehicleId,
                            'driver_party_id' => $driverId,
                            'trip_id' => $trip->id,
                            'trip_sequence_no' => $l + 1,
                            'status' => $status === TripStatus::Cancelled
                                ? LrStatus::Cancelled
                                : ($status === TripStatus::Completed ? LrStatus::Delivered : LrStatus::InTransit),
                            'goods_value' => round($freight * 4.5, 2),
                            'freight_total' => $freight,
                            'additional_charges_total' => 0,
                            'created_by_user_id' => $actorId,
                            'delivered_at' => $status === TripStatus::Completed ? $endAt : null,
                            'cancelled_at' => $status === TripStatus::Cancelled ? $startAt : null,
                        ]);

                        $createdLrs[] = $lr;
                        if ($primaryLrId === null) {
                            $primaryLrId = $lr->id;
                        }
                    }

                    $trip->update(['lorry_receipt_id' => $primaryLrId]);

                    if ($tripType === 'multi_point') {
                        $this->createMultiPointStops($trip, $stations, $tripCounter);
                    }

                    if ($status !== TripStatus::Cancelled) {
                        $expenses = $this->createTripExpenses(
                            $companyId,
                            $trip,
                            $totalFreight,
                            $bucket,
                            $startAt,
                            $dieselCategoryId,
                            $otherCategoryId,
                            $paymentModeId,
                            $bankAccountId,
                            $actorId
                        );
                        array_push($createdExpenses, ...$expenses);
                    }

                    $tripCounter++;
                }
            }
        }

        return [
            'trips' => $createdTrips,
            'lorry_receipts' => $createdLrs,
            'trip_expenses' => $createdExpenses,
        ];
    }

    private function createTripRecord(
        string $companyId,
        ?string $branchId,
        string $vehicleId,
        ?string $driverId,
        ?string $actorId,
        string $tripType,
        TripStatus $status,
        Carbon $startAt,
        Carbon $endAt,
        int $seedIndex
    ): Trip {
        $distance = 250 + (($seedIndex * 47) % 650);
        $startOdo = 45000 + ($seedIndex * 320);

        return Trip::create([
            'id' => (string) Str::uuid(),
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'status' => $status,
            'trip_type' => $tripType,
            'vehicle_id' => $vehicleId,
            'driver_party_id' => $driverId,
            'primary_driver_party_id' => $driverId,
            'starting_odometer' => $startOdo,
            'planned_starting_odometer' => $startOdo,
            'departure_at' => $startAt,
            'start_at' => $startAt,
            'ending_odometer' => $status === TripStatus::Completed ? $startOdo + $distance : null,
            'actual_arrival_at' => $status === TripStatus::Completed ? $endAt : null,
            'trip_distance' => $status === TripStatus::Completed ? $distance : null,
            'expected_distance' => $distance,
            'expected_end_at' => $endAt,
            'timing_performance' => $status === TripStatus::Completed
                ? TripTimingPerformance::OnTime
                : TripTimingPerformance::NotApplicable,
            'cancelled_at' => $status === TripStatus::Cancelled ? $startAt : null,
            'cancellation_remark' => $status === TripStatus::Cancelled ? 'Demo cancelled trip' : null,
            'created_by_user_id' => $actorId,
        ]);
    }

    /**
     * @param  array<int, mixed>  $stations
     */
    private function createMultiPointStops(Trip $trip, array $stations, int $seedIndex): void
    {
        $s1 = $this->extractId($stations[$seedIndex % count($stations)]);
        $s2 = $this->extractId($stations[($seedIndex + 1) % count($stations)]);
        $s3 = $this->extractId($stations[($seedIndex + 2) % count($stations)]);

        TripPickup::create([
            'id' => (string) Str::uuid(),
            'company_id' => $trip->company_id,
            'trip_id' => $trip->id,
            'pickup_code' => 'P1',
            'sequence_no' => 1,
            'station_id' => $s1,
        ]);

        TripDrop::create([
            'id' => (string) Str::uuid(),
            'company_id' => $trip->company_id,
            'trip_id' => $trip->id,
            'drop_code' => 'D1',
            'sequence_no' => 1,
            'station_id' => $s2,
        ]);

        TripDrop::create([
            'id' => (string) Str::uuid(),
            'company_id' => $trip->company_id,
            'trip_id' => $trip->id,
            'drop_code' => 'D2',
            'sequence_no' => 2,
            'station_id' => $s3,
        ]);
    }

    /**
     * @return array<int, TripExpense>
     */
    private function createTripExpenses(
        string $companyId,
        Trip $trip,
        float $totalFreight,
        string $bucket,
        Carbon $expenseDate,
        ?string $dieselCategoryId,
        ?string $otherCategoryId,
        ?string $paymentModeId,
        ?string $bankAccountId,
        ?string $actorId
    ): array {
        $ratio = match ($bucket) {
            'high' => 0.40,
            'normal' => 0.65,
            'low' => 0.88,
            'break_even' => 1.00,
            'loss' => 1.22,
            default => 0.65,
        };

        $targetExpense = round($totalFreight * $ratio, 2);
        $dieselAmount = round($targetExpense * 0.65, 2);
        $otherAmount = round($targetExpense - $dieselAmount, 2);
        $rate = 92.50;
        $litres = round($dieselAmount / $rate, 3);

        $diesel = TripExpense::create([
            'id' => (string) Str::uuid(),
            'company_id' => $companyId,
            'trip_id' => $trip->id,
            'expense_category_id' => $dieselCategoryId,
            'expense_date' => $expenseDate->toDateString(),
            'amount' => $dieselAmount,
            'payment_mode_id' => $paymentModeId,
            'paid_from_bank_cash_account_id' => $bankAccountId,
            'is_diesel' => true,
            'diesel_litres' => $litres,
            'diesel_rate_per_litre' => $rate,
            'diesel_odometer' => $trip->starting_odometer,
            'created_by_user_id' => $actorId,
        ]);

        $other = TripExpense::create([
            'id' => (string) Str::uuid(),
            'company_id' => $companyId,
            'trip_id' => $trip->id,
            'expense_category_id' => $otherCategoryId,
            'expense_date' => $expenseDate->toDateString(),
            'amount' => $otherAmount,
            'payment_mode_id' => $paymentModeId,
            'paid_from_bank_cash_account_id' => $bankAccountId,
            'is_diesel' => false,
            'remarks' => 'Toll & en-route trip expense',
            'created_by_user_id' => $actorId,
        ]);

        return [$diesel, $other];
    }

    private function freightForBucket(string $bucket, int $lrCount): float
    {
        $base = match ($bucket) {
            'high' => 60000.0,
            'normal' => 45000.0,
            'low' => 32000.0,
            'break_even' => 28000.0,
            'loss' => 24000.0,
            default => 40000.0,
        };

        return round($base / max(1, $lrCount), 2);
    }

    private function hasOwnFleet(mixed $companyEntry): bool
    {
        if (is_array($companyEntry)) {
            $models = $companyEntry['models'] ?? $companyEntry['business_models'] ?? [];
            if (is_array($models)) {
                return in_array('own_fleet', $models, true)
                    || in_array('OwnFleet', $models, true)
                    || ! empty($companyEntry['has_own_fleet']);
            }
        }

        return (bool) ($companyEntry->has_own_fleet ?? true);
    }

    /**
     * @param  array<int, mixed>  $vehicles
     * @return array<int, mixed>
     */
    private function ownVehicles(array $vehicles): array
    {
        $filtered = array_values(array_filter($vehicles, function ($v): bool {
            if (is_array($v)) {
                return ($v['ownership_type'] ?? 'own') === 'own';
            }

            return ($v->ownership_type ?? 'own') === 'own';
        }));

        return ! empty($filtered) ? $filtered : $vehicles;
    }

    /**
     * @param  array<int, mixed>  $categories
     */
    private function findCategoryId(array $categories, string $keyword): ?string
    {
        foreach ($categories as $cat) {
            $name = strtolower((string) (is_array($cat) ? ($cat['name'] ?? '') : ($cat->name ?? '')));
            if (str_contains($name, $keyword)) {
                return $this->extractId($cat);
            }
        }

        return $this->extractId($categories[0] ?? null);
    }

    private function extractId(mixed $item): ?string
    {
        if (is_string($item) || is_int($item)) {
            return (string) $item;
        }
        if (is_array($item)) {
            return isset($item['id']) ? (string) $item['id'] : null;
        }
        if (is_object($item) && isset($item->id)) {
            return (string) $item->id;
        }

        return null;
    }

    /**
     * @return array<int, mixed>
     */
    private function extractNested(mixed $item, string $key, array $default = []): array
    {
        if (is_array($item) && isset($item[$key]) && is_array($item[$key])) {
            return $item[$key];
        }

        return $default;
    }
}
