<?php

declare(strict_types=1);

use App\Domains\Ulip\Authentication\UlipTokenManager;
use App\Domains\Ulip\Client\LiveUlipTransport;
use App\Domains\Ulip\Client\UlipClient;
use App\Domains\Ulip\Client\UlipHttpClient;
use App\Domains\Ulip\Client\UlipTransportException;
use App\Domains\Ulip\Contracts\UlipTransport;
use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\DTOs\UlipHttpResponse;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipDispatchState;
use App\Domains\Ulip\Enums\UlipEnvironment;
use App\Domains\Ulip\Enums\UlipImplementationStatus;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Gateway\UlipGateway;
use App\Domains\Ulip\Registry\UlipApiRegistry;
use App\Models\Ulip\UlipApi;
use App\Models\Ulip\UlipApiRequest;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Database\Seeders\UlipApiCatalogueSeeder;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Unit\Ulip\SyntheticHandoverAdapter;

beforeEach(function (): void {
    Redis::flushdb();
    config([
        'ulip.enabled' => true,
        'ulip.mca_crm_purpose_enabled' => false,
        'ulip.production_enabled' => false,
    ]);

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

function bindTimeoutTransport(): void
{
    app()->instance(UlipTransport::class, new class implements UlipTransport
    {
        public function request(string $method, string $path, array $headers, ?array $json): UlipHttpResponse
        {
            if (str_contains(strtolower($path), 'login') || str_contains(strtolower($path), 'user')) {
                return new UlipHttpResponse(200, ['token' => 'test-token'], '');
            }

            throw new UlipTransportException(
                UlipTransportException::CLASSIFICATION_TIMEOUT,
                'Simulated ULIP timeout after dispatch.',
            );
        }
    });
    app()->forgetInstance(UlipGateway::class);
}

test('timeout after dispatch initiation records uncertain and was_dispatched', function () {
    bindTimeoutTransport();

    $context = hardeningContext();
    $result = app(UlipGateway::class)->execute($context, 'MCA_03', [
        'cin' => 'U01100AP2018PTC107442',
    ]);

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

    $result = app(UlipGateway::class)->execute(
        hardeningContext(),
        'MCA_03',
        ['cin' => 'U01100AP2018PTC107442'],
    );

    expect($result->status)->toBe(UlipResultStatus::PurposeRejected)
        ->and($result->wasDispatched)->toBeFalse();
});

test('unknown purpose denies execution', function () {
    $result = app(UlipGateway::class)->execute(
        hardeningContext(purpose: 'not_a_real_purpose'),
        'MCA_03',
        ['cin' => 'U01100AP2018PTC107442'],
    );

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

    app()->instance(UlipTransport::class, new class implements UlipTransport
    {
        public function request(string $method, string $path, array $headers, ?array $json): UlipHttpResponse
        {
            return new UlipHttpResponse(200, ['token' => 'x'], '');
        }
    });
    app()->forgetInstance(UlipGateway::class);
    app()->forgetInstance(UlipClient::class);

    $result = app(UlipGateway::class)->execute(
        hardeningContext(purpose: 'internal_staging_test'),
        'MCA_03',
        ['cin' => 'U01100AP2018PTC107442'],
    );

    expect($result->status)->toBe(UlipResultStatus::PurposeRejected);
});

test('missing credentials reject outside testing mock environment', function () {
    config([
        'app.env' => 'staging',
        'ulip.username' => null,
        'ulip.password' => null,
    ]);
    app()->forgetInstance(UlipGateway::class);
    app()->forgetInstance(UlipClient::class);

    // Force Live transport so credentials gate is exercised.
    app()->instance(UlipTransport::class, new LiveUlipTransport(app(UlipHttpClient::class)));
    app()->forgetInstance(UlipGateway::class);

    $result = app(UlipGateway::class)->execute(
        hardeningContext(),
        'MCA_03',
        ['cin' => 'U01100AP2018PTC107442'],
    );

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

test('synthetic adapter registers without gateway changes', function () {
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

    $registry = app(UlipApiRegistry::class);
    $registry->registerAdapters([SyntheticHandoverAdapter::class]);

    app()->instance(UlipTransport::class, new class implements UlipTransport
    {
        public function request(string $method, string $path, array $headers, ?array $json): UlipHttpResponse
        {
            if (str_contains(strtolower($path), 'login')) {
                return new UlipHttpResponse(200, ['token' => 'synth-token'], '');
            }

            return new UlipHttpResponse(200, ['REF' => $json['REF'] ?? null], '');
        }
    });
    app()->forgetInstance(UlipGateway::class);

    $result = app(UlipGateway::class)->execute(
        hardeningContext(),
        'SYNTH_01',
        ['ref' => 'ABC'],
    );

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->data['ok'] ?? false)->toBeTrue();
});

test('token manager login lock outlives default http timeout', function () {
    $manager = app(UlipTokenManager::class);

    expect($manager->loginLockSeconds())->toBeGreaterThanOrEqual(45);
});

test('live transport rejects production when production gate disabled', function () {
    config([
        'app.env' => 'production',
        'ulip.production_enabled' => false,
    ]);

    $transport = new LiveUlipTransport(app(UlipHttpClient::class));

    expect(fn () => $transport->request('POST', '/x', [], []))
        ->toThrow(UlipTransportException::class);

    expect(UlipEnvironment::fromApp())->toBe(UlipEnvironment::Production);
});
