<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Client;

use App\Domains\Ulip\DTOs\UlipHttpResponse;
use Illuminate\Support\Facades\Http;

final class UlipHttpClient
{
    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $json
     */
    public function request(
        string $method,
        string $url,
        array $headers,
        ?array $json = null,
    ): UlipHttpResponse {
        $pending = Http::baseUrl('')
            ->connectTimeout((float) config('ulip.connect_timeout', 5))
            ->timeout((float) config('ulip.request_timeout', 30))
            ->withHeaders($headers);

        $response = match (strtoupper($method)) {
            'GET' => $pending->get($url),
            'POST' => $pending->post($url, $json ?? []),
            'PUT' => $pending->put($url, $json ?? []),
            'PATCH' => $pending->patch($url, $json ?? []),
            'DELETE' => $pending->delete($url, $json ?? []),
            default => throw new \InvalidArgumentException("Unsupported HTTP method [{$method}]."),
        };

        $body = (string) $response->body();
        $decoded = null;
        if ($body !== '') {
            try {
                $decoded = $response->json();
                if (! is_array($decoded)) {
                    $decoded = null;
                }
            } catch (\Throwable) {
                $decoded = null;
            }
        }

        return new UlipHttpResponse(
            status: $response->status(),
            json: $decoded,
            body: $body,
        );
    }
}
