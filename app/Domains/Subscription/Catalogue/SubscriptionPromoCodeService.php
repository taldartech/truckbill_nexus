<?php

namespace App\Domains\Subscription\Catalogue;

use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Support\DecimalMath;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\SubscriptionPromoCode;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Subscription promotional code administration, validation and atomic redemption (Rules §15).
 */
final class SubscriptionPromoCodeService
{
    public function __construct(
        private readonly AuditedTransaction $tx = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /**
     * @return Collection<int, SubscriptionPromoCode>
     */
    public function list(?string $search = null, string $status = 'all'): Collection
    {
        $query = SubscriptionPromoCode::query()
            ->with('createdBy:id,name,email')
            ->orderByDesc('is_active')
            ->orderByDesc('created_at');

        if ($status === 'active') {
            $query->where('is_active', true);
        } elseif ($status === 'inactive') {
            $query->where('is_active', false);
        }

        $trimmed = trim((string) $search);
        if ($trimmed !== '') {
            $like = '%'.mb_strtolower($trimmed).'%';
            $query->whereRaw('LOWER(code) LIKE ?', [$like]);
        }

        return $query->get();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data): SubscriptionPromoCode
    {
        $normalized = $this->validatePayload($data, null);

        return $this->tx->run(fn (): SubscriptionPromoCode => $this->withPlatformTenant(function () use ($actor, $normalized): SubscriptionPromoCode {
            $promo = SubscriptionPromoCode::query()->create(array_merge($normalized, [
                'id' => (string) Str::uuid(),
                'uses_count' => 0,
                'created_by_user_id' => $actor->id,
            ]));

            $this->audit->write(
                action: AuditAction::Created,
                subjectType: SubscriptionPromoCode::class,
                subjectId: $promo->id,
                remark: 'Create subscription promo code '.$promo->code,
                before: null,
                after: $promo->toArray(),
            );

            return $promo->fresh('createdBy') ?? $promo;
        }));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, SubscriptionPromoCode $promo, array $data, string $remark): SubscriptionPromoCode
    {
        $trimmedRemark = trim($remark);
        if ($trimmedRemark === '') {
            throw ValidationException::withMessages(['remark' => 'An edit remark is required.']);
        }

        $normalized = $this->validatePayload($data, $promo->id);

        return $this->tx->run(fn (): SubscriptionPromoCode => $this->withPlatformTenant(function () use ($promo, $normalized, $trimmedRemark): SubscriptionPromoCode {
            $locked = SubscriptionPromoCode::query()->whereKey($promo->id)->lockForUpdate()->firstOrFail();
            $before = $locked->toArray();

            $locked->fill($normalized);
            if (! $locked->isDirty()) {
                throw ValidationException::withMessages(['promo_code' => 'No changes to save.']);
            }
            $locked->save();

            $fresh = $locked->fresh('createdBy') ?? $locked;

            $this->audit->write(
                action: AuditAction::Updated,
                subjectType: SubscriptionPromoCode::class,
                subjectId: $locked->id,
                remark: $trimmedRemark,
                before: $before,
                after: $fresh->toArray(),
            );

            return $fresh;
        }));
    }

    public function softDelete(User $actor, SubscriptionPromoCode $promo, string $remark): SubscriptionPromoCode
    {
        $trimmedRemark = trim($remark);
        if ($trimmedRemark === '') {
            throw ValidationException::withMessages(['remark' => 'A deletion remark is required.']);
        }

        return $this->tx->run(fn (): SubscriptionPromoCode => $this->withPlatformTenant(function () use ($promo, $trimmedRemark): SubscriptionPromoCode {
            $locked = SubscriptionPromoCode::query()->whereKey($promo->id)->lockForUpdate()->firstOrFail();
            $before = $locked->toArray();
            $locked->delete();

            $fresh = SubscriptionPromoCode::withTrashed()->findOrFail($locked->id);

            $this->audit->write(
                action: AuditAction::Deleted,
                subjectType: SubscriptionPromoCode::class,
                subjectId: $locked->id,
                remark: $trimmedRemark,
                before: $before,
                after: $fresh->toArray(),
            );

            return $fresh;
        }));
    }

    /**
     * Validate an optional promo code against selected modules and date window.
     *
     * @param  list<string>  $selectedModules
     */
    public function validateForQuote(string $rawCode, array $selectedModules, ?CarbonImmutable $asOf = null): SubscriptionPromoCode
    {
        $code = Str::upper(trim($rawCode));
        if ($code === '') {
            throw new SubscriptionDomainException('Invalid promo code.');
        }

        $promo = SubscriptionPromoCode::query()
            ->where('code', $code)
            ->first();

        if ($promo === null) {
            throw new SubscriptionDomainException('Invalid promo code.');
        }

        if (! $promo->is_active) {
            throw new SubscriptionDomainException('Promo code is not active.');
        }

        $today = ($asOf ?? app(SubscriptionClock::class)->now())->startOfDay();
        $startsOn = CarbonImmutable::parse($promo->starts_on->toDateString())->startOfDay();
        if ($today->lessThan($startsOn)) {
            throw new SubscriptionDomainException('Promo code is not yet active.');
        }

        if ($promo->ends_on !== null) {
            $endsOn = CarbonImmutable::parse($promo->ends_on->toDateString())->startOfDay();
            if ($today->greaterThan($endsOn)) {
                throw new SubscriptionDomainException('Promo code has expired.');
            }
        }

        if ($promo->max_uses !== null && $promo->uses_count >= $promo->max_uses) {
            throw new SubscriptionDomainException('Promo code usage limit reached.');
        }

        if ($selectedModules === [] || ! $promo->appliesToModules($selectedModules)) {
            throw new SubscriptionDomainException('Promo code is not valid for this product.');
        }

        return $promo;
    }

    /**
     * Atomically claim one redemption unit, respecting max_uses without race over-allocation.
     */
    public function consumeRedemption(string $promoId): bool
    {
        $affected = SubscriptionPromoCode::query()
            ->whereKey($promoId)
            ->where('is_active', true)
            ->where(function ($query): void {
                $query->whereNull('max_uses')
                    ->orWhereColumn('uses_count', '<', 'max_uses');
            })
            ->increment('uses_count');

        return $affected === 1;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function validatePayload(array $data, ?string $ignoreId): array
    {
        $code = Str::upper(trim((string) ($data['code'] ?? '')));
        if ($code === '' || preg_match('/^[A-Z0-9_-]{2,64}$/', $code) !== 1) {
            throw ValidationException::withMessages([
                'code' => 'Promo code must be 2–64 uppercase letters, numbers, hyphens or underscores.',
            ]);
        }

        $duplicate = SubscriptionPromoCode::query()
            ->where('code', $code)
            ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages([
                'code' => 'An active promo code with this code already exists.',
            ]);
        }

        $discountType = (string) ($data['discount_type'] ?? '');
        if (! in_array($discountType, SubscriptionPromoCode::DISCOUNT_TYPES, true)) {
            throw ValidationException::withMessages([
                'discount_type' => 'Select a valid discount type (percentage, fixed, or extra_months).',
            ]);
        }

        $discountValue = '0.00';
        $extraMonths = 0;

        if ($discountType === SubscriptionPromoCode::TYPE_PERCENTAGE) {
            $rawVal = $data['discount_value'] ?? null;
            if (! is_numeric($rawVal)) {
                throw ValidationException::withMessages(['discount_value' => 'Discount percentage is required.']);
            }
            $discountValue = DecimalMath::of((string) $rawVal, 2);
            if (DecimalMath::compare($discountValue, '0', 2) <= 0 || DecimalMath::compare($discountValue, '100', 2) > 0) {
                throw ValidationException::withMessages([
                    'discount_value' => 'Percentage discount must be between 0.01 and 100.',
                ]);
            }
        } elseif ($discountType === SubscriptionPromoCode::TYPE_FIXED) {
            $rawVal = $data['discount_value'] ?? null;
            if (! is_numeric($rawVal)) {
                throw ValidationException::withMessages(['discount_value' => 'Discount amount is required.']);
            }
            $discountValue = DecimalMath::of((string) $rawVal, 2);
            if (DecimalMath::compare($discountValue, '0', 2) <= 0) {
                throw ValidationException::withMessages([
                    'discount_value' => 'Fixed discount amount must be greater than zero.',
                ]);
            }
        } else {
            $extraMonths = (int) ($data['extra_months'] ?? 0);
            if ($extraMonths < 1 || $extraMonths > 24) {
                throw ValidationException::withMessages([
                    'extra_months' => 'Extra months must be between 1 and 24.',
                ]);
            }
        }

        $validModules = array_map(static fn (SubscriptionModule $m): string => $m->value, SubscriptionModule::cases());
        $modules = array_values(array_unique(array_filter(
            array_map('strval', is_array($data['applicable_modules'] ?? null) ? $data['applicable_modules'] : []),
            static fn (string $m): bool => in_array($m, $validModules, true),
        )));
        if ($modules === []) {
            throw ValidationException::withMessages([
                'applicable_modules' => 'Select at least one applicable module.',
            ]);
        }

        $startsRaw = trim((string) ($data['starts_on'] ?? ''));
        if ($startsRaw === '' || strtotime($startsRaw) === false) {
            throw ValidationException::withMessages([
                'starts_on' => 'A valid start date is required.',
            ]);
        }
        $startsOn = CarbonImmutable::parse($startsRaw)->toDateString();

        $endsRaw = filled($data['ends_on'] ?? null) ? trim((string) $data['ends_on']) : null;
        $endsOn = null;
        if ($endsRaw !== null) {
            if (strtotime($endsRaw) === false) {
                throw ValidationException::withMessages([
                    'ends_on' => 'End date must be a valid date.',
                ]);
            }
            $endsOn = CarbonImmutable::parse($endsRaw)->toDateString();
            if ($endsOn < $startsOn) {
                throw ValidationException::withMessages([
                    'ends_on' => 'End date must be on or after the start date.',
                ]);
            }
        }

        $maxUses = null;
        if (filled($data['max_uses'] ?? null)) {
            $maxUses = (int) $data['max_uses'];
            if ($maxUses < 1) {
                throw ValidationException::withMessages([
                    'max_uses' => 'Maximum uses must be at least 1.',
                ]);
            }
        }

        return [
            'code' => $code,
            'discount_type' => $discountType,
            'discount_value' => $discountValue,
            'extra_months' => $extraMonths,
            'applicable_modules' => $modules,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'max_uses' => $maxUses,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
        ];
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
