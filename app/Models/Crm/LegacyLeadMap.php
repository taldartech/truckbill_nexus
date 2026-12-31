<?php

declare(strict_types=1);

namespace App\Models\Crm;

use App\Models\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Permanent source reference for a migrated legacy CRM lead.
 *
 * @property string $id
 * @property string $source_application
 * @property int $legacy_lead_id
 * @property string $nexus_lead_id
 * @property Carbon $imported_at
 */
class LegacyLeadMap extends Model
{
    use HasUuids;

    protected $table = 'crm_legacy_lead_maps';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'source_application',
        'legacy_lead_id',
        'nexus_lead_id',
        'imported_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'legacy_lead_id' => 'integer',
            'imported_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'nexus_lead_id');
    }
}
