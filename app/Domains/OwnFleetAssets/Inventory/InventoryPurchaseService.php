<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Inventory;

use App\Domains\Document\DocumentAttachmentService;
use App\Domains\Document\DocumentParentTypes;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Support\MasterAccess;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\OwnFleetAssets\Accounting\FleetAssetAccountingPoster;
use App\Domains\OwnFleetAssets\Enums\BatteryStatus;
use App\Domains\OwnFleetAssets\Enums\PurchaseGstType;
use App\Domains\OwnFleetAssets\Enums\PurchasePaymentStatus;
use App\Domains\OwnFleetAssets\Enums\PurchaseReturnSettlementType;
use App\Domains\OwnFleetAssets\Enums\SparePartClassification;
use App\Domains\OwnFleetAssets\Enums\StockTransactionType;
use App\Domains\OwnFleetAssets\Enums\TyreStatus;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use App\Domains\OwnFleetAssets\Support\FleetDocumentNumberGenerator;
use App\Domains\Rbac\PermissionCodes;
use App\Models\BankCashAccount;
use App\Models\Battery;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FleetStore;
use App\Models\InventoryPurchase;
use App\Models\InventoryPurchaseItem;
use App\Models\InventoryPurchaseReturn;
use App\Models\InventoryPurchaseReturnItem;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\SparePart;
use App\Models\StoreStockBalance;
use App\Models\Tyre;
use App\Models\User;
use App\Models\VendorExpensePayment;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Spare parts & asset inventory purchasing, purchase returns, and vendor settlement (§83–§87).
 */
final class InventoryPurchaseService
{
    public function __construct(
        private readonly FleetAssetAccess $fleetAccess = new FleetAssetAccess,
        private readonly MasterAccess $masterAccess = new MasterAccess,
        private readonly StockLedgerService $stockLedger = new StockLedgerService,
        private readonly FleetDocumentNumberGenerator $numbers = new FleetDocumentNumberGenerator,
        private readonly DocumentAttachmentService $attachments = new DocumentAttachmentService,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly FreightAmountPresentation $freightPresentation = new FreightAmountPresentation,
        private readonly FleetAssetAccountingPoster $accounting = new FleetAssetAccountingPoster,
        private readonly PurchaseGstResolver $gstResolver = new PurchaseGstResolver,
        private readonly PurchasedSerializedAssetRegistrar $serializedAssets = new PurchasedSerializedAssetRegistrar,
    ) {}

    /**
     * @param  array{
     *     search?: string|null,
     *     store_id?: string|null,
     *     supplier_party_id?: string|null,
     *     payment_status?: string|null,
     *     status?: string|null,
     *     from_date?: string|null,
     *     to_date?: string|null,
     *     asset_category?: string|null,
     * }  $filters
     * @return LengthAwarePaginator<int, InventoryPurchase>
     */
    public function paginate(User $actor, Company $company, ?Branch $branch, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_VIEW,
            'spare_parts_inventory',
            requireMutation: false,
        );

        $accessibleBranchIds = $this->fleetAccess->accessibleBranchIds($actor, $company);

        $query = InventoryPurchase::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->with(['store', 'supplier', 'items.sparePart', 'returns', 'payments'])
            ->orderByDesc('receipt_date')
            ->orderByDesc('created_at');

        if ($accessibleBranchIds !== null) {
            $query->whereHas('store', function ($sq) use ($accessibleBranchIds): void {
                $sq->where(function ($sub) use ($accessibleBranchIds): void {
                    $sub->whereNull('branch_id')->orWhereIn('branch_id', $accessibleBranchIds);
                });
            });
        }

        if (filled($filters['search'] ?? null)) {
            $pattern = CaseInsensitiveLike::containsPattern(trim((string) $filters['search']));
            $query->where(function ($q) use ($pattern): void {
                $q->whereRaw('LOWER(purchase_number) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(supplier_invoice_number) LIKE ?', [$pattern])
                    ->orWhereHas('supplier', fn ($sq) => $sq->whereRaw('LOWER(name) LIKE ?', [$pattern]));
            });
        }

        if (filled($filters['store_id'] ?? null)) {
            $query->where('store_id', (string) $filters['store_id']);
        }
        if (filled($filters['supplier_party_id'] ?? null)) {
            $query->where('supplier_party_id', (string) $filters['supplier_party_id']);
        }
        if (filled($filters['payment_status'] ?? null)) {
            $query->where('payment_status', (string) $filters['payment_status']);
        }
        if (filled($filters['status'] ?? null)) {
            $query->where('status', (string) $filters['status']);
        }
        if (filled($filters['from_date'] ?? null)) {
            $query->where('receipt_date', '>=', (string) $filters['from_date']);
        }
        if (filled($filters['to_date'] ?? null)) {
            $query->where('receipt_date', '<=', (string) $filters['to_date']);
        }
        if (filled($filters['asset_category'] ?? null)) {
            $category = (string) $filters['asset_category'];
            $query->whereHas('items', function ($itemQuery) use ($category): void {
                $itemQuery->where(function ($inner) use ($category): void {
                    $inner->where('classification_snapshot', $category)
                        ->orWhereHas('sparePart', fn ($partQuery) => $partQuery->where('part_classification', $category));
                });
            });
        }

        return $query->paginate($perPage);
    }

    /**
     * Record a spare parts purchase receipt atomically (§83–§85, §89).
     *
     * @param  array{
     *     store_id: string,
     *     supplier_party_id: string,
     *     purchase_number?: string|null,
     *     supplier_invoice_number?: string|null,
     *     supplier_invoice_date?: string|null,
     *     receipt_date?: string|null,
     *     gst_type?: string|null,
     *     gst_inclusive?: bool|null,
     *     place_of_supply?: string|null,
     *     discount_amount?: numeric-string|float|int|null,
     *     additional_charges?: numeric-string|float|int|null,
     *     round_off_amount?: numeric-string|float|int|null,
     *     payment_status?: string|null,
     *     paid_amount?: numeric-string|float|int|null,
     *     bank_cash_account_id?: string|null,
     *     remarks?: string|null,
     *     items: list<array{
     *         spare_part_id: string,
     *         quantity: numeric-string|float|int,
     *         unit_rate: numeric-string|float|int,
     *         discount_amount?: numeric-string|float|int|null,
     *         gst_rate_percent?: numeric-string|float|int|null,
     *         warranty_months?: int|null,
     *         remarks?: string|null,
     *         units?: list<array<string, mixed>>,
     *         serialized_specs?: list<array<string, mixed>>,
     *     }>,
     * }  $payload
     */
    public function createPurchase(
        User $actor,
        Company $company,
        ?Branch $branch,
        array $payload,
        ?UploadedFile $invoiceFile = null,
    ): InventoryPurchase {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_PURCHASE,
            'spare_parts_inventory',
            requireMutation: true,
        );

        /** @var FleetStore|null $store */
        $store = FleetStore::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->find((string) $payload['store_id']);

        if ($store === null || ! $store->is_active) {
            throw ValidationException::withMessages(['store_id' => 'Selected store is invalid or inactive.']);
        }
        $this->fleetAccess->assertStoreAccessible($actor, $company, $resolvedBranch, $store);

        $supplier = $this->assertValidVendor($company, (string) $payload['supplier_party_id']);
        $supplierInvoiceNo = trim((string) ($payload['supplier_invoice_number'] ?? ''));
        $normalizedInvoice = $supplierInvoiceNo !== '' ? strtoupper($supplierInvoiceNo) : null;

        if ($normalizedInvoice !== null) {
            $duplicate = InventoryPurchase::query()
                ->where('company_id', $company->id)
                ->where('supplier_party_id', $supplier->id)
                ->where('supplier_invoice_normalized', $normalizedInvoice)
                ->where('status', '!=', 'cancelled')
                ->whereNull('deleted_at')
                ->exists();

            if ($duplicate) {
                throw ValidationException::withMessages([
                    'supplier_invoice_number' => "Duplicate supplier invoice [{$supplierInvoiceNo}] already recorded for [{$supplier->name}].",
                ]);
            }
        }

        $invoiceDate = filled($payload['supplier_invoice_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['supplier_invoice_date'])->toDateString()
            : null;
        $receiptDate = filled($payload['receipt_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['receipt_date'])->toDateString()
            : CompanyBusinessClock::today($company);

        $gstResolution = $this->gstResolver->resolve(
            $company,
            $resolvedBranch,
            $supplier,
            filled($payload['gst_type'] ?? null) ? (string) $payload['gst_type'] : null,
            filled($payload['place_of_supply'] ?? null) ? (string) $payload['place_of_supply'] : null,
        );
        $gstType = $gstResolution['gst_type'];
        $gstInclusive = (bool) ($payload['gst_inclusive'] ?? false);
        $headerDiscount = FleetDecimal::scale((string) ($payload['discount_amount'] ?? '0'), 2);
        $additionalCharges = FleetDecimal::scale((string) ($payload['additional_charges'] ?? '0'), 2);
        $roundOff = FleetDecimal::scale((string) ($payload['round_off_amount'] ?? '0'), 2);

        if (bccomp($headerDiscount, '0.00', 2) === -1 || bccomp($additionalCharges, '0.00', 2) === -1) {
            throw ValidationException::withMessages(['additional_charges' => 'Discount and additional charges cannot be negative.']);
        }

        $rawItems = $payload['items'];
        if ($rawItems === []) {
            throw ValidationException::withMessages(['items' => 'At least one purchase line item is required.']);
        }

        $preparedLines = [];
        $grossSubtotal = '0.00';
        $lineDiscountSum = '0.00';

        foreach ($rawItems as $idx => $itemInput) {
            /** @var SparePart|null $part */
            $part = SparePart::query()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->find((string) $itemInput['spare_part_id']);

            if ($part === null || ! $part->is_active) {
                throw ValidationException::withMessages(["items.{$idx}.spare_part_id" => 'Selected spare part is invalid or inactive.']);
            }

            $qty = $this->stockLedger->normalizePositiveQty($part, (string) $itemInput['quantity']);
            $rate = FleetDecimal::scale((string) $itemInput['unit_rate'], 4);
            if (bccomp($rate, '0.0000', 4) === -1) {
                throw ValidationException::withMessages(["items.{$idx}.unit_rate" => 'Purchase rate cannot be negative.']);
            }

            $lineGross = FleetDecimal::round(bcmul($qty, $rate, 10), 2);
            $lineDiscount = FleetDecimal::scale((string) ($itemInput['discount_amount'] ?? '0'), 2);
            if (bccomp($lineDiscount, '0.00', 2) === -1 || bccomp($lineDiscount, $lineGross, 2) === 1) {
                throw ValidationException::withMessages(["items.{$idx}.discount_amount" => 'Line discount cannot exceed line amount.']);
            }

            $lineNet = bcsub($lineGross, $lineDiscount, 2);
            $gstPct = $gstType === PurchaseGstType::None
                ? '0.000'
                : FleetDecimal::scale((string) ($itemInput['gst_rate_percent'] ?? $part->gst_rate_percent), 3);

            if (bccomp($gstPct, '0.000', 3) === -1 || bccomp($gstPct, '100.000', 3) === 1) {
                throw ValidationException::withMessages(["items.{$idx}.gst_rate_percent" => 'GST rate must be between 0 and 100%.']);
            }

            $lineTaxable = $this->exclusiveTaxableAmount($lineNet, $gstPct, $gstInclusive, $gstType);

            $warrantyMonths = isset($itemInput['warranty_months'])
                ? max(0, (int) $itemInput['warranty_months'])
                : null;

            $units = $this->normalizeSerializedUnits($part, $qty, $itemInput, $idx);

            $preparedLines[] = [
                'part' => $part,
                'quantity' => $qty,
                'unit_rate' => $rate,
                'line_gross' => $lineGross,
                'line_discount' => $lineDiscount,
                'line_taxable_raw' => $lineTaxable,
                'line_net_raw' => $lineNet,
                'gst_rate_percent' => $gstPct,
                'warranty_months' => $warrantyMonths,
                'warranty_expiry_date' => $warrantyMonths !== null && $warrantyMonths > 0
                    ? CarbonImmutable::parse($receiptDate)->addMonths($warrantyMonths)->toDateString()
                    : null,
                'remarks' => filled($itemInput['remarks'] ?? null) ? trim((string) $itemInput['remarks']) : null,
                'units' => $units,
            ];

            $grossSubtotal = bcadd($grossSubtotal, $lineGross, 2);
            $lineDiscountSum = bcadd($lineDiscountSum, $lineDiscount, 2);
        }

        $totalDiscount = bcadd($lineDiscountSum, $headerDiscount, 2);
        $taxableAfterLineDiscount = '0.00';
        foreach ($preparedLines as $preparedLine) {
            $taxableAfterLineDiscount = bcadd($taxableAfterLineDiscount, $preparedLine['line_taxable_raw'], 2);
        }
        if (bccomp($headerDiscount, $taxableAfterLineDiscount, 2) === 1) {
            throw ValidationException::withMessages(['discount_amount' => 'Header discount exceeds net taxable amount.']);
        }

        // Apportion header discount and additional charges deterministically with last-line residual absorption
        $lineCount = count($preparedLines);
        $apportionedHeaderDiscountSum = '0.00';
        $apportionedChargeSum = '0.0000';
        $netSubtotal = '0.00';
        $totalGst = '0.00';

        foreach ($preparedLines as $idx => &$line) {
            $isLast = ($idx === $lineCount - 1);
            if ($isLast) {
                $hd = bcsub($headerDiscount, $apportionedHeaderDiscountSum, 2);
                $ac = bcsub(FleetDecimal::scale($additionalCharges, 4), $apportionedChargeSum, 4);
            } else {
                $ratio = bccomp($taxableAfterLineDiscount, '0.00', 2) === 1
                    ? bcdiv($line['line_taxable_raw'], $taxableAfterLineDiscount, 10)
                    : FleetDecimal::scale('0', 10);
                $hd = FleetDecimal::round(bcmul($headerDiscount, $ratio, 10), 2);
                $ac = FleetDecimal::round(bcmul($additionalCharges, $ratio, 10), 4);
                $apportionedHeaderDiscountSum = bcadd($apportionedHeaderDiscountSum, $hd, 2);
                $apportionedChargeSum = bcadd($apportionedChargeSum, $ac, 4);
            }

            $lineTaxable = bcsub($line['line_taxable_raw'], $hd, 2);
            $lineGst = $gstType === PurchaseGstType::None
                ? '0.00'
                : FleetDecimal::round(bcdiv(bcmul($lineTaxable, $line['gst_rate_percent'], 10), '100', 10), 2);
            $lineTotal = bcadd(bcadd($lineTaxable, $lineGst, 2), FleetDecimal::round($ac, 2), 2);

            $costNumerator = bcadd(FleetDecimal::scale($lineTaxable, 4), $ac, 4);
            if (! $gstResolution['itc_eligible']) {
                $costNumerator = bcadd($costNumerator, FleetDecimal::scale($lineGst, 4), 4);
            }
            $effectiveUnitCost = FleetDecimal::round(bcdiv($costNumerator, $line['quantity'], 10), 6);

            $line['line_taxable'] = $lineTaxable;
            $line['apportioned_charge'] = $ac;
            $line['gst_amount'] = $lineGst;
            $line['line_total'] = $lineTotal;
            $line['effective_unit_cost'] = $effectiveUnitCost;

            $netSubtotal = bcadd($netSubtotal, $lineTaxable, 2);
            $totalGst = bcadd($totalGst, $lineGst, 2);
        }
        unset($line);

        [$cgstAmount, $sgstAmount, $igstAmount] = $this->splitGst($gstType, $totalGst);
        $grandTotal = bcadd(bcadd(bcadd($netSubtotal, $totalGst, 2), $additionalCharges, 2), $roundOff, 2);
        if (bccomp($grandTotal, '0.00', 2) !== 1) {
            throw ValidationException::withMessages(['round_off_amount' => 'Invoice total after round off must be greater than zero.']);
        }
        $gstResolution['snapshot']['gst_inclusive'] = $gstInclusive;
        $gstResolution['snapshot']['round_off_amount'] = $roundOff;

        $paymentStatus = PurchasePaymentStatus::tryFrom((string) ($payload['payment_status'] ?? 'credit')) ?? PurchasePaymentStatus::Credit;
        $paidAmount = match ($paymentStatus) {
            PurchasePaymentStatus::Credit => '0.00',
            PurchasePaymentStatus::Paid => $grandTotal,
            PurchasePaymentStatus::Partial => FleetDecimal::scale((string) ($payload['paid_amount'] ?? '0'), 2),
        };

        if ($paymentStatus === PurchasePaymentStatus::Partial) {
            if (bccomp($paidAmount, '0.00', 2) <= 0 || bccomp($paidAmount, $grandTotal, 2) >= 0) {
                throw ValidationException::withMessages(['paid_amount' => 'Partial paid amount must be strictly between 0 and invoice total.']);
            }
        }

        $account = null;
        if (bccomp($paidAmount, '0.00', 2) === 1) {
            $account = $this->assertValidBankCashAccount($company, $resolvedBranch, (string) ($payload['bank_cash_account_id'] ?? ''));
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use (
            $actor,
            $company,
            $resolvedBranch,
            $store,
            $supplier,
            $supplierInvoiceNo,
            $normalizedInvoice,
            $invoiceDate,
            $receiptDate,
            $gstType,
            $gstInclusive,
            $gstResolution,
            $grossSubtotal,
            $totalDiscount,
            $cgstAmount,
            $sgstAmount,
            $igstAmount,
            $totalGst,
            $additionalCharges,
            $roundOff,
            $grandTotal,
            $paymentStatus,
            $paidAmount,
            $account,
            $preparedLines,
            $payload,
            $invoiceFile,
        ): InventoryPurchase {
            return $this->auditedTransaction->run(function () use (
                $actor,
                $company,
                $resolvedBranch,
                $store,
                $supplier,
                $supplierInvoiceNo,
                $normalizedInvoice,
                $invoiceDate,
                $receiptDate,
                $gstType,
                $gstInclusive,
                $gstResolution,
                $grossSubtotal,
                $totalDiscount,
                $cgstAmount,
                $sgstAmount,
                $igstAmount,
                $totalGst,
                $additionalCharges,
                $roundOff,
                $grandTotal,
                $paymentStatus,
                $paidAmount,
                $account,
                $preparedLines,
                $payload,
                $invoiceFile,
            ): InventoryPurchase {
                $purchaseNumber = filled($payload['purchase_number'] ?? null)
                    ? strtoupper(trim((string) $payload['purchase_number']))
                    : $this->numbers->next($company->id, DocumentNumberType::InventoryPurchase, $store->branch_id);

                if (InventoryPurchase::query()->where('company_id', $company->id)->where('purchase_number', $purchaseNumber)->whereNull('deleted_at')->exists()) {
                    throw ValidationException::withMessages(['purchase_number' => "Purchase number [{$purchaseNumber}] already exists."]);
                }
                $purchaseId = (string) Str::uuid();
                $paymentBranchId = $store->branch_id ?? $resolvedBranch->id;

                try {
                    /** @var InventoryPurchase $purchase */
                    $purchase = DB::transaction(function () use (
                        $purchaseId,
                        $company,
                        $store,
                        $purchaseNumber,
                        $supplier,
                        $supplierInvoiceNo,
                        $normalizedInvoice,
                        $invoiceDate,
                        $receiptDate,
                        $gstType,
                        $gstInclusive,
                        $gstResolution,
                        $grossSubtotal,
                        $totalDiscount,
                        $cgstAmount,
                        $sgstAmount,
                        $igstAmount,
                        $totalGst,
                        $additionalCharges,
                        $roundOff,
                        $grandTotal,
                        $paymentStatus,
                        $paidAmount,
                        $account,
                        $payload,
                        $actor,
                    ): InventoryPurchase {
                        return InventoryPurchase::query()->create([
                            'id' => $purchaseId,
                            'company_id' => $company->id,
                            'branch_id' => $store->branch_id,
                            'store_id' => $store->id,
                            'purchase_number' => $purchaseNumber,
                            'supplier_party_id' => $supplier->id,
                            'supplier_invoice_number' => $supplierInvoiceNo !== '' ? $supplierInvoiceNo : null,
                            'supplier_invoice_normalized' => $normalizedInvoice,
                            'supplier_invoice_date' => $invoiceDate,
                            'receipt_date' => $receiptDate,
                            'gst_type' => $gstType->value,
                            'supplier_gstin' => $gstResolution['supplier_gstin'],
                            'supplier_gst_applicable' => $gstResolution['supplier_gst_applicable'],
                            'supplier_state_snapshot' => $gstResolution['supplier_state'],
                            'buyer_gstin' => $gstResolution['buyer_gstin'],
                            'buyer_gst_registration_type' => $gstResolution['buyer_gst_registration_type'],
                            'buyer_state_snapshot' => $gstResolution['buyer_state'],
                            'place_of_supply' => $gstResolution['place_of_supply'],
                            'gst_inclusive' => $gstInclusive,
                            'itc_eligible' => $gstResolution['itc_eligible'],
                            'round_off_amount' => $roundOff,
                            'tax_treatment_snapshot' => $gstResolution['snapshot'],
                            'subtotal_amount' => $grossSubtotal,
                            'discount_amount' => $totalDiscount,
                            'cgst_amount' => $cgstAmount,
                            'sgst_amount' => $sgstAmount,
                            'igst_amount' => $igstAmount,
                            'gst_amount' => $totalGst,
                            'additional_charges' => $additionalCharges,
                            'total_amount' => $grandTotal,
                            'payment_status' => $paymentStatus->value,
                            'paid_amount' => $paidAmount,
                            'returned_amount' => '0.00',
                            'payment_mode' => $account !== null ? $account->account_kind : 'credit',
                            'bank_cash_account_id' => $account?->id,
                            'status' => 'received',
                            'remarks' => filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : null,
                            'created_by_user_id' => (int) $actor->id,
                        ]);
                    });
                } catch (QueryException $e) {
                    if ($this->isUniqueConstraintViolation($e)) {
                        throw ValidationException::withMessages([
                            'supplier_invoice_number' => $supplierInvoiceNo !== ''
                                ? "Duplicate supplier invoice [{$supplierInvoiceNo}] already exists for this supplier."
                                : 'Duplicate purchase number detected.',
                        ]);
                    }
                    throw $e;
                }

                foreach ($preparedLines as $line) {
                    /** @var SparePart $part */
                    $part = $line['part'];
                    $movement = $this->stockLedger->postInbound(
                        actor: $actor,
                        company: $company,
                        branch: $resolvedBranch,
                        store: $store,
                        part: $part,
                        transactionType: StockTransactionType::PurchaseReceipt,
                        quantity: $line['quantity'],
                        unitCost: $line['effective_unit_cost'],
                        transactionDate: $receiptDate,
                        sourceType: InventoryPurchase::class,
                        sourceId: $purchase->id,
                        sourceDocumentNumber: $purchase->purchase_number,
                        remarks: "Supplier Inv {$supplierInvoiceNo}".($line['remarks'] !== null ? " · {$line['remarks']}" : ''),
                    );

                    $purchaseItem = InventoryPurchaseItem::query()->create([
                        'id' => (string) Str::uuid(),
                        'inventory_purchase_id' => $purchase->id,
                        'spare_part_id' => $part->id,
                        'item_name_snapshot' => $part->name,
                        'brand_snapshot' => $part->manufacturer,
                        'model_snapshot' => $part->manufacturer_part_number,
                        'hsn_code_snapshot' => $part->hsn_code,
                        'unit_snapshot' => $part->unit_of_measurement,
                        'classification_snapshot' => $part->part_classification->value,
                        'quantity' => $line['quantity'],
                        'returned_quantity' => '0.000',
                        'unit_rate' => $line['unit_rate'],
                        'discount_amount' => $line['line_discount'],
                        'taxable_amount' => $line['line_taxable'],
                        'gst_rate_percent' => $line['gst_rate_percent'],
                        'gst_amount' => $line['gst_amount'],
                        'apportioned_charge_amount' => $line['apportioned_charge'],
                        'effective_unit_cost' => $line['effective_unit_cost'],
                        'line_total' => $line['line_total'],
                        'warranty_months' => $line['warranty_months'],
                        'warranty_expiry_date' => $line['warranty_expiry_date'],
                        'stock_movement_id' => $movement->id,
                        'serialized_specs' => $line['units'] !== [] ? $line['units'] : null,
                        'remarks' => $line['remarks'],
                    ]);

                    if ($line['units'] !== []) {
                        $this->serializedAssets->registerForPurchaseItem(
                            actor: $actor,
                            company: $company,
                            branch: $resolvedBranch,
                            store: $store,
                            purchase: $purchase,
                            item: $purchaseItem,
                            part: $part,
                            units: $line['units'],
                            purchaseCost: FleetDecimal::scale($line['effective_unit_cost'], 2),
                        );
                    }
                }

                $immediatePayment = null;
                if ($account !== null && bccomp($paidAmount, '0.00', 2) === 1) {
                    $immediatePayment = VendorExpensePayment::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'branch_id' => $paymentBranchId,
                        'vendor_party_id' => $supplier->id,
                        'inventory_purchase_id' => $purchase->id,
                        'payment_date' => $receiptDate,
                        'amount' => $paidAmount,
                        'payment_mode' => $account->account_kind,
                        'bank_cash_account_id' => $account->id,
                        'reference' => $purchase->purchase_number,
                        'remark' => 'Purchase payment for '.($supplierInvoiceNo !== '' ? $supplierInvoiceNo : $purchase->purchase_number),
                        'created_by_user_id' => (int) $actor->id,
                    ]);
                }

                if ($invoiceFile !== null) {
                    $this->attachments->uploadAndAttach(
                        actor: $actor,
                        company: $company,
                        branch: $resolvedBranch,
                        parentType: DocumentParentTypes::INVENTORY_PURCHASE,
                        parentId: $purchase->id,
                        upload: $invoiceFile,
                        documentType: 'supplier_invoice',
                        label: 'Supplier Invoice '.($supplierInvoiceNo !== '' ? $supplierInvoiceNo : $purchase->purchase_number),
                        remark: 'Supplier invoice '.($supplierInvoiceNo !== '' ? $supplierInvoiceNo : $purchase->purchase_number),
                    );
                }

                $fresh = $purchase->fresh(['store', 'supplier', 'items.sparePart', 'payments']) ?? $purchase;

                $this->accounting->postInventoryPurchaseReceived($fresh, $actor);
                if ($immediatePayment !== null) {
                    $this->accounting->postVendorPayment($immediatePayment, $actor);
                }

                $this->audit->write(
                    action: AuditAction::Created,
                    subjectType: InventoryPurchase::class,
                    subjectId: $purchase->id,
                    remark: "Recorded purchase {$purchase->purchase_number} ({$supplierInvoiceNo})",
                    before: null,
                    after: $fresh->toArray(),
                );

                return $fresh;
            });
        });
    }

    /**
     * Update non-financial purchase metadata. Historical GST, amounts and posted
     * vouchers stay immutable; a mandatory remark is required.
     *
     * @param  array{
     *     supplier_invoice_number?: string|null,
     *     supplier_invoice_date?: string|null,
     *     place_of_supply?: string|null,
     *     remarks?: string|null,
     *     remark: string,
     * }  $payload
     */
    public function updatePurchase(
        User $actor,
        Company $company,
        ?Branch $branch,
        InventoryPurchase $purchase,
        array $payload,
        ?UploadedFile $invoiceFile = null,
    ): InventoryPurchase {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_PURCHASE,
            'spare_parts_inventory',
            requireMutation: true,
        );

        $editRemark = trim($payload['remark']);
        if ($editRemark === '') {
            throw ValidationException::withMessages(['remark' => 'A mandatory audit remark is required to edit a purchase.']);
        }

        if ($purchase->company_id !== $company->id || $purchase->status === 'cancelled') {
            throw ValidationException::withMessages(['purchase' => 'Active purchase record not found.']);
        }

        $store = FleetStore::query()->where('company_id', $company->id)->findOrFail($purchase->store_id);
        $this->fleetAccess->assertStoreAccessible($actor, $company, $resolvedBranch, $store);

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use (
            $actor,
            $company,
            $resolvedBranch,
            $purchase,
            $payload,
            $invoiceFile,
            $editRemark,
        ): InventoryPurchase {
            return $this->auditedTransaction->run(function () use (
                $actor,
                $company,
                $resolvedBranch,
                $purchase,
                $payload,
                $invoiceFile,
                $editRemark,
            ): InventoryPurchase {
                /** @var InventoryPurchase $locked */
                $locked = InventoryPurchase::query()
                    ->where('company_id', $company->id)
                    ->lockForUpdate()
                    ->findOrFail($purchase->id);

                $before = $locked->toArray();
                $invoiceNo = array_key_exists('supplier_invoice_number', $payload)
                    ? trim((string) $payload['supplier_invoice_number'])
                    : (string) ($locked->supplier_invoice_number ?? '');
                $normalized = $invoiceNo !== '' ? strtoupper($invoiceNo) : null;

                if ($normalized !== null) {
                    $duplicate = InventoryPurchase::query()
                        ->where('company_id', $company->id)
                        ->where('supplier_party_id', $locked->supplier_party_id)
                        ->where('supplier_invoice_normalized', $normalized)
                        ->where('status', '!=', 'cancelled')
                        ->whereNull('deleted_at')
                        ->where('id', '!=', $locked->id)
                        ->exists();
                    if ($duplicate) {
                        throw ValidationException::withMessages([
                            'supplier_invoice_number' => "Duplicate supplier invoice [{$invoiceNo}] already recorded for this supplier.",
                        ]);
                    }
                }

                $locked->forceFill([
                    'supplier_invoice_number' => $invoiceNo !== '' ? $invoiceNo : null,
                    'supplier_invoice_normalized' => $normalized,
                    'supplier_invoice_date' => array_key_exists('supplier_invoice_date', $payload)
                        ? (filled($payload['supplier_invoice_date'] ?? null) ? CarbonImmutable::parse((string) $payload['supplier_invoice_date'])->toDateString() : null)
                        : $locked->supplier_invoice_date,
                    'place_of_supply' => array_key_exists('place_of_supply', $payload)
                        ? (filled($payload['place_of_supply'] ?? null) ? trim((string) $payload['place_of_supply']) : $locked->place_of_supply)
                        : $locked->place_of_supply,
                    'remarks' => array_key_exists('remarks', $payload)
                        ? (filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : null)
                        : $locked->remarks,
                ])->save();

                if ($invoiceFile !== null) {
                    $this->attachments->uploadAndAttach(
                        actor: $actor,
                        company: $company,
                        branch: $resolvedBranch,
                        parentType: DocumentParentTypes::INVENTORY_PURCHASE,
                        parentId: $locked->id,
                        upload: $invoiceFile,
                        documentType: 'supplier_invoice',
                        label: 'Supplier Invoice '.($invoiceNo !== '' ? $invoiceNo : $locked->purchase_number),
                        remark: $editRemark,
                    );
                }

                $fresh = $locked->fresh(['store', 'supplier', 'items.sparePart', 'payments']) ?? $locked;
                $this->audit->write(
                    action: AuditAction::Updated,
                    subjectType: InventoryPurchase::class,
                    subjectId: $locked->id,
                    remark: $editRemark,
                    before: $before,
                    after: $fresh->toArray(),
                );

                return $fresh;
            });
        });
    }

    /**
     * Record a partial or full payment against an unpaid inventory purchase (§87).
     *
     * @param  array{
     *     amount: numeric-string|float|int,
     *     payment_date?: string|null,
     *     bank_cash_account_id: string,
     *     reference?: string|null,
     *     remark?: string|null,
     * }  $payload
     */
    public function recordVendorPayment(
        User $actor,
        Company $company,
        ?Branch $branch,
        InventoryPurchase $purchase,
        array $payload,
    ): VendorExpensePayment {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_PURCHASE,
            'spare_parts_inventory',
            requireMutation: true,
        );

        if ($purchase->company_id !== $company->id || $purchase->status === 'cancelled') {
            throw ValidationException::withMessages(['purchase' => 'Active purchase record not found.']);
        }

        $store = FleetStore::query()->where('company_id', $company->id)->findOrFail($purchase->store_id);
        $this->fleetAccess->assertStoreAccessible($actor, $company, $resolvedBranch, $store);

        $amount = FleetDecimal::scale((string) $payload['amount'], 2);
        if (bccomp($amount, '0.00', 2) !== 1) {
            throw ValidationException::withMessages(['amount' => 'Payment amount must be greater than zero.']);
        }

        $account = $this->assertValidBankCashAccount($company, $resolvedBranch, (string) $payload['bank_cash_account_id']);
        $paymentDate = filled($payload['payment_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['payment_date'])->toDateString()
            : CompanyBusinessClock::today($company);

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $purchase, $amount, $account, $paymentDate, $payload): VendorExpensePayment {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $purchase, $amount, $account, $paymentDate, $payload): VendorExpensePayment {
                /** @var InventoryPurchase $locked */
                $locked = InventoryPurchase::query()
                    ->where('company_id', $company->id)
                    ->lockForUpdate()
                    ->findOrFail($purchase->id);

                if ($locked->status === 'cancelled') {
                    throw ValidationException::withMessages(['purchase' => 'Cancelled purchases cannot be paid.']);
                }

                $remaining = $this->remainingPayableForLockedPurchase($locked);
                if (bccomp($amount, $remaining, 2) === 1) {
                    throw ValidationException::withMessages([
                        'amount' => "Payment exceeds remaining balance due ({$remaining}).",
                    ]);
                }

                $payment = VendorExpensePayment::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $locked->branch_id ?? $resolvedBranch->id,
                    'vendor_party_id' => $locked->supplier_party_id,
                    'inventory_purchase_id' => $locked->id,
                    'payment_date' => $paymentDate,
                    'amount' => $amount,
                    'payment_mode' => $account->account_kind,
                    'bank_cash_account_id' => $account->id,
                    'reference' => filled($payload['reference'] ?? null) ? trim((string) $payload['reference']) : $locked->purchase_number,
                    'remark' => filled($payload['remark'] ?? null) ? trim((string) $payload['remark']) : "Payment against {$locked->purchase_number}",
                    'created_by_user_id' => (int) $actor->id,
                ]);

                $newPaid = bcadd(FleetDecimal::scale($locked->paid_amount, 2), $amount, 2);
                $newStatus = bccomp($amount, $remaining, 2) === 0
                    ? PurchasePaymentStatus::Paid->value
                    : PurchasePaymentStatus::Partial->value;

                $locked->forceFill([
                    'paid_amount' => $newPaid,
                    'payment_status' => $newStatus,
                ])->save();

                $this->accounting->postVendorPayment($payment, $actor);

                $this->audit->write(
                    action: AuditAction::Created,
                    subjectType: VendorExpensePayment::class,
                    subjectId: $payment->id,
                    remark: "Vendor payment recorded for purchase {$locked->purchase_number}",
                    before: null,
                    after: $payment->toArray(),
                );

                return $payment;
            });
        });
    }

    /**
     * Record a partial or complete Purchase Return preserving stock valuation & GST adjustment (§86).
     *
     * @param  array{
     *     return_date?: string|null,
     *     settlement_type?: string|null,
     *     bank_cash_account_id?: string|null,
     *     reason: string,
     *     remarks?: string|null,
     *     items: list<array{inventory_purchase_item_id: string, quantity: numeric-string|float|int}>,
     * }  $payload
     */
    public function createPurchaseReturn(
        User $actor,
        Company $company,
        ?Branch $branch,
        InventoryPurchase $purchase,
        array $payload,
    ): InventoryPurchaseReturn {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_PURCHASE,
            'spare_parts_inventory',
            requireMutation: true,
        );

        if ($purchase->company_id !== $company->id || $purchase->status === 'cancelled') {
            throw ValidationException::withMessages(['purchase' => 'Cannot return items on an inactive or cancelled purchase.']);
        }

        /** @var FleetStore $store */
        $store = FleetStore::query()->where('company_id', $company->id)->findOrFail($purchase->store_id);
        $this->fleetAccess->assertStoreAccessible($actor, $company, $resolvedBranch, $store);

        $reason = trim((string) $payload['reason']);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Return reason is required.']);
        }

        $returnDate = filled($payload['return_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['return_date'])->toDateString()
            : CompanyBusinessClock::today($company);

        $settlement = PurchaseReturnSettlementType::tryFrom((string) ($payload['settlement_type'] ?? 'vendor_credit'))
            ?? PurchaseReturnSettlementType::VendorCredit;

        $refundAccount = null;
        if ($settlement !== PurchaseReturnSettlementType::VendorCredit) {
            $refundAccount = $this->assertValidBankCashAccount($company, $resolvedBranch, (string) ($payload['bank_cash_account_id'] ?? ''));
        }

        $rawItems = $payload['items'];
        if ($rawItems === []) {
            throw ValidationException::withMessages(['items' => 'Select at least one line item to return.']);
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use (
            $actor,
            $company,
            $resolvedBranch,
            $purchase,
            $store,
            $reason,
            $returnDate,
            $settlement,
            $refundAccount,
            $rawItems,
            $payload,
        ): InventoryPurchaseReturn {
            return $this->auditedTransaction->run(function () use (
                $actor,
                $company,
                $resolvedBranch,
                $purchase,
                $store,
                $reason,
                $returnDate,
                $settlement,
                $refundAccount,
                $rawItems,
                $payload,
            ): InventoryPurchaseReturn {
                /** @var InventoryPurchase $lockedPurchase */
                $lockedPurchase = InventoryPurchase::query()
                    ->where('company_id', $company->id)
                    ->lockForUpdate()
                    ->findOrFail($purchase->id);

                $returnNumber = $this->numbers->next($company->id, DocumentNumberType::PurchaseReturn, $store->branch_id);
                $returnId = (string) Str::uuid();

                $subtotal = '0.00';
                $totalGst = '0.00';
                $inventoryValueTotal = '0.0000';
                $valuationDifferenceTotal = '0.0000';
                $linePayloads = [];

                foreach ($rawItems as $idx => $input) {
                    /** @var InventoryPurchaseItem|null $item */
                    $item = InventoryPurchaseItem::query()
                        ->where('inventory_purchase_id', $lockedPurchase->id)
                        ->with('sparePart')
                        ->lockForUpdate()
                        ->find((string) $input['inventory_purchase_item_id']);

                    if ($item === null) {
                        throw ValidationException::withMessages(["items.{$idx}.inventory_purchase_item_id" => 'Purchase line item not found.']);
                    }

                    $part = $item->sparePart()->firstOrFail();
                    $qty = $this->stockLedger->normalizePositiveQty($part, (string) $input['quantity']);
                    $returnable = $item->returnableQuantity();

                    if (bccomp($qty, FleetDecimal::scale($returnable, 3), 3) === 1) {
                        throw ValidationException::withMessages([
                            "items.{$idx}.quantity" => "Return quantity ({$qty}) exceeds returnable quantity ({$returnable}) for [{$part->part_code}].",
                        ]);
                    }

                    $unitCost = FleetDecimal::scale((string) $item->effective_unit_cost, 6);
                    $gstPct = FleetDecimal::scale((string) $item->gst_rate_percent, 3);
                    [$lineNet, $lineGst, $lineTotal] = $this->returnAmountsForQuantity($lockedPurchase, $item, $qty, $unitCost, $gstPct);

                    $purchaseLineInventoryValue = FleetDecimal::round(bcmul($qty, $unitCost, 10), 4);

                    $movement = $this->stockLedger->postOutbound(
                        actor: $actor,
                        company: $company,
                        branch: $resolvedBranch,
                        store: $store,
                        part: $part,
                        transactionType: StockTransactionType::PurchaseReturn,
                        quantity: $qty,
                        transactionDate: $returnDate,
                        sourceType: InventoryPurchaseReturn::class,
                        sourceId: $returnId,
                        sourceDocumentNumber: $returnNumber,
                        remarks: "Return against {$lockedPurchase->purchase_number}: {$reason}",
                        explicitUnitCost: $unitCost,
                    );

                    $inventoryValueRemoved = FleetDecimal::scale((string) $movement->total_value, 4);
                    $lineValuationDifference = bcsub($purchaseLineInventoryValue, $inventoryValueRemoved, 4);
                    if (bccomp($lineValuationDifference, '0.0000', 4) === -1) {
                        $lineValuationDifference = '0.0000';
                    }

                    $item->returned_quantity = bcadd(FleetDecimal::scale((string) $item->returned_quantity, 3), $qty, 3);
                    $item->save();
                    $this->retireReturnedSerializedAssets($lockedPurchase, $part, $qty);

                    $linePayloads[] = [
                        'id' => (string) Str::uuid(),
                        'inventory_purchase_return_id' => $returnId,
                        'inventory_purchase_item_id' => $item->id,
                        'spare_part_id' => $part->id,
                        'quantity' => $qty,
                        'unit_cost' => $unitCost,
                        'inventory_value_amount' => $inventoryValueRemoved,
                        'valuation_difference_amount' => $lineValuationDifference,
                        'gst_rate_percent' => $gstPct,
                        'gst_amount' => $lineGst,
                        'line_total' => $lineTotal,
                        'stock_movement_id' => $movement->id,
                    ];

                    $subtotal = bcadd($subtotal, $lineNet, 2);
                    $totalGst = bcadd($totalGst, $lineGst, 2);
                    $inventoryValueTotal = bcadd($inventoryValueTotal, $inventoryValueRemoved, 4);
                    $valuationDifferenceTotal = bcadd($valuationDifferenceTotal, $lineValuationDifference, 4);
                }

                [$cgst, $sgst, $igst] = $this->splitGst($lockedPurchase->gst_type, $totalGst);
                $grandTotal = bcadd($subtotal, $totalGst, 2);

                $returnDoc = InventoryPurchaseReturn::query()->create([
                    'id' => $returnId,
                    'company_id' => $company->id,
                    'branch_id' => $store->branch_id,
                    'inventory_purchase_id' => $lockedPurchase->id,
                    'store_id' => $store->id,
                    'supplier_party_id' => $lockedPurchase->supplier_party_id,
                    'return_number' => $returnNumber,
                    'return_date' => $returnDate,
                    'subtotal_amount' => $subtotal,
                    'inventory_value_amount' => $inventoryValueTotal,
                    'valuation_difference_amount' => $valuationDifferenceTotal,
                    'cgst_amount' => $cgst,
                    'sgst_amount' => $sgst,
                    'igst_amount' => $igst,
                    'gst_amount' => $totalGst,
                    'total_amount' => $grandTotal,
                    'settlement_type' => $settlement->value,
                    'bank_cash_account_id' => $refundAccount?->id,
                    'status' => 'posted',
                    'reason' => $reason,
                    'remarks' => filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : null,
                    'created_by_user_id' => (int) $actor->id,
                ]);

                foreach ($linePayloads as $lp) {
                    InventoryPurchaseReturnItem::query()->create($lp);
                }

                $newReturnedAmount = bcadd(FleetDecimal::scale((string) $lockedPurchase->returned_amount, 2), $grandTotal, 2);
                $lockedPurchase->returned_amount = $newReturnedAmount;
                if ($settlement === PurchaseReturnSettlementType::VendorCredit
                    && bccomp($this->remainingPayableForLockedPurchase($lockedPurchase), '0.00', 2) === 0
                    && $lockedPurchase->payment_status !== PurchasePaymentStatus::Paid) {
                    $lockedPurchase->payment_status = PurchasePaymentStatus::Paid;
                }
                $lockedPurchase->save();

                $fresh = $returnDoc->fresh(['items.sparePart', 'purchase']) ?? $returnDoc;
                $this->accounting->postInventoryPurchaseReturn($fresh, $lockedPurchase, $actor);

                $this->audit->write(
                    action: AuditAction::Created,
                    subjectType: InventoryPurchaseReturn::class,
                    subjectId: $returnDoc->id,
                    remark: "Posted purchase return {$returnNumber} against {$lockedPurchase->purchase_number}",
                    before: null,
                    after: $fresh->toArray(),
                );

                return $fresh;
            });
        });
    }

    /**
     * Cancel an active purchase, reversing stock movements & linked initial payments (§142).
     */
    public function cancelPurchase(
        User $actor,
        Company $company,
        ?Branch $branch,
        InventoryPurchase $purchase,
        string $remark,
    ): InventoryPurchase {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_PURCHASE,
            'spare_parts_inventory',
            requireMutation: true,
        );

        $trimmedRemark = trim($remark);
        if ($trimmedRemark === '') {
            throw ValidationException::withMessages(['remark' => 'A mandatory audit remark is required to cancel a purchase.']);
        }

        if ($purchase->company_id !== $company->id) {
            throw ValidationException::withMessages(['purchase' => 'Purchase does not belong to company.']);
        }

        $store = FleetStore::query()->where('company_id', $company->id)->findOrFail($purchase->store_id);
        $this->fleetAccess->assertStoreAccessible($actor, $company, $resolvedBranch, $store);

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $purchase, $store, $trimmedRemark): InventoryPurchase {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $purchase, $store, $trimmedRemark): InventoryPurchase {
                /** @var InventoryPurchase $locked */
                $locked = InventoryPurchase::query()
                    ->where('company_id', $company->id)
                    ->with(['items.sparePart', 'returns', 'payments'])
                    ->lockForUpdate()
                    ->findOrFail($purchase->id);

                if ($locked->status === 'cancelled') {
                    throw ValidationException::withMessages(['purchase' => 'Purchase is already cancelled.']);
                }

                if ($locked->returns->isNotEmpty()) {
                    throw ValidationException::withMessages([
                        'purchase' => 'Purchase has posted returns and cannot be cancelled cleanly.',
                    ]);
                }

                $this->serializedAssets->assertPurchaseAssetsAreUnused($locked);
                $this->assertPurchaseStockStillAvailable($locked, $store);

                $before = $locked->toArray();
                $reversalDate = CompanyBusinessClock::today($company);

                foreach ($locked->items as $item) {
                    $part = $item->sparePart;
                    if ($part === null) {
                        continue;
                    }

                    $this->stockLedger->postOutbound(
                        actor: $actor,
                        company: $company,
                        branch: $resolvedBranch,
                        store: $store,
                        part: $part,
                        transactionType: StockTransactionType::Reversal,
                        quantity: FleetDecimal::scale((string) $item->quantity, 3),
                        transactionDate: $reversalDate,
                        sourceType: InventoryPurchase::class,
                        sourceId: $locked->id,
                        sourceDocumentNumber: $locked->purchase_number,
                        remarks: "Cancel purchase {$locked->purchase_number}: {$trimmedRemark}",
                        explicitUnitCost: FleetDecimal::scale((string) $item->effective_unit_cost, 6),
                        reversedMovementId: $item->stock_movement_id,
                    );
                }

                $this->serializedAssets->retireUnusedPurchaseAssets($locked, $trimmedRemark);

                foreach ($locked->payments as $payment) {
                    $this->accounting->reverseVendorPayment($payment, $actor, $trimmedRemark);
                    $payment->delete();
                }

                $now = CarbonImmutable::now();

                $locked->forceFill([
                    'status' => 'cancelled',
                    'paid_amount' => '0.00',
                    'cancelled_at' => $now,
                    'cancelled_by_user_id' => (int) $actor->id,
                    'cancellation_remark' => $trimmedRemark,
                ])->save();

                $fresh = $locked->fresh() ?? $locked;
                $this->accounting->reverseInventoryPurchase($fresh, $actor, $trimmedRemark);

                $this->audit->write(
                    action: AuditAction::Cancelled,
                    subjectType: InventoryPurchase::class,
                    subjectId: $locked->id,
                    remark: $trimmedRemark,
                    before: $before,
                    after: $fresh->toArray(),
                    cancellationReason: $trimmedRemark,
                    cancellationAt: $now,
                );

                return $fresh;
            });
        });
    }

    /**
     * Consolidated inventory vendor outstanding summary reusing existing VendorExpensePayment (§87).
     *
     * @return array{
     *     vendors: list<array{
     *         vendor_party_id: string,
     *         vendor_name: string,
     *         total_purchased: string|null,
     *         vendor_credits: string|null,
     *         total_paid: string|null,
     *         balance_due: string|null
     *     }>,
     *     total_balance_due: string|null
     * }
     */
    public function vendorOutstandingSummary(
        User $actor,
        Company $company,
        ?Branch $branch,
        ?string $vendorPartyId = null,
        bool $maySeeAmounts = true,
    ): array {
        $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_VIEW,
            'spare_parts_inventory',
            requireMutation: false,
        );

        $accessibleBranchIds = $this->fleetAccess->accessibleBranchIds($actor, $company);

        $purchases = InventoryPurchase::query()
            ->where('company_id', $company->id)
            ->where('status', 'received')
            ->whereNull('deleted_at')
            ->when(filled($vendorPartyId), fn ($q) => $q->where('supplier_party_id', (string) $vendorPartyId))
            ->when($accessibleBranchIds !== null, function ($q) use ($accessibleBranchIds): void {
                $q->whereHas('store', fn ($sq) => $sq->whereNull('branch_id')->orWhereIn('branch_id', $accessibleBranchIds));
            })
            ->with(['supplier', 'returns' => fn ($q) => $q->whereNull('deleted_at'), 'payments' => fn ($q) => $q->whereNull('deleted_at')])
            ->get();

        $byVendor = [];
        foreach ($purchases as $p) {
            $vid = $p->supplier_party_id;
            if (! isset($byVendor[$vid])) {
                $byVendor[$vid] = [
                    'vendor_party_id' => $vid,
                    'vendor_name' => $p->supplier !== null ? $p->supplier->name : 'Vendor',
                    'purchased' => '0.00',
                    'credits' => '0.00',
                    'paid' => '0.00',
                ];
            }

            $byVendor[$vid]['purchased'] = bcadd($byVendor[$vid]['purchased'], FleetDecimal::scale((string) $p->total_amount, 2), 2);
            foreach ($p->returns as $ret) {
                if ($ret->settlement_type === PurchaseReturnSettlementType::VendorCredit) {
                    $byVendor[$vid]['credits'] = bcadd($byVendor[$vid]['credits'], FleetDecimal::scale((string) $ret->total_amount, 2), 2);
                }
            }
            foreach ($p->payments as $pay) {
                $byVendor[$vid]['paid'] = bcadd($byVendor[$vid]['paid'], FleetDecimal::scale((string) $pay->amount, 2), 2);
            }
        }

        $totalBalanceDue = '0.00';
        $rows = [];
        foreach ($byVendor as $row) {
            $netPayable = bcsub(bcsub($row['purchased'], $row['credits'], 2), $row['paid'], 2);
            if (bccomp($netPayable, '0.00', 2) === 1) {
                $totalBalanceDue = bcadd($totalBalanceDue, $netPayable, 2);
            }

            $rows[] = [
                'vendor_party_id' => $row['vendor_party_id'],
                'vendor_name' => $row['vendor_name'],
                'total_purchased' => $this->freightPresentation->presentAmount($row['purchased'], $maySeeAmounts),
                'vendor_credits' => $this->freightPresentation->presentAmount($row['credits'], $maySeeAmounts),
                'total_paid' => $this->freightPresentation->presentAmount($row['paid'], $maySeeAmounts),
                'balance_due' => $this->freightPresentation->presentAmount($netPayable, $maySeeAmounts),
            ];
        }

        return [
            'vendors' => $rows,
            'total_balance_due' => $this->freightPresentation->presentAmount($totalBalanceDue, $maySeeAmounts),
        ];
    }

    /**
     * @return numeric-string
     */
    public function remainingPayableForPurchase(InventoryPurchase $purchase): string
    {
        return $this->remainingPayableForLockedPurchase($purchase);
    }

    /**
     * @return numeric-string
     */
    private function remainingPayableForLockedPurchase(InventoryPurchase $purchase): string
    {
        $creditReturns = (string) InventoryPurchaseReturn::query()
            ->where('inventory_purchase_id', $purchase->id)
            ->where('settlement_type', PurchaseReturnSettlementType::VendorCredit->value)
            ->whereNull('deleted_at')
            ->sum('total_amount');

        $net = bcsub(
            FleetDecimal::scale((string) $purchase->total_amount, 2),
            bcadd(FleetDecimal::scale($creditReturns, 2), FleetDecimal::scale((string) $purchase->paid_amount, 2), 2),
            2,
        );

        return bccomp($net, '0.00', 2) === 1 ? $net : '0.00';
    }

    /**
     * @param  array<string, mixed>  $itemInput
     * @return list<array<string, mixed>>
     */
    private function normalizeSerializedUnits(SparePart $part, string $qty, array $itemInput, int $idx): array
    {
        if (! $part->part_classification->isSerialized()) {
            return [];
        }

        $rawUnits = $itemInput['units'] ?? $itemInput['serialized_specs'] ?? [];
        if (! is_array($rawUnits)) {
            $rawUnits = [];
        }

        $expected = (int) $qty;
        if (count($rawUnits) !== $expected) {
            throw ValidationException::withMessages([
                "items.{$idx}.units" => "Enter serial details for all {$expected} purchased units of [{$part->part_code}].",
            ]);
        }

        $seen = [];
        $units = [];
        foreach (array_values($rawUnits) as $unitIndex => $unit) {
            if (! is_array($unit)) {
                throw ValidationException::withMessages(["items.{$idx}.units.{$unitIndex}" => 'Serial details are required.']);
            }
            $serial = strtoupper(trim((string) ($unit['serial_number'] ?? '')));
            if ($serial === '') {
                throw ValidationException::withMessages(["items.{$idx}.units.{$unitIndex}.serial_number" => 'Serial number is required.']);
            }
            if (isset($seen[$serial])) {
                throw ValidationException::withMessages(["items.{$idx}.units.{$unitIndex}.serial_number" => "Duplicate serial [{$serial}] in this purchase."]);
            }
            $seen[$serial] = true;
            $units[] = [
                'serial_number' => $serial,
                'brand' => filled($unit['brand'] ?? null) ? trim((string) $unit['brand']) : $part->manufacturer,
                'model' => filled($unit['model'] ?? null) ? trim((string) $unit['model']) : $part->manufacturer_part_number,
                'size' => filled($unit['size'] ?? null) ? trim((string) $unit['size']) : null,
                'tyre_type' => filled($unit['tyre_type'] ?? null) ? trim((string) $unit['tyre_type']) : null,
                'battery_type' => filled($unit['battery_type'] ?? null) ? trim((string) $unit['battery_type']) : null,
                'voltage' => filled($unit['voltage'] ?? null) ? trim((string) $unit['voltage']) : null,
                'capacity_ah' => filled($unit['capacity_ah'] ?? null) ? trim((string) $unit['capacity_ah']) : null,
            ];
        }

        return $units;
    }

    /**
     * @return array{0: numeric-string, 1: numeric-string, 2: numeric-string}
     */
    private function returnAmountsForQuantity(
        InventoryPurchase $purchase,
        InventoryPurchaseItem $item,
        string $qty,
        string $unitCost,
        string $gstPct,
    ): array {
        $qty = FleetDecimal::scale($qty, 3);
        $unitCost = FleetDecimal::scale($unitCost, 6);
        $gstPct = FleetDecimal::scale($gstPct, 3);
        $originalQty = FleetDecimal::scale((string) $item->quantity, 3);
        $snapshotTaxable = FleetDecimal::scale((string) ($item->taxable_amount ?? '0'), 2);
        if (bccomp($snapshotTaxable, '0.00', 2) === 1 && bccomp($originalQty, '0.000', 3) === 1) {
            $ratio = bcdiv($qty, $originalQty, 10);
            $lineNet = FleetDecimal::round(bcmul($snapshotTaxable, $ratio, 10), 2);
            $lineGst = $purchase->gst_type === PurchaseGstType::None
                ? '0.00'
                : FleetDecimal::round(bcmul(FleetDecimal::scale((string) $item->gst_amount, 2), $ratio, 10), 2);

            return [$lineNet, $lineGst, bcadd($lineNet, $lineGst, 2)];
        }

        $lineNet = FleetDecimal::round(bcmul($qty, $unitCost, 10), 2);
        $lineGst = $purchase->gst_type === PurchaseGstType::None
            ? '0.00'
            : FleetDecimal::round(bcdiv(bcmul($lineNet, $gstPct, 10), '100', 10), 2);

        return [$lineNet, $lineGst, bcadd($lineNet, $lineGst, 2)];
    }

    /**
     * @return numeric-string
     */
    private function exclusiveTaxableAmount(string $lineNet, string $gstPct, bool $gstInclusive, PurchaseGstType $gstType): string
    {
        $lineNet = FleetDecimal::scale($lineNet, 2);
        $gstPct = FleetDecimal::scale($gstPct, 3);
        if (! $gstInclusive || $gstType === PurchaseGstType::None || bccomp($gstPct, '0.000', 3) !== 1) {
            return $lineNet;
        }

        $divisor = bcadd('1', bcdiv($gstPct, '100', 10), 10);

        return FleetDecimal::round(bcdiv($lineNet, $divisor, 10), 2);
    }

    private function assertPurchaseStockStillAvailable(InventoryPurchase $purchase, FleetStore $store): void
    {
        foreach ($purchase->items as $item) {
            $part = $item->sparePart;
            if ($part === null) {
                continue;
            }
            $onHand = (string) StoreStockBalance::query()
                ->where('store_id', $store->id)
                ->where('spare_part_id', $part->id)
                ->value('physical_qty');
            $onHand = FleetDecimal::scale($onHand !== '' ? $onHand : '0', 3);
            if (bccomp($onHand, FleetDecimal::scale((string) $item->quantity, 3), 3) === -1) {
                throw ValidationException::withMessages([
                    'purchase' => "Purchase cannot be cancelled because [{$part->part_code}] has already been consumed, installed or transferred.",
                ]);
            }
        }
    }

    private function retireReturnedSerializedAssets(InventoryPurchase $purchase, SparePart $part, string $qty): void
    {
        if (! $part->part_classification->isSerialized()) {
            return;
        }

        $needed = (int) $qty;
        if ($part->part_classification === SparePartClassification::Tyre) {
            $assets = Tyre::query()
                ->where('company_id', $purchase->company_id)
                ->where('inventory_purchase_id', $purchase->id)
                ->where('spare_part_id', $part->id)
                ->where('status', TyreStatus::InStock->value)
                ->whereNull('deleted_at')
                ->orderBy('created_at')
                ->limit($needed)
                ->get();
            if ($assets->count() !== $needed) {
                throw ValidationException::withMessages(['items' => 'Returned tyre quantity exceeds unused purchased serials still in stock.']);
            }
            $assets->each(fn (Tyre $tyre) => $tyre->delete());

            return;
        }

        if ($part->part_classification === SparePartClassification::Battery) {
            $assets = Battery::query()
                ->where('company_id', $purchase->company_id)
                ->where('inventory_purchase_id', $purchase->id)
                ->where('spare_part_id', $part->id)
                ->where('status', BatteryStatus::InStock->value)
                ->whereNull('deleted_at')
                ->orderBy('created_at')
                ->limit($needed)
                ->get();
            if ($assets->count() !== $needed) {
                throw ValidationException::withMessages(['items' => 'Returned battery quantity exceeds unused purchased serials still in stock.']);
            }
            $assets->each(fn (Battery $battery) => $battery->delete());
        }
    }

    /**
     * @return array{0: numeric-string, 1: numeric-string, 2: numeric-string}
     */
    private function splitGst(PurchaseGstType $gstType, string $totalGst): array
    {
        $gst = FleetDecimal::scale($totalGst, 2);
        if ($gstType === PurchaseGstType::None || bccomp($gst, '0.00', 2) === 0) {
            return ['0.00', '0.00', '0.00'];
        }
        if ($gstType === PurchaseGstType::InterState) {
            return ['0.00', '0.00', $gst];
        }

        $cgst = FleetDecimal::round(bcdiv($gst, '2', 6), 2);
        $sgst = bcsub($gst, $cgst, 2);

        return [$cgst, $sgst, '0.00'];
    }

    private function assertValidVendor(Company $company, string $partyId): Party
    {
        /** @var Party|null $party */
        $party = Party::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->find($partyId);

        $hasRole = $party !== null && PartyRole::query()
            ->where('party_id', $party->id)
            ->whereIn('role', [
                PartyRoleType::GeneralVendor->value,
                PartyRoleType::PumpVendor->value,
                PartyRoleType::Transporter->value,
            ])
            ->exists();

        if (! $hasRole) {
            throw ValidationException::withMessages(['supplier_party_id' => 'Selected supplier must be an active vendor.']);
        }

        return $party;
    }

    private function assertValidBankCashAccount(Company $company, Branch $branch, string $accountId): BankCashAccount
    {
        /** @var BankCashAccount|null $account */
        $account = BankCashAccount::query()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->find($accountId);

        if ($account === null || ($account->branch_id !== null && $account->branch_id !== $branch->id)) {
            throw ValidationException::withMessages(['bank_cash_account_id' => 'Selected Cash/Bank account is not available in this branch.']);
        }

        return $account;
    }

    private function isUniqueConstraintViolation(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? null;
        $driverCode = $e->errorInfo[1] ?? null;

        return $sqlState === '23505' || $sqlState === '23000' || $driverCode === 1062;
    }
}
