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

function sarathiExecutionContext(?User $user = null): UlipExecutionContext
{
    return new UlipExecutionContext(
        user: $user ?? User::factory()->superAdmin()->create(),
        consumerType: UlipConsumerType::InternalAdmin,
        purpose: 'internal_staging_test',
        correlationId: 'sarathi:'.uniqid('', true),
    );
}

test('sarathi apis are catalogued as implemented and remain toggleable', function () {
    $sarathi01 = UlipApi::query()->where('code', 'SARATHI_01')->first();
    $sarathi02 = UlipApi::query()->where('code', 'SARATHI_02')->first();

    expect($sarathi01)->not->toBeNull()
        ->and($sarathi01?->implementation_status)->toBe(UlipImplementationStatus::Implemented)
        ->and($sarathi01?->adapter_key)->toBe('sarathi_01')
        ->and($sarathi01?->upstream_path)->toBe('/ulip/v1.0.0/SARATHI/01')
        ->and($sarathi01?->is_enabled)->toBeTrue()
        ->and($sarathi02?->implementation_status)->toBe(UlipImplementationStatus::Implemented)
        ->and($sarathi02?->adapter_key)->toBe('sarathi_02')
        ->and($sarathi02?->upstream_path)->toBe('/ulip/v1.0.0/SARATHI/02')
        ->and($sarathi02?->is_enabled)->toBeTrue();
});

test('sarathi02 rejects an invalid dl number before a payload is built', function (string $dlNumber) {
    $result = app(UlipService::class)->sarathi02(sarathiExecutionContext(), $dlNumber);

    expect($result->status)->toBe(UlipResultStatus::ValidationRejected)
        ->and($result->wasDispatched)->toBeFalse()
        ->and(UlipApiRequest::query()->where('api_code', 'SARATHI_02')->where('was_dispatched', true)->count())->toBe(0);
})->with(['  ', 'ABC', '12345678']);

test('sarathi01 rejects an invalid dob before a payload is built', function (string $dob) {
    $result = app(UlipService::class)->sarathi01(sarathiExecutionContext(), 'GJ04 20120005008', $dob);

    expect($result->status)->toBe(UlipResultStatus::ValidationRejected)
        ->and($result->wasDispatched)->toBeFalse();
})->with(['26-05-1987', '2020-02-31']);

test('sarathi02 fails when the provider returns a different licence number', function () {
    $result = app(UlipService::class)->sarathi02(sarathiExecutionContext(), 'UP9620110001441');

    expect($result->status)->toBe(UlipResultStatus::ProviderFailed)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data)->toBeNull();
});

test('sarathi02 sends a compact dlnumber and normalizes a successful licence', function () {
    $result = app(UlipService::class)->sarathi02(sarathiExecutionContext(), ' UP96 20110001440 ');

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data['dl_number'] ?? null)->toBe('UP9620110001440')
        ->and($result->data['holder_name'] ?? null)->toBe('RAMSANEHI')
        ->and($result->data['status'] ?? null)->toBe('Active.')
        ->and($result->data['non_transport_valid_to'] ?? null)->toBe('27-04-2031')
        ->and($result->data['transport_valid_to'] ?? null)->toBe('16-02-2028')
        ->and($result->data['vehicle_classes'][1]['description'] ?? null)->toBe('LIGHT MOTOR VEHICLE')
        ->and($result->data['vehicle_classes'][2]['code'] ?? null)->toBe('10');

    Http::assertSent(function (Request $request): bool {
        if (! str_contains(strtolower($request->url()), '/sarathi/02')) {
            return true;
        }

        return ($request->data()['dlnumber'] ?? null) === 'UP9620110001440'
            && ! array_key_exists('dob', $request->data());
    });

    $logged = UlipApiRequest::query()->where('api_code', 'SARATHI_02')->where('was_dispatched', true)->first();
    expect($logged)->not->toBeNull()
        ->and((string) $logged?->request_identifier_masked)->not->toBe('UP9620110001440')
        ->and((string) ($logged?->sanitized_message ?? ''))->not->toContain('Bearer');
});

test('sarathi01 sends dlnumber and dob and normalizes a successful licence', function () {
    $result = app(UlipService::class)->sarathi01(
        sarathiExecutionContext(),
        'GJ0420120005008',
        '1987-05-26',
    );

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->data['holder_name'] ?? null)->toBe('RAMSANEHI')
        ->and($result->data['dob'] ?? null)->toBe('1987-05-26')
        ->and($result->data['vehicle_classes'][0]['code'] ?? null)->toBe('LMV');

    Http::assertSent(function (Request $request): bool {
        if (! str_contains(strtolower($request->url()), '/sarathi/01')) {
            return true;
        }

        return ($request->data()['dlnumber'] ?? null) === 'GJ04 20120005008'
            && ($request->data()['dob'] ?? null) === '1987-05-26';
    });
});

test('sarathi02 classifies the documented not-found envelope as no data', function () {
    $result = app(UlipService::class)->sarathi02(sarathiExecutionContext(), 'MH1420990000001');

    expect($result->status)->toBe(UlipResultStatus::NoData)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data)->toBeNull();
});

test('sarathi01 classifies the documented not-found envelope as no data', function () {
    $result = app(UlipService::class)->sarathi01(
        sarathiExecutionContext(),
        'GJ04 20120005008',
        '1990-01-01',
    );

    expect($result->status)->toBe(UlipResultStatus::NoData)
        ->and($result->wasDispatched)->toBeTrue();
});

test('sarathi01 fails when the returned licence number does not match the request', function () {
    $result = app(UlipService::class)->sarathi01(
        sarathiExecutionContext(),
        'MH12 20180009999',
        '1987-05-26',
    );

    expect($result->status)->toBe(UlipResultStatus::ProviderFailed)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data)->toBeNull();
});

test('sarathi02 classifies documented provider http failures', function (int $status) {
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/ulip/v1.0.0/user/login' => Http::response(['token' => 'ulip-test-token'], 200),
        $host.'/ulip/v1.0.0/SARATHI/02' => Http::response([
            'response' => null,
            'error' => 'true',
            'code' => (string) $status,
            'message' => 'Data format failed OR wrong value entered at: dlnumber.',
        ], $status),
    ]);

    $result = app(UlipService::class)->sarathi02(sarathiExecutionContext(), 'UP9620110001440');

    expect($result->status)->toBe(UlipResultStatus::ProviderFailed)
        ->and($result->wasDispatched)->toBeTrue();

    $logged = UlipApiRequest::query()->where('attempt_id', $result->attemptId)->first();
    expect($logged?->http_status)->toBe($status)
        ->and($logged?->error_classification)->toBe('http_'.$status);
})->with([400, 500, 502]);

test('sarathi02 classifies a persistent provider 403 as authentication failure', function () {
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/ulip/v1.0.0/user/login' => Http::response(['token' => 'ulip-test-token'], 200),
        $host.'/ulip/v1.0.0/SARATHI/02' => Http::response([
            'response' => null,
            'error' => 'true',
            'code' => '403',
            'message' => 'Forbidden',
        ], 403),
    ]);

    $result = app(UlipService::class)->sarathi02(sarathiExecutionContext(), 'UP9620110001440');

    expect($result->status)->toBe(UlipResultStatus::AuthenticationFailed)
        ->and($result->wasDispatched)->toBeTrue();
});

test('sarathi02 refreshes the token after a provider 401 and retries once', function () {
    $sarathiCalls = 0;
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);

    replaceUlipHttpFake([
        $host.'/*' => function (Request $request) use (&$sarathiCalls) {
            $path = strtolower((string) parse_url($request->url(), PHP_URL_PATH));
            if (str_contains($path, 'login')) {
                return Http::response(['token' => 'refreshed-token'], 200);
            }

            $sarathiCalls++;
            if ($sarathiCalls === 1) {
                return Http::response(['message' => 'Unauthorized'], 401);
            }

            return Http::response(ulipFakeSarathi02($request->data()), 200);
        },
    ]);

    $result = app(UlipService::class)->sarathi02(sarathiExecutionContext(), 'UP9620110001440');

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($sarathiCalls)->toBe(2);
});

test('sarathi02 rejects a disabled catalogue row without dispatch', function () {
    UlipApi::query()->where('code', 'SARATHI_02')->update(['is_enabled' => false]);

    $result = app(UlipService::class)->sarathi02(sarathiExecutionContext(), 'UP9620110001440');

    expect($result->status)->toBe(UlipResultStatus::ApiDisabled)
        ->and($result->wasDispatched)->toBeFalse();
});

test('sarathi02 denies a customer and an internal user without manage permission', function () {
    $customer = User::factory()->customer()->create();
    $internal = User::factory()->internal()->create();

    $customerResult = app(UlipService::class)->sarathi02(
        sarathiExecutionContext($customer),
        'UP9620110001440',
    );
    $internalResult = app(UlipService::class)->sarathi02(
        sarathiExecutionContext($internal),
        'UP9620110001440',
    );

    expect($customerResult->status)->toBe(UlipResultStatus::AccessDenied)
        ->and($customerResult->wasDispatched)->toBeFalse()
        ->and($internalResult->status)->toBe(UlipResultStatus::AccessDenied)
        ->and($internalResult->wasDispatched)->toBeFalse();
});

test('mca03 gst01 and ewaybill01 still succeed after sarathi is implemented', function () {
    $mca = app(UlipService::class)->mca03(sarathiExecutionContext(), 'U01100AP2018PTC107442');
    $gst = app(UlipService::class)->gst01(sarathiExecutionContext(), '06AAXCS8821M1ZF');
    $ewaybill = app(UlipService::class)->ewaybill01(sarathiExecutionContext(), '101000609218');

    expect($mca->status)->toBe(UlipResultStatus::Success)
        ->and($gst->status)->toBe(UlipResultStatus::Success)
        ->and($ewaybill->status)->toBe(UlipResultStatus::Success);
});

test('reseeding the catalogue does not reset an operator disablement of sarathi02', function () {
    UlipApi::query()->where('code', 'SARATHI_02')->update(['is_enabled' => false]);

    (new UlipApiCatalogueSeeder)->run();

    expect(UlipApi::query()->where('code', 'SARATHI_02')->value('is_enabled'))->toBeFalse();
});
