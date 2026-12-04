<?php

namespace App\Domains\Subscription\Catalogue;

use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionCatalogueVersion;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Evaluates and validates configurable parent dependencies for subscription add-ons.
 */
final class AddonDependencyResolver
{
    public const PARENT_MODE_NONE = 'none';

    public const PARENT_MODE_SINGLE = 'single';

    public const PARENT_MODE_ANY = 'any';

    public const PARENT_MODE_ALL = 'all';

    /** @var list<string> */
    public const PARENT_MODES = [
        self::PARENT_MODE_NONE,
        self::PARENT_MODE_SINGLE,
        self::PARENT_MODE_ANY,
        self::PARENT_MODE_ALL,
    ];

    /** @var list<string> */
    public const ADDON_TYPES = [
        'feature',
        'capacity',
        'credit',
        'storage',
    ];

    /** @var list<string> */
    public const CHARGE_TYPES = [
        'recurring',
        'one_time',
        'usage_pack',
    ];

    /**
     * @param  list<string>  $moduleCodes
     * @param  list<string>  $addonCodes
     * @return array{eligible: bool, reason: ?string}
     */
    public function resolveEligibility(
        SubscriptionAddon $addon,
        array $moduleCodes,
        array $addonCodes = [],
        string $context = 'purchase',
        ?int $quantity = null,
    ): array {
        if (! $addon->is_active) {
            return [
                'eligible' => false,
                'reason' => "Add-on \"{$addon->name}\" is currently inactive.",
            ];
        }

        if ($context === 'initial' && ! $addon->available_on_new_purchase) {
            return [
                'eligible' => false,
                'reason' => "Add-on \"{$addon->name}\" is not available for new subscriptions.",
            ];
        }

        if ($context === 'renewal' && ! $addon->available_on_renewal) {
            return [
                'eligible' => false,
                'reason' => "Add-on \"{$addon->name}\" is not available for renewals.",
            ];
        }

        if ($quantity !== null && $addon->is_quantifiable) {
            $min = max(1, (int) ($addon->min_quantity ?? 1));
            $inc = max(1, (int) ($addon->quantity_increment ?? 1));
            $max = $addon->max_quantity !== null ? (int) $addon->max_quantity : null;

            if ($quantity < $min) {
                return [
                    'eligible' => false,
                    'reason' => "Add-on \"{$addon->name}\" requires a minimum quantity of {$min}.",
                ];
            }
            if ($max !== null && $quantity > $max) {
                return [
                    'eligible' => false,
                    'reason' => "Add-on \"{$addon->name}\" supports a maximum quantity of {$max}.",
                ];
            }
            if (($quantity - $min) % $inc !== 0) {
                return [
                    'eligible' => false,
                    'reason' => "Add-on \"{$addon->name}\" quantity must change in increments of {$inc} starting from {$min}.",
                ];
            }
        }

        $mode = $addon->parentMode();
        if ($mode === self::PARENT_MODE_NONE) {
            return ['eligible' => true, 'reason' => null];
        }

        $reqModules = $addon->requiredModules();
        $reqAddons = $addon->requiredAddonCodes();
        if ($reqModules === [] && $reqAddons === []) {
            return ['eligible' => true, 'reason' => null];
        }

        $activeModules = array_flip(array_map('strval', $moduleCodes));
        $activeAddons = array_flip(array_map('strval', $addonCodes));

        $missingModules = array_values(array_filter(
            $reqModules,
            static fn (string $m): bool => ! isset($activeModules[$m]),
        ));
        $missingAddons = array_values(array_filter(
            $reqAddons,
            static fn (string $code): bool => ! isset($activeAddons[$code]),
        ));

        if ($mode === self::PARENT_MODE_ALL) {
            if ($missingModules === [] && $missingAddons === []) {
                return ['eligible' => true, 'reason' => null];
            }

            return [
                'eligible' => false,
                'reason' => $this->buildMissingReason($addon, $missingModules, $missingAddons, allRequired: true),
            ];
        }

        // 'single' or 'any': at least one parent dependency must be satisfied.
        $satisfiedModules = count($reqModules) - count($missingModules);
        $satisfiedAddons = count($reqAddons) - count($missingAddons);

        if ($satisfiedModules > 0 || $satisfiedAddons > 0) {
            return ['eligible' => true, 'reason' => null];
        }

        return [
            'eligible' => false,
            'reason' => $this->buildMissingReason($addon, $reqModules, $reqAddons, allRequired: false),
        ];
    }

    /**
     * @param  list<string>  $moduleCodes
     * @param  list<string>  $addonCodes
     */
    public function isEligible(
        SubscriptionAddon $addon,
        array $moduleCodes,
        array $addonCodes = [],
        string $context = 'purchase',
        ?int $quantity = null,
    ): bool {
        return $this->resolveEligibility($addon, $moduleCodes, $addonCodes, $context, $quantity)['eligible'];
    }

    /**
     * Filter a collection of add-ons respecting transitive add-on parent dependencies.
     *
     * @param  Collection<int, SubscriptionAddon>  $addons
     * @param  list<string>  $moduleCodes
     * @param  list<string>  $seedAddonCodes  Already-eligible active parent add-on codes
     * @return list<string> Eligible add-on codes
     */
    public function filterTransitivelyEligibleCodes(
        Collection $addons,
        array $moduleCodes,
        string $context = 'purchase',
        array $seedAddonCodes = [],
    ): array {
        $byCode = $addons->keyBy('code');
        $included = [];
        foreach ($seedAddonCodes as $seedCode) {
            if ($seedCode !== '') {
                $included[$seedCode] = true;
            }
        }
        $changed = true;

        while ($changed) {
            $changed = false;
            foreach ($byCode as $code => $addon) {
                if (isset($included[$code])) {
                    continue;
                }
                if ($this->isEligible($addon, $moduleCodes, array_keys($included), $context)) {
                    $included[$code] = true;
                    $changed = true;
                }
            }
        }

        return array_keys($included);
    }

    /**
     * Validate Admin dependency configuration and guarantee acyclic add-on graphs.
     *
     * @param  list<string>  $requiredModules
     * @param  list<string>  $requiredAddonCodes
     */
    public function validateConfiguration(
        SubscriptionCatalogueVersion $catalogue,
        ?string $addonCode,
        string $parentMode,
        array $requiredModules,
        array $requiredAddonCodes,
        int $minQuantity = 1,
        ?int $maxQuantity = null,
        int $quantityIncrement = 1,
    ): void {
        if (! in_array($parentMode, self::PARENT_MODES, true)) {
            throw ValidationException::withMessages(['parent_mode' => 'Select a valid dependency mode.']);
        }

        $validModuleValues = array_map(static fn (SubscriptionModule $m): string => $m->value, SubscriptionModule::cases());
        $cleanModules = array_values(array_unique(array_filter(array_map('strval', $requiredModules))));
        foreach ($cleanModules as $mod) {
            if (! in_array($mod, $validModuleValues, true)) {
                throw ValidationException::withMessages(['required_parent_modules' => "Unknown module dependency [{$mod}]."]);
            }
        }

        $cleanAddons = array_values(array_unique(array_filter(array_map('strval', $requiredAddonCodes))));
        if ($addonCode !== null && in_array($addonCode, $cleanAddons, true)) {
            throw ValidationException::withMessages(['required_parent_addon_codes' => 'An add-on cannot depend on itself.']);
        }

        $catalogueAddons = SubscriptionAddon::query()
            ->where('catalogue_version_id', $catalogue->id)
            ->get()
            ->keyBy('code');

        foreach ($cleanAddons as $code) {
            if (! $catalogueAddons->has($code)) {
                throw ValidationException::withMessages(['required_parent_addon_codes' => "Unknown add-on dependency [{$code}]."]);
            }
        }

        $totalParents = count($cleanModules) + count($cleanAddons);
        if ($parentMode === self::PARENT_MODE_NONE && $totalParents > 0) {
            throw ValidationException::withMessages(['parent_mode' => 'Global add-ons cannot declare parent dependencies unless switched to single, any, or all mode.']);
        }
        if ($parentMode === self::PARENT_MODE_SINGLE && $totalParents !== 1) {
            throw ValidationException::withMessages(['required_parent_modules' => 'Single-parent mode requires exactly one parent module or add-on.']);
        }
        if (in_array($parentMode, [self::PARENT_MODE_ANY, self::PARENT_MODE_ALL], true) && $totalParents < 1) {
            throw ValidationException::withMessages(['required_parent_modules' => 'Select at least one parent module or add-on.']);
        }

        if ($minQuantity < 1) {
            throw ValidationException::withMessages(['min_quantity' => 'Minimum quantity must be at least 1.']);
        }
        if ($quantityIncrement < 1) {
            throw ValidationException::withMessages(['quantity_increment' => 'Quantity increment must be at least 1.']);
        }
        if ($maxQuantity !== null && $maxQuantity < $minQuantity) {
            throw ValidationException::withMessages(['max_quantity' => 'Maximum quantity cannot be lower than minimum quantity.']);
        }

        if ($addonCode !== null && $cleanAddons !== []) {
            $this->assertAcyclic($catalogueAddons, $addonCode, $cleanAddons);
        }
    }

    /**
     * @param  Collection<string, SubscriptionAddon>  $catalogueAddons
     * @param  list<string>  $candidateParents
     */
    private function assertAcyclic(Collection $catalogueAddons, string $startCode, array $candidateParents): void
    {
        $queue = $candidateParents;
        $visited = [];

        while ($queue !== []) {
            $current = array_shift($queue);
            if ($current === $startCode) {
                throw ValidationException::withMessages([
                    'required_parent_addon_codes' => 'Circular add-on dependency detected.',
                ]);
            }
            if (isset($visited[$current])) {
                continue;
            }
            $visited[$current] = true;

            /** @var SubscriptionAddon|null $parent */
            $parent = $catalogueAddons->get($current);
            if ($parent !== null) {
                foreach ($parent->requiredAddonCodes() as $next) {
                    $queue[] = $next;
                }
            }
        }
    }

    /**
     * @param  list<string>  $modules
     * @param  list<string>  $addons
     */
    private function buildMissingReason(
        SubscriptionAddon $addon,
        array $modules,
        array $addons,
        bool $allRequired,
    ): string {
        $labels = [];
        foreach ($modules as $mod) {
            $labels[] = match ($mod) {
                'broker' => 'Broker',
                'ownfleet' => 'OwnFleet',
                'partload' => 'Partload',
                default => ucfirst($mod),
            };
        }
        foreach ($addons as $code) {
            $labels[] = ucwords(str_replace('_', ' ', $code));
        }

        $joined = implode($allRequired ? ' and ' : ' or ', $labels);

        return $allRequired
            ? "Add-on \"{$addon->name}\" requires {$joined}."
            : "Add-on \"{$addon->name}\" requires {$joined} to be active or selected.";
    }
}
