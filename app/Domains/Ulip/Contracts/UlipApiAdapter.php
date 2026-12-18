<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Contracts;

use App\Domains\Ulip\DTOs\UlipAdapterResult;

interface UlipApiAdapter
{
    public function code(): string;

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validate(array $input): array;

    public function endpointPath(): string;

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public function buildPayload(array $validated): array;

    /**
     * @param  array<string, mixed>  $raw
     */
    public function parseResponse(array $raw, int $httpStatus): UlipAdapterResult;

    /**
     * @return list<string>
     */
    public function permittedResponseFields(): array;
}
