<?php

declare(strict_types=1);

use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipImplementationStatus;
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
    config(['ulip.enabled' => true]);
    fakeUlipHttp();
    (new RbacSeeder)->run();
    (new UlipApiCatalogueSeeder)->run();
});

function ewaybillExecutionContext(?User $user = null): UlipExecutionContext
{
    return new UlipExecutionContext(
        user: $user ?? User::factory()->superAdmin()->create(),
        consumerType: UlipConsumerType::InternalAdmin,
        purpose: 'internal_staging_test',
        correlationId: 'ewaybill:'.uniqid('', true),
    );
}

test('ewaybill01 is catalogued as implemented and remains toggleable', function () {
    $api = UlipApi::query()->where('code', 'EWAYBILL_01')->first();

    expect($api)->not->toBeNull()
        ->and($api?->implementation_status)->toBe(UlipImplementationStatus::Implemented)
        ->and($api?->adapter_key)->toBe('ewaybill_01')
        ->and($api?->upstream_path)->toBe('/ulip/v1.0.0/EWAYBILL/01')
        ->and($api?->is_enabled)->toBeTrue();
});

test('ewaybill01 rejects an invalid ewb number before a payload is built', function () {
    $result = app(UlipService::class)->ewaybill01(ewaybillExecutionContext(), '  12345  ');

    expect($result->status)->toBe(UlipResultStatus::ValidationRejected)
        ->and($result->wasDispatched)->toBeFalse()
        ->and(UlipApiRequest::query()->where('api_code', 'EWAYBILL_01')->where('was_dispatched', true)->count())->toBe(0);
});

test('ewaybill01 sends ewbNo and normalizes a successful bill', function () {
    $result = app(UlipService::class)->ewaybill01(ewaybillExecutionContext(), ' 101000609218 ');

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data['ewb_no'] ?? null)->toBe('101000609218')
        ->and($result->data['from_pincode'] ?? null)->toBe('301404')
        ->and($result->data['to_pincode'] ?? null)->toBe('302014')
        ->and($result->data['status'] ?? null)->toBe('ACT')
        ->and($result->data['hsn_code'] ?? null)->toBeNull()
        ->and($result->data['valid_upto'] ?? null)->toBe('11/12/2017 11:59:00 PM')
        ->and($result->data['vehicles'][0]['vehicle_no'] ?? null)->toBe('RJ14CG4508')
        ->and($result->data['vehicles'][0]['trans_mode'] ?? null)->toBe('1');

    Http::assertSent(function (Request $request): bool {
        if (! str_contains(strtolower($request->url()), '/ewaybill/01')) {
            return true;
        }

        return ($request->data()['ewbNo'] ?? null) === '101000609218'
            && ! array_key_exists('ewb_no', $request->data());
    });

    $logged = UlipApiRequest::query()->where('api_code', 'EWAYBILL_01')->where('was_dispatched', true)->first();
    expect($logged)->not->toBeNull()
        ->and((string) $logged?->request_identifier_masked)->not->toBe('101000609218')
        ->and((string) ($logged?->sanitized_message ?? ''))->not->toContain('Bearer');
});

test('ewaybill01 classifies a nested 404 envelope as no data', function () {
    $result = app(UlipService::class)->ewaybill01(ewaybillExecutionContext(), '111111111111');

    expect($result->status)->toBe(UlipResultStatus::NoData)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data)->toBeNull();
});

test('ewaybill01 fails when the returned bill number does not match the request', function () {
    $result = app(UlipService::class)->ewaybill01(ewaybillExecutionContext(), '871347047092');

    expect($result->status)->toBe(UlipResultStatus::ProviderFailed)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data)->toBeNull();
});

test('ewaybill01 classifies documented provider http failures', function (int $status) {
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/ulip/v1.0.0/user/login' => Http::response(['token' => 'ulip-test-token'], 200),
        $host.'/ulip/v1.0.0/EWAYBILL/01' => Http::response([
            'response' => null,
            'error' => 'true',
            'code' => (string) $status,
            'message' => 'Data format failed OR wrong value entered at: ewbNo. Format should follow [0-9]{12}',
        ], $status),
    ]);

    $result = app(UlipService::class)->ewaybill01(ewaybillExecutionContext(), '101000609218');

    expect($result->status)->toBe(UlipResultStatus::ProviderFailed)
        ->and($result->wasDispatched)->toBeTrue();

    $logged = UlipApiRequest::query()->where('attempt_id', $result->attemptId)->first();
    expect($logged?->http_status)->toBe($status)
        ->and($logged?->error_classification)->toBe('http_'.$status);
})->with([400, 500, 502]);

test('ewaybill01 classifies a persistent provider 403 as authentication failure', function () {
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/ulip/v1.0.0/user/login' => Http::response(['token' => 'ulip-test-token'], 200),
        $host.'/ulip/v1.0.0/EWAYBILL/01' => Http::response([
            'response' => null,
            'error' => 'true',
            'code' => '403',
            'message' => 'Forbidden',
        ], 403),
    ]);

    $result = app(UlipService::class)->ewaybill01(ewaybillExecutionContext(), '101000609218');

    expect($result->status)->toBe(UlipResultStatus::AuthenticationFailed)
        ->and($result->wasDispatched)->toBeTrue();
});

test('ewaybill01 refreshes the token after a provider 401 and retries once', function () {
    $ewaybillCalls = 0;
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);

    replaceUlipHttpFake([
        $host.'/*' => function (Request $request) use (&$ewaybillCalls) {
            $path = strtolower((string) parse_url($request->url(), PHP_URL_PATH));
            if (str_contains($path, 'login')) {
                return Http::response(['token' => 'refreshed-token'], 200);
            }

            $ewaybillCalls++;
            if ($ewaybillCalls === 1) {
                return Http::response(['message' => 'Unauthorized'], 401);
            }

            return Http::response(ulipFakeEwaybill01($request->data()), 200);
        },
    ]);

    $result = app(UlipService::class)->ewaybill01(ewaybillExecutionContext(), '101000609218');

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($ewaybillCalls)->toBe(2);
});

test('ewaybill01 rejects a disabled catalogue row without dispatch', function () {
    UlipApi::query()->where('code', 'EWAYBILL_01')->update(['is_enabled' => false]);

    $result = app(UlipService::class)->ewaybill01(ewaybillExecutionContext(), '101000609218');

    expect($result->status)->toBe(UlipResultStatus::ApiDisabled)
        ->and($result->wasDispatched)->toBeFalse();
});

test('ewaybill01 denies a customer and an internal user without manage permission', function () {
    $customer = User::factory()->customer()->create();
    $internal = User::factory()->internal()->create();

    $customerResult = app(UlipService::class)->ewaybill01(
        ewaybillExecutionContext($customer),
        '101000609218',
    );
    $internalResult = app(UlipService::class)->ewaybill01(
        ewaybillExecutionContext($internal),
        '101000609218',
    );

    expect($customerResult->status)->toBe(UlipResultStatus::AccessDenied)
        ->and($customerResult->wasDispatched)->toBeFalse()
        ->and($internalResult->status)->toBe(UlipResultStatus::AccessDenied)
        ->and($internalResult->wasDispatched)->toBeFalse();
});

test('mca03 and gst01 still succeed after ewaybill01 is implemented', function () {
    $mca = app(UlipService::class)->mca03(ewaybillExecutionContext(), 'U01100AP2018PTC107442');
    $gst = app(UlipService::class)->gst01(ewaybillExecutionContext(), '06AAXCS8821M1ZF');

    expect($mca->status)->toBe(UlipResultStatus::Success)
        ->and($gst->status)->toBe(UlipResultStatus::Success);
});

test('reseeding the catalogue does not reset an operator disablement of ewaybill01', function () {
    UlipApi::query()->where('code', 'EWAYBILL_01')->update(['is_enabled' => false]);

    (new UlipApiCatalogueSeeder)->run();

    expect(UlipApi::query()->where('code', 'EWAYBILL_01')->value('is_enabled'))->toBeFalse();
});
