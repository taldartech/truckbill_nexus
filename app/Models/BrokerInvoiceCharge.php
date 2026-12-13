<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\CustomerInvoice\Enums\InvoiceAdjustmentEntryKind;
use App\Domains\CustomerInvoice\Enums\InvoiceAdjustmentTaxTreatment;
use App\Domains\OwnFleet\Invoice\Enums\TripInvoiceChargeType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * Invoice-level custom charge on a unified FTL / Broker customer invoice (PO-FTL-OWNFLEET-EXTRAS).
 *
 * @property InvoiceAdjustmentEntryKind $entry_kind
 * @property InvoiceAdjustmentTaxTreatment $tax_treatment
 * @property TripInvoiceChargeType $charge_type
 */
class BrokerInvoiceCharge extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'broker_invoice_id',
        'entry_kind',
        'tax_treatment',
        'charge_type',
        'description',
        'amount',
    ];

    protected function casts(): array
    {
        return [
            'entry_kind' => InvoiceAdjustmentEntryKind::class,
            'tax_treatment' => InvoiceAdjustmentTaxTreatment::class,
            'charge_type' => TripInvoiceChargeType::class,
            'amount' => 'decimal:2',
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

    /** @return BelongsTo<BrokerInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(BrokerInvoice::class, 'broker_invoice_id');
    }
}
