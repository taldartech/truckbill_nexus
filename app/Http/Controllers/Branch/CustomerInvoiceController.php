<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Broker\Exceptions\BrokerAuthorizationException;
use App\Domains\Broker\Exceptions\BrokerConflictException;
use App\Domains\Broker\Exceptions\BrokerDomainException;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Company\CompanyAccessService;
use App\Domains\CustomerInvoice\Enums\CustomerInvoiceSource;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceAccess;
use App\Domains\CustomerInvoice\UnifiedCustomerInvoiceReadFacade;
use App\Domains\OwnFleet\Invoice\Exceptions\TripInvoiceAuthorizationException;
use App\Domains\OwnFleet\Invoice\Exceptions\TripInvoiceConflictException;
use App\Domains\OwnFleet\Invoice\Exceptions\TripInvoiceDomainException;
use App\Domains\OwnFleet\Invoice\TripInvoiceService;
use App\Domains\Partload\Exceptions\PartloadAuthorizationException;
use App\Domains\Partload\Exceptions\PartloadConflictException;
use App\Domains\Partload\Exceptions\PartloadDomainException;
use App\Domains\Partload\Invoice\PartloadInvoiceService;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Tax\CustomerTaxInvoicePresentation;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\PartloadInvoice;
use App\Models\Party;
use App\Models\TripInvoice;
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
        private readonly ?TripInvoiceService $tripInvoices = null,
        private readonly ?BrokerInvoiceService $brokerInvoices = null,
        private readonly ?PartloadInvoiceService $partloadInvoices = null,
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
                'create_partload' => $canCreatePartload ? route('branch.partload.invoices.create', absolute: false) : null,
                'create_custom' => $canCreateBroker
                    ? route('branch.broker.custom-invoices.create', absolute: false)
                    : null,
                'parties_options' => route('branch.parties.options', absolute: false),
            ],
            'sampleBanner' => $this->taxInvoicePresentation->workspaceNotice($company, $branch),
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

        $validated = $request->validate([
            'delete_remark' => ['required', 'string', 'max:500'],
        ]);
        $remark = trim($validated['delete_remark']);

        $model = match ($source) {
            CustomerInvoiceSource::OwnFleet->value => TripInvoice::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereKey($invoice)
                ->whereNull('deleted_at')
                ->first(),
            CustomerInvoiceSource::Broker->value => BrokerInvoice::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereKey($invoice)
                ->whereNull('deleted_at')
                ->first(),
            CustomerInvoiceSource::Partload->value => PartloadInvoice::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereKey($invoice)
                ->whereNull('deleted_at')
                ->first(),
            default => null,
        };

        if ($model === null) {
            abort(404);
        }

        if (! $this->invoices->isLatestAcrossModules($company, $branch, $source, $invoice)) {
            throw ValidationException::withMessages([
                'delete_remark' => 'Only the latest unpaid invoice across all modules can be deleted.',
            ]);
        }

        try {
            if ($model instanceof TripInvoice) {
                ($this->tripInvoices ?? app(TripInvoiceService::class))->softDelete($model, $actor, $remark);
            } elseif ($model instanceof BrokerInvoice) {
                ($this->brokerInvoices ?? app(BrokerInvoiceService::class))->softDelete($model, $actor, $remark);
            } elseif ($model instanceof PartloadInvoice) {
                ($this->partloadInvoices ?? app(PartloadInvoiceService::class))->softDelete($model, $actor, $remark);
            }
        } catch (TripInvoiceAuthorizationException|BrokerAuthorizationException|PartloadAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (
            TripInvoiceConflictException
            |TripInvoiceDomainException
            |BrokerConflictException
            |BrokerDomainException
            |PartloadConflictException
            |PartloadDomainException $e
        ) {
            throw ValidationException::withMessages(['delete_remark' => $e->getMessage()]);
        }

        return redirect()
            ->back(fallback: route('branch.invoices.index', absolute: false))
            ->with('success', 'Invoice deleted.');
    }
}
