<?php

declare(strict_types=1);

namespace App\Domains\Print\Exceptions;

use RuntimeException;

final class DocumentPrintException extends RuntimeException
{
    public function __construct(
        public readonly string $reasonCode,
        string $message,
    ) {
        parent::__construct($message);
    }
}
