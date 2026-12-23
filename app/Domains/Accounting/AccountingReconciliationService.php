<?php

namespace App\Domains\Accounting;

use App\Domains\Accounting\Enums\AccountingPostingStatus;
use App\Domains\Broker\Enums\BrokerAdjustmentType;
use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Enums\LorryHireStatus;
use App\Domains\CustomerInvoice\CustomerInvoiceDeletionEligibility;
use App\Domains\CustomerInvoice\Enums\CustomerInvoiceSource;
use App\Domains\OwnFleetAssets\Enums\JobCardStatus;
use App\Domains\OwnFleetAssets\Enums\MaintenanceStatus;
use App\Domains\OwnFleetAssets\Enums\StockTransactionType;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Enums\PartloadMainChallanStatus;
use App\Models\AccountingActivationState;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucher;
use App\Models\Branch;
use App\Models\BrokerAdjustment;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoicePayment;
use App\Models\Company;
use App\Models\DriverAdvanceEntry;
use App\Models\GeneralExpense;
use App\Models\GlLedger;
use App\Models\JobCard;
use App\Models\JobCardLabourCharge;
use App\Models\LorryHire;
use App\Models\LorryHireCustomAmount;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use App\Models\PartloadDeliveryReceipt;
use App\Models\PartloadMainChallan;
use App\Models\StockMovement;
use App\Models\StoreStockBalance;
use App\Models\SubscriptionInvoice;
use App\Models\TransporterBookBalanceEntry;
use App\Models\TransporterVoucher;
use App\Models\TripExpense;
use App\Models\TyreRepair;
use App\Models\TyreRetread;
use App\Models\VehicleMaintenanceRecord;
use App\Models\VendorExpensePayment;

/**
 * Operational balances vs General Ledger reconciliation + voucher source drill-down (§30).
 */
final class AccountingReconciliationService
{
    public function __construct(
        private readonly AccountingWorkspaceService $workspace = new AccountingWorkspaceService,
        private readonly CustomerInvoiceDeletionEligibility $customerInvoiceDeletionEligibility = new CustomerInvoiceDeletionEligibility,
        private readonly AccountingActivationLifecycleService $activation = new AccountingActivationLifecycleService,
    ) {}

    /**
     * @return array{
     *     balances: list<array{
     *         key: string,
     *         label: string,
     *         operational_amount: string,
     *         gl_amount: string,
     *         variance: string,
     *         reconciled: bool,
     *         explanation: string
     *     }>,
     *     profitability: array{
     *         operational_revenue: string,
     *         gl_income: string,
     *         operational_expenses: string,
     *         gl_expenses: string,
     *         operational_profit: string,
     *         gl_net_profit: string,
     *         profit_variance: string,
     *         explanation: string
     *     },
     *     unposted_operational_count: int,
     *     cutover_date: string|null
     * }
     */
    public function reconcile(
        Company $company,
        ?Branch $branch = null,
        ?string $fromDate = null,
        ?string $toDate = null,
    ): array {
        $this->workspace->bootstrap($company);
        $state = AccountingActivationState::query()->where('company_id', $company->id)->first();
        $catchup = $this->activation->catchUpPreview($company);
        $unposted = (int) $catchup['unposted_count'];

        $opSummary = $this->activation->operationalCutoverSummary($company);

        $glReceivables = $this->glSignedBalance($company, 'Customer Receivables');
        $glTransporterPayables = $this->glCreditBalance($company, 'Transporter Payables');
        $glVendorPayables = $this->glCreditBalance($company, 'Vendor Payables');
        $glDriverAdvances = $this->glSignedBalance($company, 'Driver Advances');
        $glInventory = $this->glSignedBalance($company, 'Spare Parts Inventory');
        $operationalInventory = $this->money(StoreStockBalance::query()
            ->where('company_id', $company->id)
            ->sum('total_value'));

        $rows = [
            $this->buildBalanceRow(
                'customer_receivables',
                'Customer Receivables',
                $opSummary['customer_receivables'],
                $glReceivables,
                $unposted,
                $state,
            ),
            $this->buildBalanceRow(
                'transporter_payables',
                'Transporter Payables',
                $opSummary['transporter_payables'],
                $glTransporterPayables,
                $unposted,
                $state,
            ),
            $this->buildBalanceRow(
                'vendor_payables',
                'Vendor Payables',
                $opSummary['vendor_payables'],
                $glVendorPayables,
                $unposted,
                $state,
            ),
            $this->buildBalanceRow(
                'driver_advances',
                'Driver Advances',
                $opSummary['driver_advances'],
                $glDriverAdvances,
                $unposted,
                $state,
            ),
            $this->buildBalanceRow(
                'spare_parts_inventory',
                'Spare Parts Inventory',
                $operationalInventory,
                $glInventory,
                $unposted,
                $state,
            ),
        ];

        $pnl = $this->workspace->profitAndLoss($company, $fromDate, $toDate, $branch);

        $operationalRevenue = $this->computeOperationalRevenue($company);
        $operationalExpenses = $this->computeOperationalExpenses($company);
        $operationalProfit = bcsub($operationalRevenue, $operationalExpenses, 2);
        $glProfit = $this->money($pnl['net_profit']);
        $profitVariance = bcsub($operationalProfit, $glProfit, 2);

        $profitExplanation = bccomp($profitVariance, '0.00', 2) === 0
            ? 'Operational profitability reconciles with General Ledger P&L.'
            : ($unposted > 0
                ? "{$unposted} operational event(s) occurred while Accounting was inactive or pre-cutover; run catch-up if within active period."
                : 'Variance reflects pre-cutover operational history, manual GL journal adjustments, or non-operational Indirect Expenses (e.g. SaaS subscription invoices).');

        return [
            'balances' => $rows,
            'profitability' => [
                'operational_revenue' => $operationalRevenue,
                'gl_income' => $this->money($pnl['total_income']),
                'operational_expenses' => $operationalExpenses,
                'gl_expenses' => $this->money($pnl['total_expenses']),
                'operational_profit' => $operationalProfit,
                'gl_net_profit' => $glProfit,
                'profit_variance' => $profitVariance,
                'explanation' => $profitExplanation,
            ],
            'unposted_operational_count' => $unposted,
            'cutover_date' => $state?->cutover_date->toDateString(),
        ];
    }

    /**
     * Resolve authoritative operational/platform source document link for a posted voucher (§30).
     *
     * @return array{source_type: string, source_id: string, posting_purpose: string, label: string, url: string|null}|null
     */
    public function sourceDocumentDrillDown(
        Company $company,
        AccountingVoucher $voucher,
        bool $maySeeFreight,
    ): ?array {
        if (! $maySeeFreight) {
            return null;
        }

        /** @var AccountingPostingLink|null $link */
        $link = AccountingPostingLink::query()
            ->where('company_id', $company->id)
            ->where('accounting_voucher_id', $voucher->id)
            ->where('status', AccountingPostingStatus::Posted->value)
            ->first();

        if ($link === null) {
            return null;
        }

        [$label, $url] = match ($link->source_type) {
            BrokerInvoice::class, 'broker_invoice' => [
                $this->customerInvoiceSourceLabel($company, $link->source_id),
                route('branch.broker.invoices.show', [$link->source_id], absolute: false),
            ],
            BrokerInvoicePayment::class, 'broker_invoice_payment' => [
                'Broker Invoice Receipt',
                null,
            ],
            LorryHire::class, 'lorry_hire' => [
                'Broker Lorry Hire',
                route('branch.broker.lorry-hires.show', [$link->source_id], absolute: false),
            ],
            BrokerAdjustment::class, 'broker_adjustment', TransporterVoucher::class, 'transporter_voucher' => [
                'Broker Lorry Hire / Voucher',
                null,
            ],
            TransporterBookBalanceEntry::class, 'transporter_book_balance_entry' => [
                'Transporter Book Balance',
                route('branch.broker.transporter-balances.index', array_filter([
                    'transporter_party_id' => TransporterBookBalanceEntry::query()
                        ->where('company_id', $company->id)
                        ->whereKey($link->source_id)
                        ->value('transporter_party_id'),
                ]), absolute: false),
            ],
            PartloadChallan::class, 'partload_challan' => [
                'Partload Challan',
                route('branch.partload.challans.show', [$link->source_id], absolute: false),
            ],
            PartloadMainChallan::class, 'partload_main_challan' => [
                'Partload Main Challan',
                route('branch.partload.main-challans.show', [$link->source_id], absolute: false),
            ],
            PartloadDeliveryReceipt::class, 'partload_dr' => [
                'Partload Delivery Receipt',
                route('branch.partload.delivery-receipts.show', [$link->source_id], absolute: false),
            ],
            LorryReceipt::class, 'partload_paid_lr' => [
                'Partload Paid Bilty',
                route('branch.partload.bilties.show', [$link->source_id], absolute: false),
            ],
            TripExpense::class, 'trip_expense' => ['OwnFleet Trip Expense', null],
            VendorExpensePayment::class, 'vendor_expense_payment' => ['OwnFleet Vendor Payment', null],
            DriverAdvanceEntry::class, 'driver_advance' => ['OwnFleet Driver Advance Entry', null],
            SubscriptionInvoice::class, 'subscription_invoice' => ['Platform Subscription Expense', null],
            default => [class_basename($link->source_type), null],
        };

        return [
            'source_type' => $link->source_type,
            'source_id' => $link->source_id,
            'posting_purpose' => $link->posting_purpose,
            'label' => $label,
            'url' => $url,
        ];
    }

    /**
     * @return array{
     *     key: string,
     *     label: string,
     *     operational_amount: string,
     *     gl_amount: string,
     *     variance: string,
     *     reconciled: bool,
     *     explanation: string
     * }
     */
    private function buildBalanceRow(
        string $key,
        string $label,
        string $operationalAmount,
        string $glAmount,
        int $unpostedCount,
        ?AccountingActivationState $state,
    ): array {
        $op = $this->money($operationalAmount);
        $gl = $this->money($glAmount);
        $variance = bcsub($op, $gl, 2);
        $reconciled = bccomp($variance, '0.00', 2) === 0;

        $explanation = $reconciled
            ? 'Operational ledger and General Ledger reconcile cleanly.'
            : ($unpostedCount > 0
                ? "Variance may include {$unpostedCount} unposted operational event(s) awaiting catch-up."
                : ($state !== null && $state->opening_voucher_id === null
                    ? 'Pre-cutover balances have not been brought into GL via Opening Balance Cutover yet.'
                    : 'Variance stems from manual GL entries, tax adjustments, or pre-cutover history.'));

        return [
            'key' => $key,
            'label' => $label,
            'operational_amount' => $op,
            'gl_amount' => $gl,
            'variance' => $variance,
            'reconciled' => $reconciled,
            'explanation' => $explanation,
        ];
    }

    private function glSignedBalance(Company $company, string $ledgerName): string
    {
        $ledger = GlLedger::query()->where('company_id', $company->id)->where('name', $ledgerName)->whereNull('deleted_at')->first();
        if ($ledger === null) {
            return '0.00';
        }

        $stmt = $this->workspace->ledgerStatement($company, $ledger, '1970-01-01', null, null);

        return bcsub($stmt['closing_debit'], $stmt['closing_credit'], 2);
    }

    private function glCreditBalance(Company $company, string $ledgerName): string
    {
        $ledger = GlLedger::query()->where('company_id', $company->id)->where('name', $ledgerName)->whereNull('deleted_at')->first();
        if ($ledger === null) {
            return '0.00';
        }

        $stmt = $this->workspace->ledgerStatement($company, $ledger, '1970-01-01', null, null);

        return bcsub($stmt['closing_credit'], $stmt['closing_debit'], 2);
    }

    /**
     * @return numeric-string
     */
    private function computeOperationalRevenue(Company $company): string
    {
        $brokerRev = $this->money(BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value)
            ->whereNull('deleted_at')
            ->sum('taxable_total'));

        $partloadPaidRev = $this->money(LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('workflow_context', 'partload')
            ->where('freight_payment_term', PartloadFreightPaymentTerm::Paid->value)
            ->where('status', '!=', 'cancelled')
            ->whereNull('deleted_at')
            ->sum('freight_total'));

        $partloadDrRev = '0.00';
        PartloadDeliveryReceipt::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->get(['final_amount', 'gst_amount'])
            ->each(function (PartloadDeliveryReceipt $dr) use (&$partloadDrRev): void {
                $final = $this->money($dr->final_amount);
                $gst = $this->money($dr->gst_amount);
                $taxable = bccomp($final, $gst, 2) === 1 ? bcsub($final, $gst, 2) : $final;
                $partloadDrRev = bcadd($partloadDrRev, $taxable, 2);
            });

        $agentChallanRev = '0.00';
        PartloadChallan::query()
            ->where('company_id', $company->id)
            ->whereIn('status', PartloadChallanStatus::occupyingValues())
            ->whereNotNull('to_account_party_id')
            ->whereNull('deleted_at')
            ->get(['to_pay_amount', 'crossing_freight'])
            ->each(function (PartloadChallan $challan) use (&$agentChallanRev): void {
                $agentChallanRev = bcadd(
                    $agentChallanRev,
                    bcadd($this->money($challan->to_pay_amount), $this->money($challan->crossing_freight), 2),
                    2,
                );
            });
        PartloadMainChallan::query()
            ->where('company_id', $company->id)
            ->whereIn('status', [PartloadMainChallanStatus::Created->value, PartloadMainChallanStatus::Dispatched->value])
            ->whereNotNull('to_account_party_id')
            ->whereNull('deleted_at')
            ->get(['to_pay_amount', 'crossing_freight'])
            ->each(function (PartloadMainChallan $main) use (&$agentChallanRev): void {
                $agentChallanRev = bcadd(
                    $agentChallanRev,
                    bcadd($this->money($main->to_pay_amount), $this->money($main->crossing_freight), 2),
                    2,
                );
            });

        $deductions = $this->money(
            BrokerInvoicePayment::query()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->sum('deduction_amount'),
        );

        $grossRevenue = bcadd(
            $brokerRev,
            bcadd(
                bcadd($partloadPaidRev, $partloadDrRev, 2),
                $agentChallanRev,
                2,
            ),
            2,
        );

        return bcsub($grossRevenue, $deductions, 2);
    }

    /**
     * @return numeric-string
     */
    private function computeOperationalExpenses(Company $company): string
    {
        $hireCost = $this->money(LorryHire::query()
            ->where('company_id', $company->id)
            ->where('status', '!=', LorryHireStatus::Cancelled->value)
            ->whereNull('deleted_at')
            ->sum('freight_total'));

        $hireCustomCost = $this->money(LorryHireCustomAmount::query()
            ->where('company_id', $company->id)
            ->whereHas('lorryHire', fn ($q) => $q->where('status', '!=', LorryHireStatus::Cancelled->value)->whereNull('deleted_at'))
            ->sum('amount'));

        $adjustmentCost = '0.00';
        BrokerAdjustment::query()
            ->where('company_id', $company->id)
            ->where('type', '!=', BrokerAdjustmentType::UnloadingWeight->value)
            ->whereNull('deleted_at')
            ->whereHas('lorryHire', fn ($q) => $q->where('status', '!=', LorryHireStatus::Cancelled->value)->whereNull('deleted_at'))
            ->get(['type', 'amount'])
            ->each(function (BrokerAdjustment $adj) use (&$adjustmentCost): void {
                $amt = $this->money($adj->amount);
                $isExpenseIncrease = in_array($adj->type, [BrokerAdjustmentType::Detention, BrokerAdjustmentType::Deviation], true);
                $adjustmentCost = $isExpenseIncrease
                    ? bcadd($adjustmentCost, $amt, 2)
                    : bcsub($adjustmentCost, $amt, 2);
            });

        $tripCost = $this->money(TripExpense::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->sum('amount'));

        $generalCost = $this->money(GeneralExpense::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->sum('amount'));

        $subscriptionCost = '0.00';
        SubscriptionInvoice::query()
            ->where('company_id', $company->id)
            ->where('document_type', 'tax_invoice')
            ->whereIn('status', [
                SubscriptionInvoice::STATUS_APPROVED,
                SubscriptionInvoice::STATUS_ISSUED,
                SubscriptionInvoice::STATUS_EMAILED,
            ])
            ->get(['taxable_amount', 'amount'])
            ->each(function (SubscriptionInvoice $invoice) use (&$subscriptionCost): void {
                $taxable = $this->money($invoice->taxable_amount ?: $invoice->amount);
                $subscriptionCost = bcadd($subscriptionCost, $taxable, 2);
            });

        $fleetCost = $this->computeFleetOperationalExpenses($company);

        $challanCost = '0.00';
        PartloadChallan::query()
            ->where('company_id', $company->id)
            ->whereIn('status', PartloadChallanStatus::occupyingValues())
            ->whereNull('deleted_at')
            ->get([
                'to_account_party_id',
                'truck_freight',
                'labour_charge',
                'kat',
                'home_delivery_charge',
                'crossing_freight',
                'cartage_dalali_pf',
                'cash_payment',
            ])
            ->each(function (PartloadChallan $challan) use (&$challanCost): void {
                $challanCost = bcadd(
                    $challanCost,
                    $this->recognizedMovementCost(
                        $challan->to_account_party_id,
                        $challan->truck_freight,
                        $challan->labour_charge,
                        $challan->kat,
                        $challan->home_delivery_charge,
                        '0.00',
                        $challan->crossing_freight,
                        $challan->cartage_dalali_pf,
                        $challan->cash_payment,
                    ),
                    2,
                );
            });

        $mainChallanCost = '0.00';
        PartloadMainChallan::query()
            ->where('company_id', $company->id)
            ->whereIn('status', [PartloadMainChallanStatus::Created->value, PartloadMainChallanStatus::Dispatched->value])
            ->whereNull('deleted_at')
            ->get([
                'to_account_party_id',
                'truck_freight',
                'labour_charge',
                'kat',
                'home_delivery_charge',
                'other_charge',
                'crossing_freight',
                'cartage_dalali_pf',
                'cash_paid',
            ])
            ->each(function (PartloadMainChallan $main) use (&$mainChallanCost): void {
                $mainChallanCost = bcadd(
                    $mainChallanCost,
                    $this->recognizedMovementCost(
                        $main->to_account_party_id,
                        $main->truck_freight,
                        $main->labour_charge,
                        $main->kat,
                        $main->home_delivery_charge,
                        $main->other_charge,
                        $main->crossing_freight,
                        $main->cartage_dalali_pf,
                        $main->cash_paid,
                    ),
                    2,
                );
            });

        return bcadd(
            bcadd(
                bcadd(bcadd($hireCost, $hireCustomCost, 2), $adjustmentCost, 2),
                bcadd($tripCost, bcadd($challanCost, $mainChallanCost, 2), 2),
                2,
            ),
            bcadd(bcadd($generalCost, $subscriptionCost, 2), $fleetCost, 2),
            2,
        );
    }

    /**
     * @return numeric-string
     */
    private function computeFleetOperationalExpenses(Company $company): string
    {
        $consumption = '0.00';
        StockMovement::query()
            ->where('company_id', $company->id)
            ->whereIn('transaction_type', [
                StockTransactionType::JobCardIssue->value,
                StockTransactionType::DirectMaintenanceIssue->value,
                StockTransactionType::AssetInstallation->value,
                StockTransactionType::StockAdjustmentDecrease->value,
                StockTransactionType::Scrap->value,
                StockTransactionType::Disposal->value,
                StockTransactionType::JobCardReturn->value,
            ])
            ->get(['transaction_type', 'total_value'])
            ->each(function (StockMovement $movement) use (&$consumption): void {
                $amount = $this->money($movement->total_value);
                $consumption = $movement->transaction_type === StockTransactionType::JobCardReturn
                    ? bcsub($consumption, $amount, 2)
                    : bcadd($consumption, $amount, 2);
            });

        $maintenance = '0.00';
        VehicleMaintenanceRecord::query()
            ->where('company_id', $company->id)
            ->where('status', MaintenanceStatus::Completed->value)
            ->whereNull('deleted_at')
            ->get(['labour_charges', 'external_service_charges', 'other_charges'])
            ->each(function (VehicleMaintenanceRecord $record) use (&$maintenance): void {
                $maintenance = bcadd(
                    $maintenance,
                    bcadd(
                        bcadd($this->money($record->labour_charges), $this->money($record->external_service_charges), 2),
                        $this->money($record->other_charges),
                        2,
                    ),
                    2,
                );
            });

        $jobCards = '0.00';
        JobCard::query()
            ->where('company_id', $company->id)
            ->where('status', JobCardStatus::Completed->value)
            ->whereNull('deleted_at')
            ->get(['id', 'actual_external_service_cost', 'actual_other_cost'])
            ->each(function (JobCard $jobCard) use (&$jobCards): void {
                $externalLabour = $this->money((string) JobCardLabourCharge::query()
                    ->where('job_card_id', $jobCard->id)
                    ->whereNull('deleted_at')
                    ->where('charge_type', 'external_labour')
                    ->where('is_estimated_only', false)
                    ->sum('actual_amount'));
                $jobCards = bcadd(
                    $jobCards,
                    bcadd(
                        bcadd($this->money($jobCard->actual_external_service_cost), $this->money($jobCard->actual_other_cost), 2),
                        $externalLabour,
                        2,
                    ),
                    2,
                );
            });

        $repairs = $this->money(TyreRepair::query()
            ->where('company_id', $company->id)
            ->where('cost', '>', 0)
            ->whereNull('deleted_at')
            ->sum('cost'));
        $retreads = $this->money(TyreRetread::query()
            ->where('company_id', $company->id)
            ->whereNotNull('received_date')
            ->where('retread_cost', '>', 0)
            ->whereNull('deleted_at')
            ->sum('retread_cost'));

        return bcadd(
            bcadd($consumption, $maintenance, 2),
            bcadd($jobCards, bcadd($repairs, $retreads, 2), 2),
            2,
        );
    }

    /**
     * @return numeric-string
     */
    private function recognizedMovementCost(
        mixed $toAccountPartyId,
        mixed $truckFreight,
        mixed $labourCharge,
        mixed $kat,
        mixed $homeDeliveryCharge,
        mixed $otherCharge,
        mixed $crossingFreight,
        mixed $cartageDalaliPf,
        mixed $cashFallback,
    ): string {
        $extras = bcadd(
            bcadd($this->money($labourCharge), $this->money($kat), 2),
            bcadd(
                bcadd($this->money($homeDeliveryCharge), $this->money($otherCharge), 2),
                bcadd($this->money($crossingFreight), $this->money($cartageDalaliPf), 2),
                2,
            ),
            2,
        );
        $freightPlusExtras = bcadd($this->money($truckFreight), $extras, 2);

        if (filled($toAccountPartyId) || bccomp($freightPlusExtras, '0.00', 2) === 1) {
            return $freightPlusExtras;
        }

        return bccomp($this->money($cashFallback), '0.00', 2) === 1
            ? $this->money($cashFallback)
            : '0.00';
    }

    private function customerInvoiceSourceLabel(Company $company, string $invoiceId): string
    {
        $invoice = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->whereKey($invoiceId)
            ->first();

        if ($invoice === null) {
            return 'Broker Customer Invoice';
        }

        return match ($this->customerInvoiceDeletionEligibility->displaySource($invoice)) {
            CustomerInvoiceSource::Partload => 'Partload Customer Invoice',
            CustomerInvoiceSource::OwnFleet => 'Own Fleet Customer Invoice',
            default => 'Broker Customer Invoice',
        };
    }

    /**
     * @return numeric-string
     */
    private function money(mixed $value): string
    {
        /** @var numeric-string $formatted */
        $formatted = number_format((float) ($value ?? 0), 2, '.', '');

        return $formatted;
    }
}
