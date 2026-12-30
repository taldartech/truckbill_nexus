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
        ?string $documentDate = null,
    ): string {
        $scope = $branchId !== null ? DocumentNumberScopeType::Branch : DocumentNumberScopeType::Company;
        $result = $this->allocator->allocateNext(
            companyId: $companyId,
            documentType: $type,
            scopeType: $scope,
            branchId: $branchId,
            allocatedToId: $allocatedToId,
            allocatedToType: $allocatedToType,
            documentDate: $documentDate,
        );

        return $result['number'];
    }
}
