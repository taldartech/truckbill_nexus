<?php

declare(strict_types=1);

use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipEnvironment;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\UlipService;
use App\Models\Ulip\UlipApi;
use App\Models\Ulip\UlipApiRequest;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Database\Seeders\UlipApiCatalogueSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Cache::flush();
    config([
        'ulip.enabled' => true,
    ]);
    fakeUlipHttp();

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

test('mca03 returns company success via faked ULIP HTTP', function () {
    $result = app(UlipService::class)->mca03(ulipExecutionContext(), 'U01100AP2018PTC107442');

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data['company']['COMPANY_NAME'] ?? null)->toContain('MOCK')
        ->and(UlipApiRequest::query()->where('api_code', 'MCA_03')->where('was_dispatched', true)->count())->toBe(1);
});

test('mca04 returns deduplicated directors via faked ULIP HTTP', function () {
    $result = app(UlipService::class)->mca04(ulipExecutionContext(), 'U01100AP2018PTC107442');

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data['directors'] ?? [])->toHaveCount(1)
        ->and($result->data['directors'][0]['DIN'] ?? null)->toBe('09597232');
});

test('mca03 returns no data envelope for designated CIN', function () {
    $result = app(UlipService::class)->mca03(ulipExecutionContext(), 'U01100AP2018PTC000001');

    expect($result->status)->toBe(UlipResultStatus::NoData)
        ->and($result->wasDispatched)->toBeTrue();
});

test('mca03 rejects invalid CIN before dispatch', function () {
    $result = app(UlipService::class)->mca03(ulipExecutionContext(), 'INVALID');

    expect($result->status)->toBe(UlipResultStatus::ValidationRejected)
        ->and($result->wasDispatched)->toBeFalse()
        ->and(UlipApiRequest::query()->where('api_code', 'MCA_03')->where('was_dispatched', true)->count())->toBe(0);
});

test('mca04 rejects disabled API without dispatch', function () {
    UlipApi::query()->where('code', 'MCA_04')->update(['is_enabled' => false]);

    $result = app(UlipService::class)->mca04(ulipExecutionContext(), 'U01100AP2018PTC107442');

    expect($result->status)->toBe(UlipResultStatus::ApiDisabled)
        ->and($result->wasDispatched)->toBeFalse();
});

test('unimplemented catalogue API stays non-executable', function () {
    UlipApi::query()->create([
        'code' => 'FUTURE_01',
        'name' => 'Future API',
        'category' => 'Future',
        'implementation_status' => 'pending_implementation',
        'is_enabled' => true,
        'supported_consumer_types' => ['internal_admin'],
        'approved_purposes' => ['internal_staging_test'],
    ]);

    $result = app(UlipService::class)->execute(
        ulipExecutionContext(),
        'FUTURE_01',
        ['toll' => '1'],
    );

    expect($result->status)->toBe(UlipResultStatus::NotImplemented)
        ->and($result->wasDispatched)->toBeFalse();
});

test('authentication creates auth audit row without secrets', function () {
    app(UlipService::class)->mca05(ulipExecutionContext(), '09597232');

    /** @var UlipApiRequest|null $auth */
    $auth = UlipApiRequest::query()->where('api_code', 'AUTH_LOGIN')->latest('id')->first();
    expect($auth)->not->toBeNull()
        ->and($auth?->is_authentication_call)->toBeTrue()
        ->and((string) ($auth?->sanitized_message ?? ''))->not->toContain('password')
        ->and((string) ($auth?->sanitized_message ?? ''))->not->toContain('ulip-test-token')
        ->and((string) ($auth?->sanitized_message ?? ''))->not->toContain('ulip-test-password');
});

test('mca05 filters sensitive director fields from permitted payload', function () {
    $result = app(UlipService::class)->mca05(ulipExecutionContext(), '09597232');

    $director = $result->data['director'] ?? [];
    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($director)->toHaveKeys(['DIN', 'FIRST_NAME', 'DIN_STATUS'])
        ->and($director)->not->toHaveKey('FATHER_FIRST_NAME')
        ->and($director)->not->toHaveKey('DATE_OF_BIRTH');
});

test('cached bearer token is reused across ULIP calls', function () {
    app(UlipService::class)->mca03(ulipExecutionContext(), 'U01100AP2018PTC107442');
    app(UlipService::class)->mca04(ulipExecutionContext(), 'U01100AP2018PTC107442');

    $logins = 0;
    Http::assertSent(function (Request $request) use (&$logins): bool {
        if (str_contains(strtolower($request->url()), 'login')) {
            $logins++;
        }

        return true;
    });

    expect($logins)->toBe(1)
        ->and(Cache::get('ulip:'.UlipEnvironment::fromApp()->value.':token'))->toBe('ulip-test-token');
});

test('expired cached token is refreshed before the next ULIP call', function () {
    $environment = UlipEnvironment::fromApp();
    app(UlipService::class)->cacheToken($environment, 'stale-token');
    Cache::forget('ulip:'.$environment->value.':token');

    $result = app(UlipService::class)->mca03(ulipExecutionContext(), 'U01100AP2018PTC107442');

    expect($result->status)->toBe(UlipResultStatus::Success);
    Http::assertSent(fn (Request $request): bool => str_contains(strtolower($request->url()), 'login'));
});

test('provider 401 refreshes the token and retries once', function () {
    $mcaCalls = 0;
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);

    replaceUlipHttpFake([
        $host.'/*' => function (Request $request) use (&$mcaCalls) {
            $path = strtolower((string) parse_url($request->url(), PHP_URL_PATH));
            if (str_contains($path, 'login')) {
                return Http::response(['token' => 'refreshed-token'], 200);
            }

            $mcaCalls++;
            if ($mcaCalls === 1) {
                return Http::response(['message' => 'Unauthorized'], 401);
            }

            return Http::response(ulipFakeMca03($request->data()), 200);
        },
    ]);

    $result = app(UlipService::class)->mca03(ulipExecutionContext(), 'U01100AP2018PTC107442');

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($mcaCalls)->toBe(2);
});

test('invalid credentials are rejected by the provider login', function () {
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/ulip/v1.0.0/user/login' => Http::response(['message' => 'Invalid credentials'], 401),
        $host.'/ulip/v1.0.0/MCA/03' => Http::response(ulipFakeMca03(['CIN' => 'U01100AP2018PTC107442']), 200),
    ]);

    $result = app(UlipService::class)->mca03(ulipExecutionContext(), 'U01100AP2018PTC107442');

    expect($result->status)->toBe(UlipResultStatus::AuthenticationFailed)
        ->and($result->wasDispatched)->toBeFalse();
});

test('mca03 classifies an inner provider timeout as provider failed', function () {
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/ulip/v1.0.0/user/login' => Http::response(['token' => 'ulip-test-token'], 200),
        $host.'/ulip/v1.0.0/MCA/03' => Http::response([
            'response' => [[
                'response' => null,
                'responseStatus' => 'ERROR',
                'message' => ['text' => '3rd party API Error: Request Time out'],
            ]],
            'error' => 'false',
            'code' => '200',
            'message' => 'Success',
        ], 200),
    ]);

    $result = app(UlipService::class)->mca03(ulipExecutionContext(), 'U01100AP2018PTC107442');

    expect($result->status)->toBe(UlipResultStatus::ProviderFailed)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->message)->toContain('Time out');
});

test('mca03 does not return success with empty company', function () {
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/ulip/v1.0.0/user/login' => Http::response(['token' => 'ulip-test-token'], 200),
        $host.'/ulip/v1.0.0/MCA/03' => Http::response(['message' => 'Success', 'data' => []], 200),
    ]);

    $result = app(UlipService::class)->mca03(ulipExecutionContext(), 'U01100AP2018PTC107442');

    expect($result->status)->toBe(UlipResultStatus::NoData);
});

test('provider HTTP failure is recorded as provider failed', function () {
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/ulip/v1.0.0/user/login' => Http::response(['token' => 'ulip-test-token'], 200),
        $host.'/ulip/v1.0.0/MCA/03' => Http::response(['message' => 'upstream error'], 500),
    ]);

    $result = app(UlipService::class)->mca03(ulipExecutionContext(), 'U01100AP2018PTC107442');

    expect($result->status)->toBe(UlipResultStatus::ProviderFailed)
        ->and($result->wasDispatched)->toBeTrue();
});
