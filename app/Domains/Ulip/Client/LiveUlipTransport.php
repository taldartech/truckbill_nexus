<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Client;

use App\Domains\Ulip\Contracts\UlipTransport;
use App\Domains\Ulip\DTOs\UlipHttpResponse;

final class LiveUlipTransport implements UlipTransport
{
    public function __construct(
        private readonly UlipHttpClient $client,
    ) {}

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $json
     */
    public function request(string $method, string $path, array $headers, ?array $json): UlipHttpResponse
    {
        $environment = (string) config('ulip.environment', 'mock');
        if ($environment === 'mock' || (bool) config('ulip.force_mock', false)) {
            throw new UlipTransportException(
                UlipTransportException::CLASSIFICATION_HOST_REJECTED,
                'Live ULIP transport is disabled for mock environments.',
            );
        }

        if ($environment === 'production' && ! (bool) config('ulip.production_enabled', false)) {
            throw new UlipTransportException(
                UlipTransportException::CLASSIFICATION_HOST_REJECTED,
                'Live ULIP production transport is not enabled.',
            );
        }

        $baseUrl = rtrim((string) config('ulip.base_url'), '/');
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            $url = $path;
        } else {
            $url = $baseUrl.'/'.ltrim($path, '/');
        }

        return $this->client->request($method, $url, $headers, $json);
    }
}
