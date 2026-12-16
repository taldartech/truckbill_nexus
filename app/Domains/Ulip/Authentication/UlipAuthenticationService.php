<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Authentication;

use App\Domains\Ulip\Audit\UlipAuditService;
use App\Domains\Ulip\Client\UlipTransportException;
use App\Domains\Ulip\Contracts\UlipTransport;
use App\Domains\Ulip\Enums\UlipEnvironment;
use App\Domains\Ulip\Enums\UlipResultStatus;
use Illuminate\Support\Str;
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
        $cached = $this->tokenManager->get($environment);
        if ($cached !== null) {
            return $cached;
        }

        return $this->tokenManager->withLoginLock($environment, function () use ($environment): string {
            $cached = $this->tokenManager->get($environment);
            if ($cached !== null) {
                return $cached;
            }

            $owner = (string) Str::uuid();
            $token = $this->login($environment, $owner);
            $this->tokenManager->put($environment, $token, $owner);

            return $token;
        });
    }

    public function invalidate(UlipEnvironment $environment, ?string $ownerToken = null): void
    {
        $this->tokenManager->forget($environment, $ownerToken);
    }

    private function login(UlipEnvironment $environment, string $ownerToken): string
    {
        $username = trim((string) config('ulip.username', ''));
        $password = (string) config('ulip.password', '');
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
            $this->auditService->recordAuthenticationAttempt(
                environment: $environment,
                httpStatus: null,
                durationMs: (int) round((microtime(true) - $started) * 1000),
                resultStatus: UlipResultStatus::AuthenticationFailed,
                message: 'ULIP login transport failed.',
                errorClassification: $e->classification,
                wasDispatched: $e->isUncertainOutcome() || $e->classification !== UlipTransportException::CLASSIFICATION_HOST_REJECTED,
            );

            throw new UlipAuthenticationException('ULIP authentication transport failed.', $e);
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

        if (! $response->isSuccessful()) {
            $this->auditService->recordAuthenticationAttempt(
                environment: $environment,
                httpStatus: $response->status,
                durationMs: $durationMs,
                resultStatus: UlipResultStatus::AuthenticationFailed,
                message: 'ULIP login rejected by provider.',
                errorClassification: 'authentication_http_'.$response->status,
            );

            throw new UlipAuthenticationException('ULIP authentication failed.');
        }

        if ($token === null) {
            $this->auditService->recordAuthenticationAttempt(
                environment: $environment,
                httpStatus: $response->status,
                durationMs: $durationMs,
                resultStatus: UlipResultStatus::AuthenticationFailed,
                message: 'ULIP login response missing usable token.',
                errorClassification: 'authentication_invalid_token',
            );

            throw new UlipAuthenticationException('ULIP authentication response did not include a token.');
        }

        $this->auditService->recordAuthenticationAttempt(
            environment: $environment,
            httpStatus: $response->status,
            durationMs: $durationMs,
            resultStatus: UlipResultStatus::Success,
            message: null,
            errorClassification: null,
        );

        // ownerToken reserved for future stale-write guards on put/forget.
        unset($ownerToken);

        return $token;
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function extractToken(array $json, string $body): ?string
    {
        $candidates = [
            $json['token'] ?? null,
            $json['accessToken'] ?? null,
            is_array($json['data'] ?? null) ? ($json['data']['token'] ?? null) : null,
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
