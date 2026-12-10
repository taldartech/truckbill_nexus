<?php

declare(strict_types=1);

namespace App\Domains\CustomerInvoice;

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Exceptions\BrokerAuthorizationException;
use App\Domains\Broker\Exceptions\BrokerConflictException;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Company\MasterDataVisibilityResolver;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\CustomerInvoice\Enums\CustomerInvoiceSource;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceAccess;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoiceLine;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\User;
use App\Support\Money\DecimalMoney;
use Illuminate\Database\Eloquent\Builder;

/**
 * Single authoritative latest-unpaid invoice deletion eligibility for unified customer invoices.
 *
 * Scope follows company data visibility (shared company-wide vs branch-restricted).
 * Ordering matches the unified invoice register: invoice_date, created_at, id (descending).
 * Mutation permission is evaluated separately from visibility scope.
 */
final class CustomerInvoiceDeletionEligibility
{
    public function __construct(
        private readonly MasterDataVisibilityResolver $visibility = new MasterDataVisibilityResolver,
        private readonly ?FtlInvoiceAccess $ftlAccess = null,
    ) {}

    private function ftlAccess(): FtlInvoiceAccess
    {
        return $this->ftlAccess ?? app(FtlInvoiceAccess::class);
    }

    /**
     * @return Builder<BrokerInvoice>
     */
    public function scopedActiveQuery(Company $company, Branch $contextBranch): Builder
    {
        return BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->when(
                ! $this->visibility->isShared($company),
                fn (Builder $query): Builder => $query->where('branch_id', $contextBranch->id),
            );
    }

    public function latestActiveInvoice(Company $company, Branch $contextBranch, bool $lockForUpdate = false): ?BrokerInvoice
    {
        $query = $this->scopedActiveQuery($company, $contextBranch)
            ->orderByDesc('invoice_date')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function isLatestActiveInvoice(BrokerInvoice $invoice, Company $company, Branch $contextBranch, bool $lockForUpdate = false): bool
    {
        $latest = $this->latestActiveInvoice($company, $contextBranch, $lockForUpdate);

        return $latest !== null && (string) $latest->id === (string) $invoice->id;
    }

    public function isFinanciallyDeletable(BrokerInvoice $invoice): bool
    {
        if ($invoice->status === BrokerInvoiceStatus::Cancelled) {
            return false;
        }

        if ($invoice->payment_status !== BrokerInvoicePaymentStatus::Unpaid) {
            return false;
        }

        if ($invoice->payments()->whereNull('deleted_at')->exists()) {
            return false;
        }

        if (bccomp(DecimalMoney::normalize($invoice->amount_received, 2), '0.00', 2) !== 0) {
            return false;
        }

        if (bccomp(DecimalMoney::normalize($invoice->customer_tds_amount, 2), '0.00', 2) !== 0) {
            return false;
        }

        return true;
    }

    public function actorMayDelete(User $actor, Company $company, Branch $contextBranch, BrokerInvoice $invoice): bool
    {
        $permissionBranch = Branch::query()->find($invoice->branch_id) ?? $contextBranch;

        $receiptIds = BrokerInvoiceLine::query()
            ->where('broker_invoice_id', $invoice->id)
            ->whereNotNull('lorry_receipt_id')
            ->whereNull('deleted_at')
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

        $allowed = $this->ftlAccess()->cancellableContexts($actor, $company, $permissionBranch);
        foreach ($required as $context) {
            if (! in_array($context, $allowed, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{source: string, id: string, branch_id: string}|null
     */
    public function latestDeletableTarget(User $actor, Company $company, Branch $contextBranch): ?array
    {
        $latest = $this->latestActiveInvoice($company, $contextBranch);
        if ($latest === null) {
            return null;
        }

        if (! $this->isFinanciallyDeletable($latest)) {
            return null;
        }

        if (! $this->actorMayDelete($actor, $company, $contextBranch, $latest)) {
            return null;
        }

        return [
            'source' => $this->displaySource($latest)->value,
            'id' => (string) $latest->id,
            'branch_id' => (string) $latest->branch_id,
        ];
    }

    public function assertDeletableInTransaction(
        BrokerInvoice $locked,
        User $actor,
        Company $company,
        Branch $contextBranch,
    ): void {
        if (! $this->isFinanciallyDeletable($locked)) {
            throw new BrokerConflictException('Invoices with payments cannot be deleted.');
        }

        if (! $this->isLatestActiveInvoice($locked, $company, $contextBranch, lockForUpdate: true)) {
            throw new BrokerConflictException('Only the latest eligible invoice in scope can be deleted.');
        }

        if (! $this->actorMayDelete($actor, $company, $contextBranch, $locked)) {
            throw new BrokerAuthorizationException('Not authorized to delete this invoice.');
        }
    }

    public function displaySource(BrokerInvoice $invoice): CustomerInvoiceSource
    {
        $contexts = BrokerInvoiceLine::query()
            ->where('broker_invoice_id', $invoice->id)
            ->whereNotNull('lorry_receipt_id')
            ->whereNull('deleted_at')
            ->with('lorryReceipt:id,workflow_context')
            ->get()
            ->map(static fn (BrokerInvoiceLine $line): ?LrWorkflowContext => $line->lorryReceipt?->workflow_context)
            ->filter()
            ->unique(static fn (LrWorkflowContext $context): string => $context->value)
            ->values();

        if ($contexts->count() === 1) {
            return match ($contexts->first()) {
                LrWorkflowContext::OwnFleet => CustomerInvoiceSource::OwnFleet,
                LrWorkflowContext::Partload => CustomerInvoiceSource::Partload,
                default => CustomerInvoiceSource::Broker,
            };
        }

        return CustomerInvoiceSource::Broker;
    }
}
