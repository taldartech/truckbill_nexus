<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Inventory;

use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\OwnFleetAssets\Enums\BatteryStatus;
use App\Domains\OwnFleetAssets\Enums\SparePartClassification;
use App\Domains\OwnFleetAssets\Enums\TyreStatus;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use App\Domains\OwnFleetAssets\Support\FleetDocumentNumberGenerator;
use App\Models\Battery;
use App\Models\BatteryLifecycleEvent;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FleetStore;
use App\Models\InventoryPurchase;
use App\Models\InventoryPurchaseItem;
use App\Models\SparePart;
use App\Models\Tyre;
use App\Models\TyreLifecycleEvent;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Creates in-stock tyre/battery records from a purchase receipt without
 * posting a second store receipt or treating the asset as installed.
 */
final class PurchasedSerializedAssetRegistrar
{
    public function __construct(
        private readonly FleetDocumentNumberGenerator $numbers = new FleetDocumentNumberGenerator,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $units
     */
    public function registerForPurchaseItem(
        User $actor,
        Company $company,
        Branch $branch,
        FleetStore $store,
        InventoryPurchase $purchase,
        InventoryPurchaseItem $item,
        SparePart $part,
        array $units,
        string $purchaseCost,
    ): void {
        $classification = $part->part_classification;
        if ($classification === SparePartClassification::Tyre) {
            foreach ($units as $index => $unit) {
                $this->registerTyre($actor, $company, $branch, $store, $purchase, $item, $part, $unit, $purchaseCost, $index);
            }

            return;
        }

        if ($classification === SparePartClassification::Battery) {
            foreach ($units as $index => $unit) {
                $this->registerBattery($actor, $company, $branch, $store, $purchase, $item, $part, $unit, $purchaseCost, $index);
            }
        }
    }

    public function assertPurchaseAssetsAreUnused(InventoryPurchase $purchase): void
    {
        $blockedTyre = Tyre::query()
            ->where('company_id', $purchase->company_id)
            ->where('inventory_purchase_id', $purchase->id)
            ->whereNull('deleted_at')
            ->where('status', '!=', TyreStatus::InStock->value)
            ->exists();

        $blockedBattery = Battery::query()
            ->where('company_id', $purchase->company_id)
            ->where('inventory_purchase_id', $purchase->id)
            ->whereNull('deleted_at')
            ->where('status', '!=', BatteryStatus::InStock->value)
            ->exists();

        if ($blockedTyre || $blockedBattery) {
            throw ValidationException::withMessages([
                'purchase' => 'This purchase contains installed, consumed, repaired or disposed assets and cannot be cancelled until those dependent transactions are reversed.',
            ]);
        }
    }

    public function retireUnusedPurchaseAssets(InventoryPurchase $purchase, string $remark): void
    {
        $this->assertPurchaseAssetsAreUnused($purchase);

        Tyre::query()
            ->where('company_id', $purchase->company_id)
            ->where('inventory_purchase_id', $purchase->id)
            ->whereNull('deleted_at')
            ->where('status', TyreStatus::InStock->value)
            ->get()
            ->each(function (Tyre $tyre) use ($remark): void {
                $tyre->forceFill(['remarks' => trim(($tyre->remarks ? $tyre->remarks.' · ' : '').'Retired with purchase cancel: '.$remark)])->save();
                $tyre->delete();
            });

        Battery::query()
            ->where('company_id', $purchase->company_id)
            ->where('inventory_purchase_id', $purchase->id)
            ->whereNull('deleted_at')
            ->where('status', BatteryStatus::InStock->value)
            ->get()
            ->each(function (Battery $battery) use ($remark): void {
                $battery->forceFill(['remarks' => trim(($battery->remarks ? $battery->remarks.' · ' : '').'Retired with purchase cancel: '.$remark)])->save();
                $battery->delete();
            });
    }

    /**
     * @param  array<string, mixed>  $unit
     */
    private function registerTyre(
        User $actor,
        Company $company,
        Branch $branch,
        FleetStore $store,
        InventoryPurchase $purchase,
        InventoryPurchaseItem $item,
        SparePart $part,
        array $unit,
        string $purchaseCost,
        int $index,
    ): void {
        $serial = strtoupper(trim((string) ($unit['serial_number'] ?? '')));
        if ($serial === '') {
            throw ValidationException::withMessages(["items.{$item->id}.units.{$index}.serial_number" => 'Tyre serial number is required.']);
        }
        if (Tyre::query()->where('company_id', $company->id)->where('serial_normalized', $serial)->whereNull('deleted_at')->exists()) {
            throw ValidationException::withMessages(['serial_number' => "Tyre serial [{$serial}] already exists for this company."]);
        }

        $internalNumber = $this->numbers->next($company->id, DocumentNumberType::TyreAsset);
        $brand = filled($unit['brand'] ?? null) ? trim((string) $unit['brand']) : (string) ($part->manufacturer ?: $part->name);
        $size = filled($unit['size'] ?? null)
            ? trim((string) $unit['size'])
            : (string) ($part->manufacturer_part_number ?: $part->name);

        try {
            $tyre = Tyre::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'branch_id' => $store->branch_id,
                'internal_number' => $internalNumber,
                'serial_number' => $serial,
                'serial_normalized' => $serial,
                'barcode_qr_code' => $internalNumber,
                'spare_part_id' => $part->id,
                'store_id' => $store->id,
                'brand' => $brand,
                'model' => filled($unit['model'] ?? null) ? trim((string) $unit['model']) : $part->manufacturer_part_number,
                'size' => $size,
                'tyre_type' => filled($unit['tyre_type'] ?? null) ? trim((string) $unit['tyre_type']) : 'Radial',
                'purchase_date' => $purchase->receipt_date->toDateString(),
                'supplier_party_id' => $purchase->supplier_party_id,
                'inventory_purchase_id' => $purchase->id,
                'purchase_cost' => FleetDecimal::scale($purchaseCost, 2),
                'warranty_expiry_date' => $item->warranty_expiry_date?->toDateString(),
                'initial_condition' => 'New',
                'current_condition' => 'New',
                'status' => TyreStatus::InStock->value,
                'remarks' => "Received via purchase {$purchase->purchase_number}",
                'created_by_user_id' => (int) $actor->id,
            ]);
        } catch (QueryException $e) {
            if ($this->isUniqueConstraint($e)) {
                throw ValidationException::withMessages(['serial_number' => "Duplicate tyre serial [{$serial}] detected."]);
            }
            throw $e;
        }

        TyreLifecycleEvent::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'tyre_id' => $tyre->id,
            'event_type' => 'purchased',
            'event_date' => $purchase->receipt_date->toDateString(),
            'amount' => FleetDecimal::scale($purchaseCost, 2),
            'vendor_party_id' => $purchase->supplier_party_id,
            'source_type' => InventoryPurchase::class,
            'source_id' => $purchase->id,
            'remarks' => "Purchased {$tyre->brand} {$tyre->size} ({$tyre->serial_number}) into store stock",
            'created_by_user_id' => (int) $actor->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $unit
     */
    private function registerBattery(
        User $actor,
        Company $company,
        Branch $branch,
        FleetStore $store,
        InventoryPurchase $purchase,
        InventoryPurchaseItem $item,
        SparePart $part,
        array $unit,
        string $purchaseCost,
        int $index,
    ): void {
        $serial = strtoupper(trim((string) ($unit['serial_number'] ?? '')));
        if ($serial === '') {
            throw ValidationException::withMessages(["items.{$item->id}.units.{$index}.serial_number" => 'Battery serial number is required.']);
        }
        if (Battery::query()->where('company_id', $company->id)->where('serial_normalized', $serial)->whereNull('deleted_at')->exists()) {
            throw ValidationException::withMessages(['serial_number' => "Battery serial [{$serial}] already exists for this company."]);
        }

        $internalNumber = $this->numbers->next($company->id, DocumentNumberType::BatteryAsset);
        $brand = filled($unit['brand'] ?? null) ? trim((string) $unit['brand']) : (string) ($part->manufacturer ?: $part->name);

        try {
            $battery = Battery::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'branch_id' => $store->branch_id,
                'internal_number' => $internalNumber,
                'serial_number' => $serial,
                'serial_normalized' => $serial,
                'barcode_qr_code' => $internalNumber,
                'spare_part_id' => $part->id,
                'store_id' => $store->id,
                'brand' => $brand,
                'model' => filled($unit['model'] ?? null) ? trim((string) $unit['model']) : $part->manufacturer_part_number,
                'battery_type' => filled($unit['battery_type'] ?? null) ? trim((string) $unit['battery_type']) : 'Lead-Acid Flooded',
                'voltage' => filled($unit['voltage'] ?? null) ? trim((string) $unit['voltage']) : '12V',
                'capacity_ah' => filled($unit['capacity_ah'] ?? null) ? trim((string) $unit['capacity_ah']) : '150Ah',
                'purchase_date' => $purchase->receipt_date->toDateString(),
                'supplier_party_id' => $purchase->supplier_party_id,
                'inventory_purchase_id' => $purchase->id,
                'purchase_cost' => FleetDecimal::scale($purchaseCost, 2),
                'warranty_start_date' => $purchase->receipt_date->toDateString(),
                'warranty_expiry_date' => $item->warranty_expiry_date?->toDateString(),
                'initial_condition' => 'New',
                'current_condition' => 'New',
                'status' => BatteryStatus::InStock->value,
                'remarks' => "Received via purchase {$purchase->purchase_number}",
                'created_by_user_id' => (int) $actor->id,
            ]);
        } catch (QueryException $e) {
            if ($this->isUniqueConstraint($e)) {
                throw ValidationException::withMessages(['serial_number' => "Duplicate battery serial [{$serial}] detected."]);
            }
            throw $e;
        }

        BatteryLifecycleEvent::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'battery_id' => $battery->id,
            'event_type' => 'purchased',
            'event_date' => $purchase->receipt_date->toDateString(),
            'amount' => FleetDecimal::scale($purchaseCost, 2),
            'vendor_party_id' => $purchase->supplier_party_id,
            'source_type' => InventoryPurchase::class,
            'source_id' => $purchase->id,
            'remarks' => "Purchased {$battery->brand} ({$battery->serial_number}) into store stock",
            'created_by_user_id' => (int) $actor->id,
        ]);
    }

    private function isUniqueConstraint(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? null;
        $driverCode = $e->errorInfo[1] ?? null;

        return $sqlState === '23505' || $sqlState === '23000' || $driverCode === 1062;
    }
}
