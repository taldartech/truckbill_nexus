<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $company_id
 * @property string|null $maintenance_category_id
 * @property string $code
 * @property string $name
 * @property array<int, string>|null $applicable_vehicle_types
 * @property string|null $standard_instructions
 * @property string $expected_labour_amount
 * @property array<int, array{spare_part_id: string, quantity: string}>|null $expected_spare_parts
 * @property int|null $recommended_interval_days
 * @property string|null $recommended_interval_km
 * @property bool $is_active
 * @property-read MaintenanceCategory|null $category
 */
class MaintenanceTaskMaster extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'maintenance_category_id',
        'code',
        'name',
        'applicable_vehicle_types',
        'standard_instructions',
        'expected_labour_amount',
        'expected_spare_parts',
        'recommended_interval_days',
        'recommended_interval_km',
        'is_active',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'applicable_vehicle_types' => 'array',
            'expected_labour_amount' => 'decimal:2',
            'expected_spare_parts' => 'array',
            'recommended_interval_days' => 'integer',
            'recommended_interval_km' => 'decimal:1',
            'is_active' => 'boolean',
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

    /** @return BelongsTo<MaintenanceCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(MaintenanceCategory::class, 'maintenance_category_id');
    }
}
