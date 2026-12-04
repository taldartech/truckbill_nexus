<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Maintenance;

use App\Domains\Master\Support\MasterAccess;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use App\Domains\Rbac\PermissionCodes;
use App\Models\Branch;
use App\Models\Company;
use App\Models\MaintenanceCategory;
use App\Models\MaintenanceTaskMaster;
use App\Models\SparePart;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Configurable Maintenance Categories & Reusable Service Task Masters (§45–§46).
 */
final class MaintenanceMasterService
{
    public function __construct(
        private readonly FleetAssetAccess $fleetAccess = new FleetAssetAccess,
        private readonly MasterAccess $masterAccess = new MasterAccess,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /** @return list<array{code: string, name: string}> */
    public static function defaultCategoryPresets(): array
    {
        return [
            ['code' => 'PERIODIC_SERVICE', 'name' => 'Periodic Service'],
            ['code' => 'ENGINE', 'name' => 'Engine'],
            ['code' => 'TRANSMISSION', 'name' => 'Transmission'],
            ['code' => 'CLUTCH', 'name' => 'Clutch'],
            ['code' => 'BRAKES', 'name' => 'Brakes'],
            ['code' => 'SUSPENSION', 'name' => 'Suspension'],
            ['code' => 'STEERING', 'name' => 'Steering'],
            ['code' => 'ELECTRICAL', 'name' => 'Electrical'],
            ['code' => 'COOLING_SYSTEM', 'name' => 'Cooling System'],
            ['code' => 'FUEL_SYSTEM', 'name' => 'Fuel System'],
            ['code' => 'LUBRICATION', 'name' => 'Lubrication'],
            ['code' => 'BODY_REPAIR', 'name' => 'Body Repair'],
            ['code' => 'TYRE', 'name' => 'Tyre'],
            ['code' => 'BATTERY', 'name' => 'Battery'],
            ['code' => 'BREAKDOWN', 'name' => 'Breakdown'],
            ['code' => 'OTHER', 'name' => 'Other Maintenance'],
        ];
    }

    /** @return Collection<int, MaintenanceCategory> */
    public function categories(Company $company, bool $activeOnly = false): Collection
    {
        $this->ensureDefaultsSeeded($company);

        return MaintenanceCategory::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->when($activeOnly, static fn ($q) => $q->where('is_active', true))
            ->orderByDesc('is_system_default')
            ->orderBy('name')
            ->get();
    }

    /** @return Collection<int, MaintenanceTaskMaster> */
    public function tasks(Company $company, bool $activeOnly = false): Collection
    {
        $this->ensureDefaultsSeeded($company);

        return MaintenanceTaskMaster::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->when($activeOnly, static fn ($q) => $q->where('is_active', true))
            ->with('category')
            ->orderBy('name')
            ->get();
    }

    public function ensureDefaultsSeeded(Company $company, ?User $actor = null): void
    {
        if (MaintenanceCategory::query()->where('company_id', $company->id)->whereNull('deleted_at')->exists()) {
            return;
        }

        foreach (self::defaultCategoryPresets() as $preset) {
            MaintenanceCategory::query()->updateOrCreate(
                [
                    'company_id' => $company->id,
                    'code' => $preset['code'],
                    'deleted_at' => null,
                ],
                [
                    'id' => (string) Str::uuid(),
                    'name' => $preset['name'],
                    'is_system_default' => true,
                    'is_active' => true,
                    'created_by_user_id' => $actor?->id,
                ],
            );
        }
    }

    /**
     * @param  array{code?: string|null, name: string, description?: string|null}  $payload
     */
    public function createCategory(User $actor, Company $company, ?Branch $branch, array $payload): MaintenanceCategory
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_MAINTENANCE_SCHEDULE,
            'maintenance_management',
            requireMutation: true,
        );

        $name = trim((string) $payload['name']);
        $rawCode = filled($payload['code'] ?? null)
            ? (string) $payload['code']
            : strtoupper(preg_replace('/[^A-Za-z0-9]+/', '_', $name) ?? 'CAT');
        $code = substr(trim($rawCode, '_'), 0, 60);

        if ($code === '' || MaintenanceCategory::query()->where('company_id', $company->id)->where('code', $code)->whereNull('deleted_at')->exists()) {
            throw ValidationException::withMessages(['code' => "Maintenance category [{$code}] already exists."]);
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $code, $name, $payload): MaintenanceCategory {
            return $this->auditedTransaction->run(function () use ($actor, $company, $code, $name, $payload): MaintenanceCategory {
                $cat = MaintenanceCategory::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'code' => $code,
                    'name' => $name,
                    'description' => filled($payload['description'] ?? null) ? trim((string) $payload['description']) : null,
                    'is_system_default' => false,
                    'is_active' => true,
                    'created_by_user_id' => (int) $actor->id,
                ]);

                $this->audit->write(
                    AuditAction::Created,
                    MaintenanceCategory::class,
                    $cat->id,
                    remark: "Created maintenance category [{$cat->name}]",
                    after: $cat->toArray(),
                );

                return $cat;
            });
        });
    }

    public function toggleCategory(User $actor, Company $company, ?Branch $branch, MaintenanceCategory $category, bool $isActive, string $remark): MaintenanceCategory
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_MAINTENANCE_SCHEDULE,
            'maintenance_management',
            requireMutation: true,
        );

        if ($category->company_id !== $company->id) {
            throw ValidationException::withMessages(['category' => 'Category does not belong to company.']);
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($category, $isActive, $remark): MaintenanceCategory {
            return $this->auditedTransaction->run(function () use ($category, $isActive, $remark): MaintenanceCategory {
                $before = $category->toArray();
                $category->forceFill(['is_active' => $isActive])->save();
                $this->audit->write(
                    AuditAction::Updated,
                    MaintenanceCategory::class,
                    $category->id,
                    remark: $remark,
                    before: $before,
                    after: $category->toArray(),
                );

                return $category;
            });
        });
    }

    /**
     * @param  array{
     *     code?: string|null,
     *     name: string,
     *     maintenance_category_id?: string|null,
     *     applicable_vehicle_types?: list<string>|null,
     *     standard_instructions?: string|null,
     *     expected_labour_amount?: numeric-string|float|int|null,
     *     expected_spare_parts?: list<array{spare_part_id: string, quantity: numeric-string|float|int}>|null,
     *     recommended_interval_days?: int|null,
     *     recommended_interval_km?: numeric-string|float|int|null,
     * }  $payload
     */
    public function createTask(User $actor, Company $company, ?Branch $branch, array $payload): MaintenanceTaskMaster
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_MAINTENANCE_SCHEDULE,
            'maintenance_management',
            requireMutation: true,
        );

        $name = trim((string) $payload['name']);
        $rawCode = filled($payload['code'] ?? null)
            ? (string) $payload['code']
            : strtoupper(preg_replace('/[^A-Za-z0-9]+/', '_', $name) ?? 'TASK');
        $code = substr(trim($rawCode, '_'), 0, 60);

        if ($code === '' || MaintenanceTaskMaster::query()->where('company_id', $company->id)->where('code', $code)->whereNull('deleted_at')->exists()) {
            throw ValidationException::withMessages(['code' => "Maintenance task [{$code}] already exists."]);
        }

        $categoryId = null;
        if (filled($payload['maintenance_category_id'] ?? null)) {
            $cat = MaintenanceCategory::query()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->whereKey((string) $payload['maintenance_category_id'])
                ->firstOrFail();
            $categoryId = $cat->id;
        }

        $parts = [];
        foreach ((array) ($payload['expected_spare_parts'] ?? []) as $row) {
            $partId = trim((string) $row['spare_part_id']);
            if ($partId === '') {
                continue;
            }
            $part = SparePart::query()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->whereKey($partId)
                ->firstOrFail();
            $parts[] = [
                'spare_part_id' => $part->id,
                'quantity' => FleetDecimal::scale((string) $row['quantity'], 3),
            ];
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $code, $name, $categoryId, $parts, $payload): MaintenanceTaskMaster {
            return $this->auditedTransaction->run(function () use ($actor, $company, $code, $name, $categoryId, $parts, $payload): MaintenanceTaskMaster {
                $task = MaintenanceTaskMaster::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'maintenance_category_id' => $categoryId,
                    'code' => $code,
                    'name' => $name,
                    'applicable_vehicle_types' => $payload['applicable_vehicle_types'] ?? null,
                    'standard_instructions' => filled($payload['standard_instructions'] ?? null) ? trim((string) $payload['standard_instructions']) : null,
                    'expected_labour_amount' => FleetDecimal::scale((string) ($payload['expected_labour_amount'] ?? '0'), 2),
                    'expected_spare_parts' => $parts !== [] ? $parts : null,
                    'recommended_interval_days' => isset($payload['recommended_interval_days']) ? max(1, (int) $payload['recommended_interval_days']) : null,
                    'recommended_interval_km' => filled($payload['recommended_interval_km'] ?? null)
                        ? FleetDecimal::scale((string) $payload['recommended_interval_km'], 1)
                        : null,
                    'is_active' => true,
                    'created_by_user_id' => (int) $actor->id,
                ]);

                $this->audit->write(
                    AuditAction::Created,
                    MaintenanceTaskMaster::class,
                    $task->id,
                    remark: "Created maintenance task master [{$task->name}]",
                    after: $task->toArray(),
                );

                return $task;
            });
        });
    }

    public function toggleTask(User $actor, Company $company, ?Branch $branch, MaintenanceTaskMaster $task, bool $isActive, string $remark): MaintenanceTaskMaster
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_MAINTENANCE_SCHEDULE,
            'maintenance_management',
            requireMutation: true,
        );

        if ($task->company_id !== $company->id) {
            throw ValidationException::withMessages(['task' => 'Task does not belong to company.']);
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($task, $isActive, $remark): MaintenanceTaskMaster {
            return $this->auditedTransaction->run(function () use ($task, $isActive, $remark): MaintenanceTaskMaster {
                $before = $task->toArray();
                $task->forceFill(['is_active' => $isActive])->save();
                $this->audit->write(
                    AuditAction::Updated,
                    MaintenanceTaskMaster::class,
                    $task->id,
                    remark: $remark,
                    before: $before,
                    after: $task->toArray(),
                );

                return $task;
            });
        });
    }
}
