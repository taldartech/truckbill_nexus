<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Contracts;

use App\Domains\Ulip\DTOs\UlipHttpResponse;

interface UlipTransport
{
    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $json
     */
    public function request(string $method, string $path, array $headers, ?array $json): UlipHttpResponse;
}
