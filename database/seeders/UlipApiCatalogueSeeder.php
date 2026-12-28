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
        $this->upsertEwaybill($mcaEnabled);
        $this->upsertSarathi($mcaEnabled);
        $this->upsertTgsarathi($mcaEnabled);
        $this->upsertUdyam($mcaEnabled);
        $this->upsertEchallan($mcaEnabled);
        $this->upsertVahan($mcaEnabled);
        $this->upsertVahanChassis($mcaEnabled);
        $this->upsertTgvahan($mcaEnabled);
        $this->upsertWorkspaceApi('FASTAG_01', 'FASTag toll crossings', 'FASTag', 'FASTag toll crossings of a vehicle during the previous 72 hours.', '/ulip/v1.0.0/FASTAG/01', 'business_fastag_crossings', $mcaEnabled);
        $this->upsertWorkspaceApi('FASTAG_02', 'FASTag details', 'FASTag', 'FASTag details by vehicle number or FASTag ID.', '/ulip/v1.0.0/FASTAG/02', 'business_fastag_details', $mcaEnabled);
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
                'code' => 'TOLL_01',
                'name' => 'Toll charges',
                'category' => 'Toll',
                'description' => 'Toll charges (Pending Implementation).',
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
     * Promote EWAYBILL_01 without resetting an existing enablement or production authorization.
     */
    private function upsertEwaybill(bool $enabledOutsideProduction): void
    {
        $purposes = [
            'business_ewaybill_lookup',
            'internal_staging_test',
            'internal_admin_probe',
        ];

        $existing = UlipApi::query()->where('code', 'EWAYBILL_01')->first();
        if ($existing === null) {
            UlipApi::query()->create([
                'code' => 'EWAYBILL_01',
                'name' => 'E-Way Bill lookup',
                'category' => 'E-Way Bill',
                'description' => 'E-Way Bill lookup by 12-digit EWB number.',
                'adapter_key' => 'ewaybill_01',
                'upstream_path' => '/ulip/v1.0.0/EWAYBILL/01',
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
            'name' => 'E-Way Bill lookup',
            'category' => 'E-Way Bill',
            'description' => 'E-Way Bill lookup by 12-digit EWB number.',
            'adapter_key' => 'ewaybill_01',
            'upstream_path' => '/ulip/v1.0.0/EWAYBILL/01',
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
     * Promote SARATHI_01 and SARATHI_02 without resetting enablement or production authorization.
     */
    private function upsertSarathi(bool $enabledOutsideProduction): void
    {
        $this->upsertImplementedApi(
            'SARATHI_01',
            'SARATHI API 01',
            'SARATHI',
            'Driving licence lookup by DL number and date of birth.',
            'sarathi_01',
            '/ulip/v1.0.0/SARATHI/01',
            $enabledOutsideProduction,
        );
        $this->upsertImplementedApi(
            'SARATHI_02',
            'SARATHI API 02',
            'SARATHI',
            'Driving licence lookup by DL number.',
            'sarathi_02',
            '/ulip/v1.0.0/SARATHI/02',
            $enabledOutsideProduction,
        );
    }

    /**
     * Promote TGSARATHI_01 without resetting enablement or production authorization.
     */
    private function upsertTgsarathi(bool $enabledOutsideProduction): void
    {
        $this->upsertImplementedApi(
            'TGSARATHI_01',
            'TG SARATHI',
            'TGSARATHI',
            'Telangana driving licence lookup by DL number.',
            'tgsarathi_01',
            '/ulip/v1.0.0/TGSARATHI/01',
            $enabledOutsideProduction,
        );
    }

    /**
     * Promote UDYAM_01 without resetting an existing enablement or production authorization.
     */
    private function upsertUdyam(bool $enabledOutsideProduction): void
    {
        $purposes = [
            'business_udyam_verification',
            'internal_staging_test',
            'internal_admin_probe',
        ];

        $existing = UlipApi::query()->where('code', 'UDYAM_01')->first();
        if ($existing === null) {
            UlipApi::query()->create([
                'code' => 'UDYAM_01',
                'name' => 'Udyam lookup',
                'category' => 'Udyam',
                'description' => 'Udyam lookup by Udyam registration number.',
                'adapter_key' => 'udyam_01',
                'upstream_path' => '/ulip/v1.0.0/UDYAM/01',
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
            'name' => 'Udyam lookup',
            'category' => 'Udyam',
            'description' => 'Udyam lookup by Udyam registration number.',
            'adapter_key' => 'udyam_01',
            'upstream_path' => '/ulip/v1.0.0/UDYAM/01',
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

    private function upsertImplementedApi(
        string $code,
        string $name,
        string $category,
        string $description,
        string $adapterKey,
        string $upstreamPath,
        bool $enabledOutsideProduction,
    ): void {
        $purposes = [
            'business_sarathi_verification',
            'internal_staging_test',
            'internal_admin_probe',
        ];

        $existing = UlipApi::query()->where('code', $code)->first();
        if ($existing === null) {
            UlipApi::query()->create([
                'code' => $code,
                'name' => $name,
                'category' => $category,
                'description' => $description,
                'adapter_key' => $adapterKey,
                'upstream_path' => $upstreamPath,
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
            'name' => $name,
            'category' => $category,
            'description' => $description,
            'adapter_key' => $adapterKey,
            'upstream_path' => $upstreamPath,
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
     * Register a workspace API. Once implemented, reseeding keeps the stored
     * enablement, consumer types, purposes and authorization statuses.
     */
    private function upsertWorkspaceApi(
        string $code,
        string $name,
        string $category,
        string $description,
        string $upstreamPath,
        string $purpose,
        bool $enabledOutsideProduction,
    ): void {
        $metadata = [
            'name' => $name,
            'category' => $category,
            'description' => $description,
            'adapter_key' => strtolower($code),
            'upstream_path' => $upstreamPath,
            'implementation_status' => UlipImplementationStatus::Implemented,
        ];
        $defaults = [
            'is_enabled' => $enabledOutsideProduction,
            'supported_consumer_types' => ['internal_admin', 'workspace'],
            'approved_purposes' => [$purpose, 'internal_staging_test', 'internal_admin_probe'],
        ];

        $existing = UlipApi::query()->where('code', $code)->first();
        if ($existing === null) {
            UlipApi::query()->create([
                'code' => $code,
                ...$metadata,
                ...$defaults,
                'staging_verification_status' => 'pending',
                'production_authorization_status' => 'not_authorized',
            ]);

            return;
        }

        $wasPending = $existing->implementation_status !== UlipImplementationStatus::Implemented;
        $existing->forceFill($wasPending ? [...$metadata, ...$defaults] : $metadata)->save();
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
