<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\WhatsApp\Enums\WhatsAppMessagePurpose;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Owner-controlled WhatsApp settings for one company. Everything starts switched off.
 *
 * @property string $id
 * @property string $company_id
 * @property bool $customer_messages_enabled
 * @property bool $alerts_enabled
 * @property string|null $alert_phone
 * @property list<int>|null $authorized_user_ids
 * @property list<string>|null $enabled_purposes
 * @property int|null $authorized_by_user_id
 * @property CarbonImmutable|null $authorized_at
 */
class WhatsAppCompanySetting extends Model
{
    use HasUuids;

    protected $table = 'whatsapp_company_settings';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'customer_messages_enabled' => false,
        'alerts_enabled' => false,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'customer_messages_enabled',
        'alerts_enabled',
        'alert_phone',
        'authorized_user_ids',
        'enabled_purposes',
        'authorized_by_user_id',
        'authorized_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'customer_messages_enabled' => 'bool',
            'alerts_enabled' => 'bool',
            'authorized_user_ids' => 'array',
            'enabled_purposes' => 'array',
            'authorized_at' => 'immutable_datetime',
        ];
    }

    public static function forCompany(Company $company): self
    {
        return self::query()->firstOrNew(['company_id' => $company->id]);
    }

    public function authorizesUser(User $user): bool
    {
        return in_array((int) $user->id, $this->authorized_user_ids ?? [], true);
    }

    public function allowsPurpose(WhatsAppMessagePurpose $purpose): bool
    {
        return in_array($purpose->value, $this->enabled_purposes ?? [], true);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
