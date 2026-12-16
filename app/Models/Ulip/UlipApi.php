<?php

declare(strict_types=1);

namespace App\Models\Ulip;

use App\Domains\Ulip\Enums\UlipImplementationStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $code
 * @property string $name
 * @property string $category
 * @property string|null $description
 * @property string|null $adapter_key
 * @property string|null $upstream_path
 * @property list<string>|null $supported_consumer_types
 * @property list<string>|null $approved_purposes
 * @property UlipImplementationStatus $implementation_status
 * @property string $staging_verification_status
 * @property string $production_authorization_status
 * @property bool $is_enabled
 * @property string $data_retention_policy
 * @property string|null $approval_reference
 * @property int|null $default_daily_limit
 * @property int|null $default_monthly_limit
 * @property Carbon|null $last_successful_at
 */
class UlipApi extends Model
{
    use HasUuids;
    use SoftDeletes;

    protected $table = 'ulip_apis';

    protected $fillable = [
        'code',
        'name',
        'category',
        'description',
        'adapter_key',
        'upstream_path',
        'supported_consumer_types',
        'approved_purposes',
        'implementation_status',
        'staging_verification_status',
        'production_authorization_status',
        'is_enabled',
        'data_retention_policy',
        'approval_reference',
        'default_daily_limit',
        'default_monthly_limit',
        'last_successful_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'supported_consumer_types' => 'array',
            'approved_purposes' => 'array',
            'implementation_status' => UlipImplementationStatus::class,
            'is_enabled' => 'boolean',
            'default_daily_limit' => 'integer',
            'default_monthly_limit' => 'integer',
            'last_successful_at' => 'datetime',
        ];
    }

    public function isImplemented(): bool
    {
        return $this->implementation_status === UlipImplementationStatus::Implemented;
    }

    /**
     * @return HasMany<UlipApiPermission, $this>
     */
    public function permissions(): HasMany
    {
        return $this->hasMany(UlipApiPermission::class, 'ulip_api_id');
    }

    /**
     * @return HasMany<UlipApiLimit, $this>
     */
    public function limits(): HasMany
    {
        return $this->hasMany(UlipApiLimit::class, 'ulip_api_id');
    }

    /**
     * @return HasMany<UlipApiRequest, $this>
     */
    public function requests(): HasMany
    {
        return $this->hasMany(UlipApiRequest::class, 'ulip_api_id');
    }
}
