<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $company_id
 * @property string|null $branch_id
 * @property string $tyre_id
 * @property string|null $vendor_party_id
 * @property string $claim_number
 * @property CarbonImmutable $claim_date
 * @property string $claim_reason
 * @property string $status
 * @property string $claimed_amount
 * @property string $approved_credit_amount
 * @property string|null $replacement_tyre_id
 * @property CarbonImmutable|null $resolved_date
 * @property string|null $resolution_notes
 */
class TyreWarrantyClaim extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'tyre_id',
        'vendor_party_id',
        'claim_number',
        'claim_date',
        'claim_reason',
        'status',
        'claimed_amount',
        'approved_credit_amount',
        'replacement_tyre_id',
        'resolved_date',
        'resolution_notes',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'claim_date' => 'date',
            'resolved_date' => 'date',
            'claimed_amount' => 'decimal:2',
            'approved_credit_amount' => 'decimal:2',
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

    /** @return BelongsTo<Tyre, $this> */
    public function tyre(): BelongsTo
    {
        return $this->belongsTo(Tyre::class);
    }

    /** @return BelongsTo<Party, $this> */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'vendor_party_id');
    }

    /** @return BelongsTo<Tyre, $this> */
    public function replacementTyre(): BelongsTo
    {
        return $this->belongsTo(Tyre::class, 'replacement_tyre_id');
    }
}
