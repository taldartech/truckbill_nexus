<?php

namespace App\Domains\CustomerInvoice;

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Company\MasterDataVisibilityResolver;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\CustomerInvoice\Enums\CustomerInvoiceSource;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceAccess;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoiceLine;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\User;
use App\Support\Audit\ArchivedAuditLookup;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Money\DecimalMoney;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * Unified customer invoice read facade over `broker_invoices` across OwnFleet, Broker, and Partload.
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
        return $this->runSearch($actor, $company, $branch, $filters, $maySeeFreight, archived: false);
    }

    /**
     * Search soft-deleted (archived) customer invoices across permitted sources.
     *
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
    public function searchArchived(
        User $actor,
        Company $company,
        Branch $branch,
        array $filters,
        bool $maySeeFreight,
    ): LengthAwarePaginator {
        return $this->runSearch($actor, $company, $branch, $filters, $maySeeFreight, archived: true);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    private function runSearch(
        User $actor,
        Company $company,
        Branch $branch,
        array $filters,
        bool $maySeeFreight,
        bool $archived,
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

        $deletableTarget = $archived
            ? null
            : $this->latestDeletableInvoiceTarget($actor, $company, $branch);

        if ($brokerContexts === [] && ! $includeCustomBroker) {
            return new Paginator([], 0, $perPage, $page, ['path' => request()->url(), 'query' => request()->query()]);
        }

        $builder = $this->brokerInvoiceSearchQuery($company, $branch, $filters, $brokerContexts, $includeCustomBroker, $archived)
            ->with([
                'billingCustomer',
                'lines.lorryReceipt' => static function ($query) use ($archived): void {
                    if ($archived) {
                        $query->withTrashed();
                    }
                },
                'payments',
            ]);

        if ($archived) {
            $builder->orderByDesc('deleted_at');
        }

        /** @var Paginator<int, BrokerInvoice> $paginator */
        $paginator = $builder
            ->orderByDesc('invoice_date')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $auditMeta = $archived
            ? app(ArchivedAuditLookup::class)->forDeletedSubjects($company->id, [
                BrokerInvoice::class => array_values($paginator->getCollection()->pluck('id')->map(fn (mixed $id): string => (string) $id)->all()),
            ])
            : [];
        $timezone = CompanyBusinessClock::timezone($company);

        return $paginator
            ->withPath(request()->url())
            ->appends(request()->query())
            ->through(fn (BrokerInvoice $invoice): array => $this->mapBrokerRow($invoice, $maySeeFreight, $deletableTarget, $archived, $auditMeta, $timezone));
    }

    public function latestRowAcrossModules(Company $company, Branch $branch): ?stdClass
    {
        $shared = $this->visibility->isShared($company);

        /** @var stdClass|null $top */
        $top = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->when(! $shared, fn (Builder $q) => $q->where('branch_id', $branch->id))
            ->whereNull('deleted_at')
            ->orderByDesc('invoice_date')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->select(['id', DB::raw("'".CustomerInvoiceSource::Broker->value."' as source"), 'invoice_date', 'created_at'])
            ->toBase()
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
     * @param  list<string>|null  $brokerContexts
     * @return Builder<BrokerInvoice>
     */
    private function brokerInvoiceSearchQuery(
        Company $company,
        Branch $branch,
        array $filters,
        ?array $brokerContexts = null,
        bool $includeCustomBroker = true,
        bool $archived = false,
    ): Builder {
        $builder = ($archived ? BrokerInvoice::onlyTrashed() : BrokerInvoice::query()->whereNull('deleted_at'))
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id);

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
     * @param  array{source: string, id: string}|null  $deletableTarget
     * @param  array<string, array{deleted_by_name: string|null, remark: string|null, audited_at: mixed}>  $auditMeta
     * @return array<string, mixed>
     */
    private function mapBrokerRow(
        BrokerInvoice $invoice,
        bool $maySeeFreight,
        ?array $deletableTarget = null,
        bool $archived = false,
        array $auditMeta = [],
        ?string $timezone = null,
    ): array {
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
        $source = CustomerInvoiceSource::Broker->value;
        $canDelete = ! $archived
            && $deletableTarget !== null
            && $deletableTarget['source'] === $source
            && $deletableTarget['id'] === (string) $invoice->id;

        $row = [
            'id' => $invoice->id,
            'source' => $source,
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
            'can_delete' => $canDelete,
            'urls' => [
                'show' => $archived
                    ? route('branch.broker.invoices.archived.show', [$invoice->id], absolute: false)
                    : route('branch.broker.invoices.show', [$invoice], absolute: false),
                'destroy' => $canDelete
                    ? route('branch.invoices.destroy', ['source' => $source, 'invoice' => $invoice->id], false)
                    : null,
            ],
        ];

        return $archived
            ? array_merge($row, $this->archivedMetadata(BrokerInvoice::class, $invoice->id, $invoice->deleted_at, $auditMeta, $timezone))
            : $row;
    }

    /**
     * @param  array<string, array{deleted_by_name: string|null, remark: string|null, audited_at: mixed}>  $auditMeta
     * @return array{deleted_at: string|null, deleted_by_name: string|null, deletion_reason: string|null}
     */
    private function archivedMetadata(
        string $subjectType,
        string $id,
        mixed $deletedAt,
        array $auditMeta,
        ?string $timezone,
    ): array {
        $entry = $auditMeta[$subjectType.':'.$id] ?? null;

        return [
            'deleted_at' => $deletedAt !== null
                ? ($timezone !== null ? $deletedAt->timezone($timezone)->format('d-m-Y H:i') : $deletedAt->format('d-m-Y H:i'))
                : null,
            'deleted_by_name' => $entry['deleted_by_name'] ?? null,
            'deletion_reason' => $entry['remark'] ?? null,
        ];
    }
}
