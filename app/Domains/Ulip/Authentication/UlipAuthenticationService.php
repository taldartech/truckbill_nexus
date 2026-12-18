<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Authentication;

use App\Domains\Ulip\Access\UlipFeatureAvailability;
use App\Domains\Ulip\Audit\UlipAuditService;
use App\Domains\Ulip\Client\UlipTransportException;
use App\Domains\Ulip\Contracts\UlipTransport;
use App\Domains\Ulip\Enums\UlipEnvironment;
use App\Domains\Ulip\Enums\UlipResultStatus;
use RuntimeException;
use Throwable;

final class UlipAuthenticationService
{
    public function __construct(
        private readonly UlipTransport $transport,
        private readonly UlipTokenManager $tokenManager,
        private readonly UlipAuditService $auditService,
    ) {}

    public function resolveBearerToken(UlipEnvironment $environment): string
    {
        if (! app(UlipFeatureAvailability::class)->moduleEnabled()) {
            throw new RuntimeException('ULIP module is disabled.');
        }

        $cached = $this->tokenManager->get($environment);
        if ($cached !== null) {
            return $cached;
        }

        return $this->tokenManager->withLoginLock($environment, function () use ($environment): string {
            $cached = $this->tokenManager->get($environment);
            if ($cached !== null) {
                return $cached;
            }

            $token = $this->login($environment);
            $this->tokenManager->put($environment, $token);

            return $token;
        });
    }

    public function invalidate(UlipEnvironment $environment): void
    {
        $this->tokenManager->forget($environment);
    }

    private function login(UlipEnvironment $environment): string
    {
        $username = trim((string) config('ulip.username', ''));
        $password = (string) config('ulip.password', '');

        // Mock/testing transport never contacts ULIP; credentials are optional there only.
        if ($environment !== UlipEnvironment::Mock && ($username === '' || $password === '')) {
            throw new UlipAuthenticationException('ULIP credentials are not configured.');
        }

        if ($environment === UlipEnvironment::Mock) {
            $username = $username !== '' ? $username : 'mock-user';
            $password = $password !== '' ? $password : 'mock-password';
        }

        $loginUrl = config('ulip.login_url');
        $path = is_string($loginUrl) && $loginUrl !== ''
            ? $loginUrl
            : '/ulip/v1.0.0/user/login';

        $started = microtime(true);

        try {
            $response = $this->transport->request(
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
            // Live ULIP login places the JWT in response.id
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
}
