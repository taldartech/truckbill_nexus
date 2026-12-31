<?php

declare(strict_types=1);

use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseImportKind;
use App\Domains\OwnFleet\ExpenseImport\ExpenseColumnMapper;
use App\Domains\OwnFleet\ExpenseImport\ExpenseImportFieldCatalog;

test('column mapper finds the header row below a statement preamble', function (): void {
    $detected = (new ExpenseColumnMapper)->detect([
        ['IOCL Fuel Statement'],
        ['Customer', 'Demo Transport'],
        ['Txn Date', 'Vehicle No', 'Volume', 'Rate', 'Amount', 'Txn ID'],
        ['23/12/2026', 'MH12TRIP0001', '40', '95.5', '3820', 'ABC123'],
    ], ExpenseImportKind::Fuel);

    expect($detected['header_row'])->toBe(2)
        ->and($detected['column_map'])->toMatchArray([
            'transaction_date' => 0,
            'vehicle' => 1,
            'litres' => 2,
            'rate' => 3,
            'amount' => 4,
            'reference' => 5,
        ]);
});

test('fuel card statements map provider column names', function (): void {
    $map = (new ExpenseColumnMapper)->suggest([
        'Card Number', 'Vehicle Number', 'Transaction ID', 'Transaction Date', 'Transaction Time',
        'Retail Outlet Name', 'Product Name', 'Price per Unit', 'Quantity (Ltr.)', 'Transaction Amount (INR)',
    ], ExpenseImportKind::Fuel);

    expect($map)->toMatchArray([
        'vehicle' => 1,
        'reference' => 2,
        'transaction_date' => 3,
        'transaction_time' => 4,
        'location' => 5,
        'rate' => 7,
        'litres' => 8,
        'amount' => 9,
    ]);
});

test('fastag statements prefer the debit column and expose credit filters', function (): void {
    $mapper = new ExpenseColumnMapper;
    $headers = [
        'Transaction Date Time', 'Processed Date Time', 'Licence Plate No', 'Tag Account No.',
        'Activity', 'Plaza Code', 'Transaction Description', 'Unique Transaction ID',
        'Amount(CR)', 'Amount(DR)',
    ];
    $map = $mapper->suggest($headers, ExpenseImportKind::Fastag);

    expect($map)->toMatchArray([
        'transaction_date' => 0,
        'vehicle' => 2,
        'location' => 6,
        'reference' => 7,
        'amount' => 9,
    ])->and($mapper->filters($headers, $map))->toMatchArray(['credit' => 8, 'direction' => 4]);
});

test('templates map every one of their own columns', function (ExpenseImportKind $kind): void {
    $fields = array_values(array_filter(
        (new ExpenseImportFieldCatalog)->fields($kind),
        fn (array $field): bool => $field['template'],
    ));
    $map = (new ExpenseColumnMapper)->suggest(array_column($fields, 'label'), $kind);

    foreach ($fields as $index => $field) {
        expect($map[$field['key']] ?? null)->toBe($index);
    }
})->with([ExpenseImportKind::Fuel, ExpenseImportKind::Fastag]);

test('mapping requirements stay minimal', function (): void {
    $mapper = new ExpenseColumnMapper;

    expect($mapper->missingRequirement(['transaction_date' => 0, 'vehicle' => 1, 'litres' => 2, 'rate' => 3], ExpenseImportKind::Fuel))->toBeNull()
        ->and($mapper->missingRequirement(['transaction_date' => 0, 'vehicle' => 1, 'amount' => 2], ExpenseImportKind::Fuel))->toBeNull()
        ->and($mapper->missingRequirement(['transaction_date' => 0, 'vehicle' => 1, 'litres' => 2], ExpenseImportKind::Fuel))->not->toBeNull()
        ->and($mapper->missingRequirement(['transaction_date' => 0, 'amount' => 1], ExpenseImportKind::Fastag))->not->toBeNull()
        ->and($mapper->missingRequirement(['transaction_date' => 0, 'amount' => 1], ExpenseImportKind::Fastag, true))->toBeNull();
});

test('vendor due is a fuel-only column', function (): void {
    $mapper = new ExpenseColumnMapper;
    $headers = ['Date', 'Vehicle No', 'Amount', 'Vendor Name', 'Vendor Due'];

    expect($mapper->suggest($headers, ExpenseImportKind::Fuel))->toMatchArray(['location' => 3, 'vendor_due' => 4])
        ->and($mapper->suggest($headers, ExpenseImportKind::Fastag))->not->toHaveKey('vendor_due')
        ->and(array_column((new ExpenseImportFieldCatalog)->fields(ExpenseImportKind::Fastag), 'key'))->not->toContain('vendor_due');
});
