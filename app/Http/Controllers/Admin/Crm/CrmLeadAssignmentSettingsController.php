<?php

namespace App\Http\Controllers\Admin\Crm;

use App\Domains\Crm\CrmLeadAssignmentSettings;
use App\Domains\Crm\Exceptions\CrmDomainException;
use App\Domains\Crm\LeadAccess;
use App\Domains\Crm\LeadService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CrmLeadAssignmentSettingsController extends Controller
{
    public function __construct(
        private readonly LeadAccess $leadAccess = new LeadAccess,
        private readonly CrmLeadAssignmentSettings $settings = new CrmLeadAssignmentSettings,
        private readonly LeadService $leads = new LeadService,
    ) {}

    public function edit(Request $request): Response
    {
        $this->authorizeConfigure($request);
        $snapshot = $this->settings->snapshot();

        return Inertia::render('admin/crm/settings', [
            'settings' => $snapshot,
            'assignable_users' => $this->leads->assignableInternalUsers()->map(fn (User $user): array => [
                'id' => (string) $user->id,
                'label' => $user->name !== '' ? $user->name.' · '.$user->email : $user->email,
            ])->values()->all(),
            'update_url' => route('admin.crm.settings.update'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $actor = $this->authorizeConfigure($request);

        $validated = $request->validate([
            'auto_assign_enabled' => ['required', 'boolean'],
            'assign_to_user_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        try {
            $this->settings->update(
                $actor,
                (bool) $validated['auto_assign_enabled'],
                isset($validated['assign_to_user_id']) ? (int) $validated['assign_to_user_id'] : null,
            );
        } catch (CrmDomainException $e) {
            throw ValidationException::withMessages(['assign_to_user_id' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.crm.settings.edit')
            ->with('success', 'CRM assignment settings saved.');
    }

    private function authorizeConfigure(Request $request): User
    {
        $actor = $request->user();
        if (! $actor instanceof User || ! $actor->isInternal() || ! $actor->isActive()) {
            abort(403, 'Internal CRM access required.');
        }

        if (! $this->leadAccess->canConfigureAssignment($actor)) {
            abort(403, 'You are not authorized to configure automatic lead assignment.');
        }

        return $actor;
    }
}
