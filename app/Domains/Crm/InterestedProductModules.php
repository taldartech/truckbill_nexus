<?php

declare(strict_types=1);

namespace App\Domains\Crm;

use App\Domains\Crm\Enums\InterestedProduct;
use App\Domains\Subscription\Enums\SubscriptionModule;
use Illuminate\Validation\ValidationException;

/**
 * Maps CRM interested-product selections to authoritative SubscriptionModule codes.
 * Single source of truth for Lead multi-select ↔ core module entitlement.
 */
final class InterestedProductModules
{
    /** @var list<string> */
    public const SELECTABLE = [
        InterestedProduct::Broker->value,
        InterestedProduct::OwnFleet->value,
        InterestedProduct::Partload->value,
    ];

    /**
     * @param  list<string|InterestedProduct>|null  $products
     * @return list<string>
     */
    public static function normalize(?array $products): array
    {
        if ($products === null || $products === []) {
            return [];
        }

        $normalized = [];
        foreach ($products as $product) {
            $value = $product instanceof InterestedProduct
                ? $product->value
                : strtolower(trim((string) $product));

            if ($value === InterestedProduct::Combined->value) {
                foreach (self::SELECTABLE as $module) {
                    $normalized[$module] = $module;
                }

                continue;
            }

            if ($value === InterestedProduct::Undecided->value || $value === '') {
                continue;
            }

            if (! in_array($value, self::SELECTABLE, true)) {
                throw ValidationException::withMessages([
                    'interested_products' => "Unknown interested product [{$value}].",
                ]);
            }

            $normalized[$value] = $value;
        }

        return self::orderedValues($normalized);
    }

    /**
     * Expand a legacy single enum into the multi-select list.
     *
     * @return list<string>
     */
    public static function fromLegacy(InterestedProduct|string|null $legacy): array
    {
        if ($legacy === null) {
            return [];
        }

        $value = $legacy instanceof InterestedProduct ? $legacy->value : strtolower(trim((string) $legacy));

        return match ($value) {
            InterestedProduct::Broker->value => [InterestedProduct::Broker->value],
            InterestedProduct::OwnFleet->value => [InterestedProduct::OwnFleet->value],
            InterestedProduct::Partload->value => [InterestedProduct::Partload->value],
            InterestedProduct::Combined->value => self::SELECTABLE,
            default => [],
        };
    }

    /**
     * Denormalized single-value column for legacy filters / duplicate indexes.
     *
     * @param  list<string>  $products
     */
    public static function legacyScalar(array $products): InterestedProduct
    {
        $normalized = self::normalize($products);
        if ($normalized === []) {
            return InterestedProduct::Undecided;
        }
        if (count($normalized) === 1) {
            return InterestedProduct::from($normalized[0]);
        }
        if (count($normalized) === 3) {
            return InterestedProduct::Combined;
        }

        // Two-product combinations have no dedicated legacy enum — store Combined
        // for index compatibility while interested_products remains authoritative.
        return InterestedProduct::Combined;
    }

    /**
     * @param  list<string>  $products
     * @return list<SubscriptionModule>
     */
    public static function toSubscriptionModules(array $products): array
    {
        $modules = [];
        foreach (self::normalize($products) as $code) {
            $module = SubscriptionModule::tryFrom($code);
            if ($module !== null) {
                $modules[$module->value] = $module;
            }
        }

        $ordered = [];
        foreach (SubscriptionModule::cases() as $case) {
            if (isset($modules[$case->value])) {
                $ordered[] = $case;
            }
        }

        return $ordered;
    }

    /**
     * Human-readable labels for UI / confirmation dialogs.
     *
     * @param  list<string>  $products
     * @return list<string>
     */
    public static function labels(array $products): array
    {
        $labels = [];
        foreach (self::normalize($products) as $code) {
            $labels[] = match ($code) {
                InterestedProduct::Broker->value => 'Broker',
                InterestedProduct::OwnFleet->value => 'OwnFleet',
                InterestedProduct::Partload->value => 'Partload',
                default => $code,
            };
        }

        return $labels;
    }

    /**
     * @param  array<string, string>  $map
     * @return list<string>
     */
    private static function orderedValues(array $map): array
    {
        $ordered = [];
        foreach (self::SELECTABLE as $code) {
            if (isset($map[$code])) {
                $ordered[] = $code;
            }
        }

        return $ordered;
    }
}
