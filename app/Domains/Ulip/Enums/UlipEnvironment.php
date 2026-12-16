<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Enums;

enum UlipEnvironment: string
{
    case Mock = 'mock';
    case Staging = 'staging';
    case Production = 'production';

    public static function fromConfig(?string $value): self
    {
        return self::tryFrom((string) $value) ?? self::Mock;
    }
}
