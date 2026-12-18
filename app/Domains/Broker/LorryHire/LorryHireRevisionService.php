<?php

namespace App\Domains\Broker\LorryHire;

use App\Domains\Accounting\OperationalAccountingPoster;
use App\Domains\Broker\Adjustment\BrokerAdjustmentService;
use App\Domains\Broker\Enums\LorryHireStatus;
use App\Domains\Broker\Exceptions\BrokerAuthorizationException;
use App\Domains\Broker\Exceptions\BrokerDomainException;
use App\Domains\Broker\LinkedBilty\LinkedBiltyGroupLookup;
use App\Domains\Consignment\Enums\FreightRateSemantics;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Entitlement\SubscriptionEntitlementGate;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Tax\TransporterTdsCalculationResult;
use App\Domains\Tds\TdsPeriodService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryHire;
use App\Models\LorryHireGoodsLine;
use App\Models\LorryHireRevision;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Weight\OperationalWeight;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Lorry Hire edit: recalculates effective freight, TDS and payable from the shared builder
 * and records an immutable revision with a delta accounting journal (Rules §37).
 *
 * @phpstan-type RevisionLine array{
 *     lr_goods_row_id: string,
 *     rate_type: string,
 *     rate: numeric-string,
 *     freight_amount: numeric-string
 * }
 * @phpstan-type RevisionCustomAmount array{
 *     id: string|null,
 *     description: string,
 *     amount: numeric-string
 * }
 * @phpstan-type RevisionSide array{
 *     remarks: string|null,
 *     lines: list<RevisionLine>,
 *     custom_amounts: list<RevisionCustomAmount>,
 *     custom_amounts_total: numeric-string,
 *     freight_total: numeric-string,
 *     tds_amount: numeric-string,
 *     net_payable: numeric-string,
 *     outstanding_amount: numeric-string
 * }
 * @phpstan-type RevisionPlan array{
 *     before: RevisionSide,
 *     after: RevisionSide,
 *     settled_amount: numeric-string,
 *     reserved_voucher_amount: numeric-string,
 *     tds_locked_reason: string|null,
 *     changed: bool
 * }
 */
final class LorryHireRevisionService
{
    /** Fallback when a company has no configured TDS submission day (approved historical default). */
    private const DEFAULT_TDS_SUBMISSION_DAY = 3;

    public function __construct(
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly CoreModuleEntitlementResolver $entitlements = new CoreModuleEntitlementResolver,
        private readonly SubscriptionEntitlementGate $entitlementGate = new SubscriptionEntitlementGate,
        private readonly LorryHireCalculationService $calculations = new LorryHireCalculationService,
        private readonly LorryHireGoodsLineBuilder $goodsLines = new LorryHireGoodsLineBuilder,
        private readonly LorryHireCustomAmountService $customAmounts = new LorryHireCustomAmountService,
        private readonly OperationalAccountingPoster $accounting = new OperationalAccountingPoster,
        private readonly BrokerAdjustmentService $adjustments = new BrokerAdjustmentService,
        private readonly LorryHireNegativeBalanceService $negativeBalance = new LorryHireNegativeBalanceService,
        private readonly LinkedBiltyGroupLookup $linkedGroups = new LinkedBiltyGroupLookup,
        private readonly TdsPeriodService $tdsPeriods = new TdsPeriodService,
    ) {}

    public function canEdit(User $actor, Company $company, Branch $branch, LorryHire $hire): bool
    {
        return $hire->status !== LorryHireStatus::Cancelled
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_LORRY_HIRE_EDIT, $company, $branch);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return RevisionPlan
     */
    public function preview(LorryHire $hire, User $actor, array $payload): array
    {
        [$company] = $this->assertEditable($hire, $actor);

        return $this->plan($hire, $company, $payload)[0];
    }

    /**
     * @param  array<string, mixed>  $payload  remarks, goods_lines, edit_remark
     */
    public function revise(LorryHire $hire, User $actor, array $payload): LorryHireRevision
    {
        [$company, $branch] = $this->assertEditable($hire, $actor);

        $editRemark = trim((string) ($payload['edit_remark'] ?? ''));
        if ($editRemark === '') {
            throw ValidationException::withMessages(['edit_remark' => 'Enter the reason for editing this Lorry Hire.']);
        }

        return $this->auditedTransaction->run(function () use ($hire, $actor, $company, $branch, $payload, $editRemark): LorryHireRevision {
            $locked = LorryHire::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereKey($hire->id)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first();

            if ($locked === null || $locked->status === LorryHireStatus::Cancelled) {
                throw new BrokerDomainException('Cancelled Lorry Hires cannot be edited.');
            }

            [$plan, $built] = $this->plan($locked, $company, $payload);
            $adjustmentsChanging = $this->adjustments->fixedAdjustmentsDiffer($locked, $payload);
            if (! $plan['changed'] && ! $adjustmentsChanging) {
                throw ValidationException::withMessages(['goods_lines' => 'No changes to save.']);
            }

            $after = $plan['after'];
            $linesByRow = collect($after['lines'])->keyBy('lr_goods_row_id');
            $builtByRow = collect($built)->keyBy('lr_goods_row_id');

            /** @var LorryHireGoodsLine $line */
            foreach ($locked->goodsLines as $line) {
                $revised = $linesByRow->get($line->lr_goods_row_id);
                $builtLine = $builtByRow->get($line->lr_goods_row_id);
                if ($revised === null || $builtLine === null) {
                    continue;
                }

                $line->forceFill([
                    'rate_type' => $builtLine['rate_type']->value,
                    'rate_semantics' => $builtLine['rate_semantics']->value,
                    'rate' => $builtLine['rate'],
                    'is_fixed_amount' => $builtLine['is_fixed_amount'],
                    'freight_amount' => $revised['freight_amount'],
                    'loading_weight' => $builtLine['loading_weight'],
                ])->save();
            }

            $tdsChanged = bccomp($after['tds_amount'], $plan['before']['tds_amount'], 2) !== 0;
            if ($tdsChanged) {
                $lrDate = $locked->lorryReceipt?->lr_date;
                if ($lrDate !== null) {
                    $this->tdsPeriods->assertOpenForMutation($company, $lrDate->format('Y-m-d'));
                }
            }
            if ($tdsChanged && $locked->tdsSnapshot !== null) {
                $locked->tdsSnapshot->forceFill([
                    'freight_basis' => $this->goodsLines->freightTotal($built),
                    'tds_amount' => $after['tds_amount'],
                ])->save();
            }

            $customTotalAfter = $this->customAmounts->sync(
                $locked,
                $this->customAmountsInput($payload),
            );

            $after['custom_amounts_total'] = $customTotalAfter;
            $after['custom_amounts'] = $this->customAmountRows($locked);

            $locked->forceFill([
                'remarks' => $after['remarks'],
                'freight_total' => $after['freight_total'],
                'tds_amount' => $after['tds_amount'],
            ])->save();

            if ($adjustmentsChanging) {
                if (! LorryHireOperationalDelivery::isDelivered($locked)) {
                    throw ValidationException::withMessages([
                        'fixed_adjustments' => 'Delivery adjustments cannot be changed until the Bilty is delivered.',
                    ]);
                }
                if (is_array($payload['fixed_adjustments'] ?? null)) {
                    $this->adjustments->syncFixedAdjustments(
                        $locked->fresh(['goodsLines.lrGoodsRow', 'adjustments']) ?? $locked,
                        $actor,
                        $payload['fixed_adjustments'],
                        $editRemark,
                    );
                }
            }

            $this->negativeBalance->reconcile($locked->fresh() ?? $locked, $actor);

            $summaryAfter = $this->calculations->summarize($locked->fresh([
                'customAmounts',
                'adjustments',
                'vouchers',
                'bookBalanceEntries',
            ]));
            $after['net_payable'] = $summaryAfter['net_payable'];
            $after['outstanding_amount'] = $summaryAfter['outstanding_amount'];

            $locked->forceFill([
                'outstanding_amount' => $after['outstanding_amount'],
            ])->save();

            $revision = LorryHireRevision::query()->create([
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'lorry_hire_id' => $locked->id,
                'remark' => $editRemark,
                'before' => $plan['before'],
                'after' => $after,
                'freight_delta' => bcsub($after['freight_total'], $plan['before']['freight_total'], 2),
                'tds_delta' => bcsub($after['tds_amount'], $plan['before']['tds_amount'], 2),
                'created_by_user_id' => $actor->id,
            ]);

            $this->accounting->postLorryHireRevised($revision, $locked, $actor);
            $this->accounting->postLorryHireCustomAmountsRevised(
                $plan['before']['custom_amounts_total'],
                $after['custom_amounts_total'],
                $locked,
                $actor,
                $revision,
            );

            $this->audit->write(
                AuditAction::Updated,
                LorryHire::class,
                $locked->id,
                remark: 'Edit Lorry Hire '.$locked->hire_number.': '.$editRemark,
                before: $plan['before'],
                after: $after,
            );

            return $revision;
        });
    }

    /**
     * Recalculate an open Lorry Hire's TDS when its transporter TDS % is refreshed,
     * preserving historical hires that are settled, cancelled, or past the TDS submission lock.
     */
    public function syncTransporterTdsPercent(
        LorryHire $hire,
        User $actor,
        TransporterTdsCalculationResult $tdsResult,
        string $remark,
    ): ?LorryHireRevision {
        $company = Company::query()->findOrFail($hire->company_id);
        $branch = Branch::query()->findOrFail($hire->branch_id);

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_LORRY_HIRE_EDIT, $company, $branch)) {
            return null;
        }

        if (! $this->entitlements->isEntitled($company, SubscriptionModule::Broker)) {
            return null;
        }

        $capabilities = app(CompanyCapabilityResolver::class);
        if (! $capabilities->allowsMutate($company, CompanyCapabilities::BROKER_LORRY_HIRE)) {
            return null;
        }

        return $this->auditedTransaction->run(function () use ($hire, $actor, $company, $branch, $tdsResult, $remark): ?LorryHireRevision {
            $locked = LorryHire::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereKey($hire->id)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->with(['lorryReceipt.goodsRows', 'goodsLines.lrGoodsRow', 'adjustments', 'vouchers', 'bookBalanceEntries', 'customAmounts', 'tdsSnapshot'])
                ->first();

            if ($locked === null || $locked->status === LorryHireStatus::Cancelled) {
                return null;
            }

            $summary = $this->calculations->summarize($locked);
            if ($this->tdsLockedReason($locked, $company, $summary['outstanding_amount']) !== null) {
                return null;
            }

            $lrDate = $locked->lorryReceipt?->lr_date;
            if ($lrDate !== null) {
                $this->tdsPeriods->assertOpenForMutation($company, $lrDate->format('Y-m-d'));
            }

            $newPercent = $this->money($tdsResult->calculatedRate, 3);
            $oldPercent = $this->money($locked->tds_percent, 3);
            if (bccomp($oldPercent, $newPercent, 3) === 0) {
                return null;
            }

            $lorryReceipt = $locked->lorryReceipt;
            if ($lorryReceipt === null) {
                return null;
            }

            $existingLines = array_map(fn (LorryHireGoodsLine $line): array => [
                'lr_goods_row_id' => (string) $line->lr_goods_row_id,
                'rate_type' => $line->rate_type->value,
                'rate' => $this->money($line->rate, 4),
                'is_fixed_amount' => (bool) $line->is_fixed_amount,
                'fixed_amount' => $this->money($line->freight_amount),
            ], array_values($locked->goodsLines->all()));

            $built = $this->goodsLines->build($lorryReceipt, $existingLines);
            $tdsBasis = $this->goodsLines->freightTotal($built);
            $customTotal = $this->calculations->customAmountsTotal($locked->customAmounts);
            $newTdsAmount = $this->calculations->tdsAmountFromFreight($tdsBasis, $newPercent);
            $newNet = $this->calculations->netPayable(
                $summary['freight_total'],
                $newTdsAmount,
                $customTotal,
                $locked->adjustments,
            );
            $newOutstanding = $this->calculations->outstandingAmount($newNet, $locked->vouchers, $locked->bookBalanceEntries);

            if (bccomp($newOutstanding, '0', 2) < 0
                && ! $this->linkedGroups->isHireInOpenGroup($locked)) {
                return null;
            }

            $before = [
                'remarks' => $locked->remarks,
                'lines' => array_map(fn (LorryHireGoodsLine $line): array => [
                    'lr_goods_row_id' => (string) $line->lr_goods_row_id,
                    'rate_type' => $line->rate_type->value,
                    'rate' => $this->money($line->rate, 4),
                    'freight_amount' => $this->money($line->freight_amount),
                ], array_values($locked->goodsLines->all())),
                'custom_amounts' => $this->customAmountRows($locked),
                'custom_amounts_total' => $this->calculations->customAmountsTotal($locked->customAmounts),
                'freight_total' => $summary['freight_total'],
                'tds_amount' => $summary['tds_amount'],
                'net_payable' => $summary['net_payable'],
                'outstanding_amount' => $summary['outstanding_amount'],
            ];

            $locked->forceFill([
                'tds_percent' => $newPercent,
                'tds_amount' => $newTdsAmount,
                'outstanding_amount' => $newOutstanding,
            ])->save();

            if ($locked->tdsSnapshot !== null) {
                $locked->tdsSnapshot->forceFill([
                    'freight_basis' => $tdsBasis,
                    'calculated_rate' => $tdsResult->calculatedRate,
                    'applicable_rate' => $tdsResult->calculatedRate,
                    'tds_amount' => $newTdsAmount,
                    'matched_rule_id' => $tdsResult->matchedRuleId,
                    'rule_code' => $tdsResult->ruleCode,
                    'rule_priority' => $tdsResult->rulePriority,
                    'override_state' => false,
                    'explanation' => $tdsResult->explanation,
                ])->save();
            }

            $this->negativeBalance->reconcile($locked->fresh() ?? $locked, $actor);

            $summaryAfter = $this->calculations->summarize($locked->fresh([
                'customAmounts',
                'adjustments',
                'vouchers',
                'bookBalanceEntries',
            ]));

            $after = array_merge($before, [
                'tds_amount' => $summaryAfter['tds_amount'],
                'net_payable' => $summaryAfter['net_payable'],
                'outstanding_amount' => $summaryAfter['outstanding_amount'],
            ]);

            $locked->forceFill([
                'outstanding_amount' => $summaryAfter['outstanding_amount'],
            ])->save();

            $revision = LorryHireRevision::query()->create([
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'lorry_hire_id' => $locked->id,
                'remark' => $remark,
                'before' => $before,
                'after' => $after,
                'freight_delta' => '0.00',
                'tds_delta' => bcsub($after['tds_amount'], $before['tds_amount'], 2),
                'created_by_user_id' => $actor->id,
            ]);

            $this->accounting->postLorryHireRevised($revision, $locked, $actor);

            $this->audit->write(
                AuditAction::Updated,
                LorryHire::class,
                $locked->id,
                remark: 'Sync transporter TDS % on '.$locked->hire_number.': '.$remark,
                before: $before,
                after: $after,
            );

            return $revision;
        });
    }

    /**
     * Why TDS can no longer change on this hire (legacy canChangeTdsAmount), or null when it can.
     *
     * @param  numeric-string  $outstanding
     */
    public function tdsLockedReason(LorryHire $hire, Company $company, string $outstanding): ?string
    {
        if (bccomp($outstanding, '0.01', 2) <= 0) {
            return 'TDS is locked because this Lorry Hire is fully settled.';
        }

        $lrDate = $hire->lorryReceipt?->lr_date;
        if ($lrDate === null) {
            return null;
        }

        $timezone = is_string($company->timezone) && $company->timezone !== '' ? $company->timezone : 'Asia/Kolkata';
        $submissionDay = $this->resolvedTdsSubmissionDay($company);
        $lockMonth = CarbonImmutable::parse($lrDate->toDateString(), $timezone)
            ->startOfMonth()
            ->addMonthNoOverflow();
        $submissionDate = $lockMonth
            ->day(min($submissionDay, $lockMonth->daysInMonth))
            ->startOfDay();

        if (CarbonImmutable::now($timezone)->greaterThanOrEqualTo($submissionDate)) {
            return 'TDS is locked because the TDS submission date ('.$submissionDate->format('d M Y').') has passed.';
        }

        return null;
    }

    /**
     * Company TDS freeze day (1–28). One combined locking/submission day per Rules §37.
     */
    public function resolvedTdsSubmissionDay(Company $company): int
    {
        $day = (int) ($company->tds_submission_day ?? self::DEFAULT_TDS_SUBMISSION_DAY);

        return max(1, min(28, $day > 0 ? $day : self::DEFAULT_TDS_SUBMISSION_DAY));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: RevisionPlan, 1: list<array{
     *     lr_goods_row_id: string,
     *     rate_type: FreightRateType,
     *     rate: numeric-string,
     *     is_fixed_amount: bool,
     *     freight_amount: numeric-string,
     *     loading_weight: numeric-string,
     *     rate_semantics: FreightRateSemantics
     * }>}
     */
    private function plan(LorryHire $hire, Company $company, array $payload): array
    {
        $hire->load(['lorryReceipt.goodsRows', 'goodsLines.lrGoodsRow', 'adjustments', 'vouchers', 'bookBalanceEntries', 'customAmounts']);
        $lorryReceipt = $hire->lorryReceipt ?? throw new BrokerDomainException('Lorry Hire Bilty is unavailable.');

        $summary = $this->calculations->summarize($hire);
        $input = $this->goodsLinesInput($payload);
        $this->assertSameGoodsRows($hire, $input);

        $built = $this->goodsLines->build($lorryReceipt, $input);
        // TDS basis stays on loading-weight transporter freight (Fixed lines at entered amount).
        $tdsBasis = $this->goodsLines->freightTotal($built);

        $fixedChanged = $this->adjustments->fixedAdjustmentsDiffer($hire, $payload);
        if ($fixedChanged && ! LorryHireOperationalDelivery::isDelivered($hire)) {
            throw ValidationException::withMessages([
                'fixed_adjustments' => 'Delivery adjustments cannot be changed until the Bilty is delivered.',
            ]);
        }

        $unloading = $fixedChanged && is_array($payload['fixed_adjustments'] ?? null)
            ? (filled($payload['fixed_adjustments']['unloading_weight'] ?? null)
                // Form MT → canonical KG for freight preview (same as BrokerAdjustmentService sync).
                ? OperationalWeight::mtToKg($payload['fixed_adjustments']['unloading_weight'])
                : null)
            : $this->calculations->latestUnloadingWeight($hire);
        $afterLines = [];
        foreach ($built as $line) {
            $freight = $line['freight_amount'];
            if ($unloading !== null && ! $line['is_fixed_amount']) {
                $freight = $this->calculations->lineFreightAfterUnloading([
                    'rate_type' => $line['rate_type'],
                    'rate' => $line['rate'],
                    'loading_weight' => $line['loading_weight'],
                    'package_count' => $lorryReceipt->goodsRows->firstWhere('id', $line['lr_goods_row_id'])?->package_count,
                    'rate_semantics' => $line['rate_semantics'],
                ], $unloading);
            }

            $afterLines[] = [
                'lr_goods_row_id' => $line['lr_goods_row_id'],
                'rate_type' => $line['rate_type']->value,
                'rate' => $line['rate'],
                'freight_amount' => $freight,
            ];
        }

        $freightAfter = '0.00';
        foreach ($afterLines as $line) {
            $freightAfter = bcadd($freightAfter, $line['freight_amount'], 2);
        }

        $tdsLockedReason = $this->tdsLockedReason($hire, $company, $summary['outstanding_amount']);
        $tdsAfter = $tdsLockedReason === null
            ? $this->calculations->tdsAmountFromFreight($tdsBasis, $this->money($hire->tds_percent, 3))
            : $summary['tds_amount'];

        $customTotalAfter = $this->previewCustomAmountsTotal($hire, $payload);
        $previewAdjustments = $fixedChanged
            ? $this->adjustments->simulatedAdjustmentsForPreview($hire, $payload)
            : $hire->adjustments;
        $netAfter = $this->calculations->netPayable($freightAfter, $tdsAfter, $customTotalAfter, $previewAdjustments);
        $outstandingAfter = $this->calculations->outstandingAmount($netAfter, $hire->vouchers, $hire->bookBalanceEntries);
        $settled = bcsub($summary['net_payable'], $summary['outstanding_amount'], 2);

        $netReduced = bccomp($netAfter, $summary['net_payable'], 2) < 0;
        if ($netReduced && bccomp($outstandingAfter, '0', 2) < 0 && ! $fixedChanged
            && ! $this->linkedGroups->isHireInOpenGroup($hire)) {
            $shortfall = bcmul($outstandingAfter, '-1', 2);
            throw ValidationException::withMessages([
                'goods_lines' => 'This change reduces Net Payable ₹'.$shortfall.' below the amount already paid, adjusted or reserved. Record a recovery through Freight Adjustments instead.',
            ]);
        }

        $before = [
            'remarks' => $hire->remarks,
            'lines' => array_map(fn (LorryHireGoodsLine $line): array => [
                'lr_goods_row_id' => (string) $line->lr_goods_row_id,
                'rate_type' => $line->rate_type->value,
                'rate' => $this->money($line->rate, 4),
                'freight_amount' => $this->money($line->freight_amount),
            ], array_values($hire->goodsLines->all())),
            'custom_amounts' => $this->customAmountRows($hire),
            'custom_amounts_total' => $this->calculations->customAmountsTotal($hire->customAmounts),
            'freight_total' => $summary['freight_total'],
            'tds_amount' => $summary['tds_amount'],
            'net_payable' => $summary['net_payable'],
            'outstanding_amount' => $summary['outstanding_amount'],
        ];

        $remarks = filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : null;

        $after = [
            'remarks' => $remarks,
            'lines' => $afterLines,
            'custom_amounts' => $this->previewCustomAmountRows($hire, $payload),
            'custom_amounts_total' => $customTotalAfter,
            'freight_total' => $freightAfter,
            'tds_amount' => $tdsAfter,
            'net_payable' => $netAfter,
            'outstanding_amount' => $outstandingAfter,
        ];

        $changed = $this->hasChanges($before, $after)
            || $this->adjustments->fixedAdjustmentsDiffer($hire, $payload);

        return [[
            'before' => $before,
            'after' => $after,
            'settled_amount' => $settled,
            'reserved_voucher_amount' => $summary['active_voucher_amount'],
            'tds_locked_reason' => $tdsLockedReason,
            'changed' => $changed,
        ], $built];
    }

    /**
     * @param  RevisionSide  $before
     * @param  RevisionSide  $after
     */
    private function hasChanges(array $before, array $after): bool
    {
        if (($before['remarks'] ?? '') !== ($after['remarks'] ?? '')
            || bccomp($before['freight_total'], $after['freight_total'], 2) !== 0
            || bccomp($before['tds_amount'], $after['tds_amount'], 2) !== 0) {
            return true;
        }

        $beforeLines = array_column($before['lines'], null, 'lr_goods_row_id');
        foreach ($after['lines'] as $line) {
            $previous = $beforeLines[$line['lr_goods_row_id']] ?? null;
            if ($previous === null
                || $previous['rate_type'] !== $line['rate_type']
                || bccomp($previous['rate'], $line['rate'], 4) !== 0
                || bccomp($previous['freight_amount'], $line['freight_amount'], 2) !== 0) {
                return true;
            }
        }

        if (bccomp($before['custom_amounts_total'], $after['custom_amounts_total'], 2) !== 0) {
            return true;
        }

        if (json_encode($before['custom_amounts']) !== json_encode($after['custom_amounts'])) {
            return true;
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $input
     */
    private function assertSameGoodsRows(LorryHire $hire, array $input): void
    {
        $existing = $hire->goodsLines->pluck('lr_goods_row_id')->map(fn ($id): string => (string) $id)->sort()->values()->all();
        $submitted = collect($input)->pluck('lr_goods_row_id')->map(fn ($id): string => (string) $id)->sort()->values()->all();

        if ($existing !== $submitted) {
            throw ValidationException::withMessages([
                'goods_lines' => 'Transporter freight lines must match the goods rows of this Lorry Hire.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    private function goodsLinesInput(array $payload): array
    {
        $lines = $payload['goods_lines'] ?? [];

        return is_array($lines) ? array_values(array_filter($lines, 'is_array')) : [];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    private function customAmountsInput(array $payload): array
    {
        $rows = $payload['custom_amounts'] ?? [];

        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return numeric-string
     */
    private function previewCustomAmountsTotal(LorryHire $hire, array $payload): string
    {
        $total = '0.00';
        foreach ($this->customAmountsInput($payload) as $row) {
            if (! is_numeric($row['amount'] ?? null)) {
                continue;
            }
            $total = bcadd($total, $this->money($row['amount']), 2);
        }

        if ($this->customAmountsInput($payload) === []) {
            return $this->calculations->customAmountsTotal($hire->customAmounts);
        }

        return $total;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<RevisionCustomAmount>
     */
    private function previewCustomAmountRows(LorryHire $hire, array $payload): array
    {
        $input = $this->customAmountsInput($payload);
        if ($input === []) {
            return $this->customAmountRows($hire);
        }

        $rows = [];
        foreach ($input as $row) {
            if (! is_numeric($row['amount'] ?? null)) {
                continue;
            }
            $rows[] = [
                'id' => filled($row['id'] ?? null) ? (string) $row['id'] : null,
                'description' => trim((string) ($row['description'] ?? '')),
                'amount' => $this->money($row['amount']),
            ];
        }

        return $rows;
    }

    /**
     * @return list<RevisionCustomAmount>
     */
    private function customAmountRows(LorryHire $hire): array
    {
        $rows = [];
        foreach ($hire->customAmounts as $row) {
            /** @var numeric-string $amount */
            $amount = $this->money($row->amount);
            $rows[] = [
                'id' => $row->id,
                'description' => $row->description,
                'amount' => $amount,
            ];
        }

        return $rows;
    }

    /**
     * @return array{0: Company, 1: Branch}
     */
    private function assertEditable(LorryHire $hire, User $actor): array
    {
        $company = Company::query()->findOrFail($hire->company_id);
        $branch = Branch::query()->findOrFail($hire->branch_id);

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_LORRY_HIRE_EDIT, $company, $branch)) {
            throw new BrokerAuthorizationException('Not authorized to edit Broker Lorry Hires.');
        }

        $this->entitlementGate->assertBranchMutationAllowed($company);
        if (! $this->entitlements->isEntitled($company, SubscriptionModule::Broker)) {
            throw new BrokerDomainException('Broker module is not entitled for this company.');
        }

        $capabilities = app(CompanyCapabilityResolver::class);
        if (! $capabilities->allowsMutate($company, CompanyCapabilities::BROKER_LORRY_HIRE)) {
            throw new BrokerDomainException($capabilities->denyMessage($company, CompanyCapabilities::BROKER_LORRY_HIRE));
        }

        if ($hire->status === LorryHireStatus::Cancelled) {
            throw new BrokerDomainException('Cancelled Lorry Hires cannot be edited.');
        }

        return [$company, $branch];
    }

    /**
     * @return numeric-string
     */
    private function money(mixed $value, int $scale = 2): string
    {
        return number_format((float) ($value ?? 0), $scale, '.', '');
    }
}
