<?php

declare(strict_types=1);

namespace App\Models\Support;

use Database\Factories\Support\SupportSettingFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property int $next_ticket_sequence
 * @property string|null $default_sla_rule_id
 * @property bool $sla_enabled
 */
class SupportSetting extends Model
{
    /** @use HasFactory<SupportSettingFactory> */
    use HasFactory, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'next_ticket_sequence',
        'default_sla_rule_id',
        'sla_enabled',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'next_ticket_sequence' => 'integer',
            'sla_enabled' => 'boolean',
        ];
    }

    protected static function newFactory(): SupportSettingFactory
    {
        return SupportSettingFactory::new();
    }

    /**
     * @return BelongsTo<SupportSlaRule, $this>
     */
    public function defaultSlaRule(): BelongsTo
    {
        return $this->belongsTo(SupportSlaRule::class, 'default_sla_rule_id');
    }
}
