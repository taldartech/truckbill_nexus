<?php

namespace App\Models;

use App\Domains\Enquiry\Enums\QuotationSelectionStatus;
use Carbon\CarbonImmutable;
use Database\Factories\EnquiryQuotationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property QuotationSelectionStatus $selection_status
 * @property string|null $quoted_freight
 * @property string|null $agreed_freight
 * @property string|null $extra_charges_amount
 * @property Carbon|null $quotation_date
 * @property CarbonImmutable|null $finalized_at
 */
class EnquiryQuotation extends Model
{
    /** @use HasFactory<EnquiryQuotationFactory> */
    use HasFactory, SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'enquiry_id',
        'transporter_party_id',
        'quotation_date',
        'quoted_freight',
        'agreed_freight',
        'rate_basis',
        'rate_semantics',
        'vehicle_type_id',
        'vehicle_quantity',
        'advance_amount',
        'payment_terms',
        'expected_delivery_duration',
        'valid_until',
        'extra_charges_amount',
        'extra_charges_description',
        'remarks',
        'selection_status',
        'source',
        'finalized_at',
        'finalized_by_user_id',
        'revision_count',
    ];

    protected function casts(): array
    {
        return [
            'quotation_date' => 'date',
            'quoted_freight' => 'decimal:2',
            'agreed_freight' => 'decimal:2',
            'advance_amount' => 'decimal:2',
            'extra_charges_amount' => 'decimal:2',
            'vehicle_quantity' => 'integer',
            'revision_count' => 'integer',
            'valid_until' => 'immutable_datetime',
            'finalized_at' => 'immutable_datetime',
            'selection_status' => QuotationSelectionStatus::class,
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

    /** @return BelongsTo<Enquiry, $this> */
    public function enquiry(): BelongsTo
    {
        return $this->belongsTo(Enquiry::class);
    }

    /** @return BelongsTo<Party, $this> */
    public function transporter(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'transporter_party_id');
    }

    /** @return BelongsTo<OwnerCatalogueItem, $this> */
    public function vehicleType(): BelongsTo
    {
        return $this->belongsTo(OwnerCatalogueItem::class, 'vehicle_type_id');
    }

    /** @return BelongsTo<User, $this> */
    public function finalizedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalized_by_user_id');
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** @return HasMany<EnquiryQuotationRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(EnquiryQuotationRevision::class, 'quotation_id')->orderByDesc('revision_number');
    }
}
