<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\OwnFleetAssets\Enums\DocumentCompliancePolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $company_id
 * @property string $code
 * @property string $name
 * @property bool $is_expiry_applicable
 * @property bool $is_expiry_required
 * @property bool $is_number_required
 * @property bool $is_attachment_required
 * @property array<int, int>|null $reminder_days
 * @property DocumentCompliancePolicy $compliance_policy
 * @property bool $is_system_default
 * @property bool $is_active
 * @property int $sort_order
 */
class VehicleDocumentType extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'code',
        'name',
        'is_expiry_applicable',
        'is_expiry_required',
        'is_number_required',
        'is_attachment_required',
        'reminder_days',
        'compliance_policy',
        'is_system_default',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'is_expiry_applicable' => 'boolean',
            'is_expiry_required' => 'boolean',
            'is_number_required' => 'boolean',
            'is_attachment_required' => 'boolean',
            'reminder_days' => 'array',
            'compliance_policy' => DocumentCompliancePolicy::class,
            'is_system_default' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (! filled($model->getAttribute('id'))) {
                $model->setAttribute('id', (string) Str::uuid());
            }
            if (! filled($model->getAttribute('compliance_policy'))) {
                $model->setAttribute('compliance_policy', DocumentCompliancePolicy::Warn->value);
            }
        });
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return HasMany<VehicleDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(VehicleDocument::class, 'vehicle_document_type_id');
    }

    /**
     * Normalized reminder thresholds sorted descending (e.g. [30, 15, 7, 1, 0]).
     *
     * @return list<int>
     */
    public function normalizedReminderDays(): array
    {
        $raw = is_array($this->reminder_days) ? $this->reminder_days : [30, 15, 7, 1, 0];
        $cleaned = array_values(array_unique(array_map(
            static fn (mixed $v): int => max(0, (int) $v),
            $raw,
        )));
        rsort($cleaned);

        return $cleaned !== [] ? $cleaned : [30, 15, 7, 1, 0];
    }
}
