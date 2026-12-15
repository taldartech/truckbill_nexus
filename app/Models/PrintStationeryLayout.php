<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Files\StoredFile;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property string $id
 * @property string $company_id
 * @property string $document_type
 * @property string $name
 * @property string $printing_mode
 * @property string|null $paper_size
 * @property string $paper_width_mm
 * @property string $paper_height_mm
 * @property string $orientation
 * @property int $copies_per_sheet
 * @property array<string, mixed> $layout_json
 * @property int $schema_version
 * @property string|null $reference_background_file_id
 * @property string $reference_opacity
 * @property bool $is_active
 */
class PrintStationeryLayout extends Model
{
    use HasUuids;
    use SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'document_type',
        'name',
        'printing_mode',
        'paper_size',
        'paper_width_mm',
        'paper_height_mm',
        'orientation',
        'copies_per_sheet',
        'layout_json',
        'schema_version',
        'reference_background_file_id',
        'reference_opacity',
        'is_active',
        'created_by_user_id',
        'updated_by_user_id',
        'delete_remark',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'layout_json' => 'array',
            'paper_width_mm' => 'decimal:3',
            'paper_height_mm' => 'decimal:3',
            'reference_opacity' => 'decimal:3',
            'copies_per_sheet' => 'integer',
            'schema_version' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** @return BelongsTo<StoredFile, $this> */
    public function referenceBackground(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'reference_background_file_id');
    }

    /** @return HasMany<PrintStationeryLayoutAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(PrintStationeryLayoutAssignment::class, 'print_stationery_layout_id');
    }
}
