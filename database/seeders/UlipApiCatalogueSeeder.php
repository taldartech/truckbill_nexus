<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Ulip\Enums\UlipImplementationStatus;
use App\Models\Ulip\UlipApi;
use Illuminate\Database\Seeder;

class UlipApiCatalogueSeeder extends Seeder
{
    public function run(): void
    {
        // MCA adapters stay enabled outside production until explicitly authorized there.
        $mcaEnabled = ! app()->environment('production');

        foreach ($this->definitions($mcaEnabled) as $definition) {
            UlipApi::query()->updateOrCreate(
                ['code' => $definition['code']],
                $definition,
            );
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function definitions(bool $mcaEnabled): array
    {
        $pending = [
            'implementation_status' => UlipImplementationStatus::PendingImplementation,
            'staging_verification_status' => 'pending',
            'production_authorization_status' => 'not_authorized',
            'is_enabled' => false,
            'adapter_key' => null,
            'upstream_path' => null,
            'supported_consumer_types' => ['internal_admin'],
            'approved_purposes' => [
                'internal_lead_identification',
                'internal_staging_test',
                'internal_admin_probe',
            ],
        ];

        $mcaTemplate = [
            'category' => 'MCA',
            'implementation_status' => UlipImplementationStatus::Implemented,
            'staging_verification_status' => 'pending',
            'production_authorization_status' => 'not_authorized',
            'is_enabled' => $mcaEnabled,
            'supported_consumer_types' => ['internal_admin', 'crm'],
            'approved_purposes' => [
                'internal_lead_identification',
                'internal_staging_test',
                'internal_admin_probe',
            ],
            'default_daily_limit' => null,
            'default_monthly_limit' => null,
        ];

        return [
            array_merge($pending, [
                'code' => 'ECHALLAN_01',
                'name' => 'E-Challan lookup',
                'category' => 'E-Challan',
                'description' => 'E-Challan lookup (Pending Implementation).',
            ]),
            array_merge($pending, [
                'code' => 'EWAYBILL_01',
                'name' => 'E-Way Bill lookup',
                'category' => 'E-Way Bill',
                'description' => 'E-Way Bill lookup (Pending Implementation).',
            ]),
            array_merge($pending, [
                'code' => 'FASTAG_01',
                'name' => 'FASTag API 01',
                'category' => 'FASTag',
                'description' => 'FASTag API 01 (Pending Implementation).',
            ]),
            array_merge($pending, [
                'code' => 'FASTAG_02',
                'name' => 'FASTag API 02',
                'category' => 'FASTag',
                'description' => 'FASTag API 02 (Pending Implementation).',
            ]),
            array_merge($pending, [
                'code' => 'GST_01',
                'name' => 'GST lookup',
                'category' => 'GST',
                'description' => 'GST lookup (Pending Implementation).',
            ]),
            array_merge($mcaTemplate, [
                'code' => 'MCA_03',
                'name' => 'Company information',
                'adapter_key' => 'mca_03',
                'upstream_path' => '/ulip/v1.0.0/MCA/03',
                'description' => 'MCA company and balance sheet lookup.',
            ]),
            array_merge($mcaTemplate, [
                'code' => 'MCA_04',
                'name' => 'Company directors',
                'adapter_key' => 'mca_04',
                'upstream_path' => '/ulip/v1.0.0/MCA/04',
                'description' => 'MCA company directors lookup.',
            ]),
            array_merge($mcaTemplate, [
                'code' => 'MCA_05',
                'name' => 'Director information',
                'adapter_key' => 'mca_05',
                'upstream_path' => '/ulip/v1.0.0/MCA/05',
                'description' => 'MCA director profile lookup.',
            ]),
            array_merge($pending, [
                'code' => 'SARATHI_01',
                'name' => 'SARATHI API 01',
                'category' => 'SARATHI',
                'description' => 'SARATHI API 01 (Pending Implementation).',
            ]),
            array_merge($pending, [
                'code' => 'SARATHI_02',
                'name' => 'SARATHI API 02',
                'category' => 'SARATHI',
                'description' => 'SARATHI API 02 (Pending Implementation).',
            ]),
            array_merge($pending, [
                'code' => 'TGSARATHI_01',
                'name' => 'TG SARATHI',
                'category' => 'TGSARATHI',
                'description' => 'TG SARATHI (Pending Implementation).',
            ]),
            array_merge($pending, [
                'code' => 'TGVAHAN_01',
                'name' => 'TG VAHAN',
                'category' => 'TGVAHAN',
                'description' => 'TG VAHAN (Pending Implementation).',
            ]),
            array_merge($pending, [
                'code' => 'TOLL_01',
                'name' => 'Toll charges',
                'category' => 'Toll',
                'description' => 'Toll charges (Pending Implementation).',
            ]),
            array_merge($pending, [
                'code' => 'UDYAM_01',
                'name' => 'Udyam lookup',
                'category' => 'Udyam',
                'description' => 'Udyam lookup (Pending Implementation).',
            ]),
            array_merge($pending, [
                'code' => 'VAHAN_04',
                'name' => 'VAHAN API 04',
                'category' => 'VAHAN',
                'description' => 'VAHAN API 04 (Pending Implementation).',
            ]),
            array_merge($pending, [
                'code' => 'VAHAN_05',
                'name' => 'VAHAN API 05',
                'category' => 'VAHAN',
                'description' => 'VAHAN API 05 (Pending Implementation).',
            ]),
        ];
    }
}
