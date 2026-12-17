<?php

declare(strict_types=1);

use App\Domains\Ulip\Authentication\UlipAuthenticationService;
use App\Domains\Ulip\Authentication\UlipTokenManager;
use App\Domains\Ulip\Client\LiveUlipTransport;
use App\Domains\Ulip\Client\UlipClient;
use App\Domains\Ulip\Client\UlipHttpClient;
use App\Domains\Ulip\Client\UlipTransportException;
use App\Domains\Ulip\Contracts\UlipTransport;
use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipDispatchState;
use App\Domains\Ulip\Enums\UlipEnvironment;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Gateway\UlipGateway;
use App\Models\Ulip\UlipApiRequest;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Database\Seeders\UlipApiCatalogueSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;

beforeEach(function (): void {
    Redis::flushdb();
    config([
        'ulip.enabled' => true,
        'ulip.production_enabled' => false,
        'ulip.proxy_url' => null,
        'ulip.base_url' => 'https://www.ulipstaging.dpiit.gov.in',
        'ulip.username' => 'proxy-test-user',
        'ulip.password' => 'proxy-test-password',
    ]);

    (new RbacSeeder)->run();
    (new UlipApiCatalogueSeeder)->run();
});

function proxyExecutionContext(): UlipExecutionContext
{
    return new UlipExecutionContext(
        user: User::factory()->superAdmin()->create(),
        consumerType: UlipConsumerType::InternalAdmin,
        purpose: 'internal_staging_test',
        correlationId: 'proxy-test:'.uniqid('', true),
    );
}

test('proxy is not applied when ULIP_PROXY_URL is empty', function () {
    config(['ulip.proxy_url' => '']);

    $options = app(UlipHttpClient::class)->transportOptions();

    expect(app(UlipHttpClient::class)->resolvedProxyUrl())->toBeNull()
        ->and($options['proxy'])->toBeFalse()
        ->and($options)->not->toHaveKey('curl');
});

test('proxy options apply to authentication and business ULIP requests', function () {
    config(['ulip.proxy_url' => 'socks5h://127.0.0.1:1080']);

    $client = app(UlipHttpClient::class);
    $options = $client->transportOptions();

    expect($client->resolvedProxyUrl())->toBe('socks5h://127.0.0.1:1080')
        ->and($options['proxy']['https'])->toBe('socks5h://127.0.0.1:1080')
        ->and($options['proxy']['http'])->toBe('socks5h://127.0.0.1:1080')
        ->and($options['curl'][CURLOPT_PROXY])->toBe('socks5h://127.0.0.1:1080')
        ->and($options['verify'])->toBeTrue();

    Http::fake([
        'https://www.ulipstaging.dpiit.gov.in/*' => Http::response(['token' => 'proxy-token'], 200),
    ]);
    Http::preventStrayRequests();

    app()->instance(UlipTransport::class, new LiveUlipTransport($client));
    app()->forgetInstance(UlipGateway::class);

    $auth = $client->request(
        'POST',
        'https://www.ulipstaging.dpiit.gov.in/ulip/v1.0.0/user/login',
        ['Accept' => 'application/json'],
        ['username' => 'proxy-test-user', 'password' => 'proxy-test-password'],
    );
    expect($auth->status)->toBe(200);

    $business = $client->request(
        'POST',
        'https://www.ulipstaging.dpiit.gov.in/ulip/v1.0.0/MCA/03',
        ['Accept' => 'application/json', 'Authorization' => 'Bearer proxy-token'],
        ['CIN' => 'U01100AP2018PTC107442'],
    );
    expect($business->status)->toBe(200);

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/user/login'));
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/MCA/03'));
});

test('unavailable proxy fails safely without marking business attempt as dispatched', function () {
    config([
        'app.env' => 'staging',
        'ulip.proxy_url' => 'socks5h://127.0.0.1:1080',
    ]);

    Http::fake(fn () => Http::failedConnection(
        'cURL error 7: Failed to connect to 127.0.0.1 port 1080 after 0 ms: Could not connect to server'
    ));
    Http::preventStrayRequests();

    $client = app(UlipHttpClient::class);
    app()->instance(UlipTransport::class, new LiveUlipTransport($client));
    app()->forgetInstance(UlipGateway::class);
    app()->forgetInstance(UlipClient::class);
    app()->forgetInstance(UlipAuthenticationService::class);

    $result = app(UlipGateway::class)->execute(
        proxyExecutionContext(),
        'MCA_03',
        ['cin' => 'U01100AP2018PTC107442'],
    );

    expect($result->status)->toBe(UlipResultStatus::AuthenticationFailed)
        ->and($result->wasDispatched)->toBeFalse()
        ->and($result->message)->toBe(UlipTransportException::PROXY_UNAVAILABLE_MESSAGE);

    $attempt = UlipApiRequest::query()->where('attempt_id', $result->attemptId)->first();
    // Auth fails before business attempt completion path may use reject or fail —
    // ensure no dispatched MCA_03 row exists for this execution.
    expect(
        UlipApiRequest::query()
            ->where('api_code', 'MCA_03')
            ->where('was_dispatched', true)
            ->where('execution_id', $result->executionId)
            ->count()
    )->toBe(0);

    expect(
        UlipApiRequest::query()
            ->where('api_code', 'AUTH_LOGIN')
            ->where('error_classification', UlipTransportException::CLASSIFICATION_PROXY)
            ->where('was_dispatched', false)
            ->exists()
    )->toBeTrue();

    unset($attempt);
});

test('proxy connection failure on business request is not recorded as dispatched', function () {
    config([
        'app.env' => 'staging',
        'ulip.proxy_url' => 'socks5h://127.0.0.1:1080',
    ]);

    $loginDone = false;
    Http::fake(function (Request $request) use (&$loginDone) {
        if (str_contains($request->url(), 'login') || str_contains($request->url(), 'user')) {
            $loginDone = true;

            return Http::response(['token' => 'ok-token'], 200);
        }

        return Http::failedConnection(
            'cURL error 7: Failed to connect to 127.0.0.1 port 1080: Connection refused'
        );
    });
    Http::preventStrayRequests();

    $client = app(UlipHttpClient::class);
    app()->instance(UlipTransport::class, new LiveUlipTransport($client));
    app()->forgetInstance(UlipGateway::class);
    app()->forgetInstance(UlipClient::class);
    app()->forgetInstance(UlipAuthenticationService::class);

    // Seed a cached token so auth is skipped and business dispatch path is exercised.
    app(UlipTokenManager::class)
        ->put(UlipEnvironment::Staging, 'cached-token');

    $result = app(UlipGateway::class)->execute(
        proxyExecutionContext(),
        'MCA_03',
        ['cin' => 'U01100AP2018PTC107442'],
    );

    expect($result->wasDispatched)->toBeFalse()
        ->and($result->message)->toBe(UlipTransportException::PROXY_UNAVAILABLE_MESSAGE);

    $attempt = UlipApiRequest::query()->where('attempt_id', $result->attemptId)->first();
    expect($attempt)->not->toBeNull()
        ->and($attempt?->was_dispatched)->toBeFalse()
        ->and($attempt?->dispatch_state)->toBe(UlipDispatchState::NotDispatched->value)
        ->and($attempt?->error_classification)->toBe(UlipTransportException::CLASSIFICATION_PROXY);
});

test('non-ULIP HTTP requests remain unaffected by ULIP_PROXY_URL', function () {
    config(['ulip.proxy_url' => 'socks5h://127.0.0.1:1080']);

    Http::fake([
        'https://example.test/*' => Http::response(['ok' => true], 200),
    ]);
    Http::preventStrayRequests();

    $response = Http::get('https://example.test/health');

    expect($response->successful())->toBeTrue()
        ->and($response->json('ok'))->toBeTrue();

    // Ulip client still carries proxy options; general Http facade does not inherit them.
    expect(app(UlipHttpClient::class)->transportOptions()['proxy']['https'] ?? null)
        ->toBe('socks5h://127.0.0.1:1080');
});

test('invalid or non-local proxy url is rejected', function () {
    config(['ulip.proxy_url' => 'socks5h://8.8.8.8:1080']);

    expect(fn () => app(UlipHttpClient::class)->resolvedProxyUrl())
        ->toThrow(UlipTransportException::class);

    config(['ulip.proxy_url' => 'http://127.0.0.1:1080']);

    expect(fn () => app(UlipHttpClient::class)->resolvedProxyUrl())
        ->toThrow(UlipTransportException::class);
});

test('automated suite continues to use mock transport without requiring a tunnel', function () {
    config(['ulip.proxy_url' => 'socks5h://127.0.0.1:1080']);

    // Default testing binding remains MockUlipTransport — no live network.
    $result = app(UlipGateway::class)->execute(
        proxyExecutionContext(),
        'MCA_03',
        ['cin' => 'U01100AP2018PTC107442'],
    );

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->wasDispatched)->toBeTrue();
});
