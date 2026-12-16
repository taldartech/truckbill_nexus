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
        $baseUrl = rtrim((string) config('ulip.base_url'), '/');
        $url = str_starts_with($path, 'http') ? $path : $baseUrl.'/'.ltrim($path, '/');

        return $this->client->request($method, $url, $headers, $json);
    }
}
