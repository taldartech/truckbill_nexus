<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Admin;

use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Models\User;
use Illuminate\Support\Str;

final class UlipAdminContextFactory
{
    public function forInternalAdmin(User $user, ?string $purpose = null, ?string $leadId = null): UlipExecutionContext
    {
        return new UlipExecutionContext(
            user: $user,
            consumerType: UlipConsumerType::InternalAdmin,
            purpose: $purpose ?? (string) config('ulip.default_purpose', 'internal_lead_identification'),
            correlationId: 'admin:'.Str::uuid(),
            leadId: $leadId,
        );
    }

    public function forCrm(User $user, string $leadId, ?string $purpose = null): UlipExecutionContext
    {
        return new UlipExecutionContext(
            user: $user,
            consumerType: UlipConsumerType::Crm,
            purpose: $purpose ?? (string) config('ulip.default_purpose', 'internal_lead_identification'),
            correlationId: 'crm:'.Str::uuid(),
            leadId: $leadId,
        );
    }

    public function forProbe(User $user): UlipExecutionContext
    {
        return new UlipExecutionContext(
            user: $user,
            consumerType: UlipConsumerType::InternalAdmin,
            purpose: 'internal_admin_probe',
            correlationId: 'probe:'.Str::uuid(),
        );
    }

    public function forStagingTest(User $user): UlipExecutionContext
    {
        return new UlipExecutionContext(
            user: $user,
            consumerType: UlipConsumerType::InternalAdmin,
            purpose: 'internal_staging_test',
            correlationId: 'staging:'.Str::uuid(),
        );
    }
}
