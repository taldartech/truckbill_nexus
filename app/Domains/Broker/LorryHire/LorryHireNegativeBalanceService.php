<?php

namespace App\Domains\Broker\LorryHire;

use App\Domains\Broker\Enums\BookBalanceEntryType;
use App\Domains\Broker\Enums\LorryHireStatus;
use App\Domains\Broker\LinkedBilty\LinkedBiltyGroupLookup;
use App\Domains\Broker\Voucher\TransporterBookBalanceService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LinkedBiltyGroup;
use App\Models\LorryHire;
use App\Models\TransporterBookBalanceEntry;
use App\Models\User;
use App\Support\Audit\AuditedTransaction;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Reconciles overpaid (negative-balance) Lorry Hires into Transporter Book Balance.
 *
 * Single hires move their excess paid amount to Book Balance via append-only signed
 * ExcessPaymentAdjustment entries. Linked Bilty groups net across all active members first:
 * only a net group deficit transfers proportionally across negative-balance hires.
 */
final class LorryHireNegativeBalanceService
{
    public function __construct(
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly LorryHireCalculationService $calculations = new LorryHireCalculationService,
        private readonly TransporterBookBalanceService $bookBalance = new TransporterBookBalanceService,
        private readonly LinkedBiltyGroupLookup $linkedGroups = new LinkedBiltyGroupLookup,
    ) {}

    public function reconcile(LorryHire $hire, User $actor): void
    {
        $company = Company::query()->find($hire->company_id);
        $branch = Branch::query()->find($hire->branch_id);
        if ($company === null || $branch === null) {
            return;
        }

        $this->auditedTransaction->run(function () use ($hire, $actor, $company, $branch): void {
            $this->withTenant($company, $branch, function () use ($hire, $actor, $company, $branch): void {
                $locked = LorryHire::query()
                    ->whereKey($hire->id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->first();

                if ($locked === null || $locked->status === LorryHireStatus::Cancelled || $locked->transporter_party_id === null) {
                    return;
                }

                $group = $this->linkedGroups->openGroupForHire($locked);
                if ($group !== null) {
                    $this->reconcileLinkedGroup($group, $company, $branch, $actor);

                    return;
                }

                $this->reconcileSingleHire($locked, $company, $branch, $actor);
            });
        });
    }

    private function reconcileSingleHire(LorryHire $hire, Company $company, Branch $branch, User $actor): void
    {
        $hire->load(['adjustments', 'vouchers', 'bookBalanceEntries', 'customAmounts', 'lorryReceipt']);

        $paid = $this->calculations->paidVoucherAmount($hire->vouchers);
        $alreadyAdjusted = $this->rawExcessAdjusted($hire);

        if (bccomp($paid, '0.00', 2) === 0 && bccomp($alreadyAdjusted, '0.00', 2) === 0) {
            return;
        }

        $customTotal = $this->calculations->customAmountsTotal($hire->customAmounts);
        $netPayable = $this->calculations->netPayable(
            $this->money($hire->freight_total),
            $this->money($hire->tds_amount),
            $customTotal,
            $hire->adjustments,
        );
        $nonExcessBookDelta = $this->nonExcessBookDelta($hire);
        $rawBalance = bcadd(bcsub($netPayable, $paid, 2), $nonExcessBookDelta, 2);

        $requiredExcess = bccomp($rawBalance, '0.00', 2) < 0
            ? bcmul($rawBalance, '-1', 2)
            : '0.00';

        $delta = bcsub($requiredExcess, $alreadyAdjusted, 2);
        if (bccomp($this->absMoney($delta), '0.01', 2) < 0) {
            $this->syncOutstanding($hire);

            return;
        }

        $this->recordExcessEntry($hire, $company, $branch, $actor, $delta);
        $this->syncOutstanding($hire);
    }

    private function reconcileLinkedGroup(LinkedBiltyGroup $group, Company $company, Branch $branch, User $actor): void
    {
        $activeHires = $this->linkedGroups->activeHiresInGroup($group);
        if ($activeHires->isEmpty()) {
            return;
        }

        $lockedHires = LorryHire::query()
            ->whereIn('id', $activeHires->pluck('id')->all())
            ->whereNull('deleted_at')
            ->where('status', '!=', LorryHireStatus::Cancelled->value)
            ->orderBy('hire_number')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $rawGroupNet = '0.00';
        /** @var array<string, numeric-string> $alreadyAdjustedByHire */
        $alreadyAdjustedByHire = [];
        /** @var list<array{hire: LorryHire, outstanding: numeric-string}> $negatives */
        $negatives = [];

        foreach ($lockedHires as $memberHire) {
            $memberHire->load(['adjustments', 'vouchers', 'bookBalanceEntries', 'customAmounts', 'lorryReceipt']);
            $alreadyAdjusted = $this->rawExcessAdjusted($memberHire);
            $alreadyAdjustedByHire[$memberHire->id] = $alreadyAdjusted;
            $summary = $this->calculations->summarize($memberHire);
            // Evaluate each member's pre-excess balance so upward revisions reverse stale excess adjustments.
            $rawBalance = bcsub($summary['outstanding_amount'], $alreadyAdjusted, 2);
            $rawGroupNet = bcadd($rawGroupNet, $rawBalance, 2);

            if (bccomp($rawBalance, '0.00', 2) < 0 && $memberHire->transporter_party_id !== null) {
                $negatives[] = [
                    'hire' => $memberHire,
                    'outstanding' => $rawBalance,
                ];
            }
        }

        $requiredGroupExcess = bccomp($rawGroupNet, '-0.01', 2) < 0
            ? bcmul($rawGroupNet, '-1', 2)
            : '0.00';

        /** @var array<string, numeric-string> $targetsByHire */
        $targetsByHire = [];
        if (bccomp($requiredGroupExcess, '0.01', 2) >= 0 && $negatives !== []) {
            $totalNegativeAbs = '0.00';
            foreach ($negatives as $item) {
                $totalNegativeAbs = bcadd($totalNegativeAbs, bcmul($item['outstanding'], '-1', 2), 2);
            }

            if (bccomp($totalNegativeAbs, '0.01', 2) >= 0) {
                $allocations = $this->allocateDeficitProportionally($negatives, $requiredGroupExcess, $totalNegativeAbs);
                foreach ($negatives as $index => $item) {
                    $targetsByHire[$item['hire']->id] = $allocations[$index] ?? '0.00';
                }
            }
        }

        foreach ($lockedHires as $memberHire) {
            $already = $alreadyAdjustedByHire[$memberHire->id] ?? '0.00';
            $target = $targetsByHire[$memberHire->id] ?? '0.00';
            $delta = bcsub($target, $already, 2);

            if (bccomp($this->absMoney($delta), '0.01', 2) >= 0 && $memberHire->transporter_party_id !== null) {
                $this->recordExcessEntry($memberHire, $company, $branch, $actor, $delta);
            }
            $this->syncOutstanding($memberHire);
        }
    }

    /**
     * @param  list<array{hire: LorryHire, outstanding: numeric-string}>  $negatives
     * @param  numeric-string  $deficit
     * @param  numeric-string  $totalNegativeAbs
     * @return list<numeric-string>
     */
    private function allocateDeficitProportionally(array $negatives, string $deficit, string $totalNegativeAbs): array
    {
        $deficitCents = bcmul($deficit, '100', 0);
        $totalNegCents = bcmul($totalNegativeAbs, '100', 0);
        if (bccomp($totalNegCents, '0', 0) <= 0) {
            return array_fill(0, count($negatives), '0.00');
        }

        $allocatedCents = [];
        $sumCents = '0';

        foreach ($negatives as $item) {
            $absCents = bcmul(bcmul($item['outstanding'], '-1', 2), '100', 0);
            $shareCents = bcdiv(bcmul($absCents, $deficitCents, 0), $totalNegCents, 0);
            $allocatedCents[] = $shareCents;
            $sumCents = bcadd($sumCents, $shareCents, 0);
        }

        $remainder = bcsub($deficitCents, $sumCents, 0);
        if (bccomp($remainder, '0', 0) === 1 && isset($allocatedCents[0])) {
            $allocatedCents[0] = bcadd($allocatedCents[0], $remainder, 0);
        }

        return array_map(
            static function (string $cents): string {
                /** @var numeric-string $rupees */
                $rupees = bcdiv($cents, '100', 2);

                return $rupees;
            },
            $allocatedCents,
        );
    }

    /**
     * @param  numeric-string  $delta
     */
    private function recordExcessEntry(
        LorryHire $hire,
        Company $company,
        Branch $branch,
        User $actor,
        string $delta,
    ): void {
        $transporterId = (string) $hire->transporter_party_id;
        $this->bookBalance->lockTransporter($company, $transporterId);
        $lrNumber = $hire->lorryReceipt->lr_number;
        $lrLabel = $lrNumber !== '' ? $lrNumber : $hire->hire_number;
        $isCredit = bccomp($delta, '0.00', 2) > 0;
        $timezone = is_string($company->timezone) && $company->timezone !== '' ? $company->timezone : 'Asia/Kolkata';

        $this->bookBalance->createSignedEntry($company, $branch, $actor, [
            'transporter_party_id' => $transporterId,
            'lorry_hire_id' => $hire->id,
            'amount' => $delta,
            'entry_type' => BookBalanceEntryType::ExcessPaymentAdjustment,
            'entry_date' => CarbonImmutable::now($timezone)->toDateString(),
            'reference_number' => $lrNumber,
            'source_type' => TransporterBookBalanceService::SOURCE_EXCESS_PAYMENT,
            'source_id' => (string) Str::uuid(),
            'remark' => ($isCredit ? 'Negative balance adjustment: LR#' : 'Negative balance reversal: LR#').$lrLabel,
        ]);
    }

    private function syncOutstanding(LorryHire $hire): void
    {
        $fresh = $hire->fresh(['adjustments', 'vouchers', 'bookBalanceEntries', 'customAmounts']);
        if ($fresh === null) {
            return;
        }

        $summary = $this->calculations->summarize($fresh);
        $fresh->forceFill([
            'outstanding_amount' => $summary['outstanding_amount'],
        ])->save();
    }

    /**
     * @return numeric-string
     */
    private function rawExcessAdjusted(LorryHire $hire): string
    {
        $total = '0.00';
        /** @var TransporterBookBalanceEntry $entry */
        foreach ($hire->bookBalanceEntries as $entry) {
            if ($entry->entry_type !== BookBalanceEntryType::ExcessPaymentAdjustment) {
                continue;
            }
            $total = bcadd($total, $this->money($entry->amount), 2);
        }

        return $total;
    }

    /**
     * @return numeric-string
     */
    private function nonExcessBookDelta(LorryHire $hire): string
    {
        $total = '0.00';
        /** @var TransporterBookBalanceEntry $entry */
        foreach ($hire->bookBalanceEntries as $entry) {
            if ($entry->entry_type === BookBalanceEntryType::AdjustInAdvanceVoucher
                || $entry->entry_type === BookBalanceEntryType::ExcessPaymentAdjustment) {
                continue;
            }
            $total = bcadd($total, $this->money($entry->amount), 2);
        }

        return $total;
    }

    /**
     * @param  numeric-string  $value
     * @return numeric-string
     */
    private function absMoney(string $value): string
    {
        return bccomp($value, '0.00', 2) < 0 ? bcmul($value, '-1', 2) : $value;
    }

    /**
     * @return numeric-string
     */
    private function money(mixed $value): string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return '0.00';
        }

        return number_format((float) $value, 2, '.', '');
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function withTenant(Company $company, Branch $branch, callable $callback): mixed
    {
        $previous = TenantContextHolder::get();
        TenantContextHolder::inject(new TenantContext(
            companyId: $company->id,
            branchId: $branch->id,
            ownerId: (string) $company->owner_user_id,
            isInternal: false,
            isOwnerScope: false,
        ));

        try {
            return $callback();
        } finally {
            if ($previous === null) {
                TenantContextHolder::clear();
            } else {
                TenantContextHolder::inject($previous);
            }
        }
    }
}
