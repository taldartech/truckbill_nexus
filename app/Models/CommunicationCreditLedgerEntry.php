<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $company_id
 * @property string $channel
 * @property string $entry_type
 * @property int $amount_micros
 * @property string|null $reference_type
 * @property string|null $reference_id
 * @property string|null $remark
 * @property string|null $settlement_key
 * @property int|null $actor_user_id
 */
class CommunicationCreditLedgerEntry extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'channel',
        'entry_type',
        'amount_micros',
        'reference_type',
        'reference_id',
        'remark',
        'settlement_key',
        'actor_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_micros' => 'int',
            'actor_user_id' => 'int',
        ];
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
