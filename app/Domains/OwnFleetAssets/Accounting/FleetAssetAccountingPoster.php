<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Accounting;

use App\Domains\Accounting\AccountingActivationLifecycleService;
use App\Domains\Accounting\AccountingPeriodService;
use App\Domains\Accounting\ChartOfAccountsBootstrapService;
use App\Domains\Accounting\CostCentreProvisioningService;
use App\Domains\Accounting\Enums\AccountingPostingStatus;
use App\Domains\Accounting\Enums\AccountingVoucherType;
use App\Domains\Accounting\Enums\AccountNature;
use App\Domains\Accounting\OperationalAccountingPoster;
use App\Domains\Accounting\SystemLedgerResolver;
use App\Domains\Accounting\VoucherPostingService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleetAssets\Enums\PurchaseReturnSettlementType;
use App\Domains\OwnFleetAssets\Enums\StockTransactionType;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\AccountingActivationState;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucher;
use App\Models\BankCashAccount;
use App\Models\Battery;
use App\Models\Branch;
use App\Models\Company;
use App\Models\GlLedger;
use App\Models\InventoryPurchase;
use App\Models\InventoryPurchaseReturn;
use App\Models\JobCard;
use App\Models\JobCardLabourCharge;
use App\Models\LorryReceipt;
use App\Models\StockMovement;
use App\Models\Trip;
use App\Models\Tyre;
use App\Models\TyreRepair;
use App\Models\TyreRetread;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceRecord;
use App\Models\VendorExpensePayment;
use App\Support\Time\CompanyBusinessClock;

/**
 * Phase 10 fleet inventory / maintenance / asset accounting bridge (§96–§105).
 *
 * Posts ONLY when Accounting entitlement is active. Operational workflows remain
 * fully functional when Accounting is disabled. Idempotent via accounting_posting_links.
 */
final class FleetAssetAccountingPoster
{
    public function __construct(
        private readonly VoucherPostingService $posting = new VoucherPostingService,
        private readonly SystemLedgerResolver $ledgers = new SystemLedgerResolver,
        private readonly AccountingPeriodService $periods = new AccountingPeriodService,
        private readonly ChartOfAccountsBootstrapService $coa = new ChartOfAccountsBootstrapService,
        private readonly CostCentreProvisioningService $costCentres = new CostCentreProvisioningService,
        private readonly OperationalAccountingPoster $operational = new OperationalAccountingPoster,
    ) {}

    /**
     * Auto-post only when Accounting subscription is mutable and activation cutover
     * state is active (not expired). Purchasing Accounting does not authorize silent
     * historical inventory reposting — dates before cutover stay for explicit catch-up.
     */
    public function shouldAutoPost(Company $company): bool
    {
        if (! app(CompanyCapabilityResolver::class)
            ->allowsMutate($company, CompanyCapabilities::ACCOUNTING)) {
            return false;
        }

        $state = app(AccountingActivationLifecycleService::class)->ensureCutoverState($company);

        return $state->last_expired_at === null;
    }

    /**
     * Operational source dates before cutover must not auto-post into GL
     * (opening stock / historical inventory is handled by cutover / catch-up).
     */
    public function isPostableOperationalDate(Company $company, string $transactionDate): bool
    {
        if (! $this->shouldAutoPost($company)) {
            return false;
        }

        $state = AccountingActivationState::query()
            ->where('company_id', $company->id)
            ->first();

        if ($state === null) {
            return false;
        }

        return $transactionDate >= $state->cutover_date->toDateString();
    }

    private function mayAutoPost(Company $company, string $transactionDate, bool $allowBypass): bool
    {
        if ($allowBypass) {
            return true;
        }

        return $this->isPostableOperationalDate($company, $transactionDate);
    }

    public function hasPostedLink(Company $company, string $sourceType, string $sourceId, ?string $purpose = null): bool
    {
        return AccountingPostingLink::query()
            ->where('company_id', $company->id)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->when($purpose !== null, fn ($q) => $q->where('posting_purpose', $purpose))
            ->where('status', AccountingPostingStatus::Posted->value)
            ->exists();
    }

    /**
     * Purchase receipt: Dr Inventory (+ Input GST) / Cr Vendor Payables. Never expense.
     */
    public function postInventoryPurchaseReceived(InventoryPurchase $purchase, User $actor, bool $allowBypass = false): void
    {
        $company = Company::query()->findOrFail($purchase->company_id);
        if (! $this->mayAutoPost($company, $purchase->receipt_date->toDateString(), $allowBypass)) {
            return;
        }

        $branch = $purchase->branch_id !== null
            ? Branch::query()->find($purchase->branch_id)
            : null;
        $this->prepare($company);

        $purchase->loadMissing('items');
        $taxableInventory = $this->money(bcadd(
            FleetDecimal::scale($purchase->taxableAmount(), 4),
            FleetDecimal::scale($purchase->additional_charges, 4),
            4,
        ));
        $cgst = $this->money($purchase->cgst_amount);
        $sgst = $this->money($purchase->sgst_amount);
        $igst = $this->money($purchase->igst_amount);
        $gstTotal = $this->money($purchase->gst_amount);
        $roundOff = $this->money($purchase->round_off_amount ?? '0');
        $total = $this->money($purchase->total_amount);
        $itcEligible = (bool) ($purchase->itc_eligible ?? true);

        $inventoryValue = $itcEligible
            ? $taxableInventory
            : $this->money(bcadd($taxableInventory, $gstTotal, 2));

        if (bccomp($total, '0', 2) !== 1) {
            return;
        }

        $zero = $this->zeroAmount();
        $inventory = $this->ledgers->requireByName($company, 'Spare Parts Inventory');
        $payable = $this->ledgers->requireByName($company, 'Vendor Payables');

        $lines = [
            ['gl_ledger_id' => $inventory->id, 'debit_amount' => $inventoryValue, 'credit_amount' => $zero, 'narration' => 'Spare parts purchase '.$purchase->purchase_number],
        ];

        if ($itcEligible) {
            if (bccomp($cgst, '0', 2) === 1) {
                $lines[] = ['gl_ledger_id' => $this->ledgers->requireByName($company, 'Input CGST')->id, 'debit_amount' => $cgst, 'credit_amount' => $zero, 'narration' => 'Input CGST'];
            }
            if (bccomp($sgst, '0', 2) === 1) {
                $lines[] = ['gl_ledger_id' => $this->ledgers->requireByName($company, 'Input SGST')->id, 'debit_amount' => $sgst, 'credit_amount' => $zero, 'narration' => 'Input SGST'];
            }
            if (bccomp($igst, '0', 2) === 1) {
                $lines[] = ['gl_ledger_id' => $this->ledgers->requireByName($company, 'Input IGST')->id, 'debit_amount' => $igst, 'credit_amount' => $zero, 'narration' => 'Input IGST'];
            }
        }

        if (bccomp($roundOff, '0', 2) === 1) {
            $lines[] = ['gl_ledger_id' => $this->ledgers->requireByName($company, 'Round Off')->id, 'debit_amount' => $roundOff, 'credit_amount' => $zero, 'narration' => 'Round off '.$purchase->purchase_number];
        } elseif (bccomp($roundOff, '0', 2) === -1) {
            $lines[] = ['gl_ledger_id' => $this->ledgers->requireByName($company, 'Round Off')->id, 'debit_amount' => $zero, 'credit_amount' => bcmul($roundOff, '-1', 2), 'narration' => 'Round off '.$purchase->purchase_number];
        }

        $lines[] = ['gl_ledger_id' => $payable->id, 'debit_amount' => $zero, 'credit_amount' => $total, 'narration' => 'Vendor payable '.($purchase->supplier_invoice_number ?: $purchase->purchase_number)];

        $this->postOperational(
            company: $company,
            actor: $actor,
            header: [
                'voucher_type' => AccountingVoucherType::Purchase,
                'voucher_date' => $purchase->receipt_date->toDateString(),
                'narration' => 'Inventory purchase '.$purchase->purchase_number,
                'branch_id' => $branch?->id,
                'source_type' => InventoryPurchase::class,
                'source_id' => $purchase->id,
                'posting_purpose' => 'inventory_purchase_received',
            ],
            lines: $lines,
            branch: $branch,
            allowControlledCorrection: $allowBypass,
        );
    }

    public function reverseInventoryPurchase(InventoryPurchase $purchase, User $actor, string $remark): void
    {
        $company = Company::query()->findOrFail($purchase->company_id);
        $this->reverseBySource(
            $company,
            InventoryPurchase::class,
            $purchase->id,
            'inventory_purchase_received',
            $actor,
            $remark,
        );
    }

    public function reverseVendorPayment(VendorExpensePayment $payment, User $actor, string $remark): void
    {
        $company = Company::query()->findOrFail($payment->company_id);
        $this->reverseBySource(
            $company,
            VendorExpensePayment::class,
            $payment->id,
            'vendor_expense_payment',
            $actor,
            $remark,
        );
    }

    /**
     * Purchase return: reverse inventory + GST / reduce vendor payable.
     */
    public function postInventoryPurchaseReturn(InventoryPurchaseReturn $return, InventoryPurchase $purchase, User $actor, bool $allowBypass = false): void
    {
        $company = Company::query()->findOrFail($return->company_id);
        if (! $allowBypass && ! $this->shouldAutoPost($company)) {
            return;
        }

        $branchId = $return->branch_id ?? $purchase->branch_id;
        $branch = $branchId !== null ? Branch::query()->find($branchId) : null;
        $this->prepare($company);

        $total = $this->money($return->total_amount);
        if (bccomp($total, '0', 2) !== 1) {
            return;
        }

        $inventoryValue = $this->money($return->inventory_value_amount ?? $return->subtotal_amount);
        $valuationDifference = $this->money($return->valuation_difference_amount ?? '0');
        $itcEligible = (bool) ($purchase->itc_eligible ?? true);
        $cgst = $itcEligible ? $this->money($return->cgst_amount) : $this->zeroAmount();
        $sgst = $itcEligible ? $this->money($return->sgst_amount) : $this->zeroAmount();
        $igst = $itcEligible ? $this->money($return->igst_amount) : $this->zeroAmount();

        $zero = $this->zeroAmount();
        $inventory = $this->ledgers->requireByName($company, 'Spare Parts Inventory');
        $payable = $this->ledgers->requireByName($company, 'Vendor Payables');

        $lines = [
            ['gl_ledger_id' => $payable->id, 'debit_amount' => $total, 'credit_amount' => $zero, 'narration' => 'Purchase return '.$return->return_number],
            ['gl_ledger_id' => $inventory->id, 'debit_amount' => $zero, 'credit_amount' => $inventoryValue, 'narration' => 'Return inventory at weighted-average value'],
        ];

        if (bccomp($valuationDifference, '0', 2) === 1) {
            $writeOff = $this->ledgers->requireByName($company, 'Stock Adjustment & Write-off');
            $lines[] = [
                'gl_ledger_id' => $writeOff->id,
                'debit_amount' => $valuationDifference,
                'credit_amount' => $zero,
                'narration' => 'Purchase return valuation difference (original cost vs inventory)',
            ];
        }

        if (bccomp($cgst, '0', 2) === 1) {
            $lines[] = ['gl_ledger_id' => $this->ledgers->requireByName($company, 'Input CGST')->id, 'debit_amount' => $zero, 'credit_amount' => $cgst, 'narration' => 'Reverse Input CGST'];
        }
        if (bccomp($sgst, '0', 2) === 1) {
            $lines[] = ['gl_ledger_id' => $this->ledgers->requireByName($company, 'Input SGST')->id, 'debit_amount' => $zero, 'credit_amount' => $sgst, 'narration' => 'Reverse Input SGST'];
        }
        if (bccomp($igst, '0', 2) === 1) {
            $lines[] = ['gl_ledger_id' => $this->ledgers->requireByName($company, 'Input IGST')->id, 'debit_amount' => $zero, 'credit_amount' => $igst, 'narration' => 'Reverse Input IGST'];
        }

        $this->postOperational(
            company: $company,
            actor: $actor,
            header: [
                'voucher_type' => AccountingVoucherType::DebitNote,
                'voucher_date' => $return->return_date->toDateString(),
                'narration' => 'Inventory purchase return '.$return->return_number,
                'branch_id' => $branch?->id,
                'source_type' => InventoryPurchaseReturn::class,
                'source_id' => $return->id,
                'posting_purpose' => 'inventory_purchase_return',
            ],
            lines: $lines,
            branch: $branch,
            allowControlledCorrection: $allowBypass,
        );

        $this->postInventoryPurchaseReturnRefund($return, $actor, $branch, $allowBypass);
    }

    /**
     * Cash or bank refund after a purchase return: Debit Cash/Bank, Credit Vendor Payables.
     */
    private function postInventoryPurchaseReturnRefund(
        InventoryPurchaseReturn $return,
        User $actor,
        ?Branch $branch,
        bool $allowBypass,
    ): void {
        if (! in_array($return->settlement_type, [
            PurchaseReturnSettlementType::CashRefund,
            PurchaseReturnSettlementType::BankRefund,
        ], true)) {
            return;
        }

        $company = Company::query()->findOrFail($return->company_id);
        $amount = $this->money($return->total_amount);
        if (bccomp($amount, '0', 2) !== 1) {
            return;
        }

        $zero = $this->zeroAmount();
        $payable = $this->ledgers->requireByName($company, 'Vendor Payables');
        $cashOrBank = $this->resolveCashOrBank(
            $company,
            $return->bank_cash_account_id,
            $return->settlement_type === PurchaseReturnSettlementType::CashRefund ? 'cash' : 'bank',
        );

        $this->postOperational(
            company: $company,
            actor: $actor,
            header: [
                'voucher_type' => AccountingVoucherType::Receipt,
                'voucher_date' => $return->return_date->toDateString(),
                'narration' => 'Purchase return refund '.$return->return_number,
                'branch_id' => $branch?->id,
                'source_type' => InventoryPurchaseReturn::class,
                'source_id' => $return->id,
                'posting_purpose' => 'inventory_purchase_return_refund',
            ],
            lines: [
                ['gl_ledger_id' => $cashOrBank->id, 'debit_amount' => $amount, 'credit_amount' => $zero, 'narration' => 'Supplier refund received'],
                ['gl_ledger_id' => $payable->id, 'debit_amount' => $zero, 'credit_amount' => $amount, 'narration' => 'Clear vendor debit after refund'],
            ],
            branch: $branch,
            allowControlledCorrection: $allowBypass,
        );
    }

    /**
     * Stock consumption (issue / first asset install / adjustment decrease):
     * Dr Vehicle Maintenance Expense (or Write-off) / Cr Spare Parts Inventory.
     */
    public function postStockConsumption(
        StockMovement $movement,
        User $actor,
        ?string $vehicleId = null,
        ?Trip $trip = null,
        bool $allowBypass = false,
    ): void {
        $company = Company::query()->findOrFail($movement->company_id);
        if (! $allowBypass && ! $this->shouldAutoPost($company)) {
            return;
        }

        $type = $movement->transaction_type;
        if (! in_array($type, [
            StockTransactionType::JobCardIssue,
            StockTransactionType::DirectMaintenanceIssue,
            StockTransactionType::AssetInstallation,
            StockTransactionType::StockAdjustmentDecrease,
            StockTransactionType::Scrap,
            StockTransactionType::Disposal,
        ], true)) {
            return;
        }

        $amount = $this->money($movement->total_value);
        if (bccomp($amount, '0', 2) !== 1) {
            return;
        }

        $branch = $movement->branch_id !== null
            ? Branch::query()->find($movement->branch_id)
            : null;
        $this->prepare($company);

        $zero = $this->zeroAmount();
        $inventory = $this->ledgers->requireByName($company, 'Spare Parts Inventory');
        $expenseName = in_array($type, [
            StockTransactionType::StockAdjustmentDecrease,
            StockTransactionType::Scrap,
            StockTransactionType::Disposal,
        ], true)
            ? 'Stock Adjustment & Write-off'
            : 'Vehicle Maintenance Expense';
        $expense = $this->ledgers->requireByName($company, $expenseName);

        $this->postOperational(
            company: $company,
            actor: $actor,
            header: [
                'voucher_type' => AccountingVoucherType::Journal,
                'voucher_date' => $movement->transaction_date->toDateString(),
                'narration' => 'Stock '.$type->value.' '.$movement->id,
                'branch_id' => $branch?->id,
                'source_type' => StockMovement::class,
                'source_id' => $movement->id,
                'posting_purpose' => 'stock_issue',
            ],
            lines: [
                ['gl_ledger_id' => $expense->id, 'debit_amount' => $amount, 'credit_amount' => $zero, 'narration' => 'Inventory consumption'],
                ['gl_ledger_id' => $inventory->id, 'debit_amount' => $zero, 'credit_amount' => $amount, 'narration' => 'Reduce spare parts inventory'],
            ],
            branch: $branch,
            allowControlledCorrection: $allowBypass,
            vehicleId: $vehicleId,
            journey: $trip,
        );
    }

    /**
     * Unused parts return: Dr Inventory / Cr Maintenance Expense (original issue valuation).
     */
    public function postStockReturn(
        StockMovement $movement,
        User $actor,
        ?string $vehicleId = null,
        ?Trip $trip = null,
        bool $allowBypass = false,
    ): void {
        $company = Company::query()->findOrFail($movement->company_id);
        if (! $allowBypass && ! $this->shouldAutoPost($company)) {
            return;
        }

        if ($movement->transaction_type !== StockTransactionType::JobCardReturn
            && $movement->transaction_type !== StockTransactionType::AssetRemoval) {
            return;
        }

        // AssetRemoval returning to stock after install should reverse prior consumption
        // only when it reverses an earlier AssetInstallation expense — handled via purpose link.
        if ($movement->transaction_type === StockTransactionType::AssetRemoval) {
            return;
        }

        $amount = $this->money($movement->total_value);
        if (bccomp($amount, '0', 2) !== 1) {
            return;
        }

        $branch = $movement->branch_id !== null
            ? Branch::query()->find($movement->branch_id)
            : null;
        $this->prepare($company);

        $zero = $this->zeroAmount();
        $inventory = $this->ledgers->requireByName($company, 'Spare Parts Inventory');
        $expense = $this->ledgers->requireByName($company, 'Vehicle Maintenance Expense');

        $this->postOperational(
            company: $company,
            actor: $actor,
            header: [
                'voucher_type' => AccountingVoucherType::Journal,
                'voucher_date' => $movement->transaction_date->toDateString(),
                'narration' => 'Stock return '.$movement->id,
                'branch_id' => $branch?->id,
                'source_type' => StockMovement::class,
                'source_id' => $movement->id,
                'posting_purpose' => 'stock_return',
            ],
            lines: [
                ['gl_ledger_id' => $inventory->id, 'debit_amount' => $amount, 'credit_amount' => $zero, 'narration' => 'Return unused parts to inventory'],
                ['gl_ledger_id' => $expense->id, 'debit_amount' => $zero, 'credit_amount' => $amount, 'narration' => 'Reverse maintenance consumption'],
            ],
            branch: $branch,
            allowControlledCorrection: $allowBypass,
            vehicleId: $vehicleId,
            journey: $trip,
        );
    }

    /**
     * Opening stock and standalone tyre/battery store receipts capitalize inventory
     * against Capital. Purchase Register receipts already post through the purchase voucher.
     */
    public function postOpeningOrStandaloneInventoryReceipt(
        StockMovement $movement,
        User $actor,
        bool $allowBypass = false,
    ): void {
        $company = Company::query()->findOrFail($movement->company_id);
        if (! $allowBypass && ! $this->shouldAutoPost($company)) {
            return;
        }

        $purpose = $this->inventoryReceiptPostingPurpose($movement);
        if ($purpose === null) {
            return;
        }

        $amount = $this->money($movement->total_value);
        if (bccomp($amount, '0', 2) !== 1) {
            return;
        }

        $branch = $movement->branch_id !== null
            ? Branch::query()->find($movement->branch_id)
            : null;
        $this->prepare($company);

        $zero = $this->zeroAmount();
        $inventory = $this->ledgers->requireByName($company, 'Spare Parts Inventory');
        $capital = $this->ledgers->requireByName($company, 'Capital');

        $this->postOperational(
            company: $company,
            actor: $actor,
            header: [
                'voucher_type' => AccountingVoucherType::Journal,
                'voucher_date' => $movement->transaction_date->toDateString(),
                'narration' => 'Inventory receipt '.$movement->transaction_type->value.' '.$movement->id,
                'branch_id' => $branch?->id,
                'source_type' => StockMovement::class,
                'source_id' => $movement->id,
                'posting_purpose' => $purpose,
            ],
            lines: [
                ['gl_ledger_id' => $inventory->id, 'debit_amount' => $amount, 'credit_amount' => $zero, 'narration' => 'Capitalize stock on hand'],
                ['gl_ledger_id' => $capital->id, 'debit_amount' => $zero, 'credit_amount' => $amount, 'narration' => 'Opening or standalone asset intake'],
            ],
            branch: $branch,
            allowControlledCorrection: $allowBypass,
        );
    }

    public function inventoryReceiptPostingPurpose(StockMovement $movement): ?string
    {
        if ($movement->transaction_type === StockTransactionType::OpeningStock) {
            return 'opening_stock';
        }

        if ($movement->transaction_type === StockTransactionType::PurchaseReceipt
            && in_array($movement->source_type, [Tyre::class, Battery::class], true)) {
            return 'serialized_store_receipt';
        }

        return null;
    }

    public function postStockAdjustmentIncrease(StockMovement $movement, User $actor, bool $allowBypass = false): void
    {
        $company = Company::query()->findOrFail($movement->company_id);
        if (! $allowBypass && ! $this->shouldAutoPost($company)) {
            return;
        }

        if ($movement->transaction_type !== StockTransactionType::StockAdjustmentIncrease) {
            return;
        }

        $amount = $this->money($movement->total_value);
        if (bccomp($amount, '0', 2) !== 1) {
            return;
        }

        $branch = $movement->branch_id !== null
            ? Branch::query()->find($movement->branch_id)
            : null;
        $this->prepare($company);

        $zero = $this->zeroAmount();
        $inventory = $this->ledgers->requireByName($company, 'Spare Parts Inventory');
        $writeOff = $this->ledgers->requireByName($company, 'Stock Adjustment & Write-off');

        $this->postOperational(
            company: $company,
            actor: $actor,
            header: [
                'voucher_type' => AccountingVoucherType::Journal,
                'voucher_date' => $movement->transaction_date->toDateString(),
                'narration' => 'Stock adjustment increase '.$movement->id,
                'branch_id' => $branch?->id,
                'source_type' => StockMovement::class,
                'source_id' => $movement->id,
                'posting_purpose' => 'stock_adjustment',
            ],
            lines: [
                ['gl_ledger_id' => $inventory->id, 'debit_amount' => $amount, 'credit_amount' => $zero, 'narration' => 'Physical count increase'],
                ['gl_ledger_id' => $writeOff->id, 'debit_amount' => $zero, 'credit_amount' => $amount, 'narration' => 'Stock adjustment gain'],
            ],
            branch: $branch,
            allowControlledCorrection: $allowBypass,
        );
    }

    /**
     * Quick / preventive / corrective / breakdown maintenance labour & external service.
     * Parts are posted separately via stock consumption. Never double-posts parts.
     */
    public function postVehicleMaintenanceFinalized(VehicleMaintenanceRecord $record, User $actor, bool $allowBypass = false): void
    {
        $company = Company::query()->findOrFail($record->company_id);
        if (! $allowBypass && ! $this->shouldAutoPost($company)) {
            return;
        }

        $branch = Branch::query()->findOrFail($record->branch_id);
        $this->prepare($company);

        $payable = $this->money(bcadd(
            bcadd(FleetDecimal::scale($record->labour_charges, 2), FleetDecimal::scale($record->external_service_charges, 2), 2),
            FleetDecimal::scale($record->other_charges, 2),
            2,
        ));

        if (bccomp($payable, '0', 2) !== 1) {
            return;
        }

        $zero = $this->zeroAmount();
        $expense = $this->ledgers->requireByName($company, 'Vehicle Maintenance Expense');
        $creditLedger = $this->resolveMaintenanceCreditLedger($company, $record);
        $voucherType = match ($record->expense_attribution) {
            'driver_paid' => AccountingVoucherType::Journal,
            'company_direct' => AccountingVoucherType::Payment,
            default => AccountingVoucherType::Purchase,
        };

        $trip = $record->trip_id !== null
            ? Trip::query()->where('company_id', $company->id)->whereKey($record->trip_id)->first()
            : null;

        $this->postOperational(
            company: $company,
            actor: $actor,
            header: [
                'voucher_type' => $voucherType,
                'voucher_date' => $record->completed_date?->toDateString()
                    ?? $record->maintenance_date?->toDateString()
                    ?? CompanyBusinessClock::today($company),
                'narration' => 'Vehicle maintenance '.$record->record_number,
                'branch_id' => $branch->id,
                'source_type' => VehicleMaintenanceRecord::class,
                'source_id' => $record->id,
                'posting_purpose' => 'vehicle_maintenance_finalized',
            ],
            lines: [
                ['gl_ledger_id' => $expense->id, 'debit_amount' => $payable, 'credit_amount' => $zero, 'narration' => 'Maintenance labour/service'],
                ['gl_ledger_id' => $creditLedger->id, 'debit_amount' => $zero, 'credit_amount' => $payable, 'narration' => 'Maintenance settlement'],
            ],
            branch: $branch,
            allowControlledCorrection: $allowBypass,
            vehicleId: $record->vehicle_id,
            journey: $trip,
        );
    }

    public function reverseVehicleMaintenance(VehicleMaintenanceRecord $record, User $actor, string $remark): void
    {
        $company = Company::query()->findOrFail($record->company_id);
        $this->reverseBySource(
            $company,
            VehicleMaintenanceRecord::class,
            $record->id,
            'vehicle_maintenance_finalized',
            $actor,
            $remark,
        );
    }

    /**
     * Job Card external labour/service/other charges only — parts already posted at issue.
     */
    public function postJobCardExternalCharges(JobCard $jobCard, User $actor, bool $allowBypass = false): void
    {
        $company = Company::query()->findOrFail($jobCard->company_id);
        if (! $allowBypass && ! $this->shouldAutoPost($company)) {
            return;
        }

        $branch = Branch::query()->findOrFail($jobCard->branch_id);
        $this->prepare($company);

        $externalLabour = $this->money((string) JobCardLabourCharge::query()
            ->where('job_card_id', $jobCard->id)
            ->whereNull('deleted_at')
            ->where('charge_type', 'external_labour')
            ->where('is_estimated_only', false)
            ->sum('actual_amount'));

        $payable = $this->money(bcadd(
            bcadd(FleetDecimal::scale($jobCard->actual_external_service_cost, 2), FleetDecimal::scale($jobCard->actual_other_cost, 2), 2),
            $externalLabour,
            2,
        ));

        if (bccomp($payable, '0', 2) !== 1) {
            return;
        }

        $zero = $this->zeroAmount();
        $expense = $this->ledgers->requireByName($company, 'Vehicle Maintenance Expense');
        $creditLedger = $this->resolveJobCardCreditLedger($company, $jobCard);
        $voucherType = $jobCard->expense_attribution === 'driver_paid'
            ? AccountingVoucherType::Journal
            : ($jobCard->payment_status === 'paid'
                ? AccountingVoucherType::Payment
                : AccountingVoucherType::Purchase);

        $trip = $jobCard->trip_id !== null
            ? Trip::query()->where('company_id', $company->id)->whereKey($jobCard->trip_id)->first()
            : null;

        $this->postOperational(
            company: $company,
            actor: $actor,
            header: [
                'voucher_type' => $voucherType,
                'voucher_date' => $jobCard->completed_date?->toDateString()
                    ?? CompanyBusinessClock::today($company),
                'narration' => 'Job Card '.$jobCard->job_card_number.' external charges',
                'branch_id' => $branch->id,
                'source_type' => JobCard::class,
                'source_id' => $jobCard->id,
                'posting_purpose' => 'job_card_external_charges',
            ],
            lines: [
                ['gl_ledger_id' => $expense->id, 'debit_amount' => $payable, 'credit_amount' => $zero, 'narration' => 'External workshop charges'],
                ['gl_ledger_id' => $creditLedger->id, 'debit_amount' => $zero, 'credit_amount' => $payable, 'narration' => 'Job Card settlement'],
            ],
            branch: $branch,
            allowControlledCorrection: $allowBypass,
            vehicleId: $jobCard->vehicle_id,
            journey: $trip,
        );
    }

    public function reverseJobCard(JobCard $jobCard, User $actor, string $remark): void
    {
        $company = Company::query()->findOrFail($jobCard->company_id);
        $this->reverseBySource(
            $company,
            JobCard::class,
            $jobCard->id,
            'job_card_external_charges',
            $actor,
            $remark,
        );
    }

    public function postTyreRetreadExpense(TyreRetread $retread, User $actor, bool $allowBypass = false): void
    {
        $this->postAssetSideExpense(
            companyId: $retread->company_id,
            branchId: $retread->branch_id,
            vehicleId: null,
            amount: (string) $retread->retread_cost,
            sourceType: TyreRetread::class,
            sourceId: $retread->id,
            purpose: 'tyre_retread',
            narration: 'Tyre retread '.$retread->id,
            voucherDate: ($retread->received_date ?? $retread->dispatch_date)->toDateString(),
            vendorPartyId: $retread->vendor_party_id,
            bankCashAccountId: null,
            actor: $actor,
            allowBypass: $allowBypass,
        );
    }

    public function postTyreRepairExpense(TyreRepair $repair, User $actor, bool $allowBypass = false): void
    {
        $this->postAssetSideExpense(
            companyId: $repair->company_id,
            branchId: $repair->branch_id,
            vehicleId: null,
            amount: (string) $repair->cost,
            sourceType: TyreRepair::class,
            sourceId: $repair->id,
            purpose: 'tyre_repair',
            narration: 'Tyre repair '.$repair->id,
            voucherDate: $repair->repair_date->toDateString(),
            vendorPartyId: $repair->vendor_party_id,
            bankCashAccountId: null,
            actor: $actor,
            allowBypass: $allowBypass,
        );
    }

    public function postAssetDisposalRecovery(
        Company $company,
        ?Branch $branch,
        User $actor,
        string $sourceType,
        string $sourceId,
        string $recoveryAmount,
        ?string $bankCashAccountId,
        ?string $voucherDate,
        string $narration,
        bool $allowBypass = false,
    ): void {
        if (! $allowBypass && ! $this->shouldAutoPost($company)) {
            return;
        }

        $amount = $this->money($recoveryAmount);
        if (bccomp($amount, '0', 2) !== 1) {
            return;
        }

        $this->prepare($company);
        $zero = $this->zeroAmount();
        $recovery = $this->ledgers->requireByName($company, 'Asset Disposal & Scrap Recovery');
        $debit = $this->resolveCashOrBank($company, $bankCashAccountId, 'cash');

        $this->postOperational(
            company: $company,
            actor: $actor,
            header: [
                'voucher_type' => AccountingVoucherType::Receipt,
                'voucher_date' => $voucherDate ?? CompanyBusinessClock::today($company),
                'narration' => $narration,
                'branch_id' => $branch?->id,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'posting_purpose' => 'asset_disposal',
            ],
            lines: [
                ['gl_ledger_id' => $debit->id, 'debit_amount' => $amount, 'credit_amount' => $zero, 'narration' => 'Disposal recovery received'],
                ['gl_ledger_id' => $recovery->id, 'debit_amount' => $zero, 'credit_amount' => $amount, 'narration' => 'Asset scrap/sale recovery'],
            ],
            branch: $branch,
            allowControlledCorrection: $allowBypass,
        );
    }

    /**
     * Settle vendor payment created from fleet purchase / maintenance / job card.
     */
    public function postVendorPayment(VendorExpensePayment $payment, User $actor): void
    {
        $company = Company::query()->findOrFail($payment->company_id);
        $allowBypass = ($payment->inventory_purchase_id !== null
                && $this->hasPostedLink($company, InventoryPurchase::class, $payment->inventory_purchase_id, 'inventory_purchase_received'))
            || ($payment->maintenance_record_id !== null
                && $this->hasPostedLink($company, VehicleMaintenanceRecord::class, $payment->maintenance_record_id, 'vehicle_maintenance_finalized'))
            || ($payment->job_card_id !== null
                && $this->hasPostedLink($company, JobCard::class, $payment->job_card_id, 'job_card_external_charges'));

        $this->operational->postVendorExpensePayment($payment, $actor, allowBypass: $allowBypass);
    }

    /**
     * Mark tyre initial cost recognized after first install expense posts.
     */
    public function recognizeSerializedAssetInstall(
        StockMovement $movement,
        User $actor,
        Tyre|Battery $asset,
        ?string $vehicleId,
        bool $allowBypass = false,
    ): void {
        if ($asset->initial_cost_recognized) {
            return;
        }

        $this->postStockConsumption($movement, $actor, $vehicleId, null, $allowBypass);
        // Always mark recognized so later Accounting activation cannot re-expense the same install.
        $asset->forceFill(['initial_cost_recognized' => true])->save();
    }

    /**
     * @param  numeric-string|string  $amount
     */
    private function postAssetSideExpense(
        string $companyId,
        ?string $branchId,
        ?string $vehicleId,
        string $amount,
        string $sourceType,
        string $sourceId,
        string $purpose,
        string $narration,
        ?string $voucherDate,
        ?string $vendorPartyId,
        ?string $bankCashAccountId,
        User $actor,
        bool $allowBypass,
    ): void {
        $company = Company::query()->findOrFail($companyId);
        if (! $allowBypass && ! $this->shouldAutoPost($company)) {
            return;
        }

        $money = $this->money($amount);
        if (bccomp($money, '0', 2) !== 1) {
            return;
        }

        $branch = $branchId !== null ? Branch::query()->find($branchId) : null;
        $this->prepare($company);

        $zero = $this->zeroAmount();
        $expense = $this->ledgers->requireByName($company, 'Vehicle Maintenance Expense');
        $credit = $vendorPartyId !== null
            ? $this->ledgers->requireByName($company, 'Vendor Payables')
            : $this->resolveCashOrBank($company, $bankCashAccountId, 'cash');

        $this->postOperational(
            company: $company,
            actor: $actor,
            header: [
                'voucher_type' => $vendorPartyId !== null ? AccountingVoucherType::Purchase : AccountingVoucherType::Payment,
                'voucher_date' => $voucherDate ?? CompanyBusinessClock::today($company),
                'narration' => $narration,
                'branch_id' => $branch?->id,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'posting_purpose' => $purpose,
            ],
            lines: [
                ['gl_ledger_id' => $expense->id, 'debit_amount' => $money, 'credit_amount' => $zero, 'narration' => $narration],
                ['gl_ledger_id' => $credit->id, 'debit_amount' => $zero, 'credit_amount' => $money, 'narration' => 'Asset side expense settlement'],
            ],
            branch: $branch,
            allowControlledCorrection: $allowBypass,
            vehicleId: $vehicleId,
        );
    }

    private function resolveMaintenanceCreditLedger(Company $company, VehicleMaintenanceRecord $record): GlLedger
    {
        return match ($record->expense_attribution) {
            'driver_paid' => $this->ledgers->requireByName($company, 'Driver Advances'),
            'company_direct' => $this->resolveCashOrBank($company, $record->bank_cash_account_id ?? null, 'cash'),
            default => $this->ledgers->requireByName($company, 'Vendor Payables'),
        };
    }

    private function resolveJobCardCreditLedger(Company $company, JobCard $jobCard): GlLedger
    {
        if ($jobCard->expense_attribution === 'driver_paid') {
            return $this->ledgers->requireByName($company, 'Driver Advances');
        }

        if ($jobCard->payment_status === 'paid') {
            return $this->ledgers->requireByName($company, 'Cash');
        }

        return $this->ledgers->requireByName($company, 'Vendor Payables');
    }

    private function resolveCashOrBank(Company $company, mixed $bankCashAccountId, mixed $paymentMode): GlLedger
    {
        $accountId = filled($bankCashAccountId) ? trim((string) $bankCashAccountId) : null;
        if ($accountId !== null) {
            $linked = GlLedger::query()
                ->where('company_id', $company->id)
                ->where('bank_cash_account_id', $accountId)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->first();
            if ($linked !== null) {
                return $linked;
            }

            $bankAccount = BankCashAccount::query()
                ->where('company_id', $company->id)
                ->whereKey($accountId)
                ->whereNull('deleted_at')
                ->first();
            if ($bankAccount !== null) {
                $isCash = strtolower((string) $bankAccount->account_kind) === 'cash';

                return $this->ledgers->requireByName($company, $isCash ? 'Cash' : 'Bank');
            }
        }

        $mode = strtolower(trim((string) ($paymentMode ?? '')));
        if ($mode === 'cash' || ($accountId === null && $mode === '')) {
            return $this->ledgers->requireByName($company, 'Cash');
        }

        return $this->ledgers->requireByName($company, 'Bank');
    }

    /**
     * @param  array{
     *     voucher_type: AccountingVoucherType,
     *     voucher_date: string,
     *     narration: string,
     *     branch_id?: string|null,
     *     source_type?: string|null,
     *     source_id?: string|null,
     *     posting_purpose?: string|null,
     * }  $header
     * @param  list<array{gl_ledger_id: string, debit_amount: numeric-string, credit_amount: numeric-string, narration: string}>  $lines
     */
    private function postOperational(
        Company $company,
        User $actor,
        array $header,
        array $lines,
        ?Branch $branch = null,
        bool $allowControlledCorrection = false,
        ?string $vehicleId = null,
        Trip|LorryReceipt|null $journey = null,
    ): AccountingVoucher {
        return $this->posting->postManual(
            company: $company,
            actor: $actor,
            header: $header,
            lines: $this->allocateCostCentres($company, $lines, $branch, $vehicleId, $journey),
            branch: $branch,
            allowControlledCorrection: $allowControlledCorrection,
        );
    }

    /**
     * @param  list<array{gl_ledger_id: string, debit_amount: numeric-string, credit_amount: numeric-string, narration: string, cost_centre_id?: string|null}>  $lines
     * @return list<array{gl_ledger_id: string, debit_amount: numeric-string, credit_amount: numeric-string, narration: string, cost_centre_id?: string|null}>
     */
    private function allocateCostCentres(
        Company $company,
        array $lines,
        ?Branch $branch,
        ?string $vehicleId,
        Trip|LorryReceipt|null $journey,
    ): array {
        if ($lines === [] || ($branch === null && $vehicleId === null && $journey === null)) {
            return $lines;
        }

        $centreId = null;
        if ($journey instanceof Trip) {
            $centreId = $this->costCentres->ensureForTrip($company, $journey)->id;
        } elseif (filled($vehicleId)) {
            $vehicle = Vehicle::query()
                ->where('company_id', $company->id)
                ->whereKey($vehicleId)
                ->first();
            if ($vehicle !== null && $vehicle->ownership === VehicleOwnership::Own) {
                $centreId = $this->costCentres->ensureForVehicle($company, $vehicle)->id;
            }
        }

        if ($centreId === null && $branch !== null) {
            $centreId = $this->costCentres->ensureForBranch($company, $branch)->id;
        }

        if ($centreId === null) {
            return $lines;
        }

        $ledgerIds = array_values(array_unique(array_map(
            static fn (array $line): string => $line['gl_ledger_id'],
            $lines,
        )));

        $natures = GlLedger::query()
            ->where('company_id', $company->id)
            ->whereIn('id', $ledgerIds)
            ->pluck('nature', 'id');

        foreach ($lines as $index => $line) {
            if (filled($line['cost_centre_id'] ?? null)) {
                continue;
            }

            $nature = $natures[$line['gl_ledger_id']] ?? null;
            $natureValue = $nature instanceof AccountNature ? $nature : AccountNature::tryFrom((string) $nature);
            if ($natureValue === AccountNature::Income || $natureValue === AccountNature::Expense) {
                $lines[$index]['cost_centre_id'] = $centreId;
            }
        }

        return $lines;
    }

    private function reverseBySource(
        Company $company,
        string $sourceType,
        string $sourceId,
        string $purpose,
        User $actor,
        string $remark,
    ): void {
        $link = AccountingPostingLink::query()
            ->where('company_id', $company->id)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('posting_purpose', $purpose)
            ->where('status', AccountingPostingStatus::Posted->value)
            ->first();

        if ($link?->accounting_voucher_id === null) {
            return;
        }

        $voucher = AccountingVoucher::query()->find($link->accounting_voucher_id);
        if ($voucher === null || $voucher->status->value === 'reversed') {
            return;
        }

        $this->posting->reverse($voucher, $actor, $remark, allowControlledCorrection: true);
        $link->forceFill(['status' => AccountingPostingStatus::Reversed])->save();
    }

    private function prepare(Company $company): void
    {
        $this->coa->ensureDefaults($company);
        $this->periods->ensureCurrentFinancialYear($company);
    }

    /**
     * @return numeric-string
     */
    private function money(mixed $value): string
    {
        return number_format((float) ($value ?? 0), 2, '.', '');
    }

    /**
     * @return numeric-string
     */
    private function zeroAmount(): string
    {
        return '0.00';
    }
}
