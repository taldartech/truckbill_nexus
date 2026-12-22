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

        $this->upsertGst($mcaEnabled);
        $this->upsertEchallan($mcaEnabled);
        $this->upsertVahan($mcaEnabled);
        $this->upsertVahanChassis($mcaEnabled);
        $this->upsertTgvahan($mcaEnabled);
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
        ];

        return [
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
        ];
    }

    /**
     * Promote GST_01 without resetting an existing enablement or production authorization.
     */
    private function upsertGst(bool $enabledOutsideProduction): void
    {
        $purposes = [
            'business_gstin_verification',
            'internal_staging_test',
            'internal_admin_probe',
        ];

        $existing = UlipApi::query()->where('code', 'GST_01')->first();
        if ($existing === null) {
            UlipApi::query()->create([
                'code' => 'GST_01',
                'name' => 'GST lookup',
                'category' => 'GST',
                'description' => 'GSTIN business information lookup.',
                'adapter_key' => 'gst_01',
                'upstream_path' => '/ulip/v1.0.0/GST/01',
                'implementation_status' => UlipImplementationStatus::Implemented,
                'staging_verification_status' => 'pending',
                'production_authorization_status' => 'not_authorized',
                'is_enabled' => $enabledOutsideProduction,
                'supported_consumer_types' => ['internal_admin', 'workspace'],
                'approved_purposes' => $purposes,
            ]);

            return;
        }

        $wasPending = $existing->implementation_status !== UlipImplementationStatus::Implemented;
        $existing->forceFill([
            'name' => 'GST lookup',
            'category' => 'GST',
            'description' => 'GSTIN business information lookup.',
            'adapter_key' => 'gst_01',
            'upstream_path' => '/ulip/v1.0.0/GST/01',
            'implementation_status' => UlipImplementationStatus::Implemented,
            'supported_consumer_types' => array_values(array_unique(array_merge(
                is_array($existing->supported_consumer_types) ? $existing->supported_consumer_types : [],
                ['internal_admin', 'workspace'],
            ))),
            'approved_purposes' => array_values(array_unique(array_merge(
                is_array($existing->approved_purposes) ? $existing->approved_purposes : [],
                $purposes,
            ))),
            'production_authorization_status' => $existing->production_authorization_status ?: 'not_authorized',
        ]);

        if ($wasPending) {
            $existing->is_enabled = $enabledOutsideProduction;
            $existing->staging_verification_status = $existing->staging_verification_status ?: 'pending';
        }

        $existing->save();
    }

    /**
     * Promote ECHALLAN_01 without resetting an existing enablement or production authorization.
     */
    private function upsertEchallan(bool $enabledOutsideProduction): void
    {
        $purposes = [
            'business_echallan_lookup',
            'internal_staging_test',
            'internal_admin_probe',
        ];

        $existing = UlipApi::query()->where('code', 'ECHALLAN_01')->first();
        if ($existing === null) {
            UlipApi::query()->create([
                'code' => 'ECHALLAN_01',
                'name' => 'E-Challan lookup',
                'category' => 'E-Challan',
                'description' => 'E-Challan traffic violation lookup by vehicle number.',
                'adapter_key' => 'echallan_01',
                'upstream_path' => '/ulip/v1.0.0/ECHALLAN/01',
                'implementation_status' => UlipImplementationStatus::Implemented,
                'staging_verification_status' => 'pending',
                'production_authorization_status' => 'not_authorized',
                'is_enabled' => $enabledOutsideProduction,
                'supported_consumer_types' => ['internal_admin', 'workspace'],
                'approved_purposes' => $purposes,
            ]);

            return;
        }

        $wasPending = $existing->implementation_status !== UlipImplementationStatus::Implemented;
        $existing->forceFill([
            'name' => 'E-Challan lookup',
            'category' => 'E-Challan',
            'description' => 'E-Challan traffic violation lookup by vehicle number.',
            'adapter_key' => 'echallan_01',
            'upstream_path' => '/ulip/v1.0.0/ECHALLAN/01',
            'implementation_status' => UlipImplementationStatus::Implemented,
            'supported_consumer_types' => array_values(array_unique(array_merge(
                is_array($existing->supported_consumer_types) ? $existing->supported_consumer_types : [],
                ['internal_admin', 'workspace'],
            ))),
            'approved_purposes' => array_values(array_unique(array_merge(
                is_array($existing->approved_purposes) ? $existing->approved_purposes : [],
                $purposes,
            ))),
            'production_authorization_status' => $existing->production_authorization_status ?: 'not_authorized',
        ]);

        if ($wasPending) {
            $existing->is_enabled = $enabledOutsideProduction;
            $existing->staging_verification_status = $existing->staging_verification_status ?: 'pending';
        }

        $existing->save();
    }

    /**
     * Promote VAHAN_04 without resetting an existing enablement or production authorization.
     */
    private function upsertVahan(bool $enabledOutsideProduction): void
    {
        $purposes = [
            'business_vahan_lookup',
            'internal_staging_test',
            'internal_admin_probe',
        ];

        $existing = UlipApi::query()->where('code', 'VAHAN_04')->first();
        if ($existing === null) {
            UlipApi::query()->create([
                'code' => 'VAHAN_04',
                'name' => 'VAHAN vehicle lookup',
                'category' => 'VAHAN',
                'description' => 'VAHAN goods vehicle RC lookup by vehicle number.',
                'adapter_key' => 'vahan_04',
                'upstream_path' => '/ulip/v1.0.0/VAHAN/04',
                'implementation_status' => UlipImplementationStatus::Implemented,
                'staging_verification_status' => 'pending',
                'production_authorization_status' => 'not_authorized',
                'is_enabled' => $enabledOutsideProduction,
                'supported_consumer_types' => ['internal_admin', 'workspace'],
                'approved_purposes' => $purposes,
            ]);

            return;
        }

        $wasPending = $existing->implementation_status !== UlipImplementationStatus::Implemented;
        $existing->forceFill([
            'name' => 'VAHAN vehicle lookup',
            'category' => 'VAHAN',
            'description' => 'VAHAN goods vehicle RC lookup by vehicle number.',
            'adapter_key' => 'vahan_04',
            'upstream_path' => '/ulip/v1.0.0/VAHAN/04',
            'implementation_status' => UlipImplementationStatus::Implemented,
            'supported_consumer_types' => array_values(array_unique(array_merge(
                is_array($existing->supported_consumer_types) ? $existing->supported_consumer_types : [],
                ['internal_admin', 'workspace'],
            ))),
            'approved_purposes' => array_values(array_unique(array_merge(
                is_array($existing->approved_purposes) ? $existing->approved_purposes : [],
                $purposes,
            ))),
            'production_authorization_status' => $existing->production_authorization_status ?: 'not_authorized',
        ]);

        if ($wasPending) {
            $existing->is_enabled = $enabledOutsideProduction;
            $existing->staging_verification_status = $existing->staging_verification_status ?: 'pending';
        }

        $existing->save();
    }

    /**
     * Promote VAHAN_05 without resetting an existing enablement or production authorization.
     */
    private function upsertVahanChassis(bool $enabledOutsideProduction): void
    {
        $purposes = [
            'business_vahan_lookup',
            'internal_staging_test',
            'internal_admin_probe',
        ];

        $existing = UlipApi::query()->where('code', 'VAHAN_05')->first();
        if ($existing === null) {
            UlipApi::query()->create([
                'code' => 'VAHAN_05',
                'name' => 'VAHAN chassis lookup',
                'category' => 'VAHAN',
                'description' => 'VAHAN RC lookup by chassis number and engine number.',
                'adapter_key' => 'vahan_05',
                'upstream_path' => '/ulip/v1.0.0/VAHAN/05',
                'implementation_status' => UlipImplementationStatus::Implemented,
                'staging_verification_status' => 'pending',
                'production_authorization_status' => 'not_authorized',
                'is_enabled' => $enabledOutsideProduction,
                'supported_consumer_types' => ['internal_admin', 'workspace'],
                'approved_purposes' => $purposes,
            ]);

            return;
        }

        $wasPending = $existing->implementation_status !== UlipImplementationStatus::Implemented;
        $existing->forceFill([
            'name' => 'VAHAN chassis lookup',
            'category' => 'VAHAN',
            'description' => 'VAHAN RC lookup by chassis number and engine number.',
            'adapter_key' => 'vahan_05',
            'upstream_path' => '/ulip/v1.0.0/VAHAN/05',
            'implementation_status' => UlipImplementationStatus::Implemented,
            'supported_consumer_types' => array_values(array_unique(array_merge(
                is_array($existing->supported_consumer_types) ? $existing->supported_consumer_types : [],
                ['internal_admin', 'workspace'],
            ))),
            'approved_purposes' => array_values(array_unique(array_merge(
                is_array($existing->approved_purposes) ? $existing->approved_purposes : [],
                $purposes,
            ))),
            'production_authorization_status' => $existing->production_authorization_status ?: 'not_authorized',
        ]);

        if ($wasPending) {
            $existing->is_enabled = $enabledOutsideProduction;
            $existing->staging_verification_status = $existing->staging_verification_status ?: 'pending';
        }

        $existing->save();
    }

    /**
     * Promote TGVAHAN_01 without resetting an existing enablement or production authorization.
     */
    private function upsertTgvahan(bool $enabledOutsideProduction): void
    {
        $purposes = [
            'business_tgvahan_lookup',
            'internal_staging_test',
            'internal_admin_probe',
        ];

        $existing = UlipApi::query()->where('code', 'TGVAHAN_01')->first();
        if ($existing === null) {
            UlipApi::query()->create([
                'code' => 'TGVAHAN_01',
                'name' => 'TG VAHAN',
                'category' => 'TGVAHAN',
                'description' => 'Telangana VAHAN vehicle lookup by vehicle number.',
                'adapter_key' => 'tgvahan_01',
                'upstream_path' => '/ulip/v1.0.0/TGVAHAN/01',
                'implementation_status' => UlipImplementationStatus::Implemented,
                'staging_verification_status' => 'pending',
                'production_authorization_status' => 'not_authorized',
                'is_enabled' => $enabledOutsideProduction,
                'supported_consumer_types' => ['internal_admin', 'workspace'],
                'approved_purposes' => $purposes,
            ]);

            return;
        }

        $wasPending = $existing->implementation_status !== UlipImplementationStatus::Implemented;
        $existing->forceFill([
            'name' => 'TG VAHAN',
            'category' => 'TGVAHAN',
            'description' => 'Telangana VAHAN vehicle lookup by vehicle number.',
            'adapter_key' => 'tgvahan_01',
            'upstream_path' => '/ulip/v1.0.0/TGVAHAN/01',
            'implementation_status' => UlipImplementationStatus::Implemented,
            'supported_consumer_types' => array_values(array_unique(array_merge(
                is_array($existing->supported_consumer_types) ? $existing->supported_consumer_types : [],
                ['internal_admin', 'workspace'],
            ))),
            'approved_purposes' => array_values(array_unique(array_merge(
                is_array($existing->approved_purposes) ? $existing->approved_purposes : [],
                $purposes,
            ))),
            'production_authorization_status' => $existing->production_authorization_status ?: 'not_authorized',
        ]);

        if ($wasPending) {
            $existing->is_enabled = $enabledOutsideProduction;
            $existing->staging_verification_status = $existing->staging_verification_status ?: 'pending';
        }

        $existing->save();
    }
}
