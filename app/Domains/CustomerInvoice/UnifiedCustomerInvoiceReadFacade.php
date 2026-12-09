<?php

namespace App\Domains\CustomerInvoice;

use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\CustomerInvoice\Enums\CustomerInvoiceSource;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\User;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Presentation\FreightAmountPresentation;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Validation\ValidationException;

/**
 * Unified customer invoice read facade over `broker_invoices` across OwnFleet, Broker, and Partload.
 */
final class UnifiedCustomerInvoiceReadFacade
{
    private readonly CompanyCapabilityResolver $capabilities;

    public function __construct(
        private readonly PermissionAuthorizer $authorizer,
        private readonly FreightAmountPresentation $freightPresentation,
        ?CompanyCapabilityResolver $capabilities = null,
    ) {
        $this->capabilities = $capabilities ?? app(CompanyCapabilityResolver::class);
    }

    public function canViewOwnFleet(User $actor, Company $company, Branch $branch): bool
    {
        return $this->capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_VIEW, $company, $branch);
    }

    public function canViewBroker(User $actor, Company $company, Branch $branch): bool
    {
        return $this->capabilities->allowsRead($company, CompanyCapabilities::BROKER_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_INVOICE_VIEW, $company, $branch);
    }

    public function canViewPartload(User $actor, Company $company, Branch $branch): bool
    {
        return $this->capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_VIEW, $company, $branch);
    }

    public function canCreateOwnFleet(User $actor, Company $company, Branch $branch): bool
    {
        return $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_CREATE, $company, $branch);
    }

    public function canCreateBroker(User $actor, Company $company, Branch $branch): bool
    {
        return $this->capabilities->allowsMutate($company, CompanyCapabilities::BROKER_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_INVOICE_CREATE, $company, $branch);
    }

    public function canCreatePartload(User $actor, Company $company, Branch $branch): bool
    {
        return $this->capabilities->allowsMutate($company, CompanyCapabilities::PARTLOAD_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_CREATE, $company, $branch);
    }

    /**
     * @param  array{
     *     q?: string|null,
     *     customer_id?: string|null,
     *     source?: string|null,
     *     payment_status?: string|null,
     *     invoice_status?: string|null,
     *     page?: int,
     *     per_page?: int
     * }  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function search(
        User $actor,
        Company $company,
        Branch $branch,
        array $filters,
        bool $maySeeFreight,
    ): LengthAwarePaginator {
        $canTrip = $this->canViewOwnFleet($actor, $company, $branch);
        $canBroker = $this->canViewBroker($actor, $company, $branch);
        $canPartload = $this->canViewPartload($actor, $company, $branch);

        if (! $canTrip && ! $canBroker && ! $canPartload) {
            abort(403, 'Not authorized to view customer invoices.');
        }

        $sourceFilter = filled($filters['source'] ?? null)
            ? CustomerInvoiceSource::tryFrom((string) $filters['source'])
            : null;

        if ($sourceFilter === CustomerInvoiceSource::OwnFleet && ! $canTrip) {
            throw ValidationException::withMessages(['source' => 'Not authorized for Own Fleet invoices.']);
        }

        if ($sourceFilter === CustomerInvoiceSource::Broker && ! $canBroker) {
            throw ValidationException::withMessages(['source' => 'Not authorized for Broker invoices.']);
        }

        if ($sourceFilter === CustomerInvoiceSource::Partload && ! $canPartload) {
            throw ValidationException::withMessages(['source' => 'Not authorized for Partload invoices.']);
        }

        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 15)));
        $page = max(1, (int) ($filters['page'] ?? 1));

        $brokerContexts = $this->brokerWorkflowContextsFor($canTrip, $canBroker, $canPartload, $sourceFilter);
        $includeCustomBroker = $canBroker && ($sourceFilter === null || $sourceFilter === CustomerInvoiceSource::Broker);

        if ($brokerContexts === [] && ! $includeCustomBroker) {
            return new Paginator([], 0, $perPage, $page, ['path' => request()->url(), 'query' => request()->query()]);
        }

        /** @var Paginator<int, BrokerInvoice> $paginator */
        $paginator = $this->brokerInvoiceSearchQuery($company, $branch, $filters, $brokerContexts, $includeCustomBroker)
            ->with(['billingCustomer', 'lines.lorryReceipt', 'payments'])
            ->orderByDesc('invoice_date')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        return $paginator
            ->withPath(request()->url())
            ->appends(request()->query())
            ->through(fn (BrokerInvoice $invoice): array => $this->mapBrokerRow($invoice, $maySeeFreight));
    }

    /**
     * @param  list<string>  $lorryReceiptIds
     */
    public function resolveSingleSource(Company $company, Branch $branch, array $lorryReceiptIds): CustomerInvoiceSource
    {
        if ($lorryReceiptIds === []) {
            throw ValidationException::withMessages([
                'lorry_receipt_ids' => 'Select at least one lorry receipt.',
            ]);
        }

        $receipts = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereIn('id', $lorryReceiptIds)
            ->whereNull('deleted_at')
            ->get(['id', 'workflow_context']);

        if ($receipts->count() !== count($lorryReceiptIds)) {
            throw ValidationException::withMessages([
                'lorry_receipt_ids' => 'One or more lorry receipts are invalid for this branch.',
            ]);
        }

        $sources = $receipts
            ->map(function (LorryReceipt $receipt): CustomerInvoiceSource {
                return match ($receipt->workflow_context) {
                    LrWorkflowContext::OwnFleet => CustomerInvoiceSource::OwnFleet,
                    LrWorkflowContext::Broker => CustomerInvoiceSource::Broker,
                    LrWorkflowContext::Partload => CustomerInvoiceSource::Partload,
                };
            })
            ->unique(fn (CustomerInvoiceSource $source): string => $source->value);

        if ($sources->count() > 1) {
            throw ValidationException::withMessages([
                'lorry_receipt_ids' => 'Cannot combine Own Fleet, Broker, and Partload lorry receipts on one customer invoice.',
            ]);
        }

        return $sources->first();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $brokerContexts
     * @return Builder<BrokerInvoice>
     */
    private function brokerInvoiceSearchQuery(
        Company $company,
        Branch $branch,
        array $filters,
        ?array $brokerContexts = null,
        bool $includeCustomBroker = true,
    ): Builder {
        $builder = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at');

        if ($brokerContexts !== null) {
            $builder->where(function (Builder $scope) use ($brokerContexts, $includeCustomBroker): void {
                if ($brokerContexts !== []) {
                    $scope->whereHas('lines.lorryReceipt', function (Builder $lr) use ($brokerContexts): void {
                        $lr->whereIn('workflow_context', $brokerContexts);
                    });
                }
                if ($includeCustomBroker) {
                    $scope->orWhereDoesntHave('lines', fn (Builder $line) => $line->whereNotNull('lorry_receipt_id'));
                }
            });
        }

        $this->applyBrokerInvoiceFilters($builder, $filters);

        return $builder;
    }

    /**
     * @return list<string>
     */
    private function brokerWorkflowContextsFor(
        bool $canTrip,
        bool $canBroker,
        bool $canPartload,
        ?CustomerInvoiceSource $sourceFilter,
    ): array {
        if ($sourceFilter === CustomerInvoiceSource::OwnFleet) {
            return $canTrip ? [LrWorkflowContext::OwnFleet->value] : [];
        }
        if ($sourceFilter === CustomerInvoiceSource::Broker) {
            return $canBroker ? [LrWorkflowContext::Broker->value] : [];
        }
        if ($sourceFilter === CustomerInvoiceSource::Partload) {
            return $canPartload ? [LrWorkflowContext::Partload->value] : [];
        }

        $contexts = [];
        if ($canTrip) {
            $contexts[] = LrWorkflowContext::OwnFleet->value;
        }
        if ($canBroker) {
            $contexts[] = LrWorkflowContext::Broker->value;
        }
        if ($canPartload) {
            $contexts[] = LrWorkflowContext::Partload->value;
        }

        return $contexts;
    }

    /**
     * @param  Builder<BrokerInvoice>  $builder
     * @param  array<string, mixed>  $filters
     */
    private function applyBrokerInvoiceFilters(Builder $builder, array $filters): void
    {
        if (filled($filters['q'] ?? null)) {
            CaseInsensitiveLike::whereAnyContains($builder, ['invoice_number', 'manual_invoice_number'], (string) $filters['q']);
        }

        if (filled($filters['customer_id'] ?? null)) {
            $builder->where('billing_customer_party_id', (string) $filters['customer_id']);
        }

        if (filled($filters['payment_status'] ?? null)) {
            $builder->where('payment_status', (string) $filters['payment_status']);
        }

        if (filled($filters['invoice_status'] ?? null)) {
            $builder->where('status', (string) $filters['invoice_status']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function mapBrokerRow(BrokerInvoice $invoice, bool $maySeeFreight): array
    {
        $lrNumbers = $invoice->lines
            ->map(fn ($line) => $line->lorryReceipt?->lr_number)
            ->filter()
            ->values()
            ->all();

        $contexts = $invoice->lines
            ->map(fn ($line) => $line->lorryReceipt?->workflow_context)
            ->filter()
            ->unique(fn (LrWorkflowContext $c): string => $c->value)
            ->values();

        $sourceLabel = match (true) {
            $contexts->count() === 1 && $contexts->first() === LrWorkflowContext::Partload => CustomerInvoiceSource::Partload->label(),
            $contexts->count() === 1 && $contexts->first() === LrWorkflowContext::OwnFleet => CustomerInvoiceSource::OwnFleet->label(),
            default => CustomerInvoiceSource::Broker->label(),
        };

        $settledTotal = $invoice->settledTotal();

        return [
            'id' => $invoice->id,
            'source' => CustomerInvoiceSource::Broker->value,
            'source_label' => $sourceLabel,
            'invoice_number' => $invoice->invoice_number,
            'manual_invoice_number' => $invoice->manual_invoice_number,
            'invoice_date' => $invoice->invoice_date?->format('d-m-Y'),
            'due_date' => $invoice->effectiveDueDate()?->format('d-m-Y'),
            'billing_customer_name' => $invoice->billingCustomer?->name,
            'billing_customer_party_id' => $invoice->billing_customer_party_id,
            'lr_numbers' => $lrNumbers,
            'invoice_status' => $invoice->status->value,
            'payment_status' => $invoice->payment_status->value,
            'invoice_total' => $this->freightPresentation->presentAmount($invoice->invoice_total, $maySeeFreight),
            'paid_amount' => $this->freightPresentation->presentAmount($settledTotal, $maySeeFreight),
            'balance_due' => $this->freightPresentation->presentAmount($invoice->balance_due, $maySeeFreight),
            'urls' => [
                'show' => route('branch.broker.invoices.show', [$invoice], absolute: false),
            ],
        ];
    }
}
