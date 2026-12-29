<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Carbon;

/**
 * Company-scoped cache of a toll plaza and its latest published TOLL_01 tariff.
 *
 * @property string $id
 * @property string $company_id
 * @property string $toll_code
 * @property string $toll_name
 * @property string $normalized_name
 * @property string|null $state_name
 * @property string|null $latitude
 * @property string|null $longitude
 * @property string|null $piu
 * @property string|null $ro
 * @property Carbon|null $effective_from
 * @property Carbon|null $revision_on
 * @property array<string, array<string, string|null>> $rates
 * @property Carbon $fetched_at
 */
class TollPlaza extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id',
        'toll_code',
        'toll_name',
        'normalized_name',
        'state_name',
        'latitude',
        'longitude',
        'piu',
        'ro',
        'effective_from',
        'revision_on',
        'rates',
        'fetched_at',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:6',
            'longitude' => 'decimal:6',
            'effective_from' => 'date',
            'revision_on' => 'date',
            'rates' => 'array',
            'fetched_at' => 'datetime',
        ];
    }
}
