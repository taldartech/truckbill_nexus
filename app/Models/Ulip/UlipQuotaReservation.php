<?php

declare(strict_types=1);

namespace App\Models\Ulip;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $execution_id
 * @property string $api_code
 * @property string $environment
 * @property string $period_type
 * @property string $period_key
 * @property string $scope_type
 * @property string|null $company_id
 * @property int|null $user_id
 * @property string $status
 * @property Carbon $reserved_at
 * @property Carbon|null $resolved_at
 */
class UlipQuotaReservation extends Model
{
    use HasUuids;

    protected $table = 'ulip_quota_reservations';

    protected $fillable = [
        'execution_id',
        'api_code',
        'environment',
        'period_type',
        'period_key',
        'scope_type',
        'company_id',
        'user_id',
        'status',
        'reserved_at',
        'resolved_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reserved_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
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
