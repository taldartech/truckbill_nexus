<?php

declare(strict_types=1);

namespace App\Domains\Crm;

use App\Models\Support\SupportCategory;
use Database\Seeders\SupportCategorySeeder;

/**
 * Maps legacy CRM ticket category strings to platform support categories.
 */
final class CrmSupportTicketCategoryMapper
{
    /**
     * @var array<string, string>
     */
    private const SLUG_ALIASES = [
        'system' => 'account-access',
        'billing' => 'billing-subscription',
        'operations' => 'operations-workflow',
        'data' => 'data-masters',
        'integration' => 'integrations',
        'other' => 'other',
    ];

    public function resolveCategoryId(string $legacyCategory): string
    {
        $trimmed = trim($legacyCategory);
        $normalized = $trimmed === '' ? 'other' : strtolower($trimmed);

        $slug = self::SLUG_ALIASES[$normalized]
            ?? str_replace('_', '-', preg_replace('/[^a-z0-9_-]+/', '-', $normalized) ?? 'other');
        if ($slug === '-') {
            $slug = 'other';
        }

        $category = SupportCategory::query()->where('slug', $slug)->first();
        if ($category !== null) {
            return $category->id;
        }

        (new SupportCategorySeeder)->run();

        $category = SupportCategory::query()->where('slug', $slug)->first();
        if ($category !== null) {
            return $category->id;
        }

        $fallback = SupportCategory::query()->where('slug', 'other')->first()
            ?? SupportCategory::query()->where('is_active', true)->orderBy('sort_order')->firstOrFail();

        return $fallback->id;
    }

    /** @var array<string, string> */
    private array $labelCache = [];

    public function labelForCategoryId(string $categoryId): string
    {
        if (isset($this->labelCache[$categoryId])) {
            return $this->labelCache[$categoryId];
        }

        $category = SupportCategory::query()->whereKey($categoryId)->first();
        $label = $category === null ? 'other' : $category->slug;
        $this->labelCache[$categoryId] = $label;

        return $label;
    }
}
