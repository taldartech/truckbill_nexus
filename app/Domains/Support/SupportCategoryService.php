<?php

declare(strict_types=1);

namespace App\Domains\Support;

use App\Domains\Support\Exceptions\SupportDomainException;
use App\Models\Support\SupportCategory;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Support\Str;

final class SupportCategoryService
{
    public function __construct(
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $auditWriter = new AuditWriter,
        private readonly SupportTicketAccess $access = new SupportTicketAccess,
    ) {}

    /**
     * @param  array{name: string, description?: string|null, is_active?: bool, sort_order?: int}  $attributes
     */
    public function create(User $actor, array $attributes): SupportCategory
    {
        $this->access->assertInternalCanConfigure($actor);

        return $this->withPlatformTenant(function () use ($attributes): SupportCategory {
            return $this->auditedTransaction->run(function () use ($attributes): SupportCategory {
                $name = trim((string) $attributes['name']);
                if ($name === '') {
                    throw new SupportDomainException('Category name is required.');
                }

                $slug = Str::slug($name);
                if ($slug === '') {
                    $slug = 'category';
                }

                $baseSlug = $slug;
                $suffix = 1;
                while (SupportCategory::query()->where('slug', $slug)->exists()) {
                    $slug = $baseSlug.'-'.$suffix;
                    $suffix++;
                }

                $category = SupportCategory::query()->create([
                    'slug' => $slug,
                    'name' => $name,
                    'description' => isset($attributes['description']) ? trim((string) $attributes['description']) : null,
                    'is_active' => (bool) ($attributes['is_active'] ?? true),
                    'sort_order' => (int) ($attributes['sort_order'] ?? 0),
                ]);

                $this->auditWriter->write(
                    AuditAction::Created,
                    SupportCategory::class,
                    $category->id,
                    remark: 'Support category created',
                    before: null,
                    after: ['id' => $category->id, 'slug' => $category->slug],
                );

                return $category->refresh();
            });
        });
    }

    /**
     * @return list<SupportCategory>
     */
    public function activeCategories(): array
    {
        return array_values(SupportCategory::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->all());
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withPlatformTenant(callable $callback): mixed
    {
        $previous = TenantContextHolder::get();
        TenantContextHolder::set(new TenantContext(isInternal: true));

        try {
            return $callback();
        } finally {
            if ($previous === null) {
                TenantContextHolder::clear();
            } else {
                TenantContextHolder::set($previous);
            }
        }
    }
}
