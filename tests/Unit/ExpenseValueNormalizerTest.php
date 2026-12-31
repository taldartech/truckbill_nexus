<?php

declare(strict_types=1);

use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseDateFormat;
use App\Domains\OwnFleet\ExpenseImport\ExpenseValueNormalizer;

test('normalizer reads common statement date and time formats', function (string $date, string $time, string $expected, bool $hasTime): void {
    $parsed = (new ExpenseValueNormalizer)->parseDateTime($date, $time, ExpenseDateFormat::Dmy, 'Asia/Kolkata');

    expect($parsed)->not->toBeNull()
        ->and($parsed['at']->format('Y-m-d H:i:s'))->toBe($expected)
        ->and($parsed['has_time'])->toBe($hasTime);
})->with([
    ['23/12/2026', '10:30 AM', '2026-12-23 10:30:00', true],
    ['23-12-2026 14:05:09', '', '2026-12-23 14:05:09', true],
    ['2026-12-23', '', '2026-12-23 00:00:00', false],
    ['2026-12-23T08:00:00', '', '2026-12-23 08:00:00', true],
    ['23-Dec-2026 08:15 PM', '', '2026-12-23 20:15:00', true],
    ['23 Dec 2026', '0.5', '2026-12-23 12:00:00', true],
    ['46379.5', '', '2026-12-23 12:00:00', true],
    ['23/12/26', '1899-12-30 06:00:00', '2026-12-23 06:00:00', true],
]);

test('normalizer rejects impossible dates and infers the file format', function (): void {
    $normalizer = new ExpenseValueNormalizer;

    expect($normalizer->parseDateTime('31/02/2026', '', ExpenseDateFormat::Dmy, 'Asia/Kolkata'))->toBeNull()
        ->and($normalizer->parseDateTime('Total', '', ExpenseDateFormat::Dmy, 'Asia/Kolkata'))->toBeNull()
        ->and($normalizer->inferDateFormat(['01/02/2026', '03/04/2026']))->toBe(ExpenseDateFormat::Dmy)
        ->and($normalizer->inferDateFormat(['01/02/2026', '03/24/2026']))->toBe(ExpenseDateFormat::Mdy);
});

test('normalizer names invalid dates and times separately', function (): void {
    $normalizer = new ExpenseValueNormalizer;

    $badDate = $normalizer->inspectDateTime('not-a-date', '', ExpenseDateFormat::Dmy, 'Asia/Kolkata');
    $badTime = $normalizer->inspectDateTime('23/12/2026', '25:99', ExpenseDateFormat::Dmy, 'Asia/Kolkata');
    $badBoth = $normalizer->inspectDateTime('not-a-date', 'noon', ExpenseDateFormat::Dmy, 'Asia/Kolkata');
    $badClock = $normalizer->inspectDateTime('23/12/2026 99:99', '', ExpenseDateFormat::Dmy, 'Asia/Kolkata');

    expect($badDate['date_error'])->toBe('Date "not-a-date" is invalid.')
        ->and($badDate['time_error'])->toBeNull()
        ->and($badTime['date_error'])->toBeNull()
        ->and($badTime['time_error'])->toBe('Time "25:99" is invalid.')
        ->and($badBoth['date_error'])->toBe('Date "not-a-date" is invalid.')
        ->and($badBoth['time_error'])->toBe('Time "noon" is invalid.')
        ->and($badClock['date_error'])->toBeNull()
        ->and($badClock['time_error'])->toBe('Time "99:99" is invalid.');
});

test('normalizer parses statement amounts', function (): void {
    $normalizer = new ExpenseValueNormalizer;

    expect($normalizer->parseDecimal('₹ 1,250.50'))->toBe('1250.50')
        ->and($normalizer->parseDecimal('Rs. 450'))->toBe('450.00')
        ->and($normalizer->parseDecimal('40.125 L', 3))->toBe('40.125')
        ->and($normalizer->parseDecimal('(100)'))->toBe('-100.00')
        ->and($normalizer->parseDecimal('abc'))->toBeNull()
        ->and($normalizer->isBlank('-'))->toBeTrue();
});
