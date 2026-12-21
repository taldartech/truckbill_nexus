<?php

namespace App\Domains\Broker\LorryHire;

use App\Domains\Broker\Enums\BookBalanceEntryType;
use App\Domains\Broker\Enums\BrokerAdjustmentType;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\LinkedBilty\LinkedBiltyGroupLookup;
use App\Domains\Broker\Voucher\TransporterBookBalanceService;
use App\Domains\Consignment\Enums\FreightRateSemantics;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Freight\FreightCalculator;
use App\Models\BrokerAdjustment;
use App\Models\LorryHire;
use App\Models\LorryHireCustomAmount;
use App\Models\LorryHireGoodsLine;
use App\Models\TransporterBookBalanceEntry;
use App\Models\TransporterVoucher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Decimal-safe Lorry Hire payable / outstanding formulas (Rules §11).
 */
final class LorryHireCalculationService
{
    public function __construct(
        private readonly FreightCalculator $freightCalculator = new FreightCalculator,
        private readonly LinkedBiltyGroupLookup $linkedGroups = new LinkedBiltyGroupLookup,
    ) {}

    /**
     * Server-authoritative goods-line freight (client totals ignored).
     *
     * @param  array{
     *     rate_type: FreightRateType|string,
     *     rate: string|float|int,
     *     package_count?: string|float|int|null,
     *     actual_weight?: string|float|int|null,
     *     charged_weight?: string|float|int|null,
     *     is_fixed_amount?: bool,
     *     rate_semantics?: FreightRateSemantics|string|null
     * }  $line
     * @return numeric-string
     */
    public function goodsLineFreight(array $line): string
    {
        $rateType = $line['rate_type'] instanceof FreightRateType
            ? $line['rate_type']
            : FreightRateType::from((string) $line['rate_type']);

        $semantics = $this->resolveSemantics($line['rate_semantics'] ?? null);

        if (($line['is_fixed_amount'] ?? false) === true || $rateType === FreightRateType::FixedAmount) {
            return $this->money($this->freightCalculator->compute(
                FreightRateType::FixedAmount,
                $this->money($line['rate']),
                semantics: $semantics,
            ));
        }

        $packageCount = $line['package_count'] ?? null;
        if ($packageCount !== null && $packageCount !== '') {
            $packageCount = $this->nullableDecimal($packageCount, 0);
        }

        return $this->money($this->freightCalculator->compute(
            $rateType,
            $this->money($line['rate'], 4),
            packageCount: is_string($packageCount) ? $packageCount : null,
            actualWeight: $this->nullableDecimal($line['actual_weight'] ?? null, 3),
            chargedWeight: $this->nullableDecimal($line['charged_weight'] ?? null, 3),
            semantics: $semantics,
        ));
    }

    private function resolveSemantics(FreightRateSemantics|string|null $value): FreightRateSemantics
    {
        if ($value instanceof FreightRateSemantics) {
            return $value;
        }

        if (is_string($value) && $value !== '') {
            return FreightRateSemantics::tryFrom($value) ?? FreightRateSemantics::forNewRows();
        }

        return FreightRateSemantics::forNewRows();
    }

    /**
     * Recompute variable-rate line freight after hire-level unloading weight (TDS basis unchanged).
     *
     * @return numeric-string
     */
    public function recalculateFreightForUnloading(LorryHire $hire, string $unloadingWeight): string
    {
        $hire->loadMissing(['goodsLines.lrGoodsRow']);

        $unloading = $this->decimal($unloadingWeight, 3);
        $freightTotal = '0.00';

        foreach ($hire->goodsLines as $line) {
            if ($line->is_fixed_amount || $line->rate_type === FreightRateType::FixedAmount) {
                $freightTotal = bcadd($freightTotal, $this->money($line->freight_amount), 2);

                continue;
            }

            $freight = $this->lineFreightAfterUnloading([
                'rate_type' => $line->rate_type,
                'rate' => $line->rate,
                'loading_weight' => $line->loading_weight,
                'package_count' => $line->lrGoodsRow?->package_count,
                'rate_semantics' => $line->rate_semantics
                    ?? ($line->lrGoodsRow !== null ? $line->lrGoodsRow->rate_semantics : null)
                    ?? FreightRateSemantics::WeightKg,
            ], $unloading);

            $line->forceFill(['freight_amount' => $freight])->save();
            $freightTotal = bcadd($freightTotal, $freight, 2);
        }

        return $this->money($freightTotal);
    }

    /**
     * Rate Type × Rate × loading quantity for a persisted line.
     *
     * @return numeric-string
     */
    public function calculatedLineFreight(LorryHireGoodsLine $line): string
    {
        return $this->goodsLineFreight([
            'rate_type' => $line->rate_type,
            'rate' => $line->rate,
            'is_fixed_amount' => $line->is_fixed_amount,
            'actual_weight' => $line->loading_weight,
            'charged_weight' => $line->loading_weight,
            'package_count' => $line->lrGoodsRow?->package_count,
            'rate_semantics' => $line->rate_semantics ?? FreightRateSemantics::WeightKg,
        ]);
    }

    /**
     * @param  Collection<int, LorryHireCustomAmount>  $customAmounts
     * @return numeric-string
     */
    public function customAmountsTotal(Collection $customAmounts): string
    {
        $total = '0.00';
        foreach ($customAmounts as $row) {
            $total = bcadd($total, $this->money($row->amount), 2);
        }

        return $total;
    }

    /**
     * Variable-rate line freight on the lower of loading and unloading weight (no persistence).
     *
     * @param  array{
     *     rate_type: FreightRateType,
     *     rate: string,
     *     loading_weight: string,
     *     package_count?: string|int|float|null,
     *     rate_semantics: FreightRateSemantics
     * }  $line
     * @return numeric-string
     */
    public function lineFreightAfterUnloading(array $line, string $unloadingWeight): string
    {
        $loading = $this->decimal($line['loading_weight'], 3);
        $unloading = $this->decimal($unloadingWeight, 3);
        $applicable = bccomp($loading, $unloading, 3) <= 0 ? $loading : $unloading;

        return $this->goodsLineFreight([
            'rate_type' => $line['rate_type'],
            'rate' => $line['rate'],
            'is_fixed_amount' => false,
            'actual_weight' => $applicable,
            'charged_weight' => $applicable,
            'package_count' => $line['package_count'] ?? null,
            'rate_semantics' => $line['rate_semantics'],
        ]);
    }

    /**
     * Latest unloading new weight for a hire, if recorded.
     *
     * @return numeric-string|null
     */
    public function latestUnloadingWeight(LorryHire $hire): ?string
    {
        $latest = BrokerAdjustment::query()
            ->where('company_id', $hire->company_id)
            ->where('lorry_hire_id', $hire->id)
            ->where('type', BrokerAdjustmentType::UnloadingWeight->value)
            ->whereNull('deleted_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        if ($latest === null || $latest->new_weight === null) {
            return null;
        }

        return $this->decimal($latest->new_weight, 3);
    }

    /**
     * @param  numeric-string  $freightTotal
     * @param  numeric-string  $tdsPercent
     * @return numeric-string
     */
    public function tdsAmountFromFreight(string $freightTotal, string $tdsPercent): string
    {
        $basis = $this->money($freightTotal);
        $rate = bcdiv($this->money($tdsPercent, 3), '100', 6);
        $raw = bcmul($basis, $rate, 6);

        return $this->money($this->roundUpTdsAmount($raw));
    }

    /**
     * Legacy roundUpTdsAmount — ceil fractional TDS to whole rupees.
     *
     * @param  numeric-string  $amount
     * @return numeric-string
     */
    public function roundUpTdsAmount(string $amount): string
    {
        $rounded = (int) ceil((float) bcadd($amount, '0', 6));

        return (string) $rounded;
    }

    /**
     * Historical outstanding for dispatch-style reports (legacy balanceAsOnDate).
     *
     * @return numeric-string
     */
    public function balanceDueAsOn(LorryHire $hire, string $asOnDate): string
    {
        $hire->loadMissing(['adjustments', 'vouchers', 'bookBalanceEntries', 'customAmounts']);
        $summary = $this->summarize($hire);
        $paidThrough = $this->paidVoucherAmountOnOrBefore($hire->vouchers, $asOnDate);

        return bcsub($summary['net_payable'], $paidThrough, 2);
    }

    /**
     * @return array{
     *     cash: numeric-string,
     *     bank: numeric-string,
     *     fuel: numeric-string,
     *     advance: numeric-string,
     *     total_paid: numeric-string,
     *     balance: numeric-string
     * }
     */
    public function dispatchPaymentSummary(LorryHire $hire, ?string $asOnDate = null): array
    {
        $hire->loadMissing(['vouchers', 'adjustments', 'bookBalanceEntries', 'customAmounts']);

        // TTC / hire balance parity: Pending, In Progress and Paid all count as soon as the voucher exists.
        $activeStatuses = [VoucherStatus::Pending, VoucherStatus::InProgress, VoucherStatus::Paid];
        $vouchers = $asOnDate !== null
            ? $this->activeVouchersOnOrBefore($hire->vouchers, $asOnDate)
            : $hire->vouchers->filter(
                fn (TransporterVoucher $voucher): bool => in_array($voucher->status, $activeStatuses, true),
            );

        $cash = '0.00';
        $bank = '0.00';
        $fuel = '0.00';
        $advance = '0.00';
        $totalPaid = '0.00';

        foreach ($vouchers as $voucher) {
            if (! in_array($voucher->status, $activeStatuses, true)) {
                continue;
            }
            $amount = $this->money($voucher->amount);
            $totalPaid = bcadd($totalPaid, $amount, 2);
            $mode = $voucher->payment_mode;
            if ($mode === VoucherPaymentMode::Cash) {
                $cash = bcadd($cash, $amount, 2);
            } elseif ($mode === VoucherPaymentMode::Bank) {
                $bank = bcadd($bank, $amount, 2);
            } elseif ($mode === VoucherPaymentMode::PaidToPump) {
                $fuel = bcadd($fuel, $amount, 2);
            } elseif ($mode === VoucherPaymentMode::AdjustInAdvance) {
                $advance = bcadd($advance, $amount, 2);
            }
        }

        $summary = $this->summarize($hire);
        $balance = $asOnDate !== null
            ? bcsub($summary['net_payable'], $totalPaid, 2)
            : $summary['balance_due'];

        return [
            'cash' => $cash,
            'bank' => $bank,
            'fuel' => $fuel,
            'advance' => $advance,
            'total_paid' => $totalPaid,
            'balance' => $balance,
        ];
    }

    /**
     * Net Payable = freight + custom amounts + positive adjustments − negative adjustments − TDS.
     * May be negative when book-balance semantics require it (Rules §11).
     *
     * @param  numeric-string  $freightTotal
     * @param  numeric-string  $tdsAmount
     * @param  numeric-string  $customAmountsTotal  Signed Custom Amount rows total.
     * @param  Collection<int, BrokerAdjustment>  $adjustments
     * @return numeric-string
     */
    public function netPayable(
        string $freightTotal,
        string $tdsAmount,
        string $customAmountsTotal,
        Collection $adjustments,
    ): string {
        $positive = '0.00';
        $negative = '0.00';

        foreach ($adjustments as $adjustment) {
            if ($adjustment->type === BrokerAdjustmentType::UnloadingWeight) {
                continue;
            }

            $amount = $this->money($adjustment->amount);
            if ($this->isCreditAdjustment($adjustment->type)) {
                $positive = bcadd($positive, $amount, 2);
            } else {
                $negative = bcadd($negative, $amount, 2);
            }
        }

        $subtotal = bcadd($this->money($freightTotal), $positive, 2);
        $subtotal = bcadd($subtotal, $this->money($customAmountsTotal), 2);

        return bcsub(bcsub($subtotal, $negative, 2), $this->money($tdsAmount), 2);
    }

    /**
     * Outstanding = Net Payable − Σ(active voucher amounts) + applicable book-balance entries.
     *
     * Active vouchers (Pending, In Progress and Paid) reduce balance on creation; status transitions do not.
     *
     * @param  numeric-string  $netPayable
     * @param  Collection<int, TransporterVoucher>  $vouchers
     * @param  Collection<int, TransporterBookBalanceEntry>  $bookEntries
     * @return numeric-string
     */
    public function outstandingAmount(
        string $netPayable,
        Collection $vouchers,
        Collection $bookEntries,
    ): string {
        $active = $this->activeVoucherAmount($vouchers);

        // An Adjust in Advance voucher already settles the hire; its Book Balance debit only moves the transporter advance.
        $bookDelta = '0.00';
        foreach ($bookEntries as $entry) {
            if ($entry->entry_type === BookBalanceEntryType::AdjustInAdvanceVoucher) {
                continue;
            }
            $bookDelta = bcadd($bookDelta, $this->money($entry->amount), 2);
        }

        return bcadd(bcsub($this->money($netPayable), $active, 2), $bookDelta, 2);
    }

    /**
     * @return array{
     *     freight_total: numeric-string,
     *     tds_amount: numeric-string,
     *     net_payable: numeric-string,
     *     outstanding_amount: numeric-string,
     *     balance_due: numeric-string,
     *     negative_adjusted_amount: numeric-string,
     *     active_voucher_amount: numeric-string,
     *     reserved_voucher_amount: numeric-string,
     *     remaining_payable: numeric-string,
     *     paid_voucher_amount: numeric-string,
     *     in_progress_voucher_amount: numeric-string,
     *     pending_voucher_amount: numeric-string
     * }
     */
    public function summarize(LorryHire $hire): array
    {
        $hire->loadMissing(['adjustments', 'vouchers', 'bookBalanceEntries', 'customAmounts']);

        $freight = $this->money($hire->freight_total);
        $tds = $this->money($hire->tds_amount);
        $customTotal = $this->customAmountsTotal($hire->customAmounts);
        $net = $this->netPayable($freight, $tds, $customTotal, $hire->adjustments);
        $outstanding = $this->outstandingAmount($net, $hire->vouchers, $hire->bookBalanceEntries);
        $paid = $this->paidVoucherAmount($hire->vouchers);
        $inProgress = $this->inProgressVoucherAmount($hire->vouchers);
        $pending = $this->pendingVoucherAmount($hire->vouchers);
        $active = $this->activeVoucherAmount($hire->vouchers);
        $reserved = $this->reservedVoucherAmount($hire->vouchers);
        $remainingPayable = bccomp($outstanding, '0.00', 2) >= 0 ? $outstanding : '0.00';

        $balanceDue = bccomp($outstanding, '0.00', 2) >= 0 ? $outstanding : '0.00';
        $excessAdjusted = $this->excessPaymentAdjustedAmount($hire->bookBalanceEntries);
        $negativeAdjusted = $excessAdjusted;

        if (! $this->linkedGroups->isHireInOpenGroup($hire) && bccomp($outstanding, '0.00', 2) < 0) {
            $negativeAdjusted = bcadd($negativeAdjusted, bcmul($outstanding, '-1', 2), 2);
        }

        if (bccomp($negativeAdjusted, '0.00', 2) < 0) {
            $negativeAdjusted = '0.00';
        }

        return [
            'freight_total' => $freight,
            'tds_amount' => $tds,
            'net_payable' => $net,
            'outstanding_amount' => $outstanding,
            'balance_due' => $balanceDue,
            'negative_adjusted_amount' => $negativeAdjusted,
            'active_voucher_amount' => $active,
            'reserved_voucher_amount' => $reserved,
            'remaining_payable' => $remainingPayable,
            'paid_voucher_amount' => $paid,
            'in_progress_voucher_amount' => $inProgress,
            'pending_voucher_amount' => $pending,
        ];
    }

    /**
     * Cancellation confirmation amounts — only paid voucher cash/bank (and advance restore) may transfer to book.
     *
     * @return array{
     *     freight_total: numeric-string,
     *     tds_amount: numeric-string,
     *     net_payable: numeric-string,
     *     outstanding_amount: numeric-string,
     *     balance_due: numeric-string,
     *     negative_adjusted_amount: numeric-string,
     *     active_voucher_amount: numeric-string,
     *     reserved_voucher_amount: numeric-string,
     *     remaining_payable: numeric-string,
     *     paid_voucher_amount: numeric-string,
     *     in_progress_voucher_amount: numeric-string,
     *     pending_voucher_amount: numeric-string,
     *     unpaid_balance: numeric-string,
     *     eligible_paid_voucher_settlement: numeric-string,
     *     eligible_advance_restore: numeric-string,
     *     eligible_settlement_total: numeric-string
     * }
     */
    public function cancellationSettlement(LorryHire $hire): array
    {
        $hire->loadMissing(['adjustments', 'vouchers', 'bookBalanceEntries', 'customAmounts']);
        $summary = $this->summarize($hire);

        $paidCashBank = $this->paidVoucherAmountForModes(
            $hire->vouchers,
            [
                VoucherPaymentMode::Bank,
                VoucherPaymentMode::Cash,
                VoucherPaymentMode::PaidToPump,
            ],
        );
        $paidAdjust = $this->paidVoucherAmountForModes(
            $hire->vouchers,
            [VoucherPaymentMode::AdjustInAdvance],
        );

        $priorCashRecovery = $this->priorBookRecovery(
            $hire,
            BookBalanceEntryType::LorryHireCancellationSettlement,
        );
        $priorExcessAdjusted = $this->excessPaymentAdjustedAmount($hire->bookBalanceEntries);
        $priorAdvanceRestore = $this->priorBookRecovery(
            $hire,
            BookBalanceEntryType::ReversalCompensation,
            TransporterBookBalanceService::SOURCE_LORRY_HIRE_CANCEL_ADVANCE,
        );

        // Linked offsets received settled this hire like cash; offsets given away already left it.
        $linkedOffsets = $this->priorBookRecovery(
            $hire,
            BookBalanceEntryType::AuthorizedBalanceTransfer,
            TransporterBookBalanceService::SOURCE_LINKED_OFFSET,
        );

        $eligiblePaid = bcsub(bcsub(bcsub($paidCashBank, $priorCashRecovery, 2), $priorExcessAdjusted, 2), $linkedOffsets, 2);
        if (bccomp($eligiblePaid, '0', 2) < 0) {
            $eligiblePaid = '0.00';
        }

        $eligibleAdvance = bcsub($paidAdjust, $priorAdvanceRestore, 2);
        if (bccomp($eligibleAdvance, '0', 2) < 0) {
            $eligibleAdvance = '0.00';
        }

        $eligibleTotal = bcadd($eligiblePaid, $eligibleAdvance, 2);

        return array_merge($summary, [
            'unpaid_balance' => $summary['balance_due'],
            'eligible_paid_voucher_settlement' => $eligiblePaid,
            'eligible_advance_restore' => $eligibleAdvance,
            'eligible_settlement_total' => $eligibleTotal,
        ]);
    }

    /**
     * @param  Collection<int, TransporterVoucher>  $vouchers
     * @param  list<VoucherPaymentMode>  $modes
     * @return numeric-string
     */
    private function paidVoucherAmountForModes(Collection $vouchers, array $modes): string
    {
        $total = '0.00';
        foreach ($vouchers as $voucher) {
            if ($voucher->status !== VoucherStatus::Paid) {
                continue;
            }
            $mode = $voucher->payment_mode;
            if ($mode === null || ! in_array($mode, $modes, true)) {
                continue;
            }
            $total = bcadd($total, $this->money($voucher->amount), 2);
        }

        return $total;
    }

    /**
     * @param  Collection<int, TransporterBookBalanceEntry>  $bookEntries
     * @return numeric-string
     */
    private function excessPaymentAdjustedAmount(Collection $bookEntries): string
    {
        $total = '0.00';
        foreach ($bookEntries as $entry) {
            if ($entry->entry_type !== BookBalanceEntryType::ExcessPaymentAdjustment) {
                continue;
            }
            $total = bcadd($total, $this->money($entry->amount), 2);
        }

        return bccomp($total, '0.00', 2) > 0 ? $total : '0.00';
    }

    /**
     * @return numeric-string
     */
    private function priorBookRecovery(
        LorryHire $hire,
        BookBalanceEntryType $type,
        ?string $sourceType = TransporterBookBalanceService::SOURCE_LORRY_HIRE_CANCEL,
    ): string {
        $total = '0.00';
        foreach ($hire->bookBalanceEntries as $entry) {
            if ($entry->entry_type !== $type) {
                continue;
            }
            if ($sourceType !== null && $entry->source_type !== $sourceType) {
                continue;
            }
            if ($entry->lorry_hire_id !== $hire->id) {
                continue;
            }
            $total = bcadd($total, $this->money($entry->amount), 2);
        }

        return $total;
    }

    /**
     * @param  Collection<int, TransporterVoucher>  $vouchers
     * @return numeric-string
     */
    public function paidVoucherAmount(Collection $vouchers): string
    {
        $paid = '0.00';
        foreach ($vouchers as $voucher) {
            if ($voucher->status === VoucherStatus::Paid) {
                $paid = bcadd($paid, $this->money($voucher->amount), 2);
            }
        }

        return $paid;
    }

    /**
     * Σ voucher amounts in Pending, In Progress or Paid — deducted from balance on creation, not on status change.
     *
     * @param  Collection<int, TransporterVoucher>  $vouchers
     * @return numeric-string
     */
    public function activeVoucherAmount(Collection $vouchers): string
    {
        $total = '0.00';
        foreach ($vouchers as $voucher) {
            if (in_array($voucher->status, [VoucherStatus::Pending, VoucherStatus::InProgress, VoucherStatus::Paid], true)) {
                $total = bcadd($total, $this->money($voucher->amount), 2);
            }
        }

        return $total;
    }

    /**
     * @param  Collection<int, TransporterVoucher>  $vouchers
     * @return numeric-string
     */
    public function paidVoucherAmountOnOrBefore(Collection $vouchers, string $asOnDate): string
    {
        $total = '0.00';
        foreach ($this->vouchersOnOrBefore($vouchers, $asOnDate) as $voucher) {
            $total = bcadd($total, $this->money($voucher->amount), 2);
        }

        return $total;
    }

    /**
     * @param  Collection<int, TransporterVoucher>  $vouchers
     * @return Collection<int, TransporterVoucher>
     */
    private function vouchersOnOrBefore(Collection $vouchers, string $asOnDate): Collection
    {
        $end = Carbon::parse($asOnDate)->endOfDay();

        return $vouchers->filter(function (TransporterVoucher $voucher) use ($end): bool {
            if ($voucher->status !== VoucherStatus::Paid) {
                return false;
            }

            return $this->voucherOccursOnOrBefore($voucher, $end);
        })->values();
    }

    /**
     * Active hire vouchers (Pending / In Progress / Paid) dated on or before the cutoff — TTC Dispatch parity.
     *
     * @param  Collection<int, TransporterVoucher>  $vouchers
     * @return Collection<int, TransporterVoucher>
     */
    private function activeVouchersOnOrBefore(Collection $vouchers, string $asOnDate): Collection
    {
        $end = Carbon::parse($asOnDate)->endOfDay();
        $activeStatuses = [VoucherStatus::Pending, VoucherStatus::InProgress, VoucherStatus::Paid];

        return $vouchers->filter(function (TransporterVoucher $voucher) use ($end, $activeStatuses): bool {
            if (! in_array($voucher->status, $activeStatuses, true)) {
                return false;
            }

            return $this->voucherOccursOnOrBefore($voucher, $end);
        })->values();
    }

    /**
     * TTC FreightBooking::paymentOccursOnOrBefore — voucher_date, else created_at.
     */
    private function voucherOccursOnOrBefore(TransporterVoucher $voucher, Carbon $end): bool
    {
        $date = $voucher->voucher_date ?? $voucher->created_at;
        if ($date === null) {
            return false;
        }

        return $date->copy()->endOfDay()->lte($end);
    }

    /**
     * @param  Collection<int, TransporterVoucher>  $vouchers
     * @return numeric-string
     */
    public function inProgressVoucherAmount(Collection $vouchers): string
    {
        $total = '0.00';
        foreach ($vouchers as $voucher) {
            if ($voucher->status === VoucherStatus::InProgress) {
                $total = bcadd($total, $this->money($voucher->amount), 2);
            }
        }

        return $total;
    }

    /**
     * @param  Collection<int, TransporterVoucher>  $vouchers
     * @return numeric-string
     */
    public function pendingVoucherAmount(Collection $vouchers): string
    {
        $total = '0.00';
        foreach ($vouchers as $voucher) {
            if ($voucher->status === VoucherStatus::Pending) {
                $total = bcadd($total, $this->money($voucher->amount), 2);
            }
        }

        return $total;
    }

    /**
     * Sum of Pending / In Progress voucher amounts that reserve hire payable.
     *
     * @param  Collection<int, TransporterVoucher>  $vouchers
     * @return numeric-string
     */
    public function reservedVoucherAmount(Collection $vouchers): string
    {
        $reserved = '0.00';

        foreach ($vouchers as $voucher) {
            if (in_array($voucher->status, [VoucherStatus::Pending, VoucherStatus::InProgress], true)) {
                $reserved = bcadd($reserved, $this->money($voucher->amount), 2);
            }
        }

        return $reserved;
    }

    /**
     * Effective loading baseline before a new unloading adjustment.
     *
     * @return numeric-string
     */
    public function effectiveLoadingWeightBeforeUnloading(LorryHire $hire): string
    {
        $latest = $this->latestUnloadingWeight($hire);
        if ($latest !== null) {
            return $latest;
        }

        $hire->loadMissing('goodsLines');

        $loading = null;
        foreach ($hire->goodsLines as $line) {
            if ($line->is_fixed_amount || $line->rate_type === FreightRateType::FixedAmount) {
                continue;
            }

            $weight = $this->decimal($line->loading_weight, 3);
            if ($loading === null || bccomp($weight, $loading, 3) > 0) {
                $loading = $weight;
            }
        }

        return $loading ?? '0.000';
    }

    private function isCreditAdjustment(BrokerAdjustmentType|string $type): bool
    {
        $value = $type instanceof BrokerAdjustmentType ? $type->value : (string) $type;

        return in_array($value, [
            BrokerAdjustmentType::Detention->value,
            BrokerAdjustmentType::Deviation->value,
        ], true);
    }

    /**
     * @return numeric-string
     */
    private function money(mixed $value, int $scale = 2): string
    {
        if ($value === null || $value === '') {
            return number_format(0, $scale, '.', '');
        }

        return number_format((float) $value, $scale, '.', '');
    }

    /**
     * @return numeric-string
     */
    private function decimal(mixed $value, int $scale): string
    {
        return $this->money($value, $scale);
    }

    /**
     * @return ($value is null|'' ? null : numeric-string)
     */
    private function nullableDecimal(mixed $value, int $scale): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->money($value, $scale);
    }
}
