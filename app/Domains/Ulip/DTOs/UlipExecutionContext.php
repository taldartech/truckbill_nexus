<?php

declare(strict_types=1);

namespace App\Domains\Ulip\DTOs;

use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Models\User;
use Illuminate\Support\Str;

final class UlipExecutionContext
{
    public readonly string $executionId;

    public function __construct(
        public readonly User $user,
        public readonly UlipConsumerType $consumerType,
        public readonly string $purpose,
        public readonly string $correlationId,
        public readonly ?string $companyId = null,
        public readonly ?string $branchId = null,
        public readonly ?string $leadId = null,
        public readonly ?string $operationalReference = null,
        ?string $executionId = null,
    ) {
        $this->executionId = $executionId ?? (string) Str::uuid();
    }
}
