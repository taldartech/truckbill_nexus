<?php

declare(strict_types=1);

namespace App\Models\Support;

use App\Domains\Support\Enums\SupportTicketPriority;
use Database\Factories\Support\SupportSlaRuleFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $name
 * @property SupportTicketPriority $priority
 * @property int|null $first_response_minutes
 * @property int|null $resolution_minutes
 * @property bool $is_active
 */
class SupportSlaRule extends Model
{
    /** @use HasFactory<SupportSlaRuleFactory> */
    use HasFactory, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'priority',
        'first_response_minutes',
        'resolution_minutes',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'priority' => SupportTicketPriority::class,
            'first_response_minutes' => 'integer',
            'resolution_minutes' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    protected static function newFactory(): SupportSlaRuleFactory
    {
        return SupportSlaRuleFactory::new();
    }
}
