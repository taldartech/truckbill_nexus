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

/**
 * RBAC + catalogue purpose checks. No separate per-API permission tables.
 */
final class UlipAccessService
{
    private const STAGING_ONLY_PURPOSES = [
        'internal_staging_test',
        'internal_admin_probe',
    ];

    private const MCA_CRM_PURPOSES = [
        'internal_lead_identification',
    ];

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

    public function purposeAllowed(
        UlipExecutionContext $context,
        UlipApi $api,
        ?UlipEnvironment $environment = null,
    ): bool {
        $environment ??= UlipEnvironment::fromApp();
        $purpose = $context->purpose;

        $knownPurposes = array_keys((array) config('ulip.purposes', []));
        if (! in_array($purpose, $knownPurposes, true)) {
            return false;
        }

        $approved = $api->approved_purposes;
        if (! is_array($approved) || $approved === []) {
            return false;
        }

        if (! in_array($purpose, $approved, true)) {
            return false;
        }

        if (
            $api->category === 'MCA'
            && in_array($purpose, self::MCA_CRM_PURPOSES, true)
            && $environment === UlipEnvironment::Production
            && ! (bool) config('ulip.mca_crm_purpose_enabled', false)
        ) {
            return false;
        }

        if (
            $environment === UlipEnvironment::Production
            && in_array($purpose, self::STAGING_ONLY_PURPOSES, true)
        ) {
            return false;
        }

        return true;
    }

    public function canExecute(User $user, UlipApi|string $api): bool
    {
        if (! $user->isInternal() || ! $user->isActive()) {
            return false;
        }

        $apiModel = $api instanceof UlipApi
            ? $api
            : UlipApi::query()->where('code', $api)->first();

        if ($apiModel === null) {
            return false;
        }

        if ($apiModel->category === 'MCA') {
            return $this->internalAuthorization->allows($user, PermissionCodes::INTERNAL_ULIP_MCA_EXECUTE);
        }

        return $this->internalAuthorization->allows($user, PermissionCodes::INTERNAL_ULIP_MANAGE);
    }

    public function accessDeniedStatus(User $user): UlipResultStatus
    {
        unset($user);

        return UlipResultStatus::AccessDenied;
    }
}
