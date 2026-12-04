<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property array<string, mixed> $previous_snapshot
 * @property array<string, mixed> $new_snapshot
 * @property CarbonImmutable $revised_at
 */
class EnquiryQuotationRevision extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'enquiry_id',
        'quotation_id',
        'revision_number',
        'previous_snapshot',
        'new_snapshot',
        'remark',
        'actor_user_id',
        'revised_at',
    ];

    protected function casts(): array
    {
        return [
            'revision_number' => 'integer',
            'previous_snapshot' => 'array',
            'new_snapshot' => 'array',
            'revised_at' => 'immutable_datetime',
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

    /** @return BelongsTo<EnquiryQuotation, $this> */
    public function quotation(): BelongsTo
    {
        return $this->belongsTo(EnquiryQuotation::class, 'quotation_id');
    }

    /** @return BelongsTo<Enquiry, $this> */
    public function enquiry(): BelongsTo
    {
        return $this->belongsTo(Enquiry::class, 'enquiry_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
