<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\OwnFleetAssets\Enums\PurchaseGstType;
use App\Domains\OwnFleetAssets\Enums\PurchasePaymentStatus;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $company_id
 * @property string|null $branch_id
 * @property string $store_id
 * @property string $purchase_number
 * @property string $supplier_party_id
 * @property string|null $supplier_invoice_number
 * @property string|null $supplier_invoice_normalized
 * @property CarbonImmutable|null $supplier_invoice_date
 * @property CarbonImmutable $receipt_date
 * @property PurchaseGstType $gst_type
 * @property string|null $supplier_gstin
 * @property bool $supplier_gst_applicable
 * @property string|null $supplier_state_snapshot
 * @property string|null $buyer_gstin
 * @property string|null $buyer_gst_registration_type
 * @property string|null $buyer_state_snapshot
 * @property string|null $place_of_supply
 * @property bool $gst_inclusive
 * @property bool $itc_eligible
 * @property string $round_off_amount
 * @property array<string, mixed>|null $tax_treatment_snapshot
 * @property string $subtotal_amount
 * @property string $discount_amount
 * @property string $cgst_amount
 * @property string $sgst_amount
 * @property string $igst_amount
 * @property string $gst_amount
 * @property string $additional_charges
 * @property string $total_amount
 * @property PurchasePaymentStatus $payment_status
 * @property string $paid_amount
 * @property string $returned_amount
 * @property string|null $payment_mode
 * @property string|null $bank_cash_account_id
 * @property string $status
 * @property string|null $remarks
 * @property int|null $created_by_user_id
 * @property CarbonImmutable|null $cancelled_at
 * @property int|null $cancelled_by_user_id
 * @property string|null $cancellation_remark
 */
class InventoryPurchase extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'store_id',
        'purchase_number',
        'supplier_party_id',
        'supplier_invoice_number',
        'supplier_invoice_normalized',
        'supplier_invoice_date',
        'receipt_date',
        'gst_type',
        'supplier_gstin',
        'supplier_gst_applicable',
        'supplier_state_snapshot',
        'buyer_gstin',
        'buyer_gst_registration_type',
        'buyer_state_snapshot',
        'place_of_supply',
        'gst_inclusive',
        'itc_eligible',
        'round_off_amount',
        'tax_treatment_snapshot',
        'subtotal_amount',
        'discount_amount',
        'cgst_amount',
        'sgst_amount',
        'igst_amount',
        'gst_amount',
        'additional_charges',
        'total_amount',
        'payment_status',
        'paid_amount',
        'returned_amount',
        'payment_mode',
        'bank_cash_account_id',
        'status',
        'remarks',
        'created_by_user_id',
        'cancelled_at',
        'cancelled_by_user_id',
        'cancellation_remark',
    ];

    protected function casts(): array
    {
        return [
            'supplier_invoice_date' => 'date',
            'receipt_date' => 'date',
            'gst_type' => PurchaseGstType::class,
            'payment_status' => PurchasePaymentStatus::class,
            'supplier_gst_applicable' => 'boolean',
            'gst_inclusive' => 'boolean',
            'itc_eligible' => 'boolean',
            'round_off_amount' => 'decimal:2',
            'tax_treatment_snapshot' => 'array',
            'subtotal_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'cgst_amount' => 'decimal:2',
            'sgst_amount' => 'decimal:2',
            'igst_amount' => 'decimal:2',
            'gst_amount' => 'decimal:2',
            'additional_charges' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'returned_amount' => 'decimal:2',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (! filled($model->getAttribute('id'))) {
                $model->setAttribute('id', (string) Str::uuid());
            }
            $invoiceNo = trim((string) $model->getAttribute('supplier_invoice_number'));
            $model->setAttribute('supplier_invoice_number', $invoiceNo !== '' ? $invoiceNo : null);
            $model->setAttribute('supplier_invoice_normalized', $invoiceNo !== '' ? strtoupper($invoiceNo) : null);
        });
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<FleetStore, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(FleetStore::class, 'store_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'supplier_party_id');
    }

    /** @return BelongsTo<BankCashAccount, $this> */
    public function bankCashAccount(): BelongsTo
    {
        return $this->belongsTo(BankCashAccount::class, 'bank_cash_account_id');
    }

    /** @return HasMany<InventoryPurchaseItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(InventoryPurchaseItem::class);
    }

    /** @return HasMany<InventoryPurchaseReturn, $this> */
    public function returns(): HasMany
    {
        return $this->hasMany(InventoryPurchaseReturn::class);
    }

    /** @return HasMany<VendorExpensePayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(VendorExpensePayment::class, 'inventory_purchase_id');
    }

    /** @return HasMany<Tyre, $this> */
    public function tyres(): HasMany
    {
        return $this->hasMany(Tyre::class, 'inventory_purchase_id');
    }

    /** @return HasMany<Battery, $this> */
    public function batteries(): HasMany
    {
        return $this->hasMany(Battery::class, 'inventory_purchase_id');
    }

    /**
     * Exclusive taxable amount snapshotted on purchase lines.
     *
     * @return numeric-string
     */
    public function taxableAmount(): string
    {
        $fromItems = '0.00';
        $items = $this->relationLoaded('items') ? $this->items : $this->items()->get();
        foreach ($items as $item) {
            $fromItems = bcadd($fromItems, FleetDecimal::scale((string) $item->taxable_amount, 2), 2);
        }
        $scaled = $fromItems;

        if (bccomp($scaled, '0.00', 2) === 1) {
            return $scaled;
        }

        return bcsub(
            FleetDecimal::scale((string) $this->subtotal_amount, 2),
            FleetDecimal::scale((string) $this->discount_amount, 2),
            2,
        );
    }
}
