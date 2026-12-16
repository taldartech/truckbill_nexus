<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Ulip;

use App\Domains\Crm\Exceptions\CrmDomainException;
use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Ulip\Admin\UlipResultPresenter;
use App\Domains\Ulip\Crm\UlipCrmGate;
use App\Domains\Ulip\Crm\UlipLeadIntegrationService;
use App\Domains\Ulip\Gateway\UlipGateway;
use App\Http\Controllers\Admin\Ulip\Concerns\AuthorizesUlipAdmin;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class UlipMcaSearchController extends Controller
{
    use AuthorizesUlipAdmin;

    public function __construct(
        private readonly UlipGateway $gateway,
        private readonly UlipResultPresenter $presenter,
        private readonly UlipLeadIntegrationService $crmIntegration,
        private readonly InternalAuthorization $internalAuth,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->authorizeUlipMcaPage($request);

        return Inertia::render('admin/ulip/mca/search', $this->baseProps($actor, $request));
    }

    public function company(Request $request): Response
    {
        $actor = $this->authorizeUlipMcaExecute($request);

        $validated = $request->validate([
            'cin' => ['required', 'string', 'max:21'],
        ]);

        $context = $this->internalExecutionContext($actor);
        $result = $this->gateway->execute($context, 'MCA_03', ['cin' => $validated['cin']]);

        return Inertia::render('admin/ulip/mca/search', array_merge($this->baseProps($actor, $request), [
            'company_result' => $this->presenter->present($result),
            'submitted_cin' => $validated['cin'],
        ]));
    }

    public function directors(Request $request): Response
    {
        $actor = $this->authorizeUlipMcaExecute($request);

        $validated = $request->validate([
            'cin' => ['required', 'string', 'max:21'],
        ]);

        $context = $this->internalExecutionContext($actor);
        $result = $this->gateway->execute($context, 'MCA_04', ['cin' => $validated['cin']]);

        return Inertia::render('admin/ulip/mca/search', array_merge($this->baseProps($actor, $request), [
            'directors_result' => $this->presenter->present($result),
            'submitted_cin' => $validated['cin'],
        ]));
    }

    public function director(Request $request): Response
    {
        $actor = $this->authorizeUlipMcaExecute($request);

        $validated = $request->validate([
            'din' => ['required', 'string', 'max:8'],
        ]);

        $context = $this->internalExecutionContext($actor);
        $result = $this->gateway->execute($context, 'MCA_05', ['din' => $validated['din']]);

        return Inertia::render('admin/ulip/mca/search', array_merge($this->baseProps($actor, $request), [
            'director_result' => $this->presenter->present($result),
            'submitted_din' => $validated['din'],
        ]));
    }

    public function addToLead(Request $request): RedirectResponse
    {
        $actor = $this->authorizeUlipMcaExecute($request);

        if (! $this->internalAuth->allows($actor, PermissionCodes::INTERNAL_CRM_CREATE)) {
            abort(403, 'CRM create permission is required to add MCA results to a lead.');
        }

        $validated = $request->validate([
            'confirm' => ['required', 'boolean'],
            'cin' => ['required', 'string', 'max:21'],
            'company_name' => ['required', 'string', 'max:255'],
        ]);

        try {
            $outcome = $this->crmIntegration->addToLeadFromMca($actor, $validated);
        } catch (CrmDomainException $e) {
            throw ValidationException::withMessages(['cin' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.crm.leads.show', $outcome['lead'])
            ->with('success', $outcome['redirect_message']);
    }

    /**
     * @return array<string, mixed>
     */
    private function baseProps(User $actor, Request $request): array
    {
        return [
            'canExecute' => $this->internalAuth->allows($actor, PermissionCodes::INTERNAL_ULIP_MCA_EXECUTE),
            'canAddToLead' => $this->internalAuth->allows($actor, PermissionCodes::INTERNAL_CRM_CREATE),
            'production_crm_blocked' => app(UlipCrmGate::class)->productionCrmBlocked(),
            'settings' => $this->ulipSettingsSnapshot(),
            'urls' => [
                'company' => route('admin.ulip.mca.company'),
                'directors' => route('admin.ulip.mca.directors'),
                'director' => route('admin.ulip.mca.director'),
                'add_to_lead' => route('admin.ulip.mca.add-to-lead'),
            ],
            'happy_path_hint' => [
                'cin' => 'U01100AP2018PTC107442',
                'din' => '09597232',
            ],
            'company_result' => $request->session()->get('company_result'),
            'directors_result' => $request->session()->get('directors_result'),
            'director_result' => $request->session()->get('director_result'),
            'submitted_cin' => $request->old('cin'),
            'submitted_din' => $request->old('din'),
        ];
    }
}
