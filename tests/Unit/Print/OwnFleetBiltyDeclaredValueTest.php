<?php

declare(strict_types=1);

use App\Domains\Print\OwnFleetBiltyDeclaredValue;
use App\Models\LorryReceipt;

test('declared value uses the bilty goods value and formats indian currency', function (): void {
    $lr = new LorryReceipt;
    $lr->goods_value = '500000.00';

    expect((new OwnFleetBiltyDeclaredValue)->formatted($lr))->toBe('₹5,00,000.00');
});

test('declared value stays empty when the bilty goods value is missing', function (): void {
    $lr = new LorryReceipt;
    $lr->goods_value = null;
    $lr->setRelation('goodsRows', collect());

    expect((new OwnFleetBiltyDeclaredValue)->formatted($lr))->toBeNull();
});
