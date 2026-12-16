<?php

declare(strict_types=1);

namespace App\Domains\Ulip\DTOs;

final readonly class UlipHttpResponse
{
    /**
     * @param  array<string, mixed>|null  $json
     */
    public function __construct(
        public int $status,
        public ?array $json,
        public string $body,
    ) {}

    public function isSuccessful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }
}
