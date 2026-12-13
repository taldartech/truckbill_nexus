<?php

namespace App\Domains\Partload\Challan;

use App\Domains\Consignment\Dependency\LrDependencyBlocker;
use App\Domains\Consignment\Dependency\LrDependencyGuard;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Models\LorryReceipt;
use App\Models\PartloadChallanLine;
use Illuminate\Database\Eloquent\Builder;

/**
 * Blocks LR cancel and soft-delete while a non-cancelled Partload Challan still loads the Bilty.
 *
 * Occupying statuses are Created, In Progress, and Completed. A cancelled challan, or a
 * soft-deleted line, releases the Bilty.
 */
final class PartloadChallanLrDependencyGuard implements LrDependencyGuard
{
    public function blockersForCancel(LorryReceipt $lorryReceipt): array
    {
        if (! $this->occupyingLineExists($lorryReceipt)) {
            return [];
        }

        return [
            new LrDependencyBlocker(
                code: 'partload_challan.active',
                message: 'Cannot cancel LR while it is loaded on an active Partload Challan.',
                source: 'partload.challan',
            ),
        ];
    }

    public function blockersForSoftDelete(LorryReceipt $lorryReceipt): array
    {
        if (! $this->occupyingLineExists($lorryReceipt)) {
            return [];
        }

        return [
            new LrDependencyBlocker(
                code: 'partload_challan.active',
                message: 'Cannot soft-delete LR while it is loaded on an active Partload Challan.',
                source: 'partload.challan',
            ),
        ];
    }

    private function occupyingLineExists(LorryReceipt $lorryReceipt): bool
    {
        return PartloadChallanLine::query()
            ->where('company_id', $lorryReceipt->company_id)
            ->where('lorry_receipt_id', $lorryReceipt->id)
            ->whereNull('deleted_at')
            ->whereHas('challan', function (Builder $challan) use ($lorryReceipt): void {
                $challan->where('company_id', $lorryReceipt->company_id)
                    ->whereNull('deleted_at')
                    ->whereIn('status', PartloadChallanStatus::occupyingValues());
            })
            ->exists();
    }
}
