<?php

namespace App\Models\Crm;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property bool $auto_assign_enabled
 * @property int|null $assign_to_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CrmLeadAssignmentSetting extends Model
{
    public const SINGLETON_ID = 1;

    public $incrementing = false;

    protected $table = 'crm_lead_assignment_settings';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'id',
        'auto_assign_enabled',
        'assign_to_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'auto_assign_enabled' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assign_to_user_id');
    }
}
