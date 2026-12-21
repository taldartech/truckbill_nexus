<?php

use App\Domains\Master\Catalogue\HsnCode;
use App\Domains\Print\BiltyGoodsHsn;

it('normalizes a blank hsn code to null', function (): void {
    expect(HsnCode::normalize(''))->toBeNull()
        ->and(HsnCode::normalize('  '))->toBeNull()
        ->and(HsnCode::normalize(null))->toBeNull();
});

it('keeps leading zeros on a valid hsn code', function (): void {
    expect(HsnCode::normalize('02523'))->toBe('02523');
});

it('appends a snapshot hsn code to a goods description', function (): void {
    expect(BiltyGoodsHsn::appendToDescription('Cement', '2523'))->toBe('Cement (HSN 2523)')
        ->and(BiltyGoodsHsn::appendToDescription('Cement', null))->toBe('Cement')
        ->and(BiltyGoodsHsn::appendToDescription('', '2523'))->toBe('HSN 2523');
});
