<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Communications\DocumentCommunicationSummaryService;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\Enums\DataVisibility;
use App\Domains\Consignment\Dependency\CompositeLrDependencyGuard;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\Exceptions\LorryReceiptAuthorizationException;
use App\Domains\Consignment\Exceptions\LorryReceiptConflictException;
use App\Domains\Consignment\Exceptions\LorryReceiptDomainException;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Document\DocumentAttachmentService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\Numbering\DocumentNumberAllocator;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Enums\PartloadMainChallanStatus;
use App\Domains\Partload\PartloadPrimaryOperationResolver;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\Stationery\StationeryLayoutService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Tax\EffectiveGstConfigurationResolver;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Branch\Concerns\PresentsBiltyForm;
use App\Http\Controllers\Branch\Concerns\PresentsDocumentDrawer;
use App\Http\Controllers\Branch\Concerns\ResolvesBranchPrintTemplate;
use App\Http\Controllers\Controller;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucher;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\PrintCalibrationProfile;
use App\Models\PrintStationeryLayout;
use App\Models\User;
use App\Support\Audit\ArchivedAuditLookup;
use App\Support\Money\DecimalMoney;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Independent Partload Booking / Bilty Register, Entry, View, Edit, Cancel, Delete & Print.
 */
class PartloadBiltyController extends Controller
{
    use AuthorizesBranchPanel;
    use PresentsBiltyForm;
    use PresentsDocumentDrawer;
    use ResolvesBranchPrintTemplate;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly LorryReceiptService $lorryReceipts,
        private readonly FreightAmountPresentation $freightPresentation,
        private readonly DocumentAttachmentService $documents,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::LR_VIEW);

        $fromDate = $request->string('from_date')->toString() ?: null;
        $toDate = $request->string('to_date')->toString() ?: null;
        $consignorPartyId = $request->string('consignor_party_id')->toString() ?: null;
        $consigneePartyId = $request->string('consignee_party_id')->toString() ?: null;
        $paymentTerm = $request->string('freight_payment_term')->toString() ?: null;

        if (! $request->hasAny(['from_date', 'to_date', 'q', 'search', 'status', 'consignor_party_id', 'consignee_party_id', 'freight_payment_term', 'all_dates'])) {
            $fromDate = now()->startOfMonth()->toDateString();
            $toDate = now()->endOfMonth()->toDateString();
        }

        $query = $request->string('q')->toString() ?: ($request->string('search')->toString() ?: null);

        $page = $this->lorryReceipts->search(
            company: $company,
            branch: $branch,
            query: $query,
            status: $request->string('status')->toString() ?: null,
            workflowContext: LrWorkflowContext::Partload->value,
            perPage: min(100, max(1, (int) $request->input('per_page', 15))),
            fromDate: $fromDate,
            toDate: $toDate,
            consignorPartyId: $consignorPartyId,
            consigneePartyId: $consigneePartyId,
            freightPaymentTerm: $paymentTerm,
        );

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $partyOptions = app(PartyOptionQuery::class);

        return Inertia::render('partload/bilties/index', [
            'filters' => [
                'q' => $query ?? '',
                'status' => $request->string('status')->toString(),
                'from_date' => $fromDate ?? '',
                'to_date' => $toDate ?? '',
                'consignor_party_id' => $consignorPartyId ?? '',
                'consignee_party_id' => $consigneePartyId ?? '',
                'freight_payment_term' => $paymentTerm ?? '',
            ],
            'defaultDateRange' => [
                'from_date' => now()->startOfMonth()->toDateString(),
                'to_date' => now()->endOfMonth()->toDateString(),
            ],
            'filterOptions' => [
                'consignors' => $partyOptions->forRoles($company, $branch, PartyRoleType::Customer, 300),
                'consignees' => $partyOptions->forRoles($company, $branch, PartyRoleType::Customer, 300),
                'paymentTerms' => collect(PartloadFreightPaymentTerm::cases())
                    ->reject(fn (PartloadFreightPaymentTerm $term): bool => $term === PartloadFreightPaymentTerm::Foc)
                    ->map(fn (PartloadFreightPaymentTerm $term): array => [
                        'value' => $term->value,
                        'label' => $term->label(),
                    ])->values()->all(),
            ],
            'statusOptions' => collect(LrStatus::cases())
                ->reject(fn (LrStatus $status): bool => $status === LrStatus::Cancelled)
                ->map(fn (LrStatus $status): array => [
                    'value' => $status->value,
                    'label' => $status->partloadLabel(),
                ])->values()->all(),
            'permissions' => $this->permissions($actor, $company, $branch, $maySeeFreight),
            'bilties' => [
                'data' => collect($page->items())->map(
                    fn (LorryReceipt $lr): array => $this->listRow($lr, $maySeeFreight, $actor, $company, $branch),
                )->values()->all(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                ],
            ],
            'urls' => [
                'index' => route('branch.partload.bilties.index', absolute: false),
                'create' => route('branch.partload.bilties.create', absolute: false),
                'pending_loading' => route('branch.partload.pending-loading.index', absolute: false),
                'reports' => route('branch.partload.reports.index', absolute: false),
                'archived' => route('branch.trips.archived', ['workflow' => 'partload'], absolute: false),
                'parties_options' => route('branch.parties.options', absolute: false),
            ],
        ]);
    }

    public function create(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::LR_CREATE);

        if (! $this->capabilities()->allowsMutate($company, CompanyCapabilities::PARTLOAD_LR)) {
            return Inertia::render('branch/lorry-receipts/blocked', [
                'reason' => $this->capabilities()->denyMessage($company, CompanyCapabilities::PARTLOAD_LR),
                'urls' => [
                    'index' => route('branch.partload.bilties.index', absolute: false),
                ],
            ]);
        }

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        return Inertia::render('partload/bilties/create', [
            'mode' => 'create',
            'bilty' => null,
            'suggestedLrNumber' => (new DocumentNumberAllocator)->peekNext(
                $company->id,
                DocumentNumberType::LorryReceipt,
                $company->data_visibility === DataVisibility::SharedData
                    ? DocumentNumberScopeType::Company
                    : DocumentNumberScopeType::Branch,
                $branch->id,
            ),
            'formOptions' => $this->biltyFormOptions(
                $company,
                $branch,
                null,
                $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer)['can_create'],
            ),
            'gstSettings' => $this->gstSettingsPayload($company, $branch),
            'paymentTermOptions' => $this->paymentTermOptions(),
            'gstLiabilityOptions' => $this->gstLiabilityOptions(),
            'permissions' => $this->permissions($actor, $company, $branch, $maySeeFreight),
            'urls' => [
                'index' => route('branch.partload.bilties.index', absolute: false),
                'store' => route('branch.partload.bilties.store', absolute: false),
                ...$this->biltyMasterUrls($actor, $company, $branch, $this->access, $this->authorizer),
            ],
        ]);
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::LR_CREATE);

        if (! $this->capabilities()->allowsMutate($company, CompanyCapabilities::PARTLOAD_LR)) {
            abort(403, $this->capabilities()->denyMessage($company, CompanyCapabilities::PARTLOAD_LR));
        }

        $payload = $this->validatedPartloadPayload($request, $company, $branch, forUpdate: false);
        $payload['workflow_context'] = LrWorkflowContext::Partload->value;
        $payload['vehicle_id'] = null;
        $payload['driver_party_id'] = null;

        try {
            $lr = $this->lorryReceipts->create($company, $branch, $actor, $payload);
        } catch (ValidationException $e) {
            throw $e;
        } catch (LorryReceiptAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (LorryReceiptConflictException $e) {
            throw ValidationException::withMessages(['lr_number' => $e->getMessage()]);
        } catch (LorryReceiptDomainException $e) {
            throw ValidationException::withMessages(['lr' => $e->getMessage()]);
        }

        if ($request->boolean('save_and_print')) {
            return redirect()
                ->route('branch.partload.bilties.print', [$lr])
                ->with('success', 'Partload Bilty '.$lr->lr_number.' created.');
        }

        return redirect()
            ->route('branch.partload.bilties.show', [$lr])
            ->with('success', 'Partload Bilty '.$lr->lr_number.' created.');
    }

    public function show(Request $request, LorryReceipt $lorryReceipt, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::LR_VIEW);
        $this->assertPartloadLr($lorryReceipt, $company, $branch);

        $lorryReceipt->load([
            'goodsRows.goodsType',
            'goodsRows.packageType',
            'ewayBills',
            'additionalCharges',
            'consignor',
            'consignee',
            'billingCustomer',
            'fromStation',
            'toStation',
            'referenceByParty',
            'partloadChallanLines.challan.mainChallan',
            'partloadInwardLines.inwardRegister',
            'partloadDeliveryReceipt',
            'brokerInvoiceLines.brokerInvoice',
        ]);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $permissions = $this->permissions($actor, $company, $branch, $maySeeFreight);
        $challan = $lorryReceipt->partloadChallanLines->whereNull('deleted_at')->sortByDesc('created_at')->first()?->challan;
        $mainChallan = $challan?->mainChallan;
        $inward = $lorryReceipt->partloadInwardLines->whereNull('deleted_at')->sortByDesc('created_at')->first()?->inwardRegister;
        $dr = $lorryReceipt->partloadDeliveryReceipt;
        $invoice = $lorryReceipt->brokerInvoiceLines->whereNull('deleted_at')->sortByDesc('created_at')->first()?->brokerInvoice;

        $accountingVouchers = $this->accountingVouchersFor($company, $lorryReceipt);
        $operationResolver = app(PartloadPrimaryOperationResolver::class);
        $nextOperations = $operationResolver->forBiltyOperations(
            $lorryReceipt,
            $actor,
            $company,
            $branch,
            $challan,
            $inward !== null,
            $dr !== null,
            $invoice,
        );
        $primaryOperation = $nextOperations[0] ?? null;

        return Inertia::render('partload/bilties/show', [
            'bilty' => $this->presentPartloadBiltyDetail($lorryReceipt, $maySeeFreight),
            'operationalLinks' => [
                'challan' => $challan !== null ? [
                    'number' => $challan->challan_number,
                    'status' => $challan->status->label(),
                    'url' => route('branch.partload.challans.show', [$challan], absolute: false),
                ] : null,
                'main_challan' => $mainChallan !== null && $mainChallan->status !== PartloadMainChallanStatus::Cancelled
                    ? [
                        'number' => $mainChallan->main_challan_number,
                        'status' => $mainChallan->status->label(),
                        'url' => route('branch.partload.main-challans.show', [$mainChallan], absolute: false),
                    ]
                    : null,
                'inward' => $inward !== null ? [
                    'number' => $inward->inward_number,
                    'url' => route('branch.partload.inwards.show', [$inward], absolute: false),
                ] : null,
                'delivery_receipt' => $dr !== null ? [
                    'number' => $dr->dr_number,
                    'payment_mode' => $dr->payment_mode->label(),
                    'url' => route('branch.partload.delivery-receipts.show', [$dr], absolute: false),
                ] : null,
                'invoice' => $invoice !== null ? [
                    'number' => $invoice->invoice_number,
                    'url' => route('branch.broker.invoices.show', [$invoice], absolute: false),
                ] : null,
            ],
            'primaryOperation' => $primaryOperation,
            'nextOperations' => $nextOperations,
            'accountingVouchers' => $accountingVouchers,
            'permissions' => $permissions,
            'urls' => [
                'index' => route('branch.partload.bilties.index', absolute: false),
                'edit' => $lorryReceipt->status === LrStatus::Pending && $permissions['can_edit']
                    ? route('branch.partload.bilties.edit', [$lorryReceipt], absolute: false)
                    : null,
                'cancel' => $this->canCancel($lorryReceipt, $permissions)
                    ? route('branch.partload.bilties.cancel', [$lorryReceipt], absolute: false)
                    : null,
                'destroy' => $lorryReceipt->status === LrStatus::Pending && $permissions['can_delete']
                    ? route('branch.partload.bilties.destroy', [$lorryReceipt], absolute: false)
                    : null,
                'print' => route('branch.partload.bilties.print', [$lorryReceipt], absolute: false),
            ],
            'documentDrawer' => $this->documentDrawerPayload(
                $actor,
                $company,
                $branch,
                'lorry_receipt',
                $lorryReceipt->id,
                $this->documents,
                [
                    'can_create' => $this->customerAllows($actor, $company, $branch, PermissionCodes::LR_EDIT),
                    'can_edit' => $this->customerAllows($actor, $company, $branch, PermissionCodes::LR_EDIT),
                    'can_delete' => $this->customerAllows($actor, $company, $branch, PermissionCodes::LR_DELETE),
                ],
            ),
            'communication' => app(DocumentCommunicationSummaryService::class)->forSubject(
                actor: $actor,
                company: $company,
                branch: $branch,
                subjectType: 'partload_bilty',
                subjectId: $lorryReceipt->id,
                documentLabel: 'Partload Bilty '.$lorryReceipt->lr_number,
                eventCode: 'partload.bilty.created',
                candidateRecipients: [
                    ['role' => 'customer', 'label' => 'Billing Customer', 'party' => $lorryReceipt->billingCustomer],
                    ['role' => 'consignor', 'label' => 'Consignor', 'party' => $lorryReceipt->consignor],
                    ['role' => 'consignee', 'label' => 'Consignee', 'party' => $lorryReceipt->consignee],
                ],
            ),
        ]);
    }

    public function archivedShow(Request $request, string $lorryReceipt, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::LR_VIEW);

        if (! Str::isUuid($lorryReceipt)) {
            abort(404);
        }

        $lrModel = LorryReceipt::onlyTrashed()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', LrWorkflowContext::Partload->value)
            ->whereKey($lorryReceipt)
            ->with([
                'goodsRows' => fn ($q) => $q->withTrashed()->with(['goodsType', 'packageType']),
                'ewayBills' => fn ($q) => $q->withTrashed(),
                'additionalCharges' => fn ($q) => $q->withTrashed(),
                'consignor' => fn ($q) => $q->withTrashed(),
                'consignee' => fn ($q) => $q->withTrashed(),
                'billingCustomer' => fn ($q) => $q->withTrashed(),
                'fromStation',
                'toStation',
                'referenceByParty' => fn ($q) => $q->withTrashed(),
            ])
            ->first();

        if ($lrModel === null) {
            abort(404);
        }

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $timezone = CompanyBusinessClock::timezone($company);
        $auditMeta = app(ArchivedAuditLookup::class)->forDeletedSubjects($company->id, [
            LorryReceipt::class => [$lrModel->id],
        ]);
        $audit = $auditMeta[LorryReceipt::class.':'.$lrModel->id] ?? null;

        return Inertia::render('partload/bilties/show', [
            'is_archived' => true,
            'archived_info' => [
                'deleted_at' => $lrModel->deleted_at?->timezone($timezone)->format('d-m-Y H:i'),
                'deleted_by_name' => $audit['deleted_by_name'] ?? null,
                'remark' => $audit['remark'] ?? null,
            ],
            'bilty' => $this->presentPartloadBiltyDetail($lrModel, $maySeeFreight),
            'operationalLinks' => [
                'challan' => null,
                'main_challan' => null,
                'inward' => null,
                'delivery_receipt' => null,
                'invoice' => null,
            ],
            'primaryOperation' => null,
            'nextOperations' => [],
            'accountingVouchers' => [],
            'permissions' => [
                'can_view_freight' => $maySeeFreight,
            ],
            'urls' => [
                'index' => route('branch.trips.archived', absolute: false),
                'edit' => null,
                'cancel' => null,
                'destroy' => null,
                'print' => null,
            ],
            'documentDrawer' => null,
            'communication' => null,
        ]);
    }

    public function edit(Request $request, LorryReceipt $lorryReceipt, Company $company, Branch $branch): Response|RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::LR_EDIT);
        $this->assertPartloadLr($lorryReceipt, $company, $branch);

        if (! $this->capabilities()->allowsMutate($company, CompanyCapabilities::PARTLOAD_LR)) {
            abort(403, $this->capabilities()->denyMessage($company, CompanyCapabilities::PARTLOAD_LR));
        }

        if ($lorryReceipt->status !== LrStatus::Pending) {
            return redirect()
                ->route('branch.partload.bilties.show', [$lorryReceipt])
                ->with('error', 'Only pending Partload Bilties can be edited.');
        }

        $lorryReceipt->load([
            'goodsRows.goodsType',
            'goodsRows.packageType',
            'ewayBills',
            'additionalCharges',
            'referenceByParty',
            'consignor',
            'consignee',
            'billingCustomer',
            'fromStation',
            'toStation',
        ]);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        return Inertia::render('partload/bilties/edit', [
            'mode' => 'edit',
            'bilty' => $this->presentPartloadBiltyDetail($lorryReceipt, $maySeeFreight),
            'formOptions' => $this->biltyFormOptions(
                $company,
                $branch,
                null,
                $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer)['can_create'],
            ),
            'gstSettings' => $this->gstSettingsPayload($company, $branch),
            'paymentTermOptions' => $this->paymentTermOptions(),
            'gstLiabilityOptions' => $this->gstLiabilityOptions(),
            'permissions' => $this->permissions($actor, $company, $branch, $maySeeFreight),
            'urls' => [
                'index' => route('branch.partload.bilties.index', absolute: false),
                'show' => route('branch.partload.bilties.show', [$lorryReceipt], absolute: false),
                'update' => route('branch.partload.bilties.update', [$lorryReceipt], absolute: false),
                ...$this->biltyMasterUrls($actor, $company, $branch, $this->access, $this->authorizer),
            ],
        ]);
    }

    public function update(Request $request, LorryReceipt $lorryReceipt, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::LR_EDIT);
        $this->assertPartloadLr($lorryReceipt, $company, $branch);

        if (! $this->capabilities()->allowsMutate($company, CompanyCapabilities::PARTLOAD_LR)) {
            abort(403, $this->capabilities()->denyMessage($company, CompanyCapabilities::PARTLOAD_LR));
        }

        $payload = $this->validatedPartloadPayload($request, $company, $branch, forUpdate: true);
        $payload['workflow_context'] = LrWorkflowContext::Partload->value;
        $payload['vehicle_id'] = null;
        $payload['driver_party_id'] = null;

        try {
            $updated = $this->lorryReceipts->update($lorryReceipt, $actor, $payload);
        } catch (ValidationException $e) {
            throw $e;
        } catch (LorryReceiptAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (LorryReceiptDomainException $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }

        if ($request->boolean('save_and_print')) {
            return redirect()
                ->route('branch.partload.bilties.print', [$updated])
                ->with('success', 'Partload Bilty '.$updated->lr_number.' updated.');
        }

        return redirect()
            ->route('branch.partload.bilties.show', [$updated])
            ->with('success', 'Partload Bilty '.$updated->lr_number.' updated.');
    }

    public function cancel(Request $request, LorryReceipt $lorryReceipt, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::LR_CANCEL);
        $this->assertPartloadLr($lorryReceipt, $company, $branch);

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $this->lorryReceipts->cancel($lorryReceipt, $actor, $validated['remark']);
        } catch (ValidationException $e) {
            throw $e;
        } catch (LorryReceiptAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (LorryReceiptConflictException|LorryReceiptDomainException $e) {
            throw ValidationException::withMessages(['remark' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.partload.bilties.show', [$lorryReceipt])
            ->with('success', 'Partload Bilty cancelled.');
    }

    public function destroy(Request $request, LorryReceipt $lorryReceipt, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::LR_DELETE);
        $this->assertPartloadLr($lorryReceipt, $company, $branch);

        $validated = $request->validate([
            'remark' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        try {
            $this->lorryReceipts->softDelete($lorryReceipt, $actor, $validated['remark']);
        } catch (LorryReceiptAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (LorryReceiptConflictException|LorryReceiptDomainException $e) {
            throw ValidationException::withMessages(['delete' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.partload.bilties.index')
            ->with('success', 'Partload Bilty deleted.');
    }

    public function print(Request $request, LorryReceipt $lorryReceipt, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::LR_VIEW);
        $this->assertPartloadLr($lorryReceipt, $company, $branch);

        $lorryReceipt->load([
            'goodsRows.goodsType',
            'goodsRows.packageType',
            'ewayBills',
            'additionalCharges',
            'consignor',
            'consignee',
            'billingCustomer',
            'fromStation',
            'toStation',
            'referenceByParty',
        ]);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $shell = $this->biltyPrintShellData($lorryReceipt, $company, $branch, $maySeeFreight);

        $stationeryLayouts = PrintStationeryLayout::query()
            ->where('company_id', $company->id)
            ->where('document_type', PrintDocumentType::PartloadBilty->value)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name', 'copies_per_sheet', 'paper_width_mm', 'paper_height_mm', 'orientation']);

        $defaultStationery = app(StationeryLayoutService::class)->resolveDefault(
            $company,
            PrintDocumentType::PartloadBilty->value,
            $branch,
        );

        $calibrations = PrintCalibrationProfile::query()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name', 'printer_label']);

        return $this->renderPrintPage(
            'partload/bilties/print',
            $company,
            $branch,
            PrintDocumentType::PartloadBilty,
            [
                ...$shell,
                'lorryReceipt' => $this->presentPartloadBiltyDetail($lorryReceipt, $maySeeFreight),
                'stationery' => [
                    'layouts' => $stationeryLayouts->map(fn (PrintStationeryLayout $layout): array => [
                        'id' => $layout->id,
                        'name' => $layout->name,
                        'copies_per_sheet' => $layout->copies_per_sheet,
                        'paper_width_mm' => (float) $layout->paper_width_mm,
                        'paper_height_mm' => (float) $layout->paper_height_mm,
                        'orientation' => $layout->orientation,
                    ])->values()->all(),
                    'default_layout_id' => $defaultStationery?->id,
                    'calibrations' => $calibrations->map(fn (PrintCalibrationProfile $profile): array => [
                        'id' => $profile->id,
                        'name' => $profile->name,
                        'printer_label' => $profile->printer_label,
                    ])->values()->all(),
                ],
                'urls' => [
                    'show' => route('branch.partload.bilties.show', [$lorryReceipt], absolute: false),
                    'pdf' => route('branch.documents.pdf', ['partload_bilty', $lorryReceipt->id], absolute: false),
                    'stationery_pdf' => route('branch.documents.stationery-pdf', ['partload_bilty', $lorryReceipt->id], absolute: false),
                ],
            ],
            'partload',
            preserveFallbackPage: true,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedPartloadPayload(
        Request $request,
        Company $company,
        Branch $branch,
        bool $forUpdate,
    ): array {
        $rules = [
            ...$this->partloadBiltyCorePayloadRules($forUpdate),
            'from_station_id' => ['required', 'uuid'],
            'to_station_id' => ['required', 'uuid', 'different:from_station_id'],
            'consignor_party_id' => ['required', 'uuid'],
            'consignee_party_id' => ['required', 'uuid'],
            'goods.*.goods_type_id' => ['required', 'uuid'],
            'freight_payment_term' => ['nullable', Rule::enum(PartloadFreightPaymentTerm::class)],
            'gst_liability_by' => ['nullable', 'string', 'max:32'],
            'less_advance_received' => ['nullable', 'numeric', 'min:0'],
            'advance_payment_mode' => ['nullable', 'string', 'max:16'],
            'cartage_type' => ['nullable', 'string', Rule::in(['Cash', 'Due', 'cash', 'due'])],
            'cartage_account_id' => ['nullable', 'uuid'],
        ];

        if (PartloadFreightPaymentTerm::tryFrom((string) $request->input('freight_payment_term')) === PartloadFreightPaymentTerm::Foc) {
            $rules['goods.*.freight_rate'] = ['required', 'numeric', 'gte:0'];
        }

        $payload = $request->validate($rules, $this->biltyValidationMessages());

        // Partload never accepts an independent billing-customer selection; derive from payment term.
        $payload['billing_customer_party_id'] = $this->resolvePartloadBillingCustomerPartyId(
            freightPaymentTerm: $payload['freight_payment_term'] ?? null,
            consignorPartyId: (string) $payload['consignor_party_id'],
            consigneePartyId: (string) $payload['consignee_party_id'],
            providedBillingCustomerPartyId: null,
        );

        $cartageAmount = 0.0;
        foreach ($payload['additional_charges'] ?? [] as $charge) {
            $description = strtolower(trim((string) ($charge['description'] ?? '')));
            if ($description === 'cartage') {
                $cartageAmount += (float) ($charge['amount'] ?? 0);
            }
        }

        $cartageType = isset($payload['cartage_type']) && (string) $payload['cartage_type'] !== ''
            ? ucfirst(strtolower((string) $payload['cartage_type']))
            : null;
        if ($cartageAmount > 0 && $cartageType === null) {
            throw ValidationException::withMessages([
                'cartage_type' => 'Please select whether cartage is Cash or Due.',
            ]);
        }
        if ($cartageAmount > 0 && $cartageType === 'Due' && empty($payload['cartage_account_id'])) {
            throw ValidationException::withMessages([
                'cartage_account_id' => 'Please select an account for due cartage.',
            ]);
        }
        if ($cartageAmount <= 0) {
            $payload['cartage_type'] = null;
            $payload['cartage_account_id'] = null;
        } else {
            $payload['cartage_type'] = $cartageType;
            if ($cartageType !== 'Due') {
                $payload['cartage_account_id'] = null;
            }
        }

        // When company GST is 0%, GST Liability is not applicable.
        if ((float) $this->gstSettingsPayload($company, $branch)['gst_rate_percent'] <= 0) {
            $payload['gst_liability_by'] = null;
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentPartloadBiltyDetail(LorryReceipt $lorryReceipt, bool $maySeeFreight): array
    {
        $detail = $this->serializeBiltyDetail($lorryReceipt, $this->freightPresentation, $maySeeFreight);
        $detail['status_label'] = $lorryReceipt->status->partloadLabel();

        return $detail;
    }

    private function resolvePartloadBillingCustomerPartyId(
        ?string $freightPaymentTerm,
        string $consignorPartyId,
        string $consigneePartyId,
        ?string $providedBillingCustomerPartyId = null,
    ): string {
        // Partload never accepts an independent billing-customer override; derive from pay mode.
        unset($providedBillingCustomerPartyId);

        $term = PartloadFreightPaymentTerm::tryFrom((string) $freightPaymentTerm)
            ?? PartloadFreightPaymentTerm::ToPay;

        return $term === PartloadFreightPaymentTerm::ToPay
            ? $consigneePartyId
            : $consignorPartyId;
    }

    /**
     * @return array<string, mixed>
     */
    private function listRow(
        LorryReceipt $lr,
        bool $maySeeFreight,
        User $actor,
        Company $company,
        Branch $branch,
    ): array {
        $chargedWeight = '0.000';
        $packagesTotal = 0;
        foreach ($lr->goodsRows as $row) {
            $weight = trim((string) ($row->charged_weight ?? '0'));
            if ($weight !== '' && is_numeric($weight)) {
                $chargedWeight = bcadd($chargedWeight, $weight, 3);
            }
            $packagesTotal += (int) ($row->package_count ?? 0);
        }

        $grossAmount = bcsub(
            bcadd(
                DecimalMoney::normalize($lr->freight_total, 2),
                DecimalMoney::normalize($lr->additional_charges_total, 2),
                2,
            ),
            DecimalMoney::normalize($lr->less_advance_received ?? 0, 2),
            2,
        );

        return [
            'id' => $lr->id,
            'lr_number' => $lr->lr_number,
            'lr_date' => $lr->lr_date?->toDateString(),
            'status' => $lr->status->value,
            'status_label' => $lr->status->partloadLabel(),
            'from_station_name' => $lr->fromStation->name ?? $lr->from_text,
            'to_station_name' => $lr->toStation->name ?? $lr->to_text,
            'consignor_name' => $lr->consignor?->name,
            'consignee_name' => $lr->consignee?->name,
            'billing_customer_name' => $lr->billingCustomer?->name,
            'freight_payment_term' => $lr->freight_payment_term?->value,
            'freight_payment_term_label' => $lr->freight_payment_term?->label(),
            'package_count_total' => $packagesTotal,
            'charged_weight_total' => $chargedWeight,
            'freight_total' => $this->freightPresentation->presentAmount($lr->freight_total, $maySeeFreight),
            'additional_charges_total' => $this->freightPresentation->presentAmount($lr->additional_charges_total, $maySeeFreight),
            'net_amount' => $this->freightPresentation->presentAmount($grossAmount, $maySeeFreight),
            'show_url' => route('branch.partload.bilties.show', [$lr], absolute: false),
            'edit_url' => $lr->status === LrStatus::Pending && $this->customerAllows($actor, $company, $branch, PermissionCodes::LR_EDIT)
                ? route('branch.partload.bilties.edit', [$lr], absolute: false)
                : null,
            'print_url' => route('branch.partload.bilties.print', [$lr], absolute: false),
            'cancel_url' => $this->canCancel($lr, $this->permissions($actor, $company, $branch, $maySeeFreight))
                ? route('branch.partload.bilties.cancel', [$lr], absolute: false)
                : null,
            'destroy_url' => $lr->status === LrStatus::Pending && $this->customerAllows($actor, $company, $branch, PermissionCodes::LR_DELETE)
                ? route('branch.partload.bilties.destroy', [$lr], absolute: false)
                : null,
        ];
    }

    /**
     * @param  array<string, bool>  $permissions
     */
    private function canCancel(LorryReceipt $lr, array $permissions): bool
    {
        return $lr->status !== LrStatus::Cancelled
            && $lr->status !== LrStatus::Delivered
            && $lr->status !== LrStatus::Invoiced
            && $lr->delivered_at === null
            && $permissions['can_cancel']
            && app(CompositeLrDependencyGuard::class)->blockersForCancel($lr) === [];
    }

    /**
     * @return list<array{id: string, voucher_number: string, voucher_type: string, voucher_date: string|null, status: string, show_url: string}>
     */
    private function accountingVouchersFor(Company $company, LorryReceipt $lr): array
    {
        $voucherIds = AccountingPostingLink::query()
            ->where('company_id', $company->id)
            ->where('source_type', LorryReceipt::class)
            ->where('source_id', $lr->id)
            ->whereNotNull('accounting_voucher_id')
            ->pluck('accounting_voucher_id')
            ->unique()
            ->values();

        if ($voucherIds->isEmpty()) {
            return [];
        }

        /** @var list<array{id: string, voucher_number: string, voucher_type: string, voucher_date: string|null, status: string, show_url: string}> $rows */
        $rows = [];
        foreach (
            AccountingVoucher::query()
                ->where('company_id', $company->id)
                ->whereIn('id', $voucherIds->all())
                ->orderByDesc('voucher_date')
                ->get() as $voucher
        ) {
            $rows[] = [
                'id' => (string) $voucher->id,
                'voucher_number' => (string) $voucher->voucher_number,
                'voucher_type' => $voucher->voucher_type->label(),
                'voucher_date' => $voucher->voucher_date->toDateString(),
                'status' => ucfirst($voucher->status->value),
                'show_url' => route('branch.accounting.vouchers.show', [$voucher], absolute: false),
            ];
        }

        return $rows;
    }

    /**
     * @return array{gst_rate_percent: float, gst_exemption_limit: float}
     */
    private function gstSettingsPayload(Company $company, Branch $branch): array
    {
        $effectiveGst = app(EffectiveGstConfigurationResolver::class)->resolve($company, $branch);

        return [
            'gst_rate_percent' => (float) ($effectiveGst->gstRateSnapshot['rate_percent'] ?? 0),
            'gst_exemption_limit' => (float) $effectiveGst->gstExemptionLimit,
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function paymentTermOptions(): array
    {
        $options = [];
        foreach (PartloadFreightPaymentTerm::cases() as $term) {
            // Approved Partload bilty create/edit surface: Paid / To Pay / TBB only.
            // FOC remains in the enum for historical records and backend validation.
            if ($term === PartloadFreightPaymentTerm::Foc) {
                continue;
            }
            $options[] = [
                'value' => $term->value,
                'label' => $term->label(),
            ];
        }

        return $options;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function gstLiabilityOptions(): array
    {
        return [
            ['value' => 'Consignor', 'label' => 'Consignor'],
            ['value' => 'Consignee', 'label' => 'Consignee'],
            ['value' => 'Transporter', 'label' => 'Transporter'],
            ['value' => 'Exempted', 'label' => 'Exempted'],
        ];
    }

    /**
     * @return array{can_view: bool, can_create: bool, can_edit: bool, can_cancel: bool, can_delete: bool, can_view_freight: bool, can_quick_create_catalogues: bool, can_create_masters: bool, can_quick_create_stations: bool}
     */
    private function permissions(User $actor, Company $company, Branch $branch, bool $maySeeFreight): array
    {
        $canCreateMasters = $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer)['can_create'];

        return [
            'can_view' => $this->customerAllows($actor, $company, $branch, PermissionCodes::LR_VIEW),
            'can_create' => $branch->isActive()
                && $this->customerAllows($actor, $company, $branch, PermissionCodes::LR_CREATE),
            'can_edit' => $this->customerAllows($actor, $company, $branch, PermissionCodes::LR_EDIT),
            'can_cancel' => $this->customerAllows($actor, $company, $branch, PermissionCodes::LR_CANCEL),
            'can_delete' => $this->customerAllows($actor, $company, $branch, PermissionCodes::LR_DELETE),
            'can_view_freight' => $maySeeFreight,
            'can_quick_create_catalogues' => $canCreateMasters,
            'can_create_masters' => $canCreateMasters,
            'can_quick_create_stations' => $canCreateMasters,
        ];
    }

    private function capabilities(): CompanyCapabilityResolver
    {
        return app(CompanyCapabilityResolver::class);
    }

    private function assertPermission(User $actor, Company $company, Branch $branch, string $code): void
    {
        if (! $this->customerAllows($actor, $company, $branch, $code)) {
            abort(403, 'Not authorized for Partload Bilty operation.');
        }
    }

    private function customerAllows(User $actor, Company $company, Branch $branch, string $code): bool
    {
        return $this->authorizer->allowsCustomer($actor, $code, $company, $branch);
    }

    private function assertPartloadLr(LorryReceipt $lorryReceipt, Company $company, Branch $branch): void
    {
        if (
            $lorryReceipt->company_id !== $company->id
            || $lorryReceipt->branch_id !== $branch->id
            || $lorryReceipt->workflow_context !== LrWorkflowContext::Partload
        ) {
            abort(404);
        }
    }
}
