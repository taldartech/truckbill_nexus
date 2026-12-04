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
 * @property string $domain
 * @property string $catalogue_type
 * @property string $name
 * @property string $name_normalized
 * @property string|null $code
 * @property array<string, mixed>|null $meta
 * @property bool $is_system_default
 * @property bool $is_active
 * @property int $sort_order
 */
class FleetAssetCatalogue extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'domain',
        'catalogue_type',
        'name',
        'name_normalized',
        'code',
        'meta',
        'is_system_default',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'is_system_default' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (! filled($model->getAttribute('id'))) {
                $model->setAttribute('id', (string) Str::uuid());
            }
            $name = trim((string) $model->getAttribute('name'));
            $model->setAttribute('name', $name);
            $model->setAttribute('name_normalized', strtolower($name));
        });

        static::updating(function (self $model): void {
            if ($model->isDirty('name')) {
                $name = trim((string) $model->getAttribute('name'));
                $model->setAttribute('name', $name);
                $model->setAttribute('name_normalized', strtolower($name));
            }
        });
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
