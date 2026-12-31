<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * @property string $id
 * @property string $phone_hash
 * @property string $masked_phone
 * @property string $source
 * @property CarbonImmutable|null $opted_out_at
 * @property CarbonImmutable|null $opted_in_at
 */
class WhatsAppOptOut extends Model
{
    use HasUuids;

    protected $table = 'whatsapp_opt_outs';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'phone_hash',
        'masked_phone',
        'source',
        'opted_out_at',
        'opted_in_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'opted_out_at' => 'immutable_datetime',
            'opted_in_at' => 'immutable_datetime',
        ];
    }
}
