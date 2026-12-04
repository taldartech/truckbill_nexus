<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\OwnFleetAssets\Enums\WorkshopType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $company_id
 * @property string|null $branch_id
 * @property string $code
 * @property string $name
 * @property WorkshopType $workshop_type
 * @property string|null $vendor_party_id
 * @property string|null $associated_store_id
 * @property string|null $address
 * @property string|null $contact_person
 * @property string|null $contact_phone
 * @property list<string>|null $available_services
 * @property bool $is_active
 */
class Workshop extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'code',
        'name',
        'workshop_type',
        'vendor_party_id',
        'associated_store_id',
        'address',
        'contact_person',
        'contact_phone',
        'available_services',
        'is_active',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'workshop_type' => WorkshopType::class,
            'available_services' => 'array',
            'is_active' => 'boolean',
            'created_by_user_id' => 'integer',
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

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Party, $this> */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'vendor_party_id');
    }

    /** @return BelongsTo<FleetStore, $this> */
    public function associatedStore(): BelongsTo
    {
        return $this->belongsTo(FleetStore::class, 'associated_store_id');
    }

    /** @return HasMany<JobCard, $this> */
    public function jobCards(): HasMany
    {
        return $this->hasMany(JobCard::class, 'workshop_id');
    }
}
