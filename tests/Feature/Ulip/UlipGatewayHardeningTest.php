<?php

declare(strict_types=1);

use App\Domains\Ulip\Client\UlipTransportException;
use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipDispatchState;
use App\Domains\Ulip\Enums\UlipEnvironment;
use App\Domains\Ulip\Enums\UlipImplementationStatus;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\UlipService;
use App\Models\Ulip\UlipApi;
use App\Models\Ulip\UlipApiRequest;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Database\Seeders\UlipApiCatalogueSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Cache::flush();
    config([
        'ulip.enabled' => true,
        'ulip.mca_crm_purpose_enabled' => false,
        'ulip.production_enabled' => false,
    ]);
    fakeUlipHttp();

    (new RbacSeeder)->run();
    (new UlipApiCatalogueSeeder)->run();
});

function hardeningContext(?User $user = null, string $purpose = 'internal_staging_test'): UlipExecutionContext
{
    return new UlipExecutionContext(
        user: $user ?? User::factory()->superAdmin()->create(),
        consumerType: UlipConsumerType::InternalAdmin,
        purpose: $purpose,
        correlationId: 'test:'.uniqid('', true),
    );
}

test('timeout after dispatch initiation records uncertain and was_dispatched', function () {
    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/ulip/v1.0.0/user/login' => Http::response(['token' => 'test-token'], 200),
        $host.'/ulip/v1.0.0/MCA/03' => Http::failedConnection('cURL error 28: Operation timed out after 30000 milliseconds'),
    ]);

    $result = app(UlipService::class)->mca03(hardeningContext(), 'U01100AP2018PTC107442');

    expect($result->status)->toBe(UlipResultStatus::Uncertain)
        ->and($result->wasDispatched)->toBeTrue();

    $attempt = UlipApiRequest::query()->where('attempt_id', $result->attemptId)->first();
    expect($attempt)->not->toBeNull()
        ->and($attempt?->dispatch_state)->toBe(UlipDispatchState::DispatchUncertain->value)
        ->and($attempt?->was_dispatched)->toBeTrue()
        ->and($attempt?->error_classification)->toBe('timeout')
        ->and($attempt?->dispatch_initiated_at)->not->toBeNull();
});

test('empty approved purposes deny execution', function () {
    UlipApi::query()->where('code', 'MCA_03')->update(['approved_purposes' => []]);

    $result = app(UlipService::class)->mca03(hardeningContext(), 'U01100AP2018PTC107442');

    expect($result->status)->toBe(UlipResultStatus::PurposeRejected)
        ->and($result->wasDispatched)->toBeFalse();
});

test('unknown purpose denies execution', function () {
    $result = app(UlipService::class)->mca03(hardeningContext(purpose: 'not_a_real_purpose'), 'U01100AP2018PTC107442');

    expect($result->status)->toBe(UlipResultStatus::PurposeRejected);
});

test('staging purpose cannot authorize production MCA CRM', function () {
    config([
        'app.env' => 'production',
        'ulip.production_enabled' => true,
        'ulip.mca_crm_purpose_enabled' => true,
        'ulip.username' => 'staging-probe-user',
        'ulip.password' => 'staging-probe-password',
        'ulip.base_url' => 'https://www.ulipstaging.dpiit.gov.in',
    ]);

    $result = app(UlipService::class)->mca03(
        hardeningContext(purpose: 'internal_staging_test'),
        'U01100AP2018PTC107442',
    );

    expect($result->status)->toBe(UlipResultStatus::PurposeRejected);
});

test('missing credentials reject outside testing mock environment', function () {
    config([
        'app.env' => 'staging',
        'ulip.username' => null,
        'ulip.password' => null,
    ]);

    $result = app(UlipService::class)->mca03(hardeningContext(), 'U01100AP2018PTC107442');

    expect($result->status)->toBe(UlipResultStatus::AuthenticationFailed)
        ->and($result->wasDispatched)->toBeFalse();
});

test('audit retention command never archives rows inside one year window', function () {
    $user = User::factory()->superAdmin()->create();
    UlipApiRequest::query()->create([
        'execution_id' => (string) Str::uuid(),
        'attempt_id' => (string) Str::uuid(),
        'api_code' => 'MCA_03',
        'environment' => 'mock',
        'consumer_type' => 'internal_admin',
        'user_id' => $user->id,
        'purpose' => 'internal_staging_test',
        'correlation_id' => 'retention-young',
        'requested_at' => now()->subDays(30),
        'completed_at' => now()->subDays(30),
        'was_dispatched' => true,
        'dispatch_state' => UlipDispatchState::Completed->value,
        'result_status' => UlipResultStatus::Success->value,
    ]);

    $old = UlipApiRequest::query()->create([
        'execution_id' => (string) Str::uuid(),
        'attempt_id' => (string) Str::uuid(),
        'api_code' => 'MCA_03',
        'environment' => 'mock',
        'consumer_type' => 'internal_admin',
        'user_id' => $user->id,
        'purpose' => 'internal_staging_test',
        'correlation_id' => 'retention-old',
        'requested_at' => now()->subDays(400),
        'completed_at' => now()->subDays(400),
        'was_dispatched' => true,
        'dispatch_state' => UlipDispatchState::Completed->value,
        'result_status' => UlipResultStatus::Success->value,
    ]);

    $this->artisan('ulip:archive-audit-logs')->assertSuccessful();

    expect(UlipApiRequest::query()->where('correlation_id', 'retention-young')->value('archived_at'))->toBeNull()
        ->and(UlipApiRequest::query()->whereKey($old->id)->value('archived_at'))->not->toBeNull();
});

test('catalogue-only APIs stay non-executable even when marked implemented', function () {
    UlipApi::query()->updateOrCreate(
        ['code' => 'SYNTH_01'],
        [
            'name' => 'Synthetic handover API',
            'category' => 'Synthetic',
            'adapter_key' => 'synth_01',
            'upstream_path' => '/ulip/v1.0.0/synth/01',
            'supported_consumer_types' => ['internal_admin'],
            'approved_purposes' => ['internal_staging_test'],
            'implementation_status' => UlipImplementationStatus::Implemented,
            'staging_verification_status' => 'pending',
            'production_authorization_status' => 'not_authorized',
            'is_enabled' => true,
        ],
    );

    $result = app(UlipService::class)->execute(
        hardeningContext(),
        'SYNTH_01',
        ['ref' => 'ABC'],
    );

    expect($result->status)->toBe(UlipResultStatus::NotImplemented)
        ->and($result->wasDispatched)->toBeFalse();
});

test('login lock outlives default http timeout', function () {
    expect(app(UlipService::class)->loginLockSeconds())->toBeGreaterThanOrEqual(45);
});

test('live transport rejects production when production gate disabled', function () {
    config([
        'app.env' => 'production',
        'ulip.production_enabled' => false,
    ]);

    expect(fn () => app(UlipService::class)->sendHttp('POST', '/ulip/v1.0.0/MCA/03', [], []))
        ->toThrow(UlipTransportException::class);

    expect(UlipEnvironment::fromApp())->toBe(UlipEnvironment::Production);
});

test('arbitrary ULIP hosts and endpoints are rejected', function () {
    expect(fn () => app(UlipService::class)->sendHttp('POST', 'https://example.com/ulip/v1.0.0/MCA/03', [], []))
        ->toThrow(UlipTransportException::class);

    expect(fn () => app(UlipService::class)->sendHttp('POST', '/ulip/v1.0.0/synth/01', [], []))
        ->toThrow(UlipTransportException::class);
});

test('staging environment cannot target a production ULIP host', function () {
    config([
        'app.env' => 'staging',
        'ulip.base_url' => 'https://ulip.dpiit.gov.in',
    ]);

    expect(fn () => app(UlipService::class)->sendHttp('POST', '/ulip/v1.0.0/MCA/03', [], []))
        ->toThrow(UlipTransportException::class);
});
