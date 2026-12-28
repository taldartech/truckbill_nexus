<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Saved ULIP FASTag snapshot for one Truck Master vehicle.
 *
 * @property string $id
 * @property string $company_id
 * @property string $vehicle_id
 * @property string $tag_id
 * @property string $registration_number
 * @property string|null $vehicle_class
 * @property string|null $tag_status
 * @property string|null $exception_code
 * @property string|null $bank_id
 * @property Carbon|null $issued_on
 * @property bool|null $is_commercial
 * @property bool $is_selected
 * @property Carbon $last_fetched_at
 */
class VehicleFastag extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id',
        'vehicle_id',
        'tag_id',
        'registration_number',
        'vehicle_class',
        'tag_status',
        'exception_code',
        'bank_id',
        'issued_on',
        'is_commercial',
        'is_selected',
        'last_fetched_at',
    ];

    protected $hidden = ['tag_id'];

    protected function casts(): array
    {
        return [
            'issued_on' => 'date',
            'is_commercial' => 'boolean',
            'is_selected' => 'boolean',
            'last_fetched_at' => 'datetime',
        ];
    }

    /**
     * NETC TAGSTATUS `A` with no exception is active; `I` is inactive.
     *
     * @return 'active'|'inactive'|'unknown'
     */
    public function statusInterpretation(): string
    {
        $status = strtoupper((string) $this->tag_status);

        return match (true) {
            $status === 'A' && in_array($this->exception_code, [null, '00'], true) => 'active',
            $status === 'I' => 'inactive',
            default => 'unknown',
        };
    }

    public function isActive(): bool
    {
        return $this->statusInterpretation() === 'active';
    }

    public function maskedTagId(): string
    {
        return str_repeat('•', 8).substr($this->tag_id, -4);
    }

    /** @return BelongsTo<Vehicle, $this> */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }
}
