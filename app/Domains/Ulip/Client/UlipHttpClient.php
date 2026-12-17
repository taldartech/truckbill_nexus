<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Client;

use App\Domains\Ulip\DTOs\UlipHttpResponse;
use App\Domains\Ulip\Enums\UlipEnvironment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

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
        $this->assertAllowedUrl($url);

        $pending = Http::baseUrl('')
            ->connectTimeout((float) config('ulip.connect_timeout', 5))
            ->timeout((float) config('ulip.request_timeout', 30))
            ->withOptions([
                'allow_redirects' => false,
                'verify' => (bool) config('ulip.tls_verify', true),
            ])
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
            throw new UlipTransportException($this->classifyConnectionFailure($e), 'ULIP transport connection failed.', $e);
        } catch (\Throwable $e) {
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
        if (str_contains($message, 'timed out') || str_contains($message, 'timeout') || str_contains($message, 'operation timed out')) {
            return UlipTransportException::CLASSIFICATION_TIMEOUT;
        }

        if (str_contains($message, 'ssl') || str_contains($message, 'certificate') || str_contains($message, 'tls')) {
            return UlipTransportException::CLASSIFICATION_TLS;
        }

        return UlipTransportException::CLASSIFICATION_CONNECTION;
    }
}
