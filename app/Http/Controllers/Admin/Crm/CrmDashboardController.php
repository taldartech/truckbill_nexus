<?php

namespace App\Http\Controllers\Admin\Crm;

use App\Domains\Crm\CrmDashboardService;
use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Controller;
use App\Models\InternalRoleAssignment;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CrmDashboardController extends Controller
{
    public function __construct(
        private readonly CrmDashboardService $dashboard = new CrmDashboardService,
        private readonly InternalAuthorization $internalAuth = new InternalAuthorization,
    ) {}

    public function __invoke(Request $request): Response
    {
        $actor = $this->assertInternal($request);

        return Inertia::render('admin/crm/dashboard', [
            'metrics' => $this->dashboard->metrics($actor),
            'urls' => [
                'leads' => route('admin.crm.leads.index'),
                'tickets' => route('admin.support.tickets.index'),
                'create_lead' => route('admin.crm.leads.create'),
                'create_ticket' => route('admin.support.tickets.create'),
            ],
        ]);
    }

    private function assertInternal(Request $request): User
    {
        $actor = $request->user();
        if (! $actor instanceof User || ! $actor->isInternal() || ! $actor->isActive()) {
            abort(403, 'Internal CRM access required.');
        }

        $isAdminRole = InternalRoleAssignment::query()
            ->where('user_id', $actor->id)
            ->whereNull('deactivated_at')
            ->whereHas('role', fn ($q) => $q->where('slug', 'internal.admin'))
            ->exists();

        if (! $actor->isSuperAdmin() && ! $isAdminRole && ! $this->internalAuth->allowsAny($actor, [
            PermissionCodes::INTERNAL_CRM_VIEW,
            PermissionCodes::INTERNAL_CRM_CREATE,
            PermissionCodes::INTERNAL_CRM_EDIT,
            PermissionCodes::INTERNAL_CRM_MANAGE,
        ])) {
            abort(403, 'CRM permission required.');
        }

        return $actor;
    }
}
