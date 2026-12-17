<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Enums;

/**
 * Logical ULIP environment label recorded on audit rows.
 * Derived from APP_ENV — never switched at runtime by operators.
 */
enum UlipEnvironment: string
{
    case Mock = 'mock';
    case Staging = 'staging';
    case Production = 'production';

    public static function fromApp(): self
    {
        $appEnv = (string) config('app.env', 'production');

        return match ($appEnv) {
            'testing' => self::Mock,
            'production' => self::Production,
            'staging' => self::Staging,
            // local / development use staging-labelled audit when calling ULIP;
            // tests bind mock transport; live local needs credentials + base URL.
            default => self::Staging,
        };
    }

    /**
     * @deprecated Use fromApp() — retained briefly for call-site migration.
     */
    public static function fromConfig(?string $value): self
    {
        if ($value !== null && $value !== '') {
            return self::tryFrom($value) ?? self::fromApp();
        }

        return self::fromApp();
    }
}
