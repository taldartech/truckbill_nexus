<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Fastag;

use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\DTOs\UlipResult;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Shared workspace context and user-facing failure handling for FASTag and toll lookups.
 */
final class FastagLookup
{
    public static function context(User $user, string $purpose, string $companyId, string $branchId, string $reference): UlipExecutionContext
    {
        return new UlipExecutionContext(
            user: $user,
            consumerType: UlipConsumerType::Workspace,
            purpose: $purpose,
            correlationId: 'fastag:'.Str::uuid()->toString(),
            companyId: $companyId,
            branchId: $branchId,
            operationalReference: $reference,
        );
    }

    public static function fail(UlipResult $result, string $field, string $fallback): never
    {
        $message = match ($result->status) {
            UlipResultStatus::AccessDenied, UlipResultStatus::PurposeRejected => 'This ULIP lookup is not available for this account.',
            UlipResultStatus::NoData, UlipResultStatus::ValidationRejected, UlipResultStatus::ProviderFailed => (string) ($result->message ?: $fallback),
            default => $fallback,
        };

        throw ValidationException::withMessages([$field => $message]);
    }
}
