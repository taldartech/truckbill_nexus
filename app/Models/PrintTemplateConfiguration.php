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
 * @property string $template_key
 * @property string|null $paper_size
 * @property string|null $orientation
 * @property array<int, array{key: string, enabled: bool, show_freight: bool}>|null $copies
 * @property array{show_invocation?: bool, show_logo_watermark?: bool, show_company_logo?: bool}|null $options
 */
class PrintTemplateConfiguration extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'document_type',
        'template_key',
        'paper_size',
        'orientation',
        'copies',
        'options',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'copies' => 'array',
            'options' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
