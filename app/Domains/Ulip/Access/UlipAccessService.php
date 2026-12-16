<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Access;

use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipEnvironment;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Models\Ulip\UlipApi;
use App\Models\User;

final class UlipAccessService
{
    public function __construct(
        private readonly InternalAuthorization $internalAuthorization = new InternalAuthorization,
    ) {}

    public function moduleEnabled(): bool
    {
        return (bool) config('ulip.enabled', false);
    }

    public function environmentAllowed(UlipEnvironment $environment): bool
    {
        if ($environment === UlipEnvironment::Production) {
            return (bool) config('ulip.production_enabled', false);
        }

        return true;
    }

    public function purposeAllowed(UlipExecutionContext $context, UlipApi $api): bool
    {
        $approved = $api->approved_purposes;
        if (! is_array($approved) || $approved === []) {
            $approved = array_keys((array) config('ulip.purposes', []));
        }

        if (! in_array($context->purpose, $approved, true)) {
            return false;
        }

        if (
            $context->purpose !== 'internal_staging_test'
            && $context->purpose !== 'internal_admin_probe'
            && str_starts_with($api->code, 'MCA_')
            && str_contains($context->purpose, 'crm')
            && ! (bool) config('ulip.mca_crm_purpose_enabled', false)
        ) {
            return false;
        }

        return true;
    }

    public function canExecute(User $user, string $apiCode): bool
    {
        if (! $user->isInternal() || ! $user->isActive()) {
            return false;
        }

        if (str_starts_with($apiCode, 'MCA_')) {
            return $this->internalAuthorization->allows($user, PermissionCodes::INTERNAL_ULIP_MCA_EXECUTE);
        }

        return $this->internalAuthorization->allows($user, PermissionCodes::INTERNAL_ULIP_MANAGE);
    }

    public function accessDeniedStatus(User $user): UlipResultStatus
    {
        if (! $user->isInternal() || ! $user->isActive()) {
            return UlipResultStatus::AccessDenied;
        }

        return UlipResultStatus::AccessDenied;
    }
}
