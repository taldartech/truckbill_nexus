<?php

namespace App\Models;

use App\Domains\Numbering\Enums\DocumentNumberType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $remark
 * @property Carbon|null $changed_at
 * @property int|null $previous_next_value
 * @property int|null $new_next_value
 * @property string|null $branch_id
 */
class DocumentNumberConfigurationChange extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'configuration_id',
        'branch_id',
        'document_type',
        'previous_values',
        'new_values',
        'previous_next_value',
        'new_next_value',
        'actor_user_id',
        'remark',
        'changed_at',
    ];

    protected function casts(): array
    {
        return [
            'document_type' => DocumentNumberType::class,
            'previous_values' => 'array',
            'new_values' => 'array',
            'previous_next_value' => 'integer',
            'new_next_value' => 'integer',
            'changed_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (! filled($model->getAttribute('id'))) {
                $model->setAttribute('id', (string) Str::uuid());
            }
        });
    }

    /** @return BelongsTo<DocumentNumberConfiguration, $this> */
    public function configuration(): BelongsTo
    {
        return $this->belongsTo(DocumentNumberConfiguration::class, 'configuration_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
