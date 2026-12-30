<?php

declare(strict_types=1);

use App\Domains\Company\CompanyWorkspaceService;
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
    ulipFakeFastagTransactions(null, true);
    fakeUlipHttp();
    (new RbacSeeder)->run();
    (new UlipApiCatalogueSeeder)->run();
});

function fastagExecutionContext(): UlipExecutionContext
{
    return new UlipExecutionContext(
        user: User::factory()->superAdmin()->create(),
        consumerType: UlipConsumerType::InternalAdmin,
        purpose: 'internal_staging_test',
        correlationId: 'fastag:'.uniqid('', true),
    );
}

/**
 * @param  array<string, mixed>  $body
 */
function fastagRespondWith(string $path, array $body): void
{
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/ulip/v1.0.0/user/login' => Http::response(['token' => 'ulip-test-token'], 200),
        $host.'/ulip/v1.0.0/'.$path => Http::response($body, 200),
    ]);
}

test('fastag01 validates the vehicle number before dispatch', function () {
    $result = app(UlipService::class)->fastag01(fastagExecutionContext(), 'MH1');

    expect($result->status)->toBe(UlipResultStatus::ValidationRejected)
        ->and($result->wasDispatched)->toBeFalse();
});

test('fastag01 maps toll crossings and reads naive reader times as IST', function () {
    $result = app(UlipService::class)->fastag01(fastagExecutionContext(), 'mh12-ab 1234');

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->data['vehicle_number'])->toBe('MH12AB1234')
        ->and($result->data['is_complete'])->toBeTrue()
        ->and($result->data['transactions'])->toHaveCount(2)
        ->and($result->data['transactions'][0])->toMatchArray([
            'seq_no' => 'seq-1',
            'crossed_at' => '2021-10-30T06:56:09+00:00',
            'lane_direction' => 'N',
            'toll_plaza_geocode' => '27.2183,78.2729',
            'latitude' => 27.2183,
            'longitude' => 78.2729,
            'toll_plaza_name' => 'Tundla Toll Plaza',
            'vehicle_type' => 'VC11',
            'vehicle_reg_no' => 'MH12AB1234',
        ]);

    Http::assertSent(fn (Request $request): bool => ! str_contains($request->url(), '/FASTAG/01')
        || $request->data() === ['vehiclenumber' => 'MH12AB1234']);

    $logged = UlipApiRequest::query()->where('api_code', 'FASTAG_01')->where('was_dispatched', true)->first();
    expect($logged)->not->toBeNull()
        ->and((string) $logged?->request_identifier_masked)->not->toBe('MH12AB1234');
});

test('fastag01 honours an explicit timestamp offset', function () {
    ulipFakeFastagTransactions([ulipFakeFastagTransaction('seq-z', '2021-10-30T06:56:09Z', 'MH12AB1234')], true);

    $result = app(UlipService::class)->fastag01(fastagExecutionContext(), 'MH12AB1234');

    expect($result->data['transactions'][0]['crossed_at'])->toBe('2021-10-30T06:56:09+00:00');
});

test('fastag01 flags incomplete transaction messages', function () {
    fastagRespondWith('FASTAG/01', ulipFakeFastag01Success(
        [ulipFakeFastagTransaction('seq-1', '2021-10-30 12:26:09.0', 'MH12AB1234')],
        ['totalMsg' => '2', 'totalTagsInresponse' => '5'],
    ));

    $result = app(UlipService::class)->fastag01(fastagExecutionContext(), 'MH12AB1234');

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->data['is_complete'])->toBeFalse();
});

test('fastag01 classifies nested failures behind HTTP 200', function (array $body, UlipResultStatus $expected) {
    fastagRespondWith('FASTAG/01', $body);

    $result = app(UlipService::class)->fastag01(fastagExecutionContext(), 'MH12AB1234');

    expect($result->status)->toBe($expected)
        ->and($result->data)->toBeNull();
})->with([
    'not found' => [fn () => ulipFakeFastag01(['vehiclenumber' => 'XX00NONE00']), UlipResultStatus::NoData],
    'other provider error' => [fn () => ulipFakeEnvelope(['result' => 'FAILURE', 'respCode' => '999', 'vehicle' => ['errCode' => '999']]), UlipResultStatus::ProviderFailed],
    'gateway error' => [fn () => ulipFakeEnvelope('upstream failure', 'ERROR'), UlipResultStatus::ProviderFailed],
    'invalid format' => [['response' => null, 'error' => 'true', 'code' => '400', 'message' => 'Data format failed'], UlipResultStatus::ProviderFailed],
    'missing list' => [fn () => ulipFakeEnvelope(['result' => 'SUCCESS', 'respCode' => '000', 'vehicle' => ['errCode' => '000']]), UlipResultStatus::ProviderFailed],
]);

test('fastag02 requires exactly one lookup parameter', function (string $vehicle, string $tag) {
    $result = app(UlipService::class)->fastag02(fastagExecutionContext(), $vehicle, $tag);

    expect($result->status)->toBe(UlipResultStatus::ValidationRejected)
        ->and($result->wasDispatched)->toBeFalse();
})->with([
    'neither' => ['', ''],
    'both' => ['MP09HF4987', '34161FA8203286140F4064E0'],
    'invalid tag' => ['', 'TAG#1'],
]);

test('fastag02 parses multiple tags for a vehicle', function () {
    $result = app(UlipService::class)->fastag02(fastagExecutionContext(), 'MP09HF4987');

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->data['tags'])->toHaveCount(2)
        ->and($result->data['tags'][1])->toBe([
            'tag_id' => '34161FA82033E764D9F45341',
            'registration_number' => 'MP09HF4987',
            'vehicle_class' => 'VC11',
            'tag_status' => 'A',
            'exception_code' => '00',
            'bank_id' => '652210',
            'issued_on' => '2019-10-11',
            'is_commercial' => true,
        ]);

    Http::assertSent(fn (Request $request): bool => ! str_contains($request->url(), '/FASTAG/02')
        || $request->data() === ['vehiclenumber' => 'MP09HF4987', 'tagid' => '']);
});

test('fastag02 looks up by FASTag ID and reports missing tags', function () {
    $found = app(UlipService::class)->fastag02(fastagExecutionContext(), '', '34161fa8203286140f4064e0');
    $missing = app(UlipService::class)->fastag02(fastagExecutionContext(), 'XX00NONE00');

    expect($found->status)->toBe(UlipResultStatus::Success)
        ->and($found->data['tags'][0]['tag_id'])->toBe('34161FA8203286140F4064E0')
        ->and($missing->status)->toBe(UlipResultStatus::NoData);

    $logged = UlipApiRequest::query()->where('api_code', 'FASTAG_02')->where('was_dispatched', true)->first();
    expect((string) $logged?->request_identifier_masked)->not->toBe('34161FA8203286140F4064E0');
});

test('fastag02 rejects a nested gateway error', function () {
    fastagRespondWith('FASTAG/02', ulipFakeEnvelope('vehiclenumber or tagid :must not be Empty or null', 'ERROR'));

    $result = app(UlipService::class)->fastag02(fastagExecutionContext(), 'MP09HF4987');

    expect($result->status)->toBe(UlipResultStatus::ProviderFailed);
});

test('catalogue reseeding promotes pending FASTag rows and preserves later configuration', function () {
    UlipApi::query()->where('code', 'FASTAG_01')->update([
        'implementation_status' => UlipImplementationStatus::PendingImplementation->value,
        'is_enabled' => false,
    ]);
    (new UlipApiCatalogueSeeder)->run();

    $api = UlipApi::query()->where('code', 'FASTAG_01')->firstOrFail();
    expect($api->implementation_status)->toBe(UlipImplementationStatus::Implemented)
        ->and($api->approved_purposes)->toContain('business_fastag_crossings')
        ->and($api->production_authorization_status)->toBe('not_authorized');

    $api->forceFill(['is_enabled' => false, 'approved_purposes' => ['internal_staging_test']])->save();
    (new UlipApiCatalogueSeeder)->run();

    $api->refresh();
    expect($api->is_enabled)->toBeFalse()
        ->and($api->approved_purposes)->toBe(['internal_staging_test']);
});

test('catalogue reseeding keeps existing MCA and toll configuration', function (string $code) {
    $api = UlipApi::query()->where('code', $code)->firstOrFail();
    $api->forceFill([
        'is_enabled' => false,
        'production_authorization_status' => 'authorized',
        'approved_purposes' => ['internal_staging_test'],
    ])->save();

    (new UlipApiCatalogueSeeder)->run();

    $api->refresh();
    expect($api->is_enabled)->toBeFalse()
        ->and($api->production_authorization_status)->toBe('authorized')
        ->and($api->approved_purposes)->toBe(['internal_staging_test']);
})->with(['MCA_03', 'TOLL_01']);

test('FASTag APIs stay blocked in production until authorized', function () {
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'FASTag Prod Co');
    config(['app.env' => 'production', 'ulip.production_enabled' => true]);

    $result = app(UlipService::class)->fastag02(new UlipExecutionContext(
        user: $owner,
        consumerType: UlipConsumerType::Workspace,
        purpose: 'business_fastag_details',
        correlationId: 'fastag-prod',
        companyId: $company->id,
        branchId: $company->branches()->firstOrFail()->id,
    ), 'MP09HF4987');

    expect($result->status)->toBe(UlipResultStatus::PurposeRejected)
        ->and($result->wasDispatched)->toBeFalse();
});
