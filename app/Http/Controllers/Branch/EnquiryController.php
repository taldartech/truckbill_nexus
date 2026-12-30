<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Broker\LorryHire\LorryHireCalculationService;
use App\Domains\Communications\CommunicationConsentService;
use App\Domains\Communications\CommunicationCreditService;
use App\Domains\Communications\CommunicationProviderRegistry;
use App\Domains\Communications\DocumentCommunicationSummaryService;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Consignment\Support\FreightRateTypeCatalog;
use App\Domains\Enquiry\EnquiryAssignmentService;
use App\Domains\Enquiry\EnquiryBookingDetailsService;
use App\Domains\Enquiry\EnquiryConversionService;
use App\Domains\Enquiry\EnquiryFollowUpService;
use App\Domains\Enquiry\EnquiryQuotationComparisonService;
use App\Domains\Enquiry\EnquiryQuotationService;
use App\Domains\Enquiry\EnquiryService;
use App\Domains\Enquiry\Enums\EnquirySource;
use App\Domains\Enquiry\Enums\EnquiryStatus;
use App\Domains\Enquiry\Enums\QuotationSelectionStatus;
use App\Domains\Enquiry\Exceptions\EnquiryAuthorizationException;
use App\Domains\Enquiry\Exceptions\EnquiryConflictException;
use App\Domains\Enquiry\Exceptions\EnquiryDomainException;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Party\Enums\DriverType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Master\Vehicle\VehicleOptionQuery;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\WhatsApp\Enums\WhatsAppMessagePurpose;
use App\Domains\WhatsApp\WhatsAppDeliveryGate;
use App\Domains\WhatsApp\WhatsAppTemplateService;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Branch\Concerns\PresentsBiltyForm;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\CommunicationTemplate;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Enquiry;
use App\Models\EnquiryAssignmentHistory;
use App\Models\EnquiryCommunicationLink;
use App\Models\EnquiryFollowUp;
use App\Models\EnquiryGoodsRow;
use App\Models\EnquiryQuotation;
use App\Models\EnquiryQuotationBroadcastRequest;
use App\Models\EnquiryQuotationRevision;
use App\Models\EnquiryQuotationSelectionHistory;
use App\Models\EnquiryStatusHistory;
use App\Models\Party;
use App\Models\User;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Weight\OperationalWeight;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Branch Enquiry Register, Single Operational Booking Workspace, and Combined Broker Conversion.
 */
class EnquiryController extends Controller
{
    use AuthorizesBranchPanel;
    use PresentsBiltyForm;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly EnquiryService $enquiries,
        private readonly EnquiryAssignmentService $assignments,
        private readonly EnquiryFollowUpService $followUps,
        private readonly EnquiryQuotationService $quotations,
        private readonly EnquiryConversionService $conversions,
        private readonly EnquiryQuotationComparisonService $comparison = new EnquiryQuotationComparisonService,
        private readonly ?EnquiryBookingDetailsService $bookingDetails = null,
        private readonly FreightAmountPresentation $freightPresentation = new FreightAmountPresentation,
    ) {}

    private function bookingDetails(): EnquiryBookingDetailsService
    {
        return $this->bookingDetails ?? app(EnquiryBookingDetailsService::class);
    }

    public function store(Request $request, Company $company, Branch $branch): JsonResponse|RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::ENQUIRY_CREATE);

        $payload = $this->validatedCreatePayload($request);

        try {
            $enquiry = $this->enquiries->createManual($company, $branch, $actor, $payload);
        } catch (ValidationException $e) {
            throw $e;
        } catch (EnquiryAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (EnquiryDomainException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            throw ValidationException::withMessages(['customer_party_id' => $e->getMessage()]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $this->enquiryPayload(
                    $enquiry->load('goodsRows', 'statusHistories'),
                    $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch),
                ),
            ], 201);
        }

        return redirect()
            ->route('branch.enquiries.show', [$enquiry])
            ->with('success', 'Enquiry created.');
    }

    public function update(Request $request, Enquiry $enquiry, Company $company, Branch $branch): JsonResponse|RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::ENQUIRY_EDIT);

        if ($enquiry->company_id !== $company->id || ($enquiry->branch_id !== null && $enquiry->branch_id !== $branch->id)) {
            abort(404);
        }

        $payload = $this->validatedUpdatePayload($request);
        $remark = trim((string) ($payload['remark'] ?? $request->input('remark', '')));

        try {
            $updated = $this->enquiries->updateManual($company, $branch, $enquiry, $actor, $payload, $remark);
        } catch (ValidationException $e) {
            throw $e;
        } catch (EnquiryAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (EnquiryDomainException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            throw ValidationException::withMessages(['remark' => $e->getMessage()]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $this->enquiryPayload(
                    $updated->load('goodsRows'),
                    $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch),
                ),
            ]);
        }

        return redirect()
            ->route('branch.enquiries.show', [$enquiry])
            ->with('success', 'Enquiry updated.');
    }

    public function linkCustomer(Request $request, Enquiry $enquiry, Company $company, Branch $branch): JsonResponse|RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::ENQUIRY_EDIT);
        $this->assertEnquiryRouteScope($enquiry, $company, $branch, $actor);

        $validated = $request->validate([
            'customer_party_id' => ['required', 'uuid'],
            'remark' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $updated = $this->enquiries->linkCustomer(
                $company,
                $branch,
                $enquiry,
                $actor,
                (string) $validated['customer_party_id'],
                $validated['remark'] ?? null,
            );
        } catch (EnquiryAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (EnquiryDomainException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->withErrors(['customer_party_id' => $e->getMessage()]);
        }

        if ($request->expectsJson()) {
            return response()->json(['data' => $this->enquiryPayload($updated, $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch))]);
        }

        return back()->with('success', 'Customer Master linked to enquiry.');
    }

    public function changeStatus(Request $request, Enquiry $enquiry, Company $company, Branch $branch): JsonResponse|RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::ENQUIRY_EDIT);
        $this->assertEnquiryRouteScope($enquiry, $company, $branch, $actor);

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in([
                EnquiryStatus::OnHold->value,
                EnquiryStatus::Cancelled->value,
                EnquiryStatus::Rejected->value,
                EnquiryStatus::New->value,
            ])],
            'remark' => ['required', 'string', 'min:1', 'max:500'],
        ]);

        try {
            $updated = $this->enquiries->changeStatus(
                $company,
                $branch,
                $enquiry,
                $actor,
                EnquiryStatus::from((string) $validated['status']),
                (string) $validated['remark'],
            );
        } catch (EnquiryAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (EnquiryDomainException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->withErrors(['status' => $e->getMessage()]);
        }

        if ($request->expectsJson()) {
            return response()->json(['data' => $this->enquiryPayload($updated, $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch))]);
        }

        return back()->with('success', 'Enquiry status updated to '.$updated->status->label().'.');
    }

    /**
     * Compact Enquiry Register with server-side filters and pagination.
     */
    public function index(Request $request, Company $company, Branch $branch): JsonResponse|Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::ENQUIRY_VIEW);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $perPage = min(100, max(1, (int) $request->input('per_page', 20)));
        $includeUnassigned = $request->boolean('unassigned')
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::ENQUIRY_ASSIGN, $company, $branch);

        $search = trim((string) $request->input('q', ''));
        $dateFrom = $this->optionalDateString($request->input('date_from'));
        $dateTo = $this->optionalDateString($request->input('date_to'));
        $statusFilter = trim((string) $request->input('status', ''));
        $customerPartyId = $this->optionalUuid($request->input('customer_party_id'));
        $fromStation = trim((string) $request->input('from_station', ''));
        $toStation = trim((string) $request->input('to_station', ''));
        $sourceFilter = trim((string) $request->input('source', ''));
        $assignedUserId = is_numeric($request->input('assigned_user_id')) ? (int) $request->input('assigned_user_id') : null;

        $query = Enquiry::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->with([
                'goodsRows' => fn ($q) => $q->orderBy('position'),
                'goodsRows.goodsType:id,name',
                'customerParty:id,name,short_name',
                'consignorParty:id,name,short_name',
                'consigneeParty:id,name,short_name',
                'fromCity:id,name',
                'fromState:id,name',
                'toCity:id,name',
                'toState:id,name',
                'vehicleType:id,name',
                'assignedUser:id,name',
                'quotations' => fn ($q) => $q->whereNull('deleted_at')->with('transporter:id,name,short_name'),
                'conversion.lorryReceiptLinks',
            ])
            ->withCount(['quotations' => fn ($q) => $q->whereNull('deleted_at')])
            ->orderByDesc('created_at');

        if ($includeUnassigned) {
            $query->where(function ($builder) use ($branch): void {
                $builder->where('branch_id', $branch->id)->orWhereNull('branch_id');
            });
        } else {
            $query->where('branch_id', $branch->id);
        }

        if ($search !== '') {
            $query->where(function ($builder) use ($search): void {
                CaseInsensitiveLike::whereAnyContains($builder, [
                    'enquiry_number',
                    'party_name',
                    'external_customer_name',
                    'external_business_name',
                    'external_reference',
                    'pickup_location',
                    'delivery_location',
                ], $search);
                $builder->orWhereHas('customerParty', function ($partyQuery) use ($search): void {
                    CaseInsensitiveLike::whereAnyContains($partyQuery, ['name', 'short_name'], $search);
                });
            });
        }

        if ($dateFrom !== null) {
            $query->whereDate('enquiry_date', '>=', $dateFrom);
        }

        if ($dateTo !== null) {
            $query->whereDate('enquiry_date', '<=', $dateTo);
        }

        if ($statusFilter !== '' && EnquiryStatus::tryFrom($statusFilter) !== null) {
            $query->where('status', $statusFilter);
        }

        if ($customerPartyId !== null) {
            $query->where('customer_party_id', $customerPartyId);
        }

        if ($fromStation !== '') {
            $query->where(function ($builder) use ($fromStation): void {
                CaseInsensitiveLike::whereAnyContains($builder, ['pickup_location'], $fromStation);
                $builder->orWhereHas('fromCity', fn ($c) => CaseInsensitiveLike::whereAnyContains($c, ['name'], $fromStation));
                $builder->orWhereHas('fromState', fn ($s) => CaseInsensitiveLike::whereAnyContains($s, ['name'], $fromStation));
            });
        }

        if ($toStation !== '') {
            $query->where(function ($builder) use ($toStation): void {
                CaseInsensitiveLike::whereAnyContains($builder, ['delivery_location'], $toStation);
                $builder->orWhereHas('toCity', fn ($c) => CaseInsensitiveLike::whereAnyContains($c, ['name'], $toStation));
                $builder->orWhereHas('toState', fn ($s) => CaseInsensitiveLike::whereAnyContains($s, ['name'], $toStation));
            });
        }

        if ($sourceFilter !== '' && EnquirySource::tryFrom($sourceFilter) !== null) {
            $query->where('source', $sourceFilter);
        }

        if ($assignedUserId !== null) {
            $query->where('assigned_user_id', $assignedUserId);
        }

        $page = $query->paginate($perPage)->withQueryString();
        $payload = [
            'data' => collect($page->items())
                ->map(fn (Enquiry $enquiry): array => $this->registerRowPayload($enquiry, $maySeeFreight))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'per_page' => $page->perPage(),
                'includes_unassigned' => $includeUnassigned,
                'unassigned_visibility_note' => 'Company unassigned queue requires enquiry.assign.',
            ],
        ];

        if ($request->expectsJson()) {
            return response()->json($payload);
        }

        $customers = app(PartyOptionQuery::class)
            ->forRoles($company, $branch, PartyRoleType::Customer, limit: 100, selectedId: $customerPartyId);

        return Inertia::render('branch/enquiries/index', [
            'company' => ['id' => $company->id, 'name' => $company->name],
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'filters' => [
                'q' => $search,
                'date_from' => $dateFrom ?? '',
                'date_to' => $dateTo ?? '',
                'status' => $statusFilter,
                'customer_party_id' => $customerPartyId ?? '',
                'from_station' => $fromStation,
                'to_station' => $toStation,
                'source' => $sourceFilter,
                'assigned_user_id' => $assignedUserId !== null ? (string) $assignedUserId : '',
                'unassigned' => $includeUnassigned,
            ],
            'status_options' => collect(EnquiryStatus::cases())
                ->filter(fn (EnquiryStatus $s): bool => $s !== EnquiryStatus::UnderReview)
                ->map(fn (EnquiryStatus $s): array => ['value' => $s->value, 'label' => $s->label()])
                ->values()
                ->all(),
            'source_options' => collect(EnquirySource::cases())
                ->map(fn (EnquirySource $s): array => ['value' => $s->value, 'label' => ucfirst($s->value === EnquirySource::Website->value ? 'API / Website' : $s->value)])
                ->values()
                ->all(),
            'customers' => $customers,
            'assignable_users' => $this->assignableUsers($company, $branch),
            'can_create' => $branch->isActive()
                && $this->authorizer->allowsCustomer($actor, PermissionCodes::ENQUIRY_CREATE, $company, $branch),
            'can_include_unassigned' => $this->authorizer->allowsCustomer($actor, PermissionCodes::ENQUIRY_ASSIGN, $company, $branch),
            'can_view_freight' => $maySeeFreight,
            'enquiries' => $payload,
            'urls' => [
                'index' => route('branch.enquiries.index'),
                'create' => route('branch.enquiries.create'),
                'parties_options' => route('branch.parties.options', absolute: false),
                'masters' => route('branch.masters.index'),
            ],
        ]);
    }

    /**
     * Remote paginated active Transporter Party search for Quotation Requests & Manual Quotations.
     */
    public function transporters(Request $request, Company $company, Branch $branch): JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::ENQUIRY_VIEW);

        $search = trim((string) $request->input('q', ''));
        $perPage = min(50, max(5, (int) $request->input('per_page', 15)));

        $query = Party::query()
            ->visibleInBranch($company->id, $branch->id)
            ->whereNull('deleted_at')
            ->whereHas('roles', function ($roles): void {
                $roles->where('role', PartyRoleType::Transporter->value)
                    ->whereNull('deactivated_at')
                    ->whereNull('deleted_at');
            })
            ->orderBy('name');

        if ($search !== '') {
            CaseInsensitiveLike::whereAnyContains($query, ['name', 'short_name', 'contact_number', 'email'], $search);
        }

        $page = $query->paginate($perPage);
        $consent = app(CommunicationConsentService::class);

        $items = collect($page->items())->map(function (Party $party) use ($company, $consent): array {
            $emailValid = filled($party->email) && filter_var((string) $party->email, FILTER_VALIDATE_EMAIL) !== false;
            $mobileDigits = preg_replace('/\D+/', '', (string) ($party->contact_number ?? '')) ?? '';
            $mobileValid = strlen($mobileDigits) >= 10;

            return [
                'id' => $party->id,
                'name' => $party->name,
                'short_name' => $party->short_name,
                'contact_number' => $party->contact_number,
                'email' => $party->email,
                'city' => $party->city,
                'state' => $party->state,
                'channels' => [
                    'whatsapp' => [
                        'has_contact' => $mobileValid,
                        'consented' => $mobileValid && $consent->allowsExternalDelivery(
                            $company,
                            CommunicationChannel::WhatsApp,
                            'party',
                            $party->id,
                            EnquiryQuotationService::EVENT_QUOTATION_REQUESTED,
                        ),
                    ],
                    'sms' => [
                        'has_contact' => $mobileValid,
                        'consented' => $mobileValid && $consent->allowsExternalDelivery(
                            $company,
                            CommunicationChannel::Sms,
                            'party',
                            $party->id,
                            EnquiryQuotationService::EVENT_QUOTATION_REQUESTED,
                        ),
                    ],
                    'email' => [
                        'has_contact' => $emailValid,
                        'consented' => $emailValid && $consent->allowsExternalDelivery(
                            $company,
                            CommunicationChannel::Email,
                            'party',
                            $party->id,
                            EnquiryQuotationService::EVENT_QUOTATION_REQUESTED,
                        ),
                    ],
                ],
            ];
        })->values()->all();

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'per_page' => $page->perPage(),
            ],
        ]);
    }

    public function create(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::ENQUIRY_CREATE);

        $customers = app(PartyOptionQuery::class)
            ->forRoles($company, $branch, PartyRoleType::Customer);

        $vehicleTypes = $this->catalogueOptions($company, OwnerCatalogueType::TruckType);
        $goodsTypes = $this->catalogueOptions($company, OwnerCatalogueType::GoodsType);
        $consignors = app(PartyOptionQuery::class)->forRoles($company, $branch, PartyRoleType::Customer);
        $consignees = app(PartyOptionQuery::class)->forRoles($company, $branch, PartyRoleType::Customer);

        return Inertia::render('branch/enquiries/create', [
            'company' => ['id' => $company->id, 'name' => $company->name],
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'customers' => $customers,
            'consignors' => $consignors,
            'consignees' => $consignees,
            'goods_types' => $goodsTypes,
            'vehicle_types' => $vehicleTypes,
            'urls' => [
                'index' => route('branch.enquiries.index'),
                'store' => route('branch.enquiries.store'),
                'parties_create' => route('branch.parties.create', absolute: false),
                'parties_store' => route('branch.parties.store', absolute: false),
                'parties_options' => route('branch.parties.options', absolute: false),
                'goods_types_store' => route('branch.goods-types.store', absolute: false),
                'truck_types_store' => route('branch.truck-types.store', absolute: false),
            ],
        ]);
    }

    public function show(Request $request, Enquiry $enquiry, Company $company, Branch $branch): JsonResponse|Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::ENQUIRY_VIEW);

        if ($enquiry->company_id !== $company->id) {
            abort(404);
        }

        $canSeeUnassigned = $enquiry->branch_id === null
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::ENQUIRY_ASSIGN, $company, $branch);

        if ($enquiry->branch_id !== null && $enquiry->branch_id !== $branch->id && ! $canSeeUnassigned) {
            abort(404);
        }

        $enquiry->load([
            'goodsRows.goodsType',
            'goodsRows.packageType',
            'statusHistories.actor',
            'assignmentHistories',
            'followUps',
            'quotations' => fn ($q) => $q->whereNull('deleted_at')->with([
                'transporter:id,name,short_name,contact_number,email',
                'vehicleType:id,name',
                'finalizedByUser:id,name',
                'revisions.actor:id,name',
            ]),
            'selectionHistories',
            'broadcastRequests.targets',
            'communicationLinks' => fn ($q) => $q->with([
                'transporter:id,name,short_name,contact_number,email',
                'deliveryRequest.attempts',
                'actor:id,name',
            ])->orderByDesc('requested_at'),
            'conversion.lorryReceiptLinks.lorryReceipt',
            'conversion.lorryReceiptLinks.lorryHire',
            'assignedUser',
            'createdByUser',
            'customerParty',
            'consignorParty',
            'consigneeParty',
            'fromCity',
            'fromState',
            'toCity',
            'toState',
            'vehicleType',
        ]);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $data = $this->enquiryPayload($enquiry, $maySeeFreight);

        $isOwner = (int) $actor->id === (int) $company->owner_user_id;
        $canAssign = $isOwner || $this->authorizer->allowsCustomer($actor, PermissionCodes::ENQUIRY_ASSIGN, $company, $branch);
        $canEdit = $isOwner || $this->authorizer->allowsCustomer($actor, PermissionCodes::ENQUIRY_EDIT, $company, $branch);
        $canRequestQuotations = $isOwner || $this->authorizer->allowsCustomer($actor, PermissionCodes::QUOTATION_BROADCAST, $company, $branch);
        $canRecordQuotations = $isOwner || $this->authorizer->allowsCustomer($actor, PermissionCodes::QUOTATION_CREATE, $company, $branch);
        $canEditQuotations = $isOwner || $this->authorizer->allowsCustomer($actor, PermissionCodes::QUOTATION_EDIT, $company, $branch);
        $canFinalizeTransporter = $isOwner || $this->authorizer->allowsCustomer($actor, PermissionCodes::QUOTATION_SELECT, $company, $branch);
        $canConvert = $isOwner || $this->authorizer->allowsCustomer($actor, PermissionCodes::ENQUIRY_CONVERT, $company, $branch);
        $canCreateBilty = $isOwner || $this->authorizer->allowsCustomer($actor, PermissionCodes::LR_CREATE, $company, $branch);
        $lorryHireSubscribed = app(CompanyCapabilityResolver::class)->allowsMutate($company, CompanyCapabilities::BROKER_LORRY_HIRE);
        $canCreateLorryHire = $lorryHireSubscribed && (
            $isOwner || $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_LORRY_HIRE_CREATE, $company, $branch)
        );
        $brokerEntitled = app(CoreModuleEntitlementResolver::class)->isEntitled($company, SubscriptionModule::Broker);

        if ($request->expectsJson()) {
            return response()->json(['data' => $data]);
        }

        $conversionPreview = $canConvert
            ? $this->redactConversionPreview(
                $this->conversions->preview($company, $branch, $enquiry),
                $maySeeFreight,
            )
            : null;

        $bookingDetails = $this->bookingDetails()->present($company, $branch, $enquiry, $actor, $maySeeFreight);

        $partyOptions = app(PartyOptionQuery::class);
        $customers = $partyOptions->forRoles($company, $branch, PartyRoleType::Customer, 100, selectedId: $enquiry->customer_party_id);
        $consignors = $partyOptions->forRoles($company, $branch, PartyRoleType::Customer, 100, selectedId: $enquiry->consignor_party_id);
        $consignees = $partyOptions->forRoles($company, $branch, PartyRoleType::Customer, 100, selectedId: $enquiry->consignee_party_id);

        $bookingVehicleId = is_array($bookingDetails['draft'] ?? null) ? ($bookingDetails['draft']['vehicle_id'] ?? null) : null;
        $bookingDriverId = is_array($bookingDetails['draft'] ?? null) ? ($bookingDetails['draft']['driver_party_id'] ?? null) : null;
        $drivers = $partyOptions->forRoles($company, $branch, PartyRoleType::Driver, 100, selectedId: $bookingDriverId ?: null, driverType: DriverType::Temporary);
        $vehicles = $this->marketVehicleOptions($company, $branch, is_string($bookingVehicleId) && $bookingVehicleId !== '' ? $bookingVehicleId : null);

        $quotationComm = $this->quotationCommContext($company, $branch, $enquiry, $request->user());

        $masterUrls = $this->biltyMasterUrls($actor, $company, $branch, $this->access, $this->authorizer);

        return Inertia::render('branch/enquiries/show', [
            'company' => ['id' => $company->id, 'name' => $company->name],
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'enquiry' => $data,
            'customers' => $customers,
            'consignors' => $consignors,
            'consignees' => $consignees,
            'drivers' => $drivers,
            'vehicles' => $vehicles,
            'goods_types' => $this->catalogueOptions($company, OwnerCatalogueType::GoodsType),
            'package_types' => $this->catalogueOptions($company, OwnerCatalogueType::PackageType),
            'vehicle_types' => $this->catalogueOptions($company, OwnerCatalogueType::TruckType),
            'rate_type_options' => FreightRateTypeCatalog::inertiaOptions(),
            'vehicle_quick_create' => $this->vehicleQuickCreateOptions(
                $company,
                $branch,
                $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer)['can_create'],
            ),
            'branches' => $this->branchOptions($company),
            'assignable_users' => $this->assignableUsers($company, $branch),
            'booking_details' => $bookingDetails,
            'conversion_preview' => $conversionPreview,
            'quotation_comm' => $quotationComm,
            'capabilities' => [
                'assign' => $canAssign,
                'edit' => $canEdit,
                'request_quotations' => $canRequestQuotations,
                'record_quotations' => $canRecordQuotations,
                'edit_quotations' => $canEditQuotations,
                'finalize_transporter' => $canFinalizeTransporter,
                'request_booking_details' => $canEdit,
                'convert' => $canConvert,
                'create_bilty' => $canCreateBilty,
                'create_lorry_hire' => $canCreateLorryHire,
                'broker_entitled' => $brokerEntitled,
                'view_freight' => $maySeeFreight,
                'override_tds' => $isOwner || $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_LORRY_HIRE_EDIT, $company, $branch),
            ],
            'urls' => [
                ...$masterUrls,
                'index' => route('branch.enquiries.index'),
                'update' => route('branch.enquiries.update', [$enquiry]),
                'link_customer' => route('branch.enquiries.link-customer', [$enquiry]),
                'status' => route('branch.enquiries.status', [$enquiry]),
                'assign' => route('branch.enquiries.assign', [$enquiry]),
                'transporters_search' => route('branch.enquiries.transporters'),
                'quotation_requests_create' => $canRequestQuotations
                    ? route('branch.enquiries.quotation-requests.create', [$enquiry])
                    : null,
                'quotation_requests_store' => route('branch.enquiries.quotation-requests.store', [$enquiry]),
                'quotation_store' => route('branch.enquiries.quotations.store', [$enquiry]),
                'booking_details_update' => route('branch.enquiries.booking-details.update', [$enquiry]),
                'pending_details_requests_store' => route('branch.enquiries.pending-details-requests.store', [$enquiry]),
                'broadcast' => route('branch.enquiries.quotation-broadcasts.store', [$enquiry]),
                'conversion_preview' => route('branch.enquiries.conversion-preview', [$enquiry]),
                'convert' => route('branch.enquiries.convert', [$enquiry]),
            ],
            'communication' => app(DocumentCommunicationSummaryService::class)->forSubject(
                actor: $actor,
                company: $company,
                branch: $branch,
                subjectType: 'enquiry',
                subjectId: $enquiry->id,
                documentLabel: 'Enquiry '.$enquiry->enquiry_number,
                eventCode: 'enquiry.created',
                candidateRecipients: [
                    [
                        'role' => 'customer',
                        'label' => 'Customer',
                        'party' => $enquiry->customerParty,
                        'name' => $enquiry->external_customer_name ?? $enquiry->party_name,
                        'email' => $enquiry->external_customer_email,
                        'mobile' => $enquiry->external_customer_phone,
                    ],
                    ['role' => 'consignor', 'label' => 'Consignor', 'party' => $enquiry->consignorParty],
                    ['role' => 'consignee', 'label' => 'Consignee', 'party' => $enquiry->consigneeParty],
                ],
            ),
        ]);
    }

    public function assign(Request $request, Enquiry $enquiry, Company $company, Branch $branch): RedirectResponse|JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::ENQUIRY_ASSIGN);
        $this->assertEnquiryRouteScope($enquiry, $company, $branch, $actor);

        $payload = $request->validate([
            'remark' => ['required', 'string', 'min:1'],
            'to_branch_id' => ['nullable', 'uuid'],
            'to_assigned_user_id' => ['nullable', 'integer'],
        ]);

        try {
            $updated = $this->assignments->assign($company, $branch, $enquiry, $actor, $payload);
        } catch (ValidationException $e) {
            throw $e;
        } catch (EnquiryAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (EnquiryDomainException $e) {
            return back()->withErrors($e->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $this->enquiryPayload(
                    $updated,
                    $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch),
                ),
            ]);
        }

        return back()->with('success', 'Enquiry assignment updated.');
    }

    public function storeFollowUp(Request $request, Enquiry $enquiry, Company $company, Branch $branch): RedirectResponse|JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::ENQUIRY_EDIT);
        $this->assertEnquiryRouteScope($enquiry, $company, $branch, $actor);

        $payload = $request->validate([
            'follow_up_at' => ['required', 'date'],
            'remarks' => ['required', 'string', 'min:1'],
        ]);

        try {
            $followUp = $this->followUps->add($company, $branch, $enquiry, $actor, $payload);
        } catch (EnquiryAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (EnquiryDomainException $e) {
            return back()->withErrors($e->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json(['data' => $followUp], 201);
        }

        return back()->with('success', 'Follow-up added.');
    }

    public function completeFollowUp(
        Request $request,
        Enquiry $enquiry,
        EnquiryFollowUp $followUp,
        Company $company,
        Branch $branch,
    ): RedirectResponse {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::ENQUIRY_EDIT);
        $this->assertEnquiryRouteScope($enquiry, $company, $branch, $actor);

        try {
            $this->followUps->complete($company, $branch, $enquiry, $followUp, $actor);
        } catch (EnquiryAuthorizationException|EnquiryDomainException $e) {
            return back()->withErrors($e->getMessage());
        }

        return back()->with('success', 'Follow-up marked complete.');
    }

    public function createQuotationRequest(Request $request, Enquiry $enquiry, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::QUOTATION_BROADCAST);
        $this->assertEnquiryRouteScope($enquiry, $company, $branch, $actor);

        $isOwner = (int) $actor->id === (int) $company->owner_user_id;
        $canRequestQuotations = $isOwner || $this->authorizer->allowsCustomer($actor, PermissionCodes::QUOTATION_BROADCAST, $company, $branch);

        if (! $canRequestQuotations) {
            abort(403);
        }

        $enquiry->loadMissing([
            'vehicleType:id,name',
            'goodsRows.goodsType:id,name',
        ]);

        return Inertia::render('branch/enquiries/request-quotations', [
            'company' => ['id' => $company->id, 'name' => $company->name],
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'enquiry' => $this->enquiryRequestQuotationsSummary($enquiry),
            'quotation_comm' => $this->quotationCommContext($company, $branch, $enquiry, $request->user()),
            'capabilities' => [
                'request_quotations' => true,
            ],
            'urls' => [
                'show' => route('branch.enquiries.show', [$enquiry]),
                'transporters_search' => route('branch.enquiries.transporters'),
                'quotation_requests_store' => route('branch.enquiries.quotation-requests.store', [$enquiry]),
            ],
        ]);
    }

    public function storeQuotationRequests(Request $request, Enquiry $enquiry, Company $company, Branch $branch): RedirectResponse|JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::QUOTATION_BROADCAST);
        $this->assertEnquiryRouteScope($enquiry, $company, $branch, $actor);

        $payload = $request->validate([
            'transporter_party_ids' => ['required', 'array', 'min:1'],
            'transporter_party_ids.*' => ['uuid'],
            'channels' => ['required', 'array', 'min:1'],
            'channels.*' => ['string', 'in:whatsapp,sms,email'],
            'template_id' => ['nullable', 'uuid'],
            'template_ids' => ['nullable', 'array'],
            'message' => ['nullable', 'string', 'max:4000'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
        ]);

        try {
            $result = $this->quotations->requestQuotations($company, $branch, $enquiry, $actor, $payload);
        } catch (ValidationException $e) {
            throw $e;
        } catch (EnquiryAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (EnquiryDomainException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->withErrors(['transporter_party_ids' => $e->getMessage()]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'data' => [
                    'broadcast_request' => $result['broadcast_request'],
                    'links' => $result['links'],
                ],
            ], 201);
        }

        $queued = count($result['links']);
        $message = $queued > 0
            ? "Quotation requests queued for {$queued} transporters."
            : 'Quotation requests initiated.';

        return redirect()
            ->route('branch.enquiries.show', [$enquiry])
            ->with('success', $message);
    }

    public function resendQuotationRequest(
        Request $request,
        Enquiry $enquiry,
        EnquiryCommunicationLink $link,
        Company $company,
        Branch $branch,
    ): RedirectResponse|JsonResponse {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::QUOTATION_BROADCAST);
        $this->assertEnquiryRouteScope($enquiry, $company, $branch, $actor);

        $payload = $request->validate([
            'channel' => ['nullable', 'string', 'in:whatsapp,sms,email'],
            'template_id' => ['nullable', 'uuid'],
            'message' => ['nullable', 'string', 'max:4000'],
        ]);

        try {
            $resent = $this->quotations->resendQuotationRequest($company, $branch, $enquiry, $link, $actor, $payload);
        } catch (ValidationException $e) {
            throw $e;
        } catch (EnquiryAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (EnquiryDomainException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->withErrors(['resend' => $e->getMessage()]);
        }

        if ($request->expectsJson()) {
            return response()->json(['data' => $resent], 201);
        }

        return back()->with('success', 'Quotation request resent.');
    }

    public function storeQuotation(Request $request, Enquiry $enquiry, Company $company, Branch $branch): RedirectResponse|JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::QUOTATION_CREATE);
        $this->assertEnquiryRouteScope($enquiry, $company, $branch, $actor);

        $payload = $request->validate([
            'transporter_party_id' => ['required', 'uuid'],
            'quotation_date' => ['nullable', 'date'],
            'quoted_freight' => ['required', 'numeric', 'gt:0'],
            'rate_basis' => ['nullable', 'string', 'max:64'],
            'rate_type' => ['nullable', 'string', 'max:64'],
            'rate_semantics' => ['nullable', 'string', Rule::in(['weight_mt', 'weight_kg'])],
            'vehicle_type_id' => ['nullable', 'uuid'],
            'vehicle_quantity' => ['nullable', 'integer', 'min:1'],
            'advance_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_terms' => ['nullable', 'string', 'max:255'],
            'expected_delivery_duration' => ['nullable', 'string', 'max:255'],
            'expected_vehicle_availability' => ['nullable', 'string', 'max:255'],
            'valid_until' => ['nullable', 'date'],
            'extra_charges_amount' => ['nullable', 'numeric', 'min:0'],
            'extra_charges_description' => ['nullable', 'string'],
            'remarks' => ['nullable', 'string'],
        ]);

        try {
            $quotation = $this->quotations->create($company, $branch, $enquiry, $actor, $payload);
        } catch (EnquiryConflictException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 409);
            }

            return back()->withErrors(['transporter_party_id' => $e->getMessage()]);
        } catch (EnquiryAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (EnquiryDomainException $e) {
            return back()->withErrors($e->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json(['data' => $quotation], 201);
        }

        return back()->with('success', 'Transporter quotation recorded.');
    }

    public function updateQuotation(
        Request $request,
        Enquiry $enquiry,
        EnquiryQuotation $quotation,
        Company $company,
        Branch $branch,
    ): RedirectResponse|JsonResponse {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::QUOTATION_EDIT);
        $this->assertEnquiryRouteScope($enquiry, $company, $branch, $actor);

        $payload = $request->validate([
            'remark' => ['required', 'string', 'min:1'],
            'quotation_date' => ['nullable', 'date'],
            'quoted_freight' => ['required', 'numeric', 'gt:0'],
            'rate_basis' => ['nullable', 'string', 'max:64'],
            'rate_type' => ['nullable', 'string', 'max:64'],
            'rate_semantics' => ['nullable', 'string', Rule::in(['weight_mt', 'weight_kg'])],
            'vehicle_type_id' => ['nullable', 'uuid'],
            'advance_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_terms' => ['nullable', 'string', 'max:255'],
            'expected_delivery_duration' => ['nullable', 'string', 'max:255'],
            'expected_vehicle_availability' => ['nullable', 'string', 'max:255'],
            'valid_until' => ['nullable', 'date'],
            'extra_charges_amount' => ['nullable', 'numeric', 'min:0'],
            'extra_charges_description' => ['nullable', 'string'],
            'remarks' => ['nullable', 'string'],
        ]);

        try {
            $updated = $this->quotations->update(
                $company,
                $branch,
                $enquiry,
                $quotation,
                $actor,
                $payload,
                (string) $payload['remark'],
            );
        } catch (EnquiryConflictException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 409);
            }

            return back()->withErrors(['quotation' => $e->getMessage()]);
        } catch (EnquiryAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (EnquiryDomainException $e) {
            return back()->withErrors($e->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json(['data' => $updated]);
        }

        return back()->with('success', 'Quotation revised.');
    }

    public function selectQuotation(
        Request $request,
        Enquiry $enquiry,
        EnquiryQuotation $quotation,
        Company $company,
        Branch $branch,
    ): RedirectResponse|JsonResponse {
        return $this->finalizeTransporter($request, $enquiry, $quotation, $company, $branch);
    }

    public function finalizeTransporter(
        Request $request,
        Enquiry $enquiry,
        EnquiryQuotation $quotation,
        Company $company,
        Branch $branch,
    ): RedirectResponse|JsonResponse {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::QUOTATION_SELECT);
        $this->assertEnquiryRouteScope($enquiry, $company, $branch, $actor);

        $validated = $request->validate([
            'agreed_freight' => ['nullable', 'numeric', 'gt:0'],
            'remark' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $updated = $this->quotations->finalizeTransporter(
                company: $company,
                branch: $branch,
                enquiry: $enquiry,
                quotation: $quotation,
                actor: $actor,
                agreedFreight: $validated['agreed_freight'] ?? null,
                remark: $validated['remark'] ?? null,
            );
        } catch (EnquiryAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (EnquiryDomainException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->withErrors($e->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $this->enquiryPayload(
                    $updated,
                    $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch),
                ),
            ]);
        }

        return back()->with('success', 'Transporter finalized. Complete pending booking details to proceed.');
    }

    public function changeFinalizedTransporter(
        Request $request,
        Enquiry $enquiry,
        EnquiryQuotation $quotation,
        Company $company,
        Branch $branch,
    ): RedirectResponse|JsonResponse {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::QUOTATION_SELECT);
        $this->assertEnquiryRouteScope($enquiry, $company, $branch, $actor);

        $validated = $request->validate([
            'remark' => ['required', 'string', 'min:1', 'max:500'],
            'agreed_freight' => ['nullable', 'numeric', 'gt:0'],
        ]);

        try {
            $updated = $this->quotations->changeFinalizedTransporter(
                company: $company,
                branch: $branch,
                enquiry: $enquiry,
                newQuotation: $quotation,
                actor: $actor,
                remark: (string) $validated['remark'],
                agreedFreight: $validated['agreed_freight'] ?? null,
            );
        } catch (EnquiryConflictException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 409);
            }

            return back()->withErrors(['quotation' => $e->getMessage()]);
        } catch (EnquiryAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (EnquiryDomainException $e) {
            return back()->withErrors($e->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $this->enquiryPayload(
                    $updated,
                    $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch),
                ),
            ]);
        }

        return back()->with('success', 'Finalized transporter changed and transporter-specific booking details reset.');
    }

    public function saveBookingDetails(Request $request, Enquiry $enquiry, Company $company, Branch $branch): RedirectResponse|JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::ENQUIRY_EDIT);
        $this->assertEnquiryRouteScope($enquiry, $company, $branch, $actor);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        try {
            $details = $this->bookingDetails()->saveDraft($company, $branch, $enquiry, $actor, $request->all(), $maySeeFreight);
        } catch (EnquiryConflictException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 409);
            }

            return back()->withErrors(['booking_details' => $e->getMessage()]);
        } catch (EnquiryAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (EnquiryDomainException $e) {
            return back()->withErrors($e->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json(['data' => $details]);
        }

        return back()->with('success', 'Booking details saved.');
    }

    public function requestPendingDetails(Request $request, Enquiry $enquiry, Company $company, Branch $branch): RedirectResponse|JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::ENQUIRY_EDIT);
        $this->assertEnquiryRouteScope($enquiry, $company, $branch, $actor);

        $payload = $request->validate([
            'channel' => ['required', 'string', 'in:whatsapp,sms,email'],
            'requested_fields' => ['required', 'array', 'min:1'],
            'requested_fields.*' => ['string', 'max:120'],
            'template_id' => ['nullable', 'uuid'],
            'message' => ['nullable', 'string', 'max:4000'],
        ]);

        try {
            $link = $this->bookingDetails()->requestPendingDetails($company, $branch, $enquiry, $actor, $payload);
        } catch (ValidationException $e) {
            throw $e;
        } catch (EnquiryConflictException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 409);
            }

            return back()->withErrors(['requested_fields' => $e->getMessage()]);
        } catch (EnquiryAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (EnquiryDomainException $e) {
            return back()->withErrors($e->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json(['data' => $link], 201);
        }

        return back()->with('success', 'Pending booking details request sent to transporter.');
    }

    public function storeQuotationBroadcast(Request $request, Enquiry $enquiry, Company $company, Branch $branch): RedirectResponse|JsonResponse
    {
        return $this->storeQuotationRequests($request, $enquiry, $company, $branch);
    }

    public function conversionPreview(Request $request, Enquiry $enquiry, Company $company, Branch $branch): JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::ENQUIRY_CONVERT);
        $this->assertEnquiryRouteScope($enquiry, $company, $branch, $actor);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        return response()->json([
            'data' => $this->redactConversionPreview(
                $this->conversions->preview($company, $branch, $enquiry),
                $maySeeFreight,
            ),
        ]);
    }

    public function convert(Request $request, Enquiry $enquiry, Company $company, Branch $branch): RedirectResponse|JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::ENQUIRY_CONVERT);
        $this->assertEnquiryRouteScope($enquiry, $company, $branch, $actor);

        $payload = $request->validate([
            'workflow_context' => ['nullable', 'string', 'in:broker,own_fleet,partload'],
            'vehicle_id' => ['nullable', 'uuid'],
            'from_station_id' => ['nullable', 'uuid'],
            'to_station_id' => ['nullable', 'uuid'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
            'remark' => ['nullable', 'string'],
            'booking_details' => ['nullable', 'array'],
            'vehicles' => ['nullable', 'array', 'min:1'],
            'vehicles.*.goods' => ['required_with:vehicles', 'array', 'min:1'],
            'vehicles.*.goods.*.goods_row_id' => ['required_with:vehicles', 'uuid'],
            'vehicles.*.goods.*.package_count' => ['nullable', 'numeric', 'min:0'],
            'vehicles.*.goods.*.actual_weight' => ['nullable', 'numeric', 'min:0'],
            'vehicles.*.goods.*.charged_weight' => ['nullable', 'numeric', 'min:0'],
        ]);

        if (! isset($payload['workflow_context'])) {
            $payload['workflow_context'] = 'broker';
        }

        try {
            $result = $this->conversions->convert($company, $branch, $enquiry, $actor, $payload);
        } catch (EnquiryConflictException $e) {
            if ($request->expectsJson()) {
                $existing = $enquiry->fresh(['conversion.lorryReceiptLinks']);

                return response()->json([
                    'message' => $e->getMessage(),
                    'data' => $existing?->conversion !== null ? [
                        'conversion_id' => $existing->conversion->id,
                        'lorry_receipt_ids' => $existing->conversion->lorryReceiptLinks->pluck('lorry_receipt_id')->all(),
                        'lorry_hire_ids' => $existing->conversion->lorryReceiptLinks->pluck('lorry_hire_id')->filter()->values()->all(),
                    ] : null,
                ], 409);
            }

            return back()->withErrors(['conversion' => $e->getMessage()]);
        } catch (EnquiryAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (EnquiryDomainException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->withErrors(['conversion' => $e->getMessage()]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'data' => [
                    'conversion_id' => $result['conversion']->id,
                    'lorry_receipt_ids' => collect($result['lorry_receipts'])->pluck('id')->all(),
                    'lorry_hire_ids' => collect($result['lorry_hires'])->pluck('id')->all(),
                ],
            ], 201);
        }

        $hireCount = count($result['lorry_hires']);
        $lr = $result['lorry_receipts'][0] ?? null;
        $hire = $result['lorry_hires'][0] ?? null;

        if ($hireCount > 0 && $lr !== null && $hire !== null) {
            return redirect()
                ->route('branch.enquiries.show', [$enquiry])
                ->with('success', sprintf('Created Bilty %s and Lorry Hire %s.', $lr->lr_number, $hire->hire_number));
        }

        return redirect()
            ->route('branch.lorry-receipts.show', [$lr])
            ->with('success', 'Enquiry converted to '.count($result['lorry_receipts']).' Unified LR(s).');
    }

    /**
     * @return array{
     *     variables: array<string, mixed>,
     *     templates: array<int, array{id: string, channel: string, name: string, subject: string|null, body: string}>,
     *     pending_details_templates: array<int, array{id: string, channel: string, name: string, subject: string|null, body: string}>,
     *     channel_availability: array{
     *         whatsapp: array{available: bool, provider_key: string, is_sandbox: bool, reason: string|null},
     *         sms: array{available: bool, provider_key: string, is_sandbox: bool, reason: string|null},
     *         email: array{available: bool, provider_key: string, is_sandbox: bool, reason: string|null}
     *     },
     *     pending_details_channel_availability: array{
     *         whatsapp: array{available: bool, provider_key: string, is_sandbox: bool, reason: string|null},
     *         sms: array{available: bool, provider_key: string, is_sandbox: bool, reason: string|null},
     *         email: array{available: bool, provider_key: string, is_sandbox: bool, reason: string|null}
     *     },
     *     available_credits: array{whatsapp: int, sms: int, email: int}
     * }
     */
    private function quotationCommContext(Company $company, Branch $branch, Enquiry $enquiry, ?User $actor): array
    {
        $providers = app(CommunicationProviderRegistry::class);
        $credits = app(CommunicationCreditService::class);
        $channelAvailability = [
            'whatsapp' => $providers->channelAvailability(CommunicationChannel::WhatsApp),
            'sms' => $providers->channelAvailability(CommunicationChannel::Sms),
            'email' => $providers->channelAvailability(CommunicationChannel::Email),
        ];
        [$quotationWhatsApp, $quotationWhatsAppTemplate] = $this->whatsAppEnquiryContext($company, $branch, WhatsAppMessagePurpose::QuotationRequest, $actor, $channelAvailability['whatsapp']);
        [$detailsWhatsApp, $detailsWhatsAppTemplate] = $this->whatsAppEnquiryContext($company, $branch, WhatsAppMessagePurpose::BookingDetailsRequest, $actor, $channelAvailability['whatsapp']);
        $availableCredits = [
            'whatsapp' => $credits->availableMicros($company, CommunicationChannel::WhatsApp),
            'sms' => $credits->availableMicros($company, CommunicationChannel::Sms),
            'email' => $credits->availableMicros($company, CommunicationChannel::Email),
        ];

        $quotationTemplates = CommunicationTemplate::query()
            ->where('event_code', EnquiryQuotationService::EVENT_QUOTATION_REQUESTED)
            ->where('is_active', true)
            ->where('approval_status', 'approved')
            ->whereIn('channel', ['sms', 'email'])
            ->orderBy('channel')
            ->orderBy('name')
            ->get(['id', 'channel', 'name', 'subject', 'body'])
            ->map(fn (CommunicationTemplate $t): array => [
                'id' => $t->id,
                'channel' => $t->channel,
                'name' => $t->name,
                'subject' => $t->subject,
                'body' => $t->body,
            ])->values()->all();

        $pendingDetailsTemplates = CommunicationTemplate::query()
            ->where('event_code', EnquiryBookingDetailsService::EVENT_PENDING_DETAILS_REQUESTED)
            ->where('is_active', true)
            ->where('approval_status', 'approved')
            ->whereIn('channel', ['sms', 'email'])
            ->orderBy('channel')
            ->orderBy('name')
            ->get(['id', 'channel', 'name', 'subject', 'body'])
            ->map(fn (CommunicationTemplate $t): array => [
                'id' => $t->id,
                'channel' => $t->channel,
                'name' => $t->name,
                'subject' => $t->subject,
                'body' => $t->body,
            ])->values()->all();

        return [
            'variables' => $this->quotations->sanitizedQuotationVariables($company, $branch, $enquiry),
            'templates' => [...$quotationWhatsAppTemplate, ...$quotationTemplates],
            'pending_details_templates' => [...$detailsWhatsAppTemplate, ...$pendingDetailsTemplates],
            'channel_availability' => [...$channelAvailability, 'whatsapp' => $quotationWhatsApp],
            'pending_details_channel_availability' => [...$channelAvailability, 'whatsapp' => $detailsWhatsApp],
            'available_credits' => $availableCredits,
        ];
    }

    /**
     * WhatsApp availability for one enquiry message, with the approved template text to preview.
     *
     * @param  array{available: bool, provider_key: string, is_sandbox: bool, reason: string|null}  $availability
     * @return array{
     *     0: array{available: bool, provider_key: string, is_sandbox: bool, reason: string|null},
     *     1: list<array{id: string, channel: string, name: string, subject: string|null, body: string}>
     * }
     */
    private function whatsAppEnquiryContext(
        Company $company,
        Branch $branch,
        WhatsAppMessagePurpose $purpose,
        ?User $actor,
        array $availability,
    ): array {
        if (! $availability['available'] || $actor === null) {
            return [$availability, []];
        }

        $blocked = app(WhatsAppDeliveryGate::class)->sendingBlockReason($company, $branch, $purpose, $actor);
        $templates = app(WhatsAppTemplateService::class);
        $template = $blocked === null ? $templates->resolve($purpose) : null;
        if ($template === null) {
            return [[...$availability, 'available' => false, 'reason' => $blocked['message'] ?? null], []];
        }

        $placeholders = [];
        foreach ($purpose->variables() as $variable) {
            $placeholders[$variable] = '{{'.$variable.'}}';
        }

        return [$availability, [[
            'id' => '',
            'channel' => CommunicationChannel::WhatsApp->value,
            'name' => $template->name,
            'subject' => null,
            'body' => $templates->preview($purpose, $template, $placeholders),
        ]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function enquiryRequestQuotationsSummary(Enquiry $enquiry): array
    {
        $firstGoodsRow = $enquiry->goodsRows->first();

        return [
            'id' => $enquiry->id,
            'enquiry_number' => $enquiry->enquiry_number,
            'status' => $enquiry->status->value,
            'status_label' => $enquiry->status->label(),
            'party_label' => $this->partyLabel($enquiry),
            'route_label' => $this->routeLabel($enquiry),
            'pickup_date' => $enquiry->expected_loading_date?->toDateString(),
            'vehicle_type_name' => $enquiry->relationLoaded('vehicleType') ? $enquiry->vehicleType?->name : null,
            'vehicle_quantity' => $enquiry->vehicle_quantity,
            'goods_type_name' => $firstGoodsRow?->relationLoaded('goodsType') ? $firstGoodsRow->goodsType?->name : null,
            'weight_mt' => $firstGoodsRow?->actual_weight !== null
                ? OperationalWeight::kgToMt((string) $firstGoodsRow->actual_weight)
                : null,
        ];
    }

    private function assertEnquiryRouteScope(Enquiry $enquiry, Company $company, Branch $branch, User $actor): void
    {
        if ($enquiry->company_id !== $company->id) {
            abort(404);
        }

        $canSeeUnassigned = $enquiry->branch_id === null
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::ENQUIRY_ASSIGN, $company, $branch);

        if ($enquiry->branch_id !== null && $enquiry->branch_id !== $branch->id && ! $canSeeUnassigned) {
            abort(404);
        }
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    private function branchOptions(Company $company): array
    {
        $rows = Branch::query()
            ->where('company_id', $company->id)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Branch $row): array => ['id' => $row->id, 'name' => $row->name])
            ->values()
            ->all();

        return array_values($rows);
    }

    /**
     * @return list<array{id: int, name: string, email: string|null}>
     */
    private function assignableUsers(Company $company, Branch $branch): array
    {
        $membershipIds = BranchAssignment::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deactivated_at')
            ->pluck('company_membership_id');

        $userIds = CompanyMembership::query()
            ->whereIn('id', $membershipIds)
            ->whereNull('deactivated_at')
            ->pluck('user_id');

        $rows = User::query()
            ->whereIn('id', $userIds)
            ->whereNull('deactivated_at')
            ->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ])
            ->values()
            ->all();

        return array_values($rows);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function marketVehicleOptions(Company $company, Branch $branch, ?string $selectedId): array
    {
        return app(VehicleOptionQuery::class)->forBranch(
            company: $company,
            branch: $branch,
            limit: 100,
            selectedId: $selectedId,
            ownerships: [VehicleOwnership::Market],
            withTripEligibility: false,
        );
    }

    private function assertPermission(User $actor, Company $company, Branch $branch, string $code): void
    {
        if (! $this->authorizer->allowsCustomer($actor, $code, $company, $branch)) {
            abort(403, 'Not authorized for enquiry operation.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedCreatePayload(Request $request): array
    {
        return $request->validate([
            'enquiry_date' => ['nullable', 'date'],
            'party_name' => ['nullable', 'string', 'max:255'],
            'customer_party_id' => ['nullable', 'uuid'],
            'consignor_party_id' => ['nullable', 'uuid'],
            'consignee_party_id' => ['nullable', 'uuid'],
            'from_state_id' => ['nullable', 'uuid'],
            'from_city_id' => ['nullable', 'uuid'],
            'to_state_id' => ['nullable', 'uuid'],
            'to_city_id' => ['nullable', 'uuid'],
            'pickup_location' => ['prohibited'],
            'delivery_location' => ['prohibited'],
            'vehicle_type_id' => ['required', 'uuid'],
            'vehicle_quantity' => ['nullable', 'integer', 'min:1'],
            'vehicle_types' => ['prohibited'],
            'pickup_date' => ['nullable', 'date'],
            'expected_loading_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'instructions' => ['nullable', 'string'],
            'remarks' => ['nullable', 'string'],
            'special_requirements' => ['nullable', 'string'],
            'goods_type_id' => ['nullable', 'uuid'],
            'weight_mt' => ['nullable', 'numeric', 'gt:0'],
            'goods' => ['sometimes', 'array', 'max:1'],
            'goods.*.goods_type_id' => ['nullable', 'uuid'],
            'goods.*.weight_mt' => ['nullable', 'numeric', 'gt:0'],
            'company_id' => ['prohibited'],
            'branch_id' => ['prohibited'],
            'created_by_user_id' => ['prohibited'],
            'assigned_user_id' => ['prohibited'],
            'status' => ['prohibited'],
            'source' => ['prohibited'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedUpdatePayload(Request $request): array
    {
        return $request->validate([
            'remark' => ['required', 'string', 'min:1'],
            'enquiry_date' => ['sometimes', 'date'],
            'party_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'customer_party_id' => ['sometimes', 'nullable', 'uuid'],
            'consignor_party_id' => ['sometimes', 'nullable', 'uuid'],
            'consignee_party_id' => ['sometimes', 'nullable', 'uuid'],
            'from_state_id' => ['sometimes', 'nullable', 'uuid'],
            'from_city_id' => ['sometimes', 'nullable', 'uuid'],
            'to_state_id' => ['sometimes', 'nullable', 'uuid'],
            'to_city_id' => ['sometimes', 'nullable', 'uuid'],
            'pickup_location' => ['prohibited'],
            'delivery_location' => ['prohibited'],
            'vehicle_type_id' => ['sometimes', 'uuid'],
            'vehicle_quantity' => ['sometimes', 'integer', 'min:1'],
            'vehicle_types' => ['prohibited'],
            'pickup_date' => ['nullable', 'date'],
            'expected_loading_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'instructions' => ['nullable', 'string'],
            'remarks' => ['nullable', 'string'],
            'special_requirements' => ['nullable', 'string'],
            'goods_type_id' => ['sometimes', 'nullable', 'uuid'],
            'weight_mt' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'goods' => ['sometimes', 'array', 'max:1'],
            'goods.*.goods_type_id' => ['nullable', 'uuid'],
            'goods.*.weight_mt' => ['nullable', 'numeric', 'gt:0'],
            'company_id' => ['prohibited'],
            'branch_id' => ['prohibited'],
            'status' => ['prohibited'],
            'source' => ['prohibited'],
            'assigned_user_id' => ['prohibited'],
            'external_reference' => ['prohibited'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $preview
     * @return array<string, mixed>
     */
    private function redactConversionPreview(array $preview, bool $maySeeFreight): array
    {
        if ($maySeeFreight) {
            return $preview;
        }

        $preview['freight_per_vehicle'] = array_map(
            static fn (): mixed => null,
            is_array($preview['freight_per_vehicle'] ?? null) ? $preview['freight_per_vehicle'] : [],
        );

        if (isset($preview['reconciliation_totals']) && is_array($preview['reconciliation_totals'])) {
            $preview['reconciliation_totals']['freight_sum'] = null;
        }

        return $preview;
    }

    /**
     * Compact row payload for the Enquiry Register (§10–§12).
     *
     * @return array<string, mixed>
     */
    private function registerRowPayload(Enquiry $enquiry, bool $maySeeFreight): array
    {
        $firstGoodsRow = $enquiry->relationLoaded('goodsRows') ? $enquiry->goodsRows->first() : null;
        $finalized = $enquiry->relationLoaded('quotations')
            ? $enquiry->quotations->first(fn (EnquiryQuotation $q): bool => $q->selection_status === QuotationSelectionStatus::Preferred)
            : null;
        $showUrl = route('branch.enquiries.show', [$enquiry]);
        $from = $enquiry->pickup_location ?: ($enquiry->relationLoaded('fromCity') ? $enquiry->fromCity?->name : null);
        $to = $enquiry->delivery_location ?: ($enquiry->relationLoaded('toCity') ? $enquiry->toCity?->name : null);

        $firstLink = $enquiry->relationLoaded('conversion') && $enquiry->conversion?->relationLoaded('lorryReceiptLinks')
            ? $enquiry->conversion->lorryReceiptLinks->sortBy('position')->first()
            : null;

        return [
            'id' => $enquiry->id,
            'enquiry_number' => $enquiry->enquiry_number,
            'received_at' => $enquiry->created_at?->toIso8601String(),
            'enquiry_date' => $enquiry->enquiry_date?->toDateString(),
            'customer_label' => $this->partyLabel($enquiry),
            'party_label' => $this->partyLabel($enquiry),
            'from_label' => $from ?: '—',
            'to_label' => $to ?: '—',
            'route_label' => $this->routeLabel($enquiry),
            'pickup_date' => $enquiry->expected_loading_date?->toDateString(),
            'vehicle_type_name' => $enquiry->relationLoaded('vehicleType') ? $enquiry->vehicleType?->name : null,
            'vehicle_quantity' => $enquiry->vehicle_quantity,
            'goods_type_name' => $firstGoodsRow?->relationLoaded('goodsType') ? $firstGoodsRow->goodsType?->name : null,
            'weight_mt' => $firstGoodsRow?->actual_weight !== null
                ? OperationalWeight::kgToMt((string) $firstGoodsRow->actual_weight)
                : null,
            'quotations_count' => $enquiry->quotations_count ?? ($enquiry->relationLoaded('quotations') ? $enquiry->quotations->count() : 0),
            'finalized_transporter_name' => $finalized?->transporter?->short_name ?: $finalized?->transporter?->name,
            'status' => $enquiry->status->value,
            'status_label' => $enquiry->status->label(),
            'source' => $enquiry->source->value,
            'assigned_user_name' => $enquiry->relationLoaded('assignedUser') ? $enquiry->assignedUser?->name : null,
            'primary_action' => $this->primaryActionFor($enquiry, $showUrl),
            'show_url' => $showUrl,
            'linked_bilty_url' => $firstLink?->lorry_receipt_id !== null
                ? route('branch.lorry-receipts.show', [$firstLink->lorry_receipt_id])
                : null,
            'linked_lorry_hire_url' => $firstLink?->lorry_hire_id !== null
                ? route('branch.broker.lorry-hires.show', [$firstLink->lorry_hire_id])
                : null,
            'may_see_freight' => $maySeeFreight,
        ];
    }

    /**
     * @return array{key: string, label: string, href: string}
     */
    private function primaryActionFor(Enquiry $enquiry, string $showUrl): array
    {
        return match ($enquiry->status) {
            EnquiryStatus::New, EnquiryStatus::UnderReview => [
                'key' => 'request_quotations',
                'label' => 'Request Quotations',
                'href' => route('branch.enquiries.quotation-requests.create', [$enquiry]),
            ],
            EnquiryStatus::QuotationRequested => [
                'key' => 'record_quotation',
                'label' => 'Record Quotation',
                'href' => $showUrl.'#quotations',
            ],
            EnquiryStatus::QuotationsReceived => [
                'key' => 'finalize_transporter',
                'label' => 'Finalize Transporter',
                'href' => $showUrl.'#quotations',
            ],
            EnquiryStatus::Selected, EnquiryStatus::BookingDetailsPending => [
                'key' => 'complete_booking_details',
                'label' => 'Complete Booking Details',
                'href' => $showUrl.'#booking-details',
            ],
            EnquiryStatus::Converted => [
                'key' => 'view_booking',
                'label' => 'View Booking',
                'href' => $showUrl.'#linked-documents',
            ],
            default => [
                'key' => 'view_enquiry',
                'label' => 'View Enquiry',
                'href' => $showUrl,
            ],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function enquiryPayload(Enquiry $enquiry, bool $maySeeFreight): array
    {
        $firstGoodsRow = $enquiry->relationLoaded('goodsRows') ? $enquiry->goodsRows->first() : null;
        $comparison = $enquiry->relationLoaded('quotations')
            ? $this->comparison->analyze($enquiry)
            : ['by_quotation_id' => [], 'lowest_quotation_id' => null];

        $quotesByTransporter = $enquiry->relationLoaded('quotations')
            ? $enquiry->quotations->keyBy('transporter_party_id')
            : new EloquentCollection;

        $links = $enquiry->relationLoaded('communicationLinks')
            ? $enquiry->communicationLinks
            : new EloquentCollection;

        $hireCalc = app(LorryHireCalculationService::class);
        $linkedBilties = [];
        $linkedHires = [];

        if ($enquiry->relationLoaded('conversion') && $enquiry->conversion !== null && $enquiry->conversion->relationLoaded('lorryReceiptLinks')) {
            foreach ($enquiry->conversion->lorryReceiptLinks->sortBy('position') as $link) {
                if ($link->lorryReceipt !== null) {
                    $lr = $link->lorryReceipt;
                    $linkedBilties[] = [
                        'id' => $lr->id,
                        'lr_number' => $lr->lr_number,
                        'lr_date' => $lr->lr_date?->toDateString(),
                        'status' => $lr->status->value,
                        'freight_total' => $this->freightPresentation->presentAmount($lr->freight_total, $maySeeFreight),
                        'additional_charges_total' => $this->freightPresentation->presentAmount($lr->additional_charges_total, $maySeeFreight),
                        'show_url' => route('branch.lorry-receipts.show', [$lr]),
                    ];
                }
                if ($link->lorryHire !== null) {
                    $hire = $link->lorryHire;
                    $hireSummary = $hireCalc->summarize($hire);
                    $linkedHires[] = [
                        'id' => $hire->id,
                        'hire_number' => $hire->hire_number,
                        'status' => $hire->status->value,
                        'freight_total' => $this->freightPresentation->presentAmount($hire->freight_total, $maySeeFreight),
                        'tds_percent' => $maySeeFreight ? (string) $hire->tds_percent : null,
                        'tds_amount' => $this->freightPresentation->presentAmount($hire->tds_amount, $maySeeFreight),
                        'net_payable' => $this->freightPresentation->presentAmount($hireSummary['net_payable'], $maySeeFreight),
                        'show_url' => route('branch.broker.lorry-hires.show', [$hire]),
                    ];
                }
            }
        }

        $showUrl = route('branch.enquiries.show', [$enquiry]);

        return [
            'id' => $enquiry->id,
            'company_id' => $enquiry->company_id,
            'branch_id' => $enquiry->branch_id,
            'enquiry_number' => $enquiry->enquiry_number,
            'received_at' => $enquiry->created_at?->toIso8601String(),
            'source' => $enquiry->source->value,
            'source_label' => $enquiry->source === EnquirySource::Website ? 'API / Website' : 'Manual',
            'status' => $enquiry->status->value,
            'status_label' => $enquiry->status->label(),
            'primary_action' => $this->primaryActionFor($enquiry, $showUrl),
            'enquiry_date' => $enquiry->enquiry_date?->toDateString(),
            'external_reference' => $enquiry->external_reference,
            'party_name' => $enquiry->party_name,
            'customer_party_id' => $enquiry->customer_party_id,
            'customer_name' => $enquiry->relationLoaded('customerParty') && $enquiry->customerParty
                ? $enquiry->customerParty->name
                : null,
            'customer_mobile' => $enquiry->relationLoaded('customerParty') && $enquiry->customerParty
                ? $enquiry->customerParty->contact_number
                : null,
            'customer_email' => $enquiry->relationLoaded('customerParty') && $enquiry->customerParty
                ? $enquiry->customerParty->email
                : null,
            'consignor_party_id' => $enquiry->consignor_party_id,
            'consignor_name' => $enquiry->relationLoaded('consignorParty') && $enquiry->consignorParty
                ? $enquiry->consignorParty->name
                : null,
            'consignee_party_id' => $enquiry->consignee_party_id,
            'consignee_name' => $enquiry->relationLoaded('consigneeParty') && $enquiry->consigneeParty
                ? $enquiry->consigneeParty->name
                : null,
            'from_state_id' => $enquiry->from_state_id,
            'from_city_id' => $enquiry->from_city_id,
            'to_state_id' => $enquiry->to_state_id,
            'to_city_id' => $enquiry->to_city_id,
            'from_city_name' => $enquiry->relationLoaded('fromCity') ? $enquiry->fromCity?->name : null,
            'from_state_name' => $enquiry->relationLoaded('fromState') ? $enquiry->fromState?->name : null,
            'to_city_name' => $enquiry->relationLoaded('toCity') ? $enquiry->toCity?->name : null,
            'to_state_name' => $enquiry->relationLoaded('toState') ? $enquiry->toState?->name : null,
            'pickup_location' => $enquiry->pickup_location,
            'delivery_location' => $enquiry->delivery_location,
            'party_label' => $this->partyLabel($enquiry),
            'route_label' => $this->routeLabel($enquiry),
            'pickup_date' => $enquiry->expected_loading_date?->toDateString(),
            'goods_type_name' => $firstGoodsRow?->relationLoaded('goodsType')
                ? $firstGoodsRow->goodsType?->name
                : null,
            'weight_mt' => $firstGoodsRow?->actual_weight !== null
                ? OperationalWeight::kgToMt((string) $firstGoodsRow->actual_weight)
                : null,
            'vehicle_type_name' => $enquiry->relationLoaded('vehicleType') ? $enquiry->vehicleType?->name : null,
            'pending_master_resolution' => $enquiry->pending_master_resolution,
            'external_customer_name' => $enquiry->external_customer_name,
            'external_customer_phone' => $enquiry->external_customer_phone,
            'external_customer_email' => $enquiry->external_customer_email,
            'external_business_name' => $enquiry->external_business_name,
            'external_contact_person_name' => $enquiry->external_contact_person_name,
            'vehicle_type_id' => $enquiry->vehicle_type_id,
            'vehicle_quantity' => $enquiry->vehicle_quantity,
            'expected_loading_date' => $enquiry->expected_loading_date?->toDateString(),
            'instructions' => $enquiry->instructions,
            'special_requirements' => $enquiry->special_requirements,
            'goods' => $enquiry->relationLoaded('goodsRows')
                ? $enquiry->goodsRows->map(fn (EnquiryGoodsRow $row): array => [
                    'id' => $row->id,
                    'position' => $row->position,
                    'goods_type_id' => $row->goods_type_id,
                    'goods_type_name' => $row->relationLoaded('goodsType') ? $row->goodsType?->name : null,
                    'package_type_id' => $row->package_type_id,
                    'goods_description' => $row->goods_description,
                    'package_count' => $row->package_count,
                    'actual_weight' => $row->actual_weight,
                    'charged_weight' => $row->charged_weight,
                ])->values()->all()
                : [],
            'assigned_user_id' => $enquiry->assigned_user_id,
            'assigned_user_name' => $enquiry->relationLoaded('assignedUser') && $enquiry->assignedUser
                ? $enquiry->assignedUser->name
                : null,
            'status_history' => $enquiry->relationLoaded('statusHistories')
                ? $enquiry->statusHistories
                    ->sortByDesc('changed_at')
                    ->map(fn (EnquiryStatusHistory $row): array => [
                        'from_status' => $row->from_status?->value,
                        'from_status_label' => $row->from_status?->label(),
                        'to_status' => $row->to_status->value,
                        'to_status_label' => $row->to_status->label(),
                        'remark' => $row->remark,
                        'actor_name' => $row->relationLoaded('actor') ? $row->actor?->name : null,
                        'changed_at' => $row->changed_at?->toIso8601String(),
                    ])->values()->all()
                : [],
            'assignment_history' => $enquiry->relationLoaded('assignmentHistories')
                ? $enquiry->assignmentHistories
                    ->sortByDesc('assigned_at')
                    ->map(fn (EnquiryAssignmentHistory $row): array => [
                        'from_branch_id' => $row->from_branch_id,
                        'to_branch_id' => $row->to_branch_id,
                        'from_assigned_user_id' => $row->from_assigned_user_id,
                        'to_assigned_user_id' => $row->to_assigned_user_id,
                        'remark' => $row->remark,
                        'assigned_at' => $row->assigned_at?->toIso8601String(),
                    ])->values()->all()
                : [],
            'selection_history' => $enquiry->relationLoaded('selectionHistories')
                ? $enquiry->selectionHistories
                    ->sortByDesc('selected_at')
                    ->map(fn (EnquiryQuotationSelectionHistory $row): array => [
                        'quotation_id' => $row->quotation_id,
                        'action' => $row->action,
                        'remark' => $row->remark,
                        'selected_at' => $row->selected_at?->toIso8601String(),
                    ])->values()->all()
                : [],
            'follow_ups' => $enquiry->relationLoaded('followUps')
                ? $enquiry->followUps
                    ->sortByDesc('follow_up_at')
                    ->map(fn (EnquiryFollowUp $row): array => [
                        'id' => $row->id,
                        'follow_up_at' => $row->follow_up_at->toIso8601String(),
                        'remarks' => $row->remarks,
                        'completed_at' => $row->completed_at?->toIso8601String(),
                    ])->values()->all()
                : [],
            'quotations' => $enquiry->relationLoaded('quotations')
                ? $enquiry->quotations
                    ->sortBy('created_at')
                    ->map(function (EnquiryQuotation $row) use ($enquiry, $maySeeFreight, $comparison): array {
                        $comp = $comparison['by_quotation_id'][$row->id] ?? [
                            'comparable_total' => null,
                            'is_comparable' => false,
                            'is_lowest_comparable' => false,
                            'comparison_note' => null,
                        ];

                        return [
                            'id' => $row->id,
                            'transporter_party_id' => $row->transporter_party_id,
                            'transporter_name' => $row->relationLoaded('transporter') ? $row->transporter?->name : null,
                            'transporter_mobile' => $row->relationLoaded('transporter') ? $row->transporter?->contact_number : null,
                            'transporter_email' => $row->relationLoaded('transporter') ? $row->transporter?->email : null,
                            'quotation_date' => $row->quotation_date?->toDateString() ?? $row->created_at?->toDateString(),
                            'quoted_freight' => $this->freightPresentation->presentAmount($row->quoted_freight, $maySeeFreight),
                            'agreed_freight' => $this->freightPresentation->presentAmount($row->agreed_freight, $maySeeFreight),
                            'comparable_total' => $this->freightPresentation->presentAmount($comp['comparable_total'], $maySeeFreight),
                            'is_comparable' => $comp['is_comparable'],
                            'is_lowest_comparable' => $comp['is_lowest_comparable'],
                            'comparison_note' => $comp['comparison_note'],
                            'rate_basis' => $row->rate_basis ?? 'fixed_amount',
                            'rate_semantics' => $row->rate_semantics,
                            'vehicle_type_id' => $row->vehicle_type_id,
                            'vehicle_type_name' => $row->relationLoaded('vehicleType') ? $row->vehicleType?->name : null,
                            'expected_delivery_duration' => $row->expected_delivery_duration,
                            'extra_charges_amount' => $this->freightPresentation->presentAmount($row->extra_charges_amount, $maySeeFreight),
                            'remarks' => $row->remarks,
                            'source' => $row->source ?? 'direct_manual',
                            'selection_status' => $row->selection_status->value,
                            'finalized_at' => $row->finalized_at?->toIso8601String(),
                            'finalized_by_name' => $row->relationLoaded('finalizedByUser') ? $row->finalizedByUser?->name : null,
                            'revision_count' => (int) ($row->revision_count ?? 0),
                            'revisions' => $row->relationLoaded('revisions')
                                ? $row->revisions->map(fn (EnquiryQuotationRevision $rev): array => [
                                    'id' => $rev->id,
                                    'revision_number' => $rev->revision_number,
                                    'remark' => $rev->remark,
                                    'actor_name' => $rev->relationLoaded('actor') ? $rev->actor?->name : null,
                                    'revised_at' => $rev->revised_at->toIso8601String(),
                                    'previous_quoted_freight' => $this->freightPresentation->presentAmount(
                                        isset($rev->previous_snapshot['quoted_freight']) ? (string) $rev->previous_snapshot['quoted_freight'] : null,
                                        $maySeeFreight,
                                    ),
                                    'new_quoted_freight' => $this->freightPresentation->presentAmount(
                                        isset($rev->new_snapshot['quoted_freight']) ? (string) $rev->new_snapshot['quoted_freight'] : null,
                                        $maySeeFreight,
                                    ),
                                ])->values()->all()
                                : [],
                            'update_url' => route('branch.enquiries.quotations.update', [$enquiry, $row]),
                            'select_url' => route('branch.enquiries.quotations.select', [$enquiry, $row]),
                            'finalize_url' => route('branch.enquiries.quotations.finalize', [$enquiry, $row]),
                            'change_transporter_url' => route('branch.enquiries.quotations.change-transporter', [$enquiry, $row]),
                        ];
                    })->values()->all()
                : [],
            'transporter_requests' => $links
                ->where('request_kind', EnquiryCommunicationLink::KIND_QUOTATION_REQUEST)
                ->map(function (EnquiryCommunicationLink $link) use ($enquiry, $quotesByTransporter): array {
                    $delivery = $link->deliveryRequest;
                    $latestAttempt = $delivery?->attempts->sortByDesc('attempt_number')->first();
                    $quote = $quotesByTransporter->get($link->transporter_party_id);

                    $deliveryStatus = (string) ($delivery->status ?? 'queued');

                    return [
                        'id' => $link->id,
                        'transporter_party_id' => $link->transporter_party_id,
                        'transporter_name' => $link->transporter->name ?? 'Transporter',
                        'transporter_contact' => $link->channel === 'email'
                            ? $link->transporter?->email
                            : $link->transporter?->contact_number,
                        'channel' => $link->channel,
                        'requested_at' => $link->requested_at->toIso8601String(),
                        'delivery_request_id' => $link->communication_delivery_request_id,
                        'delivery_status' => ucfirst($deliveryStatus),
                        'provider_reference' => $latestAttempt?->provider_reference,
                        'delivery_error' => $delivery->last_error_message ?? $latestAttempt?->error_code,
                        'quotation_status' => $quote instanceof EnquiryQuotation
                            ? match ($quote->selection_status) {
                                QuotationSelectionStatus::Preferred => 'Finalized',
                                QuotationSelectionStatus::NotSelected => 'Not Selected',
                                QuotationSelectionStatus::Pending => 'Quoted',
                            }
                            : 'Awaiting Quote',
                        'has_quotation' => $quote !== null,
                        'message_preview' => $link->message_preview,
                        'parent_link_id' => $link->parent_link_id,
                        'resend_url' => route('branch.enquiries.quotation-requests.resend', [$enquiry, $link]),
                    ];
                })->values()->all(),
            'pending_details_requests' => $links
                ->where('request_kind', EnquiryCommunicationLink::KIND_PENDING_DETAILS_REQUEST)
                ->map(function (EnquiryCommunicationLink $link): array {
                    $delivery = $link->deliveryRequest;
                    $latestAttempt = $delivery?->attempts->sortByDesc('attempt_number')->first();

                    $deliveryStatus = (string) ($delivery->status ?? 'queued');

                    return [
                        'id' => $link->id,
                        'transporter_party_id' => $link->transporter_party_id,
                        'transporter_name' => $link->transporter->name ?? 'Transporter',
                        'channel' => $link->channel,
                        'requested_fields' => $link->requested_fields ?? [],
                        'requested_at' => $link->requested_at->toIso8601String(),
                        'delivery_status' => ucfirst($deliveryStatus),
                        'delivery_error' => $delivery->last_error_message ?? $latestAttempt?->error_code,
                        'message_preview' => $link->message_preview,
                    ];
                })->values()->all(),
            'broadcast_requests' => $enquiry->relationLoaded('broadcastRequests')
                ? $enquiry->broadcastRequests
                    ->sortByDesc('requested_at')
                    ->map(fn (EnquiryQuotationBroadcastRequest $row): array => [
                        'id' => $row->id,
                        'status' => $row->status->value,
                        'channels' => $row->channels,
                        'target_count' => $row->relationLoaded('targets') ? $row->targets->count() : 0,
                        'requested_at' => $row->requested_at->toIso8601String(),
                    ])->values()->all()
                : [],
            'conversion' => $enquiry->relationLoaded('conversion') && $enquiry->conversion
                ? [
                    'id' => $enquiry->conversion->id,
                    'workflow_context' => $enquiry->conversion->workflow_context,
                    'converted_at' => $enquiry->conversion->converted_at->toIso8601String(),
                    'lorry_receipt_ids' => $enquiry->conversion->relationLoaded('lorryReceiptLinks')
                        ? $enquiry->conversion->lorryReceiptLinks->pluck('lorry_receipt_id')->all()
                        : [],
                    'lorry_hire_ids' => $enquiry->conversion->relationLoaded('lorryReceiptLinks')
                        ? $enquiry->conversion->lorryReceiptLinks->pluck('lorry_hire_id')->filter()->values()->all()
                        : [],
                    'bilties' => $linkedBilties,
                    'lorry_hires' => $linkedHires,
                ]
                : null,
        ];
    }

    private function partyLabel(Enquiry $enquiry): string
    {
        if (filled($enquiry->party_name)) {
            return (string) $enquiry->party_name;
        }

        if ($enquiry->relationLoaded('customerParty') && $enquiry->customerParty) {
            return $enquiry->customerParty->short_name ?: $enquiry->customerParty->name;
        }

        if ($enquiry->relationLoaded('consignorParty') && $enquiry->consignorParty) {
            return $enquiry->consignorParty->short_name ?: $enquiry->consignorParty->name;
        }

        if ($enquiry->external_business_name) {
            return (string) $enquiry->external_business_name;
        }

        if ($enquiry->external_customer_name) {
            return (string) $enquiry->external_customer_name;
        }

        return '—';
    }

    private function routeLabel(Enquiry $enquiry): string
    {
        $from = $enquiry->pickup_location;
        $to = $enquiry->delivery_location;
        if ($from === null && $to === null) {
            return '—';
        }

        return trim((string) $from).' → '.trim((string) $to);
    }

    private function optionalDateString(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function optionalUuid(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $trimmed) === 1
            ? $trimmed
            : null;
    }
}
