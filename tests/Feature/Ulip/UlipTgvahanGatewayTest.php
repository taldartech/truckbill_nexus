<?php

declare(strict_types=1);

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipConsumerType;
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

function tgvahanExecutionContext(): UlipExecutionContext
{
    return new UlipExecutionContext(
        user: User::factory()->superAdmin()->create(),
        consumerType: UlipConsumerType::InternalAdmin,
        purpose: 'internal_staging_test',
        correlationId: 'tgvahan:'.uniqid('', true),
    );
}

test('tgvahan01 rejects a non-telangana vehicle number before a payload is built', function () {
    $result = app(UlipService::class)->tgvahan01(tgvahanExecutionContext(), 'TN28AQ3165');

    expect($result->status)->toBe(UlipResultStatus::ValidationRejected)
        ->and($result->wasDispatched)->toBeFalse()
        ->and(UlipApiRequest::query()->where('api_code', 'TGVAHAN_01')->where('was_dispatched', true)->count())->toBe(0);
});

test('tgvahan01 accepts the official sample vehicle number and maps documented fields', function () {
    $result = app(UlipService::class)->tgvahan01(tgvahanExecutionContext(), ' tg08t1024 ');

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data['Regn_No'] ?? null)->toBe('TG08T1024')
        ->and($result->data['Maker_Name'] ?? null)->toBe('ASHOK LEYLAND LTD')
        ->and($result->data['Model_Desc'] ?? null)->toBe('EA 1920/66 H CO FES BSVI-PH2')
        ->and($result->data['RegistrationDate'] ?? null)->toBe('Apr 23 2024 4:07PM')
        ->and($result->data['Insurance_No'] ?? null)->toBe('123')
        ->and($result->data['Chassis_No'] ?? null)->toBe('MB1A5CHD7RPNA1586')
        ->and($result->data['Engine_No'] ?? null)->toBe('RNPZ107043');

    Http::assertSent(function (Request $request): bool {
        if (! str_contains(strtolower($request->url()), '/tgvahan/01')) {
            return true;
        }

        return ($request->data()['vehiclenumber'] ?? null) === 'TG08T1024';
    });

    $logged = UlipApiRequest::query()->where('api_code', 'TGVAHAN_01')->where('was_dispatched', true)->first();
    expect($logged)->not->toBeNull()
        ->and((string) $logged?->request_identifier_masked)->not->toBe('TG08T1024')
        ->and((string) ($logged?->sanitized_message ?? ''))->not->toContain('Bearer');
});

test('tgvahan01 classifies official no-data as no data', function () {
    $result = app(UlipService::class)->tgvahan01(tgvahanExecutionContext(), 'TG08T0000');

    expect($result->status)->toBe(UlipResultStatus::NoData)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data)->toBeNull();
});

test('tgvahan01 preserves the official invalid-format provider message', function () {
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/ulip/v1.0.0/user/login' => Http::response(['token' => 'ulip-test-token'], 200),
        $host.'/ulip/v1.0.0/TGVAHAN/01' => Http::response(ulipFakeTgvahanInvalidFormat(), 200),
    ]);

    $result = app(UlipService::class)->tgvahan01(tgvahanExecutionContext(), 'TG08T1024');

    expect($result->status)->toBe(UlipResultStatus::ProviderFailed)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->message)->toContain('Data format failed')
        ->and($result->data)->toBeNull();
});

test('tgvahan01 maps official http 500 and 502 failures', function (int $status, string $message) {
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/ulip/v1.0.0/user/login' => Http::response(['token' => 'ulip-test-token'], 200),
        $host.'/ulip/v1.0.0/TGVAHAN/01' => Http::response(['message' => 'upstream'], $status),
    ]);

    $result = app(UlipService::class)->tgvahan01(tgvahanExecutionContext(), 'TG08T1024');

    expect($result->status)->toBe(UlipResultStatus::ProviderFailed)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->message)->toBe($message);
})->with([
    [500, 'Telangana VAHAN service encountered an internal server error.'],
    [502, 'Telangana VAHAN server is not responding.'],
]);

test('tgvahan01 rejects a disabled API without dispatch', function () {
    UlipApi::query()->where('code', 'TGVAHAN_01')->update(['is_enabled' => false]);

    $result = app(UlipService::class)->tgvahan01(tgvahanExecutionContext(), 'TG08T1024');

    expect($result->status)->toBe(UlipResultStatus::ApiDisabled)
        ->and($result->wasDispatched)->toBeFalse();
});

test('a workspace customer without create or edit permission cannot look up telangana vahan', function () {
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Tg Vahan Co');
    $viewer = User::factory()->customer()->create();

    $result = app(UlipService::class)->tgvahan01(
        new UlipExecutionContext(
            user: $viewer,
            consumerType: UlipConsumerType::Workspace,
            purpose: 'business_tgvahan_lookup',
            correlationId: 'tgvahan-denied',
            companyId: $company->id,
            branchId: $company->branches()->firstOrFail()->id,
        ),
        'TG08T1024',
    );

    expect($result->status)->toBe(UlipResultStatus::AccessDenied)
        ->and($result->wasDispatched)->toBeFalse();
});

test('customer telangana vahan lookup stays blocked in production until authorized', function () {
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Tg Vahan Prod Co');

    config([
        'app.env' => 'production',
        'ulip.production_enabled' => true,
        'ulip.tgvahan_lookup_purpose_enabled' => false,
        'ulip.username' => 'staging-probe-user',
        'ulip.password' => 'staging-probe-password',
        'ulip.base_url' => 'https://www.ulipstaging.dpiit.gov.in',
    ]);

    $result = app(UlipService::class)->tgvahan01(
        new UlipExecutionContext(
            user: $owner,
            consumerType: UlipConsumerType::Workspace,
            purpose: 'business_tgvahan_lookup',
            correlationId: 'tgvahan-prod',
            companyId: $company->id,
            branchId: $company->branches()->firstOrFail()->id,
        ),
        'TG08T1024',
    );

    expect($result->status)->toBe(UlipResultStatus::PurposeRejected)
        ->and($result->wasDispatched)->toBeFalse();
});
