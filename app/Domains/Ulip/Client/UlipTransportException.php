<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Client;

use RuntimeException;
use Throwable;

final class UlipTransportException extends RuntimeException
{
    public const CLASSIFICATION_TIMEOUT = 'timeout';

    public const CLASSIFICATION_CONNECTION = 'connection';

    public const CLASSIFICATION_HOST_REJECTED = 'host_rejected';

    public const CLASSIFICATION_INVALID_RESPONSE = 'invalid_response';

    public const CLASSIFICATION_TLS = 'tls';

    /** Confirmed failure reaching the configured local SOCKS proxy (ULIP not contacted). */
    public const CLASSIFICATION_PROXY = 'proxy';

    public const PROXY_UNAVAILABLE_MESSAGE = 'Unable to connect to ULIP through the configured proxy. Please verify that the SSH tunnel is running.';

    public function __construct(
        public readonly string $classification,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function isUncertainOutcome(): bool
    {
        return in_array($this->classification, [
            self::CLASSIFICATION_TIMEOUT,
            self::CLASSIFICATION_CONNECTION,
            self::CLASSIFICATION_TLS,
        ], true);
    }

    public function isProxyFailure(): bool
    {
        return $this->classification === self::CLASSIFICATION_PROXY;
    }
}
