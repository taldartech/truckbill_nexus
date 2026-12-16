<?php

declare(strict_types=1);

namespace App\Domains\Ulip\DTOs;

use App\Domains\Ulip\Enums\UlipResultStatus;

final readonly class UlipResult
{
    /**
     * @param  array<string, mixed>|null  $data
     */
    public function __construct(
        public UlipResultStatus $status,
        public string $apiCode,
        public ?array $data,
        public string $executionId,
        public string $attemptId,
        public ?string $message = null,
        public bool $wasDispatched = false,
    ) {}

    public function isSuccessful(): bool
    {
        return $this->status === UlipResultStatus::Success;
    }

    public function isNoData(): bool
    {
        return $this->status === UlipResultStatus::NoData;
    }
}
