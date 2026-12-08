<?php

namespace App\Domains\CustomerInvoice;

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Company\MasterDataVisibilityResolver;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\CustomerInvoice\Enums\CustomerInvoiceSource;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceAccess;
use App\Domains\OwnFleet\Invoice\Enums\TripInvoicePaymentStatus;
use App\Domains\OwnFleet\Invoice\Enums\TripInvoiceStatus;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoiceLine;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\PartloadInvoice;
use App\Models\TripInvoice;
use App\Models\User;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Money\DecimalMoney;
use App\Support\Presentation\FreightAmountPresentation;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * Read-only consolidation of OwnFleet trip invoices and Broker customer invoices.
 */
final class UnifiedCustomerInvoiceReadFacade
{
    private readonly CompanyCapabilityResolver $capabilities;

    private readonly MasterDataVisibilityResolver $visibility;

    private readonly FtlInvoiceAccess $ftlAccess;

    public function __construct(
        private readonly PermissionAuthorizer $authorizer,
        private readonly FreightAmountPresentation $freightPresentation,
        ?CompanyCapabilityResolver $capabilities = null,
        ?MasterDataVisibilityResolver $visibility = null,
        ?FtlInvoiceAccess $ftlAccess = null,
    ) {
        $this->capabilities = $capabilities ?? app(CompanyCapabilityResolver::class);
        $this->visibility = $visibility ?? app(MasterDataVisibilityResolver::class);
        $this->ftlAccess = $ftlAccess ?? app(FtlInvoiceAccess::class);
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

        $includeTrip = $canTrip && ($sourceFilter === null || $sourceFilter === CustomerInvoiceSource::OwnFleet);
        $includeBroker = $canBroker && ($sourceFilter === null || $sourceFilter === CustomerInvoiceSource::Broker);
        $includePartload = $canPartload && ($sourceFilter === null || $sourceFilter === CustomerInvoiceSource::Partload);

        $deletableTarget = $this->latestDeletableInvoiceTarget($actor, $company, $branch);

        if ($includeTrip && ! $includeBroker && ! $includePartload) {
            return $this->paginateTripInvoices($company, $branch, $filters, $maySeeFreight, $perPage, $page, $deletableTarget);
        }

        if ($includeBroker && ! $includeTrip && ! $includePartload) {
            return $this->paginateBrokerInvoices($company, $branch, $filters, $maySeeFreight, $perPage, $page, $deletableTarget);
        }

        if ($includePartload && ! $includeTrip && ! $includeBroker) {
            return $this->paginatePartloadInvoices($company, $branch, $filters, $maySeeFreight, $perPage, $page, $deletableTarget);
        }

        return $this->paginateUnifiedUnion(
            $company,
            $branch,
            $filters,
            $maySeeFreight,
            $perPage,
            $page,
            $includeTrip,
            $includeBroker,
            $includePartload,
            $deletableTarget,
        );
    }

    public function latestRowAcrossModules(Company $company, Branch $branch): ?stdClass
    {
        $shared = $this->visibility->isShared($company);

        $tripBase = TripInvoice::query()
            ->where('company_id', $company->id)
            ->when(! $shared, fn (Builder $q) => $q->where('branch_id', $branch->id))
            ->whereNull('deleted_at')
            ->select(['id', DB::raw("'".CustomerInvoiceSource::OwnFleet->value."' as source"), 'invoice_date', 'created_at'])
            ->toBase();

        $brokerBase = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->when(! $shared, fn (Builder $q) => $q->where('branch_id', $branch->id))
            ->whereNull('deleted_at')
            ->select(['id', DB::raw("'".CustomerInvoiceSource::Broker->value."' as source"), 'invoice_date', 'created_at'])
            ->toBase();

        $partloadBase = PartloadInvoice::query()
            ->where('company_id', $company->id)
            ->when(! $shared, fn (Builder $q) => $q->where('branch_id', $branch->id))
            ->whereNull('deleted_at')
            ->select(['id', DB::raw("'".CustomerInvoiceSource::Partload->value."' as source"), 'invoice_date', 'created_at'])
            ->toBase();

        $union = $tripBase->unionAll($brokerBase)->unionAll($partloadBase);

        /** @var stdClass|null $top */
        $top = DB::query()
            ->fromSub($union, 'all_active_invoices')
            ->orderByDesc('invoice_date')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        return $top;
    }

    public function isLatestAcrossModules(Company $company, Branch $branch, string $source, string $invoiceId): bool
    {
        $top = $this->latestRowAcrossModules($company, $branch);

        return $top !== null
            && (string) $top->source === $source
            && (string) $top->id === $invoiceId;
    }

    /**
     * Returns the single deletable invoice across Broker, OwnFleet, and Partload only when it is the
     * latest active invoice in scope, is unpaid, and the actor is authorized to delete it.
     *
     * @return array{source: string, id: string}|null
     */
    public function latestDeletableInvoiceTarget(User $actor, Company $company, Branch $branch): ?array
    {
        $top = $this->latestRowAcrossModules($company, $branch);
        if ($top === null) {
            return null;
        }

        $source = (string) $top->source;
        $id = (string) $top->id;

        if ($source === CustomerInvoiceSource::OwnFleet->value) {
            $invoice = TripInvoice::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereKey($id)
                ->whereNull('deleted_at')
                ->first();

            if ($invoice === null
                || $invoice->status !== TripInvoiceStatus::Pending
                || $invoice->payment_status !== TripInvoicePaymentStatus::Pending
                || $invoice->payments()->exists()
                || bccomp(DecimalMoney::normalize($invoice->settlement_total, 2), '0.00', 2) !== 0
                || ! $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_INVOICES)
                || ! $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_DELETE, $company, $branch)
            ) {
                return null;
            }

            return ['source' => $source, 'id' => $id];
        }

        if ($source === CustomerInvoiceSource::Broker->value) {
            $invoice = BrokerInvoice::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereKey($id)
                ->whereNull('deleted_at')
                ->first();

            if ($invoice === null
                || $invoice->status === BrokerInvoiceStatus::Cancelled
                || $invoice->payment_status !== BrokerInvoicePaymentStatus::Unpaid
                || $invoice->payments()->whereNull('deleted_at')->exists()
                || bccomp(DecimalMoney::normalize($invoice->amount_received, 2), '0.00', 2) !== 0
                || bccomp(DecimalMoney::normalize($invoice->customer_tds_amount, 2), '0.00', 2) !== 0
                || ! $this->canActorDeleteBrokerInvoice($actor, $company, $branch, $invoice)
            ) {
                return null;
            }

            return ['source' => $source, 'id' => $id];
        }

        if ($source === CustomerInvoiceSource::Partload->value) {
            $invoice = PartloadInvoice::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereKey($id)
                ->whereNull('deleted_at')
                ->first();

            $hasPermission = (int) $actor->id === (int) $company->owner_user_id
                || $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_DELETE, $company, $branch);

            if ($invoice === null
                || $invoice->status !== 'issued'
                || $invoice->payment_status !== 'unpaid'
                || $invoice->payments()->whereNull('deleted_at')->exists()
                || bccomp(DecimalMoney::normalize($invoice->amount_received, 2), '0.00', 2) !== 0
                || bccomp(DecimalMoney::normalize($invoice->customer_tds_amount, 2), '0.00', 2) !== 0
                || ! $this->capabilities->allowsMutate($company, CompanyCapabilities::PARTLOAD_INVOICES)
                || ! $hasPermission
            ) {
                return null;
            }

            return ['source' => $source, 'id' => $id];
        }

        return null;
    }

    private function canActorDeleteBrokerInvoice(User $actor, Company $company, Branch $branch, BrokerInvoice $invoice): bool
    {
        $receiptIds = BrokerInvoiceLine::query()
            ->where('broker_invoice_id', $invoice->id)
            ->whereNotNull('lorry_receipt_id')
            ->pluck('lorry_receipt_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $required = $receiptIds === []
            ? [LrWorkflowContext::Broker]
            : array_values(LorryReceipt::query()
                ->whereIn('id', $receiptIds)
                ->get(['workflow_context'])
                ->map(static fn (LorryReceipt $receipt): LrWorkflowContext => $receipt->workflow_context)
                ->unique(static fn (LrWorkflowContext $context): string => $context->value)
                ->all());

        if ($required === []) {
            return false;
        }

        $allowed = $this->ftlAccess->cancellableContexts($actor, $company, $branch);
        foreach ($required as $context) {
            if (! in_array($context, $allowed, true)) {
                return false;
            }
        }

        return true;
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
     * @param  array{source: string, id: string}|null  $deletableTarget
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    private function paginateTripInvoices(
        Company $company,
        Branch $branch,
        array $filters,
        bool $maySeeFreight,
        int $perPage,
        int $page,
        ?array $deletableTarget = null,
    ): LengthAwarePaginator {
        $builder = $this->tripInvoiceSearchQuery($company, $branch, $filters)
            ->with(['billingCustomer', 'lines.lorryReceipt'])
            ->orderByDesc('invoice_date')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        /** @var Paginator<int, TripInvoice> $paginator */
        $paginator = $builder->paginate($perPage, ['*'], 'page', $page);

        return $paginator
            ->withPath(request()->url())
            ->appends(request()->query())
            ->through(fn (TripInvoice $invoice): array => $this->mapTripRow($invoice, $maySeeFreight, $deletableTarget));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array{source: string, id: string}|null  $deletableTarget
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    private function paginateBrokerInvoices(
        Company $company,
        Branch $branch,
        array $filters,
        bool $maySeeFreight,
        int $perPage,
        int $page,
        ?array $deletableTarget = null,
    ): LengthAwarePaginator {
        $builder = $this->brokerInvoiceSearchQuery($company, $branch, $filters)
            ->with(['billingCustomer', 'lines.lorryReceipt', 'payments'])
            ->orderByDesc('invoice_date')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        /** @var Paginator<int, BrokerInvoice> $paginator */
        $paginator = $builder->paginate($perPage, ['*'], 'page', $page);

        return $paginator
            ->withPath(request()->url())
            ->appends(request()->query())
            ->through(fn (BrokerInvoice $invoice): array => $this->mapBrokerRow($invoice, $maySeeFreight, $deletableTarget));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array{source: string, id: string}|null  $deletableTarget
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    private function paginatePartloadInvoices(
        Company $company,
        Branch $branch,
        array $filters,
        bool $maySeeFreight,
        int $perPage,
        int $page,
        ?array $deletableTarget = null,
    ): LengthAwarePaginator {
        $builder = $this->partloadInvoiceSearchQuery($company, $branch, $filters)
            ->with(['billingCustomer', 'lines.lorryReceipt'])
            ->orderByDesc('invoice_date')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        /** @var Paginator<int, PartloadInvoice> $paginator */
        $paginator = $builder->paginate($perPage, ['*'], 'page', $page);

        return $paginator
            ->withPath(request()->url())
            ->appends(request()->query())
            ->through(fn (PartloadInvoice $invoice): array => $this->mapPartloadRow($invoice, $maySeeFreight, $deletableTarget));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array{source: string, id: string}|null  $deletableTarget
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    private function paginateUnifiedUnion(
        Company $company,
        Branch $branch,
        array $filters,
        bool $maySeeFreight,
        int $perPage,
        int $page,
        bool $includeTrip = true,
        bool $includeBroker = true,
        bool $includePartload = true,
        ?array $deletableTarget = null,
    ): LengthAwarePaginator {
        $union = $this->unifiedUnionQuery($company, $branch, $filters, $includeTrip, $includeBroker, $includePartload);

        $total = (int) DB::query()->fromSub($union, 'unified_invoices')->count();

        /** @var Collection<int, stdClass> $orderedSlice */
        $orderedSlice = DB::query()
            ->fromSub($union, 'unified_invoices')
            ->orderByDesc('invoice_date')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        $ownFleetValue = CustomerInvoiceSource::OwnFleet->value;
        $brokerValue = CustomerInvoiceSource::Broker->value;
        $partloadValue = CustomerInvoiceSource::Partload->value;

        $tripIds = $orderedSlice
            ->where('source', $ownFleetValue)
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();

        $brokerIds = $orderedSlice
            ->where('source', $brokerValue)
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();

        $partloadIds = $orderedSlice
            ->where('source', $partloadValue)
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();

        $trips = $tripIds === []
            ? collect()
            : TripInvoice::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereIn('id', $tripIds)
                ->with(['billingCustomer', 'lines.lorryReceipt'])
                ->get()
                ->keyBy('id');

        $brokers = $brokerIds === []
            ? collect()
            : BrokerInvoice::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereIn('id', $brokerIds)
                ->with(['billingCustomer', 'lines.lorryReceipt', 'payments'])
                ->get()
                ->keyBy('id');

        $partloads = $partloadIds === []
            ? collect()
            : PartloadInvoice::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereIn('id', $partloadIds)
                ->with(['billingCustomer', 'lines.lorryReceipt'])
                ->get()
                ->keyBy('id');

        $items = $orderedSlice
            ->map(function (stdClass $row) use ($trips, $brokers, $partloads, $maySeeFreight, $ownFleetValue, $partloadValue, $deletableTarget): ?array {
                $id = (string) $row->id;

                if ($row->source === $ownFleetValue) {
                    $invoice = $trips->get($id);

                    return $invoice instanceof TripInvoice
                        ? $this->mapTripRow($invoice, $maySeeFreight, $deletableTarget)
                        : null;
                }

                if ($row->source === $partloadValue) {
                    $invoice = $partloads->get($id);

                    return $invoice instanceof PartloadInvoice
                        ? $this->mapPartloadRow($invoice, $maySeeFreight, $deletableTarget)
                        : null;
                }

                $invoice = $brokers->get($id);

                return $invoice instanceof BrokerInvoice
                    ? $this->mapBrokerRow($invoice, $maySeeFreight, $deletableTarget)
                    : null;
            })
            ->filter()
            ->values();

        /** @var Collection<int, array<string, mixed>> $items */
        return new Paginator(
            $items,
            $total,
            $perPage,
            $page,
            ['path' => request()->url(), 'query' => request()->query()],
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function unifiedUnionQuery(
        Company $company,
        Branch $branch,
        array $filters,
        bool $includeTrip = true,
        bool $includeBroker = true,
        bool $includePartload = true,
    ): QueryBuilder {
        $queries = [];

        if ($includeTrip) {
            $ownFleetSource = CustomerInvoiceSource::OwnFleet->value;
            $queries[] = $this->tripInvoiceSearchQuery($company, $branch, $filters)
                ->select(['id', DB::raw("'{$ownFleetSource}' as source"), 'invoice_date', 'created_at'])
                ->toBase();
        }

        if ($includeBroker) {
            $brokerSource = CustomerInvoiceSource::Broker->value;
            $queries[] = $this->brokerInvoiceSearchQuery($company, $branch, $filters)
                ->select(['id', DB::raw("'{$brokerSource}' as source"), 'invoice_date', 'created_at'])
                ->toBase();
        }

        if ($includePartload) {
            $partloadSource = CustomerInvoiceSource::Partload->value;
            $queries[] = $this->partloadInvoiceSearchQuery($company, $branch, $filters)
                ->select(['id', DB::raw("'{$partloadSource}' as source"), 'invoice_date', 'created_at'])
                ->toBase();
        }

        $base = array_shift($queries);
        foreach ($queries as $q) {
            $base = $base->unionAll($q);
        }

        return $base;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<TripInvoice>
     */
    private function tripInvoiceSearchQuery(Company $company, Branch $branch, array $filters): Builder
    {
        $builder = TripInvoice::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at');

        $this->applyTripInvoiceFilters($builder, $filters);

        return $builder;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<BrokerInvoice>
     */
    private function brokerInvoiceSearchQuery(Company $company, Branch $branch, array $filters): Builder
    {
        $builder = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at');

        $this->applyBrokerInvoiceFilters($builder, $filters);

        return $builder;
    }

    /**
     * @param  Builder<TripInvoice>  $builder
     * @param  array<string, mixed>  $filters
     */
    private function applyTripInvoiceFilters(Builder $builder, array $filters): void
    {
        if (filled($filters['q'] ?? null)) {
            CaseInsensitiveLike::whereContains($builder, 'invoice_number', (string) $filters['q']);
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
     * @param  array{source: string, id: string}|null  $deletableTarget
     * @return array<string, mixed>
     */
    private function mapTripRow(TripInvoice $invoice, bool $maySeeFreight, ?array $deletableTarget = null): array
    {
        $lrNumbers = $invoice->lines
            ->map(fn ($line) => $line->lorryReceipt?->lr_number)
            ->filter()
            ->values()
            ->all();

        $source = CustomerInvoiceSource::OwnFleet->value;
        $canDelete = $deletableTarget !== null
            && $deletableTarget['source'] === $source
            && $deletableTarget['id'] === (string) $invoice->id;

        return [
            'id' => $invoice->id,
            'source' => $source,
            'source_label' => CustomerInvoiceSource::OwnFleet->label(),
            'invoice_number' => $invoice->invoice_number,
            'invoice_date' => $invoice->invoice_date->format('d-m-Y'),
            'billing_customer_name' => $invoice->billingCustomer?->name,
            'billing_customer_party_id' => $invoice->billing_customer_party_id,
            'lr_numbers' => $lrNumbers,
            'invoice_status' => $invoice->status->value,
            'payment_status' => $invoice->payment_status->value,
            'invoice_total' => $this->freightPresentation->presentAmount($invoice->invoice_total, $maySeeFreight),
            'balance_due' => $this->freightPresentation->presentAmount($invoice->balance_due, $maySeeFreight),
            'can_delete' => $canDelete,
            'urls' => [
                'show' => route('branch.trip-invoices.show', [$invoice], absolute: false),
                'destroy' => $canDelete
                    ? route('branch.invoices.destroy', ['source' => $source, 'invoice' => $invoice->id], false)
                    : null,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<PartloadInvoice>
     */
    private function partloadInvoiceSearchQuery(Company $company, Branch $branch, array $filters): Builder
    {
        $builder = PartloadInvoice::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at');

        $this->applyPartloadInvoiceFilters($builder, $filters);

        return $builder;
    }

    /**
     * @param  Builder<PartloadInvoice>  $builder
     * @param  array<string, mixed>  $filters
     */
    private function applyPartloadInvoiceFilters(Builder $builder, array $filters): void
    {
        if (filled($filters['q'] ?? null)) {
            CaseInsensitiveLike::whereContains($builder, 'invoice_number', (string) $filters['q']);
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
     * @param  array{source: string, id: string}|null  $deletableTarget
     * @return array<string, mixed>
     */
    private function mapBrokerRow(BrokerInvoice $invoice, bool $maySeeFreight, ?array $deletableTarget = null): array
    {
        $lrNumbers = $invoice->lines
            ->map(fn ($line) => $line->lorryReceipt?->lr_number)
            ->filter()
            ->values()
            ->all();

        $settledTotal = $invoice->settledTotal();
        $source = CustomerInvoiceSource::Broker->value;
        $canDelete = $deletableTarget !== null
            && $deletableTarget['source'] === $source
            && $deletableTarget['id'] === (string) $invoice->id;

        return [
            'id' => $invoice->id,
            'source' => $source,
            'source_label' => CustomerInvoiceSource::Broker->label(),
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
            'can_delete' => $canDelete,
            'urls' => [
                'show' => route('branch.broker.invoices.show', [$invoice], absolute: false),
                'destroy' => $canDelete
                    ? route('branch.invoices.destroy', ['source' => $source, 'invoice' => $invoice->id], false)
                    : null,
            ],
        ];
    }

    /**
     * @param  array{source: string, id: string}|null  $deletableTarget
     * @return array<string, mixed>
     */
    private function mapPartloadRow(PartloadInvoice $invoice, bool $maySeeFreight, ?array $deletableTarget = null): array
    {
        $lrNumbers = $invoice->lines
            ->map(fn ($line) => $line->lorryReceipt?->lr_number)
            ->filter()
            ->values()
            ->all();

        $source = CustomerInvoiceSource::Partload->value;
        $canDelete = $deletableTarget !== null
            && $deletableTarget['source'] === $source
            && $deletableTarget['id'] === (string) $invoice->id;

        return [
            'id' => $invoice->id,
            'source' => $source,
            'source_label' => CustomerInvoiceSource::Partload->label(),
            'invoice_number' => $invoice->invoice_number,
            'invoice_date' => $invoice->invoice_date->format('d-m-Y'),
            'billing_customer_name' => $invoice->billingCustomer?->name,
            'billing_customer_party_id' => $invoice->billing_customer_party_id,
            'lr_numbers' => $lrNumbers,
            'invoice_status' => $invoice->status,
            'payment_status' => $invoice->payment_status,
            'invoice_total' => $this->freightPresentation->presentAmount($invoice->invoice_total, $maySeeFreight),
            'balance_due' => $this->freightPresentation->presentAmount($invoice->balance_due, $maySeeFreight),
            'can_delete' => $canDelete,
            'urls' => [
                'show' => route('branch.partload.invoices.show', [$invoice], absolute: false),
                'destroy' => $canDelete
                    ? route('branch.invoices.destroy', ['source' => $source, 'invoice' => $invoice->id], false)
                    : null,
            ],
        ];
    }
}
