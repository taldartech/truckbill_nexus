<?php

declare(strict_types=1);

namespace App\Domains\Consignment\QuickBilty\Enums;

/**
 * Partload quick-search lifecycle path for a bilty.
 *
 * 1. DirectMain — bilty → challan → main challan dispatch → invoice → payment
 * 2. DirectChallan — bilty → challan dispatch → invoice → payment
 * 3. InwardForward — inward → forward → then same as 1 or 2
 * 4. InwardDelivery — inward → pending delivery → delivery → payment
 */
enum PartloadQuickPath: string
{
    case DirectMain = 'direct_main';
    case DirectChallan = 'direct_challan';
    case InwardForward = 'inward_forward';
    case InwardDelivery = 'inward_delivery';

    public function usesChallan(): bool
    {
        return $this !== self::InwardDelivery;
    }

    public function usesInward(): bool
    {
        return $this === self::InwardForward
            || $this === self::InwardDelivery;
    }

    public function usesDeliveryReceipt(): bool
    {
        return $this === self::InwardDelivery;
    }
}
