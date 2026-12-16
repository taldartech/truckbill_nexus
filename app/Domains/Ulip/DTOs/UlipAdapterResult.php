<?php

declare(strict_types=1);

namespace App\Domains\Ulip\DTOs;

use App\Domains\Ulip\Enums\UlipResultStatus;

final readonly class UlipAdapterResult
{
    /**
     * @param  array<string, mixed>|null  $data
     */
    public function __construct(
        public UlipResultStatus $status,
        public ?array $data,
        public ?string $message = null,
        public ?string $errorClassification = null,
    ) {}
}
