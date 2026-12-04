<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\EnquiryConversionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Authoritative enquiry-to-operations conversion header (ADR-016 for Broker Bilty + Lorry Hire).
 *
 * @property CarbonImmutable $converted_at
 */
class EnquiryConversion extends Model
{
    /** @use HasFactory<EnquiryConversionFactory> */
    use HasFactory;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'enquiry_id',
        'workflow_context',
        'finalized_quotation_id',
        'idempotency_key',
        'converted_by_user_id',
        'converted_at',
    ];

    protected function casts(): array
    {
        return ['converted_at' => 'immutable_datetime'];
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

    /** @return BelongsTo<EnquiryQuotation, $this> */
    public function finalizedQuotation(): BelongsTo
    {
        return $this->belongsTo(EnquiryQuotation::class, 'finalized_quotation_id');
    }

    /** @return BelongsTo<User, $this> */
    public function convertedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'converted_by_user_id');
    }

    /** @return HasMany<EnquiryConversionLorryReceipt, $this> */
    public function lorryReceiptLinks(): HasMany
    {
        return $this->hasMany(EnquiryConversionLorryReceipt::class);
    }
}
