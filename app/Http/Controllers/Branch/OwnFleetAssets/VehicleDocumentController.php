<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch\OwnFleetAssets;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Master\Vehicle\VehicleOptionQuery;
use App\Domains\OwnFleetAssets\Documents\VehicleDocumentReminderService;
use App\Domains\OwnFleetAssets\Documents\VehicleDocumentService;
use App\Domains\OwnFleetAssets\Documents\VehicleDocumentTypeService;
use App\Domains\OwnFleetAssets\Enums\DocumentCompliancePolicy;
use App\Domains\OwnFleetAssets\Enums\VehicleDocumentStatus;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\PaymentMode;
use App\Models\User;
use App\Models\VehicleDocument;
use App\Models\VehicleDocumentType;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class VehicleDocumentController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly VehicleDocumentService $documents,
        private readonly VehicleDocumentTypeService $types,
        private readonly VehicleDocumentReminderService $reminders,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanView($actor, $company, $branch);

        $filters = [
            'q' => $request->string('q')->toString(),
            'vehicle_id' => $request->string('vehicle_id')->toString(),
            'vehicle_document_type_id' => $request->string('vehicle_document_type_id')->toString(),
            'status' => $request->string('status')->toString(),
            'expiry_from' => $request->string('expiry_from')->toString(),
            'expiry_to' => $request->string('expiry_to')->toString(),
            'include_superseded' => $request->boolean('include_superseded'),
        ];

        $page = $this->documents->search(
            $actor,
            $company,
            $branch,
            $filters,
            perPage: min(100, max(10, (int) $request->input('per_page', 25))),
        );

        $today = CompanyBusinessClock::now($company)->startOfDay();
        $canManage = $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_DOCUMENT_MANAGE, $company, $branch);
        $canViewAmounts = $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_VIEW_FREIGHT, $company, $branch)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_EXPENSE_VIEW, $company, $branch);

        $documentTypes = $this->types->listForCompany($actor, $company, $branch);
        $vehicles = app(VehicleOptionQuery::class)->forBranch(
            $company,
            $branch,
            limit: 100,
            ownerships: [VehicleOwnership::Own],
            activeOnly: false,
        );

        $vendors = app(PartyOptionQuery::class)->forRoles(
            $company,
            $branch,
            [PartyRoleType::GeneralVendor, PartyRoleType::Transporter],
            150,
        );

        $bankAccounts = BankCashAccount::query()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name', 'account_kind'])
            ->map(fn (BankCashAccount $acc): array => [
                'id' => $acc->id,
                'name' => $acc->name,
                'account_type' => (string) $acc->account_kind,
            ])
            ->values()
            ->all();

        $paymentModes = PaymentMode::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get(['code', 'name'])
            ->map(fn (PaymentMode $mode): array => [
                'value' => $mode->code,
                'label' => $mode->name,
            ])
            ->values()
            ->all();

        $summary = $this->documents->summaryCounts($company);
        if (! $canViewAmounts) {
            $summary['total_amount'] = null;
        }

        return Inertia::render('branch/fleet/documents/index', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'today' => $today->toDateString(),
            'permissions' => [
                'can_manage' => $canManage,
                'can_view_amounts' => $canViewAmounts,
            ],
            'filters' => [
                ...$filters,
                'include_superseded' => (bool) $filters['include_superseded'],
            ],
            'summary' => $summary,
            'documents' => [
                'data' => collect($page->items())
                    ->map(fn (VehicleDocument $doc): array => $this->presentDocument($doc, $company, $branch, $today, $canViewAmounts))
                    ->values()
                    ->all(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                ],
            ],
            'documentTypes' => $documentTypes
                ->map(fn (VehicleDocumentType $t): array => $this->presentDocumentType($t, $company, $branch))
                ->values()
                ->all(),
            'statusOptions' => array_map(
                static fn (VehicleDocumentStatus $s): array => ['value' => $s->value, 'label' => $s->label()],
                VehicleDocumentStatus::cases(),
            ),
            'compliancePolicies' => array_map(
                static fn (DocumentCompliancePolicy $p): array => ['value' => $p->value, 'label' => $p->label()],
                DocumentCompliancePolicy::cases(),
            ),
            'vehicles' => $vehicles,
            'vendors' => $vendors,
            'bankAccounts' => $bankAccounts,
            'paymentModes' => $paymentModes,
            'links' => [
                'index' => route('branch.fleet.documents.index', absolute: false),
                'store' => route('branch.fleet.documents.store', absolute: false),
                'typesStore' => route('branch.fleet.document-types.store', absolute: false),
            ],
        ]);
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanManage($actor, $company, $branch);

        $validated = $request->validate([
            'vehicle_id' => ['required', 'uuid'],
            'vehicle_document_type_id' => ['required', 'uuid'],
            'document_number' => ['nullable', 'string', 'max:64'],
            'issuing_authority' => ['nullable', 'string', 'max:150'],
            'issue_date' => ['nullable', 'date'],
            'effective_date' => ['nullable', 'date'],
            'expiry_date' => ['nullable', 'date'],
            'document_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
            'vendor_party_id' => ['nullable', 'uuid'],
            'payment_status' => ['nullable', Rule::in(['na', 'unpaid', 'paid'])],
            'payment_mode' => ['nullable', 'string', 'max:32'],
            'bank_cash_account_id' => ['nullable', 'uuid'],
            'reminder_days_override' => ['nullable'],
            'is_renewal_pending' => ['sometimes', 'boolean'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'file' => ['nullable', 'file', 'max:2048', 'mimes:pdf,jpg,jpeg,png,webp'],
        ]);

        $this->documents->register(
            $actor,
            $company,
            $branch,
            $validated,
            $request->file('file'),
        );

        return back()->with('success', 'Vehicle document registered.');
    }

    public function renew(Request $request, VehicleDocument $document, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanManage($actor, $company, $branch);

        $validated = $request->validate([
            'document_number' => ['nullable', 'string', 'max:64'],
            'issuing_authority' => ['nullable', 'string', 'max:150'],
            'issue_date' => ['nullable', 'date'],
            'effective_date' => ['nullable', 'date'],
            'expiry_date' => ['nullable', 'date'],
            'document_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
            'vendor_party_id' => ['nullable', 'uuid'],
            'payment_status' => ['nullable', Rule::in(['na', 'unpaid', 'paid'])],
            'payment_mode' => ['nullable', 'string', 'max:32'],
            'bank_cash_account_id' => ['nullable', 'uuid'],
            'reminder_days_override' => ['nullable'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'file' => ['nullable', 'file', 'max:2048', 'mimes:pdf,jpg,jpeg,png,webp'],
        ]);

        $this->documents->renew(
            $actor,
            $company,
            $branch,
            $document,
            $validated,
            $request->file('file'),
        );

        return back()->with('success', 'Vehicle document renewed and previous version preserved.');
    }

    public function renewalPending(Request $request, VehicleDocument $document, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanManage($actor, $company, $branch);

        $validated = $request->validate([
            'is_renewal_pending' => ['required', 'boolean'],
            'remark' => ['required', 'string', 'max:1000'],
        ]);

        $this->documents->setRenewalPending(
            $actor,
            $company,
            $branch,
            $document,
            (bool) $validated['is_renewal_pending'],
            $validated['remark'],
        );

        return back()->with('success', 'Document renewal status updated.');
    }

    public function update(Request $request, VehicleDocument $document, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanManage($actor, $company, $branch);

        $validated = $request->validate([
            'document_number' => ['nullable', 'string', 'max:64'],
            'issuing_authority' => ['nullable', 'string', 'max:150'],
            'issue_date' => ['nullable', 'date'],
            'effective_date' => ['nullable', 'date'],
            'expiry_date' => ['nullable', 'date'],
            'document_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
            'vendor_party_id' => ['nullable', 'uuid'],
            'payment_status' => ['nullable', Rule::in(['na', 'unpaid', 'paid'])],
            'payment_mode' => ['nullable', 'string', 'max:32'],
            'bank_cash_account_id' => ['nullable', 'uuid'],
            'reminder_days_override' => ['nullable'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'remark' => ['required', 'string', 'max:1000'],
            'file' => ['nullable', 'file', 'max:2048', 'mimes:pdf,jpg,jpeg,png,webp'],
        ]);

        $this->documents->update(
            $actor,
            $company,
            $branch,
            $document,
            $validated,
            $validated['remark'],
            $request->file('file'),
        );

        return back()->with('success', 'Vehicle document updated.');
    }

    public function destroy(Request $request, VehicleDocument $document, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanManage($actor, $company, $branch);

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:1000'],
        ]);

        $this->documents->softDelete($actor, $company, $branch, $document, $validated['remark']);

        return back()->with('success', 'Vehicle document removed.');
    }

    public function history(Request $request, VehicleDocument $document, Company $company, Branch $branch): JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanView($actor, $company, $branch);

        $today = CompanyBusinessClock::now($company)->startOfDay();
        $canViewAmounts = $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_VIEW_FREIGHT, $company, $branch)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_EXPENSE_VIEW, $company, $branch);

        $versions = $this->documents->versionHistory($actor, $company, $branch, $document);

        return response()->json([
            'versions' => $versions
                ->map(fn (VehicleDocument $v): array => $this->presentDocument($v, $company, $branch, $today, $canViewAmounts))
                ->values()
                ->all(),
            'reminder_schedule' => $this->reminders->previewSchedule($document->loadMissing('documentType'), $today),
        ]);
    }

    public function storeType(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanManage($actor, $company, $branch);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => ['nullable', 'string', 'max:64'],
            'is_expiry_applicable' => ['sometimes', 'boolean'],
            'is_expiry_required' => ['sometimes', 'boolean'],
            'is_number_required' => ['sometimes', 'boolean'],
            'is_attachment_required' => ['sometimes', 'boolean'],
            'reminder_days' => ['nullable'],
            'compliance_policy' => ['required', Rule::enum(DocumentCompliancePolicy::class)],
            'is_active' => ['sometimes', 'boolean'],
            'remark' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->types->create($actor, $company, $branch, $validated);

        return back()->with('success', 'Vehicle document type created.');
    }

    public function updateType(Request $request, VehicleDocumentType $documentType, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanManage($actor, $company, $branch);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'is_expiry_applicable' => ['sometimes', 'boolean'],
            'is_expiry_required' => ['sometimes', 'boolean'],
            'is_number_required' => ['sometimes', 'boolean'],
            'is_attachment_required' => ['sometimes', 'boolean'],
            'reminder_days' => ['nullable'],
            'compliance_policy' => ['sometimes', Rule::enum(DocumentCompliancePolicy::class)],
            'is_active' => ['sometimes', 'boolean'],
            'remark' => ['required', 'string', 'max:1000'],
        ]);

        $this->types->update($actor, $company, $branch, $documentType, $validated, $validated['remark']);

        return back()->with('success', 'Vehicle document type updated.');
    }

    public function destroyType(Request $request, VehicleDocumentType $documentType, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanManage($actor, $company, $branch);

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:1000'],
        ]);

        $this->types->softDelete($actor, $company, $branch, $documentType, $validated['remark']);

        return back()->with('success', 'Vehicle document type deleted.');
    }

    /**
     * @return array<string, mixed>
     */
    private function presentDocument(
        VehicleDocument $doc,
        Company $company,
        Branch $branch,
        CarbonImmutable $today,
        bool $canViewAmounts,
    ): array {
        $status = $doc->derivedStatus($today);
        $attachment = $doc->attachment;
        $storedFile = $attachment?->storedFile;

        $docType = $doc->documentType;

        return [
            'id' => $doc->id,
            'vehicle_id' => $doc->vehicle_id,
            'vehicle_registration_number' => $doc->vehicle?->registration_number,
            'vehicle_url' => $doc->vehicle !== null ? route('branch.vehicles.show', [$doc->vehicle], absolute: false) : null,
            'vehicle_document_type_id' => $doc->vehicle_document_type_id,
            'document_type_name' => $docType->name,
            'document_type_code' => $docType->code,
            'is_expiry_applicable' => (bool) $docType->is_expiry_applicable,
            'document_number' => $doc->document_number,
            'issuing_authority' => $doc->issuing_authority,
            'issue_date' => $doc->issue_date?->toDateString(),
            'effective_date' => $doc->effective_date?->toDateString(),
            'expiry_date' => $doc->expiry_date?->toDateString(),
            'days_until_expiry' => $doc->daysUntilExpiry($today),
            'status' => $status->value,
            'status_label' => $status->label(),
            'status_tone' => $status->tone(),
            'version' => (int) $doc->version,
            'is_current' => (bool) $doc->is_current,
            'is_renewal_pending' => (bool) $doc->is_renewal_pending,
            'superseded_at' => $doc->superseded_at?->toIso8601String(),
            'document_amount' => $canViewAmounts && $doc->document_amount !== null ? (string) $doc->document_amount : null,
            'vendor_party_id' => $doc->vendor_party_id,
            'vendor_name' => $doc->vendor?->name,
            'payment_status' => $canViewAmounts ? $doc->payment_status : null,
            'payment_mode' => $canViewAmounts ? $doc->payment_mode : null,
            'bank_cash_account_id' => $canViewAmounts ? $doc->bank_cash_account_id : null,
            'reminder_days' => $doc->effectiveReminderDays(),
            'reminder_days_override' => $doc->reminder_days_override,
            'remarks' => $doc->remarks,
            'attachment' => $attachment === null ? null : [
                'id' => $attachment->id,
                'original_name' => $storedFile?->original_name,
                'is_downloadable' => $storedFile?->isDownloadable() ?? false,
                'download_url' => $storedFile !== null && $storedFile->isDownloadable()
                    ? route('branch.documents.download', [
                        'company' => $company,
                        'branch' => $branch,
                        'attachment' => $attachment->id,
                    ], absolute: false)
                    : null,
            ],
            'links' => [
                'renew' => route('branch.fleet.documents.renew', ['document' => $doc], absolute: false),
                'renewalPending' => route('branch.fleet.documents.renewal-pending', ['document' => $doc], absolute: false),
                'update' => route('branch.fleet.documents.update', ['document' => $doc], absolute: false),
                'destroy' => route('branch.fleet.documents.destroy', ['document' => $doc], absolute: false),
                'history' => route('branch.fleet.documents.history', ['document' => $doc], absolute: false),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentDocumentType(VehicleDocumentType $type, Company $company, Branch $branch): array
    {
        return [
            'id' => $type->id,
            'code' => $type->code,
            'name' => $type->name,
            'is_expiry_applicable' => (bool) $type->is_expiry_applicable,
            'is_expiry_required' => (bool) $type->is_expiry_required,
            'is_number_required' => (bool) $type->is_number_required,
            'is_attachment_required' => (bool) $type->is_attachment_required,
            'reminder_days' => $type->normalizedReminderDays(),
            'compliance_policy' => $type->compliance_policy->value,
            'compliance_policy_label' => $type->compliance_policy->label(),
            'is_system_default' => (bool) $type->is_system_default,
            'is_active' => (bool) $type->is_active,
            'links' => [
                'update' => route('branch.fleet.document-types.update', ['documentType' => $type], absolute: false),
                'destroy' => route('branch.fleet.document-types.destroy', ['documentType' => $type], absolute: false),
            ],
        ];
    }

    private function assertCanView(User $actor, Company $company, Branch $branch): void
    {
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_DOCUMENT_VIEW, $company, $branch)
            && ! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_DOCUMENT_MANAGE, $company, $branch)) {
            abort(403);
        }
    }

    private function assertCanManage(User $actor, Company $company, Branch $branch): void
    {
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_DOCUMENT_MANAGE, $company, $branch)) {
            abort(403);
        }
    }
}
