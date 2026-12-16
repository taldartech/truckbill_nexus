<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Ulip\Concerns;

use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Ulip\Admin\UlipAdminContextFactory;
use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Models\User;
use Illuminate\Http\Request;

trait AuthorizesUlipAdmin
{
    protected function ulipInternalAuth(): InternalAuthorization
    {
        return app(InternalAuthorization::class);
    }

    protected function ulipContextFactory(): UlipAdminContextFactory
    {
        return app(UlipAdminContextFactory::class);
    }

    protected function authorizeUlipView(Request $request): User
    {
        return $this->ulipInternalAuth()->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_ULIP_VIEW,
            PermissionCodes::INTERNAL_ULIP_MANAGE,
        ]);
    }

    protected function authorizeUlipManage(Request $request): User
    {
        return $this->ulipInternalAuth()->authorizeOrAbort(
            $request,
            PermissionCodes::INTERNAL_ULIP_MANAGE,
        );
    }

    protected function authorizeUlipLogs(Request $request): User
    {
        return $this->ulipInternalAuth()->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_ULIP_LOGS,
            PermissionCodes::INTERNAL_ULIP_MANAGE,
        ]);
    }

    protected function authorizeUlipMcaPage(Request $request): User
    {
        return $this->ulipInternalAuth()->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_ULIP_MCA_SEARCH,
            PermissionCodes::INTERNAL_ULIP_VIEW,
            PermissionCodes::INTERNAL_ULIP_MANAGE,
        ]);
    }

    protected function authorizeUlipMcaExecute(Request $request): User
    {
        $actor = $this->ulipInternalAuth()->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_ULIP_MCA_SEARCH,
            PermissionCodes::INTERNAL_ULIP_MCA_EXECUTE,
        ]);

        if (! $this->ulipInternalAuth()->allows($actor, PermissionCodes::INTERNAL_ULIP_MCA_EXECUTE)) {
            abort(403, 'You are not authorized to execute MCA ULIP APIs.');
        }

        return $actor;
    }

    /**
     * @return array<string, mixed>
     */
    protected function ulipSettingsSnapshot(): array
    {
        $environment = (string) config('ulip.environment', 'mock');
        $username = (string) (config('ulip.username') ?? '');
        $password = (string) (config('ulip.password') ?? '');

        return [
            'enabled' => (bool) config('ulip.enabled', false),
            'environment' => $environment,
            'production_enabled' => (bool) config('ulip.production_enabled', false),
            'mca_crm_purpose_enabled' => (bool) config('ulip.mca_crm_purpose_enabled', false),
            'force_mock' => (bool) config('ulip.force_mock', false),
            'credentials_configured' => $username !== '' && $password !== '',
        ];
    }

    protected function internalExecutionContext(User $user, ?string $purpose = null): UlipExecutionContext
    {
        return $this->ulipContextFactory()->forInternalAdmin($user, $purpose);
    }
}
