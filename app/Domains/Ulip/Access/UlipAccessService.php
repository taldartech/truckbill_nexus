<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Access;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipEnvironment;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Models\Branch;
use App\Models\Company;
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

    /**
     * APIs gated by one dedicated customer permission each.
     *
     * @var array<string, array{purpose: string, permissions: list<string>, production_gate: string}>
     */
    private const DEDICATED_APIS = [
        'FASTAG_01' => [
            'purpose' => 'business_fastag_crossings',
            'permissions' => [PermissionCodes::TRIP_TOLL_FETCH, PermissionCodes::TRIP_VIEW],
            'production_gate' => 'ulip.fastag_lookup_purpose_enabled',
        ],
        'FASTAG_02' => [
            'purpose' => 'business_fastag_details',
            'permissions' => [PermissionCodes::MASTERS_FASTAG_LOOKUP, PermissionCodes::PLATFORM_VIEW],
            'production_gate' => 'ulip.fastag_lookup_purpose_enabled',
        ],
        'TOLL_01' => [
            'purpose' => 'business_toll_rates',
            'permissions' => [PermissionCodes::TRIP_TOLL_RATES, PermissionCodes::TRIP_VIEW, PermissionCodes::PLATFORM_VIEW_FREIGHT],
            'production_gate' => 'ulip.toll_lookup_purpose_enabled',
        ],
    ];

    public function __construct(
        private readonly InternalAuthorization $internalAuthorization = new InternalAuthorization,
        private readonly CompanyAccessService $companyAccess = new CompanyAccessService,
        private readonly PermissionAuthorizer $permissions = new PermissionAuthorizer,
    ) {}

    public function moduleEnabled(): bool
    {
        return app(UlipFeatureAvailability::class)->moduleEnabled();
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
            $api->category === 'GST'
            && $purpose === 'business_gstin_verification'
            && $environment === UlipEnvironment::Production
            && ! (bool) config('ulip.gst_verification_purpose_enabled', false)
        ) {
            return false;
        }

        if (
            $api->category === 'E-Way Bill'
            && $purpose === 'business_ewaybill_lookup'
            && $environment === UlipEnvironment::Production
            && ! (bool) config('ulip.ewaybill_lookup_purpose_enabled', false)
        ) {
            return false;
        }

        if (
            $api->category === 'E-Challan'
            && $purpose === 'business_echallan_lookup'
            && $environment === UlipEnvironment::Production
            && ! (bool) config('ulip.echallan_lookup_purpose_enabled', false)
        ) {
            return false;
        }

        if (
            in_array($api->category, ['SARATHI', 'TGSARATHI'], true)
            && $purpose === 'business_sarathi_verification'
            && $environment === UlipEnvironment::Production
            && ! (bool) config('ulip.sarathi_verification_purpose_enabled', false)
        ) {
            return false;
        }

        if (
            $api->category === 'VAHAN'
            && $purpose === 'business_vahan_lookup'
            && $environment === UlipEnvironment::Production
            && ! (bool) config('ulip.vahan_lookup_purpose_enabled', false)
        ) {
            return false;
        }

        if (
            $api->category === 'Udyam'
            && $purpose === 'business_udyam_verification'
            && $environment === UlipEnvironment::Production
            && ! (bool) config('ulip.udyam_verification_purpose_enabled', false)
        ) {
            return false;
        }

        if (
            $api->category === 'TGVAHAN'
            && $purpose === 'business_tgvahan_lookup'
            && $environment === UlipEnvironment::Production
            && ! (bool) config('ulip.tgvahan_lookup_purpose_enabled', false)
        ) {
            return false;
        }

        $dedicated = self::DEDICATED_APIS[$api->code] ?? null;
        if (
            $dedicated !== null
            && $purpose === $dedicated['purpose']
            && $environment === UlipEnvironment::Production
            && ! (bool) config($dedicated['production_gate'], false)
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

    public function canExecute(User $user, UlipApi|string $api, ?UlipExecutionContext $context = null): bool
    {
        if (! $user->isActive() || $user->trashed()) {
            return false;
        }

        $apiModel = $api instanceof UlipApi
            ? $api
            : UlipApi::query()->where('code', $api)->first();

        if ($apiModel === null) {
            return false;
        }

        $dedicated = self::DEDICATED_APIS[$apiModel->code] ?? null;
        if ($dedicated !== null) {
            return $this->canUseDedicatedApi($user, $context, (string) $apiModel->code, $dedicated['purpose']);
        }

        if ($apiModel->category === 'MCA') {
            return $user->isInternal()
                && $this->internalAuthorization->allows($user, PermissionCodes::INTERNAL_ULIP_MCA_EXECUTE);
        }

        if ($apiModel->category === 'GST') {
            return $this->canUseWorkspaceLookup($user, $context, 'business_gstin_verification');
        }

        if ($apiModel->category === 'E-Way Bill') {
            return $this->canUseWorkspaceLookup($user, $context, 'business_ewaybill_lookup');
        }

        if ($apiModel->category === 'E-Challan') {
            return $this->canUseWorkspaceLookup($user, $context, 'business_echallan_lookup');
        }

        if (in_array($apiModel->category, ['SARATHI', 'TGSARATHI'], true)) {
            return $this->canUseWorkspaceLookup($user, $context, 'business_sarathi_verification');
        }

        if ($apiModel->category === 'Udyam') {
            return $this->canUseWorkspaceLookup($user, $context, 'business_udyam_verification');
        }

        if ($apiModel->category === 'VAHAN') {
            return $this->canUseWorkspaceLookup(
                $user,
                $context,
                'business_vahan_lookup',
                [PermissionCodes::FLEET_DOCUMENT_MANAGE],
            );
        }

        if ($apiModel->category === 'TGVAHAN') {
            return $this->canUseWorkspaceLookup(
                $user,
                $context,
                'business_tgvahan_lookup',
                [PermissionCodes::FLEET_DOCUMENT_MANAGE],
            );
        }

        return $user->isInternal()
            && $this->internalAuthorization->allows($user, PermissionCodes::INTERNAL_ULIP_MANAGE);
    }

    /**
     * @param  list<string>  $extraPermissions
     */
    private function canUseWorkspaceLookup(
        User $user,
        ?UlipExecutionContext $context,
        string $purpose,
        array $extraPermissions = [],
    ): bool {
        if ($user->isInternal()) {
            return $this->internalAuthorization->allows($user, PermissionCodes::INTERNAL_ULIP_MANAGE);
        }

        if (! $user->isCustomer() || $context === null || $context->purpose !== $purpose) {
            return false;
        }

        if ($context->companyId === null) {
            return true;
        }

        $company = Company::query()->whereKey($context->companyId)->whereNull('deleted_at')->first();
        if ($company === null) {
            return false;
        }

        if ($this->companyAccess->isCompanyOwner($user, $company)) {
            return true;
        }

        if ($context->branchId === null) {
            return false;
        }

        $branch = Branch::query()
            ->whereKey($context->branchId)
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->first();

        if ($branch === null) {
            return false;
        }

        if (
            $this->permissions->allowsCustomer($user, PermissionCodes::PLATFORM_CREATE, $company, $branch)
            || $this->permissions->allowsCustomer($user, PermissionCodes::PLATFORM_EDIT, $company, $branch)
        ) {
            return true;
        }

        foreach ($extraPermissions as $permission) {
            if ($this->permissions->allowsCustomer($user, $permission, $company, $branch)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a workspace user holds every permission required by a dedicated API.
     */
    public function allowsDedicatedApi(User $user, string $apiCode, Company $company, Branch $branch): bool
    {
        $dedicated = self::DEDICATED_APIS[$apiCode] ?? null;
        if ($dedicated === null) {
            return false;
        }

        foreach ($dedicated['permissions'] as $permission) {
            if (! $this->permissions->allowsCustomer($user, $permission, $company, $branch)) {
                return false;
            }
        }

        return true;
    }

    private function canUseDedicatedApi(User $user, ?UlipExecutionContext $context, string $apiCode, string $purpose): bool
    {
        if ($user->isInternal()) {
            return $this->internalAuthorization->allows($user, PermissionCodes::INTERNAL_ULIP_MANAGE);
        }

        if ($context === null || $context->purpose !== $purpose || $context->companyId === null || $context->branchId === null) {
            return false;
        }

        $company = Company::query()->whereKey($context->companyId)->whereNull('deleted_at')->first();
        $branch = Branch::query()
            ->whereKey($context->branchId)
            ->where('company_id', $context->companyId)
            ->whereNull('deleted_at')
            ->first();

        return $company !== null && $branch !== null && $this->allowsDedicatedApi($user, $apiCode, $company, $branch);
    }

    public function accessDeniedStatus(User $user): UlipResultStatus
    {
        unset($user);

        return UlipResultStatus::AccessDenied;
    }
}
