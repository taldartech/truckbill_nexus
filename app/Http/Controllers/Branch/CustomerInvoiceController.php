<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Broker\Exceptions\BrokerAuthorizationException;
use App\Domains\Broker\Exceptions\BrokerConflictException;
use App\Domains\Broker\Exceptions\BrokerDomainException;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\MasterDataVisibilityResolver;
use App\Domains\CustomerInvoice\Enums\CustomerInvoiceSource;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceAccess;
use App\Domains\CustomerInvoice\UnifiedCustomerInvoiceReadFacade;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Tax\CustomerTaxInvoicePresentation;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoicePayment;
use App\Models\Company;
use App\Models\Party;
use App\Support\Presentation\FreightAmountPresentation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CustomerInvoiceController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly UnifiedCustomerInvoiceReadFacade $invoices,
        private readonly FreightAmountPresentation $freightPresentation,
        private readonly FtlInvoiceAccess $ftlAccess,
        private readonly CustomerTaxInvoicePresentation $taxInvoicePresentation,
        private readonly PermissionAuthorizer $authorizer,
        private readonly CompanyCapabilityResolver $capabilities,
        private readonly ?BrokerInvoiceService $brokerInvoices = null,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response|JsonResponse
    {
        return $this->renderListing($request, $company, $branch, archived: false);
    }

    public function archivedIndex(Request $request, Company $company, Branch $branch): Response|JsonResponse
    {
        return $this->renderListing($request, $company, $branch, archived: true);
    }

    private function renderListing(Request $request, Company $company, Branch $branch, bool $archived): Response|JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $filters = [
            'q' => $request->string('q')->toString(),
            'customer_id' => $request->string('customer_id')->toString() ?: null,
            'source' => $request->string('source')->toString() ?: null,
            'payment_status' => $request->string('payment_status')->toString() ?: null,
            'invoice_status' => $request->string('invoice_status')->toString() ?: null,
            'page' => (int) $request->input('page', 1),
            'per_page' => (int) $request->input('per_page', 15),
        ];

        $page = $archived
            ? $this->invoices->searchArchived($actor, $company, $branch, $filters, $maySeeFreight)
            : $this->invoices->search($actor, $company, $branch, $filters, $maySeeFreight);

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'data' => $page->items(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                ],
            ]);
        }

        $customers = [];
        if (filled($filters['customer_id'])) {
            $selected = ($archived ? Party::withTrashed() : Party::query()->whereNull('deleted_at'))
                ->where('company_id', $company->id)
                ->whereKey((string) $filters['customer_id'])
                ->first(['id', 'name']);
            if ($selected !== null) {
                $customers[] = ['id' => $selected->id, 'name' => $selected->name];
            }
        }

        $sourceOptions = [];
        $capabilities = app(CompanyCapabilityResolver::class);
        if ($capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_INVOICES)) {
            $sourceOptions[] = [
                'value' => CustomerInvoiceSource::OwnFleet->value,
                'label' => CustomerInvoiceSource::OwnFleet->label(),
            ];
        }
        if ($capabilities->allowsRead($company, CompanyCapabilities::BROKER_INVOICES)) {
            $sourceOptions[] = [
                'value' => CustomerInvoiceSource::Broker->value,
                'label' => CustomerInvoiceSource::Broker->label(),
            ];
        }
        if ($capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_INVOICES)) {
            $sourceOptions[] = [
                'value' => CustomerInvoiceSource::Partload->value,
                'label' => CustomerInvoiceSource::Partload->label(),
            ];
        }

        if ($archived) {
            return Inertia::render('branch/invoices/archived', [
                'filters' => $filters,
                'permissions' => [
                    'can_view_freight' => $maySeeFreight,
                ],
                'sourceOptions' => $sourceOptions,
                'customerOptions' => $customers,
                'invoices' => [
                    'data' => $page->items(),
                    'meta' => [
                        'current_page' => $page->currentPage(),
                        'last_page' => $page->lastPage(),
                        'total' => $page->total(),
                        'per_page' => $page->perPage(),
                    ],
                ],
                'urls' => [
                    'index' => route('branch.invoices.archived', absolute: false),
                    'active_index' => route('branch.invoices.index', absolute: false),
                    'parties_options' => route('branch.parties.options', absolute: false),
                ],
            ]);
        }

        $canCreateBroker = $this->invoices->canCreateBroker($actor, $company, $branch);
        $canCreateFtl = $this->ftlAccess->creatableContexts($actor, $company, $branch) !== [];
        $canCreatePartload = $this->invoices->canCreatePartload($actor, $company, $branch);

        return Inertia::render('branch/invoices/index', [
            'filters' => $filters,
            'permissions' => [
                'can_create_own_fleet' => $this->invoices->canCreateOwnFleet($actor, $company, $branch),
                'can_create_broker' => $canCreateBroker,
                'can_create_partload' => $canCreatePartload,
                'can_view_own_fleet' => $this->invoices->canViewOwnFleet($actor, $company, $branch),
                'can_view_broker' => $this->invoices->canViewBroker($actor, $company, $branch),
                'can_view_partload' => $this->invoices->canViewPartload($actor, $company, $branch),
                'can_view_freight' => $maySeeFreight,
            ],
            'sourceOptions' => $sourceOptions,
            'customerOptions' => $customers,
            'invoices' => [
                'data' => $page->items(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                ],
            ],
            'urls' => [
                'index' => route('branch.invoices.index', absolute: false),
                'archived' => route('branch.invoices.archived', absolute: false),
                'create' => $canCreateFtl ? route('branch.ftl-invoices.create', absolute: false) : null,
                'create_partload' => null,
                'create_custom' => $canCreateBroker
                    ? route('branch.broker.custom-invoices.create', absolute: false)
                    : null,
                'parties_options' => route('branch.parties.options', absolute: false),
            ],
            'sampleBanner' => $this->taxInvoicePresentation->workspaceNotice($company, $branch),
        ]);
    }

    public function paymentsIndex(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);

        $canOwnFleetPayments = $this->capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::PAYMENT_VIEW, $company, $branch);
        $canBrokerPayments = $this->capabilities->allowsRead($company, CompanyCapabilities::BROKER_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_INVOICE_VIEW, $company, $branch);
        $canPartloadPayments = $this->capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_INVOICES)
            && ($this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_VIEW, $company, $branch)
                || $this->authorizer->allowsCustomer($actor, PermissionCodes::PARTLOAD_DR_VIEW, $company, $branch));

        if (! $canOwnFleetPayments && ! $canBrokerPayments && ! $canPartloadPayments) {
            abort(403, 'Not authorized to view customer invoice payments.');
        }

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $rows = BrokerInvoicePayment::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->whereHas('brokerInvoice', fn ($q) => $q->where('branch_id', $branch->id)->whereNull('deleted_at'))
            ->with(['brokerInvoice.lines.lorryReceipt:id,workflow_context'])
            ->orderByDesc('payment_date')
            ->limit(200)
            ->get()
            ->map(function (BrokerInvoicePayment $payment) use ($maySeeFreight, $canBrokerPayments, $canOwnFleetPayments, $canPartloadPayments): ?array {
                $contexts = $payment->brokerInvoice?->lines
                    ->map(fn ($line) => $line->lorryReceipt?->workflow_context?->value)
                    ->filter()
                    ->unique()
                    ->values() ?? collect();

                $isOwnFleet = $contexts->count() === 1 && $contexts->first() === 'own_fleet';
                $isPartload = $contexts->count() === 1 && $contexts->first() === 'partload';

                if ($isOwnFleet && ! $canOwnFleetPayments) {
                    return null;
                }
                if ($isPartload && ! $canPartloadPayments) {
                    return null;
                }
                if (! $isOwnFleet && ! $isPartload && ! $canBrokerPayments) {
                    return null;
                }

                $source = $isOwnFleet ? 'own_fleet' : ($isPartload ? 'partload' : 'broker');
                $sourceLabel = $isOwnFleet ? 'Own Fleet' : ($isPartload ? 'Partload' : 'Broker');

                $settled = bcadd(
                    number_format((float) $payment->amount_received, 2, '.', ''),
                    bcadd(number_format((float) $payment->tds_amount, 2, '.', ''), number_format((float) $payment->deduction_amount, 2, '.', ''), 2),
                    2,
                );

                return [
                    'id' => 'broker:'.$payment->id,
                    'payment_date' => $payment->payment_date?->toDateString(),
                    'invoice_number' => $payment->brokerInvoice?->invoice_number,
                    'invoice_id' => $payment->broker_invoice_id,
                    'source' => $source,
                    'source_label' => $sourceLabel,
                    'amount_received' => $this->freightPresentation->presentAmount($payment->amount_received, $maySeeFreight),
                    'tds_amount' => $this->freightPresentation->presentAmount($payment->tds_amount, $maySeeFreight),
                    'settlement_amount' => $this->freightPresentation->presentAmount($settled, $maySeeFreight),
                    'payment_mode' => $payment->payment_mode,
                    'invoice_show_url' => $payment->brokerInvoice
                        ? route('branch.broker.invoices.show', [$payment->brokerInvoice], absolute: false)
                        : null,
                    'receipt_print_url' => $payment->brokerInvoice
                        ? route('branch.broker.invoices.payments.print', [$payment->broker_invoice_id, $payment->id], absolute: false)
                        : null,
                ];
            })
            ->filter()
            ->sortByDesc('payment_date')
            ->values()
            ->all();

        return Inertia::render('branch/payments/index', [
            'payments' => $rows,
            'permissions' => [
                'can_view' => $canOwnFleetPayments || $canBrokerPayments || $canPartloadPayments,
                'can_view_freight' => $maySeeFreight,
            ],
        ]);
    }

    public function destroy(
        Request $request,
        string $source,
        string $invoice,
        Company $company,
        Branch $branch,
    ): RedirectResponse {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);

        if (! Str::isUuid($invoice)) {
            abort(404);
        }

        if (! in_array($source, [
            CustomerInvoiceSource::OwnFleet->value,
            CustomerInvoiceSource::Broker->value,
            CustomerInvoiceSource::Partload->value,
        ], true)) {
            abort(404);
        }

        $validated = $request->validate([
            'delete_remark' => ['required', 'string', 'max:500'],
        ]);
        $remark = trim($validated['delete_remark']);

        $shared = app(MasterDataVisibilityResolver::class)->isShared($company);

        $model = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->when(! $shared, fn ($query) => $query->where('branch_id', $branch->id))
            ->whereKey($invoice)
            ->whereNull('deleted_at')
            ->first();

        if ($model === null) {
            abort(404);
        }

        if (! $this->invoices->isLatestAcrossModules($company, $branch, $invoice)) {
            throw ValidationException::withMessages([
                'delete_remark' => 'Only the latest unpaid invoice across all modules can be deleted.',
            ]);
        }

        try {
            ($this->brokerInvoices ?? app(BrokerInvoiceService::class))->softDelete($model, $actor, $remark);
        } catch (BrokerAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (BrokerConflictException|BrokerDomainException $e) {
            throw ValidationException::withMessages(['delete_remark' => $e->getMessage()]);
        }

        return redirect()
            ->back(fallback: route('branch.invoices.index', absolute: false))
            ->with('success', 'Invoice deleted.');
    }
}
