<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Support;

use App\Domains\Ulip\Enums\UlipScopeType;
use InvalidArgumentException;

final class UlipScopeKey
{
    public static function make(UlipScopeType $scopeType, ?string $companyId, ?int $userId): string
    {
        return match ($scopeType) {
            UlipScopeType::Global => 'global',
            UlipScopeType::Company => self::company($companyId),
            UlipScopeType::User => self::user($userId),
        };
    }

    private static function company(?string $companyId): string
    {
        if ($companyId === null || trim($companyId) === '') {
            throw new InvalidArgumentException('Company scope requires company_id.');
        }

        return 'company:'.$companyId;
    }

    private static function user(?int $userId): string
    {
        if ($userId === null) {
            throw new InvalidArgumentException('User scope requires user_id.');
        }

        return 'user:'.$userId;
    }
}
