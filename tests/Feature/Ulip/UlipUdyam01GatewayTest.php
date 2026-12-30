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

function udyamExecutionContext(?User $user = null): UlipExecutionContext
{
    return new UlipExecutionContext(
        user: $user ?? User::factory()->superAdmin()->create(),
        consumerType: UlipConsumerType::InternalAdmin,
        purpose: 'internal_staging_test',
        correlationId: 'udyam:'.uniqid('', true),
    );
}

test('udyam01 is catalogued as implemented and remains toggleable', function () {
    $api = UlipApi::query()->where('code', 'UDYAM_01')->first();

    expect($api)->not->toBeNull()
        ->and($api?->implementation_status)->toBe(UlipImplementationStatus::Implemented)
        ->and($api?->adapter_key)->toBe('udyam_01')
        ->and($api?->upstream_path)->toBe('/ulip/v1.0.0/UDYAM/01')
        ->and($api?->is_enabled)->toBeTrue();
});

test('udyam01 rejects an invalid udyam number before a payload is built', function () {
    $result = app(UlipService::class)->udyam01(udyamExecutionContext(), '  UDYAM-AP-1  ');

    expect($result->status)->toBe(UlipResultStatus::ValidationRejected)
        ->and($result->wasDispatched)->toBeFalse()
        ->and(UlipApiRequest::query()->where('api_code', 'UDYAM_01')->where('was_dispatched', true)->count())->toBe(0);
});

test('udyam01 sends UdyamNo and normalizes a successful registration', function () {
    $result = app(UlipService::class)->udyam01(udyamExecutionContext(), ' udyam-ap-01-0019566 ');

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data['udyam_no'] ?? null)->toBe('UDYAM-AP-01-0019566')
        ->and($result->data['enterprise_name'] ?? null)->toBe('SHRI DEVARAKONDA VENKATESH')
        ->and($result->data['owner_name'] ?? null)->toBe('SHRI DEVARAKONDA VENKATESH')
        ->and($result->data['email'] ?? null)->toBe('sv.netcentre143@gmail.com')
        ->and($result->data['state'] ?? null)->toBe('ANDHRA PRADESH')
        ->and($result->data['city_name'] ?? null)->toBe('Anantapur')
        ->and($result->data['pincode'] ?? null)->toBe('515611')
        ->and($result->data['enterprise_type'] ?? null)->toBe('Micro')
        ->and($result->data['address'] ?? null)->toBe('4/440, Tarimela, 515611')
        ->and($result->data['address'] ?? null)->not->toContain('Anantapur')
        ->and($result->data['address'] ?? null)->not->toContain('ANANTHAPUR')
        ->and($result->data['address'] ?? null)->not->toContain('ANDHRA PRADESH')
        ->and($result->data)->not->toHaveKey('SocialCategory')
        ->and($result->data)->not->toHaveKey('Gender')
        ->and($result->data)->not->toHaveKey('PH')
        ->and($result->data)->not->toHaveKey('social_category')
        ->and($result->data)->not->toHaveKey('gender');

    Http::assertSent(function (Request $request): bool {
        if (! str_contains(strtolower($request->url()), '/udyam/01')) {
            return true;
        }

        return ($request->data()['UdyamNo'] ?? null) === 'UDYAM-AP-01-0019566'
            && ! array_key_exists('udyam_no', $request->data());
    });

    $logged = UlipApiRequest::query()->where('api_code', 'UDYAM_01')->where('was_dispatched', true)->first();
    expect($logged)->not->toBeNull()
        ->and((string) $logged?->request_identifier_masked)->not->toBe('UDYAM-AP-01-0019566')
        ->and((string) ($logged?->sanitized_message ?? ''))->not->toContain('Bearer');
});

test('udyam01 classifies a nested wrong detail envelope as no data', function () {
    $result = app(UlipService::class)->udyam01(udyamExecutionContext(), 'UDYAM-AP-01-0000001');

    expect($result->status)->toBe(UlipResultStatus::NoData)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data)->toBeNull();
});

test('udyam01 does not treat a non not-found provider error as no data', function () {
    $result = app(UlipService::class)->udyam01(udyamExecutionContext(), 'UDYAM-AP-01-0088888');

    expect($result->status)->toBe(UlipResultStatus::ProviderFailed)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data)->toBeNull();
});

test('udyam01 fails when the returned registration number does not match the request', function () {
    $result = app(UlipService::class)->udyam01(udyamExecutionContext(), 'UDYAM-AP-01-0099999');

    expect($result->status)->toBe(UlipResultStatus::ProviderFailed)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data)->toBeNull();
});

test('udyam01 classifies documented provider http failures', function (int $status) {
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/ulip/v1.0.0/user/login' => Http::response(['token' => 'ulip-test-token'], 200),
        $host.'/ulip/v1.0.0/UDYAM/01' => Http::response([
            'response' => null,
            'error' => 'true',
            'code' => (string) $status,
            'message' => 'Data format failed OR wrong value entered at: UdyamNo. Format should follow ^UDYAM-[A-Z]{2}-\\d{2}-\\d{7}$',
        ], $status),
    ]);

    $result = app(UlipService::class)->udyam01(udyamExecutionContext(), 'UDYAM-AP-01-0019566');

    expect($result->status)->toBe(UlipResultStatus::ProviderFailed)
        ->and($result->wasDispatched)->toBeTrue();

    $logged = UlipApiRequest::query()->where('attempt_id', $result->attemptId)->first();
    expect($logged?->http_status)->toBe($status)
        ->and($logged?->error_classification)->toBe('http_'.$status);
})->with([400, 500, 502]);

test('udyam01 classifies a persistent provider 403 as authentication failure', function () {
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/ulip/v1.0.0/user/login' => Http::response(['token' => 'ulip-test-token'], 200),
        $host.'/ulip/v1.0.0/UDYAM/01' => Http::response([
            'response' => null,
            'error' => 'true',
            'code' => '403',
            'message' => 'Forbidden',
        ], 403),
    ]);

    $result = app(UlipService::class)->udyam01(udyamExecutionContext(), 'UDYAM-AP-01-0019566');

    expect($result->status)->toBe(UlipResultStatus::AuthenticationFailed)
        ->and($result->wasDispatched)->toBeTrue();
});

test('udyam01 refreshes the token after a provider 401 and retries once', function () {
    $udyamCalls = 0;
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);

    replaceUlipHttpFake([
        $host.'/*' => function (Request $request) use (&$udyamCalls) {
            $path = strtolower((string) parse_url($request->url(), PHP_URL_PATH));
            if (str_contains($path, 'login')) {
                return Http::response(['token' => 'refreshed-token'], 200);
            }

            $udyamCalls++;
            if ($udyamCalls === 1) {
                return Http::response(['message' => 'Unauthorized'], 401);
            }

            return Http::response(ulipFakeUdyam01($request->data()), 200);
        },
    ]);

    $result = app(UlipService::class)->udyam01(udyamExecutionContext(), 'UDYAM-AP-01-0019566');

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($udyamCalls)->toBe(2);
});

test('udyam01 rejects a disabled catalogue row without dispatch', function () {
    UlipApi::query()->where('code', 'UDYAM_01')->update(['is_enabled' => false]);

    $result = app(UlipService::class)->udyam01(udyamExecutionContext(), 'UDYAM-AP-01-0019566');

    expect($result->status)->toBe(UlipResultStatus::ApiDisabled)
        ->and($result->wasDispatched)->toBeFalse();
});

test('udyam01 denies a customer and an internal user without manage permission', function () {
    $customer = User::factory()->customer()->create();
    $internal = User::factory()->internal()->create();

    $customerResult = app(UlipService::class)->udyam01(
        udyamExecutionContext($customer),
        'UDYAM-AP-01-0019566',
    );
    $internalResult = app(UlipService::class)->udyam01(
        udyamExecutionContext($internal),
        'UDYAM-AP-01-0019566',
    );

    expect($customerResult->status)->toBe(UlipResultStatus::AccessDenied)
        ->and($customerResult->wasDispatched)->toBeFalse()
        ->and($internalResult->status)->toBe(UlipResultStatus::AccessDenied)
        ->and($internalResult->wasDispatched)->toBeFalse();
});

test('mca03 gst01 and ewaybill01 still succeed after udyam01 is implemented', function () {
    $mca = app(UlipService::class)->mca03(udyamExecutionContext(), 'U01100AP2018PTC107442');
    $gst = app(UlipService::class)->gst01(udyamExecutionContext(), '06AAXCS8821M1ZF');
    $ewaybill = app(UlipService::class)->ewaybill01(udyamExecutionContext(), '101000609218');

    expect($mca->status)->toBe(UlipResultStatus::Success)
        ->and($gst->status)->toBe(UlipResultStatus::Success)
        ->and($ewaybill->status)->toBe(UlipResultStatus::Success);
});

test('reseeding the catalogue does not reset an operator disablement of udyam01', function () {
    UlipApi::query()->where('code', 'UDYAM_01')->update(['is_enabled' => false]);

    (new UlipApiCatalogueSeeder)->run();

    expect(UlipApi::query()->where('code', 'UDYAM_01')->value('is_enabled'))->toBeFalse();
});
