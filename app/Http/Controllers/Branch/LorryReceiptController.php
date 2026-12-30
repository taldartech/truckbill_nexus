<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\LinkedBilty\LinkedBiltyGroupService;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Communications\DocumentCommunicationSummaryService;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\Enums\DataVisibility;
use App\Domains\Consignment\Dependency\CompositeLrDependencyGuard;
use App\Domains\Consignment\Enums\FreightRateSemantics;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\GstPayableBySelection;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\Exceptions\LorryReceiptAuthorizationException;
use App\Domains\Consignment\Exceptions\LorryReceiptConflictException;
use App\Domains\Consignment\Exceptions\LorryReceiptDomainException;
use App\Domains\Consignment\LorryReceiptOperationalStatusService;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Consignment\LrVehicleClassificationService;
use App\Domains\Consignment\LrWorkflowContextResolver;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceAccess;
use App\Domains\Document\DocumentAttachmentService;
use App\Domains\Document\DocumentParentTypes;
use App\Domains\Document\DocumentTypeCatalog;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Numbering\DocumentNumberAllocator;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleet\Trip\Exceptions\TripAuthorizationException;
use App\Domains\OwnFleet\Trip\OwnFleetBiltyTripOrchestrator;
use App\Domains\OwnFleet\Trip\TripService;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\OwnFleetBiltyDeclaredValue;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Branch\Concerns\PresentsBiltyForm;
use App\Http\Controllers\Branch\Concerns\PresentsDocumentDrawer;
use App\Http\Controllers\Branch\Concerns\ResolvesBranchPrintTemplate;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\DocumentAttachment;
use App\Models\DriverAdvanceEntry;
use App\Models\LorryReceipt;
use App\Models\Trip;
use App\Models\TripRouteLeg;
use App\Models\User;
use App\Support\Audit\ArchivedAuditLookup;
use App\Support\Audit\AuditHistoryLink;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Presentation\FtlInvoicePresentation;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Branch Unified LR Inertia UI (Phase 4 Batch E).
 */
class LorryReceiptController extends Controller
{
    use AuthorizesBranchPanel;
    use PresentsBiltyForm;
    use PresentsDocumentDrawer;
    use ResolvesBranchPrintTemplate;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly LorryReceiptService $lorryReceipts,
        private readonly LrWorkflowContextResolver $contextResolver,
        private readonly LrVehicleClassificationService $vehicleClassification,
        private readonly TripService $trips,
        private readonly OwnFleetBiltyTripOrchestrator $ownFleetBiltyTrip,
        private readonly LorryReceiptOperationalStatusService $lrOperationalStatus,
        private readonly LorryHireService $lorryHires,
        private readonly FreightAmountPresentation $freightPresentation,
        private readonly DocumentAttachmentService $documents,
        private readonly CoreModuleEntitlementResolver $moduleEntitlements = new CoreModuleEntitlementResolver,
        private readonly LinkedBiltyGroupService $linkedBilties = new LinkedBiltyGroupService,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response|RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::LR_VIEW);

        $ownership = $request->string('ownership')->toString() ?: null;
        $workflowContext = $request->string('workflow_context')->toString() ?: null;

        if ($workflowContext === LrWorkflowContext::Partload->value
            || (! $this->capabilities()->allowsRead($company, CompanyCapabilities::LR_UNIFIED)
                && $this->capabilities()->allowsRead($company, CompanyCapabilities::PARTLOAD_LR))) {
            return redirect()->route('branch.partload.bilties.index');
        }

        $lrNumber = $request->string('lr_number')->toString() ?: null;
        $customerPartyId = $request->string('customer_party_id')->toString() ?: null;
        $transporterPartyId = $request->string('transporter_party_id')->toString() ?: null;
        $vehicleId = $request->string('vehicle_id')->toString() ?: null;
        $fromDate = $request->string('from_date')->toString() ?: null;
        $toDate = $request->string('to_date')->toString() ?: null;
        $consignorPartyId = $request->string('consignor_party_id')->toString() ?: null;
        $consigneePartyId = $request->string('consignee_party_id')->toString() ?: null;

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $allowedSortFields = [
            'lr_date',
            'lr_number',
            'customer_name',
            'consignor_name',
            'consignee_name',
            'vehicle_registration',
            'charged_weight_total',
            'freight_rate',
            'freight_total',
        ];
        $requestedSortBy = $request->string('sort_by')->toString();
        $sortBy = in_array($requestedSortBy, $allowedSortFields, true) ? $requestedSortBy : 'lr_date';
        if (! $maySeeFreight && in_array($sortBy, ['freight_rate', 'freight_total'], true)) {
            $sortBy = 'lr_date';
        }
        $sortDir = strtolower($request->string('sort_dir')->toString()) === 'asc' ? 'asc' : 'desc';

        $withoutLorryHire = $request->boolean('without_lorry_hire');
        $status = $withoutLorryHire
            ? LrStatus::Pending->value
            : ($request->string('status')->toString() ?: null);

        $page = $this->lorryReceipts->search(
            company: $company,
            branch: $branch,
            query: $request->string('q')->toString() ?: null,
            status: $status,
            workflowContext: $workflowContext,
            ownership: $ownership,
            withoutLorryHire: $withoutLorryHire,
            perPage: min(100, max(1, (int) $request->input('per_page', 15))),
            fromDate: $fromDate,
            toDate: $toDate,
            consignorPartyId: $consignorPartyId,
            consigneePartyId: $consigneePartyId,
            workflowContexts: [LrWorkflowContext::Broker->value, LrWorkflowContext::OwnFleet->value],
            lrNumber: $lrNumber,
            customerPartyId: $customerPartyId,
            transporterPartyId: $transporterPartyId,
            vehicleId: $vehicleId,
            sortBy: $sortBy,
            sortDir: $sortDir,
        );

        $permissions = $this->lrPermissions($actor, $company, $branch, $maySeeFreight);

        $pageItems = collect($page->items());
        $podCountsByLr = [];
        if ($pageItems->isNotEmpty()) {
            $podRows = DocumentAttachment::query()
                ->where('company_id', $company->id)
                ->where('parent_type', DocumentParentTypes::LORRY_RECEIPT)
                ->whereIn('parent_id', $pageItems->pluck('id')->all())
                ->where('document_type', DocumentTypeCatalog::POD)
                ->where('is_current', true)
                ->whereNull('deleted_at')
                ->get(['parent_id']);

            foreach ($podRows as $podRow) {
                $podCountsByLr[$podRow->parent_id] = ($podCountsByLr[$podRow->parent_id] ?? 0) + 1;
            }
        }

        return Inertia::render('branch/lorry-receipts/index', [
            'filters' => [
                'q' => $request->string('q')->toString(),
                'lr_number' => $lrNumber ?? '',
                'customer_party_id' => $customerPartyId ?? '',
                'transporter_party_id' => $transporterPartyId ?? '',
                'vehicle_id' => $vehicleId ?? '',
                'status' => $status ?? '',
                'workflow_context' => $request->string('workflow_context')->toString(),
                'ownership' => $ownership ?? '',
                'without_lorry_hire' => $withoutLorryHire ? '1' : '',
                'from_date' => $fromDate ?? '',
                'to_date' => $toDate ?? '',
                'consignor_party_id' => $consignorPartyId ?? '',
                'consignee_party_id' => $consigneePartyId ?? '',
                'sort_by' => $sortBy,
                'sort_dir' => $sortDir,
            ],
            'defaultDateRange' => [
                'from_date' => CompanyBusinessClock::now($company)->startOfMonth()->toDateString(),
                'to_date' => CompanyBusinessClock::today($company),
            ],
            'filterOptions' => $this->lorryReceipts->registerFilterOptions(
                $company,
                $branch,
                [LrWorkflowContext::Broker->value, LrWorkflowContext::OwnFleet->value],
            ),
            'permissions' => $permissions,
            'statusOptions' => collect(LrStatus::cases())
                ->reject(fn (LrStatus $status): bool => $status === LrStatus::Cancelled)
                ->map(fn (LrStatus $status): array => [
                    'value' => $status->value,
                    'label' => $status->label(),
                ])->values()->all(),
            'contextOptions' => $this->contextOptions($company),
            'createAction' => $permissions['can_create']
                ? $this->createActionPayload($company, $actor, $branch)
                : null,
            'linkedCreateUrl' => $permissions['can_create'] && $this->canCreateLinkedBilty($actor, $company, $branch)
                ? route('branch.broker.linked-bilties.create', absolute: false)
                : null,
            'lorryReceipts' => [
                'data' => $pageItems->map(
                    fn (LorryReceipt $lr): array => $this->listPayload($lr, $maySeeFreight, $actor, $company, $branch, $podCountsByLr[$lr->id] ?? 0),
                )->values()->all(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                ],
            ],
            'urls' => [
                'index' => route('branch.lorry-receipts.index', absolute: false),
                'create' => route('branch.lorry-receipts.create', absolute: false),
                'archived_trips' => (
                    app(CompanyCapabilityResolver::class)->allowsRead($company, CompanyCapabilities::OWNFLEET_TRIPS)
                    && $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_VIEW, $company, $branch)
                ) || (
                    app(CompanyCapabilityResolver::class)->allowsRead($company, CompanyCapabilities::BROKER_LR)
                    && $this->authorizer->allowsCustomer($actor, PermissionCodes::LR_VIEW, $company, $branch)
                )
                    ? route('branch.trips.archived', absolute: false)
                    : null,
            ],
        ]);
    }

    public function create(Request $request, Company $company, Branch $branch): Response|RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::LR_CREATE);

        $origin = $this->requestOrigin($request);
        if ($this->contextResolver->parseOrigin($origin) === LrWorkflowContext::Partload
            || (! $this->contextResolver->hasTruckWorkflow($company)
                && $this->contextResolver->hasPartloadWorkflow($company))) {
            return redirect()->route('branch.partload.bilties.create');
        }

        $resolution = $this->contextResolver->resolveForCreate($company, $actor, $branch, $origin);

        if ($resolution['status'] === 'blocked') {
            return Inertia::render('branch/lorry-receipts/blocked', [
                'reason' => $resolution['reason'],
                'urls' => [
                    'index' => route('branch.lorry-receipts.index', absolute: false),
                ],
            ]);
        }

        return Inertia::render('branch/lorry-receipts/create', [
            'mode' => 'create',
            'formMode' => LrWorkflowContextResolver::FORM_TRUCK,
            'workflowContext' => null,
            'contextLabel' => 'Lorry Receipt',
            'lorryReceipt' => null,
            'suggestedLrNumber' => (new DocumentNumberAllocator)->peekNext(
                $company->id,
                DocumentNumberType::LorryReceipt,
                $company->data_visibility === DataVisibility::SharedData
                    ? DocumentNumberScopeType::Company
                    : DocumentNumberScopeType::Branch,
                $branch->id,
            ),
            'formOptions' => $this->formOptions($company, $branch, $actor, LrWorkflowContextResolver::FORM_TRUCK),
            'permissions' => $this->lrPermissions(
                $actor,
                $company,
                $branch,
                $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch),
            ),
            'urls' => [
                'index' => route('branch.lorry-receipts.index', absolute: false),
                'store' => route('branch.lorry-receipts.store', absolute: false),
                ...$this->biltyMasterUrls($actor, $company, $branch, $this->access, $this->authorizer),
            ],
        ]);
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::LR_CREATE);

        $formMode = strtolower(trim((string) $request->input('form_mode', '')));
        $requestedContext = strtolower(trim((string) $request->input('workflow_context', '')));
        $origin = $this->requestOrigin($request);
        if ($formMode === LrWorkflowContextResolver::FORM_PARTLOAD
            || $requestedContext === LrWorkflowContext::Partload->value
            || $this->contextResolver->parseOrigin($origin) === LrWorkflowContext::Partload) {
            throw ValidationException::withMessages([
                'form_mode' => 'Partload Bilties must be created from Partload Bilty.',
            ]);
        }

        $resolution = $this->contextResolver->resolveForCreate(
            $company,
            $actor,
            $branch,
            $formMode === LrWorkflowContextResolver::FORM_TRUCK ? null : $origin,
        );

        if ($resolution['status'] !== 'ready') {
            throw ValidationException::withMessages([
                'form_mode' => $resolution['reason'],
            ]);
        }

        $payload = $this->validatedPayload($request);
        $vehicleId = (string) ($payload['vehicle_id'] ?? '');
        if ($vehicleId === '') {
            throw ValidationException::withMessages([
                'vehicle_id' => 'Vehicle is required.',
            ]);
        }

        $classified = $this->vehicleClassification->resolveFromVehicleId($company, $branch, $vehicleId);
        $resolvedContext = $classified['context'];

        if (
            array_key_exists('workflow_context', $payload)
            && filled($payload['workflow_context'])
            && (string) $payload['workflow_context'] !== $resolvedContext->value
        ) {
            throw ValidationException::withMessages([
                'workflow_context' => 'Forged workflow context was rejected. Classification follows vehicle ownership.',
            ]);
        }

        $payload['workflow_context'] = $resolvedContext->value;
        $payload['vehicle_id'] = $classified['vehicle']->id;

        $isOwnFleet = $payload['workflow_context'] === LrWorkflowContext::OwnFleet->value;

        try {
            if ($isOwnFleet) {
                $created = $this->ownFleetBiltyTrip->create($company, $branch, $actor, $payload, true);
                $lr = $created['lorry_receipt'];
                $trip = $created['trip'];
            } else {
                $lr = $this->lorryReceipts->create($company, $branch, $actor, $payload);
                $trip = null;
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (LorryReceiptAuthorizationException|TripAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (LorryReceiptConflictException $e) {
            throw ValidationException::withMessages(['lr_number' => $e->getMessage()]);
        } catch (LorryReceiptDomainException $e) {
            throw ValidationException::withMessages(['workflow_context' => $e->getMessage()]);
        }

        $redirectToHire = $request->boolean('redirect_to_hire')
            && $lr->workflow_context === LrWorkflowContext::Broker
            && $this->customerAllows(
                $actor,
                $company,
                $branch,
                PermissionCodes::BROKER_LORRY_HIRE_CREATE,
            );

        if ($redirectToHire) {
            return redirect()
                ->route('branch.broker.lorry-hires.create-from-lr', [$lr])
                ->with('success', 'Bilty created. Continue with Lorry Hire.');
        }

        $openExpenses = $request->boolean('redirect_to_trip')
            && $trip !== null
            && $this->customerAllows(
                $actor,
                $company,
                $branch,
                PermissionCodes::TRIP_VIEW,
            );

        if ($openExpenses) {
            return redirect()
                ->route('branch.trips.expenses', [$trip])
                ->with('success', 'Bilty and Trip created. Continue with expenses and status.');
        }

        if ($trip !== null) {
            $createdList = $created['lorry_receipts'] ?? [$lr];
            $msg = count($createdList) > 1
                ? sprintf(
                    'Created %d %s Bilties (%s) on shared OwnFleet Trip.',
                    count($createdList),
                    $trip->trip_type === 'round_trip' ? 'Round Trip' : 'Multi-Point',
                    collect($createdList)->pluck('lr_number')->implode(', '),
                )
                : 'Bilty created with OwnFleet Trip context.';

            return redirect()
                ->route('branch.lorry-receipts.show', [$lr])
                ->with('success', $msg);
        }

        return redirect()
            ->route('branch.lorry-receipts.show', [$lr])
            ->with('success', 'Lorry Receipt created.');
    }

    public function changeStatus(
        Request $request,
        LorryReceipt $lorryReceipt,
        Company $company,
        Branch $branch,
    ): RedirectResponse {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::LR_EDIT);
        $this->assertLr($lorryReceipt, $company, $branch);

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in([
                LrStatus::InProgress->value,
                LrStatus::Delivered->value,
            ])],
            'starting_odometer' => ['nullable', 'numeric', 'min:0'],
            'ending_odometer' => ['nullable', 'numeric', 'min:0'],
            'departure_at' => ['nullable', 'date'],
            'actual_arrival_at' => ['nullable', 'date'],
            'expected_end_at' => ['nullable', 'date'],
            'pod_document' => ['nullable', 'file', 'max:2048', 'mimes:pdf,jpg,jpeg,png,webp'],
            'pod_number' => ['nullable', 'string', 'max:64'],
            'remark' => ['nullable', 'string', 'max:500'],
            'return_to' => ['nullable', 'string', Rule::in(['index', 'expenses', 'show', 'trip'])],
        ]);

        $payload = $validated;
        $payload['pod_document'] = $request->file('pod_document');

        try {
            $this->lrOperationalStatus->changeStatus($lorryReceipt, $actor, $payload);
        } catch (ValidationException $e) {
            throw $e;
        } catch (LorryReceiptDomainException $e) {
            abort(403, $e->getMessage());
        }

        $statusLabel = LrStatus::from($validated['status'])->label();

        if (($validated['return_to'] ?? null) === 'expenses') {
            $trip = $this->trips->tripForLorryReceipt($lorryReceipt);
            if ($trip !== null) {
                return redirect()
                    ->route('branch.trips.expenses', [$trip])
                    ->with('success', 'Bilty status updated to '.$statusLabel.'.');
            }
        }

        if (($validated['return_to'] ?? null) === 'show') {
            return redirect()
                ->route('branch.lorry-receipts.show', [$lorryReceipt])
                ->with('success', 'Bilty status updated to '.$statusLabel.'.');
        }

        if (($validated['return_to'] ?? null) === 'trip') {
            $trip = $this->trips->tripForLorryReceipt($lorryReceipt);
            if ($trip !== null) {
                return redirect()
                    ->route('branch.trips.show', [$trip])
                    ->with('success', 'Bilty status updated to '.$statusLabel.'.');
            }
        }

        return redirect()
            ->route('branch.lorry-receipts.index')
            ->with('success', 'Bilty status updated to '.$statusLabel.'.');
    }

    public function show(Request $request, LorryReceipt $lorryReceipt, Company $company, Branch $branch): Response|RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::LR_VIEW);
        $this->assertLr($lorryReceipt, $company, $branch);

        if ($lorryReceipt->workflow_context === LrWorkflowContext::Partload) {
            return redirect()->route('branch.partload.bilties.show', [$lorryReceipt]);
        }

        $lorryReceipt->load([
            'goodsRows.goodsType',
            'ewayBills',
            'additionalCharges',
            'consignor',
            'consignee',
            'billingCustomer',
            'fromStation',
            'toStation',
            'vehicle',
            'driver',
            'intendedPayee',
            'referenceByParty',
            'brokerInvoiceLines.brokerInvoice',
        ]);

        $linkedTrip = $this->trips->tripForLorryReceipt($lorryReceipt);
        $linkedTrip?->loadMissing($this->ownFleetTripRelations());
        $lorryReceipt->setRelation('trip', $linkedTrip);
        $linkedLorryHire = $this->lorryHires->hireForLorryReceipt($lorryReceipt);
        $lorryReceipt->setRelation('lorryHire', $linkedLorryHire);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $podCount = DocumentAttachment::query()
            ->where('company_id', $company->id)
            ->where('parent_type', DocumentParentTypes::LORRY_RECEIPT)
            ->where('parent_id', $lorryReceipt->id)
            ->where('document_type', DocumentTypeCatalog::POD)
            ->where('is_current', true)
            ->whereNull('deleted_at')
            ->count();
        $primaryOperation = $this->primaryOperationAction($lorryReceipt, $actor, $company, $branch, $podCount);

        return Inertia::render('branch/lorry-receipts/show', [
            'lorryReceipt' => $this->detailPayload($lorryReceipt, $maySeeFreight),
            'permissions' => $this->lrPermissions($actor, $company, $branch, $maySeeFreight),
            'primaryOperation' => $primaryOperation,
            'linkedTrip' => $linkedTrip === null ? null : $this->tripSummaryPayload($linkedTrip, $maySeeFreight),
            'linkedLorryHire' => $linkedLorryHire === null ? null : [
                'id' => $linkedLorryHire->id,
                'hire_number' => $linkedLorryHire->hire_number,
                'show_url' => route('branch.broker.lorry-hires.show', [$linkedLorryHire], absolute: false),
                'edit_url' => $this->customerAllows($actor, $company, $branch, PermissionCodes::BROKER_LORRY_HIRE_EDIT)
                    ? route('branch.broker.lorry-hires.edit', [$linkedLorryHire], absolute: false)
                    : null,
            ],
            'urls' => [
                'index' => route('branch.lorry-receipts.index', absolute: false),
                'edit' => route('branch.lorry-receipts.edit', [$lorryReceipt], absolute: false),
                'cancel' => route('branch.lorry-receipts.cancel', [$lorryReceipt], absolute: false),
                'destroy' => route('branch.lorry-receipts.destroy', [$lorryReceipt], absolute: false),
                'print' => route('branch.lorry-receipts.print', [$lorryReceipt], absolute: false),
                'documents' => route('branch.documents.index', [
                    'parentType' => 'lorry_receipt',
                    'parentId' => $lorryReceipt->id,
                ], absolute: false),
                'audit_history' => AuditHistoryLink::ownerUrl(AuditHistoryLink::ownerQuery(
                    companyId: $company->id,
                    subjectType: $lorryReceipt->workflow_context === LrWorkflowContext::Partload ? 'partload_bilty' : 'lorry_receipt',
                    subjectId: $lorryReceipt->id,
                    recordNumber: (string) $lorryReceipt->lr_number,
                    module: $lorryReceipt->workflow_context === LrWorkflowContext::Partload ? 'partload' : 'broker',
                    extra: ['lr_number' => (string) $lorryReceipt->lr_number],
                )),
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
                subjectType: $lorryReceipt->workflow_context === LrWorkflowContext::Partload ? 'partload_bilty' : 'lorry_receipt',
                subjectId: $lorryReceipt->id,
                documentLabel: 'Bilty '.$lorryReceipt->lr_number,
                eventCode: $lorryReceipt->workflow_context === LrWorkflowContext::OwnFleet ? 'ownfleet.bilty.created' : 'bilty.created',
                candidateRecipients: [
                    ['role' => 'customer', 'label' => 'Billing Customer', 'party' => $lorryReceipt->billingCustomer],
                    ['role' => 'consignor', 'label' => 'Consignor', 'party' => $lorryReceipt->consignor],
                    ['role' => 'consignee', 'label' => 'Consignee', 'party' => $lorryReceipt->consignee],
                    ['role' => 'driver', 'label' => 'Driver', 'party' => $lorryReceipt->driver],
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
            ->where('workflow_context', LrWorkflowContext::Broker->value)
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
                'vehicle' => fn ($q) => $q->withTrashed(),
                'driver' => fn ($q) => $q->withTrashed(),
                'intendedPayee' => fn ($q) => $q->withTrashed(),
                'referenceByParty' => fn ($q) => $q->withTrashed(),
                'brokerInvoiceLines' => fn ($q) => $q->withTrashed()->with([
                    'brokerInvoice' => fn ($inv) => $inv->withTrashed(),
                ]),
                'lorryHire' => fn ($q) => $q->withTrashed()->with([
                    'transporter' => fn ($tq) => $tq->withTrashed(),
                ]),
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

        $linkedHire = $lrModel->lorryHire;

        return Inertia::render('branch/lorry-receipts/show', [
            'is_archived' => true,
            'archived_info' => [
                'deleted_at' => $lrModel->deleted_at?->timezone($timezone)->format('d-m-Y H:i'),
                'deleted_by_name' => $audit['deleted_by_name'] ?? null,
                'remark' => $audit['remark'] ?? null,
            ],
            'lorryReceipt' => $this->detailPayload($lrModel, $maySeeFreight),
            'permissions' => [
                'can_view' => true,
                'can_create' => false,
                'can_edit' => false,
                'can_cancel' => false,
                'can_delete' => false,
                'can_view_freight' => $maySeeFreight,
                'can_create_lorry_hire' => false,
                'can_manage_expenses' => false,
                'can_quick_create_catalogues' => false,
            ],
            'primaryOperation' => null,
            'linkedTrip' => null,
            'linkedLorryHire' => $linkedHire === null ? null : [
                'id' => $linkedHire->id,
                'hire_number' => $linkedHire->hire_number,
                'transporter_name' => $linkedHire->transporter?->name,
                'freight_total' => $this->freightPresentation->presentAmount($linkedHire->freight_total, $maySeeFreight),
                'status' => $linkedHire->status->value,
                'show_url' => null,
                'edit_url' => null,
            ],
            'urls' => [
                'index' => route('branch.trips.archived', absolute: false),
                'edit' => '',
                'cancel' => '',
                'destroy' => '',
                'print' => '',
            ],
            'documentDrawer' => null,
            'communication' => null,
        ]);
    }

    public function edit(Request $request, LorryReceipt $lorryReceipt, Company $company, Branch $branch): Response|RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::LR_EDIT);
        $this->assertLr($lorryReceipt, $company, $branch);

        if ($lorryReceipt->workflow_context === LrWorkflowContext::Partload) {
            return redirect()->route('branch.partload.bilties.edit', [$lorryReceipt]);
        }

        $this->assertWorkflowContextMutable($company, $lorryReceipt->workflow_context);

        if ($lorryReceipt->status !== LrStatus::Pending) {
            return redirect()
                ->route('branch.lorry-receipts.show', [$lorryReceipt])
                ->with('error', 'Only pending Lorry Receipts can be edited.');
        }

        $linkedGroup = $lorryReceipt->linkedBiltyMembership?->group;
        if ($linkedGroup !== null && $this->linkedBilties->editBlockReason($linkedGroup) === null) {
            return redirect()->route('branch.broker.linked-bilties.edit', [$linkedGroup]);
        }

        $linkedTrip = $this->trips->tripForLorryReceipt($lorryReceipt);
        if ($this->isRoundTripReturnBilty($lorryReceipt, $linkedTrip)) {
            return redirect()->route('branch.lorry-receipts.edit', [$linkedTrip?->lorry_receipt_id]);
        }

        $lorryReceipt->load([
            'goodsRows.goodsType',
            'goodsRows.packageType',
            'ewayBills',
            'additionalCharges',
            'driver',
            'intendedPayee',
            'referenceByParty',
        ]);
        $linkedTrip?->loadMissing($this->ownFleetTripRelations());
        $lorryReceipt->setRelation('trip', $linkedTrip);
        $context = $lorryReceipt->workflow_context;
        $formMode = LrWorkflowContextResolver::FORM_TRUCK;

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        return Inertia::render('branch/lorry-receipts/edit', [
            'mode' => 'edit',
            'formMode' => $formMode,
            'workflowContext' => $context->value,
            'contextLabel' => $this->contextResolver->labelFor($context),
            'lorryReceipt' => $this->detailPayload($lorryReceipt, $maySeeFreight),
            'formOptions' => $this->formOptions($company, $branch, $actor, $formMode),
            'permissions' => $this->lrPermissions($actor, $company, $branch, $maySeeFreight),
            'urls' => [
                'index' => route('branch.lorry-receipts.index', absolute: false),
                'show' => route('branch.lorry-receipts.show', [$lorryReceipt], absolute: false),
                'update' => route('branch.lorry-receipts.update', [$lorryReceipt], absolute: false),
                ...$this->biltyMasterUrls($actor, $company, $branch, $this->access, $this->authorizer),
            ],
        ]);
    }

    public function update(Request $request, LorryReceipt $lorryReceipt, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::LR_EDIT);
        $this->assertLr($lorryReceipt, $company, $branch);
        $this->assertFtlLr($lorryReceipt);
        $this->assertWorkflowContextMutable($company, $lorryReceipt->workflow_context);

        $payload = $this->validatedPayload($request, forUpdate: true);
        $payload['workflow_context'] = $lorryReceipt->workflow_context->value;
        $this->linkedBilties->assertMemberSharedFieldsUnchanged($lorryReceipt, $payload);

        try {
            if ($lorryReceipt->workflow_context === LrWorkflowContext::OwnFleet) {
                $updatedResult = $this->ownFleetBiltyTrip->update($lorryReceipt, $actor, $payload);
                $updated = $updatedResult['lorry_receipt'];
                $trip = $updatedResult['trip'];
            } else {
                $updated = $this->lorryReceipts->update($lorryReceipt, $actor, $payload);
                $trip = null;
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (LorryReceiptAuthorizationException|TripAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (LorryReceiptDomainException $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }

        if (
            $request->boolean('redirect_to_trip')
            && $trip !== null
            && $this->customerAllows($actor, $company, $branch, PermissionCodes::TRIP_VIEW)
        ) {
            return redirect()
                ->route('branch.trips.expenses', [$trip])
                ->with('success', 'Lorry Receipt updated. Continue with Trip expenses.');
        }

        return redirect()
            ->route('branch.lorry-receipts.show', [$updated])
            ->with('success', 'Lorry Receipt updated.');
    }

    public function destroy(Request $request, LorryReceipt $lorryReceipt, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::LR_DELETE);
        $this->assertLr($lorryReceipt, $company, $branch);
        $this->assertFtlLr($lorryReceipt);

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
            ->route('branch.lorry-receipts.index')
            ->with('success', 'Lorry Receipt deleted.');
    }

    public function cancel(Request $request, LorryReceipt $lorryReceipt, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::LR_CANCEL);
        $this->assertLr($lorryReceipt, $company, $branch);
        $this->assertFtlLr($lorryReceipt);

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
            ->route('branch.lorry-receipts.show', [$lorryReceipt])
            ->with('success', 'Lorry Receipt cancelled.');
    }

    public function print(Request $request, LorryReceipt $lorryReceipt, Company $company, Branch $branch): Response|RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::LR_VIEW);
        $this->assertLr($lorryReceipt, $company, $branch);

        if ($lorryReceipt->workflow_context === LrWorkflowContext::Partload) {
            return redirect()->route('branch.partload.bilties.print', [$lorryReceipt]);
        }

        $lorryReceipt->load([
            'goodsRows.goodsType',
            'goodsRows.packageType',
            'ewayBills',
            'additionalCharges',
            'consignor',
            'consignee',
            'billingCustomer' => fn ($query) => $query->withTrashed(),
            'fromStation',
            'toStation',
            'vehicle',
            'driver',
            'intendedPayee',
            'referenceByParty',
        ]);

        $linkedTrip = $this->trips->tripForLorryReceipt($lorryReceipt);
        $linkedTrip?->loadMissing($this->ownFleetTripRelations());
        $lorryReceipt->setRelation('trip', $linkedTrip);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $shell = $this->biltyPrintShellData($lorryReceipt, $company, $branch, $maySeeFreight);

        $tripLorryReceipts = [];
        if ($lorryReceipt->workflow_context === LrWorkflowContext::OwnFleet && $linkedTrip !== null) {
            $tripLorryReceipts = LorryReceipt::query()
                ->where('company_id', $company->id)
                ->where('trip_id', $linkedTrip->id)
                ->with([
                    'goodsRows.goodsType',
                    'goodsRows.packageType',
                    'ewayBills',
                    'additionalCharges',
                    'consignor',
                    'consignee',
                    'billingCustomer' => fn ($query) => $query->withTrashed(),
                    'fromStation',
                    'toStation',
                    'vehicle',
                    'driver',
                    'intendedPayee',
                    'referenceByParty',
                ])
                ->orderBy('trip_sequence_no')
                ->orderBy('id')
                ->get()
                ->each(fn (LorryReceipt $lr) => $lr->setRelation('trip', $linkedTrip))
                ->map(fn (LorryReceipt $lr): array => $this->printBiltyPayload($lr, $company, $branch, $maySeeFreight))
                ->values()
                ->all();
        }

        return $this->renderPrintPage(
            'branch/lorry-receipts/print',
            $company,
            $branch,
            PrintDocumentType::forLrWorkflowContext($lorryReceipt->workflow_context),
            [
                ...$shell,
                'lorryReceipt' => $this->printBiltyPayload($lorryReceipt, $company, $branch, $maySeeFreight),
                'tripLorryReceipts' => count($tripLorryReceipts) > 1 ? $tripLorryReceipts : [],
                'urls' => [
                    'show' => route('branch.lorry-receipts.show', [$lorryReceipt], absolute: false),
                    'pdf' => route('branch.documents.pdf', ['lorry_receipt', $lorryReceipt->id], absolute: false),
                ],
            ],
        );
    }

    private function requestOrigin(Request $request): ?string
    {
        $context = trim($request->string('context')->toString());
        if ($context !== '') {
            return $context;
        }

        $origin = trim($request->string('origin')->toString());

        return $origin !== '' ? $origin : null;
    }

    private function assertPermission(User $actor, Company $company, Branch $branch, string $code): void
    {
        if (! $this->customerAllows($actor, $company, $branch, $code)) {
            abort(403, 'Not authorized for Lorry Receipt operation.');
        }
    }

    private function customerAllows(User $actor, Company $company, Branch $branch, string $code): bool
    {
        return $this->authorizer->allowsCustomer($actor, $code, $company, $branch);
    }

    private function assertLr(LorryReceipt $lorryReceipt, Company $company, Branch $branch): void
    {
        if ($lorryReceipt->company_id !== $company->id || $lorryReceipt->branch_id !== $branch->id) {
            abort(404);
        }
    }

    private function assertFtlLr(LorryReceipt $lorryReceipt): void
    {
        if ($lorryReceipt->workflow_context === LrWorkflowContext::Partload) {
            abort(404, 'Partload Bilties are managed under /partload/bilties.');
        }
    }

    /**
     * @return array{
     *     can_view: bool,
     *     can_create: bool,
     *     can_edit: bool,
     *     can_cancel: bool,
     *     can_delete: bool
     * }
     */
    private function lrPermissions(User $actor, Company $company, Branch $branch, bool $maySeeFreight): array
    {
        return [
            'can_view' => $this->customerAllows($actor, $company, $branch, PermissionCodes::LR_VIEW),
            'can_create' => $branch->isActive()
                && $this->customerAllows($actor, $company, $branch, PermissionCodes::LR_CREATE),
            'can_edit' => $this->customerAllows($actor, $company, $branch, PermissionCodes::LR_EDIT),
            'can_cancel' => $this->customerAllows($actor, $company, $branch, PermissionCodes::LR_CANCEL),
            'can_delete' => $this->customerAllows($actor, $company, $branch, PermissionCodes::LR_DELETE),
            'can_view_freight' => $maySeeFreight,
            'can_create_lorry_hire' => app(CompanyCapabilityResolver::class)
                ->allowsMutate($company, CompanyCapabilities::BROKER_LORRY_HIRE)
                && $this->customerAllows(
                    $actor,
                    $company,
                    $branch,
                    PermissionCodes::BROKER_LORRY_HIRE_CREATE,
                ),
            'can_manage_expenses' => $this->customerAllows(
                $actor,
                $company,
                $branch,
                PermissionCodes::TRIP_VIEW,
            ),
            'can_quick_create_catalogues' => $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer)['can_create'],
        ];
    }

    /**
     * @return list<string>
     */
    private function ownFleetTripRelations(): array
    {
        return [
            'driver',
            'primaryDriver',
            'substituteDriver',
            'routeLegs.fromStation',
            'routeLegs.toStation',
            'routeLegs.consignor',
            'routeLegs.consignee',
            'routeLegs.goodsType',
            'routeLegs.packageType',
            'routeLegs.billingCustomer',
            'routeLegs.lorryReceipt.billingCustomer',
            'pickups.station',
            'pickups.consignor',
            'pickups.goodsType',
            'drops.station',
            'drops.consignee',
            'allocations.lorryReceipt',
            'allocations.goodsType',
            'allocations.packageType',
            'lorryReceipts.fromStation',
            'lorryReceipts.toStation',
            'lorryReceipts.consignor',
            'lorryReceipts.consignee',
            'lorryReceipts.goodsRows',
            'lorryReceipts.billingCustomer',
        ];
    }

    /**
     * Sibling Bilty billing a Round Trip return leg; edits run through the Trip's primary Bilty form.
     */
    private function isRoundTripReturnBilty(LorryReceipt $lorryReceipt, ?Trip $trip): bool
    {
        return $trip !== null
            && $trip->trip_type === 'round_trip'
            && filled($trip->lorry_receipt_id)
            && (string) $trip->lorry_receipt_id !== (string) $lorryReceipt->id;
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedPayload(Request $request, bool $forUpdate = false): array
    {
        $tripType = trim((string) $request->input('trip_type', ''));
        $routeLegs = $request->input('route_legs');
        $drops = $request->input('multi_point_drops');
        $hasDropAllocs = false;
        if (is_array($drops)) {
            foreach ($drops as $drop) {
                if (is_array($drop) && is_array($drop['allocations'] ?? null) && $drop['allocations'] !== []) {
                    $hasDropAllocs = true;
                    break;
                }
            }
        }
        $isStructuredOwnFleetRoute = (
            ($tripType === 'round_trip' || $tripType === 'one_way')
            && is_array($routeLegs)
            && $routeLegs !== []
        ) || ($tripType === 'multi_point' && ($request->input('multi_point_mode') === 'builder' || $hasDropAllocs));

        $coreRules = $this->biltyCorePayloadRules($forUpdate);
        if ($isStructuredOwnFleetRoute) {
            $coreRules['goods'] = ['nullable', 'array'];
            $coreRules['goods.*.actual_weight'] = ['nullable', 'numeric', 'gt:0'];
            $coreRules['goods.*.charged_weight'] = ['nullable', 'numeric', 'gt:0'];
            $coreRules['goods.*.freight_rate_type'] = ['nullable', Rule::enum(FreightRateType::class)];
            $coreRules['goods.*.freight_rate'] = ['nullable', 'numeric', 'gt:0'];
        }

        $requestedContext = trim((string) $request->input('workflow_context', ''));
        if ($requestedContext === LrWorkflowContext::Broker->value) {
            $coreRules['goods.*.goods_type_id'] = ['required', 'uuid'];
        }

        $rules = [
            'form_mode' => ['nullable', Rule::in([LrWorkflowContextResolver::FORM_TRUCK])],
            'workflow_context' => ['nullable', Rule::in([LrWorkflowContext::Broker->value, LrWorkflowContext::OwnFleet->value])],
            'vehicle_id' => ['nullable', 'uuid'],
            'driver_party_id' => ['nullable', 'uuid'],
            'use_substitute_driver' => ['sometimes', 'boolean'],
            'substitute_driver_party_id' => ['nullable', 'uuid', 'required_if:use_substitute_driver,1,true'],
            'trip_type' => ['nullable', Rule::in(['one_way', 'round_trip', 'multi_point'])],
            'multi_point_mode' => ['nullable', Rule::in(['builder', 'legacy'])],
            'start_at' => ['nullable', 'date'],
            'expected_end_at' => ['nullable', 'date'],
            'planned_starting_odometer' => ['nullable', 'numeric', 'min:0'],
            'ending_odometer' => ['nullable', 'numeric', 'min:0'],
            'expected_distance' => ['nullable', 'numeric', 'min:0'],
            'planned_diesel_liters' => ['nullable', 'numeric', 'min:0'],
            'diesel_rate_per_liter' => ['nullable', 'numeric', 'min:0'],
            'diesel_budget' => ['nullable', 'numeric', 'min:0'],
            'planned_mileage_km_per_liter' => ['nullable', 'numeric', 'min:0'],
            'planned_driver_advance' => ['nullable', 'numeric', 'min:0'],
            'driver_advance_payment_mode' => ['nullable', Rule::in(['cash', 'bank'])],
            'driver_advance_bank_cash_account_id' => ['nullable', 'uuid'],
            'planning_notes' => ['nullable', 'string', 'max:2000'],
            'route_legs' => ['nullable', 'array'],
            'route_legs.*.from_station_id' => ['required', 'uuid'],
            'route_legs.*.to_station_id' => ['required', 'uuid'],
            'route_legs.*.consignor_party_id' => ['nullable', 'uuid'],
            'route_legs.*.consignee_party_id' => ['nullable', 'uuid'],
            'route_legs.*.billing_customer_party_id' => ['nullable', 'uuid'],
            'route_legs.*.gst_payable_by_selection' => ['nullable', 'string', Rule::enum(GstPayableBySelection::class)],
            'route_legs.*.gst_payable_by_party_id' => ['nullable', 'uuid'],
            'route_legs.*.pickup_date' => ['nullable', 'date'],
            'route_legs.*.is_return_leg' => ['sometimes', 'boolean'],
            'route_legs.*.is_empty_leg' => ['sometimes', 'boolean'],
            'route_legs.*.goods_type_id' => ['nullable', 'uuid'],
            'route_legs.*.package_type_id' => ['nullable', 'uuid'],
            'route_legs.*.goods_description' => ['nullable', 'string', 'max:255'],
            'route_legs.*.package_count' => ['nullable', 'integer', 'min:1'],
            'route_legs.*.actual_weight' => ['nullable', 'numeric', 'min:0'],
            'route_legs.*.charged_weight' => ['nullable', 'numeric', 'min:0'],
            'route_legs.*.freight_rate_type' => ['nullable', Rule::enum(FreightRateType::class)],
            'route_legs.*.rate_semantics' => ['nullable', 'string', Rule::in(['weight_kg', 'weight_mt'])],
            'route_legs.*.freight_rate' => ['nullable', 'numeric', 'min:0'],
            'route_legs.*.goods_value' => ['nullable', 'numeric', 'min:0'],
            'route_legs.*.ewaybill_no' => ['nullable', 'string', 'max:64'],
            'route_legs.*.ewaybill_expiry' => ['nullable', 'date'],
            'route_legs.*.distance_km' => ['nullable', 'numeric', 'min:0'],
            'route_legs.*.expected_mileage_km_per_liter' => ['nullable', 'numeric', 'gt:0'],
            'multi_point_pickups' => ['nullable', 'array'],
            'multi_point_pickups.*.pickup_code' => ['nullable', 'string', 'max:16'],
            'multi_point_pickups.*.station_id' => ['required', 'uuid'],
            'multi_point_pickups.*.consignor_party_id' => ['nullable', 'uuid'],
            'multi_point_pickups.*.goods_type_id' => ['nullable', 'uuid'],
            'multi_point_pickups.*.goods_description' => ['nullable', 'string', 'max:500'],
            'multi_point_pickups.*.weight' => ['required', 'numeric', 'gt:0'],
            'multi_point_pickups.*.pickup_date' => ['required', 'date'],
            'multi_point_drops' => ['nullable', 'array'],
            'multi_point_drops.*.drop_code' => ['nullable', 'string', 'max:16'],
            'multi_point_drops.*.station_id' => ['required', 'uuid'],
            'multi_point_drops.*.consignee_party_id' => ['nullable', 'uuid'],
            'multi_point_drops.*.allocations' => ['nullable', 'array'],
            'multi_point_drops.*.allocations.*.pickup_index' => ['nullable', 'integer', 'min:0'],
            'multi_point_drops.*.allocations.*.pickup_code' => ['nullable', 'string', 'max:16'],
            'multi_point_drops.*.allocations.*.goods_type_id' => ['nullable', 'uuid'],
            'multi_point_drops.*.allocations.*.package_type_id' => ['nullable', 'uuid'],
            'multi_point_drops.*.allocations.*.goods_description' => ['nullable', 'string', 'max:255'],
            'multi_point_drops.*.allocations.*.package_count' => ['nullable', 'integer', 'min:1'],
            'multi_point_drops.*.allocations.*.actual_weight' => ['required', 'numeric', 'gt:0'],
            'multi_point_drops.*.allocations.*.charged_weight' => ['nullable', 'numeric', 'gt:0'],
            'multi_point_drops.*.allocations.*.freight_rate_type' => ['required', Rule::enum(FreightRateType::class)],
            'multi_point_drops.*.allocations.*.rate_semantics' => ['nullable', 'string', Rule::in(['weight_kg', 'weight_mt'])],
            'multi_point_drops.*.allocations.*.freight_rate' => ['required', 'numeric', 'gt:0'],
            'multi_point_drops.*.allocations.*.distance' => ['nullable', 'numeric', 'min:0'],
            'multi_point_drops.*.allocations.*.ewb_number' => ['nullable', 'string', 'max:64'],
            'multi_point_drops.*.allocations.*.ewb_expiry' => ['nullable', 'date'],
            'multi_point_drops.*.allocations.*.goods_value' => ['nullable', 'numeric', 'min:0'],
            'multi_point_drops.*.allocations.*.gst_payable_by_selection' => ['nullable', 'string', Rule::enum(GstPayableBySelection::class)],
            'multi_point_drops.*.allocations.*.gst_payable_by_party_id' => ['nullable', 'uuid'],
            'intended_payee_type' => ['nullable', Rule::in(['owner', 'agency'])],
            'intended_payee_party_id' => ['nullable', 'uuid'],
            'from_text' => ['nullable', 'string', 'max:255'],
            'to_text' => ['nullable', 'string', 'max:255'],
            ...$coreRules,
        ];

        if (! $forUpdate) {
            $rules['context'] = ['nullable', 'string', 'max:32'];
            $rules['origin'] = ['nullable', 'string', 'max:32'];
        }

        return $request->validate($rules, $this->biltyValidationMessages());
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(Company $company, Branch $branch, User $actor, string $formMode): array
    {
        unset($formMode);

        $ownershipFilter = [];
        foreach ($this->contextResolver->availableContexts($company, $actor, $branch) as $context) {
            if ($context === LrWorkflowContext::OwnFleet) {
                $ownershipFilter[] = VehicleOwnership::Own;
            }
            if ($context === LrWorkflowContext::Broker) {
                $ownershipFilter[] = VehicleOwnership::Market;
            }
        }

        $canCreateMasters = $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer)['can_create'];

        return $this->biltyFormOptions($company, $branch, $ownershipFilter, $canCreateMasters);
    }

    private function capabilities(): CompanyCapabilityResolver
    {
        return app(CompanyCapabilityResolver::class);
    }

    private function assertWorkflowContextMutable(Company $company, LrWorkflowContext $context): void
    {
        $capability = match ($context) {
            LrWorkflowContext::OwnFleet => CompanyCapabilities::OWNFLEET_LR,
            LrWorkflowContext::Broker => CompanyCapabilities::BROKER_LR,
            LrWorkflowContext::Partload => CompanyCapabilities::PARTLOAD_LR,
        };

        if (! $this->capabilities()->allowsMutate($company, $capability)) {
            abort(403, $this->capabilities()->denyMessage($company, $capability));
        }
    }

    private function canCreateLinkedBilty(User $actor, Company $company, Branch $branch): bool
    {
        return $this->customerAllows($actor, $company, $branch, PermissionCodes::BROKER_LINKED_BILTY_CREATE)
            && $this->capabilities()->allowsMutate($company, CompanyCapabilities::BROKER_LINKED_BILTIES)
            && in_array(LrWorkflowContext::Broker, $this->contextResolver->availableContexts($company, $actor, $branch), true);
    }

    /**
     * Direct Create LR control — never a Broker/OwnFleet/Partload chooser menu.
     *
     * @return array{
     *     mode: 'direct'|'blocked',
     *     label: string,
     *     url?: string,
     *     reason?: string
     * }
     */
    private function createActionPayload(
        Company $company,
        User $actor,
        Branch $branch,
    ): array {
        $resolution = $this->contextResolver->resolveForCreate($company, $actor, $branch, null);

        if ($resolution['status'] === 'blocked') {
            return [
                'mode' => 'blocked',
                'label' => 'Create LR',
                'reason' => $resolution['reason'],
            ];
        }

        return [
            'mode' => 'direct',
            'label' => 'Create LR',
            'url' => route('branch.lorry-receipts.create', absolute: false),
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function contextOptions(Company $company): array
    {
        $historical = $this->moduleEntitlements->historicalModules($company);
        $options = [];
        foreach ($historical as $module) {
            $context = $this->moduleEntitlements->toWorkflowContext($module);
            if ($context === LrWorkflowContext::Partload) {
                continue;
            }
            $options[] = [
                'value' => $context->value,
                'label' => $this->contextResolver->labelFor($context),
            ];
        }

        return $options;
    }

    /**
     * @return array<string, mixed>
     */
    private function listPayload(LorryReceipt $lr, bool $maySeeFreight, User $actor, Company $company, Branch $branch, int $podCount = 0): array
    {
        $ownership = $lr->vehicle?->ownership;
        $linkedGroup = $lr->linkedBiltyMembership?->group;
        $loadingStation = $lr->fromStation !== null ? $lr->fromStation->name : $lr->from_text;
        $unloadingStation = $lr->toStation !== null ? $lr->toStation->name : $lr->to_text;
        $chargedWeight = '0.000';
        foreach ($lr->goodsRows as $row) {
            $weight = trim((string) ($row->charged_weight ?? '0'));
            if ($weight === '' || ! is_numeric($weight)) {
                continue;
            }
            $chargedWeight = bcadd($chargedWeight, $weight, 3);
        }

        $primaryGoodsRow = $lr->goodsRows->first();

        $linkedTrip = $lr->linkedTrip ?? $lr->trip;
        $tripType = $linkedTrip?->trip_type;
        $tripTypeLabel = match ($tripType) {
            'round_trip' => 'Round Trip',
            'multi_point' => 'Multi-Point',
            'one_way' => 'One Way',
            default => null,
        };

        return [
            'id' => $lr->id,
            'lr_number' => $lr->lr_number,
            'lr_date' => $lr->lr_date?->toDateString(),
            'workflow_context' => $lr->workflow_context->value,
            'trip_id' => $linkedTrip?->id,
            'trip_type' => $tripType,
            'trip_type_label' => $tripTypeLabel,
            'trip_sequence_no' => $lr->trip_sequence_no,
            'trip_pickup_code' => $lr->trip_pickup_code,
            'trip_drop_code' => $lr->trip_drop_code,
            'status' => $lr->status->value,
            'status_label' => $lr->status->label(),
            'from_text' => $lr->from_text,
            'to_text' => $lr->to_text,
            'loading_station' => $loadingStation,
            'unloading_station' => $unloadingStation,
            'vehicle_registration' => $lr->vehicle?->registration_number,
            'vehicle_ownership' => $ownership?->value,
            'vehicle_ownership_label' => $ownership === VehicleOwnership::Own
                ? 'Own'
                : ($ownership === VehicleOwnership::Market ? 'Market' : null),
            'billing_customer_name' => $lr->billingCustomer?->name,
            'charged_weight_total' => $chargedWeight,
            'freight_rate' => $primaryGoodsRow !== null
                ? $this->freightPresentation->presentRate($primaryGoodsRow->freight_rate, $maySeeFreight)
                : null,
            'freight_total' => $this->freightPresentation->presentAmount($lr->freight_total, $maySeeFreight),
            'additional_charges_total' => $this->freightPresentation->presentAmount($lr->additional_charges_total, $maySeeFreight),
            'consignor_name' => $lr->consignor?->name,
            'consignee_name' => $lr->consignee?->name,
            'linked_group' => $linkedGroup === null ? null : [
                'id' => $linkedGroup->id,
                'group_number' => $linkedGroup->group_number,
                'show_url' => route('branch.broker.linked-bilties.show', [$linkedGroup], absolute: false),
            ],
            'primary_operation' => $this->primaryOperationAction($lr, $actor, $company, $branch, $podCount),
            'show_url' => route('branch.lorry-receipts.show', [$lr], absolute: false),
            'edit_url' => $lr->status === LrStatus::Pending
                ? route('branch.lorry-receipts.edit', [$lr], absolute: false)
                : null,
            'cancel_url' => $lr->status !== LrStatus::Cancelled
                && $lr->status !== LrStatus::Delivered
                && $lr->status !== LrStatus::Invoiced
                && $lr->delivered_at === null
                && $this->customerAllows($actor, $company, $branch, PermissionCodes::LR_CANCEL)
                && app(CompositeLrDependencyGuard::class)->blockersForCancel($lr) === []
                ? route('branch.lorry-receipts.cancel', [$lr], absolute: false)
                : null,
            'print_url' => route('branch.lorry-receipts.print', [$lr], absolute: false),
            'destroy_url' => $lr->status === LrStatus::Pending
                && $this->customerAllows($actor, $company, $branch, PermissionCodes::LR_DELETE)
                ? route('branch.lorry-receipts.destroy', [$lr], absolute: false)
                : null,
        ];
    }

    /**
     * @return array{
     *     label: string,
     *     url: string,
     *     kind: string,
     *     expenses_url?: string,
     *     change_status_url?: string|null,
     *     next_status?: string|null,
     *     default_starting_odometer?: string|null,
     *     starting_odometer?: string|null,
     *     start_at?: string|null,
     *     departure_at?: string|null,
     *     expected_end_at?: string|null,
     *     expected_distance?: string|null,
     *     has_pod?: bool,
     *     pod_count?: int,
     *     invoice_create_url?: string|null,
     *     invoice_show_url?: string|null,
     *     invoice_number?: string|null,
     *     destroy_url?: string
     * }|null
     */
    private function primaryOperationAction(LorryReceipt $lr, User $actor, Company $company, Branch $branch, int $podCount = 0): ?array
    {
        if ($lr->status === LrStatus::Cancelled) {
            return null;
        }

        if ($lr->workflow_context === LrWorkflowContext::OwnFleet) {
            $trip = $lr->linkedTrip ?? $lr->trip;
            if ($trip === null) {
                return null;
            }

            $capabilities = app(CompanyCapabilityResolver::class);
            if (
                ! $capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_TRIPS)
                || ! $this->customerAllows($actor, $company, $branch, PermissionCodes::TRIP_VIEW)
            ) {
                return null;
            }

            $timezone = filled($company->timezone) ? (string) $company->timezone : 'Asia/Kolkata';

            $nextStatus = match ($lr->status) {
                LrStatus::Pending => LrStatus::InProgress->value,
                LrStatus::InProgress => LrStatus::Delivered->value,
                default => null,
            };

            $activeInvoice = $this->activeBrokerInvoice($lr);
            $canViewInvoice = $capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_INVOICES)
                && $this->customerAllows($actor, $company, $branch, PermissionCodes::INVOICE_VIEW);
            $canCreateInvoice = $activeInvoice === null
                && $trip->status === TripStatus::Completed
                && $lr->billing_customer_party_id !== null
                && $capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_INVOICES)
                && $this->customerAllows($actor, $company, $branch, PermissionCodes::INVOICE_CREATE);

            return [
                'kind' => 'manage_expenses',
                'label' => 'Manage Expenses',
                'url' => route('branch.trips.expenses', [$trip], absolute: false),
                'expenses_url' => $lr->status !== LrStatus::Delivered && $activeInvoice === null
                    ? route('branch.trips.expenses', [$trip], absolute: false)
                    : null,
                'change_status_url' => $nextStatus !== null
                    && $capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_LR)
                    ? route('branch.lorry-receipts.change-status', [$lr], absolute: false)
                    : null,
                'next_status' => $nextStatus,
                'default_starting_odometer' => $nextStatus === LrStatus::InProgress->value && $trip->planned_starting_odometer !== null
                    ? (string) $trip->planned_starting_odometer
                    : null,
                'starting_odometer' => $trip->starting_odometer !== null ? (string) $trip->starting_odometer : null,
                'start_at' => ($trip->start_at?->timezone($timezone)->format('Y-m-d\TH:i'))
                    ?? ($lr->lr_date !== null ? $lr->lr_date->format('Y-m-d').'T09:00' : null),
                'departure_at' => $trip->departure_at?->timezone($timezone)->format('Y-m-d\TH:i'),
                'expected_end_at' => $trip->expected_end_at?->timezone($timezone)->format('Y-m-d\TH:i'),
                'expected_distance' => $trip->expected_distance !== null ? (string) $trip->expected_distance : null,
                'has_pod' => $podCount > 0,
                'pod_count' => $podCount,
                'invoice_create_url' => app(FtlInvoicePresentation::class)->ownFleetInvoiceCreateUrl(
                    $lr,
                    app(FtlInvoiceAccess::class)->allowsCreate($actor, $company, $branch, LrWorkflowContext::OwnFleet),
                    $canCreateInvoice,
                ),
                'invoice_show_url' => $activeInvoice !== null && $canViewInvoice
                    ? route('branch.broker.invoices.show', [$activeInvoice], absolute: false)
                    : null,
                'invoice_number' => $activeInvoice !== null && $canViewInvoice
                    ? $activeInvoice->invoice_number
                    : null,
            ];
        }

        if ($lr->workflow_context === LrWorkflowContext::Broker) {
            $capabilities = app(CompanyCapabilityResolver::class);
            $hire = $lr->lorryHire;
            if ($hire !== null) {
                if (
                    ! $capabilities->allowsRead($company, CompanyCapabilities::BROKER_LORRY_HIRE)
                    || ! $this->customerAllows($actor, $company, $branch, PermissionCodes::BROKER_LORRY_HIRE_VIEW)
                ) {
                    return null;
                }

                return [
                    'kind' => 'view_lorry_hire',
                    'label' => 'View Lorry Hire',
                    'url' => route('branch.broker.lorry-hires.show', [$hire], absolute: false),
                ];
            }

            if (
                $capabilities->allowsMutate($company, CompanyCapabilities::BROKER_LORRY_HIRE)
                && in_array($lr->status, [LrStatus::Pending, LrStatus::InProgress], true)
                && $lr->vehicle?->ownership === VehicleOwnership::Market
                && $this->customerAllows($actor, $company, $branch, PermissionCodes::BROKER_LORRY_HIRE_CREATE)
            ) {
                return [
                    'kind' => 'create_lorry_hire',
                    'label' => 'Create Lorry Hire',
                    'url' => route('branch.broker.lorry-hires.create-from-lr', [$lr], absolute: false),
                ];
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function printBiltyPayload(LorryReceipt $lr, Company $company, Branch $branch, bool $maySeeFreight): array
    {
        $payload = $this->detailPayload($lr, $maySeeFreight);
        if ($lr->workflow_context === LrWorkflowContext::OwnFleet) {
            $payload['declared_value'] = app(OwnFleetBiltyDeclaredValue::class)->formatted($lr);
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function detailPayload(LorryReceipt $lr, bool $maySeeFreight): array
    {
        $tripPlanning = $lr->relationLoaded('trip') && $lr->trip !== null
            ? $this->tripSummaryPayload($lr->trip, $maySeeFreight)
            : null;

        return $this->serializeBiltyDetail($lr, $this->freightPresentation, $maySeeFreight, $tripPlanning);
    }

    /**
     * @return array<string, mixed>
     */
    private function tripSummaryPayload(Trip $trip, bool $maySeeFreight): array
    {
        $timezone = filled($trip->company?->timezone) ? (string) $trip->company->timezone : 'Asia/Kolkata';
        $hasRecordedAdvance = DriverAdvanceEntry::query()
            ->where('company_id', $trip->company_id)
            ->where('trip_id', $trip->id)
            ->where('entry_type', 'advance')
            ->whereNull('deleted_at')
            ->exists();

        $pickups = $trip->relationLoaded('pickups') ? $trip->pickups->values() : collect();
        $pickupIndexById = [];
        foreach ($pickups as $pIdx => $pickupRow) {
            $pickupIndexById[$pickupRow->id] = $pIdx;
        }
        $allocationsByDrop = $trip->relationLoaded('allocations')
            ? $trip->allocations->sortBy('drop_sequence_no')->groupBy('trip_drop_id')
            : collect();

        $siblingLrs = $trip->relationLoaded('lorryReceipts') && $trip->lorryReceipts->isNotEmpty()
            ? $trip->lorryReceipts
            : LorryReceipt::query()
                ->where('company_id', $trip->company_id)
                ->whereNull('deleted_at')
                ->where(function ($q) use ($trip): void {
                    $q->where('trip_id', $trip->id)->orWhere('id', $trip->lorry_receipt_id);
                })
                ->with(['fromStation', 'toStation', 'consignor', 'consignee', 'goodsRows'])
                ->orderBy('trip_sequence_no')
                ->orderBy('lr_number')
                ->get();

        return [
            'id' => $trip->id,
            'status' => $trip->status->value,
            'trip_type' => $trip->trip_type ?? 'one_way',
            'trip_locked_reason' => $this->ownFleetBiltyTrip->tripStructuralLockReason($trip),
            'driver_party_id' => $trip->driver_party_id,
            'driver_name' => $trip->driver?->name,
            'primary_driver_party_id' => $trip->primary_driver_party_id,
            'primary_driver_name' => $trip->primaryDriver?->name,
            'substitute_driver_party_id' => $trip->substitute_driver_party_id,
            'substitute_driver_name' => $trip->substituteDriver?->name,
            'use_substitute_driver' => $trip->substitute_driver_party_id !== null,
            'is_substitute_driver' => $trip->substitute_driver_party_id !== null,
            'start_at' => $trip->start_at?->timezone($timezone)->format('Y-m-d\TH:i'),
            'departure_at' => $trip->departure_at?->timezone($timezone)->format('Y-m-d\TH:i'),
            'actual_arrival_at' => $trip->actual_arrival_at?->timezone($timezone)->format('Y-m-d\TH:i'),
            'expected_end_at' => $trip->expected_end_at?->timezone($timezone)->format('Y-m-d\TH:i'),
            'timing_performance' => $trip->timing_performance?->value,
            'starting_odometer' => $trip->starting_odometer !== null ? (string) $trip->starting_odometer : null,
            'planned_starting_odometer' => $trip->planned_starting_odometer !== null ? (string) $trip->planned_starting_odometer : null,
            'ending_odometer' => $trip->ending_odometer !== null ? (string) $trip->ending_odometer : null,
            'trip_distance' => $trip->trip_distance !== null ? (string) $trip->trip_distance : null,
            'expected_distance' => $trip->expected_distance !== null ? (string) $trip->expected_distance : null,
            'planned_diesel_liters' => $trip->planned_diesel_liters !== null ? (string) $trip->planned_diesel_liters : null,
            'diesel_rate_per_liter' => $this->freightPresentation->presentAmount($trip->diesel_rate_per_liter, $maySeeFreight),
            'diesel_budget' => $this->freightPresentation->presentAmount($trip->diesel_budget, $maySeeFreight),
            'planned_mileage_km_per_liter' => $trip->planned_mileage_km_per_liter !== null ? (string) $trip->planned_mileage_km_per_liter : null,
            'planned_driver_advance' => $this->freightPresentation->presentAmount($trip->planned_driver_advance, $maySeeFreight),
            'planning_notes' => $trip->planning_notes,
            'has_recorded_advance' => $hasRecordedAdvance,
            'route_legs' => $trip->relationLoaded('routeLegs')
                ? $trip->routeLegs->map(fn (TripRouteLeg $leg): array => [
                    'id' => $leg->id,
                    'sequence_no' => $leg->sequence_no,
                    'from_station_id' => $leg->from_station_id,
                    'from_station_name' => $leg->fromStation->name,
                    'to_station_id' => $leg->to_station_id,
                    'to_station_name' => $leg->toStation->name,
                    'consignor_party_id' => $leg->consignor_party_id,
                    'consignor_name' => $leg->consignor?->name,
                    'consignee_party_id' => $leg->consignee_party_id,
                    'consignee_name' => $leg->consignee?->name,
                    'lorry_receipt_id' => $leg->lorry_receipt_id,
                    'lr_number' => $leg->lorryReceipt?->lr_number,
                    'billing_customer_party_id' => $leg->billing_customer_party_id ?? $leg->lorryReceipt?->billing_customer_party_id,
                    'billing_customer_name' => ($leg->billingCustomer ?? $leg->lorryReceipt?->billingCustomer)?->name,
                    'gst_payable_by_selection' => $leg->lorryReceipt?->gst_payable_by_selection,
                    'gst_payable_by_party_id' => $leg->lorryReceipt?->gst_payable_by_party_id,
                    'gst_payable_by_party_name' => $leg->lorryReceipt?->gst_payable_by_party_name,
                    'pickup_date' => $leg->pickup_date?->toDateString(),
                    'is_return_leg' => $leg->is_return_leg,
                    'is_empty_leg' => $leg->is_empty_leg,
                    'goods_type_id' => $leg->goods_type_id,
                    'goods_type_name' => $leg->goodsType?->name,
                    'package_type_id' => $leg->package_type_id,
                    'package_type_name' => $leg->packageType?->name,
                    'goods_description' => $leg->goods_description,
                    'package_count' => $leg->package_count !== null ? (string) (int) round((float) $leg->package_count) : null,
                    'actual_weight' => (string) $leg->actual_weight,
                    'charged_weight' => (string) $leg->charged_weight,
                    'freight_rate_type' => ($leg->freight_rate_type ?? FreightRateType::PerChargedWeight)->value,
                    'rate_semantics' => ($leg->rate_semantics ?? FreightRateSemantics::WeightMt)->value,
                    'freight_rate' => $this->freightPresentation->presentRate($leg->freight_rate, $maySeeFreight),
                    'freight_amount' => $this->freightPresentation->presentAmount($leg->freight_amount, $maySeeFreight),
                    'goods_value' => $leg->goods_value !== null ? (string) $leg->goods_value : null,
                    'ewaybill_no' => $leg->ewaybill_no,
                    'ewaybill_expiry' => $leg->ewaybill_expiry?->toDateString(),
                    'distance_km' => $leg->distance_km !== null ? (string) $leg->distance_km : null,
                    'expected_mileage_km_per_liter' => $leg->expected_mileage_km_per_liter !== null ? (string) $leg->expected_mileage_km_per_liter : null,
                ])->values()->all()
                : [],
            'multi_point_pickups' => $pickups->map(fn ($p): array => [
                'id' => $p->id,
                'pickup_code' => $p->pickup_code ?? ('P'.str_pad((string) $p->position, 3, '0', STR_PAD_LEFT)),
                'station_id' => $p->station_id,
                'station_name' => $p->station?->name,
                'consignor_party_id' => $p->consignor_party_id,
                'consignor_name' => $p->consignor?->name,
                'goods_type_id' => $p->goods_type_id,
                'goods_type_name' => $p->goodsType?->name,
                'weight' => (string) $p->weight,
                'pickup_date' => $p->pickup_date->toDateString(),
                'goods_description' => $p->goods_description,
            ])->values()->all(),
            'multi_point_drops' => $trip->relationLoaded('drops')
                ? $trip->drops->map(function ($d) use ($allocationsByDrop, $pickupIndexById, $maySeeFreight): array {
                    $dropCode = $d->drop_code ?? ('D'.str_pad((string) $d->position, 3, '0', STR_PAD_LEFT));
                    $dropAllocs = $allocationsByDrop->get($d->id, collect());

                    return [
                        'id' => $d->id,
                        'drop_code' => $dropCode,
                        'station_id' => $d->station_id,
                        'station_name' => $d->station?->name,
                        'consignee_party_id' => $d->consignee_party_id,
                        'consignee_name' => $d->consignee?->name,
                        'allocations' => $dropAllocs->map(fn ($a): array => [
                            'id' => $a->id,
                            'lorry_receipt_id' => $a->lorry_receipt_id,
                            'lr_number' => $a->lorryReceipt?->lr_number,
                            'pickup_index' => $pickupIndexById[$a->trip_pickup_id] ?? 0,
                            'pickup_code' => $a->pickup_code,
                            'goods_type_id' => $a->goods_type_id,
                            'goods_type_name' => $a->goodsType?->name,
                            'package_type_id' => $a->package_type_id,
                            'package_type_name' => $a->packageType?->name,
                            'goods_description' => $a->goods_description,
                            'package_count' => $a->package_count !== null ? (string) (int) round((float) $a->package_count) : null,
                            'actual_weight' => (string) ($a->actual_weight ?? $a->allocation_weight),
                            'charged_weight' => (string) ($a->charged_weight ?? $a->actual_weight ?? $a->allocation_weight),
                            'freight_rate_type' => $a->freight_rate_type ?? 'per_charged_weight',
                            'rate_semantics' => $a->rate_semantics ?? 'weight_mt',
                            'freight_rate' => $this->freightPresentation->presentRate($a->rate, $maySeeFreight),
                            'freight_amount' => $this->freightPresentation->presentAmount($a->freight, $maySeeFreight),
                            'distance' => $a->distance !== null ? (string) $a->distance : null,
                            'ewb_number' => $a->ewb_number,
                            'ewb_expiry' => $a->ewb_expiry?->toDateString(),
                            'goods_value' => $a->goods_value !== null ? (string) $a->goods_value : null,
                            'gst_payable_by_selection' => $a->lorryReceipt?->gst_payable_by_selection,
                            'gst_payable_by_party_id' => $a->lorryReceipt?->gst_payable_by_party_id,
                            'gst_payable_by_party_name' => $a->lorryReceipt?->gst_payable_by_party_name,
                        ])->values()->all(),
                    ];
                })->values()->all()
                : [],
            'sibling_bilties' => $siblingLrs->map(function (LorryReceipt $sib) use ($maySeeFreight): array {
                $actual = '0.000';
                $charged = '0.000';
                foreach ($sib->goodsRows as $row) {
                    $actual = bcadd($actual, number_format((float) $row->actual_weight, 3, '.', ''), 3);
                    $charged = bcadd($charged, number_format((float) $row->charged_weight, 3, '.', ''), 3);
                }

                return [
                    'id' => $sib->id,
                    'lr_number' => $sib->lr_number,
                    'lr_date' => $sib->lr_date?->toDateString(),
                    'status' => $sib->status->value,
                    'status_label' => $sib->status->label(),
                    'trip_sequence_no' => $sib->trip_sequence_no,
                    'trip_pickup_code' => $sib->trip_pickup_code,
                    'trip_drop_code' => $sib->trip_drop_code,
                    'from_station_name' => $sib->fromStation?->name,
                    'to_station_name' => $sib->toStation?->name,
                    'consignor_name' => $sib->consignor?->name,
                    'consignee_name' => $sib->consignee?->name,
                    'billing_customer_name' => $sib->billingCustomer?->name,
                    'actual_weight' => $actual,
                    'charged_weight' => $charged,
                    'freight_total' => $this->freightPresentation->presentAmount($sib->freight_total, $maySeeFreight),
                    'show_url' => route('branch.lorry-receipts.show', [$sib], absolute: false),
                    'print_url' => route('branch.lorry-receipts.print', [$sib], absolute: false),
                    'edit_url' => $sib->status === LrStatus::Pending
                        ? route('branch.lorry-receipts.edit', [$sib], absolute: false)
                        : null,
                ];
            })->values()->all(),
            'show_url' => route('branch.trips.show', [$trip], absolute: false),
            'expenses_url' => route('branch.trips.expenses', [$trip], absolute: false),
            'multi_point_url' => route('branch.trips.multi-point', [$trip], absolute: false),
        ];
    }

    private function activeBrokerInvoice(LorryReceipt $lr): ?BrokerInvoice
    {
        if (! $lr->relationLoaded('brokerInvoiceLines')) {
            return null;
        }

        foreach ($lr->brokerInvoiceLines as $line) {
            if ($line->deleted_at !== null) {
                continue;
            }
            $invoice = $line->brokerInvoice;
            if ($invoice !== null && $invoice->deleted_at === null && $invoice->status !== BrokerInvoiceStatus::Cancelled) {
                return $invoice;
            }
        }

        return null;
    }
}
