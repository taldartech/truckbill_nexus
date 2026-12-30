<?php

declare(strict_types=1);

namespace App\Domains\Print;

use App\Models\LorryReceipt;
use App\Support\Formatting\DisplayNumberFormatter;
use App\Support\Money\DecimalMoney;

/**
 * Resolves the printable Declared Value for one OwnFleet Bilty from existing Goods Value.
 */
final class OwnFleetBiltyDeclaredValue
{
    /**
     * Recorded Bilty Goods Value, or the sum of that Bilty's goods-row values when the header is empty.
     *
     * @return numeric-string|null
     */
    public function amount(LorryReceipt $lr): ?string
    {
        if ($this->isProvided($lr->goods_value)) {
            return DecimalMoney::normalize($lr->goods_value, 2);
        }

        if (! $lr->relationLoaded('goodsRows')) {
            $lr->loadMissing('goodsRows');
        }

        $sum = '0.00';
        $hasValue = false;
        foreach ($lr->goodsRows as $row) {
            if (! $this->isProvided($row->goods_value)) {
                continue;
            }

            $sum = bcadd($sum, DecimalMoney::normalize($row->goods_value, 2), 2);
            $hasValue = true;
        }

        return $hasValue ? $sum : null;
    }

    public function formatted(LorryReceipt $lr): ?string
    {
        $amount = $this->amount($lr);

        return $amount === null ? null : DisplayNumberFormatter::amount($amount);
    }

    private function isProvided(mixed $value): bool
    {
        return $value !== null && $value !== '';
    }
}
