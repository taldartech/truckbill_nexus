<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Enums;

enum UlipResultStatus: string
{
    case Success = 'success';
    case NoData = 'no_data';
    case ValidationRejected = 'validation_rejected';
    case ApiDisabled = 'api_disabled';
    case NotImplemented = 'not_implemented';
    case ModuleDisabled = 'module_disabled';
    case EnvironmentBlocked = 'environment_blocked';
    case AccessDenied = 'access_denied';
    case PurposeRejected = 'purpose_rejected';
    case QuotaExceeded = 'quota_exceeded';
    case AuthenticationFailed = 'authentication_failed';
    case ProviderFailed = 'provider_failed';
    case Uncertain = 'uncertain';
    case InternalError = 'internal_error';

    public function wasDispatched(): bool
    {
        return match ($this) {
            self::Success, self::NoData, self::ProviderFailed, self::Uncertain => true,
            default => false,
        };
    }

    public function countsAsSuccessForUsage(): bool
    {
        return $this === self::Success;
    }

    public function countsAsNoDataForUsage(): bool
    {
        return $this === self::NoData;
    }
}
