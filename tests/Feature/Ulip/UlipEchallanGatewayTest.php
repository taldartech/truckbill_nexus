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

function echallanExecutionContext(): UlipExecutionContext
{
    return new UlipExecutionContext(
        user: User::factory()->superAdmin()->create(),
        consumerType: UlipConsumerType::InternalAdmin,
        purpose: 'internal_staging_test',
        correlationId: 'echallan:'.uniqid('', true),
    );
}

test('echallan01 rejects an invalid vehicle number before a payload is built', function () {
    $result = app(UlipService::class)->echallan01(echallanExecutionContext(), '  KL-150000  ');

    expect($result->status)->toBe(UlipResultStatus::ValidationRejected)
        ->and($result->wasDispatched)->toBeFalse()
        ->and(UlipApiRequest::query()->where('api_code', 'ECHALLAN_01')->where('was_dispatched', true)->count())->toBe(0);
});

test('echallan01 accepts the official sample vehicle number and maps documented fields', function () {
    $result = app(UlipService::class)->echallan01(echallanExecutionContext(), ' kl150000 ');

    $pending = $result->data['pending'][0] ?? [];
    $disposed = $result->data['disposed'][0] ?? [];
    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data['vehicle_number'] ?? null)->toBe('KL150000')
        ->and($result->data['pending_count'] ?? null)->toBe(1)
        ->and($result->data['disposed_count'] ?? null)->toBe(1)
        ->and($pending['challan_no'] ?? null)->toBe('KL548476230713105383')
        ->and($pending['fine_imposed'] ?? null)->toBe('7750')
        ->and($pending['name_of_violator'] ?? null)->toBe('T**T P*T L*D')
        ->and($pending['dl_no'] ?? null)->toBe('KL0120230001234')
        ->and($pending['court_address'] ?? null)->toBe('Secret Court Road')
        ->and($pending['rto_distric_name'] ?? null)->toBe('Thiruvananthapuram')
        ->and($pending['offence_details'][0]['act'] ?? null)->toBe('S130(4)')
        ->and($disposed['remark'] ?? null)->toBe('NA')
        ->and($disposed['court_address'] ?? null)->toBe('Secret Court Road');

    Http::assertSent(function (Request $request): bool {
        if (! str_contains(strtolower($request->url()), '/echallan/01')) {
            return true;
        }

        return ($request->data()['vehicleNumber'] ?? null) === 'KL150000';
    });

    $logged = UlipApiRequest::query()->where('api_code', 'ECHALLAN_01')->where('was_dispatched', true)->first();
    expect($logged)->not->toBeNull()
        ->and((string) $logged?->request_identifier_masked)->not->toBe('KL150000')
        ->and((string) ($logged?->sanitized_message ?? ''))->not->toContain('Bearer');
});

test('echallan01 classifies official code 305 as no data', function () {
    $result = app(UlipService::class)->echallan01(echallanExecutionContext(), 'KL07CD9999');

    expect($result->status)->toBe(UlipResultStatus::NoData)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data)->toBeNull();
});

test('echallan01 preserves the official invalid-format provider message', function () {
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/ulip/v1.0.0/user/login' => Http::response(['token' => 'ulip-test-token'], 200),
        $host.'/ulip/v1.0.0/ECHALLAN/01' => Http::response(ulipFakeEchallanInvalidFormat(), 200),
    ]);

    $result = app(UlipService::class)->echallan01(echallanExecutionContext(), 'KL150000');

    expect($result->status)->toBe(UlipResultStatus::ProviderFailed)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->message)->toContain('Data format failed')
        ->and($result->data)->toBeNull();
});

test('echallan01 rejects a disabled API without dispatch', function () {
    UlipApi::query()->where('code', 'ECHALLAN_01')->update(['is_enabled' => false]);

    $result = app(UlipService::class)->echallan01(echallanExecutionContext(), 'KL150000');

    expect($result->status)->toBe(UlipResultStatus::ApiDisabled)
        ->and($result->wasDispatched)->toBeFalse();
});

test('echallan01 classifies an inner provider timeout as provider failed', function () {
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/ulip/v1.0.0/user/login' => Http::response(['token' => 'ulip-test-token'], 200),
        $host.'/ulip/v1.0.0/ECHALLAN/01' => Http::response([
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

    $result = app(UlipService::class)->echallan01(echallanExecutionContext(), 'KL150000');

    expect($result->status)->toBe(UlipResultStatus::ProviderFailed)
        ->and($result->wasDispatched)->toBeTrue();
});

test('provider 401 refreshes the token and retries echallan once', function () {
    $echallanCalls = 0;
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);

    replaceUlipHttpFake([
        $host.'/*' => function (Request $request) use (&$echallanCalls) {
            $path = strtolower((string) parse_url($request->url(), PHP_URL_PATH));
            if (str_contains($path, 'login')) {
                return Http::response(['token' => 'refreshed-token'], 200);
            }

            $echallanCalls++;
            if ($echallanCalls === 1) {
                return Http::response(['message' => 'Unauthorized'], 401);
            }

            return Http::response(ulipFakeEchallan01($request->data()), 200);
        },
    ]);

    $result = app(UlipService::class)->echallan01(echallanExecutionContext(), 'KL150000');

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($echallanCalls)->toBe(2);
});

test('provider 403 refreshes the token and retries echallan once', function () {
    $echallanCalls = 0;
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);

    replaceUlipHttpFake([
        $host.'/*' => function (Request $request) use (&$echallanCalls) {
            $path = strtolower((string) parse_url($request->url(), PHP_URL_PATH));
            if (str_contains($path, 'login')) {
                return Http::response(['token' => 'refreshed-token'], 200);
            }

            $echallanCalls++;
            if ($echallanCalls === 1) {
                return Http::response(['message' => 'Forbidden'], 403);
            }

            return Http::response(ulipFakeEchallan01($request->data()), 200);
        },
    ]);

    $result = app(UlipService::class)->echallan01(echallanExecutionContext(), 'KL150000');

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($echallanCalls)->toBe(2);
});

test('a workspace customer without create or edit permission cannot look up e-challan', function () {
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Echallan Co');
    $viewer = User::factory()->customer()->create();

    $result = app(UlipService::class)->echallan01(
        new UlipExecutionContext(
            user: $viewer,
            consumerType: UlipConsumerType::Workspace,
            purpose: 'business_echallan_lookup',
            correlationId: 'echallan-denied',
            companyId: $company->id,
            branchId: $company->branches()->firstOrFail()->id,
        ),
        'KL150000',
    );

    expect($result->status)->toBe(UlipResultStatus::AccessDenied)
        ->and($result->wasDispatched)->toBeFalse();
});

test('customer e-challan lookup stays blocked in production until authorized', function () {
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Echallan Prod Co');

    config([
        'app.env' => 'production',
        'ulip.production_enabled' => true,
        'ulip.echallan_lookup_purpose_enabled' => false,
        'ulip.username' => 'staging-probe-user',
        'ulip.password' => 'staging-probe-password',
        'ulip.base_url' => 'https://www.ulipstaging.dpiit.gov.in',
    ]);

    $result = app(UlipService::class)->echallan01(
        new UlipExecutionContext(
            user: $owner,
            consumerType: UlipConsumerType::Workspace,
            purpose: 'business_echallan_lookup',
            correlationId: 'echallan-prod',
            companyId: $company->id,
            branchId: $company->branches()->firstOrFail()->id,
        ),
        'KL150000',
    );

    expect($result->status)->toBe(UlipResultStatus::PurposeRejected)
        ->and($result->wasDispatched)->toBeFalse();
});
