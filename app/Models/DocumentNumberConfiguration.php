<?php

namespace App\Models;

use App\Domains\Numbering\Enums\DocumentNumberResetFrequency;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use Database\Factories\DocumentNumberConfigurationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property DocumentNumberType $document_type
 * @property DocumentNumberScopeType $numbering_scope
 * @property DocumentNumberResetFrequency $reset_frequency
 * @property string|null $numbering_pattern
 * @property string|null $prefix
 * @property string|null $suffix
 * @property int $starting_number
 * @property int $number_of_digits
 * @property bool $include_financial_year
 * @property bool $include_branch_code
 */
class DocumentNumberConfiguration extends Model
{
    /** @use HasFactory<DocumentNumberConfigurationFactory> */
    use HasFactory;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'document_type',
        'numbering_scope',
        'numbering_pattern',
        'prefix',
        'suffix',
        'starting_number',
        'number_of_digits',
        'reset_frequency',
        'include_financial_year',
        'include_branch_code',
    ];

    protected function casts(): array
    {
        return [
            'document_type' => DocumentNumberType::class,
            'numbering_scope' => DocumentNumberScopeType::class,
            'reset_frequency' => DocumentNumberResetFrequency::class,
            'starting_number' => 'integer',
            'number_of_digits' => 'integer',
            'include_financial_year' => 'boolean',
            'include_branch_code' => 'boolean',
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

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return HasMany<DocumentNumberConfigurationChange, $this> */
    public function changes(): HasMany
    {
        return $this->hasMany(DocumentNumberConfigurationChange::class, 'configuration_id');
    }
}
