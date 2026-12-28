<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Consignment\ArchivedTripsReadService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceAccess;
use App\Domains\Document\DocumentAttachmentService;
use App\Domains\Document\DocumentParentTypes;
use App\Domains\Document\DocumentTypeCatalog;
use App\Domains\Document\DocumentValidity;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\OwnFleet\Driver\DriverAdvanceService;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleet\Toll\TripTollPresenter;
use App\Domains\OwnFleet\Trip\Exceptions\TripAuthorizationException;
use App\Domains\OwnFleet\Trip\Exceptions\TripConflictException;
use App\Domains\OwnFleet\Trip\Exceptions\TripDomainException;
use App\Domains\OwnFleet\Trip\TripExpenseService;
use App\Domains\OwnFleet\Trip\TripMovementService;
use App\Domains\OwnFleet\Trip\TripService;
use App\Domains\OwnFleet\Trip\VendorExpensePaymentService;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Branch\Concerns\PresentsDocumentDrawer;
use App\Http\Controllers\Branch\Concerns\ResolvesBranchPrintTemplate;
use App\Http\Controllers\Controller;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\DocumentAttachment;
use App\Models\LorryReceipt;
use App\Models\OwnerCatalogueItem;
use App\Models\PaymentMode;
use App\Models\Station;
use App\Models\Trip;
use App\Models\TripDrop;
use App\Models\TripDropPickupAllocation;
use App\Models\TripExpense;
use App\Models\TripPickup;
use App\Models\User;
use App\Support\Audit\ArchivedAuditLookup;
use App\Support\Money\DecimalMoney;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Presentation\FtlInvoicePresentation;
use App\Support\Time\CompanyBusinessClock;
use App\Support\Weight\OperationalWeight;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * OwnFleet Trip Inertia UI — Batch A foundation (1 OwnFleet LR = 1 Trip).
 */
class TripController extends Controller
{
    use AuthorizesBranchPanel;
    use PresentsDocumentDrawer;
    use ResolvesBranchPrintTemplate;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly TripService $trips,
        private readonly TripMovementService $movements,
        private readonly TripExpenseService $expenses,
        private readonly DocumentAttachmentService $documents,
        private readonly FreightAmountPresentation $freightPresentation,
    ) {}

    /**
     * Standalone Trips listing is removed from operational navigation.
     * Historical /trips URLs redirect to the Bilty Register (primary OwnFleet entry).
     */
    public function index(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::TRIP_VIEW);

        return redirect()
            ->route('branch.lorry-receipts.index')
            ->with('info', 'OwnFleet trip operations are managed from the Bilty Register.');
    }

    public function archivedIndex(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $capabilities = app(CompanyCapabilityResolver::class);
        $canViewOwnFleet = $capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_TRIPS)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_VIEW, $company, $branch);
        $canViewBroker = $capabilities->allowsRead($company, CompanyCapabilities::BROKER_LR)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::LR_VIEW, $company, $branch);
        $canViewPartload = $capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_LR)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::LR_VIEW, $company, $branch);

        if (! $canViewOwnFleet && ! $canViewBroker && ! $canViewPartload) {
            abort(403, 'You do not have permission to view archived trips.');
        }

        $filters = [
            'q' => $request->string('q')->toString(),
            'workflow' => $request->string('workflow')->toString(),
            'status' => $request->string('status')->toString(),
            'from_date' => $request->string('from_date')->toString(),
            'to_date' => $request->string('to_date')->toString(),
        ];

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $page = app(ArchivedTripsReadService::class)->search(
            company: $company,
            branch: $branch,
            includeOwnFleet: $canViewOwnFleet,
            includeBroker: $canViewBroker,
            mapOwnFleetTrip: function (Trip $trip, ?array $audit, string $timezone) use ($maySeeFreight): array {
                $lr = $trip->lorryReceipt;
                $summary = $this->profitPayload($trip, $maySeeFreight);

                $routeStops = $trip->routeLegs
                    ->sortBy('sequence_no')
                    ->flatMap(fn ($leg): array => array_filter([
                        $leg->fromStation->name,
                        $leg->toStation->name,
                    ]))
                    ->values();
                $lrFrom = $lr?->fromStation?->name;
                $lrTo = $lr?->toStation?->name;
                $fromName = $lrFrom ?? $routeStops->first();
                $toName = $lrTo ?? ($routeStops->count() > 1 ? $routeStops->last() : null);

                $driverName = $trip->driver?->name;
                if ($driverName === null) {
                    $driverName = $trip->primaryDriver?->name;
                }

                return [
                    'id' => $trip->id,
                    'workflow_context' => ArchivedTripsReadService::SOURCE_OWN_FLEET,
                    'workflow_label' => 'OwnFleet',
                    'lr_number' => $lr?->lr_number,
                    'lr_date' => $lr?->lr_date?->format('d-m-Y'),
                    'trip_type' => $trip->trip_type ?? 'one_way',
                    'hire_number' => null,
                    'transporter_name' => null,
                    'customer_name' => $lr?->billingCustomer?->name,
                    'status' => $trip->status->value,
                    'vehicle_registration' => $trip->vehicle?->registration_number,
                    'driver_name' => $driverName,
                    'substitute_driver_name' => $trip->substituteDriver?->name,
                    'from_station_name' => $fromName,
                    'to_station_name' => $toName,
                    'departure_at' => $trip->departure_at?->timezone($timezone)->format('d-m-Y H:i'),
                    'actual_arrival_at' => $trip->actual_arrival_at?->timezone($timezone)->format('d-m-Y H:i'),
                    'agreed_freight' => $summary['agreed_freight'] ?? null,
                    'total_expenses' => $maySeeFreight ? ($summary['total_expenses'] ?? null) : null,
                    'trip_profit' => $summary['trip_profit'] ?? null,
                    'deleted_at' => $trip->deleted_at?->timezone($timezone)->format('d-m-Y H:i'),
                    'deleted_by_name' => $audit['deleted_by_name'] ?? null,
                    'deletion_reason' => $audit['remark'] ?? null,
                    'show_url' => route('branch.trips.archived.show', [$trip->id], absolute: false),
                ];
            },
            maySeeFreight: $maySeeFreight,
            workflow: $filters['workflow'] !== '' ? $filters['workflow'] : null,
            status: $filters['status'] !== '' ? $filters['status'] : null,
            query: $filters['q'] !== '' ? $filters['q'] : null,
            fromDate: $filters['from_date'] !== '' ? $filters['from_date'] : null,
            toDate: $filters['to_date'] !== '' ? $filters['to_date'] : null,
            perPage: min(100, max(1, (int) $request->input('per_page', 15))),
            page: max(1, (int) $request->input('page', 1)),
            includePartload: $canViewPartload,
        );

        $statusOptions = [];
        if ($canViewOwnFleet) {
            foreach (TripStatus::cases() as $tripStatus) {
                $statusOptions[$tripStatus->value] = [
                    'value' => $tripStatus->value,
                    'label' => ucwords(str_replace('_', ' ', $tripStatus->value)),
                ];
            }
        }
        if ($canViewBroker || $canViewPartload) {
            foreach (LrStatus::cases() as $lrStatus) {
                if (! isset($statusOptions[$lrStatus->value])) {
                    $statusOptions[$lrStatus->value] = [
                        'value' => $lrStatus->value,
                        'label' => $lrStatus->label(),
                    ];
                }
            }
        }

        $workflowOptions = [];
        if ($canViewOwnFleet) {
            $workflowOptions[] = ['value' => ArchivedTripsReadService::SOURCE_OWN_FLEET, 'label' => 'OwnFleet'];
        }
        if ($canViewBroker) {
            $workflowOptions[] = ['value' => ArchivedTripsReadService::SOURCE_BROKER, 'label' => 'Broker'];
        }
        if ($canViewPartload) {
            $workflowOptions[] = ['value' => ArchivedTripsReadService::SOURCE_PARTLOAD, 'label' => 'Partload'];
        }

        return Inertia::render('branch/trips/archived', [
            'filters' => $filters,
            'statusOptions' => array_values($statusOptions),
            'workflowOptions' => $workflowOptions,
            'permissions' => [
                'can_view_freight' => $maySeeFreight,
                'can_filter_workflow' => count($workflowOptions) > 1,
            ],
            'trips' => [
                'data' => $page->items(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                ],
            ],
            'urls' => [
                'index' => route('branch.trips.archived', absolute: false),
                'bilty_register' => $canViewPartload && ! $canViewBroker
                    ? route('branch.partload.bilties.index', absolute: false)
                    : route('branch.lorry-receipts.index', absolute: false),
            ],
        ]);
    }

    public function archivedShow(Request $request, string $trip, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::TRIP_VIEW);

        if (! Str::isUuid($trip)) {
            abort(404);
        }

        try {
            $tripModel = $this->trips->findArchivedForBranch($company, $branch, $trip);
        } catch (TripDomainException $e) {
            abort(404, $e->getMessage());
        }

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $timezone = CompanyBusinessClock::timezone($company);

        $auditMeta = app(ArchivedAuditLookup::class)->forDeletedSubjects($company->id, [
            Trip::class => [$tripModel->id],
            LorryReceipt::class => [$tripModel->lorry_receipt_id],
        ]);
        $audit = $auditMeta[Trip::class.':'.$tripModel->id]
            ?? ($auditMeta[LorryReceipt::class.':'.$tripModel->lorry_receipt_id] ?? null);

        $props = $this->tripWorkspaceProps($actor, $company, $branch, $tripModel, $maySeeFreight);
        $props['permissions'] = [
            ...$props['permissions'],
            'can_edit' => false,
            'can_dispatch' => false,
            'can_complete' => false,
            'can_cancel' => false,
            'can_delete' => false,
            'can_create_invoice' => false,
            'can_quick_create_catalogues' => false,
            'can_create_bank_cash' => false,
        ];
        $props['urls'] = array_merge($props['urls'], [
            'index' => route('branch.trips.archived', absolute: false),
            'lr_show' => ($tripModel->lorryReceipt !== null && ! $tripModel->lorryReceipt->trashed())
                ? route('branch.lorry-receipts.show', [$tripModel->lorry_receipt_id], absolute: false)
                : '',
            'expenses' => null,
            'multi_point' => null,
            'show' => route('branch.trips.archived.show', [$tripModel->id], absolute: false),
            'cancel' => null,
            'destroy' => null,
            'driver_settlement_print' => null,
        ]);
        if (is_array($props['documentDrawer'] ?? null)) {
            $props['documentDrawer']['canUpload'] = false;
            $props['documentDrawer']['canReplace'] = false;
            $props['documentDrawer']['canDelete'] = false;
        }
        if (is_array($props['lrDocumentDrawer'] ?? null)) {
            $props['lrDocumentDrawer']['canUpload'] = false;
            $props['lrDocumentDrawer']['canReplace'] = false;
            $props['lrDocumentDrawer']['canDelete'] = false;
        }
        $props['is_archived'] = true;
        $props['archived_info'] = [
            'deleted_at' => $tripModel->deleted_at?->timezone($timezone)->format('d-m-Y H:i'),
            'deleted_by_name' => $audit['deleted_by_name'] ?? null,
            'remark' => $audit['remark'] ?? null,
        ];

        return Inertia::render('branch/trips/show', $props);
    }

    public function createFromLorryReceipt(
        Request $request,
        LorryReceipt $lorryReceipt,
        Company $company,
        Branch $branch,
    ): RedirectResponse {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::TRIP_VIEW);
        $this->assertLr($lorryReceipt, $company, $branch);

        $existing = $this->trips->tripForLorryReceipt($lorryReceipt);
        if ($existing !== null) {
            return redirect()
                ->route('branch.trips.expenses', [$existing])
                ->with('info', 'OwnFleet trip operations are accessed through Manage Expenses.');
        }

        return redirect()
            ->route('branch.lorry-receipts.show', [$lorryReceipt])
            ->with('info', 'OwnFleet trips are created automatically with the Own Vehicle Bilty.');
    }

    public function show(Request $request, Trip $trip, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::TRIP_VIEW);

        try {
            $trip = $this->trips->findForBranch($company, $branch, $trip->id);
        } catch (TripDomainException $e) {
            abort(404, $e->getMessage());
        }

        $trip->load([
            'pickups.station',
            'pickups.consignor',
            'drops.station',
            'drops.consignee',
            'allocations.lorryReceipt',
            'routeLegs.fromStation',
            'routeLegs.toStation',
            'expenses.category',
            'expenses.paymentMode',
            'lorryReceipt.fromStation',
            'lorryReceipt.toStation',
            'lorryReceipts.fromStation',
            'lorryReceipts.toStation',
            'lorryReceipts.brokerInvoiceLines.brokerInvoice',
        ]);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        return Inertia::render('branch/trips/show', [
            ...$this->tripWorkspaceProps($actor, $company, $branch, $trip, $maySeeFreight),
            'tollTransactions' => app(TripTollPresenter::class)->present($actor, $company, $branch, $trip, $maySeeFreight),
        ]);
    }

    /**
     * Dedicated multi-point pickup / drop / allocation workspace.
     */
    public function multiPoint(Request $request, Trip $trip, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::TRIP_VIEW);

        try {
            $trip = $this->trips->findForBranch($company, $branch, $trip->id);
        } catch (TripDomainException $e) {
            abort(404, $e->getMessage());
        }

        $trip->load([
            'pickups.station',
            'pickups.consignor',
            'drops.station',
            'drops.consignee',
            'allocations',
            'lorryReceipt.fromStation',
            'lorryReceipt.toStation',
            'lorryReceipt.billingCustomer',
            'vehicle',
            'driver',
        ]);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        return Inertia::render('branch/trips/multi-point', $this->tripWorkspaceProps(
            $actor,
            $company,
            $branch,
            $trip,
            $maySeeFreight,
        ));
    }

    /**
     * Dedicated Trip Expenses / Diesel / Profitability workspace (legacy OwnFleet Manage Expenses).
     */
    public function expenses(Request $request, Trip $trip, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::TRIP_VIEW);

        try {
            $trip = $this->trips->findForBranch($company, $branch, $trip->id);
        } catch (TripDomainException $e) {
            abort(404, $e->getMessage());
        }

        $trip->load([
            'expenses.category',
            'expenses.paymentMode',
            'expenses.vendor',
            'pickups',
            'drops',
            'allocations.lorryReceipt',
            'routeLegs.fromStation',
            'routeLegs.toStation',
            'lorryReceipt.fromStation',
            'lorryReceipt.toStation',
            'lorryReceipt.billingCustomer',
            'lorryReceipt.brokerInvoiceLines.brokerInvoice',
            'lorryReceipts.fromStation',
            'lorryReceipts.toStation',
            'lorryReceipts.billingCustomer',
            'lorryReceipts.brokerInvoiceLines.brokerInvoice',
            'vehicle',
            'driver',
            'primaryDriver',
            'substituteDriver',
        ]);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        return Inertia::render('branch/trips/expenses', [
            ...$this->tripExpenseWorkspaceProps($actor, $company, $branch, $trip, $maySeeFreight),
            'tollTransactions' => app(TripTollPresenter::class)->present($actor, $company, $branch, $trip, $maySeeFreight),
        ]);
    }

    public function printDriverSettlement(Request $request, Trip $trip, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::TRIP_VIEW);

        try {
            $trip = $this->trips->findForBranch($company, $branch, $trip->id);
        } catch (TripDomainException $e) {
            abort(404, $e->getMessage());
        }

        $trip->load([
            'expenses.category',
            'expenses.paymentMode',
            'expenses.vendor',
            'routeLegs.fromStation',
            'routeLegs.toStation',
            'lorryReceipt.fromStation',
            'lorryReceipt.toStation',
            'lorryReceipt.billingCustomer',
            'vehicle',
            'driver',
            'primaryDriver',
            'substituteDriver',
        ]);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $props = $this->tripExpenseWorkspaceProps($actor, $company, $branch, $trip, $maySeeFreight);
        $props['urls']['expenses'] = route('branch.trips.expenses', [$trip], absolute: false);
        $props['urls']['pdf'] = route('branch.documents.pdf', ['driver_settlement', $trip->id], absolute: false);

        return $this->renderPrintPage(
            'branch/trips/driver-settlement-print',
            $company,
            $branch,
            PrintDocumentType::DriverSettlement,
            array_merge(
                $props,
                [
                    'company' => [
                        'name' => $company->name,
                        'branch_name' => $branch->name,
                        'gstin' => $company->gstin,
                        'signature_url' => $company->signature_file_id !== null
                            ? route('branch.company.signature', absolute: false)
                            : null,
                    ],
                ],
            ),
        );
    }

    public function cancel(Request $request, Trip $trip, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::TRIP_CANCEL);
        $this->assertTrip($trip, $company, $branch);

        $validated = $request->validate([
            'cancellation_remark' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $this->trips->cancel($trip, $actor, $validated['cancellation_remark']);
        } catch (ValidationException $e) {
            throw $e;
        } catch (TripAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (TripConflictException|TripDomainException $e) {
            throw ValidationException::withMessages(['cancellation_remark' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.trips.show', [$trip])
            ->with('success', 'Trip cancelled.');
    }

    public function destroy(Request $request, Trip $trip, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::TRIP_DELETE);
        $this->assertTrip($trip, $company, $branch);

        try {
            $this->trips->softDelete($trip, $actor);
        } catch (TripAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (TripConflictException|TripDomainException $e) {
            throw ValidationException::withMessages(['delete' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.lorry-receipts.index')
            ->with('success', 'Trip deleted.');
    }

    public function storeExpense(Request $request, Trip $trip, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::TRIP_EDIT);
        $this->assertTrip($trip, $company, $branch);

        $validated = $request->validate([
            'expense_category_id' => ['required', 'uuid'],
            'expense_date' => ['required', 'date'],
            'amount' => ['nullable', 'numeric', 'gt:0'],
            'payment_mode_id' => ['nullable', 'uuid'],
            'paid_from_bank_cash_account_id' => ['nullable', 'uuid'],
            'vendor_party_id' => ['nullable', 'uuid'],
            'is_credit_payable' => ['sometimes', 'boolean'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'is_diesel' => ['sometimes', 'boolean'],
            'diesel_litres' => ['nullable', 'numeric', 'gt:0'],
            'diesel_rate_per_litre' => ['nullable', 'numeric', 'gt:0'],
            'diesel_odometer' => ['nullable', 'numeric', 'min:0'],
            'planned_diesel_quantity' => ['nullable', 'numeric', 'min:0'],
            'planned_diesel_rate' => ['nullable', 'numeric', 'min:0'],
            'planned_efficiency' => ['nullable', 'numeric', 'min:0'],
        ]);

        try {
            $this->expenses->add($trip, $actor, $validated);
        } catch (ValidationException $e) {
            throw $e;
        } catch (TripAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (TripDomainException $e) {
            throw ValidationException::withMessages(['amount' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.trips.expenses', [$trip])
            ->with('success', 'Expense saved.');
    }

    public function updateExpense(
        Request $request,
        Trip $trip,
        TripExpense $expense,
        Company $company,
        Branch $branch,
    ): RedirectResponse {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::TRIP_EDIT);
        $this->assertTrip($trip, $company, $branch);

        $validated = $request->validate([
            'expense_category_id' => ['required', 'uuid'],
            'expense_date' => ['required', 'date'],
            'amount' => ['nullable', 'numeric', 'gt:0'],
            'payment_mode_id' => ['nullable', 'uuid'],
            'paid_from_bank_cash_account_id' => ['nullable', 'uuid'],
            'vendor_party_id' => ['nullable', 'uuid'],
            'is_credit_payable' => ['sometimes', 'boolean'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'is_diesel' => ['sometimes', 'boolean'],
            'diesel_litres' => ['nullable', 'numeric', 'gt:0'],
            'diesel_rate_per_litre' => ['nullable', 'numeric', 'gt:0'],
            'diesel_odometer' => ['nullable', 'numeric', 'min:0'],
            'planned_diesel_quantity' => ['nullable', 'numeric', 'min:0'],
            'planned_diesel_rate' => ['nullable', 'numeric', 'min:0'],
            'planned_efficiency' => ['nullable', 'numeric', 'min:0'],
        ]);

        try {
            $this->expenses->update($trip, $actor, $expense, $validated);
        } catch (ValidationException $e) {
            throw $e;
        } catch (TripAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (TripDomainException $e) {
            throw ValidationException::withMessages(['amount' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.trips.expenses', [$trip])
            ->with('success', 'Expense updated.');
    }

    public function destroyExpense(
        Request $request,
        Trip $trip,
        TripExpense $expense,
        Company $company,
        Branch $branch,
    ): RedirectResponse {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::TRIP_EDIT);
        $this->assertTrip($trip, $company, $branch);

        try {
            $this->expenses->softDelete($trip, $actor, $expense);
        } catch (TripAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (TripDomainException $e) {
            throw ValidationException::withMessages(['expense' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.trips.expenses', [$trip])
            ->with('success', 'Expense removed.');
    }

    public function dispatch(Request $request, Trip $trip, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::TRIP_DISPATCH);
        $this->assertTrip($trip, $company, $branch);

        $validated = $request->validate([
            'starting_odometer' => ['required', 'numeric', 'min:0'],
            'departure_at' => ['nullable', 'date'],
        ]);

        try {
            $this->trips->dispatch($trip, $actor, $validated);
        } catch (ValidationException $e) {
            throw $e;
        } catch (TripAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (TripConflictException|TripDomainException $e) {
            throw ValidationException::withMessages(['starting_odometer' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.trips.show', [$trip])
            ->with('success', 'Trip dispatched.');
    }

    public function complete(Request $request, Trip $trip, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::TRIP_COMPLETE);
        $this->assertTrip($trip, $company, $branch);

        $validated = $request->validate([
            'ending_odometer' => ['required', 'numeric', 'min:0'],
            'actual_arrival_at' => ['nullable', 'date'],
            'expected_end_at' => ['nullable', 'date'],
            'pod_document' => ['nullable', 'file', 'max:2048', 'mimes:pdf,jpg,jpeg,png,webp'],
            'pod_number' => ['nullable', 'string', 'max:64'],
            'remark' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $completed = $this->trips->complete($trip, $actor, $validated);
            $podDocument = $request->file('pod_document');
            $primaryLr = $completed->lorryReceipt;
            if ($podDocument instanceof UploadedFile && $primaryLr !== null) {
                $podNumber = filled($validated['pod_number'] ?? null)
                    ? trim((string) $validated['pod_number'])
                    : null;
                $this->documents->uploadAndAttach(
                    $actor,
                    $company,
                    $branch,
                    DocumentParentTypes::LORRY_RECEIPT,
                    $primaryLr->id,
                    $podDocument,
                    documentType: DocumentTypeCatalog::POD,
                    label: $podNumber !== null ? 'POD — '.$podNumber : 'POD — '.$primaryLr->lr_number,
                    remark: filled($validated['remark'] ?? null)
                        ? trim((string) $validated['remark'])
                        : 'Attach POD on Trip completion for Bilty '.$primaryLr->lr_number,
                    validity: new DocumentValidity(documentNumber: $podNumber),
                );
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (TripAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (TripConflictException|TripDomainException $e) {
            throw ValidationException::withMessages(['ending_odometer' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.trips.show', [$trip])
            ->with('success', 'Trip completed.');
    }

    public function storePickup(Request $request, Trip $trip, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::TRIP_EDIT);
        $this->assertTrip($trip, $company, $branch);

        $validated = $request->validate([
            'station_id' => ['required', 'uuid'],
            'consignor_party_id' => ['nullable', 'uuid'],
            'goods_description' => ['nullable', 'string', 'max:500'],
            'weight' => ['required', 'numeric', 'gt:0'],
            'pickup_date' => ['required', 'date'],
        ]);

        // Inertia trip forms submit operational weights in MT; domain stores KG.
        $validated['weight'] = OperationalWeight::mtToKg((string) $validated['weight']);

        try {
            $this->movements->addPickup($trip, $actor, $validated);
        } catch (ValidationException $e) {
            throw $e;
        } catch (TripAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (TripDomainException $e) {
            throw ValidationException::withMessages(['weight' => $e->getMessage()]);
        }

        return back()->with('success', 'Pickup added.');
    }

    public function storeDrop(Request $request, Trip $trip, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::TRIP_EDIT);
        $this->assertTrip($trip, $company, $branch);

        $validated = $request->validate([
            'station_id' => ['required', 'uuid'],
            'consignee_party_id' => ['nullable', 'uuid'],
        ]);

        try {
            $this->movements->addDrop($trip, $actor, $validated);
        } catch (ValidationException $e) {
            throw $e;
        } catch (TripAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (TripDomainException $e) {
            throw ValidationException::withMessages(['station_id' => $e->getMessage()]);
        }

        return back()->with('success', 'Drop added.');
    }

    public function destroyPickup(
        Request $request,
        Trip $trip,
        TripPickup $pickup,
        Company $company,
        Branch $branch,
    ): RedirectResponse {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::TRIP_EDIT);
        $this->assertTrip($trip, $company, $branch);

        try {
            $this->movements->removePickup($trip, $actor, $pickup);
        } catch (TripAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (TripDomainException $e) {
            throw ValidationException::withMessages(['pickup' => $e->getMessage()]);
        }

        return back()->with('success', 'Pickup removed.');
    }

    public function destroyDrop(
        Request $request,
        Trip $trip,
        TripDrop $drop,
        Company $company,
        Branch $branch,
    ): RedirectResponse {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::TRIP_EDIT);
        $this->assertTrip($trip, $company, $branch);

        try {
            $this->movements->removeDrop($trip, $actor, $drop);
        } catch (TripAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (TripDomainException $e) {
            throw ValidationException::withMessages(['drop' => $e->getMessage()]);
        }

        return back()->with('success', 'Drop removed.');
    }

    public function storeAllocation(Request $request, Trip $trip, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::TRIP_EDIT);
        $this->assertTrip($trip, $company, $branch);

        $validated = $request->validate([
            'trip_pickup_id' => ['required', 'uuid'],
            'trip_drop_id' => ['required', 'uuid'],
            'allocation_weight' => ['required', 'numeric', 'gt:0'],
            'rate' => ['nullable', 'numeric', 'min:0'],
            'freight' => ['nullable', 'numeric', 'min:0'],
            'distance' => ['nullable', 'numeric', 'min:0'],
            'package_count' => ['nullable', 'numeric', 'min:0'],
            'ewb_number' => ['nullable', 'string', 'max:64'],
            'goods_value' => ['nullable', 'numeric', 'min:0'],
        ]);

        // Inertia trip forms submit operational weights in MT; domain stores KG.
        $validated['allocation_weight'] = OperationalWeight::mtToKg((string) $validated['allocation_weight']);

        try {
            $this->movements->upsertAllocation($trip, $actor, $validated);
        } catch (ValidationException $e) {
            throw $e;
        } catch (TripAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (TripConflictException|TripDomainException $e) {
            throw ValidationException::withMessages(['allocation_weight' => $e->getMessage()]);
        }

        return back()->with('success', 'Allocation saved.');
    }

    public function destroyAllocation(
        Request $request,
        Trip $trip,
        TripDropPickupAllocation $allocation,
        Company $company,
        Branch $branch,
    ): RedirectResponse {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::TRIP_EDIT);
        $this->assertTrip($trip, $company, $branch);

        try {
            $this->movements->removeAllocation($trip, $actor, $allocation);
        } catch (TripAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (TripDomainException $e) {
            throw ValidationException::withMessages(['allocation' => $e->getMessage()]);
        }

        return back()->with('success', 'Allocation removed.');
    }

    private function assertTrip(Trip $trip, Company $company, Branch $branch): void
    {
        if ($trip->company_id !== $company->id || $trip->branch_id !== $branch->id || $trip->trashed()) {
            abort(404);
        }
    }

    private function assertPermission(User $actor, Company $company, Branch $branch, string $code): void
    {
        if (! $this->authorizer->allowsCustomer($actor, $code, $company, $branch)) {
            abort(403, 'Not authorized for OwnFleet Trip operation.');
        }
    }

    private function assertLr(LorryReceipt $lorryReceipt, Company $company, Branch $branch): void
    {
        if ($lorryReceipt->company_id !== $company->id || $lorryReceipt->branch_id !== $branch->id) {
            abort(404);
        }
    }

    /**
     * @return array{
     *     can_view: bool,
     *     can_create: bool,
     *     can_edit: bool,
     *     can_dispatch: bool,
     *     can_complete: bool,
     *     can_cancel: bool,
     *     can_delete: bool
     * }
     */
    private function tripPermissions(User $actor, Company $company, Branch $branch, bool $maySeeFreight): array
    {
        return [
            'can_view' => $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_VIEW, $company, $branch),
            'can_create' => $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_CREATE, $company, $branch),
            'can_edit' => $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_EDIT, $company, $branch),
            'can_dispatch' => $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_DISPATCH, $company, $branch),
            'can_complete' => $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_COMPLETE, $company, $branch),
            'can_cancel' => $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_CANCEL, $company, $branch),
            'can_delete' => $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_DELETE, $company, $branch),
            'can_create_invoice' => app(CompanyCapabilityResolver::class)->allowsMutate($company, CompanyCapabilities::OWNFLEET_INVOICES)
                && $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_CREATE, $company, $branch),
            'can_view_freight' => $maySeeFreight,
            'can_quick_create_catalogues' => $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer)['can_create'],
            'can_create_bank_cash' => $this->masterPermissions(
                $actor,
                $company,
                $branch,
                $this->access,
                $this->authorizer,
            )['can_create'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detailPayload(Trip $trip, bool $maySeeFreight): array
    {
        $timezone = CompanyBusinessClock::timezone($trip->company);
        $lr = $trip->lorryReceipt;
        $bilties = $this->tripBiltiesPayload($trip, $maySeeFreight);
        $combinedFreight = '0.00';
        $combinedCharges = '0.00';
        foreach ($trip->lorryReceipts->isNotEmpty() ? $trip->lorryReceipts : collect(array_filter([$lr])) as $row) {
            if ($row->status === LrStatus::Cancelled) {
                continue;
            }
            $combinedFreight = bcadd($combinedFreight, DecimalMoney::normalize($row->freight_total, 2), 2);
            $combinedCharges = bcadd($combinedCharges, DecimalMoney::normalize($row->additional_charges_total, 2), 2);
        }

        return [
            'id' => $trip->id,
            'status' => $trip->status->value,
            'trip_type' => $trip->trip_type ?? 'one_way',
            'lorry_receipt_id' => $trip->lorry_receipt_id,
            'lr_number' => $lr?->lr_number,
            'lr_freight_total' => $this->freightPresentation->presentAmount($combinedFreight, $maySeeFreight),
            'lr_additional_charges_total' => $this->freightPresentation->presentAmount($combinedCharges, $maySeeFreight),
            'bilties' => $bilties,
            'route_legs' => $trip->relationLoaded('routeLegs')
                ? $trip->routeLegs->map(fn ($leg): array => [
                    'id' => $leg->id,
                    'sequence_no' => $leg->sequence_no,
                    'from_station_name' => $leg->fromStation->name,
                    'to_station_name' => $leg->toStation->name,
                    'is_return_leg' => (bool) $leg->is_return_leg,
                    'is_empty_leg' => (bool) $leg->is_empty_leg,
                    'actual_weight' => $leg->actual_weight,
                    'charged_weight' => $leg->charged_weight,
                    'freight_amount' => $this->freightPresentation->presentAmount($leg->freight_amount, $maySeeFreight),
                ])->values()->all()
                : [],
            'from_station_name' => $lr?->fromStation?->name,
            'to_station_name' => $lr?->toStation?->name,
            'vehicle' => $trip->vehicle === null ? null : [
                'id' => $trip->vehicle->id,
                'registration_number' => $trip->vehicle->registration_number,
            ],
            'driver' => $trip->driver === null ? null : [
                'id' => $trip->driver->id,
                'name' => $trip->driver->name,
            ],
            'primary_driver' => $trip->primaryDriver === null ? null : [
                'id' => $trip->primaryDriver->id,
                'name' => $trip->primaryDriver->name,
            ],
            'substitute_driver' => $trip->substituteDriver === null ? null : [
                'id' => $trip->substituteDriver->id,
                'name' => $trip->substituteDriver->name,
            ],
            'starting_odometer' => $trip->starting_odometer,
            'planned_starting_odometer' => $trip->planned_starting_odometer !== null ? (string) $trip->planned_starting_odometer : null,
            'ending_odometer' => $trip->ending_odometer,
            'trip_distance' => $trip->trip_distance,
            'expected_distance' => $trip->expected_distance !== null ? (string) $trip->expected_distance : null,
            'start_at_input' => ($trip->start_at?->timezone($timezone)->format('Y-m-d\TH:i'))
                ?? ($lr?->lr_date !== null ? $lr->lr_date->format('Y-m-d').'T09:00' : null),
            'departure_at' => $trip->departure_at?->timezone($timezone)->format('d-m-Y H:i'),
            'departure_at_input' => $trip->departure_at?->timezone($timezone)->format('Y-m-d\TH:i'),
            'actual_arrival_at' => $trip->actual_arrival_at?->timezone($timezone)->format('d-m-Y H:i'),
            'actual_arrival_at_input' => $trip->actual_arrival_at?->timezone($timezone)->format('Y-m-d\TH:i'),
            'expected_end_at' => $trip->expected_end_at?->timezone($timezone)->format('d-m-Y H:i'),
            'expected_end_at_input' => $trip->expected_end_at?->timezone($timezone)->format('Y-m-d\TH:i'),
            'timing_performance' => $trip->timing_performance?->value,
            'cancelled_at' => $trip->cancelled_at?->timezone($timezone)->format('d-m-Y H:i'),
            'cancellation_remark' => $trip->cancellation_remark,
            'pickup_count' => $trip->pickups->count(),
            'drop_count' => $trip->drops->count(),
            'allocation_count' => $trip->allocations->count(),
            'created_at' => $trip->created_at?->timezone($timezone)->format('d-m-Y H:i'),
            'lr_status' => $lr?->status?->value,
            'lr_status_label' => $lr?->status?->label(),
            'next_lr_status' => $this->nextOwnFleetLrStatus($lr?->status),
        ];
    }

    private function nextOwnFleetLrStatus(?LrStatus $status): ?string
    {
        return match ($status) {
            LrStatus::Pending => LrStatus::InProgress->value,
            LrStatus::InProgress => LrStatus::Delivered->value,
            default => null,
        };
    }

    private function ownFleetLrChangeStatusUrl(
        Company $company,
        ?LorryReceipt $lorryReceipt,
        ?string $nextLrStatus,
    ): ?string {
        if ($lorryReceipt === null || $nextLrStatus === null) {
            return null;
        }

        $capabilities = app(CompanyCapabilityResolver::class);
        if (! $capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_LR)) {
            return null;
        }

        return route('branch.lorry-receipts.change-status', [$lorryReceipt], absolute: false);
    }

    /**
     * @return array{
     *     pickups: array<int, array<string, mixed>>,
     *     drops: array<int, array<string, mixed>>,
     *     allocations: array<int, array<string, mixed>>
     * }
     */
    private function movementsPayload(Trip $trip, bool $maySeeFreight): array
    {
        return [
            'pickups' => $trip->pickups->map(fn (TripPickup $pickup): array => [
                'id' => $pickup->id,
                'position' => $pickup->position,
                'station_id' => $pickup->station_id,
                'station_name' => $pickup->station?->name,
                'consignor_party_id' => $pickup->consignor_party_id,
                'consignor_name' => $pickup->consignor?->name,
                'goods_description' => $pickup->goods_description,
                'weight' => $pickup->weight,
                'pickup_date' => $pickup->pickup_date->format('d-m-Y'),
            ])->values()->all(),
            'drops' => $trip->drops->map(fn (TripDrop $drop): array => [
                'id' => $drop->id,
                'position' => $drop->position,
                'station_id' => $drop->station_id,
                'station_name' => $drop->station?->name,
                'consignee_party_id' => $drop->consignee_party_id,
                'consignee_name' => $drop->consignee?->name,
            ])->values()->all(),
            'allocations' => $trip->allocations->map(fn (TripDropPickupAllocation $allocation): array => [
                'id' => $allocation->id,
                'trip_pickup_id' => $allocation->trip_pickup_id,
                'trip_drop_id' => $allocation->trip_drop_id,
                'allocation_weight' => $allocation->allocation_weight,
                'rate' => $this->freightPresentation->presentAmount($allocation->rate, $maySeeFreight),
                'freight' => $this->freightPresentation->presentAmount($allocation->freight, $maySeeFreight),
                'distance' => $allocation->distance,
                'package_count' => $allocation->package_count,
                'ewb_number' => $allocation->ewb_number,
                'goods_value' => $allocation->goods_value,
            ])->values()->all(),
        ];
    }

    /**
     * @return array<int, array{id: string, name: string}>
     */
    private function stationOptions(Company $company): array
    {
        return Station::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->limit(300)
            ->get(['id', 'name'])
            ->map(fn (Station $station): array => [
                'id' => $station->id,
                'name' => $station->name,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array{id: string, name: string, system_key: string|null}>
     */
    private function expenseCategoryOptions(Company $company): array
    {
        return OwnerCatalogueItem::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->where('catalogue_type', OwnerCatalogueType::ExpenseCategory->value)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name', 'system_key'])
            ->map(fn (OwnerCatalogueItem $item): array => [
                'id' => $item->id,
                'name' => $item->name,
                'system_key' => $item->system_key,
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    private function partyRoleOptions(Company $company, Branch $branch, PartyRoleType $role): array
    {
        return app(PartyOptionQuery::class)->forRoles($company, $branch, $role);
    }

    /**
     * @return array<string, mixed>
     */
    private function profitPayload(Trip $trip, bool $maySeeFreight): array
    {
        return $this->freightPresentation->redactKeys(
            $this->expenses->profitSummary($trip),
            [
                'agreed_freight',
                'additional_charges',
                'trip_profit',
                'total_revenue',
                'revenue_per_km',
                'expense_per_km',
                'profit_per_km',
                'planned_diesel_amount',
                'diesel_amount_variance',
                'planned_driver_advance',
                'total_expenses',
            ],
            $maySeeFreight,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function expenseRows(Trip $trip, bool $maySeeFreight): array
    {
        return array_values($trip->expenses->map(fn (TripExpense $expense): array => [
            'id' => $expense->id,
            'expense_date' => $expense->expense_date->format('d-m-Y'),
            'expense_date_iso' => $expense->expense_date->toDateString(),
            'expense_category_id' => $expense->expense_category_id,
            'category_name' => $expense->category?->name,
            'category_system_key' => $expense->category?->system_key,
            'amount' => $this->freightPresentation->presentAmount($expense->amount, $maySeeFreight),
            'is_diesel' => (bool) $expense->is_diesel,
            'diesel_litres' => $expense->diesel_litres,
            'diesel_rate_per_litre' => $this->freightPresentation->presentAmount($expense->diesel_rate_per_litre, $maySeeFreight),
            'diesel_odometer' => $expense->diesel_odometer,
            'planned_diesel_quantity' => $expense->planned_diesel_quantity,
            'planned_diesel_rate' => $this->freightPresentation->presentAmount($expense->planned_diesel_rate, $maySeeFreight),
            'planned_diesel_amount' => $this->freightPresentation->presentAmount($expense->planned_diesel_amount, $maySeeFreight),
            'remarks' => $expense->remarks,
            'payment_mode_id' => $expense->payment_mode_id,
            'paid_from_bank_cash_account_id' => $expense->paid_from_bank_cash_account_id,
            'payment_mode' => $expense->paymentMode?->name,
            'vendor_party_id' => $expense->vendor_party_id,
            'vendor_name' => $expense->vendor?->name,
            'is_credit_payable' => (bool) $expense->is_credit_payable,
            'settled_at' => $expense->settled_at?->toDateString(),
        ])->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function expenseFormOptions(Company $company, Branch $branch): array
    {
        $vendors = collect([
            ...app(PartyOptionQuery::class)->forRoles($company, $branch, PartyRoleType::PumpVendor),
            ...app(PartyOptionQuery::class)->forRoles($company, $branch, PartyRoleType::GeneralVendor),
            ...app(PartyOptionQuery::class)->forRoles($company, $branch, PartyRoleType::Transporter),
        ])->unique('id')->sortBy('name')->values()->all();

        return [
            'expense_categories' => $this->expenseCategoryOptions($company),
            'vendors' => $vendors,
            'drivers' => $this->partyRoleOptions($company, $branch, PartyRoleType::Driver),
            'payment_modes' => PaymentMode::query()->orderBy('sort_order')->get(['id', 'name'])
                ->map(fn (PaymentMode $mode): array => ['id' => $mode->id, 'name' => $mode->name])
                ->values()->all(),
            'bank_cash_accounts' => BankCashAccount::query()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->where(function ($query) use ($branch): void {
                    $query->whereNull('branch_id')->orWhere('branch_id', $branch->id);
                })
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (BankCashAccount $account): array => ['id' => $account->id, 'name' => $account->name])
                ->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function tripWorkspaceProps(
        User $actor,
        Company $company,
        Branch $branch,
        Trip $trip,
        bool $maySeeFreight,
    ): array {
        $lr = $trip->lorryReceipt;
        $nextLrStatus = $this->nextOwnFleetLrStatus($lr?->status);

        return [
            'trip' => $this->detailPayload($trip, $maySeeFreight),
            'movements' => $this->movementsPayload($trip, $maySeeFreight),
            'reconciliation' => $this->freightPresentation->redactKeys(
                $this->movements->reconciliationSummary($trip),
                ['total_freight'],
                $maySeeFreight,
            ),
            'expenses' => $this->expenseRows($trip, $maySeeFreight),
            'profit' => $this->profitPayload($trip, $maySeeFreight),
            'formOptions' => [
                'stations' => $this->stationOptions($company),
                'consignors' => $this->partyRoleOptions($company, $branch, PartyRoleType::Customer),
                'consignees' => $this->partyRoleOptions($company, $branch, PartyRoleType::Customer),
                ...$this->expenseFormOptions($company, $branch),
            ],
            'permissions' => $this->tripPermissions($actor, $company, $branch, $maySeeFreight),
            'urls' => [
                'index' => route('branch.lorry-receipts.index', absolute: false),
                'lr_show' => route('branch.lorry-receipts.show', [$trip->lorry_receipt_id], absolute: false),
                'expenses' => route('branch.trips.expenses', [$trip], absolute: false),
                'multi_point' => route('branch.trips.multi-point', [$trip], absolute: false),
                'show' => route('branch.trips.show', [$trip], absolute: false),
                'add_pickup' => route('branch.trips.pickups.store', [$trip], absolute: false),
                'remove_pickup' => route('branch.trips.pickups.destroy', [$trip, 'PICKUP_ID'], absolute: false),
                'add_drop' => route('branch.trips.drops.store', [$trip], absolute: false),
                'remove_drop' => route('branch.trips.drops.destroy', [$trip, 'DROP_ID'], absolute: false),
                'upsert_allocation' => route('branch.trips.allocations.store', [$trip], absolute: false),
                'remove_allocation' => route('branch.trips.allocations.destroy', [$trip, 'ALLOCATION_ID'], absolute: false),
                'dispatch' => route('branch.trips.dispatch', [$trip], absolute: false),
                'complete' => route('branch.trips.complete', [$trip], absolute: false),
                'change_status' => $this->ownFleetLrChangeStatusUrl($company, $lr, $nextLrStatus),
                'add_expense' => route('branch.trips.expenses.store', [$trip], absolute: false),
                'remove_expense' => route('branch.trips.expenses.destroy', [$trip, 'EXPENSE_ID'], absolute: false),
                'cancel' => route('branch.trips.cancel', [$trip], absolute: false),
                'destroy' => route('branch.trips.destroy', [$trip], absolute: false),
                'documents' => route('branch.documents.index', [
                    'parentType' => 'trip',
                    'parentId' => $trip->id,
                ], absolute: false),
                'lr_documents' => route('branch.documents.index', [
                    'parentType' => 'lorry_receipt',
                    'parentId' => $trip->lorry_receipt_id,
                ], absolute: false),
            ],
            'documentDrawer' => $this->documentDrawerPayload(
                $actor,
                $company,
                $branch,
                'trip',
                $trip->id,
                $this->documents,
                [
                    'can_create' => $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_EDIT, $company, $branch),
                    'can_edit' => $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_EDIT, $company, $branch),
                    'can_delete' => $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_EDIT, $company, $branch),
                ],
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function tripExpenseWorkspaceProps(
        User $actor,
        Company $company,
        Branch $branch,
        Trip $trip,
        bool $maySeeFreight,
    ): array {
        $lr = $trip->lorryReceipt;
        $capabilities = app(CompanyCapabilityResolver::class);
        $driverAdvances = app(DriverAdvanceService::class)->summaryForBranch(
            $company,
            $branch,
            $actor,
            tripId: $trip->id,
            maySeeFreight: $maySeeFreight,
        );

        $tripAdv = '0.00';
        $tripSettle = '0.00';
        $tripRecover = '0.00';
        if ($maySeeFreight) {
            foreach ($driverAdvances['entries'] as $entry) {
                $amt = is_numeric($entry['amount'] ?? null)
                    ? number_format((float) $entry['amount'], 2, '.', '')
                    : '0.00';
                if ($entry['entry_type'] === 'advance') {
                    $tripAdv = bcadd($tripAdv, $amt, 2);
                } elseif ($entry['entry_type'] === 'settlement') {
                    $tripSettle = bcadd($tripSettle, $amt, 2);
                } else {
                    $tripRecover = bcadd($tripRecover, $amt, 2);
                }
            }
        }
        $tripDriverNet = bcsub($tripAdv, bcadd($tripSettle, $tripRecover, 2), 2);

        $activeInvoice = null;
        if ($lr !== null && $lr->relationLoaded('brokerInvoiceLines')) {
            foreach ($lr->brokerInvoiceLines as $line) {
                if ($line->deleted_at !== null) {
                    continue;
                }
                $inv = $line->brokerInvoice;
                if ($inv !== null && $inv->deleted_at === null && $inv->status !== BrokerInvoiceStatus::Cancelled) {
                    $activeInvoice = $inv;
                    break;
                }
            }
        }

        $nextLrStatus = $this->nextOwnFleetLrStatus($lr?->status);
        $canViewInvoice = $capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_VIEW, $company, $branch);
        $canCreateInvoice = $activeInvoice === null
            && $trip->status === TripStatus::Completed
            && $lr !== null
            && $lr->status === LrStatus::Delivered
            && $lr->delivered_at !== null
            && $lr->billing_customer_party_id !== null
            && $capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_CREATE, $company, $branch);

        $reconciliation = $this->movements->reconciliationSummary($trip);
        $timezone = filled($company->timezone) ? (string) $company->timezone : 'Asia/Kolkata';

        $bilties = $this->tripBiltiesPayload($trip, $maySeeFreight);
        $combinedFreight = '0.00';
        foreach ($trip->lorryReceipts->isNotEmpty() ? $trip->lorryReceipts : collect(array_filter([$lr])) as $row) {
            if ($row->status === LrStatus::Cancelled) {
                continue;
            }
            $combinedFreight = bcadd($combinedFreight, number_format((float) $row->freight_total, 2, '.', ''), 2);
        }

        $podAttachments = $this->lrPodAttachments($lr, $company, $branch);

        return [
            'trip' => [
                'id' => $trip->id,
                'status' => $trip->status->value,
                'trip_type' => $trip->trip_type ?? 'one_way',
                'lorry_receipt_id' => $trip->lorry_receipt_id,
                'lr_number' => $lr?->lr_number,
                'lr_date' => $lr?->lr_date?->format('d-m-Y'),
                'lr_status' => $lr?->status?->value,
                'lr_status_label' => $lr?->status?->label(),
                'next_lr_status' => $nextLrStatus,
                'has_pod' => $podAttachments !== [],
                'pod_count' => count($podAttachments),
                'customer_name' => $lr?->billingCustomer?->name,
                'from_station_name' => $lr?->fromStation?->name,
                'to_station_name' => $lr?->toStation?->name,
                'vehicle_registration' => $trip->vehicle?->registration_number,
                'driver_party_id' => $trip->driver_party_id,
                'driver_name' => $trip->driver?->name,
                'is_substitute_driver' => $trip->substitute_driver_party_id !== null,
                'starting_odometer' => $trip->starting_odometer,
                'ending_odometer' => $trip->ending_odometer,
                'trip_distance' => $trip->trip_distance,
                'planned_starting_odometer' => $trip->planned_starting_odometer !== null ? (string) $trip->planned_starting_odometer : null,
                'expected_distance' => $trip->expected_distance !== null ? (string) $trip->expected_distance : null,
                'planned_diesel_liters' => $trip->planned_diesel_liters !== null ? (string) $trip->planned_diesel_liters : null,
                'diesel_rate_per_liter' => $this->freightPresentation->presentAmount($trip->diesel_rate_per_liter, $maySeeFreight),
                'diesel_budget' => $this->freightPresentation->presentAmount($trip->diesel_budget, $maySeeFreight),
                'planned_mileage_km_per_liter' => $trip->planned_mileage_km_per_liter !== null ? (string) $trip->planned_mileage_km_per_liter : null,
                'planned_driver_advance' => $this->freightPresentation->presentAmount($trip->planned_driver_advance, $maySeeFreight),
                'start_at' => $trip->start_at?->timezone($timezone)->format('d-m-Y H:i') ?? $lr?->lr_date?->format('d-m-Y'),
                'start_at_input' => ($trip->start_at?->timezone($timezone)->format('Y-m-d\TH:i'))
                    ?? ($lr?->lr_date !== null ? $lr->lr_date->format('Y-m-d').'T09:00' : null),
                'departure_at' => $trip->departure_at?->timezone($timezone)->format('d-m-Y H:i'),
                'departure_at_input' => $trip->departure_at?->timezone($timezone)->format('Y-m-d\TH:i'),
                'actual_arrival_at' => $trip->actual_arrival_at?->timezone($timezone)->format('d-m-Y H:i'),
                'actual_arrival_at_input' => $trip->actual_arrival_at?->timezone($timezone)->format('Y-m-d\TH:i'),
                'expected_end_at' => $trip->expected_end_at?->timezone($timezone)->format('d-m-Y H:i'),
                'expected_end_at_input' => $trip->expected_end_at?->timezone($timezone)->format('Y-m-d\TH:i'),
                'timing_performance' => $trip->timing_performance?->value,
                'pickup_count' => $trip->pickups->count(),
                'drop_count' => $trip->drops->count(),
                'allocation_count' => $trip->allocations->count(),
                'reconciliation_ready' => $reconciliation['completion_ready'],
                'lr_freight_total' => $this->freightPresentation->presentAmount($combinedFreight, $maySeeFreight),
                'bilties' => $bilties,
                'route_legs' => $trip->relationLoaded('routeLegs')
                    ? $trip->routeLegs->map(fn ($leg): array => [
                        'id' => $leg->id,
                        'sequence_no' => $leg->sequence_no,
                        'from_station_name' => $leg->fromStation->name,
                        'to_station_name' => $leg->toStation->name,
                        'is_return_leg' => (bool) $leg->is_return_leg,
                        'is_empty_leg' => (bool) $leg->is_empty_leg,
                        'actual_weight' => $leg->actual_weight,
                        'charged_weight' => $leg->charged_weight,
                        'freight_amount' => $this->freightPresentation->presentAmount($leg->freight_amount, $maySeeFreight),
                    ])->values()->all()
                    : [],
                'active_invoice' => ($activeInvoice !== null && $canViewInvoice) ? [
                    'id' => $activeInvoice->id,
                    'invoice_number' => $activeInvoice->invoice_number,
                    'show_url' => route('branch.broker.invoices.show', [$activeInvoice], absolute: false),
                ] : null,
                'can_create_invoice' => $canCreateInvoice,
                'driver_trip_balance' => [
                    'planned_advance' => $this->freightPresentation->presentAmount($trip->planned_driver_advance, $maySeeFreight),
                    'advances' => $maySeeFreight ? $tripAdv : null,
                    'settlements' => $maySeeFreight ? $tripSettle : null,
                    'recoveries' => $maySeeFreight ? $tripRecover : null,
                    'net_balance' => $maySeeFreight ? $tripDriverNet : null,
                ],
            ],
            'expenses' => $this->expenseRows($trip, $maySeeFreight),
            'profit' => $this->profitPayload($trip, $maySeeFreight),
            'driverAdvances' => $driverAdvances,
            'vendorPayables' => app(VendorExpensePaymentService::class)->summaryForBranch($company, $branch, $actor, maySeeFreight: $maySeeFreight),
            'formOptions' => $this->expenseFormOptions($company, $branch),
            'permissions' => $this->tripPermissions($actor, $company, $branch, $maySeeFreight),
            'urls' => [
                'show' => route('branch.trips.show', [$trip], absolute: false),
                'multi_point' => route('branch.trips.multi-point', [$trip], absolute: false),
                'lr_show' => route('branch.lorry-receipts.show', [$trip->lorry_receipt_id], absolute: false),
                'index' => route('branch.lorry-receipts.index', absolute: false),
                'change_status' => $this->ownFleetLrChangeStatusUrl($company, $lr, $nextLrStatus),
                'dispatch' => route('branch.trips.dispatch', [$trip], absolute: false),
                'complete' => route('branch.trips.complete', [$trip], absolute: false),
                'invoice_create' => $lr === null ? null : app(FtlInvoicePresentation::class)->ownFleetInvoiceCreateUrl(
                    $lr,
                    app(FtlInvoiceAccess::class)->allowsCreate($actor, $company, $branch, LrWorkflowContext::OwnFleet),
                    $canCreateInvoice,
                ),
                'invoice_show' => ($activeInvoice !== null && $canViewInvoice)
                    ? route('branch.broker.invoices.show', [$activeInvoice], absolute: false)
                    : null,
                'add_expense' => route('branch.trips.expenses.store', [$trip], absolute: false),
                'update_expense' => route('branch.trips.expenses.update', [$trip, 'EXPENSE_ID'], absolute: false),
                'remove_expense' => route('branch.trips.expenses.destroy', [$trip, 'EXPENSE_ID'], absolute: false),
                'driver_advance_store' => route('branch.driver-advances.store', absolute: false),
                'driver_settlement_print' => route('branch.trips.driver-settlement.print', [$trip], absolute: false),
                'vendor_payment_store' => route('branch.vendor-payments.store', absolute: false),
                'expense_categories_store' => route('branch.expense-categories.store', absolute: false),
                'bank_cash_store' => route('branch.bank-cash.store', absolute: false),
                'documents' => route('branch.documents.index', [
                    'parentType' => 'trip',
                    'parentId' => $trip->id,
                ], absolute: false),
            ],
            'documentDrawer' => $this->documentDrawerPayload(
                $actor,
                $company,
                $branch,
                'trip',
                $trip->id,
                $this->documents,
                [
                    'can_create' => $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_EDIT, $company, $branch),
                    'can_edit' => $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_EDIT, $company, $branch),
                    'can_delete' => $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_EDIT, $company, $branch),
                ],
            ),
            'lrDocumentDrawer' => $lr === null ? null : $this->documentDrawerPayload(
                $actor,
                $company,
                $branch,
                DocumentParentTypes::LORRY_RECEIPT,
                $lr->id,
                $this->documents,
                [
                    'can_create' => $this->authorizer->allowsCustomer($actor, PermissionCodes::LR_EDIT, $company, $branch),
                    'can_edit' => $this->authorizer->allowsCustomer($actor, PermissionCodes::LR_EDIT, $company, $branch),
                    'can_delete' => $this->authorizer->allowsCustomer($actor, PermissionCodes::LR_DELETE, $company, $branch),
                ],
            ),
            'podAttachments' => $podAttachments,
        ];
    }

    /**
     * @return list<array{id: string, label: string|null, document_number: string|null, file_name: string|null, download_url: string}>
     */
    private function lrPodAttachments(?LorryReceipt $lr, Company $company, Branch $branch): array
    {
        if ($lr === null) {
            return [];
        }

        $attachments = DocumentAttachment::query()
            ->where('company_id', $company->id)
            ->where('parent_type', DocumentParentTypes::LORRY_RECEIPT)
            ->where('parent_id', $lr->id)
            ->where('document_type', DocumentTypeCatalog::POD)
            ->where('is_current', true)
            ->whereNull('deleted_at')
            ->with('storedFile')
            ->orderByDesc('created_at')
            ->get();

        return array_values($attachments->map(fn (DocumentAttachment $attachment): array => [
            'id' => $attachment->id,
            'label' => $attachment->label,
            'document_number' => $attachment->document_number,
            'file_name' => $attachment->storedFile?->original_name,
            'download_url' => route('branch.documents.download', [
                'company' => $company,
                'branch' => $branch,
                'attachment' => $attachment,
            ], absolute: false),
        ])->all());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function tripBiltiesPayload(Trip $trip, bool $maySeeFreight): array
    {
        $rows = $trip->relationLoaded('lorryReceipts') && $trip->lorryReceipts->isNotEmpty()
            ? $trip->lorryReceipts
            : LorryReceipt::query()
                ->where('company_id', $trip->company_id)
                ->whereNull('deleted_at')
                ->where(function ($q) use ($trip): void {
                    $q->where('trip_id', $trip->id)->orWhere('id', $trip->lorry_receipt_id);
                })
                ->with(['fromStation', 'toStation', 'brokerInvoiceLines.brokerInvoice'])
                ->orderBy('trip_sequence_no')
                ->orderBy('lr_number')
                ->get();

        return array_values($rows->map(fn (LorryReceipt $row): array => [
            'id' => $row->id,
            'lr_number' => $row->lr_number,
            'status' => $row->status->value,
            'status_label' => $row->status->label(),
            'trip_sequence_no' => $row->trip_sequence_no,
            'trip_pickup_code' => $row->trip_pickup_code,
            'trip_drop_code' => $row->trip_drop_code,
            'from_station_name' => $row->fromStation?->name,
            'to_station_name' => $row->toStation?->name,
            'freight_total' => $this->freightPresentation->presentAmount($row->freight_total, $maySeeFreight),
            'show_url' => $row->trashed() ? null : route('branch.lorry-receipts.show', [$row], absolute: false),
        ])->all());
    }
}
