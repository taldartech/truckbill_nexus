<?php

namespace App\Domains\Subscription\Catalogue;

use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Support\DecimalMath;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionPlan;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Internal Admin maintenance of the active subscription catalogue (module plans and add-ons).
 *
 * Prices change in place on the active catalogue version: every contract item, payment intent
 * and invoice already snapshots its own price, so edits only affect future quotes and renewals.
 */
final class SubscriptionCatalogueAdminService
{
    public const BYTES_PER_GB = 1073741824;

    public function __construct(
        private readonly AuditedTransaction $tx = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly AddonDependencyResolver $addonDependencies = new AddonDependencyResolver,
    ) {}

    public function activeCatalogue(): ?SubscriptionCatalogueVersion
    {
        return SubscriptionCatalogueVersion::query()
            ->where('is_active', true)
            ->where('status', SubscriptionCatalogueVersion::STATUS_PUBLISHED)
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', now()))
            ->orderByDesc('effective_from')
            ->first();
    }

    public function resolveEditableCatalogue(?string $catalogueVersionId = null): SubscriptionCatalogueVersion
    {
        if ($catalogueVersionId !== null && trim($catalogueVersionId) !== '') {
            $requested = SubscriptionCatalogueVersion::query()->find($catalogueVersionId);
            if ($requested === null) {
                throw new SubscriptionDomainException('Requested catalogue version does not exist.');
            }
            if ($requested->status === SubscriptionCatalogueVersion::STATUS_ARCHIVED) {
                throw new SubscriptionDomainException('Archived catalogue versions are immutable.');
            }

            return $requested;
        }

        return $this->activeCatalogueOrFail();
    }

    /**
     * @param  array{module: string, name: string, annual_price: string|int|float, capacity_units: int, catalogue_version_id?: string|null}  $data
     */
    public function createPlan(array $data): SubscriptionPlan
    {
        $catalogue = $this->resolveEditableCatalogue($data['catalogue_version_id'] ?? null);
        $module = SubscriptionModule::tryFrom($data['module']);
        if ($module === null) {
            throw ValidationException::withMessages(['module' => 'Select a valid transport module.']);
        }

        $name = trim($data['name']);
        $code = Str::slug($name, '_');
        $duplicate = SubscriptionPlan::query()
            ->where('catalogue_version_id', $catalogue->id)
            ->where('module', $module->value)
            ->where(fn ($q) => $q->where('code', $code)->orWhereRaw('LOWER(name) = ?', [mb_strtolower($name)]))
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['name' => 'A plan with this name already exists for the module.']);
        }

        return $this->tx->run(fn (): SubscriptionPlan => $this->withPlatformTenant(function () use ($catalogue, $module, $name, $code, $data): SubscriptionPlan {
            $plan = SubscriptionPlan::query()->create([
                'catalogue_version_id' => $catalogue->id,
                'module' => $module->value,
                'code' => $code,
                'name' => $name,
                'annual_price' => $this->price($data['annual_price']),
                'capacity_units' => max(0, (int) $data['capacity_units']),
                'sort_order' => (int) SubscriptionPlan::query()
                    ->where('catalogue_version_id', $catalogue->id)
                    ->where('module', $module->value)
                    ->max('sort_order') + 1,
                'is_active' => true,
            ]);

            $this->audit->write(
                action: AuditAction::Created,
                subjectType: SubscriptionPlan::class,
                subjectId: $plan->id,
                remark: 'Create subscription plan '.$plan->name,
                before: null,
                after: $plan->toArray(),
            );

            return $plan;
        }));
    }

    /**
     * @param  array{name: string, annual_price: string|int|float, capacity_units: int, is_active: bool}  $data
     */
    public function updatePlan(SubscriptionPlan $plan, array $data, string $remark): SubscriptionPlan
    {
        $this->assertEditableCatalogue((string) $plan->catalogue_version_id);
        $trimmedRemark = $this->requireRemark($remark);

        return $this->tx->run(fn (): SubscriptionPlan => $this->withPlatformTenant(function () use ($plan, $data, $trimmedRemark): SubscriptionPlan {
            $locked = SubscriptionPlan::query()->whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $before = $locked->toArray();
            $locked->fill([
                'name' => trim($data['name']),
                'annual_price' => $this->price($data['annual_price']),
                'capacity_units' => max(0, (int) $data['capacity_units']),
                'is_active' => $data['is_active'],
            ]);
            $this->assertHasChanges($locked->isDirty());
            $locked->save();

            $this->audit->write(
                action: AuditAction::Updated,
                subjectType: SubscriptionPlan::class,
                subjectId: $locked->id,
                remark: $trimmedRemark,
                before: $before,
                after: $locked->toArray(),
            );

            return $locked;
        }));
    }

    /**
     * @param  array{
     *     name: string,
     *     code?: string|null,
     *     catalogue_version_id?: string|null,
     *     addon_type?: string,
     *     parent_mode?: string,
     *     required_parent_modules?: list<string>,
     *     required_parent_addon_codes?: list<string>,
     *     annual_price: string|int|float,
     *     charge_type?: string,
     *     unit_label?: string|null,
     *     is_quantifiable?: bool,
     *     min_quantity?: int,
     *     max_quantity?: int|null,
     *     quantity_increment?: int,
     *     available_on_new_purchase?: bool,
     *     available_on_renewal?: bool,
     *     description?: string|null,
     *     credit_units_per_unit?: int|null,
     *     storage_gb_per_unit?: int|null,
     *     is_active?: bool
     * }  $data
     */
    public function createAddon(array $data, string $remark = ''): SubscriptionAddon
    {
        $catalogue = $this->resolveEditableCatalogue($data['catalogue_version_id'] ?? null);
        $name = trim($data['name']);
        $code = isset($data['code']) && trim((string) $data['code']) !== ''
            ? Str::slug(trim((string) $data['code']), '_')
            : Str::slug($name, '_');

        $duplicate = SubscriptionAddon::query()
            ->where('catalogue_version_id', $catalogue->id)
            ->where(fn ($q) => $q->where('code', $code)->orWhereRaw('LOWER(name) = ?', [mb_strtolower($name)]))
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['name' => 'An add-on with this name or code already exists in the catalogue.']);
        }

        $addonType = (string) ($data['addon_type'] ?? 'feature');
        if (! in_array($addonType, AddonDependencyResolver::ADDON_TYPES, true)) {
            throw ValidationException::withMessages(['addon_type' => 'Select a valid add-on type.']);
        }
        $chargeType = (string) ($data['charge_type'] ?? 'recurring');
        if (! in_array($chargeType, AddonDependencyResolver::CHARGE_TYPES, true)) {
            throw ValidationException::withMessages(['charge_type' => 'Select a valid charge type.']);
        }

        $parentMode = (string) ($data['parent_mode'] ?? AddonDependencyResolver::PARENT_MODE_NONE);
        $requiredModules = array_values(array_unique(array_map('strval', $data['required_parent_modules'] ?? [])));
        $requiredAddonCodes = array_values(array_unique(array_map('strval', $data['required_parent_addon_codes'] ?? [])));
        $minQuantity = max(1, (int) ($data['min_quantity'] ?? 1));
        $maxQuantity = isset($data['max_quantity']) ? (int) $data['max_quantity'] : null;
        $quantityIncrement = max(1, (int) ($data['quantity_increment'] ?? 1));

        $this->addonDependencies->validateConfiguration(
            catalogue: $catalogue,
            addonCode: $code,
            parentMode: $parentMode,
            requiredModules: $requiredModules,
            requiredAddonCodes: $requiredAddonCodes,
            minQuantity: $minQuantity,
            maxQuantity: $maxQuantity,
            quantityIncrement: $quantityIncrement,
        );

        $auditRemark = trim($remark) !== '' ? trim($remark) : 'Create subscription add-on '.$name;

        return $this->tx->run(fn (): SubscriptionAddon => $this->withPlatformTenant(function () use (
            $catalogue,
            $code,
            $name,
            $addonType,
            $chargeType,
            $parentMode,
            $requiredModules,
            $requiredAddonCodes,
            $minQuantity,
            $maxQuantity,
            $quantityIncrement,
            $data,
            $auditRemark,
        ): SubscriptionAddon {
            $addon = SubscriptionAddon::query()->create([
                'catalogue_version_id' => $catalogue->id,
                'code' => $code,
                'addon_type' => $addonType,
                'parent_mode' => $parentMode,
                'required_parent_modules' => $requiredModules,
                'required_parent_addon_codes' => $requiredAddonCodes,
                'name' => $name,
                'description' => isset($data['description']) ? trim((string) $data['description']) : null,
                'annual_price' => $this->price($data['annual_price']),
                'billing_period' => 'yearly',
                'charge_type' => $chargeType,
                'unit_label' => isset($data['unit_label']) && trim((string) $data['unit_label']) !== ''
                    ? trim((string) $data['unit_label'])
                    : null,
                'is_quantifiable' => (bool) ($data['is_quantifiable'] ?? false),
                'min_quantity' => $minQuantity,
                'max_quantity' => $maxQuantity,
                'quantity_increment' => $quantityIncrement,
                'available_on_new_purchase' => (bool) ($data['available_on_new_purchase'] ?? true),
                'available_on_renewal' => (bool) ($data['available_on_renewal'] ?? true),
                'credit_units_per_unit' => max(0, (int) ($data['credit_units_per_unit'] ?? 0)),
                'storage_bytes_per_unit' => isset($data['storage_gb_per_unit']) && (int) $data['storage_gb_per_unit'] > 0
                    ? (int) $data['storage_gb_per_unit'] * self::BYTES_PER_GB
                    : 0,
                'sort_order' => (int) SubscriptionAddon::query()
                    ->where('catalogue_version_id', $catalogue->id)
                    ->max('sort_order') + 10,
                'is_active' => (bool) ($data['is_active'] ?? true),
            ]);

            $this->audit->write(
                action: AuditAction::Created,
                subjectType: SubscriptionAddon::class,
                subjectId: $addon->id,
                remark: $auditRemark,
                before: null,
                after: $addon->toArray(),
            );

            return $addon;
        }));
    }

    /**
     * @param  array{
     *     name: string,
     *     annual_price: string|int|float,
     *     credit_units_per_unit?: int|null,
     *     storage_gb_per_unit?: int|null,
     *     is_active: bool,
     *     addon_type?: string,
     *     parent_mode?: string,
     *     required_parent_modules?: list<string>,
     *     required_parent_addon_codes?: list<string>,
     *     charge_type?: string,
     *     unit_label?: string|null,
     *     is_quantifiable?: bool,
     *     min_quantity?: int,
     *     max_quantity?: int|null,
     *     quantity_increment?: int,
     *     available_on_new_purchase?: bool,
     *     available_on_renewal?: bool,
     *     description?: string|null
     * }  $data
     */
    public function updateAddon(SubscriptionAddon $addon, array $data, string $remark): SubscriptionAddon
    {
        $this->assertEditableCatalogue((string) $addon->catalogue_version_id);
        $trimmedRemark = $this->requireRemark($remark);
        $catalogue = $this->resolveEditableCatalogue((string) $addon->catalogue_version_id);

        $parentMode = array_key_exists('parent_mode', $data)
            ? (string) $data['parent_mode']
            : $addon->parentMode();
        $requiredModules = array_key_exists('required_parent_modules', $data)
            ? array_values(array_unique(array_map('strval', $data['required_parent_modules'])))
            : $addon->requiredModules();
        $requiredAddonCodes = array_key_exists('required_parent_addon_codes', $data)
            ? array_values(array_unique(array_map('strval', $data['required_parent_addon_codes'])))
            : $addon->requiredAddonCodes();
        $minQuantity = array_key_exists('min_quantity', $data)
            ? max(1, (int) $data['min_quantity'])
            : max(1, (int) ($addon->min_quantity ?? 1));
        $maxQuantity = array_key_exists('max_quantity', $data)
            ? ($data['max_quantity'] !== null ? (int) $data['max_quantity'] : null)
            : ($addon->max_quantity !== null ? (int) $addon->max_quantity : null);
        $quantityIncrement = array_key_exists('quantity_increment', $data)
            ? max(1, (int) $data['quantity_increment'])
            : max(1, (int) ($addon->quantity_increment ?? 1));

        $this->addonDependencies->validateConfiguration(
            catalogue: $catalogue,
            addonCode: $addon->code,
            parentMode: $parentMode,
            requiredModules: $requiredModules,
            requiredAddonCodes: $requiredAddonCodes,
            minQuantity: $minQuantity,
            maxQuantity: $maxQuantity,
            quantityIncrement: $quantityIncrement,
        );

        return $this->tx->run(fn (): SubscriptionAddon => $this->withPlatformTenant(function () use (
            $addon,
            $data,
            $trimmedRemark,
            $parentMode,
            $requiredModules,
            $requiredAddonCodes,
            $minQuantity,
            $maxQuantity,
            $quantityIncrement,
        ): SubscriptionAddon {
            $locked = SubscriptionAddon::query()->whereKey($addon->id)->lockForUpdate()->firstOrFail();
            $before = $locked->toArray();
            $attributes = [
                'name' => trim($data['name']),
                'annual_price' => $this->price($data['annual_price']),
                'is_active' => $data['is_active'],
                'parent_mode' => $parentMode,
                'required_parent_modules' => $requiredModules,
                'required_parent_addon_codes' => $requiredAddonCodes,
                'min_quantity' => $minQuantity,
                'max_quantity' => $maxQuantity,
                'quantity_increment' => $quantityIncrement,
            ];
            if (array_key_exists('addon_type', $data)) {
                if (! in_array($data['addon_type'], AddonDependencyResolver::ADDON_TYPES, true)) {
                    throw ValidationException::withMessages(['addon_type' => 'Select a valid add-on type.']);
                }
                $attributes['addon_type'] = $data['addon_type'];
            }
            if (array_key_exists('charge_type', $data)) {
                if (! in_array($data['charge_type'], AddonDependencyResolver::CHARGE_TYPES, true)) {
                    throw ValidationException::withMessages(['charge_type' => 'Select a valid charge type.']);
                }
                $attributes['charge_type'] = $data['charge_type'];
            }
            if (array_key_exists('is_quantifiable', $data)) {
                $attributes['is_quantifiable'] = (bool) $data['is_quantifiable'];
            }
            if (array_key_exists('unit_label', $data)) {
                $attributes['unit_label'] = $data['unit_label'] !== null && trim((string) $data['unit_label']) !== ''
                    ? trim((string) $data['unit_label'])
                    : null;
            }
            if (array_key_exists('available_on_new_purchase', $data)) {
                $attributes['available_on_new_purchase'] = (bool) $data['available_on_new_purchase'];
            }
            if (array_key_exists('available_on_renewal', $data)) {
                $attributes['available_on_renewal'] = (bool) $data['available_on_renewal'];
            }
            if (array_key_exists('description', $data)) {
                $attributes['description'] = $data['description'] !== null ? trim((string) $data['description']) : null;
            }
            if ((int) $locked->credit_units_per_unit > 0 && isset($data['credit_units_per_unit'])) {
                $attributes['credit_units_per_unit'] = max(1, (int) $data['credit_units_per_unit']);
            }
            if ((int) $locked->storage_bytes_per_unit > 0 && isset($data['storage_gb_per_unit'])) {
                $attributes['storage_bytes_per_unit'] = max(1, (int) $data['storage_gb_per_unit']) * self::BYTES_PER_GB;
            }
            $locked->fill($attributes);
            $this->assertHasChanges($locked->isDirty());
            $locked->save();

            $this->audit->write(
                action: AuditAction::Updated,
                subjectType: SubscriptionAddon::class,
                subjectId: $locked->id,
                remark: $trimmedRemark,
                before: $before,
                after: $locked->toArray(),
            );

            return $locked;
        }));
    }

    private function activeCatalogueOrFail(): SubscriptionCatalogueVersion
    {
        return $this->activeCatalogue()
            ?? throw new SubscriptionDomainException('No active subscription catalogue is configured.');
    }

    private function assertEditableCatalogue(string $catalogueVersionId): void
    {
        $target = SubscriptionCatalogueVersion::query()->find($catalogueVersionId);
        if ($target === null) {
            throw new SubscriptionDomainException('Catalogue version not found.');
        }
        if ($target->is_active || $target->status === SubscriptionCatalogueVersion::STATUS_DRAFT) {
            return;
        }

        throw new SubscriptionDomainException('Only active or draft subscription catalogues can be edited.');
    }

    private function requireRemark(string $remark): string
    {
        $trimmed = trim($remark);
        if ($trimmed === '') {
            throw ValidationException::withMessages(['remark' => 'An edit remark is required.']);
        }

        return $trimmed;
    }

    private function assertHasChanges(bool $isDirty): void
    {
        if (! $isDirty) {
            throw ValidationException::withMessages(['catalogue' => 'No changes to save.']);
        }
    }

    private function price(string|int|float $value): string
    {
        $price = DecimalMath::of((string) $value, 2);
        if (DecimalMath::compare($price, '0', 2) <= 0) {
            throw ValidationException::withMessages(['annual_price' => 'Annual price must be greater than zero.']);
        }

        return $price;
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
