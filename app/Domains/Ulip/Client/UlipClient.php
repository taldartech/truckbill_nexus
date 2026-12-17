<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Client;

use App\Domains\Ulip\Authentication\UlipAuthenticationService;
use App\Domains\Ulip\Contracts\UlipTransport;
use App\Domains\Ulip\DTOs\UlipHttpResponse;
use App\Domains\Ulip\Enums\UlipEnvironment;

/**
 * Unified ULIP client: authentication, token reuse, and HTTP transport.
 */
final class UlipClient
{
    public function __construct(
        private readonly UlipAuthenticationService $authentication,
        private readonly UlipTransport $transport,
    ) {}

    public function bearerToken(UlipEnvironment $environment): string
    {
        return $this->authentication->resolveBearerToken($environment);
    }

    public function invalidateToken(UlipEnvironment $environment): void
    {
        $this->authentication->invalidate($environment);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $json
     */
    public function request(string $method, string $path, array $headers, ?array $json = null): UlipHttpResponse
    {
        return $this->transport->request($method, $path, $headers, $json);
    }

    public function credentialsConfigured(): bool
    {
        return trim((string) config('ulip.username', '')) !== ''
            && (string) config('ulip.password', '') !== ''
            && trim((string) config('ulip.base_url', '')) !== '';
    }
}
