<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Domains\OwnFleetAssets\Enums\DocumentCompliancePolicy;
use App\Domains\OwnFleetAssets\Enums\MaintenanceStatus;
use App\Domains\OwnFleetAssets\Enums\MaintenanceWorkflowMode;
use App\Domains\OwnFleetAssets\Enums\ServiceScheduleStatus;
use App\Domains\OwnFleetAssets\Enums\TyreDisposalType;
use App\Domains\OwnFleetAssets\Enums\TyreStatus;
use App\Models\Tyre;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\VehicleDocumentType;
use App\Models\VehicleMaintenanceRecord;
use App\Models\VehicleServiceSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

class DemoComplianceSeeder extends Seeder
{
    /**
     * Seed deterministic compliance data: maintenance records, service schedules,
     * tyres, and vehicle/driver documents across expiry boundaries.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, int>
     */
    public function run(array $context = []): array
    {
        mt_srand(20261216);

        $today = CarbonImmutable::today();
        $companies = $context['companies'] ?? [];
        $counts = [
            'maintenance_records' => 0,
            'service_schedules' => 0,
            'tyres' => 0,
            'vehicle_documents' => 0,
        ];

        foreach ($companies as $companyKey => $companyData) {
            $companyId = is_object($companyData)
                ? ($companyData->id ?? null)
                : ($companyData['id'] ?? $companyData['company']->id ?? null);
            if (! $companyId) {
                continue;
            }

            $branches = is_array($companyData)
                ? ($companyData['branches'] ?? [])
                : ($context['branches'][$companyKey] ?? []);
            $firstBranch = reset($branches);
            $defaultBranchId = is_object($firstBranch)
                ? ($firstBranch->id ?? null)
                : (is_array($firstBranch) ? ($firstBranch['id'] ?? null) : null);

            $vehicles = $this->resolveOwnVehicles((string) $companyId, is_array($companyData) ? $companyData : [], $context);
            if ($vehicles === []) {
                continue;
            }

            $docTypes = $this->ensureDocumentTypes((string) $companyId);

            foreach ($vehicles as $vIndex => $vehicle) {
                $vehicleId = (string) ($vehicle['id'] ?? $vehicle->id);
                $branchId = (string) ($vehicle['branch_id'] ?? $vehicle->branch_id ?? $defaultBranchId ?? '');
                $branchIdOrNull = $branchId !== '' ? $branchId : null;

                $counts['maintenance_records'] += $this->seedMaintenanceForVehicle(
                    (string) $companyId,
                    $branchIdOrNull,
                    $vehicleId,
                    $vIndex,
                    $today
                );

                $counts['service_schedules'] += $this->seedServiceSchedulesForVehicle(
                    (string) $companyId,
                    $branchIdOrNull,
                    $vehicleId,
                    $vIndex,
                    $today
                );

                $counts['tyres'] += $this->seedTyresForVehicle(
                    (string) $companyId,
                    $branchIdOrNull,
                    $vehicleId,
                    (string) $companyKey,
                    $vIndex,
                    $today
                );

                $counts['vehicle_documents'] += $this->seedDocumentsForVehicle(
                    (string) $companyId,
                    $branchIdOrNull,
                    $vehicleId,
                    $docTypes,
                    $vIndex,
                    $today
                );
            }
        }

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $companyData
     * @param  array<string, mixed>  $context
     * @return array<int, mixed>
     */
    private function resolveOwnVehicles(string $companyId, array $companyData, array $context): array
    {
        if (! empty($companyData['vehicles'])) {
            return array_values((array) $companyData['vehicles']);
        }

        if (! empty($context['masters']['vehicles'][$companyId])) {
            return array_values((array) $context['masters']['vehicles'][$companyId]);
        }

        return Vehicle::query()
            ->where('company_id', $companyId)
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * @return array<string, VehicleDocumentType>
     */
    private function ensureDocumentTypes(string $companyId): array
    {
        $definitions = [
            ['code' => 'INSURANCE', 'name' => 'Vehicle Insurance', 'sort_order' => 1],
            ['code' => 'FITNESS', 'name' => 'Fitness Certificate', 'sort_order' => 2],
            ['code' => 'PUC', 'name' => 'Pollution Under Control (PUC)', 'sort_order' => 3],
            ['code' => 'PERMIT', 'name' => 'National Permit', 'sort_order' => 4],
            ['code' => 'ROAD_TAX', 'name' => 'Road Tax', 'sort_order' => 5],
            ['code' => 'DRIVER_LICENSE', 'name' => 'Driver License Compliance', 'sort_order' => 6],
        ];

        $types = [];
        foreach ($definitions as $def) {
            $types[$def['code']] = VehicleDocumentType::query()->firstOrCreate(
                [
                    'company_id' => $companyId,
                    'code' => $def['code'],
                ],
                [
                    'name' => $def['name'],
                    'is_expiry_applicable' => true,
                    'is_expiry_required' => true,
                    'is_number_required' => true,
                    'is_attachment_required' => false,
                    'reminder_days' => [30, 15, 7, 0],
                    'compliance_policy' => DocumentCompliancePolicy::Warn->value,
                    'is_system_default' => true,
                    'is_active' => true,
                    'sort_order' => $def['sort_order'],
                ]
            );
        }

        return $types;
    }

    private function seedMaintenanceForVehicle(
        string $companyId,
        ?string $branchId,
        string $vehicleId,
        int $vIndex,
        CarbonImmutable $today
    ): int {
        $cases = [
            [
                'suffix' => 'CMP',
                'status' => MaintenanceStatus::Completed,
                'mode' => MaintenanceWorkflowMode::Preventive,
                'priority' => 'normal',
                'reported_date' => $today->subDays(20 + $vIndex),
                'maintenance_date' => $today->subDays(19 + $vIndex),
                'completed_date' => $today->subDays(18 + $vIndex),
                'odometer' => 45000 + ($vIndex * 1200),
                'description' => 'Scheduled 10,000 km engine oil and filter service',
                'parts' => 4200.00,
                'labour' => 1500.00,
            ],
            [
                'suffix' => 'ONG',
                'status' => MaintenanceStatus::InProgress,
                'mode' => MaintenanceWorkflowMode::Corrective,
                'priority' => 'high',
                'reported_date' => $today->subDays(2),
                'maintenance_date' => $today->subDay(),
                'completed_date' => null,
                'odometer' => 46800 + ($vIndex * 1200),
                'description' => 'Brake pad replacement and air line pressure check',
                'parts' => 6500.00,
                'labour' => 2200.00,
            ],
            [
                'suffix' => 'OVD',
                'status' => MaintenanceStatus::AwaitingParts,
                'mode' => MaintenanceWorkflowMode::Breakdown,
                'priority' => 'urgent',
                'reported_date' => $today->subDays(8),
                'maintenance_date' => $today->subDays(7),
                'completed_date' => null,
                'odometer' => 47100 + ($vIndex * 1200),
                'description' => 'Overdue clutch plate assembly replacement awaiting spares',
                'parts' => 11800.00,
                'labour' => 3500.00,
            ],
        ];

        $created = 0;
        foreach ($cases as $idx => $case) {
            $recordNumber = sprintf('MNT-%s-%02d-%s', substr(strtoupper($vehicleId), 0, 6), $vIndex + 1, $case['suffix']);
            $total = $case['parts'] + $case['labour'];

            VehicleMaintenanceRecord::query()->firstOrCreate(
                [
                    'company_id' => $companyId,
                    'record_number' => $recordNumber,
                ],
                [
                    'branch_id' => $branchId,
                    'vehicle_id' => $vehicleId,
                    'workflow_mode' => $case['mode'],
                    'status' => $case['status'],
                    'priority' => $case['priority'],
                    'reported_date' => $case['reported_date'],
                    'maintenance_date' => $case['maintenance_date'],
                    'completed_date' => $case['completed_date'],
                    'odometer_km' => (string) $case['odometer'],
                    'closing_odometer_km' => $case['completed_date'] ? (string) ($case['odometer'] + 5) : null,
                    'reported_by_name' => 'Fleet Supervisor',
                    'work_description' => $case['description'],
                    'parts_cost_total' => number_format($case['parts'], 2, '.', ''),
                    'labour_charges' => number_format($case['labour'], 2, '.', ''),
                    'external_service_charges' => '0.00',
                    'other_charges' => '0.00',
                    'total_cost' => number_format($total, 2, '.', ''),
                    'expense_attribution' => 'company',
                    'payment_status' => $case['status'] === MaintenanceStatus::Completed ? 'paid' : 'unpaid',
                    'paid_amount' => $case['status'] === MaintenanceStatus::Completed ? number_format($total, 2, '.', '') : '0.00',
                    'schedule_next_service' => false,
                    'vehicle_returned_to_service' => $case['status'] === MaintenanceStatus::Completed,
                ]
            );
            $created++;
        }

        return $created;
    }

    private function seedServiceSchedulesForVehicle(
        string $companyId,
        ?string $branchId,
        string $vehicleId,
        int $vIndex,
        CarbonImmutable $today
    ): int {
        $schedules = [
            [
                'title' => 'Preventive Engine & Oil Service (Completed)',
                'status' => ServiceScheduleStatus::Completed,
                'next_due_date' => $today->subDays(15),
                'completed_at' => $today->subDays(18),
            ],
            [
                'title' => 'Wheel Alignment & Greasing (Due)',
                'status' => ServiceScheduleStatus::Due,
                'next_due_date' => $today->addDays(3),
                'completed_at' => null,
            ],
            [
                'title' => 'Transmission & Differential Check (Overdue)',
                'status' => ServiceScheduleStatus::Overdue,
                'next_due_date' => $today->subDays(6 + $vIndex),
                'completed_at' => null,
            ],
            [
                'title' => 'Annual Comprehensive Inspection (Upcoming)',
                'status' => ServiceScheduleStatus::Upcoming,
                'next_due_date' => $today->addDays(25),
                'completed_at' => null,
            ],
        ];

        $created = 0;
        foreach ($schedules as $s) {
            VehicleServiceSchedule::query()->firstOrCreate(
                [
                    'company_id' => $companyId,
                    'vehicle_id' => $vehicleId,
                    'schedule_title' => $s['title'],
                ],
                [
                    'branch_id' => $branchId,
                    'schedule_basis' => 'both',
                    'interval_days' => 90,
                    'interval_km' => '10000.0',
                    'lead_days' => 7,
                    'lead_km' => '500.0',
                    'last_service_date' => $today->subDays(90),
                    'last_service_odometer_km' => '40000.0',
                    'next_due_date' => $s['next_due_date'],
                    'next_due_odometer_km' => '50000.0',
                    'status' => $s['status'],
                    'completed_at' => $s['completed_at'],
                ]
            );
            $created++;
        }

        return $created;
    }

    private function seedTyresForVehicle(
        string $companyId,
        ?string $branchId,
        string $vehicleId,
        string $companyKey,
        int $vIndex,
        CarbonImmutable $today
    ): int {
        $tyreSpecs = [
            ['code' => 'INST', 'status' => TyreStatus::Installed, 'vehicle' => $vehicleId, 'pos' => 'FL', 'tread' => '14.5', 'km' => '18500.0', 'retread' => 0],
            ['code' => 'STCK', 'status' => TyreStatus::InStock, 'vehicle' => null, 'pos' => null, 'tread' => '18.0', 'km' => '0.0', 'retread' => 0],
            ['code' => 'RETR', 'status' => TyreStatus::Retreading, 'vehicle' => null, 'pos' => null, 'tread' => '4.0', 'km' => '62000.0', 'retread' => 1],
            ['code' => 'SCRP', 'status' => TyreStatus::Scrapped, 'vehicle' => null, 'pos' => null, 'tread' => '1.2', 'km' => '98000.0', 'retread' => 2],
        ];

        $created = 0;
        foreach ($tyreSpecs as $idx => $spec) {
            $serial = sprintf('TYR-%s-V%02d-%s', strtoupper(substr($companyKey, 0, 4)), $vIndex + 1, $spec['code']);
            $internal = sprintf('INT-%02d-%02d', $vIndex + 1, $idx + 1);

            Tyre::query()->firstOrCreate(
                [
                    'company_id' => $companyId,
                    'serial_normalized' => strtolower($serial),
                ],
                [
                    'branch_id' => $branchId,
                    'internal_number' => $internal,
                    'serial_number' => $serial,
                    'current_vehicle_id' => $spec['vehicle'],
                    'current_position_key' => $spec['pos'],
                    'brand' => 'MRF',
                    'model' => 'Steel Muscle S3C8',
                    'size' => '295/80R22.5',
                    'tyre_type' => 'radial',
                    'purchase_date' => $today->subMonths(8 + $idx),
                    'purchase_cost' => '24500.00',
                    'initial_cost_recognized' => true,
                    'retread_cost_total' => $spec['retread'] > 0 ? '5500.00' : '0.00',
                    'repair_cost_total' => '0.00',
                    'disposal_recovery' => $spec['status'] === TyreStatus::Scrapped ? '1200.00' : '0.00',
                    'expected_life_km' => '100000.0',
                    'initial_tread_depth_mm' => '18.0',
                    'current_tread_depth_mm' => $spec['tread'],
                    'initial_condition' => 'new',
                    'current_condition' => $spec['status'] === TyreStatus::Scrapped ? 'scrap' : 'good',
                    'status' => $spec['status'],
                    'cumulative_km' => $spec['km'],
                    'retread_count' => $spec['retread'],
                    'disposed_at' => $spec['status'] === TyreStatus::Scrapped ? $today->subDays(5) : null,
                    'disposal_type' => $spec['status'] === TyreStatus::Scrapped ? TyreDisposalType::Scrap : null,
                    'disposal_reason' => $spec['status'] === TyreStatus::Scrapped ? 'Sidewall bulge beyond repair' : null,
                ]
            );
            $created++;
        }

        return $created;
    }

    /**
     * @param  array<string, VehicleDocumentType>  $docTypes
     */
    private function seedDocumentsForVehicle(
        string $companyId,
        ?string $branchId,
        string $vehicleId,
        array $docTypes,
        int $vIndex,
        CarbonImmutable $today
    ): int {
        // Cover all expiry boundaries: expired, today, 7d, 15d, 30d, >30d
        $boundaries = [
            ['type' => 'INSURANCE', 'offset_days' => -12, 'tag' => 'EXP'],
            ['type' => 'FITNESS', 'offset_days' => 0, 'tag' => 'TOD'],
            ['type' => 'PUC', 'offset_days' => 5, 'tag' => '7D'],
            ['type' => 'PERMIT', 'offset_days' => 14, 'tag' => '15D'],
            ['type' => 'ROAD_TAX', 'offset_days' => 28, 'tag' => '30D'],
            ['type' => 'DRIVER_LICENSE', 'offset_days' => 75, 'tag' => 'GT30D'],
        ];

        $created = 0;
        foreach ($boundaries as $b) {
            $docType = $docTypes[$b['type']] ?? null;
            if (! $docType) {
                continue;
            }

            $expiry = $today->addDays($b['offset_days']);
            $docNumber = sprintf('DOC-%s-%02d-%s', $b['type'], $vIndex + 1, $b['tag']);

            VehicleDocument::query()->firstOrCreate(
                [
                    'company_id' => $companyId,
                    'vehicle_id' => $vehicleId,
                    'vehicle_document_type_id' => $docType->id,
                    'document_number' => $docNumber,
                ],
                [
                    'branch_id' => $branchId,
                    'issuing_authority' => 'RTO Authority',
                    'issue_date' => $expiry->subYear(),
                    'effective_date' => $expiry->subYear(),
                    'expiry_date' => $expiry,
                    'document_amount' => '12500.00',
                    'payment_status' => 'paid',
                    'paid_amount' => '12500.00',
                    'version' => 1,
                    'is_current' => true,
                    'is_renewal_pending' => $b['offset_days'] <= 7,
                    'remarks' => sprintf('Demo compliance document (%s)', $b['tag']),
                ]
            );
            $created++;
        }

        return $created;
    }
}
