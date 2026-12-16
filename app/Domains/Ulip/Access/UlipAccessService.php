<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Access;

use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipEnvironment;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Enums\UlipScopeType;
use App\Domains\Ulip\Support\UlipScopeKey;
use App\Models\Ulip\UlipApi;
use App\Models\Ulip\UlipApiPermission;
use App\Models\User;

final class UlipAccessService
{
    /** Exact purpose identifiers that bypass production CRM enablement gate. */
    private const STAGING_ONLY_PURPOSES = [
        'internal_staging_test',
        'internal_admin_probe',
    ];

    /** Exact purpose identifiers that require production CRM enablement for MCA. */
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
        $environment ??= UlipEnvironment::fromConfig(config('ulip.environment'));
        $purpose = $context->purpose;

        $knownPurposes = array_keys((array) config('ulip.purposes', []));
        if (! in_array($purpose, $knownPurposes, true)) {
            return false;
        }

        $approved = $this->resolvedApprovedPurposes($api, $context);
        if ($approved === []) {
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
            in_array($purpose, self::STAGING_ONLY_PURPOSES, true)
            && $environment === UlipEnvironment::Production
            && ! in_array($purpose, $approved, true)
        ) {
            return false;
        }

        // Staging test / admin probe purposes must not authorize production CRM workflows.
        if (
            $environment === UlipEnvironment::Production
            && in_array($purpose, self::STAGING_ONLY_PURPOSES, true)
        ) {
            return false;
        }

        return true;
    }

    public function canExecute(User $user, UlipApi|string $api, ?UlipExecutionContext $context = null): bool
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

        if (! $this->roleAllowsApi($user, $apiModel)) {
            return false;
        }

        return $this->apiScopeAllows($user, $apiModel, $context);
    }

    public function accessDeniedStatus(User $user): UlipResultStatus
    {
        if (! $user->isInternal() || ! $user->isActive()) {
            return UlipResultStatus::AccessDenied;
        }

        return UlipResultStatus::AccessDenied;
    }

    private function roleAllowsApi(User $user, UlipApi $api): bool
    {
        if ($api->category === 'MCA') {
            return $this->internalAuthorization->allows($user, PermissionCodes::INTERNAL_ULIP_MCA_EXECUTE);
        }

        return $this->internalAuthorization->allows($user, PermissionCodes::INTERNAL_ULIP_MANAGE);
    }

    private function apiScopeAllows(User $user, UlipApi $api, ?UlipExecutionContext $context): bool
    {
        $globalKey = UlipScopeKey::make(UlipScopeType::Global, null, null);
        $global = UlipApiPermission::query()
            ->where('ulip_api_id', $api->id)
            ->where('scope_key', $globalKey)
            ->first();

        if ($global !== null && ! $global->is_allowed) {
            return false;
        }

        if ($context?->companyId !== null) {
            $companyKey = UlipScopeKey::make(UlipScopeType::Company, $context->companyId, null);
            $company = UlipApiPermission::query()
                ->where('ulip_api_id', $api->id)
                ->where('scope_key', $companyKey)
                ->first();

            if ($company !== null && ! $company->is_allowed) {
                return false;
            }
        }

        $userKey = UlipScopeKey::make(UlipScopeType::User, null, $user->id);
        $userPermission = UlipApiPermission::query()
            ->where('ulip_api_id', $api->id)
            ->where('scope_key', $userKey)
            ->first();

        if ($userPermission !== null && ! $userPermission->is_allowed) {
            return false;
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function resolvedApprovedPurposes(UlipApi $api, UlipExecutionContext $context): array
    {
        $catalogue = $api->approved_purposes;
        if (! is_array($catalogue) || $catalogue === []) {
            return [];
        }

        $purposes = array_values(array_filter(
            $catalogue,
            static fn (string $value): bool => $value !== '',
        ));

        $overrides = $this->permissionPurposeOverrides($api, $context);
        if ($overrides !== null) {
            return array_values(array_intersect($purposes, $overrides));
        }

        return $purposes;
    }

    /**
     * @return list<string>|null null means no permission-row override
     */
    private function permissionPurposeOverrides(UlipApi $api, UlipExecutionContext $context): ?array
    {
        $candidates = [];

        $userKey = UlipScopeKey::make(UlipScopeType::User, null, $context->user->id);
        $candidates[] = UlipApiPermission::query()
            ->where('ulip_api_id', $api->id)
            ->where('scope_key', $userKey)
            ->first();

        if ($context->companyId !== null) {
            $companyKey = UlipScopeKey::make(UlipScopeType::Company, $context->companyId, null);
            $candidates[] = UlipApiPermission::query()
                ->where('ulip_api_id', $api->id)
                ->where('scope_key', $companyKey)
                ->first();
        }

        $globalKey = UlipScopeKey::make(UlipScopeType::Global, null, null);
        $candidates[] = UlipApiPermission::query()
            ->where('ulip_api_id', $api->id)
            ->where('scope_key', $globalKey)
            ->first();

        foreach ($candidates as $permission) {
            if ($permission === null) {
                continue;
            }

            $allowed = $permission->allowed_purposes;
            if (is_array($allowed)) {
                /** @var list<mixed> $allowed */
                $normalized = [];
                foreach ($allowed as $value) {
                    if (is_string($value) && $value !== '') {
                        $normalized[] = $value;
                    }
                }

                return $normalized;
            }
        }

        return null;
    }
}
