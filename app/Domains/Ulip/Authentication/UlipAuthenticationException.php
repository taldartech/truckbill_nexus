<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Authentication;

use RuntimeException;
use Throwable;

final class UlipAuthenticationException extends RuntimeException
{
    public function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
