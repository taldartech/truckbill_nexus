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
}
