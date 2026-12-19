<?php

declare(strict_types=1);

use App\Domains\Ulip\Support\McaResponseSupport;

test('data rows read classic mock data envelope', function () {
    $rows = McaResponseSupport::dataRows([
        'message' => 'Success',
        'data' => [
            ['CIN' => 'U01100AP2018PTC107442', 'COMPANY_NAME' => 'ACME'],
        ],
    ]);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['COMPANY_NAME'])->toBe('ACME');
});

test('data rows unwrap live ULIP gateway response envelope', function () {
    $rows = McaResponseSupport::dataRows([
        'response' => [
            [
                'responseStatus' => 'SUCCESS',
                'response' => [
                    'data' => [
                        ['CIN' => 'U01100AP2018PTC107442', 'COMPANY_NAME' => 'LIVE CO'],
                        ['CIN' => 'U01100AP2018PTC107442', 'FIN_YEAR' => '2023-24', 'TURNOVER' => '1'],
                    ],
                ],
                'message' => ['text' => 'OK'],
            ],
        ],
        'error' => 'false',
        'code' => '200',
        'message' => 'Success',
    ]);

    expect($rows)->toHaveCount(2)
        ->and($rows[0]['COMPANY_NAME'])->toBe('LIVE CO')
        ->and(McaResponseSupport::isBalanceSheetRow($rows[1]))->toBeTrue();
});

test('provider failure detects inner timeout error without treating as success', function () {
    $raw = [
        'response' => [
            [
                'response' => null,
                'responseStatus' => 'ERROR',
                'message' => [
                    'text' => '3rd party API Error: Request Time out',
                ],
            ],
        ],
        'error' => 'false',
        'code' => '200',
        'message' => 'Success',
    ];

    $failure = McaResponseSupport::providerFailure($raw);
    expect($failure)->not->toBeNull()
        ->and($failure['classification'])->toBe('timeout')
        ->and($failure['message'])->toContain('Time out');
});

test('empty data rows are returned for a success payload with no companies', function () {
    expect(McaResponseSupport::dataRows([
        'message' => 'Success',
        'data' => [],
    ]))->toBe([]);
});
