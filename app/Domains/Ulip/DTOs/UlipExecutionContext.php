<?php

declare(strict_types=1);

namespace App\Domains\Ulip\DTOs;

use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipScopeType;
use App\Domains\Ulip\Support\UlipScopeKey;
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

    /**
     * @return list<array{scope_type: UlipScopeType, scope_key: string, company_id: ?string, user_id: ?int}>
     */
    public function quotaScopes(): array
    {
        $scopes = [
            [
                'scope_type' => UlipScopeType::Global,
                'scope_key' => UlipScopeKey::make(UlipScopeType::Global, null, null),
                'company_id' => null,
                'user_id' => null,
            ],
        ];

        if ($this->companyId !== null) {
            $scopes[] = [
                'scope_type' => UlipScopeType::Company,
                'scope_key' => UlipScopeKey::make(UlipScopeType::Company, $this->companyId, null),
                'company_id' => $this->companyId,
                'user_id' => null,
            ];
        }

        $scopes[] = [
            'scope_type' => UlipScopeType::User,
            'scope_key' => UlipScopeKey::make(UlipScopeType::User, null, $this->user->id),
            'company_id' => null,
            'user_id' => $this->user->id,
        ];

        return $scopes;
    }
}
