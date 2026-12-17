<?php

declare(strict_types=1);

use App\Support\Presentation\PostalAddressFormatter;

test('postal address formatter appends missing city and state only', function (): void {
    expect(PostalAddressFormatter::line('Plot 12, MIDC Chakan', 'Pune', 'MH'))
        ->toBe('Plot 12, MIDC Chakan, Pune, MH');

    expect(PostalAddressFormatter::line('Plot 12, MIDC Chakan, Pune', 'Pune', 'MH'))
        ->toBe('Plot 12, MIDC Chakan, Pune, MH');

    expect(PostalAddressFormatter::line('Warehouse 4, Bhiwandi, Thane, MH', 'Thane', 'MH'))
        ->toBe('Warehouse 4, Bhiwandi, Thane, MH');

    expect(PostalAddressFormatter::line(null, 'Pune', 'Maharashtra', '411001'))
        ->toBe('Pune, Maharashtra, 411001');

    expect(PostalAddressFormatter::line('  ', null, null, null))->toBe('');
});
