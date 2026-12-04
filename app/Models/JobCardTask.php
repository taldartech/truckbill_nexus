<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\OwnFleetAssets\Enums\JobCardTaskStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $company_id
 * @property string $job_card_id
 * @property int $sequence_no
 * @property string|null $maintenance_task_id
 * @property string $task_title
 * @property string|null $instructions
 * @property JobCardTaskStatus $status
 * @property string|null $assigned_technician
 * @property string|null $observations
 * @property string|null $actual_work_done
 * @property string|null $estimated_hours
 * @property string|null $actual_hours
 * @property CarbonImmutable|null $completed_at
 * @property int|null $completed_by_user_id
 */
class JobCardTask extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'job_card_id',
        'sequence_no',
        'maintenance_task_id',
        'task_title',
        'instructions',
        'status',
        'assigned_technician',
        'observations',
        'actual_work_done',
        'estimated_hours',
        'actual_hours',
        'completed_at',
        'completed_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => JobCardTaskStatus::class,
            'sequence_no' => 'integer',
            'estimated_hours' => 'decimal:2',
            'actual_hours' => 'decimal:2',
            'completed_at' => 'immutable_datetime',
            'completed_by_user_id' => 'integer',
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

    /** @return BelongsTo<JobCard, $this> */
    public function jobCard(): BelongsTo
    {
        return $this->belongsTo(JobCard::class);
    }

    /** @return BelongsTo<MaintenanceTaskMaster, $this> */
    public function taskMaster(): BelongsTo
    {
        return $this->belongsTo(MaintenanceTaskMaster::class, 'maintenance_task_id');
    }
}
