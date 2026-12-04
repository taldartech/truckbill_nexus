<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\OwnFleetAssets\Enums\SparePartClassification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $company_id
 * @property string $part_code
 * @property string $name
 * @property string|null $category_name
 * @property SparePartClassification $part_classification
 * @property string|null $manufacturer
 * @property string|null $manufacturer_part_number
 * @property string|null $alternate_part_number
 * @property string $unit_of_measurement
 * @property bool $allows_fractional_qty
 * @property string|null $hsn_code
 * @property string $gst_rate_percent
 * @property string $reorder_level
 * @property string $minimum_stock
 * @property string|null $maximum_stock
 * @property string|null $preferred_vendor_party_id
 * @property string|null $storage_location
 * @property array<int, string>|null $compatible_vehicle_types
 * @property array<int, string>|null $compatible_makes_models
 * @property string|null $description
 * @property bool $is_active
 */
class SparePart extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'part_code',
        'name',
        'category_name',
        'part_classification',
        'manufacturer',
        'manufacturer_part_number',
        'alternate_part_number',
        'unit_of_measurement',
        'allows_fractional_qty',
        'hsn_code',
        'gst_rate_percent',
        'reorder_level',
        'minimum_stock',
        'maximum_stock',
        'preferred_vendor_party_id',
        'storage_location',
        'compatible_vehicle_types',
        'compatible_makes_models',
        'description',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'part_classification' => SparePartClassification::class,
            'allows_fractional_qty' => 'boolean',
            'gst_rate_percent' => 'decimal:3',
            'reorder_level' => 'decimal:3',
            'minimum_stock' => 'decimal:3',
            'maximum_stock' => 'decimal:3',
            'compatible_vehicle_types' => 'array',
            'compatible_makes_models' => 'array',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (! filled($model->getAttribute('id'))) {
                $model->setAttribute('id', (string) Str::uuid());
            }
            if (! filled($model->getAttribute('part_classification'))) {
                $model->setAttribute('part_classification', SparePartClassification::Consumable->value);
            }
        });
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Party, $this>
     */
    public function preferredVendor(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'preferred_vendor_party_id');
    }

    /**
     * @return HasMany<StoreStockBalance, $this>
     */
    public function stockBalances(): HasMany
    {
        return $this->hasMany(StoreStockBalance::class, 'spare_part_id');
    }
}
