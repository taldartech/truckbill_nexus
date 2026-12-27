<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use LogicException;

/**
 * Subscription promotional coupon codes (Rules §15).
 *
 * Soft-deleted codes release their unique code slot so a replacement campaign may reuse it,
 * while hard deletion is prohibited to protect billing/audit history.
 *
 * @property string $id
 * @property string $code
 * @property string $discount_type
 * @property string $discount_value
 * @property int $extra_months
 * @property list<string> $applicable_modules
 * @property Carbon $starts_on
 * @property Carbon|null $ends_on
 * @property int|null $max_uses
 * @property int $uses_count
 * @property bool $is_active
 * @property int|null $created_by_user_id
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SubscriptionPromoCode extends Model
{
    use HasUuids, SoftDeletes;

    public const TYPE_PERCENTAGE = 'percentage';

    public const TYPE_FIXED = 'fixed';

    public const TYPE_EXTRA_MONTHS = 'extra_months';

    /** @var list<string> */
    public const DISCOUNT_TYPES = [
        self::TYPE_PERCENTAGE,
        self::TYPE_FIXED,
        self::TYPE_EXTRA_MONTHS,
    ];

    protected $fillable = [
        'code',
        'discount_type',
        'discount_value',
        'extra_months',
        'applicable_modules',
        'starts_on',
        'ends_on',
        'max_uses',
        'uses_count',
        'is_active',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'discount_value' => 'decimal:2',
            'extra_months' => 'integer',
            'applicable_modules' => 'array',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'max_uses' => 'integer',
            'uses_count' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return Attribute<string, string>
     */
    protected function code(): Attribute
    {
        return Attribute::make(
            set: static fn (mixed $value): string => Str::upper(trim((string) $value)),
        );
    }

    /**
     * @param  list<string>  $modules
     */
    public function appliesToModules(array $modules): bool
    {
        $selected = array_values(array_unique(array_filter(array_map('strval', $modules))));
        if ($selected === []) {
            return false;
        }

        $allowed = $this->applicable_modules;

        return array_intersect($selected, $allowed) !== [];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function forceDelete(): bool
    {
        throw new LogicException('Hard deletes are not allowed. Use soft delete instead.');
    }
}
