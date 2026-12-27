<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property int $recipient_user_id
 * @property string|null $company_id
 * @property string|null $branch_id
 * @property string $event_code
 * @property string $category
 * @property string $title
 * @property string $body
 * @property string|null $source_type
 * @property string|null $source_id
 * @property string|null $route_name
 * @property array<string, mixed>|null $route_params
 * @property string|null $dedupe_key
 * @property Carbon|null $read_at
 */
class InAppNotification extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'recipient_user_id',
        'company_id',
        'branch_id',
        'event_code',
        'category',
        'title',
        'body',
        'source_type',
        'source_id',
        'route_name',
        'route_params',
        'dedupe_key',
        'read_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'route_params' => 'array',
            'read_at' => 'immutable_datetime',
        ];
    }

    public function isUnread(): bool
    {
        return $this->read_at === null;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }
}
