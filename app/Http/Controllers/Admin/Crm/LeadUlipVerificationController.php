<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Crm;

use App\Domains\Crm\Exceptions\CrmDomainException;
use App\Domains\Crm\LeadAccess;
use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Ulip\Admin\UlipResultPresenter;
use App\Domains\Ulip\Crm\UlipCrmGate;
use App\Domains\Ulip\Crm\UlipLeadIntegrationService;
use App\Domains\Ulip\DTOs\UlipResult;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Http\Controllers\Controller;
use App\Models\Crm\Lead;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class LeadUlipVerificationController extends Controller
{
    public function __construct(
        private readonly InternalAuthorization $internalAuth,
        private readonly UlipLeadIntegrationService $integration,
        private readonly UlipResultPresenter $presenter,
        private readonly UlipCrmGate $crmGate,
        private readonly LeadAccess $leadAccess = new LeadAccess,
    ) {}

    public function verify(Request $request, Lead $lead): RedirectResponse
    {
        $actor = $this->authorizeCrmMca($request, $lead);

        $validated = $request->validate([
            'cin' => ['nullable', 'string', 'max:21'],
        ]);

        try {
            $result = $this->integration->verifyLeadCin($actor, $lead, $validated['cin'] ?? null);
        } catch (CrmDomainException $e) {
            throw ValidationException::withMessages(['cin' => $e->getMessage()]);
        }

        $request->session()->put('lead_ulip_verify_'.$lead->id, $this->presenter->present($result));

        return redirect()
            ->route('admin.crm.leads.show', $lead)
            ->with('info', 'MCA company verification completed.');
    }

    public function apply(Request $request, Lead $lead): RedirectResponse
    {
        $actor = $this->authorizeCrmMca($request, $lead);

        $validated = $request->validate([
            'confirm' => ['accepted'],
            'fields' => ['required', 'array', 'min:1'],
            'fields.*' => ['string', Rule::in(['company_name', 'city', 'state', 'cin'])],
        ]);

        $stored = $request->session()->get('lead_ulip_verify_'.$lead->id);
        if (! is_array($stored)) {
            throw ValidationException::withMessages([
                'fields' => 'Run MCA verification before applying field updates.',
            ]);
        }

        $status = (string) ($stored['status'] ?? '');
        if ($status !== 'success') {
            throw ValidationException::withMessages([
                'fields' => 'Last MCA verification did not succeed.',
            ]);
        }

        try {
            $this->integration->applyVerifiedFields(
                $actor,
                $lead,
                $validated['fields'],
                new UlipResult(
                    status: UlipResultStatus::Success,
                    apiCode: 'MCA_03',
                    data: is_array($stored['data'] ?? null) ? $stored['data'] : null,
                    executionId: (string) ($stored['execution_id'] ?? ''),
                    attemptId: (string) Str::uuid(),
                ),
            );
        } catch (CrmDomainException $e) {
            throw ValidationException::withMessages(['fields' => $e->getMessage()]);
        }

        $request->session()->forget('lead_ulip_verify_'.$lead->id);

        return redirect()
            ->route('admin.crm.leads.show', $lead)
            ->with('success', 'Selected MCA fields were applied to the lead.');
    }

    private function authorizeCrmMca(Request $request, Lead $lead): User
    {
        $actor = $this->internalAuth->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_CRM_EDIT,
            PermissionCodes::INTERNAL_CRM_MANAGE,
        ]);

        if (! $this->internalAuth->allows($actor, PermissionCodes::INTERNAL_ULIP_MCA_EXECUTE)) {
            abort(403, 'MCA execute permission is required.');
        }

        if ($this->crmGate->productionCrmBlocked()) {
            abort(403, 'MCA CRM verification is disabled in production until ULIP MCA CRM purpose is enabled.');
        }

        if (! $this->leadAccess->canMutate($actor, $lead)) {
            abort(403, 'You may only update leads assigned to you.');
        }

        return $actor;
    }
}
