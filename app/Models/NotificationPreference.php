<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * @property string $id
 * @property int $user_id
 * @property string|null $company_id
 * @property string $event_code
 * @property string $channel
 * @property bool $enabled
 */
class NotificationPreference extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'company_id',
        'event_code',
        'channel',
        'enabled',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'enabled' => 'bool',
            'user_id' => 'int',
        ];
    }
}
