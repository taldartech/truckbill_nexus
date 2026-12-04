<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Catalogues;

use App\Models\Company;
use App\Models\FleetAssetCatalogue;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Company-configurable master catalogues for Tyre, Battery, and Maintenance workflows (§21, §35, §45).
 */
final class FleetAssetCatalogueService
{
    public function __construct(
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /**
     * Ensure sensible default catalogue choices exist for a company once per domain.
     */
    public function ensureDefaults(Company $company, string $domain): void
    {
        $exists = FleetAssetCatalogue::query()
            ->where('company_id', $company->id)
            ->where('domain', $domain)
            ->exists();

        if ($exists) {
            return;
        }

        $presets = $this->defaultPresetsFor($domain);
        if ($presets === []) {
            return;
        }

        $now = now();
        $rows = [];
        $order = 10;
        foreach ($presets as $type => $names) {
            foreach ($names as $name) {
                $rows[] = [
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'domain' => $domain,
                    'catalogue_type' => $type,
                    'name' => $name,
                    'name_normalized' => strtolower($name),
                    'code' => null,
                    'meta' => null,
                    'is_system_default' => true,
                    'is_active' => true,
                    'sort_order' => $order++,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        try {
            FleetAssetCatalogue::query()->insert($rows);
        } catch (QueryException) {
            // Concurrent first read seeded defaults cleanly.
        }
    }

    /**
     * @return array<string, list<array{id: string, name: string, code: string|null, is_active: bool, is_system_default: bool}>>
     */
    public function groupedForDomain(Company $company, string $domain, bool $activeOnly = true): array
    {
        $this->ensureDefaults($company, $domain);

        $items = FleetAssetCatalogue::query()
            ->where('company_id', $company->id)
            ->where('domain', $domain)
            ->whereNull('deleted_at')
            ->when($activeOnly, fn ($q) => $q->where('is_active', true))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $grouped = [];
        foreach ($items as $item) {
            $grouped[$item->catalogue_type][] = [
                'id' => $item->id,
                'name' => $item->name,
                'code' => $item->code,
                'is_active' => (bool) $item->is_active,
                'is_system_default' => (bool) $item->is_system_default,
            ];
        }

        return $grouped;
    }

    /**
     * @return Collection<int, FleetAssetCatalogue>
     */
    public function listByType(Company $company, string $domain, string $type, bool $activeOnly = true): Collection
    {
        $this->ensureDefaults($company, $domain);

        return FleetAssetCatalogue::query()
            ->where('company_id', $company->id)
            ->where('domain', $domain)
            ->where('catalogue_type', $type)
            ->whereNull('deleted_at')
            ->when($activeOnly, fn ($q) => $q->where('is_active', true))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    public function create(
        User $actor,
        Company $company,
        string $domain,
        string $catalogueType,
        string $name,
        ?string $code = null,
    ): FleetAssetCatalogue {
        unset($actor);
        $trimmed = trim($name);
        if ($trimmed === '') {
            throw ValidationException::withMessages(['name' => 'Catalogue item name is required.']);
        }

        $normalized = strtolower($trimmed);
        $dup = FleetAssetCatalogue::query()
            ->where('company_id', $company->id)
            ->where('domain', $domain)
            ->where('catalogue_type', $catalogueType)
            ->where('name_normalized', $normalized)
            ->whereNull('deleted_at')
            ->exists();

        if ($dup) {
            throw ValidationException::withMessages(['name' => "[{$trimmed}] already exists in this catalogue."]);
        }

        return $this->auditedTransaction->run(function () use ($company, $domain, $catalogueType, $trimmed, $normalized, $code): FleetAssetCatalogue {
            $item = FleetAssetCatalogue::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'domain' => $domain,
                'catalogue_type' => $catalogueType,
                'name' => $trimmed,
                'name_normalized' => $normalized,
                'code' => filled($code) ? strtoupper(trim((string) $code)) : null,
                'is_system_default' => false,
                'is_active' => true,
                'sort_order' => 500,
            ]);

            $this->audit->write(
                action: AuditAction::Created,
                subjectType: FleetAssetCatalogue::class,
                subjectId: $item->id,
                remark: "Added {$domain}/{$catalogueType}: {$trimmed}",
                before: null,
                after: $item->toArray(),
            );

            return $item;
        });
    }

    public function toggleActive(Company $company, FleetAssetCatalogue $item, bool $isActive, string $remark): FleetAssetCatalogue
    {
        if ($item->company_id !== $company->id) {
            throw ValidationException::withMessages(['catalogue' => 'Catalogue item does not belong to company.']);
        }

        return $this->auditedTransaction->run(function () use ($item, $isActive, $remark): FleetAssetCatalogue {
            $before = $item->toArray();
            $item->forceFill(['is_active' => $isActive])->save();
            $fresh = $item->fresh() ?? $item;

            $this->audit->write(
                action: AuditAction::Updated,
                subjectType: FleetAssetCatalogue::class,
                subjectId: $item->id,
                remark: trim($remark) !== '' ? trim($remark) : 'Updated catalogue status',
                before: $before,
                after: $fresh->toArray(),
            );

            return $fresh;
        });
    }

    /**
     * @return array<string, list<string>>
     */
    private function defaultPresetsFor(string $domain): array
    {
        return match ($domain) {
            'tyre' => [
                'brand' => ['MRF', 'Apollo', 'CEAT', 'JK Tyre', 'Bridgestone', 'Michelin'],
                'model' => ['Steel Muscle', 'EnduRace', 'Super Lug', 'Jet Xtra', 'M729'],
                'size' => ['10.00R20', '295/80R22.5', '11.00R20', '9.00-20', '295/90R20'],
                'tyre_type' => ['Radial', 'Bias / Nylon', 'Tubeless'],
                'condition' => ['New', 'Good', 'Fair', 'Worn', 'Retreaded', 'Damaged'],
                'retread_type' => ['Cold Retread (Precured)', 'Hot Retread (Mold Cure)'],
                'removal_reason' => ['Tread Worn', 'Puncture / Cut', 'Sidewall Damage', 'Rotation', 'Retread Due', 'Warranty Claim', 'Vehicle Sold / Deactivated'],
                'disposal_reason' => ['Tread Exhausted', 'Irrecoverable Cut / Burst', 'Casing Rejection', 'Scrap Sale'],
            ],
            'battery' => [
                'brand' => ['Exide', 'Amaron', 'Luminous', 'SF Sonic', 'Tata Green'],
                'model' => ['Xpress Heavy Duty', 'HiWay', 'Powerzone'],
                'battery_type' => ['Lead-Acid Flooded', 'SMF / Maintenance-Free', 'AGM / Heavy Duty'],
                'voltage' => ['12V', '24V'],
                'capacity_ah' => ['100Ah', '130Ah', '150Ah', '180Ah', '200Ah'],
                'condition' => ['New', 'Healthy', 'Weak Charge', 'Sulfated', 'Dead'],
                'removal_reason' => ['Weak Cranking', 'Dead Cell', 'Warranty Replacement', 'Charging Service', 'Vehicle Maintenance'],
            ],
            'maintenance' => [
                'category' => [
                    'Periodic Service',
                    'Engine',
                    'Transmission',
                    'Clutch',
                    'Brakes',
                    'Suspension',
                    'Steering',
                    'Electrical',
                    'Cooling System',
                    'Fuel System',
                    'Lubrication',
                    'Body Repair',
                    'Tyre',
                    'Battery',
                    'Breakdown',
                    'Other Maintenance',
                ],
            ],
            default => [],
        };
    }
}
