<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * User-confirmed link between a FASTag plaza name and a TOLL_01 plaza.
 *
 * @property string $id
 * @property string $company_id
 * @property string $source_key
 * @property string $source_name
 * @property string $toll_plaza_id
 * @property int|null $confirmed_by_user_id
 * @property-read TollPlaza $tollPlaza
 */
class TollPlazaMapping extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id',
        'source_key',
        'source_name',
        'toll_plaza_id',
        'confirmed_by_user_id',
    ];

    /** @return BelongsTo<TollPlaza, $this> */
    public function tollPlaza(): BelongsTo
    {
        return $this->belongsTo(TollPlaza::class);
    }
}
