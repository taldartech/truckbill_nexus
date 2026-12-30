<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\WhatsApp\Enums\WhatsAppMessagePurpose;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property WhatsAppMessagePurpose $purpose
 * @property string $language
 * @property string $whatsapp_template_id
 * @property bool $is_active
 * @property int|null $updated_by_user_id
 * @property-read WhatsAppTemplate $template
 */
class WhatsAppTemplateMapping extends Model
{
    use HasUuids;

    protected $table = 'whatsapp_template_mappings';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'purpose',
        'language',
        'whatsapp_template_id',
        'is_active',
        'updated_by_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'purpose' => WhatsAppMessagePurpose::class,
            'is_active' => 'bool',
        ];
    }

    /**
     * @return BelongsTo<WhatsAppTemplate, $this>
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(WhatsAppTemplate::class, 'whatsapp_template_id');
    }
}
