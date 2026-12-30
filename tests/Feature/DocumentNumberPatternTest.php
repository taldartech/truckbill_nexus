<?php

use App\Domains\Numbering\DocumentNumberPattern;
use App\Domains\Numbering\Exceptions\DocumentNumberValidationException;

test('legacy prefix fields convert to an equivalent numbering pattern', function (): void {
    expect(DocumentNumberPattern::fromLegacy('LR-', '-A', false, false))->toBe('LR-{NUMBER}-A')
        ->and(DocumentNumberPattern::fromLegacy('INV/', null, true, false))->toBe('INV/{FY}/{NUMBER}')
        ->and(DocumentNumberPattern::fromLegacy('LR-', null, false, true))->toBe('{BRANCH}-LR-{NUMBER}')
        ->and(DocumentNumberPattern::fromLegacy(null, null, false, false))->toBe('{NUMBER}');
});

test('pattern rendering replaces financial year tokens without evaluating expressions', function (): void {
    $pattern = new DocumentNumberPattern;
    $values = [
        'NUMBER' => '0029',
        'YEAR' => '2026',
        'YY' => '26',
        'FY' => '26-27',
        'FY_FULL' => '2026-2027',
        'MONTH' => '12',
        'BRANCH' => 'UDAIPU',
    ];

    expect($pattern->render('ABC-{FY_FULL}-{NUMBER}', $values))->toBe('ABC-2026-2027-0029')
        ->and($pattern->render('{FY}-{NUMBER}', $values))->toBe('26-27-0029');
});

test('pattern validation requires exactly one number placeholder', function (): void {
    $pattern = new DocumentNumberPattern;

    expect(fn () => $pattern->assertValid('INV-{YEAR}'))
        ->toThrow(DocumentNumberValidationException::class)
        ->and(fn () => $pattern->assertValid('{NUMBER}-{FOO}'))
        ->toThrow(DocumentNumberValidationException::class);
});
