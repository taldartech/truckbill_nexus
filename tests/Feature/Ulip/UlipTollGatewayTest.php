<?php

declare(strict_types=1);

use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\TollCategory;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\UlipService;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Database\Seeders\UlipApiCatalogueSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Cache::flush();
    config(['ulip.enabled' => true]);
    ulipFakeTollPlazas(null, true);
    fakeUlipHttp();
    (new RbacSeeder)->run();
    (new UlipApiCatalogueSeeder)->run();
});

function tollExecutionContext(): UlipExecutionContext
{
    return new UlipExecutionContext(
        user: User::factory()->superAdmin()->create(),
        consumerType: UlipConsumerType::InternalAdmin,
        purpose: 'internal_staging_test',
        correlationId: 'toll:'.uniqid('', true),
    );
}

test('toll01 requires exactly one valid search parameter', function (string $code, string $name, string $state) {
    $result = app(UlipService::class)->toll01(tollExecutionContext(), $code, $name, $state);

    expect($result->status)->toBe(UlipResultStatus::ValidationRejected)
        ->and($result->wasDispatched)->toBeFalse();
})->with([
    'none' => ['', '', ''],
    'two' => ['180001', 'Tundla', ''],
    'bad code' => ['ABC', '', ''],
    'bad name' => ['', 'Tundla/Agra', ''],
]);

test('toll01 maps every documented tariff category', function () {
    $result = app(UlipService::class)->toll01(tollExecutionContext(), '180001');
    $plaza = $result->data['plazas'][0];

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($plaza)->toMatchArray([
            'toll_code' => '180001',
            'toll_name' => 'Tundla',
            'state_name' => 'UTTAR PRADESH',
            'latitude' => 27.218247,
            'longitude' => 78.272821,
            'effective_from' => '2025-10-01',
            'revision_on' => '2026-03-31',
        ])
        ->and($plaza['rates']['bus_truck'])->toBe([
            'single' => '365.00',
            'return' => '550.00',
            'monthly' => '12170.00',
            'commercial_registration' => '185.00',
        ])
        ->and($plaza['rates']['multi_axle']['single'])->toBe('400.00')
        ->and($plaza['rates']['four_to_six_axle']['return'])->toBe('860.00')
        ->and($plaza['rates']['seven_or_more_axle']['monthly'])->toBe('23235.00')
        ->and($plaza['rates']['heavy_construction']['commercial_registration'])->toBe('285.00');

    foreach (TollCategory::cases() as $category) {
        expect($plaza['rates'][$category->value])->not->toContain(null);
    }

    Http::assertSent(fn (Request $request): bool => ! str_contains($request->url(), '/TOLL/01')
        || $request->data() === ['tollCode' => '180001', 'tollName' => '', 'stateName' => '']);
});

test('toll01 searches by name and state and reports no data', function () {
    $service = app(UlipService::class);

    expect($service->toll01(tollExecutionContext(), tollName: 'Chillakallu')->data['plazas'][0]['toll_code'])->toBe('15003')
        ->and($service->toll01(tollExecutionContext(), stateName: 'UTTAR PRADESH')->data['plazas'])->toHaveCount(1)
        ->and($service->toll01(tollExecutionContext(), tollName: 'Nowhere')->status)->toBe(UlipResultStatus::NoData);
});

test('toll01 rejects a nested gateway error', function () {
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/ulip/v1.0.0/user/login' => Http::response(['token' => 'ulip-test-token'], 200),
        $host.'/ulip/v1.0.0/TOLL/01' => Http::response(ulipFakeEnvelope('Input variable cannot be more than one', 'ERROR'), 200),
    ]);

    expect(app(UlipService::class)->toll01(tollExecutionContext(), '180001')->status)->toBe(UlipResultStatus::ProviderFailed);
});
