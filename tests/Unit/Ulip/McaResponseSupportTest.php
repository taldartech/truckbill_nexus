<?php

declare(strict_types=1);

use App\Domains\Ulip\Adapters\Mca\Mca03CompanyAdapter;
use App\Domains\Ulip\Enums\UlipResultStatus;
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

    $parsed = (new Mca03CompanyAdapter)->parseResponse($raw, 200);
    expect($parsed->status)->toBe(UlipResultStatus::ProviderFailed)
        ->and($parsed->data)->toBeNull()
        ->and($parsed->message)->toContain('Time out');
});

test('mca03 does not return success with empty company', function () {
    $parsed = (new Mca03CompanyAdapter)->parseResponse([
        'message' => 'Success',
        'data' => [],
    ], 200);

    expect($parsed->status)->toBe(UlipResultStatus::NoData);
});
