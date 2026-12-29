<?php

namespace App\Models;

use App\Domains\Tds\Enums\TdsPeriodStatus;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property TdsPeriodStatus $status
 * @property Carbon $period_starts_on
 * @property Carbon $period_ends_on
 * @property Carbon $locks_on
 * @property Carbon|null $submission_date
 * @property Carbon|null $locked_at
 * @property Carbon|null $submitted_at
 */
class CompanyTdsPeriod extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'financial_year',
        'period_year',
        'period_month',
        'period_starts_on',
        'period_ends_on',
        'locks_on',
        'status',
        'total_deducted',
        'total_adjustments',
        'tds_payable',
        'tds_submitted',
        'pending_liability',
        'submission_date',
        'challan_reference',
        'remarks',
        'locked_at',
        'locked_by_user_id',
        'submitted_at',
        'submitted_by_user_id',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'period_year' => 'integer',
            'period_month' => 'integer',
            'period_starts_on' => 'date',
            'period_ends_on' => 'date',
            'locks_on' => 'date',
            'status' => TdsPeriodStatus::class,
            'total_deducted' => 'decimal:2',
            'total_adjustments' => 'decimal:2',
            'tds_payable' => 'decimal:2',
            'tds_submitted' => 'decimal:2',
            'pending_liability' => 'decimal:2',
            'submission_date' => 'date',
            'locked_at' => 'datetime',
            'submitted_at' => 'datetime',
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

    /** @return BelongsTo<User, $this> */
    public function lockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }
}
