<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch;

use App\Domains\Communications\CommunicationConsentService;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Exceptions\MasterDomainException;
use App\Domains\Master\Support\MasterAccess;
use App\Domains\WhatsApp\WhatsAppDeliveryGate;
use App\Domains\WhatsApp\WhatsAppDocumentService;
use App\Domains\WhatsApp\WhatsAppTemplateService;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Party;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class WhatsAppDocumentController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly WhatsAppDocumentService $documents,
        private readonly WhatsAppDeliveryGate $gate,
        private readonly CommunicationConsentService $consent,
        private readonly MasterAccess $masters,
    ) {}

    public function prepare(Request $request, string $subjectType, string $subjectId, Company $company, Branch $branch): JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $validated = $request->validate(['language' => ['nullable', 'string', 'max:15']]);

        return response()->json($this->documents->prepare(
            $actor,
            $company,
            $branch,
            $subjectType,
            $subjectId,
            $validated['language'] ?? WhatsAppTemplateService::DEFAULT_LANGUAGE,
        ));
    }

    public function send(Request $request, string $subjectType, string $subjectId, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $validated = $request->validate([
            'party_id' => ['required', 'uuid'],
            'language' => ['required', 'string', 'max:15'],
            'hide_freight' => ['required', 'boolean'],
            'consent_confirmed' => ['required', 'boolean'],
            'dedupe_key' => ['required', 'uuid'],
        ]);

        $this->documents->send($actor, $company, $branch, $subjectType, $subjectId, [
            'party_id' => $validated['party_id'],
            'language' => $validated['language'],
            'hide_freight' => $request->boolean('hide_freight'),
            'consent_confirmed' => $request->boolean('consent_confirmed'),
            'dedupe_key' => $validated['dedupe_key'],
        ]);

        return back()->with('success', 'WhatsApp message queued. Its delivery status appears in the communication history.');
    }

    public function recordConsent(Request $request, Party $party, Company $company, Branch $branch): RedirectResponse
    {
        $this->authorizeConsentChange($request, $party, $company, $branch);
        $this->consent->grant($company, CommunicationChannel::WhatsApp, 'party', $party->id, 'WhatsApp consent recorded for '.$party->name);

        return back()->with('success', 'WhatsApp consent recorded.');
    }

    public function withdrawConsent(Request $request, Party $party, Company $company, Branch $branch): RedirectResponse
    {
        $this->authorizeConsentChange($request, $party, $company, $branch);
        $this->consent->withdraw($company, CommunicationChannel::WhatsApp, 'party', $party->id, 'WhatsApp consent withdrawn for '.$party->name);

        return back()->with('success', 'WhatsApp consent withdrawn. Messages waiting to be sent will be cancelled.');
    }

    private function authorizeConsentChange(Request $request, Party $party, Company $company, Branch $branch): void
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        abort_unless($party->company_id === $company->id, 404);
        try {
            $this->masters->assertRecordVisibleInBranch($company, $branch, Party::class, $party->id);
        } catch (MasterDomainException) {
            abort(404);
        }
        abort_unless($this->gate->isAuthorizedSender($company, $branch, $actor), 403, 'You are not authorized to manage WhatsApp consent.');
    }
}
