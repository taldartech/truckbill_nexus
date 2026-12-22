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

function vahanExecutionContext(): UlipExecutionContext
{
    return new UlipExecutionContext(
        user: User::factory()->superAdmin()->create(),
        consumerType: UlipConsumerType::InternalAdmin,
        purpose: 'internal_staging_test',
        correlationId: 'vahan:'.uniqid('', true),
    );
}

test('vahan04 rejects an invalid vehicle number before a payload is built', function () {
    $result = app(UlipService::class)->vahan04(vahanExecutionContext(), 'TN-28');

    expect($result->status)->toBe(UlipResultStatus::ValidationRejected)
        ->and($result->wasDispatched)->toBeFalse()
        ->and(UlipApiRequest::query()->where('api_code', 'VAHAN_04')->where('was_dispatched', true)->count())->toBe(0);
});

test('vahan04 accepts the official sample vehicle number and maps documented fields', function () {
    $result = app(UlipService::class)->vahan04(vahanExecutionContext(), ' tn28aq3165 ');

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data['rcRegnNo'] ?? null)->toBe('TN28AQ3165')
        ->and($result->data['rcMakerDesc'] ?? null)->toBe('ASHOK LEYLAND LTD')
        ->and($result->data['rcMakerModel'] ?? null)->toBe('AL 3118 IL')
        ->and($result->data['rcRegnDt'] ?? null)->toBe('28-May-2013')
        ->and($result->data['rcInsurancePolicyNo'] ?? null)->toBe('N7222771');

    Http::assertSent(function (Request $request): bool {
        if (! str_contains(strtolower($request->url()), '/vahan/04')) {
            return true;
        }

        return ($request->data()['vehiclenumber'] ?? null) === 'TN28AQ3165';
    });

    $logged = UlipApiRequest::query()->where('api_code', 'VAHAN_04')->where('was_dispatched', true)->first();
    expect($logged)->not->toBeNull()
        ->and((string) $logged?->request_identifier_masked)->not->toBe('TN28AQ3165')
        ->and((string) ($logged?->sanitized_message ?? ''))->not->toContain('Bearer');
});

test('vahan04 classifies official no-data as no data', function () {
    $result = app(UlipService::class)->vahan04(vahanExecutionContext(), 'TN28AQ0000');

    expect($result->status)->toBe(UlipResultStatus::NoData)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data)->toBeNull();
});

test('vahan04 classifies the live staging statusMessage not-found envelope as no data', function () {
    $result = app(UlipService::class)->vahan04(vahanExecutionContext(), 'RJ09AU9864');

    expect($result->status)->toBe(UlipResultStatus::NoData)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->message)->toBe('No VAHAN vehicle details were found for this vehicle number.')
        ->and($result->data)->toBeNull();
});

test('vahan04 maps a telangana xml payload onto documented rc fields', function () {
    $result = app(UlipService::class)->vahan04(vahanExecutionContext(), 'TG08T1024');

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->data['rcRegnNo'] ?? null)->toBe('TG08T1024')
        ->and($result->data['rcMakerDesc'] ?? null)->toBe('ASHOK LEYLAND LTD')
        ->and($result->data['rcMakerModel'] ?? null)->toBe('EA 1920/66 H CO FES BSVI-PH2')
        ->and($result->data['rcRegnDt'] ?? null)->toBe('2024-04-23');
});

test('vahan04 preserves the official invalid-format provider message', function () {
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/ulip/v1.0.0/user/login' => Http::response(['token' => 'ulip-test-token'], 200),
        $host.'/ulip/v1.0.0/VAHAN/04' => Http::response(ulipFakeVahanInvalidFormat(), 200),
    ]);

    $result = app(UlipService::class)->vahan04(vahanExecutionContext(), 'TN28AQ3165');

    expect($result->status)->toBe(UlipResultStatus::ProviderFailed)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->message)->toContain('Data format failed')
        ->and($result->data)->toBeNull();
});

test('vahan04 rejects a disabled API without dispatch', function () {
    UlipApi::query()->where('code', 'VAHAN_04')->update(['is_enabled' => false]);

    $result = app(UlipService::class)->vahan04(vahanExecutionContext(), 'TN28AQ3165');

    expect($result->status)->toBe(UlipResultStatus::ApiDisabled)
        ->and($result->wasDispatched)->toBeFalse();
});

test('vahan05 rejects an invalid chassis number before a payload is built', function () {
    $result = app(UlipService::class)->vahan05(vahanExecutionContext(), 'AB', '62242');

    expect($result->status)->toBe(UlipResultStatus::ValidationRejected)
        ->and($result->wasDispatched)->toBeFalse()
        ->and(UlipApiRequest::query()->where('api_code', 'VAHAN_05')->where('was_dispatched', true)->count())->toBe(0);
});

test('vahan05 accepts the official sample chassis and engine and maps documented fields', function () {
    $result = app(UlipService::class)->vahan05(
        vahanExecutionContext(),
        'MBJTYKL1SPK188136',
        '62242',
    );

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data['rcRegnNo'] ?? null)->toBe('UP32NY5563')
        ->and($result->data['rcMakerDesc'] ?? null)->toBe('MARUTI SUZUKI INDIA LTD')
        ->and($result->data['rcMakerModel'] ?? null)->toBe('G VITARA SMART HYBRID SIGMA')
        ->and($result->data['rcRegnDt'] ?? null)->toBe('06-Nov-2023')
        ->and($result->data['rcInsurancePolicyNo'] ?? null)->toBe('177974/N0003107554');

    Http::assertSent(function (Request $request): bool {
        if (! str_contains(strtolower($request->url()), '/vahan/05')) {
            return true;
        }

        return ($request->data()['chasisnumber'] ?? null) === 'MBJTYKL1SPK188136'
            && ($request->data()['enginenumber'] ?? null) === '62242';
    });

    $logged = UlipApiRequest::query()->where('api_code', 'VAHAN_05')->where('was_dispatched', true)->first();
    expect($logged)->not->toBeNull()
        ->and((string) $logged?->request_identifier_masked)->not->toBe('MBJTYKL1SPK188136')
        ->and((string) ($logged?->sanitized_message ?? ''))->not->toContain('Bearer');
});

test('vahan05 classifies official no-data as no data', function () {
    $result = app(UlipService::class)->vahan05(vahanExecutionContext(), 'MBJTYKL1SPK188136', '00000');

    expect($result->status)->toBe(UlipResultStatus::NoData)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data)->toBeNull();
});

test('vahan05 preserves the official invalid-format provider message', function () {
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/ulip/v1.0.0/user/login' => Http::response(['token' => 'ulip-test-token'], 200),
        $host.'/ulip/v1.0.0/VAHAN/05' => Http::response(ulipFakeVahan05InvalidFormat(), 200),
    ]);

    $result = app(UlipService::class)->vahan05(
        vahanExecutionContext(),
        'MBJTYKL1SPK188136',
        '62242',
    );

    expect($result->status)->toBe(UlipResultStatus::ProviderFailed)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->message)->toContain('Data format failed')
        ->and($result->data)->toBeNull();
});

test('vahan05 rejects a disabled API without dispatch', function () {
    UlipApi::query()->where('code', 'VAHAN_05')->update(['is_enabled' => false]);

    $result = app(UlipService::class)->vahan05(
        vahanExecutionContext(),
        'MBJTYKL1SPK188136',
        '62242',
    );

    expect($result->status)->toBe(UlipResultStatus::ApiDisabled)
        ->and($result->wasDispatched)->toBeFalse();
});

test('a workspace customer without create or edit permission cannot look up vahan', function () {
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Vahan Co');
    $viewer = User::factory()->customer()->create();

    $result = app(UlipService::class)->vahan04(
        new UlipExecutionContext(
            user: $viewer,
            consumerType: UlipConsumerType::Workspace,
            purpose: 'business_vahan_lookup',
            correlationId: 'vahan-denied',
            companyId: $company->id,
            branchId: $company->branches()->firstOrFail()->id,
        ),
        'TN28AQ3165',
    );

    expect($result->status)->toBe(UlipResultStatus::AccessDenied)
        ->and($result->wasDispatched)->toBeFalse();
});

test('customer vahan lookup stays blocked in production until authorized', function () {
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Vahan Prod Co');

    config([
        'app.env' => 'production',
        'ulip.production_enabled' => true,
        'ulip.vahan_lookup_purpose_enabled' => false,
        'ulip.username' => 'staging-probe-user',
        'ulip.password' => 'staging-probe-password',
        'ulip.base_url' => 'https://www.ulipstaging.dpiit.gov.in',
    ]);

    $result = app(UlipService::class)->vahan04(
        new UlipExecutionContext(
            user: $owner,
            consumerType: UlipConsumerType::Workspace,
            purpose: 'business_vahan_lookup',
            correlationId: 'vahan-prod',
            companyId: $company->id,
            branchId: $company->branches()->firstOrFail()->id,
        ),
        'TN28AQ3165',
    );

    expect($result->status)->toBe(UlipResultStatus::PurposeRejected)
        ->and($result->wasDispatched)->toBeFalse();
});

test('customer vahan chassis lookup stays blocked in production until authorized', function () {
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Vahan Chassis Prod Co');

    config([
        'app.env' => 'production',
        'ulip.production_enabled' => true,
        'ulip.vahan_lookup_purpose_enabled' => false,
        'ulip.username' => 'staging-probe-user',
        'ulip.password' => 'staging-probe-password',
        'ulip.base_url' => 'https://www.ulipstaging.dpiit.gov.in',
    ]);

    $result = app(UlipService::class)->vahan05(
        new UlipExecutionContext(
            user: $owner,
            consumerType: UlipConsumerType::Workspace,
            purpose: 'business_vahan_lookup',
            correlationId: 'vahan05-prod',
            companyId: $company->id,
            branchId: $company->branches()->firstOrFail()->id,
        ),
        'MBJTYKL1SPK188136',
        '62242',
    );

    expect($result->status)->toBe(UlipResultStatus::PurposeRejected)
        ->and($result->wasDispatched)->toBeFalse();
});
