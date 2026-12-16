<?php

declare(strict_types=1);

namespace App\Models\Ulip;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $ulip_api_id
 * @property string $scope_type
 * @property string $scope_key
 * @property string|null $company_id
 * @property int|null $user_id
 * @property int|null $daily_limit
 * @property int|null $monthly_limit
 */
class UlipApiLimit extends Model
{
    use HasUuids;

    protected $table = 'ulip_api_limits';

    protected $fillable = [
        'ulip_api_id',
        'scope_type',
        'scope_key',
        'company_id',
        'user_id',
        'daily_limit',
        'monthly_limit',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'daily_limit' => 'integer',
            'monthly_limit' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<UlipApi, $this>
     */
    public function api(): BelongsTo
    {
        return $this->belongsTo(UlipApi::class, 'ulip_api_id');
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
