<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Inventory;

use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Support\MasterAccess;
use App\Domains\OwnFleetAssets\Enums\SparePartClassification;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\Rbac\PermissionCodes;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Party;
use App\Models\SparePart;
use App\Models\StockMovement;
use App\Models\StoreStockBalance;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Database\CaseInsensitiveLike;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SparePartService
{
    public function __construct(
        private readonly FleetAssetAccess $fleetAccess = new FleetAssetAccess,
        private readonly MasterAccess $masterAccess = new MasterAccess,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, SparePart>
     */
    public function search(User $actor, Company $company, ?Branch $branch = null, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_VIEW,
            'spare_parts_inventory',
        );

        $query = SparePart::query()
            ->where('company_id', $company->id)
            ->with(['preferredVendor:id,name'])
            ->orderBy('name');

        if (isset($filters['classification']) && filled($filters['classification'])) {
            $query->where('part_classification', (string) $filters['classification']);
        }

        if (isset($filters['category']) && filled($filters['category'])) {
            $query->where('category_name', (string) $filters['category']);
        }

        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== '' && $filters['is_active'] !== null) {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $pattern = CaseInsensitiveLike::containsPattern($search);
            $query->where(function ($q) use ($pattern): void {
                $q->whereRaw('LOWER(part_code) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(name) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(COALESCE(manufacturer_part_number, \'\')) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(COALESCE(alternate_part_number, \'\')) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(COALESCE(manufacturer, \'\')) LIKE ?', [$pattern]);
            });
        }

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function create(User $actor, Company $company, ?Branch $branch, array $payload): SparePart
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_SPARE_PART_MANAGE,
            'spare_parts_inventory',
            requireMutation: true,
        );

        $normalized = $this->validateAndNormalize($company, $payload);

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($company, $normalized, $payload): SparePart {
            return $this->auditedTransaction->run(function () use ($company, $normalized, $payload): SparePart {
                $part = SparePart::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    ...$normalized,
                ]);

                $this->audit->write(
                    action: AuditAction::Created,
                    subjectType: SparePart::class,
                    subjectId: $part->id,
                    remark: trim((string) ($payload['remarks'] ?? 'Created spare part')),
                    before: null,
                    after: $part->toArray(),
                );

                return $part->fresh(['preferredVendor']) ?? $part;
            });
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function update(User $actor, Company $company, ?Branch $branch, SparePart $part, array $payload, string $remark = 'Updated spare part'): SparePart
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_SPARE_PART_MANAGE,
            'spare_parts_inventory',
            requireMutation: true,
        );

        if ($part->company_id !== $company->id) {
            throw ValidationException::withMessages(['spare_part' => 'Spare part does not belong to this company.']);
        }

        $merged = [
            ...$part->toArray(),
            'part_classification' => $payload['part_classification'] ?? $part->part_classification->value,
            ...$payload,
        ];
        $normalized = $this->validateAndNormalize($company, $merged, $part->id);

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($part, $normalized, $remark): SparePart {
            return $this->auditedTransaction->run(function () use ($part, $normalized, $remark): SparePart {
                $old = $part->toArray();
                $part->fill($normalized);
                $part->save();

                $this->audit->write(
                    action: AuditAction::Updated,
                    subjectType: SparePart::class,
                    subjectId: $part->id,
                    remark: $remark,
                    before: $old,
                    after: $part->toArray(),
                );

                return $part->fresh(['preferredVendor']) ?? $part;
            });
        });
    }

    public function softDelete(User $actor, Company $company, ?Branch $branch, SparePart $part, string $remark): void
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_SPARE_PART_MANAGE,
            'spare_parts_inventory',
            requireMutation: true,
        );

        if ($part->company_id !== $company->id) {
            throw ValidationException::withMessages(['spare_part' => 'Spare part does not belong to this company.']);
        }

        $hasStock = StoreStockBalance::query()
            ->where('spare_part_id', $part->id)
            ->where(function ($q): void {
                $q->where('physical_qty', '>', 0)->orWhere('reserved_qty', '>', 0);
            })
            ->exists();
        if ($hasStock) {
            throw ValidationException::withMessages([
                'spare_part' => 'Cannot delete a spare part with positive physical or reserved stock.',
            ]);
        }

        if (StockMovement::query()->where('spare_part_id', $part->id)->exists()) {
            throw ValidationException::withMessages([
                'spare_part' => 'Cannot delete a spare part with stock ledger history; deactivate it instead.',
            ]);
        }

        $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($part, $remark): void {
            $this->auditedTransaction->run(function () use ($part, $remark): void {
                $old = $part->toArray();
                $part->is_active = false;
                $part->save();
                $part->delete();

                $this->audit->write(
                    action: AuditAction::Deleted,
                    subjectType: SparePart::class,
                    subjectId: $part->id,
                    remark: $remark,
                    before: $old,
                    after: null,
                );
            });
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function validateAndNormalize(Company $company, array $payload, ?string $ignoreId = null): array
    {
        $code = strtoupper(trim((string) ($payload['part_code'] ?? '')));
        $name = trim((string) ($payload['name'] ?? ''));

        if ($code === '' || $name === '') {
            throw ValidationException::withMessages(['name' => 'Part code and part name are required.']);
        }

        $duplicate = SparePart::query()
            ->where('company_id', $company->id)
            ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
            ->whereRaw('LOWER(part_code) = ?', [strtolower($code)])
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['part_code' => "Part code [{$code}] already exists in this company."]);
        }

        $classification = SparePartClassification::tryFrom((string) ($payload['part_classification'] ?? 'consumable'))
            ?? SparePartClassification::Consumable;

        $allowsFractional = $classification->isSerialized()
            ? false
            : (bool) ($payload['allows_fractional_qty'] ?? false);

        $uom = strtolower(trim((string) ($payload['unit_of_measurement'] ?? 'piece')));
        if ($uom === '') {
            $uom = 'piece';
        }
        if (! $classification->isSerialized() && in_array($uom, ['litre', 'kilogram', 'metre'], true) && ! array_key_exists('allows_fractional_qty', $payload)) {
            $allowsFractional = true;
        }

        $preferredVendorId = isset($payload['preferred_vendor_party_id']) && filled($payload['preferred_vendor_party_id'])
            ? (string) $payload['preferred_vendor_party_id']
            : null;
        if ($preferredVendorId !== null) {
            $vendorOk = Party::query()
                ->where('company_id', $company->id)
                ->whereKey($preferredVendorId)
                ->whereHas('roles', fn ($q) => $q->where('role', PartyRoleType::GeneralVendor->value))
                ->exists();
            if (! $vendorOk) {
                throw ValidationException::withMessages(['preferred_vendor_party_id' => 'Preferred vendor must be a General Vendor in this company.']);
            }
        }

        $gst = max(0.0, min(100.0, (float) ($payload['gst_rate_percent'] ?? 0)));
        $reorder = max(0.0, (float) ($payload['reorder_level'] ?? 0));
        $minStock = max(0.0, (float) ($payload['minimum_stock'] ?? 0));
        $maxRaw = $payload['maximum_stock'] ?? null;
        $maxStock = is_numeric($maxRaw)
            ? max(0.0, (float) $maxRaw)
            : null;

        return [
            'part_code' => $code,
            'name' => $name,
            'category_name' => isset($payload['category_name']) && filled($payload['category_name']) ? trim((string) $payload['category_name']) : null,
            'part_classification' => $classification->value,
            'manufacturer' => isset($payload['manufacturer']) && filled($payload['manufacturer']) ? trim((string) $payload['manufacturer']) : null,
            'manufacturer_part_number' => isset($payload['manufacturer_part_number']) && filled($payload['manufacturer_part_number']) ? trim((string) $payload['manufacturer_part_number']) : null,
            'alternate_part_number' => isset($payload['alternate_part_number']) && filled($payload['alternate_part_number']) ? trim((string) $payload['alternate_part_number']) : null,
            'unit_of_measurement' => $uom,
            'allows_fractional_qty' => $allowsFractional,
            'hsn_code' => isset($payload['hsn_code']) && filled($payload['hsn_code']) ? trim((string) $payload['hsn_code']) : null,
            'gst_rate_percent' => number_format($gst, 3, '.', ''),
            'reorder_level' => number_format($reorder, 3, '.', ''),
            'minimum_stock' => number_format($minStock, 3, '.', ''),
            'maximum_stock' => $maxStock !== null ? number_format($maxStock, 3, '.', '') : null,
            'preferred_vendor_party_id' => $preferredVendorId,
            'storage_location' => isset($payload['storage_location']) && filled($payload['storage_location']) ? trim((string) $payload['storage_location']) : null,
            'compatible_vehicle_types' => isset($payload['compatible_vehicle_types']) && is_array($payload['compatible_vehicle_types']) ? array_values($payload['compatible_vehicle_types']) : null,
            'compatible_makes_models' => isset($payload['compatible_makes_models']) && is_array($payload['compatible_makes_models']) ? array_values($payload['compatible_makes_models']) : null,
            'description' => isset($payload['description']) && filled($payload['description']) ? trim((string) $payload['description']) : null,
            'is_active' => array_key_exists('is_active', $payload) ? (bool) $payload['is_active'] : true,
        ];
    }
}
