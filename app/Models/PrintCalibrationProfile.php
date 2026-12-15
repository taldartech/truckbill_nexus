<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property string $id
 * @property string $company_id
 * @property string $name
 * @property string|null $printer_label
 * @property string $offset_x_mm
 * @property string $offset_y_mm
 * @property string $scale_x
 * @property string $scale_y
 * @property bool $is_active
 */
class PrintCalibrationProfile extends Model
{
    use HasUuids;
    use SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'name',
        'printer_label',
        'offset_x_mm',
        'offset_y_mm',
        'scale_x',
        'scale_y',
        'is_active',
        'created_by_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'offset_x_mm' => 'decimal:3',
            'offset_y_mm' => 'decimal:3',
            'scale_x' => 'decimal:5',
            'scale_y' => 'decimal:5',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
