<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Inventory;

use App\Domains\Master\Support\MasterAccess;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\Rbac\PermissionCodes;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\FleetStore;
use App\Models\StockMovement;
use App\Models\StoreStockBalance;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Database\CaseInsensitiveLike;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class FleetStoreService
{
    public function __construct(
        private readonly FleetAssetAccess $fleetAccess = new FleetAssetAccess,
        private readonly MasterAccess $masterAccess = new MasterAccess,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, FleetStore>
     */
    public function listAccessible(User $actor, Company $company, ?Branch $branch = null, array $filters = []): Collection
    {
        $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_VIEW,
            'spare_parts_inventory',
        );

        $accessibleBranchIds = $this->fleetAccess->accessibleBranchIds($actor, $company);

        $query = FleetStore::query()
            ->where('company_id', $company->id)
            ->with(['branch:id,name', 'responsibleUser:id,name,email'])
            ->orderBy('name');

        if ($accessibleBranchIds !== null) {
            $query->where(function ($q) use ($accessibleBranchIds): void {
                $q->whereNull('branch_id')
                    ->orWhereIn('branch_id', $accessibleBranchIds);
            });
        }

        if (isset($filters['active_only']) && (bool) $filters['active_only']) {
            $query->where('is_active', true);
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $pattern = CaseInsensitiveLike::containsPattern($search);
            $query->where(function ($q) use ($pattern): void {
                $q->whereRaw('LOWER(name) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(store_code) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(COALESCE(location, \'\')) LIKE ?', [$pattern]);
            });
        }

        return $query->get();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function create(User $actor, Company $company, ?Branch $branch, array $payload): FleetStore
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_STORE_MANAGE,
            'spare_parts_inventory',
            requireMutation: true,
        );

        $code = strtoupper(trim((string) ($payload['store_code'] ?? '')));
        $name = trim((string) ($payload['name'] ?? ''));
        if ($code === '' || $name === '') {
            throw ValidationException::withMessages([
                'name' => 'Store code and store name are required.',
            ]);
        }

        $duplicate = FleetStore::query()
            ->where('company_id', $company->id)
            ->whereRaw('LOWER(store_code) = ?', [strtolower($code)])
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages([
                'store_code' => "Store code [{$code}] already exists in this company.",
            ]);
        }

        $storeBranchId = isset($payload['branch_id']) && filled($payload['branch_id'])
            ? (string) $payload['branch_id']
            : null;
        if ($storeBranchId !== null) {
            $targetBranch = Branch::query()->where('company_id', $company->id)->find($storeBranchId);
            if ($targetBranch === null) {
                throw ValidationException::withMessages(['branch_id' => 'Selected branch does not belong to this company.']);
            }
            $this->fleetAccess->resolveContext($actor, $company, $targetBranch);
        }

        $responsibleUserId = $this->resolveResponsibleUserId($company, $payload['responsible_user_id'] ?? null);

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($company, $code, $name, $storeBranchId, $responsibleUserId, $payload): FleetStore {
            return $this->auditedTransaction->run(function () use ($company, $code, $name, $storeBranchId, $responsibleUserId, $payload): FleetStore {
                $store = FleetStore::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $storeBranchId,
                    'store_code' => $code,
                    'name' => $name,
                    'location' => isset($payload['location']) && filled($payload['location']) ? trim((string) $payload['location']) : null,
                    'responsible_user_id' => $responsibleUserId,
                    'responsible_name' => isset($payload['responsible_name']) && filled($payload['responsible_name']) ? trim((string) $payload['responsible_name']) : null,
                    'is_active' => array_key_exists('is_active', $payload) ? (bool) $payload['is_active'] : true,
                ]);

                $this->audit->write(
                    action: AuditAction::Created,
                    subjectType: FleetStore::class,
                    subjectId: $store->id,
                    remark: trim((string) ($payload['remarks'] ?? 'Created fleet store')),
                    before: null,
                    after: $store->toArray(),
                );

                return $store->fresh(['branch', 'responsibleUser']) ?? $store;
            });
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function update(User $actor, Company $company, ?Branch $branch, FleetStore $store, array $payload, string $remark = 'Updated fleet store'): FleetStore
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_STORE_MANAGE,
            'spare_parts_inventory',
            requireMutation: true,
        );
        $this->fleetAccess->assertStoreAccessible($actor, $company, $resolvedBranch, $store);

        $code = array_key_exists('store_code', $payload)
            ? strtoupper(trim((string) $payload['store_code']))
            : $store->store_code;
        $name = array_key_exists('name', $payload)
            ? trim((string) $payload['name'])
            : $store->name;

        if ($code === '' || $name === '') {
            throw ValidationException::withMessages(['name' => 'Store code and store name are required.']);
        }

        $duplicate = FleetStore::query()
            ->where('company_id', $company->id)
            ->whereKeyNot($store->id)
            ->whereRaw('LOWER(store_code) = ?', [strtolower($code)])
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['store_code' => "Store code [{$code}] already exists."]);
        }

        $storeBranchId = array_key_exists('branch_id', $payload)
            ? (filled($payload['branch_id']) ? (string) $payload['branch_id'] : null)
            : $store->branch_id;
        if ($storeBranchId !== null) {
            $targetBranch = Branch::query()->where('company_id', $company->id)->find($storeBranchId);
            if ($targetBranch === null) {
                throw ValidationException::withMessages(['branch_id' => 'Selected branch does not belong to this company.']);
            }
            $this->fleetAccess->resolveContext($actor, $company, $targetBranch);
        }

        $responsibleUserId = array_key_exists('responsible_user_id', $payload)
            ? $this->resolveResponsibleUserId($company, $payload['responsible_user_id'])
            : $store->responsible_user_id;

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($store, $code, $name, $storeBranchId, $responsibleUserId, $payload, $remark): FleetStore {
            return $this->auditedTransaction->run(function () use ($store, $code, $name, $storeBranchId, $responsibleUserId, $payload, $remark): FleetStore {
                $old = $store->toArray();
                $store->fill([
                    'branch_id' => $storeBranchId,
                    'store_code' => $code,
                    'name' => $name,
                    'location' => array_key_exists('location', $payload)
                        ? (filled($payload['location']) ? trim((string) $payload['location']) : null)
                        : $store->location,
                    'responsible_user_id' => $responsibleUserId,
                    'responsible_name' => array_key_exists('responsible_name', $payload)
                        ? (filled($payload['responsible_name']) ? trim((string) $payload['responsible_name']) : null)
                        : $store->responsible_name,
                    'is_active' => array_key_exists('is_active', $payload) ? (bool) $payload['is_active'] : $store->is_active,
                ]);
                $store->save();

                $this->audit->write(
                    action: AuditAction::Updated,
                    subjectType: FleetStore::class,
                    subjectId: $store->id,
                    remark: $remark,
                    before: $old,
                    after: $store->toArray(),
                );

                return $store->fresh(['branch', 'responsibleUser']) ?? $store;
            });
        });
    }

    public function softDelete(User $actor, Company $company, ?Branch $branch, FleetStore $store, string $remark): void
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_STORE_MANAGE,
            'spare_parts_inventory',
            requireMutation: true,
        );
        $this->fleetAccess->assertStoreAccessible($actor, $company, $resolvedBranch, $store);

        $hasStock = StoreStockBalance::query()
            ->where('store_id', $store->id)
            ->where(function ($q): void {
                $q->where('physical_qty', '>', 0)->orWhere('reserved_qty', '>', 0);
            })
            ->exists();
        if ($hasStock) {
            throw ValidationException::withMessages([
                'store' => 'Cannot delete a store that holds physical or reserved stock.',
            ]);
        }

        if (StockMovement::query()->where('store_id', $store->id)->exists()) {
            throw ValidationException::withMessages([
                'store' => 'Cannot delete a store with stock ledger history; deactivate it instead.',
            ]);
        }

        $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($store, $remark): void {
            $this->auditedTransaction->run(function () use ($store, $remark): void {
                $old = $store->toArray();
                $store->is_active = false;
                $store->save();
                $store->delete();

                $this->audit->write(
                    action: AuditAction::Deleted,
                    subjectType: FleetStore::class,
                    subjectId: $store->id,
                    remark: $remark,
                    before: $old,
                    after: null,
                );
            });
        });
    }

    private function resolveResponsibleUserId(Company $company, mixed $rawUserId): ?int
    {
        if (! filled($rawUserId)) {
            return null;
        }

        $userId = (int) $rawUserId;
        if ($userId === (int) $company->owner_user_id) {
            return $userId;
        }

        $isMember = CompanyMembership::query()
            ->where('company_id', $company->id)
            ->where('user_id', $userId)
            ->whereNull('deactivated_at')
            ->exists();

        if (! $isMember) {
            throw ValidationException::withMessages([
                'responsible_user_id' => 'Selected responsible person is not an active member of this company.',
            ]);
        }

        return $userId;
    }
}
