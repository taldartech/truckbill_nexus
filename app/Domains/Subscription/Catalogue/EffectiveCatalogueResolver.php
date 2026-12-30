<?php

declare(strict_types=1);

namespace App\Domains\Subscription\Catalogue;

use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\CompanySubscription;
use App\Models\SubscriptionCatalogueVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Single authoritative resolver for commercial subscription catalogue versions.
 * Strictly separates currently effective published catalogues from future scheduled,
 * draft, archived, and historical contracted catalogues.
 */
final class EffectiveCatalogueResolver
{
    private readonly SubscriptionClock $clock;

    public function __construct(?SubscriptionClock $clock = null)
    {
        $this->clock = $clock ?? app(SubscriptionClock::class);
    }

    /**
     * Returns the single currently effective published catalogue version as of $asOf.
     * Never returns a draft or future-scheduled version even if is_active = true.
     */
    public function resolveLive(?CarbonImmutable $asOf = null): ?SubscriptionCatalogueVersion
    {
        $now = ($asOf ?? $this->clock->now())->timezone(config('subscription.timezone', 'Asia/Kolkata'));

        return SubscriptionCatalogueVersion::query()
            ->where('status', SubscriptionCatalogueVersion::STATUS_PUBLISHED)
            ->where('is_active', true)
            ->where(function ($query) use ($now): void {
                $query->whereNull('effective_from')
                    ->orWhere('effective_from', '<=', $now);
            })
            ->orderByDesc('effective_from')
            ->orderByDesc('published_at')
            ->orderByDesc('created_at')
            ->first();
    }

    public function resolveLiveOrFail(?CarbonImmutable $asOf = null): SubscriptionCatalogueVersion
    {
        $live = $this->resolveLive($asOf);
        if ($live === null) {
            throw new SubscriptionDomainException('No currently effective published subscription catalogue is configured.');
        }

        return $live;
    }

    /**
     * @return Collection<int, SubscriptionCatalogueVersion>
     */
    public function resolveScheduled(?CarbonImmutable $asOf = null): Collection
    {
        $now = ($asOf ?? $this->clock->now())->timezone(config('subscription.timezone', 'Asia/Kolkata'));

        return SubscriptionCatalogueVersion::query()
            ->where('status', SubscriptionCatalogueVersion::STATUS_PUBLISHED)
            ->where('is_active', true)
            ->whereNotNull('effective_from')
            ->where('effective_from', '>', $now)
            ->orderBy('effective_from')
            ->orderBy('published_at')
            ->get();
    }

    public function resolveDraft(): ?SubscriptionCatalogueVersion
    {
        return SubscriptionCatalogueVersion::query()
            ->where('status', SubscriptionCatalogueVersion::STATUS_DRAFT)
            ->orderByDesc('created_at')
            ->first();
    }

    /**
     * @return Collection<int, SubscriptionCatalogueVersion>
     */
    public function resolveArchived(): Collection
    {
        return SubscriptionCatalogueVersion::query()
            ->where('status', SubscriptionCatalogueVersion::STATUS_ARCHIVED)
            ->orderByDesc('effective_from')
            ->orderByDesc('created_at')
            ->get();
    }

    /**
     * Resolves a company's contracted catalogue even after that version has been archived,
     * falling back to the currently effective live catalogue only when the company has no pinned version.
     */
    public function resolveForCompanyContract(
        ?CompanySubscription $subscription,
        ?CarbonImmutable $asOf = null,
    ): ?SubscriptionCatalogueVersion {
        if ($subscription !== null && $subscription->catalogue_version_id !== '') {
            $contracted = SubscriptionCatalogueVersion::query()->find($subscription->catalogue_version_id);
            if ($contracted !== null) {
                return $contracted;
            }
        }

        return $this->resolveLive($asOf);
    }

    public function isLive(SubscriptionCatalogueVersion $version, ?CarbonImmutable $asOf = null): bool
    {
        $live = $this->resolveLive($asOf);

        return $live !== null && $live->id === $version->id;
    }

    public function isScheduled(SubscriptionCatalogueVersion $version, ?CarbonImmutable $asOf = null): bool
    {
        if ($version->status !== SubscriptionCatalogueVersion::STATUS_PUBLISHED || ! $version->is_active || $version->effective_from === null) {
            return false;
        }

        $now = ($asOf ?? $this->clock->now())->timezone(config('subscription.timezone', 'Asia/Kolkata'));

        return CarbonImmutable::instance($version->effective_from)->greaterThan($now);
    }
}
