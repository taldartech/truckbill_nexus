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
 * @property string $usage_date
 * @property string $environment
 * @property string $api_code
 * @property string $scope_type
 * @property string $scope_key
 * @property string|null $company_id
 * @property int|null $user_id
 * @property int $dispatched_attempts
 * @property int $success_count
 * @property int $no_data_count
 * @property int $failed_count
 * @property int $retry_count
 * @property int $auth_request_count
 * @property int $internal_reject_count
 * @property int $uncertain_count
 */
class UlipApiUsageDaily extends Model
{
    use HasUuids;

    protected $table = 'ulip_api_usage_daily';

    protected $fillable = [
        'usage_date',
        'environment',
        'api_code',
        'scope_type',
        'scope_key',
        'company_id',
        'user_id',
        'dispatched_attempts',
        'success_count',
        'no_data_count',
        'failed_count',
        'retry_count',
        'auth_request_count',
        'internal_reject_count',
        'uncertain_count',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'dispatched_attempts' => 'integer',
            'success_count' => 'integer',
            'no_data_count' => 'integer',
            'failed_count' => 'integer',
            'retry_count' => 'integer',
            'auth_request_count' => 'integer',
            'internal_reject_count' => 'integer',
            'uncertain_count' => 'integer',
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
