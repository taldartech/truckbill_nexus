<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $company_id
 * @property string|null $branch_id
 * @property string $document_type
 * @property string $print_stationery_layout_id
 * @property bool $is_default
 * @property-read Branch|null $branch
 */
class PrintStationeryLayoutAssignment extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'document_type',
        'print_stationery_layout_id',
        'is_default',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
        ];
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

    /** @return BelongsTo<PrintStationeryLayout, $this> */
    public function layout(): BelongsTo
    {
        return $this->belongsTo(PrintStationeryLayout::class, 'print_stationery_layout_id');
    }
}
