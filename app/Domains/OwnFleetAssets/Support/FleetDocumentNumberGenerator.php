<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Support;

use App\Domains\Numbering\DocumentNumberAllocator;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;

/**
 * Allocates tenant-scoped sequential human-readable numbers for Phase 10 documents
 * using the existing concurrency-safe DocumentNumberAllocator.
 */
final class FleetDocumentNumberGenerator
{
    public function __construct(
        private readonly DocumentNumberAllocator $allocator = new DocumentNumberAllocator,
    ) {}

    public function next(
        string $companyId,
        DocumentNumberType $type,
        ?string $branchId = null,
        ?string $allocatedToId = null,
        ?string $allocatedToType = null,
    ): string {
        $scope = $branchId !== null ? DocumentNumberScopeType::Branch : DocumentNumberScopeType::Company;
        $result = $this->allocator->allocateNext(
            companyId: $companyId,
            documentType: $type,
            scopeType: $scope,
            branchId: $branchId,
            allocatedToId: $allocatedToId,
            allocatedToType: $allocatedToType,
        );

        $prefix = match ($type) {
            DocumentNumberType::TyreAsset => 'TYR',
            DocumentNumberType::BatteryAsset => 'BAT',
            DocumentNumberType::JobCard => 'JC',
            DocumentNumberType::InventoryPurchase => 'PUR',
            DocumentNumberType::PurchaseReturn => 'PR',
            DocumentNumberType::StockTransfer => 'ST',
            DocumentNumberType::StockAdjustment => 'ADJ',
            DocumentNumberType::VehicleMaintenance => 'MNT',
            DocumentNumberType::VehicleBreakdown => 'BDN',
            default => strtoupper(substr($type->value, 0, 3)),
        };

        return sprintf('%s-%05d', $prefix, (int) $result['number']);
    }
}
