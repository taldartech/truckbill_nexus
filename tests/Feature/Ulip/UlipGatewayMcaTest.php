<?php

declare(strict_types=1);

use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Gateway\UlipGateway;
use App\Models\Ulip\UlipApi;
use App\Models\Ulip\UlipApiRequest;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Database\Seeders\UlipApiCatalogueSeeder;
use Illuminate\Support\Facades\Redis;

beforeEach(function (): void {
    Redis::flushdb();
    config([
        'ulip.enabled' => true,
        'ulip.environment' => 'mock',
        'ulip.force_mock' => true,
    ]);

    (new RbacSeeder)->run();
    (new UlipApiCatalogueSeeder)->run();
});

function ulipExecutionContext(): UlipExecutionContext
{
    return new UlipExecutionContext(
        user: User::factory()->superAdmin()->create(),
        consumerType: UlipConsumerType::InternalAdmin,
        purpose: 'internal_staging_test',
        correlationId: 'test:'.uniqid('', true),
    );
}

test('gateway returns MCA company success via mock transport', function () {
    $result = app(UlipGateway::class)->execute(
        ulipExecutionContext(),
        'MCA_03',
        ['cin' => 'U01100AP2018PTC107442'],
    );

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data['company']['COMPANY_NAME'] ?? null)->toContain('MOCK')
        ->and(UlipApiRequest::query()->where('api_code', 'MCA_03')->where('was_dispatched', true)->count())->toBe(1);
});

test('gateway returns MCA no data envelope for designated CIN', function () {
    $result = app(UlipGateway::class)->execute(
        ulipExecutionContext(),
        'MCA_03',
        ['cin' => 'U01100AP2018PTC000001'],
    );

    expect($result->status)->toBe(UlipResultStatus::NoData)
        ->and($result->wasDispatched)->toBeTrue();
});

test('gateway rejects invalid CIN before dispatch', function () {
    $result = app(UlipGateway::class)->execute(
        ulipExecutionContext(),
        'MCA_03',
        ['cin' => 'INVALID'],
    );

    expect($result->status)->toBe(UlipResultStatus::ValidationRejected)
        ->and($result->wasDispatched)->toBeFalse()
        ->and(UlipApiRequest::query()->where('api_code', 'MCA_03')->where('was_dispatched', true)->count())->toBe(0);
});

test('gateway rejects disabled API without dispatch', function () {
    UlipApi::query()->where('code', 'MCA_04')->update(['is_enabled' => false]);

    $result = app(UlipGateway::class)->execute(
        ulipExecutionContext(),
        'MCA_04',
        ['cin' => 'U01100AP2018PTC107442'],
    );

    expect($result->status)->toBe(UlipResultStatus::ApiDisabled)
        ->and($result->wasDispatched)->toBeFalse();
});

test('gateway rejects unimplemented API', function () {
    $result = app(UlipGateway::class)->execute(
        ulipExecutionContext(),
        'GST_01',
        ['gstin' => '29ABCDE1234F1Z5'],
    );

    expect($result->status)->toBe(UlipResultStatus::NotImplemented)
        ->and($result->wasDispatched)->toBeFalse();
});

test('gateway rejects zero quota without dispatch', function () {
    UlipApi::query()->where('code', 'MCA_05')->update([
        'default_daily_limit' => 0,
    ]);

    $result = app(UlipGateway::class)->execute(
        ulipExecutionContext(),
        'MCA_05',
        ['din' => '09597232'],
    );

    expect($result->status)->toBe(UlipResultStatus::QuotaExceeded)
        ->and($result->wasDispatched)->toBeFalse();
});

test('mock authentication creates auth audit row without secrets', function () {
    app(UlipGateway::class)->execute(
        ulipExecutionContext(),
        'MCA_05',
        ['din' => '09597232'],
    );

    /** @var UlipApiRequest|null $auth */
    $auth = UlipApiRequest::query()->where('api_code', 'AUTH_LOGIN')->latest('id')->first();
    expect($auth)->not->toBeNull()
        ->and($auth?->is_authentication_call)->toBeTrue()
        ->and((string) ($auth?->sanitized_message ?? ''))->not->toContain('password')
        ->and((string) ($auth?->sanitized_message ?? ''))->not->toContain('mock-ulip-token');
});

test('MCA05 filters sensitive director fields from permitted payload', function () {
    $result = app(UlipGateway::class)->execute(
        ulipExecutionContext(),
        'MCA_05',
        ['din' => '09597232'],
    );

    $director = $result->data['director'] ?? [];
    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($director)->toHaveKeys(['DIN', 'FIRST_NAME', 'DIN_STATUS'])
        ->and($director)->not->toHaveKey('FATHER_FIRST_NAME')
        ->and($director)->not->toHaveKey('DATE_OF_BIRTH');
});
