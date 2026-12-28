<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\Ulip\Enums\TollCategory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One FASTag toll crossing. A null trip_id means the trip assignment needs review.
 *
 * @property string $id
 * @property string $company_id
 * @property string $vehicle_id
 * @property string|null $trip_id
 * @property string $seq_no
 * @property CarbonImmutable $crossed_at
 * @property string|null $lane_direction
 * @property string $toll_plaza_name
 * @property string|null $toll_plaza_geocode
 * @property string|null $latitude
 * @property string|null $longitude
 * @property string|null $vehicle_type
 * @property string $vehicle_reg_no
 * @property bool $assignment_confirmed
 * @property string|null $toll_plaza_id
 * @property list<string>|null $plaza_candidate_ids
 * @property string|null $matched_toll_code
 * @property string|null $matched_toll_name
 * @property string|null $matched_state_name
 * @property TollCategory|null $toll_category
 * @property bool $category_confirmed
 * @property string|null $estimated_charge
 * @property Carbon|null $rate_effective_from
 * @property Carbon|null $rate_revision_on
 * @property array<string, string|null>|null $rate_snapshot
 * @property string|null $rate_unavailable_reason
 * @property string|null $trip_expense_id
 * @property string|null $confirmed_amount
 * @property CarbonImmutable $last_fetched_at
 * @property-read TripExpense|null $tripExpense
 * @property-read TollPlaza|null $tollPlaza
 */
class TripTollTransaction extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id',
        'vehicle_id',
        'trip_id',
        'seq_no',
        'crossed_at',
        'lane_direction',
        'toll_plaza_name',
        'toll_plaza_geocode',
        'latitude',
        'longitude',
        'vehicle_type',
        'vehicle_reg_no',
        'assignment_confirmed',
        'toll_plaza_id',
        'plaza_candidate_ids',
        'matched_toll_code',
        'matched_toll_name',
        'matched_state_name',
        'toll_category',
        'category_confirmed',
        'estimated_charge',
        'rate_effective_from',
        'rate_revision_on',
        'rate_snapshot',
        'rate_unavailable_reason',
        'trip_expense_id',
        'confirmed_amount',
        'last_fetched_at',
    ];

    protected function casts(): array
    {
        return [
            'crossed_at' => 'immutable_datetime',
            'latitude' => 'decimal:6',
            'longitude' => 'decimal:6',
            'assignment_confirmed' => 'boolean',
            'plaza_candidate_ids' => 'array',
            'toll_category' => TollCategory::class,
            'category_confirmed' => 'boolean',
            'estimated_charge' => 'decimal:2',
            'rate_effective_from' => 'date',
            'rate_revision_on' => 'date',
            'rate_snapshot' => 'array',
            'confirmed_amount' => 'decimal:2',
            'last_fetched_at' => 'immutable_datetime',
        ];
    }

    /**
     * The linked expense while it is still active.
     */
    public function activeExpense(): ?TripExpense
    {
        return $this->trip_expense_id === null ? null : $this->tripExpense;
    }

    /** @return BelongsTo<TripExpense, $this> */
    public function tripExpense(): BelongsTo
    {
        return $this->belongsTo(TripExpense::class);
    }

    /** @return BelongsTo<TollPlaza, $this> */
    public function tollPlaza(): BelongsTo
    {
        return $this->belongsTo(TollPlaza::class);
    }
}
