<?php

declare(strict_types=1);

namespace App\Models\Crm;

use App\Models\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Carbon;

/**
 * Checkpoint for a legacy CRM lead migration execution.
 *
 * @property string $id
 * @property string $mode
 * @property string $status
 * @property int $last_legacy_lead_id
 * @property array<string, mixed>|null $counts
 * @property string|null $report_path
 * @property Carbon $started_at
 * @property Carbon|null $finished_at
 */
class LegacyLeadMigrationRun extends Model
{
    use HasUuids;

    protected $table = 'crm_legacy_lead_migration_runs';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'mode',
        'status',
        'last_legacy_lead_id',
        'counts',
        'report_path',
        'started_at',
        'finished_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_legacy_lead_id' => 'integer',
            'counts' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
