<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Company-wide and Branch-level communication policy preferences.
 *
 * @property string $id
 * @property string $company_id
 * @property string|null $branch_id
 * @property string $branch_scope_key
 * @property string $event_code
 * @property string $channel
 * @property bool $enabled
 * @property string $dispatch_mode
 * @property array<int, string>|null $recipient_roles
 * @property int|null $updated_by_user_id
 */
class CompanyCommunicationPreference extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'branch_scope_key',
        'event_code',
        'channel',
        'enabled',
        'dispatch_mode',
        'recipient_roles',
        'updated_by_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'enabled' => 'bool',
            'recipient_roles' => 'array',
            'updated_by_user_id' => 'int',
        ];
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public static function scopeKeyFor(?string $branchId): string
    {
        return $branchId !== null && $branchId !== '' ? $branchId : 'company';
    }
}
