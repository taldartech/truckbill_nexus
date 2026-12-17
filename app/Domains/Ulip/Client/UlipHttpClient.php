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

    /**
     * Resolved SOCKS5 proxy URL, or null when direct ULIP connectivity is used.
     */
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
            // Force direct ULIP connectivity unless ULIP_PROXY_URL is set (ignore env HTTP_PROXY).
            'proxy' => false,
        ];

        $proxyUrl = $this->resolvedProxyUrl();
        if ($proxyUrl === null) {
            return $options;
        }

        $parts = parse_url($proxyUrl);
        $scheme = strtolower((string) ($parts['scheme'] ?? 'socks5h'));
        $proxyType = $scheme === 'socks5'
            ? CURLPROXY_SOCKS5
            : (defined('CURLPROXY_SOCKS5_HOSTNAME') ? CURLPROXY_SOCKS5_HOSTNAME : 7);

        $options['proxy'] = [
            'http' => $proxyUrl,
            'https' => $proxyUrl,
            'no' => [],
        ];

        $options['curl'] = [
            CURLOPT_PROXY => $proxyUrl,
            CURLOPT_PROXYTYPE => $proxyType,
            CURLOPT_HTTPPROXYTUNNEL => false,
            CURLOPT_NOPROXY => '',
        ];

        return $options;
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

        if (! extension_loaded('curl')) {
            throw new UlipTransportException(
                UlipTransportException::CLASSIFICATION_PROXY,
                'PHP cURL is required for ULIP SOCKS5 proxy support.',
            );
        }

        $version = curl_version();
        $protocols = is_array($version) && isset($version['protocols']) && is_array($version['protocols'])
            ? array_map('strtolower', $version['protocols'])
            : [];
        if ($protocols !== [] && ! in_array('socks5', $protocols, true) && ! in_array('socks5h', $protocols, true)) {
            throw new UlipTransportException(
                UlipTransportException::CLASSIFICATION_PROXY,
                'PHP cURL was built without SOCKS5 support required for ULIP_PROXY_URL.',
            );
        }

        $port = (int) $parts['port'];
        $normalizedHost = $host === 'localhost' || $host === '::1' ? '127.0.0.1' : $host;

        // Prefer socks5h so DNS resolves via the remote (whitelisted) side of the tunnel.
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
}
