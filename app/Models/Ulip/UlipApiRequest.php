<?php

declare(strict_types=1);

namespace App\Models\Ulip;

use App\Models\Company;
use App\Models\Crm\Lead;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $execution_id
 * @property string $attempt_id
 * @property string|null $ulip_api_id
 * @property string $api_code
 * @property string $environment
 * @property string $consumer_type
 * @property int|null $user_id
 * @property string|null $company_id
 * @property string|null $branch_id
 * @property string|null $lead_id
 * @property string|null $operational_reference
 * @property string $purpose
 * @property string $correlation_id
 * @property string|null $request_identifier_masked
 * @property Carbon $requested_at
 * @property Carbon|null $dispatched_at
 * @property Carbon|null $completed_at
 * @property bool $was_dispatched
 * @property string $dispatch_state
 * @property Carbon|null $dispatch_initiated_at
 * @property int|null $http_status
 * @property string $result_status
 * @property int|null $duration_ms
 * @property string|null $retry_of_attempt_id
 * @property bool $is_authentication_call
 * @property string|null $error_classification
 * @property string|null $sanitized_message
 * @property Carbon|null $archived_at
 */
class UlipApiRequest extends Model
{
    use HasUuids;

    protected $table = 'ulip_api_requests';

    protected $fillable = [
        'execution_id',
        'attempt_id',
        'ulip_api_id',
        'api_code',
        'environment',
        'consumer_type',
        'user_id',
        'company_id',
        'branch_id',
        'lead_id',
        'operational_reference',
        'purpose',
        'correlation_id',
        'request_identifier_masked',
        'requested_at',
        'dispatched_at',
        'dispatch_initiated_at',
        'completed_at',
        'was_dispatched',
        'dispatch_state',
        'http_status',
        'result_status',
        'duration_ms',
        'retry_of_attempt_id',
        'is_authentication_call',
        'error_classification',
        'sanitized_message',
        'archived_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'dispatch_initiated_at' => 'datetime',
            'completed_at' => 'datetime',
            'archived_at' => 'datetime',
            'was_dispatched' => 'boolean',
            'is_authentication_call' => 'boolean',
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
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
