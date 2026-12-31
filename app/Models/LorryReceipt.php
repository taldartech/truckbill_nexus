<?php

namespace App\Models;

use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use Database\Factories\LorryReceiptFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property LrWorkflowContext $workflow_context
 * @property LrStatus $status
 * @property Carbon|null $lr_date
 * @property Carbon|null $lc_date
 * @property string|null $client_reference_number
 * @property Carbon|null $delivered_at
 * @property Carbon|null $cancelled_at
 * @property PartloadFreightPaymentTerm|null $freight_payment_term
 * @property-read PartloadDeliveryReceipt|null $partloadDeliveryReceipt
 * @property-read Party|null $billingCustomer
 * @property-read Party|null $consignor
 * @property-read Party|null $consignee
 * @property-read Party|null $driver
 * @property-read Party|null $referenceByParty
 * @property-read Station|null $fromStation
 * @property-read Station|null $toStation
 * @property-read LorryHire|null $lorryHire
 * @property-read Vehicle|null $vehicle
 * @property-read BrokerDelivery|null $delivery
 * @property-read Branch|null $branch
 * @property-read Collection<int, LrGoodsRow> $goodsRows
 * @property-read Collection<int, LrEwayBill> $ewayBills
 * @property-read Collection<int, BrokerInvoiceLine> $brokerInvoiceLines
 */
class LorryReceipt extends Model
{
    /** @use HasFactory<LorryReceiptFactory> */
    use HasFactory, SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'company_id', 'branch_id', 'workflow_context', 'lr_number',
        'external_gr_number', 'client_invoice_number', 'client_reference_number', 'lc_number', 'lc_date', 'seal_number',
        'reference_by', 'reference_by_party_id',
        'lr_date',
        'from_text', 'to_text', 'from_station_id', 'to_station_id',
        'consignor_party_id', 'consignee_party_id', 'vehicle_id', 'driver_party_id',
        'trip_id', 'trip_sequence_no', 'trip_pickup_code', 'trip_drop_code',
        'intended_payee_type', 'intended_payee_party_id',
        'billing_customer_party_id', 'billing_scope',
        'status', 'goods_value',
        'freight_total', 'additional_charges_total', 'freight_payment_term',
        'cartage_type', 'cartage_account_id',
        'gst_liability_by', 'gst_payable_by_selection', 'gst_payable_by_party_id',
        'gst_payable_by_party_name', 'gst_payable_by_tax_liability',
        'less_advance_received', 'advance_payment_mode',
        'created_by_user_id',
        'delivered_at', 'cancelled_at', 'cancellation_remark',
    ];

    protected function casts(): array
    {
        return [
            'workflow_context' => LrWorkflowContext::class,
            'status' => LrStatus::class,
            'freight_payment_term' => PartloadFreightPaymentTerm::class,
            'lr_date' => 'date',
            'lc_date' => 'date',
            'goods_value' => 'decimal:2',
            'freight_total' => 'decimal:2',
            'additional_charges_total' => 'decimal:2',
            'less_advance_received' => 'decimal:2',
            'delivered_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (! filled($model->getAttribute('id'))) {
                $model->setAttribute('id', (string) Str::uuid());
            }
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

    /** @return BelongsTo<Station, $this> */
    public function fromStation(): BelongsTo
    {
        return $this->belongsTo(Station::class, 'from_station_id');
    }

    /** @return BelongsTo<Station, $this> */
    public function toStation(): BelongsTo
    {
        return $this->belongsTo(Station::class, 'to_station_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function consignor(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'consignor_party_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function consignee(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'consignee_party_id');
    }

    /** @return BelongsTo<Vehicle, $this> */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'driver_party_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function billingCustomer(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'billing_customer_party_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function gstPayableByParty(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'gst_payable_by_party_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function intendedPayee(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'intended_payee_party_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function referenceByParty(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'reference_by_party_id');
    }

    /** @return HasOne<Trip, $this> */
    public function trip(): HasOne
    {
        return $this->hasOne(Trip::class);
    }

    /** @return BelongsTo<Trip, $this> */
    public function linkedTrip(): BelongsTo
    {
        return $this->belongsTo(Trip::class, 'trip_id');
    }

    /** @return HasOne<LorryHire, $this> */
    public function lorryHire(): HasOne
    {
        return $this->hasOne(LorryHire::class);
    }

    /** @return HasOne<LinkedBiltyGroupMember, $this> */
    public function linkedBiltyMembership(): HasOne
    {
        return $this->hasOne(LinkedBiltyGroupMember::class);
    }

    /** @return HasOne<BrokerDelivery, $this> */
    public function delivery(): HasOne
    {
        return $this->hasOne(BrokerDelivery::class);
    }

    /** @return HasMany<LrGoodsRow, $this> */
    public function goodsRows(): HasMany
    {
        return $this->hasMany(LrGoodsRow::class)->orderBy('position');
    }

    /** @return HasMany<LrEwayBill, $this> */
    public function ewayBills(): HasMany
    {
        return $this->hasMany(LrEwayBill::class)->orderBy('valid_until')->orderBy('ewb_number');
    }

    /** @return HasMany<LrAdditionalCharge, $this> */
    public function additionalCharges(): HasMany
    {
        return $this->hasMany(LrAdditionalCharge::class);
    }

    /** @return HasMany<PartloadChallanLine, $this> */
    public function partloadChallanLines(): HasMany
    {
        return $this->hasMany(PartloadChallanLine::class);
    }

    /** @return HasMany<PartloadInwardLine, $this> */
    public function partloadInwardLines(): HasMany
    {
        return $this->hasMany(PartloadInwardLine::class);
    }

    /** @return HasOne<PartloadDeliveryReceipt, $this> */
    public function partloadDeliveryReceipt(): HasOne
    {
        return $this->hasOne(PartloadDeliveryReceipt::class);
    }

    /** @return HasMany<BrokerInvoiceLine, $this> */
    public function brokerInvoiceLines(): HasMany
    {
        return $this->hasMany(BrokerInvoiceLine::class);
    }

    /**
     * Delivered, but the Memo/POD has not been recorded yet.
     *
     * @param  Builder<LorryReceipt>  $query
     */
    public function scopeAwaitingPod(Builder $query): void
    {
        $query->where('status', LrStatus::Delivered->value)
            ->where(function (Builder $outer): void {
                $outer->whereDoesntHave('delivery', fn (Builder $delivery) => $delivery->whereNull('deleted_at'))
                    ->orWhereHas('delivery', function (Builder $delivery): void {
                        $delivery->whereNull('deleted_at')
                            ->where(function (Builder $inner): void {
                                $inner->whereNull('memo_number')
                                    ->orWhere('memo_number', '')
                                    ->orWhere('status', 'pending');
                            });
                    });
            });
    }
}
