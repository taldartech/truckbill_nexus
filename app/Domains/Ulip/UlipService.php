<?php

declare(strict_types=1);

namespace App\Domains\Ulip;

use App\Domains\Ulip\Access\UlipAccessService;
use App\Domains\Ulip\Access\UlipFeatureAvailability;
use App\Domains\Ulip\Audit\UlipAuditService;
use App\Domains\Ulip\Authentication\UlipAuthenticationException;
use App\Domains\Ulip\Client\UlipTransportException;
use App\Domains\Ulip\DTOs\UlipAdapterResult;
use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\DTOs\UlipHttpResponse;
use App\Domains\Ulip\DTOs\UlipResult;
use App\Domains\Ulip\Enums\TollCategory;
use App\Domains\Ulip\Enums\UlipDispatchState;
use App\Domains\Ulip\Enums\UlipEnvironment;
use App\Domains\Ulip\Enums\UlipImplementationStatus;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Support\CinNormalizer;
use App\Domains\Ulip\Support\DinNormalizer;
use App\Domains\Ulip\Support\DlNumberNormalizer;
use App\Domains\Ulip\Support\EchallanResponseSupport;
use App\Domains\Ulip\Support\EchallanVehicleNumber;
use App\Domains\Ulip\Support\EwbNormalizer;
use App\Domains\Ulip\Support\FastagIdentifier;
use App\Domains\Ulip\Support\GstAddressFormatter;
use App\Domains\Ulip\Support\GstinNormalizer;
use App\Domains\Ulip\Support\McaResponseSupport;
use App\Domains\Ulip\Support\SarathiDate;
use App\Domains\Ulip\Support\TgsarathiXml;
use App\Domains\Ulip\Support\TgvahanResponseSupport;
use App\Domains\Ulip\Support\UdyamAddressFormatter;
use App\Domains\Ulip\Support\UdyamNormalizer;
use App\Domains\Ulip\Support\UlipMaskedValue;
use App\Domains\Ulip\Support\VahanChassisEngine;
use App\Domains\Ulip\Support\VahanResponseSupport;
use App\Domains\Ulip\Support\VahanVehicleNumber;
use App\Models\Ulip\UlipApi;
use App\Models\Ulip\UlipApiRequest;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Single production entry point for all upstream ULIP API calls.
 *
 * Application modules call {@see execute()} or the dedicated MCA/GST/E-Way Bill/SARATHI/TGSARATHI/Udyam/E-Challan/VAHAN/TGVAHAN methods.
 * Authentication, token cache, HTTP, proxy, validation, parsing, retry and
 * audit orchestration live in this file. Catalogue metadata remains in `ulip_apis`.
 */
final class UlipService
{
    private const LOGIN_LOCK_SECONDS = 50;

    /**
     * Implemented upstream APIs. Pending catalogue codes stay non-executable.
     *
     * @var array<string, array{path: string, method: string}>
     */
    private const APIS = [
        'MCA_03' => ['path' => '/ulip/v1.0.0/MCA/03', 'method' => 'POST'],
        'MCA_04' => ['path' => '/ulip/v1.0.0/MCA/04', 'method' => 'POST'],
        'MCA_05' => ['path' => '/ulip/v1.0.0/MCA/05', 'method' => 'POST'],
        'GST_01' => ['path' => '/ulip/v1.0.0/GST/01', 'method' => 'POST'],
        'EWAYBILL_01' => ['path' => '/ulip/v1.0.0/EWAYBILL/01', 'method' => 'POST'],
        'SARATHI_01' => ['path' => '/ulip/v1.0.0/SARATHI/01', 'method' => 'POST'],
        'SARATHI_02' => ['path' => '/ulip/v1.0.0/SARATHI/02', 'method' => 'POST'],
        'TGSARATHI_01' => ['path' => '/ulip/v1.0.0/TGSARATHI/01', 'method' => 'POST'],
        'UDYAM_01' => ['path' => '/ulip/v1.0.0/UDYAM/01', 'method' => 'POST'],
        'ECHALLAN_01' => ['path' => '/ulip/v1.0.0/ECHALLAN/01', 'method' => 'POST'],
        'VAHAN_04' => ['path' => '/ulip/v1.0.0/VAHAN/04', 'method' => 'POST'],
        'VAHAN_05' => ['path' => '/ulip/v1.0.0/VAHAN/05', 'method' => 'POST'],
        'TGVAHAN_01' => ['path' => '/ulip/v1.0.0/TGVAHAN/01', 'method' => 'POST'],
        'FASTAG_01' => ['path' => '/ulip/v1.0.0/FASTAG/01', 'method' => 'POST'],
        'FASTAG_02' => ['path' => '/ulip/v1.0.0/FASTAG/02', 'method' => 'POST'],
        'TOLL_01' => ['path' => '/ulip/v1.0.0/TOLL/01', 'method' => 'POST'],
    ];

    public function __construct(
        private readonly UlipAccessService $accessService,
        private readonly UlipAuditService $auditService,
    ) {}

    /*
    |--------------------------------------------------------------------------
    | Public execution
    |--------------------------------------------------------------------------
    */

    /**
     * Common execution path used by every application module.
     *
     * @param  array<string, mixed>  $input
     */
    public function execute(UlipExecutionContext $context, string $apiCode, array $input): UlipResult
    {
        $environment = UlipEnvironment::fromApp();
        $attemptId = (string) Str::uuid();

        if (! $this->accessService->moduleEnabled()) {
            return $this->rejectEarly(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::ModuleDisabled,
                'ULIP module is disabled.',
                $attemptId,
            );
        }

        if (! $this->credentialsConfigured()) {
            return $this->rejectEarly(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::AuthenticationFailed,
                'ULIP credentials are not configured.',
                $attemptId,
                'ULIP is unavailable: credentials are not configured.',
            );
        }

        if (! $this->accessService->environmentAllowed($environment)) {
            return $this->rejectEarly(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::EnvironmentBlocked,
                'ULIP production is not enabled.',
                $attemptId,
                'ULIP environment is blocked.',
            );
        }

        $api = UlipApi::query()->where('code', $apiCode)->first();
        if ($api === null || ! $this->isImplementedApi($apiCode)) {
            return $this->rejectEarly(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::NotImplemented,
                $api === null ? 'API is not registered.' : 'API adapter is not implemented.',
                $attemptId,
                $api === null ? 'API is not registered.' : 'API is not implemented.',
            );
        }

        if ($api->implementation_status !== UlipImplementationStatus::Implemented) {
            return $this->rejectEarly(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::NotImplemented,
                'API adapter is not implemented.',
                $attemptId,
                'API is not implemented.',
            );
        }

        if (! $api->is_enabled) {
            return $this->rejectEarly(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::ApiDisabled,
                'API is disabled.',
                $attemptId,
            );
        }

        if (! $this->consumerAllowed($context, $api)) {
            return $this->rejectEarly(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::AccessDenied,
                'Consumer type is not approved for this API.',
                $attemptId,
            );
        }

        if (! $this->accessService->canExecute($context->user, $api, $context)) {
            return $this->rejectEarly(
                $context,
                $apiCode,
                $environment,
                $this->accessService->accessDeniedStatus($context->user),
                'Access denied.',
                $attemptId,
            );
        }

        if (! $this->accessService->purposeAllowed($context, $api, $environment)) {
            return $this->rejectEarly(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::PurposeRejected,
                'Purpose is not approved for this API.',
                $attemptId,
                'Purpose is not approved.',
            );
        }

        try {
            $validated = $this->validateApiInput($apiCode, $input);
        } catch (InvalidArgumentException $e) {
            return $this->rejectEarly(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::ValidationRejected,
                $e->getMessage(),
                $attemptId,
            );
        }

        $maskedIdentifier = $this->maskedIdentifierFromValidated($validated);
        $attempt = $this->auditService->startBusinessAttempt($context, $api, $environment, $maskedIdentifier);
        $attemptId = $attempt->attempt_id;
        $httpStatus = null;
        $started = microtime(true);

        try {
            $token = $this->resolveBearerToken($environment);
            $payload = $this->buildApiPayload($apiCode, $validated);
            $path = self::APIS[$apiCode]['path'];

            $httpResponse = $this->dispatch($attempt, $path, $token, $payload);
            $httpStatus = $httpResponse->status;

            if (in_array($httpResponse->status, [401, 403], true)) {
                $this->forgetCachedToken($environment);
                $token = $this->resolveBearerToken($environment);
                $retry = $this->auditService->startBusinessAttempt(
                    $context,
                    $api,
                    $environment,
                    $maskedIdentifier,
                    executionId: (string) Str::uuid(),
                    retryOfAttemptId: $attempt->attempt_id,
                );
                $this->auditService->completeBusinessAttempt(
                    $attempt,
                    UlipResultStatus::AuthenticationFailed,
                    $httpResponse->status,
                    null,
                    'ULIP returned '.$httpResponse->status.'; retrying once with refreshed token.',
                    errorClassification: 'auth_retry',
                    wasDispatched: true,
                    dispatchState: UlipDispatchState::Completed,
                );
                $httpResponse = $this->dispatch($retry, $path, $token, $payload);
                $attempt = $retry;
                $attemptId = $attempt->attempt_id;
                $httpStatus = $httpResponse->status;
            }

            if (in_array($httpResponse->status, [401, 403], true)) {
                $this->forgetCachedToken($environment);
                throw new UlipAuthenticationException('ULIP returned '.$httpResponse->status.' after token refresh.');
            }

            $raw = is_array($httpResponse->json) ? $httpResponse->json : [];
            $parsed = $this->parseApiResponse($apiCode, $raw, $httpResponse->status, $validated);

            if ($parsed->status === UlipResultStatus::Success) {
                $api->forceFill(['last_successful_at' => now()])->save();
            }

            $durationMs = (int) round((microtime(true) - $started) * 1000);
            $this->auditService->completeBusinessAttempt(
                $attempt,
                $parsed->status,
                $httpStatus,
                $durationMs,
                $parsed->message,
                $parsed->errorClassification,
                wasDispatched: true,
                dispatchState: UlipDispatchState::Completed,
            );

            return new UlipResult(
                status: $parsed->status,
                apiCode: $apiCode,
                data: $parsed->data,
                executionId: $context->executionId,
                attemptId: $attemptId,
                message: $parsed->message,
                wasDispatched: true,
            );
        } catch (Throwable $e) {
            return $this->failAfterAttempt($e, $attempt, $httpStatus, $started);
        }
    }

    /**
     * MCA_03 — company information by CIN.
     */
    public function mca03(UlipExecutionContext $context, string $cin): UlipResult
    {
        return $this->execute($context, 'MCA_03', ['cin' => $cin]);
    }

    /**
     * MCA_04 — company directors by CIN.
     */
    public function mca04(UlipExecutionContext $context, string $cin): UlipResult
    {
        return $this->execute($context, 'MCA_04', ['cin' => $cin]);
    }

    /**
     * MCA_05 — director information by DIN.
     */
    public function mca05(UlipExecutionContext $context, string $din): UlipResult
    {
        return $this->execute($context, 'MCA_05', ['din' => $din]);
    }

    /**
     * GST_01 — GSTIN registration lookup.
     */
    public function gst01(UlipExecutionContext $context, string $gstin): UlipResult
    {
        return $this->execute($context, 'GST_01', ['gstin' => $gstin]);
    }

    /**
     * EWAYBILL_01 — E-Way Bill lookup by 12-digit EWB number.
     */
    public function ewaybill01(UlipExecutionContext $context, string $ewbNo): UlipResult
    {
        return $this->execute($context, 'EWAYBILL_01', ['ewbNo' => $ewbNo]);
    }

    /**
     * SARATHI_01 — driving licence lookup by DL number and date of birth.
     */
    public function sarathi01(UlipExecutionContext $context, string $dlNumber, string $dob): UlipResult
    {
        return $this->execute($context, 'SARATHI_01', ['dlnumber' => $dlNumber, 'dob' => $dob]);
    }

    /**
     * SARATHI_02 — driving licence lookup by DL number.
     */
    public function sarathi02(UlipExecutionContext $context, string $dlNumber): UlipResult
    {
        return $this->execute($context, 'SARATHI_02', ['dlnumber' => $dlNumber]);
    }

    /**
     * TGSARATHI_01 — Telangana driving licence lookup by DL number.
     */
    public function tgsarathi01(UlipExecutionContext $context, string $dlNumber): UlipResult
    {
        return $this->execute($context, 'TGSARATHI_01', ['dlnumber' => $dlNumber]);
    }

    /**
     * UDYAM_01 — Udyam registration lookup by Udyam number.
     */
    public function udyam01(UlipExecutionContext $context, string $udyamNo): UlipResult
    {
        return $this->execute($context, 'UDYAM_01', ['UdyamNo' => $udyamNo]);
    }

    /**
     * ECHALLAN_01 — e-Challan traffic violation lookup by vehicle number.
     */
    public function echallan01(UlipExecutionContext $context, string $vehicleNumber): UlipResult
    {
        return $this->execute($context, 'ECHALLAN_01', ['vehicleNumber' => $vehicleNumber]);
    }

    /**
     * VAHAN_04 — goods vehicle RC lookup by vehicle number.
     */
    public function vahan04(UlipExecutionContext $context, string $vehicleNumber): UlipResult
    {
        return $this->execute($context, 'VAHAN_04', ['vehiclenumber' => $vehicleNumber]);
    }

    /**
     * VAHAN_05 — vehicle RC lookup by chassis number and engine number.
     */
    public function vahan05(UlipExecutionContext $context, string $chassisNumber, string $engineNumber): UlipResult
    {
        return $this->execute($context, 'VAHAN_05', [
            'chasisnumber' => $chassisNumber,
            'enginenumber' => $engineNumber,
        ]);
    }

    /**
     * TGVAHAN_01 — Telangana vehicle RC lookup by vehicle number.
     */
    public function tgvahan01(UlipExecutionContext $context, string $vehicleNumber): UlipResult
    {
        return $this->execute($context, 'TGVAHAN_01', ['vehiclenumber' => $vehicleNumber]);
    }

    /**
     * FASTAG_01 — toll crossings of a vehicle during the previous 72 hours.
     */
    public function fastag01(UlipExecutionContext $context, string $vehicleNumber): UlipResult
    {
        return $this->execute($context, 'FASTAG_01', ['vehiclenumber' => $vehicleNumber]);
    }

    /**
     * FASTAG_02 — FASTag details by vehicle number or FASTag ID (exactly one).
     */
    public function fastag02(UlipExecutionContext $context, string $vehicleNumber = '', string $tagId = ''): UlipResult
    {
        return $this->execute($context, 'FASTAG_02', ['vehiclenumber' => $vehicleNumber, 'tagid' => $tagId]);
    }

    /**
     * TOLL_01 — published toll tariffs by toll code, toll name or state name (exactly one).
     */
    public function toll01(UlipExecutionContext $context, string $tollCode = '', string $tollName = '', string $stateName = ''): UlipResult
    {
        return $this->execute($context, 'TOLL_01', [
            'tollCode' => $tollCode,
            'tollName' => $tollName,
            'stateName' => $stateName,
        ]);
    }

    public function credentialsConfigured(): bool
    {
        return trim((string) config('ulip.username', '')) !== ''
            && (string) config('ulip.password', '') !== ''
            && trim((string) config('ulip.base_url', '')) !== '';
    }

    /**
     * Cache + login-lock helpers used by tests and diagnostics.
     */
    public function loginLockSeconds(): int
    {
        return self::LOGIN_LOCK_SECONDS;
    }

    public function cacheToken(UlipEnvironment $environment, string $token): void
    {
        Cache::put($this->tokenCacheKey($environment), $token, $this->tokenTtlSeconds());
    }

    public function forgetCachedToken(UlipEnvironment $environment): void
    {
        Cache::forget($this->tokenCacheKey($environment));
    }

    /*
    |--------------------------------------------------------------------------
    | Authentication and token management
    |--------------------------------------------------------------------------
    */

    private function resolveBearerToken(UlipEnvironment $environment): string
    {
        if (! app(UlipFeatureAvailability::class)->moduleEnabled()) {
            throw new RuntimeException('ULIP module is disabled.');
        }

        $cached = $this->cachedToken($environment);
        if ($cached !== null) {
            return $cached;
        }

        return $this->withLoginLock($environment, function () use ($environment): string {
            $cached = $this->cachedToken($environment);
            if ($cached !== null) {
                return $cached;
            }

            $token = $this->login($environment);
            $this->cacheToken($environment, $token);

            return $token;
        });
    }

    private function cachedToken(UlipEnvironment $environment): ?string
    {
        $value = Cache::get($this->tokenCacheKey($environment));

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withLoginLock(UlipEnvironment $environment, callable $callback): mixed
    {
        $lock = Cache::lock($this->loginLockKey($environment), self::LOGIN_LOCK_SECONDS);

        try {
            return $lock->block(20, $callback);
        } catch (LockTimeoutException $e) {
            throw new RuntimeException('ULIP authentication lock unavailable; concurrent login in progress.', 0, $e);
        }
    }

    private function login(UlipEnvironment $environment): string
    {
        $username = trim((string) config('ulip.username', ''));
        $password = (string) config('ulip.password', '');

        if ($username === '' || $password === '') {
            throw new UlipAuthenticationException('ULIP credentials are not configured.');
        }

        $loginUrl = config('ulip.login_url');
        $path = is_string($loginUrl) && $loginUrl !== ''
            ? $loginUrl
            : '/ulip/v1.0.0/user/login';

        $started = microtime(true);

        try {
            $response = $this->sendHttp(
                'POST',
                $path,
                ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
                [
                    'username' => $username,
                    'password' => $password,
                ],
            );
        } catch (UlipTransportException $e) {
            $authMessage = $e->isProxyFailure()
                ? $e->getMessage()
                : 'ULIP login transport failed.';

            $this->auditService->recordAuthenticationAttempt(
                environment: $environment,
                httpStatus: null,
                durationMs: (int) round((microtime(true) - $started) * 1000),
                resultStatus: UlipResultStatus::AuthenticationFailed,
                message: $authMessage,
                errorClassification: $e->classification,
                wasDispatched: $e->isUncertainOutcome(),
            );

            throw new UlipAuthenticationException(
                $e->isProxyFailure() ? $e->getMessage() : 'ULIP authentication transport failed.',
                $e,
            );
        } catch (Throwable $e) {
            $this->auditService->recordAuthenticationAttempt(
                environment: $environment,
                httpStatus: null,
                durationMs: (int) round((microtime(true) - $started) * 1000),
                resultStatus: UlipResultStatus::AuthenticationFailed,
                message: 'ULIP login failed unexpectedly.',
                errorClassification: 'authentication_transport_error',
                wasDispatched: false,
            );

            throw new UlipAuthenticationException('ULIP authentication failed.', $e);
        }

        $token = $this->extractToken($response->json ?? [], $response->body);
        $durationMs = (int) round((microtime(true) - $started) * 1000);

        if (! $response->isSuccessful() || $token === null) {
            $this->auditService->recordAuthenticationAttempt(
                environment: $environment,
                httpStatus: $response->status,
                durationMs: $durationMs,
                resultStatus: UlipResultStatus::AuthenticationFailed,
                message: $token === null
                    ? 'ULIP login response missing usable token.'
                    : 'ULIP login rejected by provider.',
                errorClassification: $token === null
                    ? 'authentication_invalid_token'
                    : 'authentication_http_'.$response->status,
            );

            throw new UlipAuthenticationException(
                $token === null
                    ? 'ULIP authentication response did not include a token.'
                    : 'ULIP authentication failed.',
            );
        }

        $this->auditService->recordAuthenticationAttempt(
            environment: $environment,
            httpStatus: $response->status,
            durationMs: $durationMs,
            resultStatus: UlipResultStatus::Success,
        );

        return $token;
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function extractToken(array $json, string $body): ?string
    {
        $response = is_array($json['response'] ?? null) ? $json['response'] : null;
        $data = is_array($json['data'] ?? null) ? $json['data'] : null;

        $candidates = [
            $json['token'] ?? null,
            $json['accessToken'] ?? null,
            $data['token'] ?? null,
            $response['id'] ?? null,
            $response['token'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        if (preg_match('/Bearer\s+(\S+)/i', $body, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    private function tokenCacheKey(UlipEnvironment $environment): string
    {
        return 'ulip:'.$environment->value.':token';
    }

    private function loginLockKey(UlipEnvironment $environment): string
    {
        return 'ulip:'.$environment->value.':login-lock';
    }

    private function tokenTtlSeconds(): int
    {
        return (int) config('ulip.token_ttl_seconds', 1800);
    }

    /*
    |--------------------------------------------------------------------------
    | HTTP request execution
    |--------------------------------------------------------------------------
    */

    /**
     * @param  array<string, mixed>  $payload
     */
    private function dispatch(
        UlipApiRequest $attempt,
        string $path,
        string $token,
        array $payload,
    ): UlipHttpResponse {
        $this->auditService->markDispatchInitiated($attempt);

        return $this->sendHttp(
            'POST',
            $path,
            [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer '.$token,
            ],
            $payload,
        );
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $json
     */
    public function sendHttp(string $method, string $path, array $headers, ?array $json = null): UlipHttpResponse
    {
        if (UlipEnvironment::fromApp() === UlipEnvironment::Production
            && ! (bool) config('ulip.production_enabled', false)
        ) {
            throw new UlipTransportException(
                UlipTransportException::CLASSIFICATION_HOST_REJECTED,
                'Live ULIP production transport is not enabled.',
            );
        }

        $url = $this->absoluteUrl($path);
        $this->assertAllowedUrl($url);
        $this->assertAllowedEndpoint($url);

        $pending = Http::baseUrl('')
            ->connectTimeout((float) config('ulip.connect_timeout', 5))
            ->timeout((float) config('ulip.request_timeout', 30))
            ->withOptions($this->transportOptions())
            ->withHeaders($headers);

        try {
            $response = match (strtoupper($method)) {
                'GET' => $pending->get($url),
                'POST' => $pending->post($url, $json ?? []),
                'PUT' => $pending->put($url, $json ?? []),
                'PATCH' => $pending->patch($url, $json ?? []),
                'DELETE' => $pending->delete($url, $json ?? []),
                default => throw new UlipTransportException(
                    UlipTransportException::CLASSIFICATION_INVALID_RESPONSE,
                    "Unsupported HTTP method [{$method}].",
                ),
            };
        } catch (UlipTransportException $e) {
            throw $e;
        } catch (ConnectionException $e) {
            throw new UlipTransportException(
                $this->classifyConnectionFailure($e),
                $this->messageForConnectionFailure($e),
                $e,
            );
        } catch (Throwable $e) {
            $lower = Str::lower($e->getMessage());
            if ($this->resolvedProxyUrl() !== null && ($this->isProxyConnectionFailure($lower) || str_contains($lower, 'proxy'))) {
                throw new UlipTransportException(
                    UlipTransportException::CLASSIFICATION_PROXY,
                    UlipTransportException::PROXY_UNAVAILABLE_MESSAGE,
                    $e,
                );
            }

            throw new UlipTransportException(
                UlipTransportException::CLASSIFICATION_CONNECTION,
                'ULIP transport failed.',
                $e,
            );
        }

        $body = (string) $response->body();
        $decoded = null;
        if ($body !== '') {
            try {
                $decoded = $response->json();
                if (! is_array($decoded)) {
                    $decoded = null;
                }
            } catch (Throwable) {
                $decoded = null;
            }
        }

        return new UlipHttpResponse(
            status: $response->status(),
            json: $decoded,
            body: $body,
        );
    }

    public function resolvedProxyUrl(): ?string
    {
        $raw = trim((string) config('ulip.proxy_url', ''));
        if ($raw === '') {
            return null;
        }

        return $this->assertValidProxyUrl($raw);
    }

    /**
     * Guzzle / cURL options applied exclusively to ULIP HTTP requests.
     *
     * @return array<string, mixed>
     */
    public function transportOptions(): array
    {
        $options = [
            'allow_redirects' => false,
            'verify' => (bool) config('ulip.tls_verify', true),
        ];

        $proxyUrl = $this->resolvedProxyUrl();
        if ($proxyUrl === null) {
            // Guzzle 8 rejects boolean false. Bypass environment HTTP(S)_PROXY.
            $options['proxy'] = [
                'http' => null,
                'https' => null,
                'no' => ['*'],
            ];

            return $options;
        }

        $options['proxy'] = [
            'http' => $proxyUrl,
            'https' => $proxyUrl,
            'no' => [],
        ];

        return $options;
    }

    private function absoluteUrl(string $path): string
    {
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        $baseUrl = rtrim((string) config('ulip.base_url'), '/');

        return $baseUrl.'/'.ltrim($path, '/');
    }

    private function assertValidProxyUrl(string $proxyUrl): string
    {
        $parts = parse_url($proxyUrl);
        if ($parts === false || ! isset($parts['scheme'], $parts['host'], $parts['port'])) {
            throw new UlipTransportException(
                UlipTransportException::CLASSIFICATION_PROXY,
                'ULIP_PROXY_URL must be a SOCKS5 URL such as socks5h://127.0.0.1:1080.',
            );
        }

        $scheme = strtolower((string) $parts['scheme']);
        if (! in_array($scheme, ['socks5', 'socks5h'], true)) {
            throw new UlipTransportException(
                UlipTransportException::CLASSIFICATION_PROXY,
                'ULIP_PROXY_URL must use the socks5 or socks5h scheme.',
            );
        }

        $host = strtolower((string) $parts['host']);
        if (! in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
            throw new UlipTransportException(
                UlipTransportException::CLASSIFICATION_PROXY,
                'ULIP_PROXY_URL must bind to 127.0.0.1 (local SSH tunnel only).',
            );
        }

        if (! extension_loaded('curl') || ! defined('CURLPROXY_SOCKS5_HOSTNAME')) {
            throw new UlipTransportException(
                UlipTransportException::CLASSIFICATION_PROXY,
                'PHP cURL with SOCKS5 support is required for ULIP_PROXY_URL.',
            );
        }

        $port = (int) $parts['port'];
        $normalizedHost = $host === 'localhost' || $host === '::1' ? '127.0.0.1' : $host;

        return 'socks5h://'.$normalizedHost.':'.$port;
    }

    private function assertAllowedUrl(string $url): void
    {
        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw new UlipTransportException(
                UlipTransportException::CLASSIFICATION_HOST_REJECTED,
                'ULIP request URL is invalid.',
            );
        }

        if (strtolower($parts['scheme']) !== 'https') {
            throw new UlipTransportException(
                UlipTransportException::CLASSIFICATION_HOST_REJECTED,
                'ULIP requests must use HTTPS.',
            );
        }

        $host = strtolower($parts['host']);
        $allowed = $this->allowedHosts();
        if ($allowed !== [] && ! in_array($host, $allowed, true)) {
            throw new UlipTransportException(
                UlipTransportException::CLASSIFICATION_HOST_REJECTED,
                'ULIP request host is not on the approved allowlist.',
            );
        }

        if (UlipEnvironment::fromApp() === UlipEnvironment::Staging && $this->looksLikeProductionHost($host)) {
            throw new UlipTransportException(
                UlipTransportException::CLASSIFICATION_HOST_REJECTED,
                'Staging ULIP environment cannot target production hosts.',
            );
        }
    }

    private function assertAllowedEndpoint(string $url): void
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (! is_string($path) || $path === '') {
            throw new UlipTransportException(
                UlipTransportException::CLASSIFICATION_HOST_REJECTED,
                'ULIP request endpoint is invalid.',
            );
        }

        if (! in_array($path, $this->allowedPaths(), true)) {
            throw new UlipTransportException(
                UlipTransportException::CLASSIFICATION_HOST_REJECTED,
                'ULIP request endpoint is not on the approved allowlist.',
            );
        }
    }

    /**
     * @return list<string>
     */
    private function allowedPaths(): array
    {
        $paths = [];
        foreach (self::APIS as $api) {
            $paths[] = $api['path'];
        }

        $loginUrl = config('ulip.login_url');
        if (is_string($loginUrl) && $loginUrl !== '') {
            $loginPath = str_starts_with($loginUrl, 'http://') || str_starts_with($loginUrl, 'https://')
                ? parse_url($loginUrl, PHP_URL_PATH)
                : '/'.ltrim($loginUrl, '/');
            if (is_string($loginPath) && $loginPath !== '') {
                $paths[] = $loginPath;
            }
        } else {
            $paths[] = '/ulip/v1.0.0/user/login';
        }

        return array_values(array_unique($paths));
    }

    /**
     * @return list<string>
     */
    private function allowedHosts(): array
    {
        $hosts = [];
        foreach ([config('ulip.base_url'), config('ulip.login_url')] as $candidate) {
            if (! is_string($candidate) || $candidate === '') {
                continue;
            }
            $host = parse_url($candidate, PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $hosts[] = strtolower($host);
            }
        }

        return array_values(array_unique($hosts));
    }

    private function looksLikeProductionHost(string $host): bool
    {
        return str_contains($host, 'ulip.dpiit.gov.in')
            && ! str_contains($host, 'staging')
            && ! str_contains($host, 'ulipstaging');
    }

    private function classifyConnectionFailure(ConnectionException $e): string
    {
        $message = Str::lower($e->getMessage());

        if ($this->isProxyConnectionFailure($message)) {
            return UlipTransportException::CLASSIFICATION_PROXY;
        }

        if (str_contains($message, 'timed out') || str_contains($message, 'timeout') || str_contains($message, 'operation timed out')) {
            return UlipTransportException::CLASSIFICATION_TIMEOUT;
        }

        if (str_contains($message, 'ssl') || str_contains($message, 'certificate') || str_contains($message, 'tls')) {
            return UlipTransportException::CLASSIFICATION_TLS;
        }

        return UlipTransportException::CLASSIFICATION_CONNECTION;
    }

    private function messageForConnectionFailure(ConnectionException $e): string
    {
        if ($this->classifyConnectionFailure($e) === UlipTransportException::CLASSIFICATION_PROXY) {
            return UlipTransportException::PROXY_UNAVAILABLE_MESSAGE;
        }

        return 'ULIP transport connection failed.';
    }

    private function isProxyConnectionFailure(string $lowerMessage): bool
    {
        $proxyUrl = trim((string) config('ulip.proxy_url', ''));
        if ($proxyUrl === '') {
            return false;
        }

        if (str_contains($lowerMessage, 'socks') || str_contains($lowerMessage, 'proxy')) {
            return true;
        }

        $parts = parse_url($proxyUrl);
        $host = isset($parts['host']) ? strtolower((string) $parts['host']) : '';
        $port = isset($parts['port']) ? (string) $parts['port'] : '';

        if ($host !== '' && str_contains($lowerMessage, $host)) {
            return true;
        }

        if ($port !== '' && (str_contains($lowerMessage, 'port '.$port) || str_contains($lowerMessage, ':'.$port))) {
            return true;
        }

        return false;
    }

    /*
    |--------------------------------------------------------------------------
    | API request and response handling
    |--------------------------------------------------------------------------
    */

    private function isImplementedApi(string $apiCode): bool
    {
        return isset(self::APIS[$apiCode]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validateApiInput(string $apiCode, array $input): array
    {
        return match ($apiCode) {
            'MCA_03', 'MCA_04' => $this->validateCin($input),
            'MCA_05' => $this->validateDin($input),
            'GST_01' => $this->validateGstin($input),
            'EWAYBILL_01' => $this->validateEwbNo($input),
            'SARATHI_01' => $this->validateSarathi01($input),
            'SARATHI_02' => $this->validateSarathi02($input),
            'TGSARATHI_01' => $this->validateTgsarathi01($input),
            'UDYAM_01' => $this->validateUdyamNo($input),
            'ECHALLAN_01' => $this->validateVehicleNumber($input),
            'VAHAN_04' => $this->validateVahanVehicleNumber($input),
            'VAHAN_05' => $this->validateVahanChassisEngine($input),
            'TGVAHAN_01' => $this->validateTgvahanVehicleNumber($input),
            'FASTAG_01' => $this->validateFastag01($input),
            'FASTAG_02' => $this->validateFastag02($input),
            'TOLL_01' => $this->validateToll01($input),
            default => throw new InvalidArgumentException('API is not implemented.'),
        };
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function buildApiPayload(string $apiCode, array $validated): array
    {
        return match ($apiCode) {
            'MCA_03', 'MCA_04' => ['CIN' => $validated['cin']],
            'MCA_05' => ['DIN' => $validated['din']],
            'GST_01' => ['gstin' => $validated['gstin']],
            'EWAYBILL_01' => ['ewbNo' => $validated['ewbNo']],
            'SARATHI_01' => ['dlnumber' => $validated['dlnumber'], 'dob' => $validated['dob']],
            'SARATHI_02' => ['dlnumber' => $validated['dlnumber']],
            'TGSARATHI_01' => ['dlnumber' => $validated['dlnumber']],
            'UDYAM_01' => ['UdyamNo' => $validated['UdyamNo']],
            'ECHALLAN_01' => ['vehicleNumber' => $validated['vehicle_number']],
            'VAHAN_04' => ['vehiclenumber' => $validated['vehicle_number']],
            'VAHAN_05' => [
                'chasisnumber' => $validated['chassis_number'],
                'enginenumber' => $validated['engine_number'],
            ],
            'TGVAHAN_01', 'FASTAG_01' => ['vehiclenumber' => $validated['vehicle_number']],
            'FASTAG_02' => [
                'vehiclenumber' => $validated['vehicle_number'] ?? '',
                'tagid' => $validated['tag_id'] ?? '',
            ],
            'TOLL_01' => [
                'tollCode' => '',
                'tollName' => '',
                'stateName' => '',
                (string) $validated['toll_field'] => $validated['toll_search'],
            ],
            default => throw new InvalidArgumentException('API is not implemented.'),
        };
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>  $validated
     */
    private function parseApiResponse(string $apiCode, array $raw, int $httpStatus, array $validated): UlipAdapterResult
    {
        return match ($apiCode) {
            'MCA_03' => $this->parseMca03($raw, $httpStatus),
            'MCA_04' => $this->parseMca04($raw, $httpStatus),
            'MCA_05' => $this->parseMca05($raw, $httpStatus),
            'GST_01' => $this->parseGst01($raw, $httpStatus),
            'EWAYBILL_01' => $this->parseEwaybill01($raw, $httpStatus, (string) ($validated['ewbNo'] ?? '')),
            'SARATHI_01' => $this->parseSarathi01($raw, $httpStatus, (string) ($validated['dlnumber'] ?? '')),
            'SARATHI_02' => $this->parseSarathi02($raw, $httpStatus, (string) ($validated['dlnumber'] ?? '')),
            'TGSARATHI_01' => $this->parseTgsarathi01($raw, $httpStatus, (string) ($validated['dlnumber'] ?? '')),
            'UDYAM_01' => $this->parseUdyam01($raw, $httpStatus, (string) ($validated['UdyamNo'] ?? '')),
            'ECHALLAN_01' => $this->parseEchallan01($raw, $httpStatus, (string) ($validated['vehicle_number'] ?? '')),
            'VAHAN_04' => $this->parseVahan04($raw, $httpStatus, (string) ($validated['vehicle_number'] ?? '')),
            'VAHAN_05' => $this->parseVahan05($raw, $httpStatus),
            'TGVAHAN_01' => $this->parseTgvahan01($raw, $httpStatus, (string) ($validated['vehicle_number'] ?? '')),
            'FASTAG_01' => $this->parseFastag01($raw, $httpStatus, (string) ($validated['vehicle_number'] ?? '')),
            'FASTAG_02' => $this->parseFastag02($raw, $httpStatus, $validated),
            'TOLL_01' => $this->parseToll01($raw, $httpStatus),
            default => new UlipAdapterResult(
                status: UlipResultStatus::NotImplemented,
                data: null,
                message: 'API is not implemented.',
            ),
        };
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{cin: string}
     */
    private function validateCin(array $input): array
    {
        $cin = CinNormalizer::normalize($input['cin'] ?? $input['CIN'] ?? null);
        if ($cin === null || strtoupper($cin) === 'INVALID' || ! CinNormalizer::isValid($cin)) {
            throw new InvalidArgumentException('Invalid CIN.');
        }

        return ['cin' => $cin];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{din: string}
     */
    private function validateDin(array $input): array
    {
        $din = DinNormalizer::normalize($input['din'] ?? $input['DIN'] ?? null);
        if ($din === null) {
            throw new InvalidArgumentException('Invalid DIN.');
        }

        return ['din' => $din];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{gstin: string}
     */
    private function validateGstin(array $input): array
    {
        $gstin = GstinNormalizer::normalize($input['gstin'] ?? null);
        if (! GstinNormalizer::isValid($gstin)) {
            throw new InvalidArgumentException('Enter a valid 15-character GSTIN.');
        }

        return ['gstin' => $gstin];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{ewbNo: string}
     */
    private function validateEwbNo(array $input): array
    {
        $ewbNo = EwbNormalizer::normalize($input['ewbNo'] ?? $input['ewb_no'] ?? null);
        if (! EwbNormalizer::isValid($ewbNo)) {
            throw new InvalidArgumentException('Enter a valid 12-digit E-Way Bill number.');
        }

        return ['ewbNo' => $ewbNo];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{vehicle_number: string}
     */
    private function validateVehicleNumber(array $input): array
    {
        $vehicleNumber = EchallanVehicleNumber::normalize(
            $input['vehicleNumber'] ?? $input['vehicle_number'] ?? $input['registration_number'] ?? '',
        );
        if (! EchallanVehicleNumber::isValid($vehicleNumber)) {
            throw new InvalidArgumentException('Enter a vehicle number using 5 to 11 letters or digits.');
        }

        return ['vehicle_number' => $vehicleNumber];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{dlnumber: string, dob: string}
     */
    private function validateSarathi01(array $input): array
    {
        $dlNumber = DlNumberNormalizer::sarathi01Form($input['dlnumber'] ?? $input['dl_number'] ?? null);
        if ($dlNumber === null) {
            throw new InvalidArgumentException('Enter a valid driving licence number.');
        }

        $dob = trim((string) ($input['dob'] ?? ''));
        if (! SarathiDate::isIsoDate($dob)) {
            throw new InvalidArgumentException('Enter the date of birth as YYYY-MM-DD.');
        }

        return ['dlnumber' => $dlNumber, 'dob' => $dob];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{vehicle_number: string}
     */
    private function validateVahanVehicleNumber(array $input): array
    {
        $vehicleNumber = VahanVehicleNumber::normalize(
            $input['vehiclenumber'] ?? $input['vehicleNumber'] ?? $input['vehicle_number'] ?? $input['registration_number'] ?? '',
        );
        if (! VahanVehicleNumber::isValid($vehicleNumber)) {
            throw new InvalidArgumentException('Enter a vehicle number using 5 to 11 letters or digits.');
        }

        return ['vehicle_number' => $vehicleNumber];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{dlnumber: string}
     */
    private function validateSarathi02(array $input): array
    {
        $dlNumber = DlNumberNormalizer::sarathi02Form($input['dlnumber'] ?? $input['dl_number'] ?? null);
        if ($dlNumber === null) {
            throw new InvalidArgumentException('Enter a valid driving licence number.');
        }

        return ['dlnumber' => $dlNumber];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{vehicle_number: string}
     */
    private function validateTgvahanVehicleNumber(array $input): array
    {
        $validated = $this->validateVahanVehicleNumber($input);
        if (! TgvahanResponseSupport::isTelanganaVehicle($validated['vehicle_number'])) {
            throw new InvalidArgumentException('Telangana VAHAN lookup is only available for vehicle numbers starting with TG.');
        }

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{dlnumber: string}
     */
    private function validateTgsarathi01(array $input): array
    {
        $dlNumber = DlNumberNormalizer::tgsarathiForm($input['dlnumber'] ?? $input['dl_number'] ?? null);
        if ($dlNumber === null) {
            throw new InvalidArgumentException('Enter a valid driving licence number.');
        }

        return ['dlnumber' => $dlNumber];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{UdyamNo: string}
     */
    private function validateUdyamNo(array $input): array
    {
        $udyamNo = UdyamNormalizer::normalize($input['UdyamNo'] ?? $input['udyam_no'] ?? $input['udyamNo'] ?? null);
        if (! UdyamNormalizer::isValid($udyamNo)) {
            throw new InvalidArgumentException('Enter a valid Udyam number.');
        }

        return ['UdyamNo' => $udyamNo];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{chassis_number: string, engine_number: string}
     */
    private function validateVahanChassisEngine(array $input): array
    {
        $chassisNumber = VahanChassisEngine::normalize(
            $input['chasisnumber'] ?? $input['chassis_number'] ?? $input['chassisnumber'] ?? '',
        );
        $engineNumber = VahanChassisEngine::normalize(
            $input['enginenumber'] ?? $input['engine_number'] ?? '',
        );

        if (! VahanChassisEngine::isValidChassis($chassisNumber)) {
            throw new InvalidArgumentException('Enter a chassis number using 5 to 24 characters without spaces.');
        }

        if (! VahanChassisEngine::isValidEngine($engineNumber)) {
            throw new InvalidArgumentException('Enter an engine number using 1 to 30 characters without spaces.');
        }

        return [
            'chassis_number' => $chassisNumber,
            'engine_number' => $engineNumber,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function parseMca03(array $raw, int $httpStatus): UlipAdapterResult
    {
        $failure = $this->mcaHttpOrProviderFailure($raw, $httpStatus, 'MCA_03');
        if ($failure !== null) {
            return $failure;
        }

        if (McaResponseSupport::isNoDataEnvelope($raw)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::NoData,
                data: ['company' => null, 'balance_sheets' => []],
                message: 'No company data returned.',
            );
        }

        $permitted = [
            'CIN', 'COMPANY_NAME', 'COMPANY_STATUS', 'REGISTERED_STATE', 'REGISTERED_CITY',
            'DATE_OF_INCORPORATION', 'FIN_YEAR', 'TURNOVER', 'NETWORTH',
        ];
        $company = null;
        $balanceSheets = [];
        foreach (McaResponseSupport::dataRows($raw) as $row) {
            if (McaResponseSupport::isBalanceSheetRow($row)) {
                $balanceSheets[] = McaResponseSupport::filterFields($row, $permitted);
            } else {
                $company = McaResponseSupport::filterFields($row, $permitted);
            }
        }

        if ($company === null || $company === []) {
            return new UlipAdapterResult(
                status: UlipResultStatus::NoData,
                data: ['company' => null, 'balance_sheets' => $balanceSheets],
                message: 'No company data returned.',
            );
        }

        return new UlipAdapterResult(
            status: UlipResultStatus::Success,
            data: [
                'company' => $company,
                'balance_sheets' => $balanceSheets,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function parseMca04(array $raw, int $httpStatus): UlipAdapterResult
    {
        $failure = $this->mcaHttpOrProviderFailure($raw, $httpStatus, 'MCA_04');
        if ($failure !== null) {
            return $failure;
        }

        if (McaResponseSupport::isNoDataEnvelope($raw)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::NoData,
                data: ['directors' => []],
                message: 'No directors returned.',
            );
        }

        $permitted = ['DIN', 'FIRST_NAME', 'MIDDLE_NAME', 'LAST_NAME', 'DESIGNATION'];
        $deduped = [];
        $seen = [];
        foreach (McaResponseSupport::dataRows($raw) as $row) {
            $filtered = McaResponseSupport::filterFields($row, $permitted);
            if ($filtered === []) {
                continue;
            }
            $signature = json_encode($filtered);
            if ($signature === false || isset($seen[$signature])) {
                continue;
            }
            $seen[$signature] = true;
            $deduped[] = $filtered;
        }

        if ($deduped === []) {
            return new UlipAdapterResult(
                status: UlipResultStatus::NoData,
                data: ['directors' => []],
                message: 'No directors returned.',
            );
        }

        return new UlipAdapterResult(
            status: UlipResultStatus::Success,
            data: ['directors' => $deduped],
        );
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function parseMca05(array $raw, int $httpStatus): UlipAdapterResult
    {
        $failure = $this->mcaHttpOrProviderFailure($raw, $httpStatus, 'MCA_05');
        if ($failure !== null) {
            return $failure;
        }

        if (McaResponseSupport::isNoDataEnvelope($raw)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::NoData,
                data: ['director' => null],
                message: 'No director data returned.',
            );
        }

        $permitted = ['DIN', 'FIRST_NAME', 'MIDDLE_NAME', 'LAST_NAME', 'DIN_STATUS'];
        $rows = McaResponseSupport::dataRows($raw);
        $row = $rows[0] ?? [];
        $director = McaResponseSupport::filterFields($row, $permitted);

        if ($director === []) {
            return new UlipAdapterResult(
                status: UlipResultStatus::NoData,
                data: ['director' => null],
                message: 'No director data returned.',
            );
        }

        return new UlipAdapterResult(
            status: UlipResultStatus::Success,
            data: ['director' => $director],
        );
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function mcaHttpOrProviderFailure(array $raw, int $httpStatus, string $apiCode): ?UlipAdapterResult
    {
        if (! $httpStatus || $httpStatus < 200 || $httpStatus >= 300) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Unexpected HTTP status from '.$apiCode.'.',
                errorClassification: 'http_'.$httpStatus,
            );
        }

        $failure = McaResponseSupport::providerFailure($raw);
        if ($failure !== null) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: $failure['message'],
                errorClassification: $failure['classification'],
            );
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function parseGst01(array $raw, int $httpStatus): UlipAdapterResult
    {
        if ($httpStatus < 200 || $httpStatus >= 300) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'GST lookup could not be completed.',
                errorClassification: 'http_'.$httpStatus,
            );
        }

        $outerError = $raw['error'] ?? null;
        if (is_string($outerError) && ! in_array(strtolower($outerError), ['false', '0', ''], true)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'GST lookup was rejected.',
                errorClassification: 'provider_error',
            );
        }

        $item = $this->firstNestedResult($raw);
        if ($item === null) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'GST lookup returned an unexpected response.',
                errorClassification: 'invalid_response',
            );
        }

        $status = strtoupper((string) ($item['responseStatus'] ?? ''));
        $body = is_array($item['response'] ?? null) ? $item['response'] : [];

        if ($status === 'ERROR') {
            $error = strtolower((string) ($body['error'] ?? ''));
            if ($error === 'record_not_found') {
                return new UlipAdapterResult(
                    status: UlipResultStatus::NoData,
                    data: null,
                    message: 'No GST registration was found for this GSTIN.',
                    errorClassification: 'record_not_found',
                );
            }

            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'GST lookup could not be completed.',
                errorClassification: $error !== '' ? $error : 'provider_error',
            );
        }

        if ($status !== 'SUCCESS' || $body === []) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'GST lookup returned an unexpected response.',
                errorClassification: 'invalid_response',
            );
        }

        $gstin = GstinNormalizer::normalize($body['gstIdentificationNumber'] ?? null);
        if (! GstinNormalizer::isValid($gstin)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'GST lookup returned an incomplete registration.',
                errorClassification: 'incomplete_response',
            );
        }

        return new UlipAdapterResult(
            status: UlipResultStatus::Success,
            data: $this->normalizeGstBody($body, $gstin),
        );
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function parseEwaybill01(array $raw, int $httpStatus, string $requestedEwbNo): UlipAdapterResult
    {
        if ($httpStatus < 200 || $httpStatus >= 300) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'E-Way Bill lookup could not be completed.',
                errorClassification: 'http_'.$httpStatus,
            );
        }

        $outerError = $raw['error'] ?? null;
        if (is_string($outerError) && ! in_array(strtolower($outerError), ['false', '0', ''], true)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'E-Way Bill lookup was rejected.',
                errorClassification: 'provider_error',
            );
        }

        $item = $this->firstNestedResult($raw);
        if ($item === null) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'E-Way Bill lookup returned an unexpected response.',
                errorClassification: 'invalid_response',
            );
        }

        $status = strtoupper((string) ($item['responseStatus'] ?? ''));
        $body = is_array($item['response'] ?? null) ? $item['response'] : [];

        if ($status === 'ERROR') {
            $errorCodes = trim((string) ($body['errorCodes'] ?? ''));
            if ($errorCodes === '404') {
                return new UlipAdapterResult(
                    status: UlipResultStatus::NoData,
                    data: null,
                    message: 'No E-Way Bill was found for this number.',
                    errorClassification: 'record_not_found',
                );
            }

            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'E-Way Bill lookup could not be completed.',
                errorClassification: $errorCodes !== '' ? $errorCodes : 'provider_error',
            );
        }

        if ($status !== 'SUCCESS' || $body === []) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'E-Way Bill lookup returned an unexpected response.',
                errorClassification: 'invalid_response',
            );
        }

        $ewbNo = EwbNormalizer::normalize($body['ewbNo'] ?? null);
        if (! EwbNormalizer::isValid($ewbNo)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'E-Way Bill lookup returned an incomplete bill.',
                errorClassification: 'incomplete_response',
            );
        }

        if ($ewbNo !== $requestedEwbNo) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'E-Way Bill lookup returned a different bill number.',
                errorClassification: 'ewb_mismatch',
            );
        }

        return new UlipAdapterResult(
            status: UlipResultStatus::Success,
            data: $this->normalizeEwaybillBody($body, $ewbNo),
        );
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function parseUdyam01(array $raw, int $httpStatus, string $requestedUdyamNo): UlipAdapterResult
    {
        if ($httpStatus < 200 || $httpStatus >= 300) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Udyam lookup could not be completed.',
                errorClassification: 'http_'.$httpStatus,
            );
        }

        $outerError = $raw['error'] ?? null;
        if (is_string($outerError) && ! in_array(strtolower($outerError), ['false', '0', ''], true)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Udyam lookup was rejected.',
                errorClassification: 'provider_error',
            );
        }

        $item = $this->firstNestedResult($raw);
        if ($item === null) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Udyam lookup returned an unexpected response.',
                errorClassification: 'invalid_response',
            );
        }

        $status = strtoupper((string) ($item['responseStatus'] ?? ''));
        if ($status === 'ERROR') {
            $text = $this->nestedProviderText($item);
            if (str_contains($text, 'wrong detail') || str_contains($text, 'not found') || str_contains($text, 'no record')) {
                return new UlipAdapterResult(
                    status: UlipResultStatus::NoData,
                    data: null,
                    message: 'No Udyam registration was found for this number.',
                    errorClassification: 'record_not_found',
                );
            }

            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Udyam lookup could not be completed.',
                errorClassification: 'provider_error',
            );
        }

        $body = is_array($item['response'] ?? null) ? $item['response'] : [];
        if ($status !== 'SUCCESS' || $body === []) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Udyam lookup returned an unexpected response.',
                errorClassification: 'invalid_response',
            );
        }

        $enterprise = $this->firstUdyamEnterprise($body);
        if ($enterprise === null) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Udyam lookup returned an incomplete registration.',
                errorClassification: 'incomplete_response',
            );
        }

        $udyamNo = UdyamNormalizer::normalize($enterprise['UdyamNo'] ?? null);
        if (! UdyamNormalizer::isValid($udyamNo)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Udyam lookup returned an incomplete registration.',
                errorClassification: 'incomplete_response',
            );
        }

        if ($udyamNo !== $requestedUdyamNo) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Udyam lookup returned a different registration number.',
                errorClassification: 'udyam_mismatch',
            );
        }

        return new UlipAdapterResult(
            status: UlipResultStatus::Success,
            data: $this->normalizeUdyamBody($body, $enterprise, $udyamNo),
        );
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>|null
     */
    private function firstUdyamEnterprise(array $body): ?array
    {
        $details = $body['EnterpriseDetails'] ?? null;
        if (! is_array($details) || ! array_is_list($details)) {
            return null;
        }

        $first = $details[0] ?? null;

        return is_array($first) ? $first : null;
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $enterprise
     * @return array<string, mixed>
     */
    private function normalizeUdyamBody(array $body, array $enterprise, string $udyamNo): array
    {
        $normalized = [
            'udyam_no' => $udyamNo,
            'enterprise_name' => GstAddressFormatter::text($enterprise['EnterpriseName'] ?? null),
            'owner_name' => GstAddressFormatter::text($enterprise['OwnerName'] ?? null),
            'organisation_type' => GstAddressFormatter::text($enterprise['OrganisationType'] ?? null),
            'flat_no' => GstAddressFormatter::text($enterprise['FlatNo'] ?? null),
            'building_name' => GstAddressFormatter::text($enterprise['BuildingName'] ?? null),
            'road_street_lane' => GstAddressFormatter::text($enterprise['RoadStreetLane'] ?? null),
            'village_town' => GstAddressFormatter::text($enterprise['VillageTown'] ?? null),
            'block_name' => GstAddressFormatter::text($enterprise['BlockName'] ?? null),
            'city_name' => GstAddressFormatter::text($enterprise['CityName'] ?? null),
            'district_name' => GstAddressFormatter::text($enterprise['DISTRICT_NAME'] ?? null),
            'state' => GstAddressFormatter::text($enterprise['State'] ?? null),
            'pincode' => GstAddressFormatter::text($enterprise['PINCode'] ?? null),
            'email' => GstAddressFormatter::text($enterprise['EmailId'] ?? null),
            'major_activity' => GstAddressFormatter::text($enterprise['MajorActivity'] ?? null),
            'registration_date' => GstAddressFormatter::text($enterprise['RegistrationDate'] ?? null),
            'enterprise_type' => $this->udyamEnterpriseType($body),
        ];
        $normalized['address'] = UdyamAddressFormatter::line($normalized);

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function udyamEnterpriseType(array $body): ?string
    {
        $rows = $body['EType'] ?? null;
        if (! is_array($rows) || ! array_is_list($rows)) {
            return null;
        }

        $latest = null;
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $type = GstAddressFormatter::text($row['EnterpriseTypee'] ?? $row['EnterpriseType'] ?? null);
            if ($type !== null) {
                $latest = $type;
            }
        }

        return $latest;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>|null
     */
    private function firstNestedResult(array $raw): ?array
    {
        $response = $raw['response'] ?? null;
        if (! is_array($response) || ! array_is_list($response)) {
            return null;
        }

        $first = $response[0] ?? null;

        return is_array($first) ? $first : null;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function nestedProviderText(array $item): string
    {
        $message = $item['message'] ?? '';
        if (is_array($message)) {
            $message = $message['text'] ?? '';
        }

        return strtolower(trim((string) $message));
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function normalizeEwaybillBody(array $body, string $ewbNo): array
    {
        $vehicles = [];
        $rawVehicles = $body['VehiclListDetails'] ?? [];
        if (is_array($rawVehicles)) {
            foreach ($rawVehicles as $vehicle) {
                if (! is_array($vehicle)) {
                    continue;
                }

                $vehicles[] = [
                    'vehicle_no' => GstAddressFormatter::text($vehicle['vehicleNo'] ?? null),
                    'entered_date' => GstAddressFormatter::text($vehicle['enteredDate'] ?? null),
                    'trans_mode' => GstAddressFormatter::text($vehicle['transMode'] ?? null),
                ];
            }
        }

        return [
            'ewb_no' => $ewbNo,
            'eway_bill_date' => GstAddressFormatter::text($body['ewayBillDate'] ?? null),
            'valid_upto' => GstAddressFormatter::text($body['validUpto'] ?? null),
            'from_pincode' => GstAddressFormatter::text($body['fromPincode'] ?? null),
            'to_pincode' => GstAddressFormatter::text($body['toPincode'] ?? null),
            'hsn_code' => GstAddressFormatter::text($body['hsnCode'] ?? null),
            'status' => GstAddressFormatter::text($body['status'] ?? null),
            'vehicles' => $vehicles,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function parseSarathi01(array $raw, int $httpStatus, string $requestedDlNumber): UlipAdapterResult
    {
        $failure = $this->sarathiHttpOrProviderFailure($raw, $httpStatus, 'Driving licence lookup');
        if ($failure !== null) {
            return $failure;
        }

        $item = $this->firstNestedResult($raw);
        if ($item === null) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Driving licence lookup returned an unexpected response.',
                errorClassification: 'invalid_response',
            );
        }

        $status = strtoupper((string) ($item['responseStatus'] ?? ''));
        $body = is_array($item['response'] ?? null) ? $item['response'] : [];
        $detail = $this->firstSarathiDetail($body);

        if ($this->sarathi01NotFound($detail, $body)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::NoData,
                data: null,
                message: 'No driving licence was found for these details.',
                errorClassification: 'record_not_found',
            );
        }

        if ($status !== 'SUCCESS' || $detail === null) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Driving licence lookup returned an unexpected response.',
                errorClassification: 'invalid_response',
            );
        }

        $normalized = $this->normalizeSarathi01Detail($detail, $requestedDlNumber);
        if ($normalized === null) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Driving licence lookup returned an incomplete licence.',
                errorClassification: 'incomplete_response',
            );
        }

        if (! DlNumberNormalizer::sameLicence($normalized['dl_number'], $requestedDlNumber)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Driving licence lookup returned a different licence number.',
                errorClassification: 'dl_mismatch',
            );
        }

        return new UlipAdapterResult(
            status: UlipResultStatus::Success,
            data: $normalized,
        );
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function parseSarathi02(array $raw, int $httpStatus, string $requestedDlNumber): UlipAdapterResult
    {
        $failure = $this->sarathiHttpOrProviderFailure($raw, $httpStatus, 'Driving licence lookup');
        if ($failure !== null) {
            return $failure;
        }

        $item = $this->firstNestedResult($raw);
        if ($item === null) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Driving licence lookup returned an unexpected response.',
                errorClassification: 'invalid_response',
            );
        }

        $status = strtoupper((string) ($item['responseStatus'] ?? ''));
        $body = is_array($item['response'] ?? null) ? $item['response'] : [];

        if ($this->sarathi02NotFound($body)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::NoData,
                data: null,
                message: 'No driving licence was found for this number.',
                errorClassification: 'record_not_found',
            );
        }

        $info = is_array($body['DLinformation'] ?? null) ? $body['DLinformation'] : [];
        if ($status !== 'SUCCESS' || $info === []) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Driving licence lookup returned an unexpected response.',
                errorClassification: 'invalid_response',
            );
        }

        $normalized = $this->normalizeSarathi02Body($info, $requestedDlNumber);
        if ($normalized === null) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Driving licence lookup returned a different licence number.',
                errorClassification: 'dl_mismatch',
            );
        }

        return new UlipAdapterResult(
            status: UlipResultStatus::Success,
            data: $normalized,
        );
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function parseTgsarathi01(array $raw, int $httpStatus, string $requestedDlNumber): UlipAdapterResult
    {
        $failure = $this->sarathiHttpOrProviderFailure($raw, $httpStatus, 'Driving licence lookup');
        if ($failure !== null) {
            return $failure;
        }

        $item = $this->firstNestedResult($raw);
        if ($item === null) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Driving licence lookup returned an unexpected response.',
                errorClassification: 'invalid_response',
            );
        }

        $status = strtoupper((string) ($item['responseStatus'] ?? ''));
        $parsed = TgsarathiXml::parse($item['response'] ?? null);
        if ($parsed === null) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Driving licence lookup returned an unexpected response.',
                errorClassification: 'invalid_response',
            );
        }

        if ($parsed['not_found']) {
            return new UlipAdapterResult(
                status: UlipResultStatus::NoData,
                data: null,
                message: 'No driving licence was found for this number.',
                errorClassification: 'record_not_found',
            );
        }

        if ($status !== 'SUCCESS') {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Driving licence lookup returned an unexpected response.',
                errorClassification: 'invalid_response',
            );
        }

        $normalized = $this->normalizeTgsarathiBody($parsed['data'], $requestedDlNumber);
        if ($normalized === null) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Driving licence lookup returned an incomplete licence.',
                errorClassification: 'incomplete_response',
            );
        }

        if (! DlNumberNormalizer::sameLicence($normalized['dl_number'], $requestedDlNumber)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Driving licence lookup returned a different licence number.',
                errorClassification: 'dl_mismatch',
            );
        }

        return new UlipAdapterResult(
            status: UlipResultStatus::Success,
            data: $normalized,
        );
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function sarathiHttpOrProviderFailure(array $raw, int $httpStatus, string $label): ?UlipAdapterResult
    {
        if ($httpStatus < 200 || $httpStatus >= 300) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: $label.' could not be completed.',
                errorClassification: 'http_'.$httpStatus,
            );
        }

        $outerError = $raw['error'] ?? null;
        if (is_string($outerError) && ! in_array(strtolower($outerError), ['false', '0', ''], true)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: $label.' was rejected.',
                errorClassification: 'provider_error',
            );
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>|null
     */
    private function firstSarathiDetail(array $body): ?array
    {
        $details = $body['dldetobj'] ?? null;
        if (! is_array($details) || ! array_is_list($details)) {
            return null;
        }

        $first = $details[0] ?? null;

        return is_array($first) ? $first : null;
    }

    /**
     * @param  array<string, mixed>|null  $detail
     * @param  array<string, mixed>  $body
     */
    private function sarathi01NotFound(?array $detail, array $body): bool
    {
        if ($detail === null) {
            $message = strtolower((string) ($body['erormsg'] ?? $body['errormessage'] ?? ''));

            return str_contains($message, 'no details');
        }

        $errorCode = $detail['errorcd'] ?? $detail['errorcode'] ?? null;
        $message = strtolower((string) ($detail['erormsg'] ?? $detail['errormessage'] ?? ''));

        return (string) $errorCode === '-1'
            || str_contains($message, 'no details')
            || (($detail['dlobj'] ?? null) === null && ($detail['bioObj'] ?? null) === null && $message !== '');
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function sarathi02NotFound(array $body): bool
    {
        $errorCode = $body['errorcode'] ?? $body['errorcd'] ?? null;
        $message = strtolower((string) ($body['errormessage'] ?? $body['erormsg'] ?? ''));

        return (string) $errorCode === '-1' || str_contains($message, 'details not found');
    }

    /**
     * @param  array<string, mixed>  $detail
     * @return array<string, mixed>|null
     */
    private function normalizeSarathi01Detail(array $detail, string $requestedDlNumber): ?array
    {
        $dl = is_array($detail['dlobj'] ?? null) ? $detail['dlobj'] : [];
        $bio = is_array($detail['bioObj'] ?? null) ? $detail['bioObj'] : [];
        $dlNumber = DlNumberNormalizer::compact($dl['dlLicno'] ?? $requestedDlNumber);
        if ($dlNumber === null) {
            return null;
        }

        return [
            'dl_number' => $dlNumber,
            'holder_name' => GstAddressFormatter::text($bio['bioFullName'] ?? null),
            'dob' => GstAddressFormatter::text($bio['bioDob'] ?? null),
            'status' => GstAddressFormatter::text($dl['dlStatus'] ?? null),
            'non_transport_valid_to' => GstAddressFormatter::text($dl['dlNtValdtoDt'] ?? null),
            'transport_valid_to' => GstAddressFormatter::text($dl['dlTrValdtoDt'] ?? null),
            'vehicle_classes' => $this->sarathi01VehicleClasses($detail['dlcovs'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $info
     * @return array<string, mixed>|null
     */
    private function normalizeSarathi02Body(array $info, string $requestedDlNumber): ?array
    {
        $returned = DlNumberNormalizer::compact(
            $info['DLNumber'] ?? $info['dlnumber'] ?? $info['DL_No'] ?? $info['dlNo'] ?? null,
        );
        if ($returned !== null && ! DlNumberNormalizer::sameLicence($returned, $requestedDlNumber)) {
            return null;
        }

        return [
            'dl_number' => $returned ?? DlNumberNormalizer::compact($requestedDlNumber),
            'holder_name' => GstAddressFormatter::text($info['DL_Holder_FullName'] ?? null),
            'dob' => null,
            'status' => GstAddressFormatter::text($info['DL_status'] ?? null),
            'non_transport_valid_to' => GstAddressFormatter::text($info['NonTransportValidityTodate'] ?? null),
            'transport_valid_to' => GstAddressFormatter::text($info['TransportValidityTodate'] ?? null),
            'vehicle_classes' => $this->sarathi02VehicleClasses($info['Classofcovs'] ?? null),
        ];
    }

    /**
     * @param  array<string, string>  $data
     * @return array<string, mixed>|null
     */
    private function normalizeTgsarathiBody(array $data, string $requestedDlNumber): ?array
    {
        $dlNumber = DlNumberNormalizer::compact($data['DLNumber'] ?? $requestedDlNumber);
        if ($dlNumber === null) {
            return null;
        }

        return [
            'dl_number' => $dlNumber,
            'holder_name' => UlipMaskedValue::unmasked($data['FullName'] ?? null),
            'dob' => UlipMaskedValue::unmasked($data['DateOfBirth'] ?? null),
            'mobile' => UlipMaskedValue::unmasked($data['MobileNumber'] ?? null),
            'address' => $this->firstUnmaskedTgsarathi($data, 'PermanentAddress', 'TemporaryAddress'),
            'state_name' => UlipMaskedValue::unmasked($data['StateName'] ?? null),
            'state_code' => UlipMaskedValue::unmasked($data['StateCode'] ?? null),
            'city_name' => $this->firstUnmaskedTgsarathi($data, 'PermanentDistrictName', 'TemporaryDistictName'),
            'status' => GstAddressFormatter::text($data['DLStatus'] ?? null),
            'non_transport_valid_to' => GstAddressFormatter::text($data['DLNonTransportValidityToDate'] ?? null),
            'transport_valid_to' => GstAddressFormatter::text($data['DLTransportValidityToDate'] ?? null),
            'vehicle_classes' => $this->tgsarathiVehicleClasses(
                $data['DLCovcode'] ?? null,
                $data['covDescription'] ?? null,
            ),
        ];
    }

    /**
     * @param  array<string, string>  $data
     */
    private function firstUnmaskedTgsarathi(array $data, string ...$keys): ?string
    {
        foreach ($keys as $key) {
            $value = UlipMaskedValue::unmasked($data[$key] ?? null);
            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @return list<array{code: string|null, description: string|null}>
     */
    private function tgsarathiVehicleClasses(mixed $codes, mixed $descriptions): array
    {
        $codeParts = $this->splitTgsarathiList($codes);
        $descriptionParts = $this->splitTgsarathiList($descriptions);
        $count = max(count($codeParts), count($descriptionParts));
        $classes = [];

        for ($index = 0; $index < $count; $index++) {
            $code = $codeParts[$index] ?? null;
            $description = $descriptionParts[$index] ?? null;
            if ($code === null && $description === null) {
                continue;
            }

            $classes[] = [
                'code' => $code,
                'description' => $description,
            ];
        }

        return $classes;
    }

    /**
     * @return list<string>
     */
    private function splitTgsarathiList(mixed $value): array
    {
        $text = GstAddressFormatter::text($value);
        if ($text === null) {
            return [];
        }

        $parts = [];
        foreach (explode(',', $text) as $part) {
            $normalized = GstAddressFormatter::text($part);
            if ($normalized !== null) {
                $parts[] = $normalized;
            }
        }

        return $parts;
    }

    /**
     * @return list<array{code: string|null, description: string|null}>
     */
    private function sarathi01VehicleClasses(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $classes = [];
        foreach ($raw as $class) {
            if (! is_array($class)) {
                continue;
            }

            $classes[] = [
                'code' => GstAddressFormatter::text($class['covabbrv'] ?? $class['dcCovcd'] ?? null),
                'description' => GstAddressFormatter::text($class['covdesc'] ?? $class['veShortdesc'] ?? null),
            ];
        }

        return $classes;
    }

    /**
     * @return list<array{code: string|null, description: string|null}>
     */
    private function sarathi02VehicleClasses(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $classes = [];
        foreach ($raw as $class) {
            if (! is_array($class)) {
                continue;
            }

            $code = $class['CovCode'] ?? null;
            $classes[] = [
                'code' => is_int($code) || is_numeric($code) ? (string) $code : GstAddressFormatter::text($code),
                'description' => GstAddressFormatter::text($class['CovDiscription'] ?? $class['CovDescription'] ?? null),
            ];
        }

        return $classes;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function normalizeGstBody(array $body, string $gstin): array
    {
        $principal = is_array($body['principalPlaceOfBusinessFields'] ?? null)
            ? $body['principalPlaceOfBusinessFields']
            : [];
        $principalAddress = is_array($principal['principalPlaceOfBusinessAddress'] ?? null)
            ? $principal['principalPlaceOfBusinessAddress']
            : [];

        $additional = [];
        $extra = $body['additionalPlaceOfBusinessFields'] ?? [];
        if (is_array($extra)) {
            foreach ($extra as $place) {
                if (! is_array($place)) {
                    continue;
                }
                $address = is_array($place['additionalPlaceOfBusinessAddress'] ?? null)
                    ? $place['additionalPlaceOfBusinessAddress']
                    : [];
                $normalized = $this->gstPlace($address, GstAddressFormatter::text($place['natureOfAdditionalPlaceOfBusiness'] ?? null));
                if ($normalized['line'] !== '') {
                    $additional[] = $normalized;
                }
            }
        }

        $activities = [];
        $rawActivities = $body['natureOfBusinessActivity'] ?? [];
        if (is_array($rawActivities)) {
            foreach ($rawActivities as $activity) {
                $text = GstAddressFormatter::text($activity);
                if ($text !== null) {
                    $activities[] = $text;
                }
            }
        }

        return [
            'gstin' => $gstin,
            'legal_name' => GstAddressFormatter::text($body['legalNameOfBusiness'] ?? null),
            'trade_name' => GstAddressFormatter::text($body['tradeName'] ?? null),
            'registration_status' => GstAddressFormatter::text($body['gstinStatus'] ?? null),
            'taxpayer_type' => GstAddressFormatter::text($body['taxpayerType'] ?? null),
            'constitution' => GstAddressFormatter::text($body['constitutionOfBusiness'] ?? null),
            'date_of_registration' => GstAddressFormatter::text($body['dateOfRegistration'] ?? null),
            'date_of_cancellation' => GstAddressFormatter::text($body['dateOfCancellation'] ?? null),
            'last_updated_date' => GstAddressFormatter::text($body['lastUpdatedDate'] ?? null),
            'nature_of_business' => $activities,
            'principal' => $this->gstPlace(
                $principalAddress,
                GstAddressFormatter::text($principal['natureOfPrincipalPlaceOfBusiness'] ?? null),
            ),
            'additional' => $additional,
            'jurisdictions' => [
                'center' => GstAddressFormatter::text($body['centerJurisdiction'] ?? null),
                'center_code' => GstAddressFormatter::text($body['centerJurisdictionCode'] ?? null),
                'state' => GstAddressFormatter::text($body['stateJurisdiction'] ?? null),
                'state_code' => GstAddressFormatter::text($body['stateJurisdictionCode'] ?? null),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $address
     * @return array<string, string|null>
     */
    private function gstPlace(array $address, ?string $nature): array
    {
        return [
            'nature' => $nature,
            'building_number' => GstAddressFormatter::text($address['buildingNumber'] ?? null),
            'building_name' => GstAddressFormatter::text($address['buildingName'] ?? null),
            'floor_number' => GstAddressFormatter::text($address['floorNumber'] ?? null),
            'street' => GstAddressFormatter::text($address['streetName'] ?? null),
            'location' => GstAddressFormatter::text($address['location'] ?? null),
            'city' => GstAddressFormatter::text($address['city'] ?? null),
            'district' => GstAddressFormatter::text($address['districtName'] ?? null),
            'state_name' => GstAddressFormatter::text($address['stateName'] ?? null),
            'pincode' => GstAddressFormatter::text($address['pincode'] ?? null),
            'line' => GstAddressFormatter::line($address),
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function parseEchallan01(array $raw, int $httpStatus, string $requestedVehicle): UlipAdapterResult
    {
        if ($httpStatus < 200 || $httpStatus >= 300) {
            $providerMessage = is_string($raw['message'] ?? null) && trim((string) $raw['message']) !== ''
                ? trim((string) $raw['message'])
                : 'E-Challan lookup could not be completed.';

            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: $httpStatus === 400 ? $providerMessage : 'E-Challan lookup could not be completed.',
                errorClassification: $httpStatus === 400 ? 'invalid_vehicle_format' : 'http_'.$httpStatus,
            );
        }

        $outerError = $raw['error'] ?? null;
        if (is_string($outerError) && ! in_array(strtolower($outerError), ['false', '0', ''], true)) {
            $providerMessage = is_string($raw['message'] ?? null) && trim((string) $raw['message']) !== ''
                ? trim((string) $raw['message'])
                : 'E-Challan lookup was rejected.';

            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: $providerMessage,
                errorClassification: ((string) ($raw['code'] ?? '')) === '400' ? 'invalid_vehicle_format' : 'provider_error',
            );
        }

        $item = EchallanResponseSupport::firstGatewayItem($raw) ?? [];
        $body = EchallanResponseSupport::unwrapBody($raw);
        $status = strtoupper((string) ($item['responseStatus'] ?? ''));

        if (EchallanResponseSupport::isNoDataEnvelope($raw, $body)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::NoData,
                data: null,
                message: 'No e-Challan records were found for this vehicle.',
                errorClassification: 'no_records_found',
            );
        }

        if ($status === 'ERROR' || $status === 'FAILED' || $status === 'FAILURE') {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'E-Challan lookup could not be completed.',
                errorClassification: 'provider_error',
            );
        }

        if ($body === null || ! EchallanResponseSupport::looksLikeChallanPayload($body)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'E-Challan lookup returned an unexpected response.',
                errorClassification: 'invalid_response',
            );
        }

        if ($status !== '' && $status !== 'SUCCESS') {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'E-Challan lookup returned an unexpected response.',
                errorClassification: 'invalid_response',
            );
        }

        return new UlipAdapterResult(
            status: UlipResultStatus::Success,
            data: EchallanResponseSupport::normalize($body, $requestedVehicle),
        );
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function parseVahan04(array $raw, int $httpStatus, string $requestedVehicle): UlipAdapterResult
    {
        if ($httpStatus < 200 || $httpStatus >= 300) {
            $providerMessage = is_string($raw['message'] ?? null) && trim((string) $raw['message']) !== ''
                ? trim((string) $raw['message'])
                : 'VAHAN lookup could not be completed.';
            $invalidFormat = $httpStatus === 400
                || str_starts_with((string) ($raw['code'] ?? ''), '400');

            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: $invalidFormat ? $providerMessage : 'VAHAN lookup could not be completed.',
                errorClassification: $invalidFormat ? 'invalid_vehicle_format' : 'http_'.$httpStatus,
            );
        }

        $outerError = $raw['error'] ?? null;
        if (is_string($outerError) && ! in_array(strtolower($outerError), ['false', '0', ''], true)) {
            $providerMessage = is_string($raw['message'] ?? null) && trim((string) $raw['message']) !== ''
                ? trim((string) $raw['message'])
                : 'VAHAN lookup was rejected.';
            $code = (string) ($raw['code'] ?? '');

            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: $providerMessage,
                errorClassification: str_starts_with($code, '400') ? 'invalid_vehicle_format' : 'provider_error',
            );
        }

        $item = VahanResponseSupport::firstGatewayItem($raw) ?? [];
        $body = VahanResponseSupport::unwrapBody($raw);
        $status = strtoupper((string) ($item['responseStatus'] ?? ''));
        $xmlPayload = is_string($item['response'] ?? null) ? (string) $item['response'] : '';

        if ($xmlPayload !== '' && str_starts_with(ltrim($xmlPayload), '<')) {
            $tgBody = TgvahanResponseSupport::unwrapBody($raw);
            if (TgvahanResponseSupport::isNoDataEnvelope($raw, $tgBody)) {
                return new UlipAdapterResult(
                    status: UlipResultStatus::NoData,
                    data: null,
                    message: 'No VAHAN vehicle details were found for this vehicle number.',
                    errorClassification: 'no_data_found',
                );
            }

            if (is_array($tgBody) && VahanVehicleNumber::normalize($tgBody['Regn_No'] ?? '') !== '') {
                $body = self::vahanBodyFromTgvahanXml($tgBody);
            }
        }

        if (VahanResponseSupport::isNoDataEnvelope($raw, $body)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::NoData,
                data: null,
                message: 'No VAHAN vehicle details were found for this vehicle number.',
                errorClassification: 'no_data_found',
            );
        }

        if ($status === 'ERROR' || $status === 'FAILED' || $status === 'FAILURE') {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'VAHAN lookup could not be completed.',
                errorClassification: 'provider_error',
            );
        }

        if ($body === null || ! VahanResponseSupport::looksLikeRcPayload($body)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'VAHAN lookup returned an unexpected response.',
                errorClassification: 'invalid_response',
            );
        }

        if ($status !== '' && $status !== 'SUCCESS') {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'VAHAN lookup returned an unexpected response.',
                errorClassification: 'invalid_response',
            );
        }

        $normalized = VahanResponseSupport::normalize($body, $requestedVehicle);
        $returned = VahanVehicleNumber::normalize($normalized['vehicle_number'] ?? '');
        if ($returned !== '' && $returned !== $requestedVehicle) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'VAHAN lookup could not be completed.',
                errorClassification: 'vehicle_mismatch',
            );
        }

        return new UlipAdapterResult(
            status: UlipResultStatus::Success,
            data: $normalized,
        );
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function parseVahan05(array $raw, int $httpStatus): UlipAdapterResult
    {
        if ($httpStatus < 200 || $httpStatus >= 300) {
            $providerMessage = is_string($raw['message'] ?? null) && trim((string) $raw['message']) !== ''
                ? trim((string) $raw['message'])
                : 'VAHAN lookup could not be completed.';
            $invalidFormat = $httpStatus === 400
                || str_starts_with((string) ($raw['code'] ?? ''), '400');

            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: $invalidFormat ? $providerMessage : 'VAHAN lookup could not be completed.',
                errorClassification: $invalidFormat ? 'invalid_chassis_engine_format' : 'http_'.$httpStatus,
            );
        }

        $outerError = $raw['error'] ?? null;
        if (is_string($outerError) && ! in_array(strtolower($outerError), ['false', '0', ''], true)) {
            $providerMessage = is_string($raw['message'] ?? null) && trim((string) $raw['message']) !== ''
                ? trim((string) $raw['message'])
                : 'VAHAN lookup was rejected.';
            $code = (string) ($raw['code'] ?? '');

            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: $providerMessage,
                errorClassification: str_starts_with($code, '400') ? 'invalid_chassis_engine_format' : 'provider_error',
            );
        }

        $item = VahanResponseSupport::firstGatewayItem($raw) ?? [];
        $body = VahanResponseSupport::unwrapBody($raw);
        $status = strtoupper((string) ($item['responseStatus'] ?? ''));

        if (VahanResponseSupport::isNoDataEnvelope($raw, $body)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::NoData,
                data: null,
                message: 'No VAHAN vehicle details were found for this chassis and engine number.',
                errorClassification: 'no_data_found',
            );
        }

        if ($status === 'ERROR' || $status === 'FAILED' || $status === 'FAILURE') {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'VAHAN lookup could not be completed.',
                errorClassification: 'provider_error',
            );
        }

        if ($body === null || ! VahanResponseSupport::looksLikeRcPayload($body)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'VAHAN lookup returned an unexpected response.',
                errorClassification: 'invalid_response',
            );
        }

        if ($status !== '' && $status !== 'SUCCESS') {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'VAHAN lookup returned an unexpected response.',
                errorClassification: 'invalid_response',
            );
        }

        return new UlipAdapterResult(
            status: UlipResultStatus::Success,
            data: VahanResponseSupport::normalize($body, ''),
        );
    }

    /**
     * @param  array<string, string|null>  $tgBody
     * @return array<string, string|null>
     */
    private function vahanBodyFromTgvahanXml(array $tgBody): array
    {
        $registrationDate = TgvahanResponseSupport::toIsoDate($tgBody['RegistrationDate'] ?? null);
        $manufactureYear = TgvahanResponseSupport::manufactureYear($tgBody['Make_Yr'] ?? null);

        return [
            'rcRegnNo' => $tgBody['Regn_No'] ?? null,
            'rcRegnDt' => $registrationDate,
            'rcVhClassDesc' => $tgBody['Vehicle_Classdesc'] ?? null,
            'rcMakerDesc' => $tgBody['Maker_Name'] ?? null,
            'rcMakerModel' => $tgBody['Model_Desc'] ?? null,
            'rcManuMonthYr' => $manufactureYear !== null ? (string) $manufactureYear : null,
            'rcInsurancePolicyNo' => $tgBody['Insurance_No'] ?? null,
            'rcInsuranceComp' => $tgBody['Insurance_CmpyName'] ?? null,
            'rcInsuranceUpto' => TgvahanResponseSupport::toIsoDate($tgBody['Insurance_Validity'] ?? null),
            'rcFitUpto' => TgvahanResponseSupport::toIsoDate($tgBody['FC_Validity'] ?? null),
            'rcPuccUpto' => TgvahanResponseSupport::toIsoDate($tgBody['PUCCVALIDTO'] ?? null),
            'rcTaxUpto' => TgvahanResponseSupport::toIsoDate($tgBody['Tax_Validity'] ?? null),
            'rcRegisteredAt' => $tgBody['IssuePlace'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function parseTgvahan01(array $raw, int $httpStatus, string $requestedVehicle): UlipAdapterResult
    {
        if ($httpStatus < 200 || $httpStatus >= 300) {
            $providerMessage = is_string($raw['message'] ?? null) && trim((string) $raw['message']) !== ''
                ? trim((string) $raw['message'])
                : 'Telangana VAHAN lookup could not be completed.';
            $invalidJson = $httpStatus === 400
                || str_starts_with((string) ($raw['code'] ?? ''), '400');

            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: $this->tgvahanHttpFailureMessage($httpStatus, $invalidJson, $providerMessage),
                errorClassification: $invalidJson ? 'invalid_json' : 'http_'.$httpStatus,
            );
        }

        $outerError = $raw['error'] ?? null;
        if (is_string($outerError) && ! in_array(strtolower($outerError), ['false', '0', ''], true)) {
            $providerMessage = is_string($raw['message'] ?? null) && trim((string) $raw['message']) !== ''
                ? trim((string) $raw['message'])
                : 'Telangana VAHAN lookup was rejected.';
            $code = (string) ($raw['code'] ?? '');

            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: $providerMessage,
                errorClassification: str_starts_with($code, '400') ? 'invalid_vehicle_format' : 'provider_error',
            );
        }

        $item = TgvahanResponseSupport::firstGatewayItem($raw) ?? [];
        $body = TgvahanResponseSupport::unwrapBody($raw);
        $status = strtoupper((string) ($item['responseStatus'] ?? ''));

        if (TgvahanResponseSupport::isNoDataEnvelope($raw, $body)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::NoData,
                data: null,
                message: 'No Telangana VAHAN vehicle details were found for this vehicle number.',
                errorClassification: 'no_data_found',
            );
        }

        if ($status === 'ERROR' || $status === 'FAILED' || $status === 'FAILURE') {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Telangana VAHAN lookup could not be completed.',
                errorClassification: 'provider_error',
            );
        }

        if ($body === null || VahanVehicleNumber::normalize($body['Regn_No'] ?? '') === '') {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Telangana VAHAN lookup could not be completed.',
                errorClassification: 'invalid_response',
            );
        }

        if ($status !== '' && $status !== 'SUCCESS') {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Telangana VAHAN lookup could not be completed.',
                errorClassification: 'invalid_response',
            );
        }

        $normalized = TgvahanResponseSupport::normalize($body, $requestedVehicle);
        $returned = VahanVehicleNumber::normalize($normalized['vehicle_number'] ?? '');
        if ($returned !== '' && $returned !== $requestedVehicle) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'Telangana VAHAN lookup could not be completed.',
                errorClassification: 'vehicle_mismatch',
            );
        }

        return new UlipAdapterResult(
            status: UlipResultStatus::Success,
            data: $normalized,
        );
    }

    private function tgvahanHttpFailureMessage(int $httpStatus, bool $invalidJson, string $providerMessage): string
    {
        if ($invalidJson) {
            return $providerMessage !== '' ? $providerMessage : 'Telangana VAHAN rejected the request because the JSON was invalid.';
        }

        return match ($httpStatus) {
            500 => 'Telangana VAHAN service encountered an internal server error.',
            502 => 'Telangana VAHAN server is not responding.',
            default => 'Telangana VAHAN lookup could not be completed.',
        };
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{vehicle_number: string}
     */
    private function validateFastag01(array $input): array
    {
        $vehicleNumber = FastagIdentifier::normalize($input['vehiclenumber'] ?? $input['vehicle_number'] ?? '');
        if (! FastagIdentifier::isValidVehicle($vehicleNumber)) {
            throw new InvalidArgumentException('Enter a vehicle number using 5 to 11 or 17 to 20 letters or digits.');
        }

        return ['vehicle_number' => $vehicleNumber];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{vehicle_number: string}|array{tag_id: string}
     */
    private function validateFastag02(array $input): array
    {
        $vehicleNumber = FastagIdentifier::normalize($input['vehiclenumber'] ?? $input['vehicle_number'] ?? '');
        $tagId = FastagIdentifier::normalize($input['tagid'] ?? $input['tag_id'] ?? '');

        if (($vehicleNumber === '') === ($tagId === '')) {
            throw new InvalidArgumentException('Provide either a vehicle number or a FASTag ID.');
        }

        if ($tagId !== '') {
            if (! FastagIdentifier::isValidTag($tagId)) {
                throw new InvalidArgumentException('Enter a FASTag ID using up to 25 letters or digits.');
            }

            return ['tag_id' => $tagId];
        }

        return $this->validateFastag01(['vehiclenumber' => $vehicleNumber]);
    }

    /**
     * Unwrap the shared FASTAG envelope. Returns the nested vehicle payload or a failure result.
     *
     * @param  array<string, mixed>  $raw
     * @return array{body: array<string, mixed>, vehicle: array<string, mixed>}|UlipAdapterResult
     */
    private function fastagEnvelope(array $raw, int $httpStatus, string $notFoundCode, string $notFoundMessage): array|UlipAdapterResult
    {
        $failure = $this->sarathiHttpOrProviderFailure($raw, $httpStatus, 'FASTag lookup');
        if ($failure !== null) {
            return $failure;
        }

        $item = $this->firstNestedResult($raw);
        if ($item === null) {
            return $this->providerFailure('FASTag lookup returned an unexpected response.', 'invalid_response');
        }

        $body = $item['response'] ?? null;
        if (strtoupper((string) ($item['responseStatus'] ?? '')) !== 'SUCCESS' || ! is_array($body)) {
            return $this->providerFailure('FASTag lookup could not be completed.', 'provider_error');
        }

        $vehicle = is_array($body['vehicle'] ?? null) ? $body['vehicle'] : [];
        $result = strtoupper((string) ($body['result'] ?? ''));
        $responseCode = (string) ($body['respCode'] ?? '');
        $errorCode = (string) ($vehicle['errCode'] ?? '');

        if ($result !== 'SUCCESS' || $responseCode !== '000' || $errorCode !== '000') {
            if ($errorCode === $notFoundCode || $responseCode === $notFoundCode) {
                return new UlipAdapterResult(
                    status: UlipResultStatus::NoData,
                    data: null,
                    message: $notFoundMessage,
                    errorClassification: 'record_not_found',
                );
            }

            return $this->providerFailure('FASTag lookup could not be completed.', 'provider_error');
        }

        return ['body' => $body, 'vehicle' => $vehicle];
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function parseFastag01(array $raw, int $httpStatus, string $requestedVehicle): UlipAdapterResult
    {
        $envelope = $this->fastagEnvelope(
            $raw,
            $httpStatus,
            '740',
            'No FASTag transactions were found for this vehicle.',
        );
        if ($envelope instanceof UlipAdapterResult) {
            return $envelope;
        }

        $list = $envelope['vehicle']['vehltxnList'] ?? null;
        if (! is_array($list)) {
            return $this->providerFailure('FASTag lookup returned an unexpected response.', 'invalid_response');
        }

        $rows = $this->listOfRows($list['txn'] ?? []);
        $transactions = [];
        $skipped = 0;
        foreach ($rows as $row) {
            $transaction = $this->normalizeFastagTransaction($row, $requestedVehicle);
            if ($transaction === null) {
                $skipped++;

                continue;
            }
            $transactions[$transaction['seq_no']] = $transaction;
        }

        $inMessage = $this->optionalCount($list['totalTagsInMsg'] ?? null);
        $inResponse = $this->optionalCount($list['totalTagsInresponse'] ?? null);
        $messageNumber = $this->optionalCount($list['msgNum'] ?? null);
        $totalMessages = $this->optionalCount($list['totalMsg'] ?? null);

        $isComplete = $skipped === 0
            && ($totalMessages === null || $totalMessages <= 1)
            && ($messageNumber === null || $totalMessages === null || $messageNumber === $totalMessages)
            && ($inMessage === null || $inMessage === count($rows))
            && ($inResponse === null || $inResponse === count($rows));

        return new UlipAdapterResult(
            status: UlipResultStatus::Success,
            data: [
                'vehicle_number' => $requestedVehicle,
                'is_complete' => $isComplete,
                'transactions' => array_values($transactions),
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function normalizeFastagTransaction(array $row, string $requestedVehicle): ?array
    {
        $sequence = $this->scalarText($row['seqNo'] ?? null, 128);
        $plazaName = $this->scalarText($row['tollPlazaName'] ?? null, 255);
        $crossedAt = $this->fastagTimestamp($row['readerReadTime'] ?? null);
        if ($sequence === null || $plazaName === null || $crossedAt === null) {
            return null;
        }

        $registration = FastagIdentifier::normalize($row['vehicleRegNo'] ?? '');
        if ($registration !== '' && $registration !== $requestedVehicle && strlen($requestedVehicle) <= 11) {
            return null;
        }

        $geocode = $this->scalarText($row['tollPlazaGeocode'] ?? null, 64);
        [$latitude, $longitude] = $this->fastagCoordinates($geocode);

        return [
            'seq_no' => $sequence,
            'crossed_at' => $crossedAt->utc()->toIso8601String(),
            'lane_direction' => $this->scalarText($row['laneDirection'] ?? null, 16),
            'toll_plaza_geocode' => $geocode,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'toll_plaza_name' => $plazaName,
            'vehicle_type' => $this->scalarText($row['vehicleType'] ?? null, 32),
            'vehicle_reg_no' => $registration !== '' ? $registration : $requestedVehicle,
        ];
    }

    /**
     * NETC reader timestamps carry no offset and are Indian Standard Time.
     * An explicit offset, when present, is honoured as given.
     */
    private function fastagTimestamp(mixed $value): ?CarbonImmutable
    {
        $text = $this->scalarText($value, 40);
        if ($text === null || preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?(Z|[+-]\d{2}:?\d{2})?$/', $text, $matches) !== 1) {
            return null;
        }

        try {
            return isset($matches[1])
                ? CarbonImmutable::parse($text)
                : CarbonImmutable::parse($text, 'Asia/Kolkata');
        } catch (InvalidFormatException) {
            return null;
        }
    }

    /**
     * @return array{0: float|null, 1: float|null}
     */
    private function fastagCoordinates(?string $geocode): array
    {
        $parts = $geocode === null ? [] : explode(',', $geocode);
        if (count($parts) !== 2) {
            return [null, null];
        }

        return [$this->coordinate($parts[0], 90), $this->coordinate($parts[1], 180)];
    }

    private function coordinate(mixed $value, int $limit): ?float
    {
        $value = is_string($value) ? trim($value) : $value;
        if (! is_numeric($value) || abs((float) $value) > $limit) {
            return null;
        }

        return round((float) $value, 6);
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>  $validated
     */
    private function parseFastag02(array $raw, int $httpStatus, array $validated): UlipAdapterResult
    {
        $envelope = $this->fastagEnvelope(
            $raw,
            $httpStatus,
            '239',
            'No FASTag details were found.',
        );
        if ($envelope instanceof UlipAdapterResult) {
            return $envelope;
        }

        $details = $envelope['vehicle']['vehicledetails'] ?? null;
        if (! is_array($details)) {
            return $this->providerFailure('FASTag lookup returned an unexpected response.', 'invalid_response');
        }

        $requestedVehicle = (string) ($validated['vehicle_number'] ?? '');
        $requestedTag = (string) ($validated['tag_id'] ?? '');
        $tags = [];
        foreach ($this->listOfRows($details) as $entry) {
            $fields = [];
            foreach ($this->listOfRows($entry['detail'] ?? []) as $field) {
                $name = strtoupper((string) ($field['name'] ?? ''));
                if ($name !== '') {
                    $fields[$name] = $field['value'] ?? null;
                }
            }

            $tagId = FastagIdentifier::normalize($fields['TAGID'] ?? '');
            $registration = FastagIdentifier::normalize($fields['REGNUMBER'] ?? '');
            if (! FastagIdentifier::isValidTag($tagId)) {
                continue;
            }
            if ($requestedTag !== '' && $tagId !== $requestedTag) {
                continue;
            }
            if ($requestedVehicle !== '' && $registration !== '' && $registration !== $requestedVehicle) {
                continue;
            }

            $commercial = strtoupper((string) ($fields['COMVEHICLE'] ?? ''));
            $tags[$tagId] = [
                'tag_id' => $tagId,
                'registration_number' => $registration !== '' ? $registration : $requestedVehicle,
                'vehicle_class' => $this->scalarText($fields['VEHICLECLASS'] ?? null, 32),
                'tag_status' => $this->scalarText($fields['TAGSTATUS'] ?? null, 16),
                'exception_code' => $this->scalarText($fields['EXCCODE'] ?? null, 16),
                'bank_id' => $this->scalarText($fields['BANKID'] ?? null, 32),
                'issued_on' => $this->calendarDate($fields['ISSUEDATE'] ?? null, 'Y-m-d'),
                'is_commercial' => match ($commercial) {
                    'T' => true,
                    'F' => false,
                    default => null,
                },
            ];
        }

        if ($tags === []) {
            return new UlipAdapterResult(
                status: UlipResultStatus::NoData,
                data: null,
                message: 'No FASTag details were found.',
                errorClassification: 'record_not_found',
            );
        }

        return new UlipAdapterResult(
            status: UlipResultStatus::Success,
            data: ['tags' => array_values($tags)],
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{toll_field: string, toll_search: string}
     */
    private function validateToll01(array $input): array
    {
        $provided = [];
        foreach (['tollCode', 'tollName', 'stateName'] as $field) {
            $value = $input[$field] ?? '';
            $value = is_scalar($value) ? trim((string) $value) : '';
            if ($value !== '') {
                $provided[$field] = $value;
            }
        }

        if (count($provided) !== 1) {
            throw new InvalidArgumentException('Provide exactly one of toll code, toll name or state name.');
        }

        $field = (string) array_key_first($provided);
        $value = (string) reset($provided);
        $pattern = $field === 'tollCode' ? '/^\d{1,7}$/' : '/^[A-Za-z0-9@#$%^&*()_+!.,":;?\-\s]{1,200}$/';
        if (preg_match($pattern, $value) !== 1) {
            throw new InvalidArgumentException($field === 'tollCode'
                ? 'Enter a toll code using up to 7 digits.'
                : 'Enter a valid toll or state name.');
        }

        return ['toll_field' => $field, 'toll_search' => $value];
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function parseToll01(array $raw, int $httpStatus): UlipAdapterResult
    {
        $failure = $this->sarathiHttpOrProviderFailure($raw, $httpStatus, 'Toll rate lookup');
        if ($failure !== null) {
            return $failure;
        }

        $item = $this->firstNestedResult($raw);
        if ($item === null) {
            return $this->providerFailure('Toll rate lookup returned an unexpected response.', 'invalid_response');
        }

        $body = $item['response'] ?? null;
        $status = strtoupper((string) ($item['responseStatus'] ?? ''));
        if ($status !== 'SUCCESS' || ! is_array($body)) {
            $text = strtolower((is_string($body) ? $body : '').' '.$this->nestedProviderText($item));
            if (preg_match('/no (data|record|result)|not found/', $text) === 1) {
                return $this->tollNotFound();
            }

            return $this->providerFailure('Toll rate lookup could not be completed.', 'provider_error');
        }

        $plazas = [];
        foreach ($this->listOfRows($body) as $row) {
            $plaza = $this->normalizeTollPlaza($row);
            if ($plaza !== null) {
                $plazas[$plaza['toll_code']] = $plaza;
            }
        }

        if ($plazas === []) {
            return $this->tollNotFound();
        }

        return new UlipAdapterResult(
            status: UlipResultStatus::Success,
            data: ['plazas' => array_values($plazas)],
        );
    }

    private function tollNotFound(): UlipAdapterResult
    {
        return new UlipAdapterResult(
            status: UlipResultStatus::NoData,
            data: null,
            message: 'No toll plaza was found.',
            errorClassification: 'record_not_found',
        );
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function normalizeTollPlaza(array $row): ?array
    {
        $code = $this->scalarText($row['tollCode'] ?? null, 16);
        $name = $this->scalarText($row['tollName'] ?? null, 255);
        if ($code === null || $name === null || preg_match('/^\d{1,7}$/', $code) !== 1) {
            return null;
        }

        $rates = [];
        foreach (TollCategory::cases() as $category) {
            foreach ($category->responseKeys() as $journey => $key) {
                $amount = $row[$key] ?? null;
                $rates[$category->value][$journey] = is_numeric($amount) && (float) $amount >= 0
                    ? number_format((float) $amount, 2, '.', '')
                    : null;
            }
        }

        return [
            'toll_code' => (string) (int) $code,
            'toll_name' => $name,
            'state_name' => $this->scalarText($row['stateName'] ?? null, 120),
            'latitude' => $this->coordinate($row['latitude'] ?? null, 90),
            'longitude' => $this->coordinate($row['longitude'] ?? null, 180),
            'piu' => $this->scalarText($row['piu'] ?? null, 120),
            'ro' => $this->scalarText($row['ro'] ?? null, 120),
            'effective_from' => $this->calendarDate($row['dtEffectiveRates'] ?? null, 'd-m-Y'),
            'revision_on' => $this->calendarDate($row['dtRateRevision'] ?? null, 'd-m-Y'),
            'rates' => $rates,
        ];
    }

    private function providerFailure(string $message, string $classification): UlipAdapterResult
    {
        return new UlipAdapterResult(
            status: UlipResultStatus::ProviderFailed,
            data: null,
            message: $message,
            errorClassification: $classification,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listOfRows(mixed $value): array
    {
        if (! is_array($value) || $value === []) {
            return [];
        }

        if (! array_is_list($value)) {
            return [$value];
        }

        return array_values(array_filter($value, 'is_array'));
    }

    private function scalarText(mixed $value, int $maxLength): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : mb_substr($text, 0, $maxLength);
    }

    private function optionalCount(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private function calendarDate(mixed $value, string $format): ?string
    {
        $text = $this->scalarText($value, 20);
        if ($text === null) {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat('!'.$format, $text, 'UTC');
        } catch (InvalidFormatException) {
            return null;
        }

        return $date !== null && $date->format($format) === $text ? $date->toDateString() : null;
    }

    /*
    |--------------------------------------------------------------------------
    | Security and error handling
    |--------------------------------------------------------------------------
    */

    private function failAfterAttempt(
        Throwable $e,
        UlipApiRequest $attempt,
        ?int $httpStatus,
        float $started,
    ): UlipResult {
        $dispatchInitiated = $attempt->dispatch_initiated_at !== null || (bool) $attempt->was_dispatched;
        $status = UlipResultStatus::InternalError;
        $errorClassification = 'execution_failure';
        $finalDispatchState = UlipDispatchState::NotDispatched;
        $wasDispatched = false;
        $resultMessage = 'ULIP execution failed.';

        if ($e instanceof UlipTransportException && $e->isProxyFailure()) {
            $status = UlipResultStatus::ProviderFailed;
            $errorClassification = UlipTransportException::CLASSIFICATION_PROXY;
            $finalDispatchState = UlipDispatchState::NotDispatched;
            $wasDispatched = false;
            $resultMessage = $e->getMessage();
        } elseif ($e instanceof UlipAuthenticationException) {
            $status = UlipResultStatus::AuthenticationFailed;
            $errorClassification = 'authentication_failed';
            $finalDispatchState = $dispatchInitiated
                ? UlipDispatchState::Completed
                : UlipDispatchState::NotDispatched;
            $wasDispatched = $dispatchInitiated;
            $previous = $e->getPrevious();
            if ($previous instanceof UlipTransportException && $previous->isProxyFailure()) {
                $errorClassification = UlipTransportException::CLASSIFICATION_PROXY;
                $finalDispatchState = UlipDispatchState::NotDispatched;
                $wasDispatched = false;
                $resultMessage = $previous->getMessage();
            }
        } elseif ($e instanceof UlipTransportException && $dispatchInitiated && $e->isUncertainOutcome()) {
            $status = UlipResultStatus::Uncertain;
            $errorClassification = $e->classification;
            $finalDispatchState = UlipDispatchState::DispatchUncertain;
            $wasDispatched = true;
        } elseif ($e instanceof UlipTransportException && $dispatchInitiated) {
            $status = UlipResultStatus::ProviderFailed;
            $errorClassification = $e->classification;
            $finalDispatchState = UlipDispatchState::Completed;
            $wasDispatched = true;
        } elseif ($dispatchInitiated) {
            $status = UlipResultStatus::Uncertain;
            $errorClassification = 'dispatch_outcome_uncertain';
            $finalDispatchState = UlipDispatchState::DispatchUncertain;
            $wasDispatched = true;
        } elseif ($e instanceof RuntimeException) {
            $status = UlipResultStatus::AuthenticationFailed;
            $errorClassification = 'authentication_failed';
        }

        $durationMs = (int) round((microtime(true) - $started) * 1000);
        $this->auditService->completeBusinessAttempt(
            $attempt,
            $status,
            $httpStatus,
            $durationMs,
            $resultMessage,
            errorClassification: $errorClassification,
            wasDispatched: $wasDispatched,
            dispatchState: $finalDispatchState,
        );

        return new UlipResult(
            status: $status,
            apiCode: $attempt->api_code,
            data: null,
            executionId: $attempt->execution_id,
            attemptId: $attempt->attempt_id,
            message: $resultMessage,
            wasDispatched: $wasDispatched,
        );
    }

    private function consumerAllowed(UlipExecutionContext $context, UlipApi $api): bool
    {
        $allowed = $api->supported_consumer_types;

        return is_array($allowed)
            && $allowed !== []
            && in_array($context->consumerType->value, $allowed, true);
    }

    private function rejectEarly(
        UlipExecutionContext $context,
        string $apiCode,
        UlipEnvironment $environment,
        UlipResultStatus $status,
        string $auditMessage,
        string $attemptId,
        ?string $resultMessage = null,
    ): UlipResult {
        $this->auditService->recordInternalReject($context, $apiCode, $environment, $status, $auditMessage);

        return new UlipResult(
            status: $status,
            apiCode: $apiCode,
            data: null,
            executionId: $context->executionId,
            attemptId: $attemptId,
            message: $resultMessage ?? $auditMessage,
        );
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function maskedIdentifierFromValidated(array $validated): ?string
    {
        if (isset($validated['cin'])) {
            return UlipAuditService::maskIdentifier((string) $validated['cin']);
        }

        if (isset($validated['din'])) {
            return UlipAuditService::maskIdentifier((string) $validated['din']);
        }

        if (isset($validated['gstin'])) {
            return UlipAuditService::maskIdentifier((string) $validated['gstin']);
        }

        if (isset($validated['ewbNo'])) {
            return UlipAuditService::maskIdentifier((string) $validated['ewbNo']);
        }

        if (isset($validated['dlnumber'])) {
            return UlipAuditService::maskIdentifier((string) $validated['dlnumber']);
        }

        if (isset($validated['UdyamNo'])) {
            return UlipAuditService::maskIdentifier((string) $validated['UdyamNo']);
        }

        if (isset($validated['vehicle_number'])) {
            return UlipAuditService::maskIdentifier((string) $validated['vehicle_number']);
        }

        if (isset($validated['chassis_number'])) {
            return UlipAuditService::maskIdentifier((string) $validated['chassis_number']);
        }

        if (isset($validated['toll_search'])) {
            return UlipAuditService::maskIdentifier((string) $validated['toll_search']);
        }

        if (isset($validated['tag_id'])) {
            return UlipAuditService::maskIdentifier((string) $validated['tag_id']);
        }

        return null;
    }
}
