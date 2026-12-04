<?php

declare(strict_types=1);

namespace App\Domains\Communications\Contracts;

use App\Domains\Communications\Enums\CommunicationDeliveryStatus;

final class CommunicationProviderResult
{
    public function __construct(
        public readonly CommunicationDeliveryStatus $status,
        public readonly ?string $providerReference = null,
        public readonly ?string $response = null,
        public readonly ?string $providerKey = null,
        public readonly ?string $providerAccountRef = null,
        public readonly ?string $errorCode = null,
        public readonly bool $transientFailure = false,
        public readonly bool $ambiguousOutcome = false,
    ) {}
}
