<?php

use App\Support\Formatting\DisplayDateFormatter;

test('display date formats date-only values as DD-MM-YYYY', function () {
    expect(DisplayDateFormatter::date('2026-12-08'))->toBe('08-12-2026')
        ->and(DisplayDateFormatter::date('2026-11-23T05:58:26+00:00'))->toBe('23-11-2026')
        ->and(DisplayDateFormatter::date('2026-12-26T18:30:00Z'))->toBe('27-12-2026')
        ->and(DisplayDateFormatter::date(null))->toBe('—');
});

test('print date formats populated values as DD-MMM-YYYY and leaves blanks empty', function () {
    expect(DisplayDateFormatter::dayMonYear('2026-12-25'))->toBe('25-Dec-2026')
        ->and(DisplayDateFormatter::dayMonYear('2026-12-16'))->toBe('16-Dec-2026')
        ->and(DisplayDateFormatter::dayMonYear('02/12/2026'))->toBe('02-Dec-2026')
        ->and(DisplayDateFormatter::dayMonYear('09-12-2026'))->toBe('09-Dec-2026')
        ->and(DisplayDateFormatter::dayMonYear('15-Dec-2026'))->toBe('15-Dec-2026')
        ->and(DisplayDateFormatter::dayMonYear(null))->toBe('')
        ->and(DisplayDateFormatter::dayMonYear(''))->toBe('')
        ->and(DisplayDateFormatter::dayMonYear('—'))->toBe('')
        ->and(DisplayDateFormatter::dayMonYear('2026-12-26T18:30:00Z'))->toBe('27-Dec-2026');
});

test('display datetime uses company timezone', function () {
    $formatted = DisplayDateFormatter::dateTime('2026-12-08T05:58:26+00:00', 'Asia/Kolkata');
    expect($formatted)->toMatch('/^\d{2}-\d{2}-\d{4} \d{2}:\d{2} (AM|PM)$/');
});
