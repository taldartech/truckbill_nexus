<?php

namespace Database\Seeders\Demo;

use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Domains\Partload\Enums\PartloadDeliveryPaymentMode;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Enums\PartloadInwardDisposition;
use App\Domains\Partload\Enums\PartloadInwardLineStatus;
use App\Domains\Partload\Enums\PartloadMainChallanStatus;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use App\Models\PartloadChallanLine;
use App\Models\PartloadDeliveryReceipt;
use App\Models\PartloadInwardLine;
use App\Models\PartloadInwardRegister;
use App\Models\PartloadMainChallan;
use App\Models\PartloadMainChallanLine;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

class DemoPartloadSeeder extends Seeder
{
    /**
     * Seed 2 months of deterministic Partload operational data.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function run(array $context = []): array
    {
        mt_srand(20260404);

        $today = CarbonImmutable::today();
        $prevMonthStart = $today->subMonthNoOverflow()->startOfMonth();
        $totalDays = max(35, $prevMonthStart->diffInDays($today));

        $companies = $this->resolvePartloadCompanies($context);
        $result = [
            'bilties' => [],
            'challans' => [],
            'main_challans' => [],
            'inwards' => [],
            'delivery_receipts' => [],
            'summary' => [
                'companies' => 0,
                'bilties' => 0,
                'pending_loading' => 0,
                'challans' => 0,
                'main_challans' => 0,
                'inwards' => 0,
                'aged_pending_delivery' => 0,
                'delivery_receipts' => 0,
            ],
        ];

        foreach ($companies as $companyKey => $companyEntry) {
            $companyId = is_object($companyEntry) ? $companyEntry->id : $companyEntry['id'];
            $branches = $this->resolveBranches($context, $companyId, (string) $companyKey, $companyEntry);
            $masters = $this->resolveMasters($context, $companyId, (string) $companyKey);

            if (empty($branches) || empty($masters['stations']) || empty($masters['customers'])) {
                continue;
            }

            $result['summary']['companies']++;
            $userId = $masters['user_id'];
            $stations = $masters['stations'];
            $customers = $masters['customers'];
            $vehicles = $masters['vehicles'];
            $drivers = $masters['drivers'];
            $goodsTypes = $masters['goods_types'];
            $bankCashAccounts = $masters['bank_cash_accounts'];

            $terms = [
                PartloadFreightPaymentTerm::Paid,
                PartloadFreightPaymentTerm::ToPay,
                PartloadFreightPaymentTerm::ToBeBilled,
                PartloadFreightPaymentTerm::Foc,
            ];

            $companyIdx = is_int($companyKey) ? $companyKey : crc32((string) $companyKey) % 100;
            $companyBilties = [];
            $biltySeq = 1;

            // Generate 24 bilties per Partload company across the 2-month window
            for ($i = 0; $i < 24; $i++) {
                $dayOffset = (int) floor(($i / 24) * $totalDays);
                $lrDate = $prevMonthStart->addDays($dayOffset);
                if ($lrDate->greaterThan($today)) {
                    $lrDate = $today;
                }

                $branch = $branches[$i % count($branches)];
                $fromStation = $stations[$i % count($stations)];
                $toStation = $stations[($i + 1) % count($stations)];
                $consignor = $customers[$i % count($customers)];
                $consignee = $customers[($i + 1) % count($customers)];
                $term = $terms[$i % count($terms)];

                $freight = $term === PartloadFreightPaymentTerm::Foc
                    ? 0.00
                    : (float) (1200 + (($i * 350) % 4800));
                $additional = $term === PartloadFreightPaymentTerm::Foc ? 0.00 : 150.00;
                $packages = 4 + ($i % 12);
                $weightKg = $packages * (25 + ($i % 15));

                // Status distribution:
                // 0-3: Pending loading (not on any challan)
                // 4-5: Cancelled
                // 6-11: InProgress (loaded on challan / main challan)
                // 12-23: Delivered (inwarded, some aged >3d pending delivery, some delivered with DR)
                $status = match (true) {
                    $i < 4 => LrStatus::Pending,
                    $i < 6 => LrStatus::Cancelled,
                    $i < 12 => LrStatus::InProgress,
                    default => LrStatus::Delivered,
                };

                // Ensure pending loading bilties are recent (last 5 days)
                if ($status === LrStatus::Pending) {
                    $lrDate = $today->subDays($i % 5);
                }

                $lrNumber = sprintf('PL-%02d-%04d', $companyIdx + 1, $biltySeq++);
                $lr = LorryReceipt::create([
                    'company_id' => $companyId,
                    'branch_id' => $branch['id'],
                    'workflow_context' => LrWorkflowContext::Partload,
                    'lr_number' => $lrNumber,
                    'lr_date' => $lrDate->toDateString(),
                    'from_station_id' => $fromStation['id'],
                    'to_station_id' => $toStation['id'],
                    'from_text' => $fromStation['name'] ?? 'Origin',
                    'to_text' => $toStation['name'] ?? 'Destination',
                    'consignor_party_id' => $consignor['id'],
                    'consignee_party_id' => $consignee['id'],
                    'billing_customer_party_id' => $term === PartloadFreightPaymentTerm::ToBeBilled ? $consignor['id'] : $consignee['id'],
                    'status' => $status,
                    'goods_value' => 15000 + ($i * 2500),
                    'freight_total' => $freight,
                    'additional_charges_total' => $additional,
                    'freight_payment_term' => $term,
                    'less_advance_received' => $term === PartloadFreightPaymentTerm::Paid ? $freight : 0.00,
                    'created_by_user_id' => $userId,
                    'delivered_at' => $status === LrStatus::Delivered ? $lrDate->addDays(2) : null,
                    'cancelled_at' => $status === LrStatus::Cancelled ? $lrDate->addDay() : null,
                    'cancellation_remark' => $status === LrStatus::Cancelled ? 'Demo cancelled partload bilty' : null,
                ]);

                $companyBilties[] = [
                    'model' => $lr,
                    'index' => $i,
                    'packages' => $packages,
                    'weight_kg' => $weightKg,
                    'freight' => $freight,
                    'term' => $term,
                    'goods_type_id' => ! empty($goodsTypes) ? $goodsTypes[$i % count($goodsTypes)]['id'] : null,
                ];

                $result['bilties'][] = $lr;
                $result['summary']['bilties']++;
                if ($status === LrStatus::Pending) {
                    $result['summary']['pending_loading']++;
                }
            }

            // Group InProgress (6..11) and Delivered (12..23) bilties into Challans & Main Challans
            $challanGroups = [
                [
                    'indices' => [6, 7, 8],
                    'status' => PartloadChallanStatus::Created,
                    'main_status' => PartloadMainChallanStatus::Created,
                    'date' => $today->subDays(2),
                ],
                [
                    'indices' => [9, 10, 11],
                    'status' => PartloadChallanStatus::InProgress,
                    'main_status' => PartloadMainChallanStatus::Dispatched,
                    'date' => $today->subDays(4),
                ],
                [
                    'indices' => [12, 13, 14, 15],
                    'status' => PartloadChallanStatus::Completed,
                    'main_status' => PartloadMainChallanStatus::Dispatched,
                    'date' => $prevMonthStart->addDays(8),
                ],
                [
                    'indices' => [16, 17, 18, 19],
                    'status' => PartloadChallanStatus::Completed,
                    'main_status' => PartloadMainChallanStatus::Dispatched,
                    'date' => $today->subDays(10),
                ],
                [
                    'indices' => [20, 21, 22, 23],
                    'status' => PartloadChallanStatus::Completed,
                    'main_status' => PartloadMainChallanStatus::Dispatched,
                    'date' => $today->subDays(6),
                ],
            ];

            $challanSeq = 1;
            $mainChallanSeq = 1;
            $inwardSeq = 1;
            $drSeq = 1;

            foreach ($challanGroups as $gIdx => $group) {
                $branch = $branches[$gIdx % count($branches)];
                $fromStation = $stations[0];
                $toStation = $stations[1 % count($stations)];
                $vehicle = ! empty($vehicles) ? $vehicles[$gIdx % count($vehicles)] : null;
                $driver = ! empty($drivers) ? $drivers[$gIdx % count($drivers)] : null;
                $ownership = ($vehicle && ($vehicle['ownership_type'] ?? 'own') === 'hired')
                    ? VehicleOwnership::Hired
                    : VehicleOwnership::Own;

                $groupItems = array_values(array_filter(
                    $companyBilties,
                    fn (array $item): bool => in_array($item['index'], $group['indices'], true)
                ));

                if (empty($groupItems)) {
                    continue;
                }

                $totalPackages = array_sum(array_column($groupItems, 'packages'));
                $totalWeight = array_sum(array_column($groupItems, 'weight_kg'));
                $toPayAmt = 0.0;
                $paidAmt = 0.0;
                foreach ($groupItems as $gi) {
                    if ($gi['term'] === PartloadFreightPaymentTerm::ToPay) {
                        $toPayAmt += $gi['freight'];
                    } elseif ($gi['term'] === PartloadFreightPaymentTerm::Paid) {
                        $paidAmt += $gi['freight'];
                    }
                }

                $mainChallan = PartloadMainChallan::create([
                    'company_id' => $companyId,
                    'branch_id' => $branch['id'],
                    'main_challan_number' => sprintf('MC-%02d-%04d', $companyIdx + 1, $mainChallanSeq++),
                    'main_challan_date' => $group['date']->toDateString(),
                    'from_station_id' => $fromStation['id'],
                    'to_station_id' => $toStation['id'],
                    'vehicle_id' => $vehicle['id'] ?? null,
                    'driver_party_id' => $driver['id'] ?? null,
                    'ownership_mode' => $ownership,
                    'status' => $group['main_status'],
                    'truck_freight' => 8500.00 + ($gIdx * 1000),
                    'labour_charge' => 600.00,
                    'total_packages' => $totalPackages,
                    'total_weight_kg' => $totalWeight,
                    'to_pay_amount' => $toPayAmt,
                    'paid_amount' => $paidAmt,
                    'total_amount' => $toPayAmt + $paidAmt,
                    'dispatched_at' => $group['main_status'] === PartloadMainChallanStatus::Dispatched ? $group['date']->addHours(4) : null,
                    'created_by_user_id' => $userId,
                ]);
                $result['main_challans'][] = $mainChallan;
                $result['summary']['main_challans']++;

                $challan = PartloadChallan::create([
                    'company_id' => $companyId,
                    'branch_id' => $branch['id'],
                    'challan_number' => sprintf('CH-%02d-%04d', $companyIdx + 1, $challanSeq++),
                    'challan_date' => $group['date']->toDateString(),
                    'from_station_id' => $fromStation['id'],
                    'to_station_id' => $toStation['id'],
                    'vehicle_id' => $vehicle['id'] ?? null,
                    'driver_party_id' => $driver['id'] ?? null,
                    'ownership_mode' => $ownership,
                    'status' => $group['status'],
                    'truck_freight' => 8500.00 + ($gIdx * 1000),
                    'labour_charge' => 600.00,
                    'total_packages' => $totalPackages,
                    'total_weight_kg' => $totalWeight,
                    'to_pay_amount' => $toPayAmt,
                    'paid_amount' => $paidAmt,
                    'total_amount' => $toPayAmt + $paidAmt,
                    'partload_main_challan_id' => $mainChallan->id,
                    'dispatched_at' => $group['status'] !== PartloadChallanStatus::Created ? $group['date']->addHours(3) : null,
                    'created_by_user_id' => $userId,
                ]);
                $result['challans'][] = $challan;
                $result['summary']['challans']++;

                PartloadMainChallanLine::create([
                    'company_id' => $companyId,
                    'partload_main_challan_id' => $mainChallan->id,
                    'partload_challan_id' => $challan->id,
                    'position' => 1,
                ]);

                foreach ($groupItems as $pos => $gi) {
                    /** @var LorryReceipt $lr */
                    $lr = $gi['model'];
                    PartloadChallanLine::create([
                        'company_id' => $companyId,
                        'partload_challan_id' => $challan->id,
                        'lorry_receipt_id' => $lr->id,
                        'to_station_id' => $lr->to_station_id,
                        'position' => $pos + 1,
                        'packages' => $gi['packages'],
                        'weight_kg' => $gi['weight_kg'],
                        'freight_amount' => $gi['freight'],
                        'freight_payment_term' => $gi['term'],
                    ]);
                }

                // Create Inward Register & Lines for Completed challans
                if ($group['status'] === PartloadChallanStatus::Completed) {
                    $inwardDate = $group['date']->addDays(1);
                    $inward = PartloadInwardRegister::create([
                        'company_id' => $companyId,
                        'branch_id' => $branch['id'],
                        'inward_number' => sprintf('INW-%02d-%04d', $companyIdx + 1, $inwardSeq++),
                        'inward_date' => $inwardDate->toDateString(),
                        'challan_number' => $challan->challan_number,
                        'challan_date' => $challan->challan_date,
                        'from_station_id' => $fromStation['id'],
                        'to_station_id' => $toStation['id'],
                        'vehicle_id' => $vehicle['id'] ?? null,
                        'driver_party_id' => $driver['id'] ?? null,
                        'status' => 'completed',
                        'total_packages' => $totalPackages,
                        'total_delivery_freight' => $toPayAmt,
                        'created_by_user_id' => $userId,
                    ]);
                    $result['inwards'][] = $inward;
                    $result['summary']['inwards']++;

                    foreach ($groupItems as $pos => $gi) {
                        /** @var LorryReceipt $lr */
                        $lr = $gi['model'];
                        // Leave last item of groups 3 & 4 (>3d aged) as Pending delivery without DR
                        $isAgedPending = ($gIdx >= 3 && $pos === count($groupItems) - 1);
                        $disposition = ($pos === 0 && $gIdx === 2)
                            ? PartloadInwardDisposition::Forward
                            : PartloadInwardDisposition::Delivery;

                        $inwardLine = PartloadInwardLine::create([
                            'company_id' => $companyId,
                            'partload_inward_register_id' => $inward->id,
                            'lorry_receipt_id' => $lr->id,
                            'gr_number' => $lr->lr_number,
                            'gr_date' => $lr->lr_date,
                            'from_station_id' => $lr->from_station_id,
                            'to_station_id' => $lr->to_station_id,
                            'consignor_party_id' => $lr->consignor_party_id,
                            'consignee_party_id' => $lr->consignee_party_id,
                            'goods_type_id' => $gi['goods_type_id'],
                            'position' => $pos + 1,
                            'packages' => $gi['packages'],
                            'weight_kg' => $gi['weight_kg'],
                            'freight' => $gi['freight'],
                            'basis_of_booking' => $gi['term']->value,
                            'disposition' => $disposition,
                            'status' => $disposition === PartloadInwardDisposition::Forward
                                ? PartloadInwardLineStatus::Challaned
                                : PartloadInwardLineStatus::Pending,
                        ]);

                        if ($isAgedPending) {
                            $result['summary']['aged_pending_delivery']++;

                            continue;
                        }

                        if ($disposition === PartloadInwardDisposition::Delivery) {
                            $payModes = [
                                PartloadDeliveryPaymentMode::Cash,
                                PartloadDeliveryPaymentMode::Bank,
                                PartloadDeliveryPaymentMode::Due,
                            ];
                            $payMode = $payModes[($pos + $gIdx) % count($payModes)];
                            $account = ! empty($bankCashAccounts)
                                ? $bankCashAccounts[($pos + $gIdx) % count($bankCashAccounts)]
                                : null;

                            $handling = 50.00;
                            $deliveryChg = 100.00;
                            $finalAmt = $gi['freight'] + $handling + $deliveryChg;

                            $dr = PartloadDeliveryReceipt::create([
                                'company_id' => $companyId,
                                'branch_id' => $branch['id'],
                                'dr_number' => sprintf('DR-%02d-%04d', $companyIdx + 1, $drSeq++),
                                'dr_date' => $inwardDate->addDay()->toDateString(),
                                'lorry_receipt_id' => $lr->id,
                                'partload_inward_line_id' => $inwardLine->id,
                                'consignee_party_id' => $lr->consignee_party_id,
                                'payment_mode' => $payMode,
                                'payment_due_from_party_id' => $payMode === PartloadDeliveryPaymentMode::Due ? $lr->consignee_party_id : null,
                                'bank_cash_account_id' => $payMode !== PartloadDeliveryPaymentMode::Due ? ($account['id'] ?? null) : null,
                                'freight' => $gi['freight'],
                                'handling_charge' => $handling,
                                'delivery_charge' => $deliveryChg,
                                'final_amount' => $finalAmt,
                                'status' => 'completed',
                                'created_by_user_id' => $userId,
                            ]);
                            $result['delivery_receipts'][] = $dr;
                            $result['summary']['delivery_receipts']++;
                        }
                    }
                }
            }
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string|int, mixed>
     */
    private function resolvePartloadCompanies(array $context): array
    {
        $companies = $context['companies'] ?? [];
        if (empty($companies)) {
            return [];
        }

        $filtered = array_filter($companies, function (mixed $company): bool {
            if (is_object($company)) {
                $models = $company->business_models ?? $company->models ?? null;
                if (is_array($models)) {
                    return in_array('partload', $models, true) || in_array('Partload', $models, true);
                }

                return (bool) ($company->has_partload ?? true);
            }

            $models = $company['business_models'] ?? $company['models'] ?? null;
            if (is_array($models)) {
                return in_array('partload', $models, true) || in_array('Partload', $models, true);
            }

            return (bool) ($company['has_partload'] ?? true);
        });

        return ! empty($filtered) ? $filtered : $companies;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  mixed  $companyEntry
     * @return list<array<string, mixed>>
     */
    private function resolveBranches(array $context, string $companyId, string $companyKey, mixed $companyEntry): array
    {
        if (is_array($companyEntry) && ! empty($companyEntry['branches'])) {
            return array_map(fn (mixed $b): array => is_object($b) ? $b->toArray() : $b, array_values($companyEntry['branches']));
        }

        $branches = $context['branches'][$companyKey] ?? $context['branches'][$companyId] ?? $context['branches'] ?? [];
        $mapped = array_map(fn (mixed $b): array => is_object($b) ? $b->toArray() : $b, array_values($branches));

        return array_values(array_filter(
            $mapped,
            fn (array $b): bool => ! isset($b['company_id']) || $b['company_id'] === $companyId
        ));
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function resolveMasters(array $context, string $companyId, string $companyKey): array
    {
        $masters = $context['masters'][$companyKey] ?? $context['masters'][$companyId] ?? $context['masters'] ?? [];
        $toArrays = fn (array $items): array => array_map(fn (mixed $m): array => is_object($m) ? $m->toArray() : $m, array_values($items));

        $users = $masters['users'] ?? [];
        $firstUser = ! empty($users) ? (is_object($users[0]) ? $users[0]->id : ($users[0]['id'] ?? null)) : null;

        return [
            'user_id' => $masters['user_id'] ?? $firstUser,
            'stations' => $toArrays($masters['stations'][$companyKey] ?? $masters['stations'][$companyId] ?? $masters['stations'] ?? []),
            'customers' => $toArrays($masters['customers'][$companyKey] ?? $masters['customers'][$companyId] ?? $masters['customers'] ?? []),
            'vehicles' => $toArrays($masters['vehicles'][$companyKey] ?? $masters['vehicles'][$companyId] ?? $masters['vehicles'] ?? []),
            'drivers' => $toArrays($masters['drivers'][$companyKey] ?? $masters['drivers'][$companyId] ?? $masters['drivers'] ?? []),
            'goods_types' => $toArrays($masters['goods_types'][$companyKey] ?? $masters['goods'][$companyKey] ?? $masters['goods_types'] ?? $masters['goods'] ?? []),
            'bank_cash_accounts' => $toArrays($masters['bank_cash_accounts'][$companyKey] ?? $masters['bank_cash_accounts'][$companyId] ?? $masters['bank_cash_accounts'] ?? []),
        ];
    }
}
