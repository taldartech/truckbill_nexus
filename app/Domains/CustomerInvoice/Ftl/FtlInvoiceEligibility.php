<?php

declare(strict_types=1);

namespace App\Domains\CustomerInvoice\Ftl;

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Enums\LorryHireStatus;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\CustomerInvoice\Ftl\Exceptions\FtlInvoiceConflictException;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Models\Branch;
use App\Models\BrokerInvoiceLine;
use App\Models\Company;
use App\Models\LorryReceipt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Which FTL Bilties a Billing Customer can be invoiced for (Rules §10 / §11, PO unified FTL invoice).
 *
 * Eligible: Broker or OwnFleet Bilty of this Branch, Delivered, billed to the customer, on no active
 * customer invoice (FTL or legacy OwnFleet trip invoice), Broker with an active Lorry Hire and OwnFleet
 * with a completed Trip. Memo / POD is not required. Partload Bilties are never eligible.
 */
final class FtlInvoiceEligibility
{
    /** Relations needed to group, present and price eligible Bilties. */
    public const PRESENTATION_RELATIONS = [
        'delivery',
        'lorryHire',
        'vehicle',
        'fromStation',
        'toStation',
        'goodsRows.goodsType',
    ];

    /**
     * @param  list<LrWorkflowContext>  $contexts
     * @return Collection<int, LorryReceipt>
     */
    public function eligibleReceipts(
        Company $company,
        Branch $branch,
        string $billingCustomerId,
        array $contexts,
        ?string $invoiceId = null,
    ): Collection {
        return $this->query($company, $branch, $billingCustomerId, $contexts, $invoiceId)
            ->with(self::PRESENTATION_RELATIONS)
            ->orderBy('lr_date')
            ->orderBy('lr_number')
            ->get();
    }

    /**
     * The selected Bilties, all of which must be eligible. With `$lockForUpdate` (inside a
     * transaction) the rows are locked (SELECT … FOR UPDATE) before eligibility is re-checked,
     * so two concurrent invoices can never claim the same Bilty.
     *
     * @param  list<string>  $lorryReceiptIds
     * @param  list<LrWorkflowContext>  $contexts
     * @return Collection<int, LorryReceipt>
     */
    public function selectedReceipts(
        Company $company,
        Branch $branch,
        string $billingCustomerId,
        array $lorryReceiptIds,
        array $contexts,
        ?string $invoiceId = null,
        bool $lockForUpdate = false,
    ): Collection {
        $ids = array_values(array_unique($lorryReceiptIds));
        sort($ids);

        if ($lockForUpdate) {
            LorryReceipt::query()
                ->where('company_id', $company->id)
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);
        }

        $eligible = $this->query($company, $branch, $billingCustomerId, $contexts, $invoiceId)
            ->whereIn('id', $ids)
            ->with(self::PRESENTATION_RELATIONS)
            ->orderBy('lr_date')
            ->orderBy('lr_number')
            ->get();

        if ($eligible->count() !== count($ids)) {
            $ineligible = LorryReceipt::query()
                ->where('company_id', $company->id)
                ->whereIn('id', array_diff($ids, $eligible->modelKeys()))
                ->orderBy('lr_number')
                ->pluck('lr_number')
                ->all();

            throw new FtlInvoiceConflictException(
                $ineligible === []
                    ? 'One or more selected Bilties are no longer eligible for this invoice.'
                    : 'These Bilties are no longer eligible for this invoice: '.implode(', ', $ineligible).'. They may already be invoiced or changed by another user.',
            );
        }

        return $eligible;
    }

    /**
     * @param  list<LrWorkflowContext>  $contexts
     * @return Builder<LorryReceipt>
     */
    private function query(
        Company $company,
        Branch $branch,
        string $billingCustomerId,
        array $contexts,
        ?string $invoiceId,
    ): Builder {
        $currentInvoiceLrIds = $invoiceId === null
            ? []
            : BrokerInvoiceLine::query()
                ->where('company_id', $company->id)
                ->where('broker_invoice_id', $invoiceId)
                ->whereNull('deleted_at')
                ->whereNotNull('lorry_receipt_id')
                ->pluck('lorry_receipt_id')
                ->all();

        return LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('billing_customer_party_id', $billingCustomerId)
            ->whereIn('workflow_context', array_map(static fn (LrWorkflowContext $c): string => $c->value, $contexts))
            ->whereNull('deleted_at')
            ->whereNotNull('delivered_at')
            ->where(function (Builder $status) use ($currentInvoiceLrIds): void {
                $status->where('status', LrStatus::Delivered->value);
                if ($currentInvoiceLrIds !== []) {
                    $status->orWhere(function (Builder $own) use ($currentInvoiceLrIds): void {
                        $own->whereIn('id', $currentInvoiceLrIds)->where('status', LrStatus::Invoiced->value);
                    });
                }
            })
            ->whereDoesntHave('brokerInvoiceLines', function (Builder $line) use ($invoiceId): void {
                $line->whereNull('deleted_at')
                    ->whereHas('brokerInvoice', function (Builder $invoice) use ($invoiceId): void {
                        $invoice->whereNull('deleted_at')
                            ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value)
                            ->when($invoiceId !== null, fn (Builder $q) => $q->whereKeyNot($invoiceId));
                    });
            })
            ->where(function (Builder $workflow): void {
                $workflow
                    ->where(function (Builder $broker): void {
                        $broker->where('workflow_context', LrWorkflowContext::Broker->value)
                            ->whereHas('lorryHire', function (Builder $hire): void {
                                $hire->whereNull('deleted_at')
                                    ->where('status', '!=', LorryHireStatus::Cancelled->value);
                            });
                    })
                    ->orWhere(function (Builder $ownFleet): void {
                        $ownFleet->where('workflow_context', LrWorkflowContext::OwnFleet->value)
                            ->where(function (Builder $trip): void {
                                $completed = fn (Builder $q) => $q->whereNull('deleted_at')
                                    ->where('status', TripStatus::Completed->value);
                                $trip->whereHas('linkedTrip', $completed)->orWhereHas('trip', $completed);
                            });
                    })
                    ->orWhere('workflow_context', LrWorkflowContext::Partload->value);
            });
    }
}
