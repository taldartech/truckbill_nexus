<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * @property string $id
 * @property string $event_code
 * @property string $channel
 * @property string $name
 * @property string $language
 * @property string|null $subject
 * @property string $body
 * @property array<string, mixed>|null $variables
 * @property string|null $provider_template_ref
 * @property string $approval_status
 * @property int $version
 * @property bool $is_active
 */
class CommunicationTemplate extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'event_code',
        'channel',
        'name',
        'language',
        'subject',
        'body',
        'variables',
        'provider_template_ref',
        'approval_status',
        'version',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'variables' => 'array',
            'version' => 'int',
            'is_active' => 'bool',
        ];
    }
}
