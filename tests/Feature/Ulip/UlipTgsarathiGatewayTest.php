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

function tgsarathiExecutionContext(?User $user = null): UlipExecutionContext
{
    return new UlipExecutionContext(
        user: $user ?? User::factory()->superAdmin()->create(),
        consumerType: UlipConsumerType::InternalAdmin,
        purpose: 'internal_staging_test',
        correlationId: 'tgsarathi:'.uniqid('', true),
    );
}

test('tgsarathi01 is catalogued as implemented and remains toggleable', function () {
    $api = UlipApi::query()->where('code', 'TGSARATHI_01')->first();

    expect($api)->not->toBeNull()
        ->and($api?->implementation_status)->toBe(UlipImplementationStatus::Implemented)
        ->and($api?->adapter_key)->toBe('tgsarathi_01')
        ->and($api?->upstream_path)->toBe('/ulip/v1.0.0/TGSARATHI/01')
        ->and($api?->category)->toBe('TGSARATHI')
        ->and($api?->is_enabled)->toBeTrue();
});

test('tgsarathi01 rejects an invalid dl number before a payload is built', function (string $dlNumber) {
    $result = app(UlipService::class)->tgsarathi01(tgsarathiExecutionContext(), $dlNumber);

    expect($result->status)->toBe(UlipResultStatus::ValidationRejected)
        ->and($result->wasDispatched)->toBeFalse()
        ->and(UlipApiRequest::query()->where('api_code', 'TGSARATHI_01')->where('was_dispatched', true)->count())->toBe(0);
})->with(['  ', 'ABC', '12345678']);

test('tgsarathi01 sends a compact dlnumber and maps unmasked xml fields', function () {
    $result = app(UlipService::class)->tgsarathi01(
        tgsarathiExecutionContext(),
        ' AP01 120130018301 ',
    );

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data['dl_number'] ?? null)->toBe('AP01120130018301')
        ->and($result->data['holder_name'] ?? null)->toBeNull()
        ->and($result->data['dob'] ?? null)->toBeNull()
        ->and($result->data['mobile'] ?? null)->toBeNull()
        ->and($result->data['address'] ?? null)->toBe('29-4851/3 RAJAMPET COLONY,SECENDERABAD,502001')
        ->and($result->data['state_name'] ?? null)->toBe('TELANGANA')
        ->and($result->data['state_code'] ?? null)->toBe('TG')
        ->and($result->data['city_name'] ?? null)->toBe('HYDERABAD')
        ->and($result->data['status'] ?? null)->toBe('APPROVED')
        ->and($result->data['transport_valid_to'] ?? null)->toBe('25/09/2027')
        ->and($result->data['vehicle_classes'][0]['code'] ?? null)->toBe('MCWG')
        ->and($result->data['vehicle_classes'][1]['description'] ?? null)->toBe('LIGHTMOTORVEHICLE');

    Http::assertSent(function (Request $request): bool {
        if (! str_contains(strtolower($request->url()), '/tgsarathi/01')) {
            return true;
        }

        return ($request->data()['dlnumber'] ?? null) === 'AP01120130018301'
            && ! array_key_exists('dob', $request->data());
    });

    $logged = UlipApiRequest::query()->where('api_code', 'TGSARATHI_01')->where('was_dispatched', true)->first();
    expect($logged)->not->toBeNull()
        ->and((string) $logged?->request_identifier_masked)->not->toBe('AP01120130018301')
        ->and((string) ($logged?->sanitized_message ?? ''))->not->toContain('Bearer');
});

test('tgsarathi01 classifies the documented not-found xml as no data', function () {
    $result = app(UlipService::class)->tgsarathi01(tgsarathiExecutionContext(), 'MH1420990000001');

    expect($result->status)->toBe(UlipResultStatus::NoData)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data)->toBeNull();
});

test('tgsarathi01 fails when the returned licence number does not match the request', function () {
    $result = app(UlipService::class)->tgsarathi01(tgsarathiExecutionContext(), 'TG0120990000001');

    expect($result->status)->toBe(UlipResultStatus::ProviderFailed)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data)->toBeNull();
});

test('tgsarathi01 classifies documented provider http failures', function (int $status) {
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/ulip/v1.0.0/user/login' => Http::response(['token' => 'ulip-test-token'], 200),
        $host.'/ulip/v1.0.0/TGSARATHI/01' => Http::response([
            'response' => null,
            'error' => 'true',
            'code' => (string) $status,
            'message' => 'Data format failed OR wrong value entered at: dlnumber.',
        ], $status),
    ]);

    $result = app(UlipService::class)->tgsarathi01(tgsarathiExecutionContext(), 'AP01120130018301');

    expect($result->status)->toBe(UlipResultStatus::ProviderFailed)
        ->and($result->wasDispatched)->toBeTrue();
})->with([400, 500, 502]);

test('tgsarathi01 classifies a persistent provider 403 as authentication failure', function () {
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/ulip/v1.0.0/user/login' => Http::response(['token' => 'ulip-test-token'], 200),
        $host.'/ulip/v1.0.0/TGSARATHI/01' => Http::response([
            'response' => null,
            'error' => 'true',
            'code' => '403',
            'message' => 'Forbidden',
        ], 403),
    ]);

    $result = app(UlipService::class)->tgsarathi01(tgsarathiExecutionContext(), 'AP01120130018301');

    expect($result->status)->toBe(UlipResultStatus::AuthenticationFailed)
        ->and($result->wasDispatched)->toBeTrue();
});

test('tgsarathi01 rejects a disabled catalogue row without dispatch', function () {
    UlipApi::query()->where('code', 'TGSARATHI_01')->update(['is_enabled' => false]);

    $result = app(UlipService::class)->tgsarathi01(tgsarathiExecutionContext(), 'AP01120130018301');

    expect($result->status)->toBe(UlipResultStatus::ApiDisabled)
        ->and($result->wasDispatched)->toBeFalse();
});

test('tgsarathi01 denies a customer and an internal user without manage permission', function () {
    $customer = User::factory()->customer()->create();
    $internal = User::factory()->internal()->create();

    $customerResult = app(UlipService::class)->tgsarathi01(
        tgsarathiExecutionContext($customer),
        'AP01120130018301',
    );
    $internalResult = app(UlipService::class)->tgsarathi01(
        tgsarathiExecutionContext($internal),
        'AP01120130018301',
    );

    expect($customerResult->status)->toBe(UlipResultStatus::AccessDenied)
        ->and($customerResult->wasDispatched)->toBeFalse()
        ->and($internalResult->status)->toBe(UlipResultStatus::AccessDenied)
        ->and($internalResult->wasDispatched)->toBeFalse();
});

test('sarathi02 still succeeds after tgsarathi is implemented', function () {
    $result = app(UlipService::class)->sarathi02(tgsarathiExecutionContext(), 'UP9620110001440');

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->data['holder_name'] ?? null)->toBe('RAMSANEHI');
});

test('reseeding the catalogue does not reset an operator disablement of tgsarathi01', function () {
    UlipApi::query()->where('code', 'TGSARATHI_01')->update(['is_enabled' => false]);

    (new UlipApiCatalogueSeeder)->run();

    expect(UlipApi::query()->where('code', 'TGSARATHI_01')->value('is_enabled'))->toBeFalse();
});
