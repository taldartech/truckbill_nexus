<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Authentication;

use App\Domains\Ulip\Audit\UlipAuditService;
use App\Domains\Ulip\Contracts\UlipTransport;
use App\Domains\Ulip\Enums\UlipEnvironment;
use App\Domains\Ulip\Enums\UlipResultStatus;
use RuntimeException;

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
        $loginUrl = config('ulip.login_url');
        $path = is_string($loginUrl) && $loginUrl !== ''
            ? $loginUrl
            : '/ulip/v1.0.0/user/login';

        $started = microtime(true);
        $response = $this->transport->request(
            'POST',
            $path,
            ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
            [
                'username' => $username,
                'password' => $password,
            ],
        );

        $this->auditService->recordAuthenticationAttempt(
            environment: $environment,
            httpStatus: $response->status,
            durationMs: (int) round((microtime(true) - $started) * 1000),
            resultStatus: $response->isSuccessful()
                ? UlipResultStatus::Success
                : UlipResultStatus::AuthenticationFailed,
            message: $response->isSuccessful() ? null : 'ULIP login failed.',
        );

        if (! $response->isSuccessful()) {
            throw new RuntimeException('ULIP authentication failed.');
        }

        $token = $this->extractToken($response->json ?? [], $response->body);
        if ($token === null) {
            throw new RuntimeException('ULIP authentication response did not include a token.');
        }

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
