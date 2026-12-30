<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * Local copy of a message template that Meta owns and approves.
 *
 * @property string $id
 * @property string $business_account_id
 * @property string|null $meta_template_id
 * @property string $name
 * @property string $language
 * @property string $category
 * @property string $status
 * @property string $parameter_format
 * @property string|null $header_format
 * @property string $body_text
 * @property list<array<string, mixed>> $components
 * @property string|null $rejection_reason
 * @property CarbonImmutable|null $status_changed_at
 * @property CarbonImmutable|null $synced_at
 */
class WhatsAppTemplate extends Model
{
    use HasUuids;

    protected $table = 'whatsapp_templates';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'business_account_id',
        'meta_template_id',
        'name',
        'language',
        'category',
        'status',
        'parameter_format',
        'header_format',
        'body_text',
        'components',
        'rejection_reason',
        'status_changed_at',
        'synced_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'components' => 'array',
            'status_changed_at' => 'immutable_datetime',
            'synced_at' => 'immutable_datetime',
        ];
    }

    /**
     * Only approved utility templates may carry transactional messages.
     */
    public function isSendable(): bool
    {
        return $this->status === 'APPROVED' && $this->category === 'UTILITY';
    }

    public function requiresDocument(): bool
    {
        return $this->header_format === 'DOCUMENT';
    }
}
