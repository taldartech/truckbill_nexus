<?php

declare(strict_types=1);

namespace App\Domains\Consignment\QuickBilty;

use App\Domains\Consignment\QuickBilty\Enums\PartloadQuickPath;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Domains\Partload\Enums\PartloadInwardDisposition;
use App\Models\LorryReceipt;
use App\Models\PartloadChallanLine;
use App\Models\PartloadInwardLine;
use App\Models\PartloadMainChallan;
use Illuminate\Support\Collection;

/**
 * Resolves which Partload operational path a bilty is on for Quick Search.
 */
final class PartloadQuickPathResolver
{
    /**
     * @return array{
     *     path: PartloadQuickPath,
     *     challan_lines: Collection<int, PartloadChallanLine>,
     *     inward_lines: Collection<int, PartloadInwardLine>,
     *     main_challan: PartloadMainChallan|null,
     *     has_dispatch: bool,
     *     has_forward: bool,
     *     has_delivery_disposition: bool
     * }
     */
    public function analyze(LorryReceipt $lr): array
    {
        /** @var Collection<int, PartloadChallanLine> $challanLines */
        $challanLines = $lr->relationLoaded('partloadChallanLines')
            ? $lr->partloadChallanLines
            : collect();

        $activeChallanLines = $challanLines->filter(
            static fn (PartloadChallanLine $line): bool => $line->challan !== null
                && $line->challan->status !== PartloadChallanStatus::Cancelled,
        );

        $hasDispatch = $activeChallanLines->contains(
            static fn (PartloadChallanLine $line): bool => $line->challan?->dispatched_at !== null
                || $line->challan?->status === PartloadChallanStatus::InProgress
                || $line->challan?->status === PartloadChallanStatus::Completed,
        );

        $mainChallan = $activeChallanLines
            ->map(static fn (PartloadChallanLine $line) => $line->challan?->mainChallan)
            ->filter()
            ->first();

        /** @var Collection<int, PartloadInwardLine> $inwardLines */
        $inwardLines = $lr->relationLoaded('partloadInwardLines')
            ? $lr->partloadInwardLines
            : collect();

        $hasForward = $inwardLines->contains(
            fn (PartloadInwardLine $line): bool => $this->dispositionIs($line, PartloadInwardDisposition::Forward),
        );
        $hasDeliveryDisposition = $inwardLines->contains(
            fn (PartloadInwardLine $line): bool => $this->dispositionIs($line, PartloadInwardDisposition::Delivery),
        );

        // Forward continues the challan network; delivery is local last-mile; else origin challan.
        $path = match (true) {
            $hasForward => PartloadQuickPath::InwardForward,
            $hasDeliveryDisposition => PartloadQuickPath::InwardDelivery,
            $mainChallan !== null => PartloadQuickPath::DirectMain,
            default => PartloadQuickPath::DirectChallan,
        };

        return [
            'path' => $path,
            'challan_lines' => $activeChallanLines->values(),
            'inward_lines' => $inwardLines->values(),
            'main_challan' => $mainChallan,
            'has_dispatch' => $hasDispatch,
            'has_forward' => $hasForward,
            'has_delivery_disposition' => $hasDeliveryDisposition,
        ];
    }

    public function resolve(LorryReceipt $lr): PartloadQuickPath
    {
        return $this->analyze($lr)['path'];
    }

    private function dispositionIs(PartloadInwardLine $line, PartloadInwardDisposition $expected): bool
    {
        if ($line->disposition instanceof PartloadInwardDisposition) {
            return $line->disposition === $expected;
        }

        return (string) $line->disposition === $expected->value;
    }
}
