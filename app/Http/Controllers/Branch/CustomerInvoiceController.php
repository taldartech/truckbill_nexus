<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Company\CompanyAccessService;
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
use App\Models\BrokerInvoicePayment;
use App\Models\Company;
use App\Models\Party;
use App\Support\Presentation\FreightAmountPresentation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response|JsonResponse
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

        $page = $this->invoices->search($actor, $company, $branch, $filters, $maySeeFreight);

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
            $selected = Party::query()
                ->where('company_id', $company->id)
                ->whereKey((string) $filters['customer_id'])
                ->whereNull('deleted_at')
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
}
