<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Workshop;

use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Support\MasterAccess;
use App\Domains\OwnFleetAssets\Enums\WorkshopType;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\Rbac\PermissionCodes;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FleetStore;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\User;
use App\Models\Workshop;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Internal & External Workshop Master (§57–§59).
 *
 * External workshops reuse Party Master (General Vendor) — no duplicate vendor identity.
 */
final class WorkshopService
{
    public function __construct(
        private readonly FleetAssetAccess $fleetAccess = new FleetAssetAccess,
        private readonly MasterAccess $masterAccess = new MasterAccess,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /**
     * @return Collection<int, Workshop>
     */
    public function list(Company $company, bool $activeOnly = true): Collection
    {
        $query = Workshop::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->with(['vendor', 'associatedStore', 'branch'])
            ->orderBy('name');

        if ($activeOnly) {
            $query->where('is_active', true);
        }

        return $query->get();
    }

    /**
     * @param  array{
     *     code?: string|null,
     *     name: string,
     *     workshop_type: string,
     *     branch_id?: string|null,
     *     vendor_party_id?: string|null,
     *     associated_store_id?: string|null,
     *     address?: string|null,
     *     contact_person?: string|null,
     *     contact_phone?: string|null,
     *     available_services?: list<string>|null,
     * }  $payload
     */
    public function create(User $actor, Company $company, ?Branch $branch, array $payload): Workshop
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_JOB_CARD_MANAGE,
            'workshop_job_cards',
            requireMutation: true,
        );

        $name = trim((string) $payload['name']);
        $type = WorkshopType::from((string) $payload['workshop_type']);
        $rawCode = filled($payload['code'] ?? null)
            ? (string) $payload['code']
            : strtoupper(preg_replace('/[^A-Za-z0-9]+/', '_', $name) ?? 'WS');
        $code = substr(trim($rawCode, '_'), 0, 60);

        if ($code === '' || Workshop::query()->where('company_id', $company->id)->where('code', $code)->whereNull('deleted_at')->exists()) {
            throw ValidationException::withMessages(['code' => "Workshop code [{$code}] already exists."]);
        }

        $vendorId = null;
        if ($type === WorkshopType::External) {
            if (! filled($payload['vendor_party_id'] ?? null)) {
                throw ValidationException::withMessages(['vendor_party_id' => 'External workshops must link an existing Party Master vendor.']);
            }
            $vendor = Party::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey((string) $payload['vendor_party_id'])->firstOrFail();
            $hasVendor = PartyRole::query()
                ->where('party_id', $vendor->id)
                ->whereIn('role', [PartyRoleType::GeneralVendor->value, PartyRoleType::Transporter->value])
                ->exists();
            if (! $hasVendor) {
                throw ValidationException::withMessages(['vendor_party_id' => 'Linked party must carry a General Vendor (or Transporter) role.']);
            }
            $vendorId = $vendor->id;
        }

        $storeId = null;
        if (filled($payload['associated_store_id'] ?? null)) {
            $store = FleetStore::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey((string) $payload['associated_store_id'])->firstOrFail();
            $this->fleetAccess->assertStoreAccessible($actor, $company, $resolvedBranch, $store);
            $storeId = $store->id;
        }

        $branchId = null;
        if (filled($payload['branch_id'] ?? null)) {
            $b = Branch::query()->where('company_id', $company->id)->whereKey((string) $payload['branch_id'])->firstOrFail();
            $branchId = $b->id;
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $code, $name, $type, $vendorId, $storeId, $branchId, $payload): Workshop {
            return $this->auditedTransaction->run(function () use ($actor, $company, $code, $name, $type, $vendorId, $storeId, $branchId, $payload): Workshop {
                $workshop = Workshop::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $branchId,
                    'code' => $code,
                    'name' => $name,
                    'workshop_type' => $type->value,
                    'vendor_party_id' => $vendorId,
                    'associated_store_id' => $storeId,
                    'address' => filled($payload['address'] ?? null) ? trim((string) $payload['address']) : null,
                    'contact_person' => filled($payload['contact_person'] ?? null) ? trim((string) $payload['contact_person']) : null,
                    'contact_phone' => filled($payload['contact_phone'] ?? null) ? trim((string) $payload['contact_phone']) : null,
                    'available_services' => $payload['available_services'] ?? null,
                    'is_active' => true,
                    'created_by_user_id' => (int) $actor->id,
                ]);

                $this->audit->write(
                    AuditAction::Created,
                    Workshop::class,
                    $workshop->id,
                    remark: "Created {$type->label()} [{$workshop->name}]",
                    after: $workshop->toArray(),
                );

                return $workshop;
            });
        });
    }

    public function toggle(User $actor, Company $company, ?Branch $branch, Workshop $workshop, bool $isActive, string $remark): Workshop
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_JOB_CARD_MANAGE,
            'workshop_job_cards',
            requireMutation: true,
        );

        if ($workshop->company_id !== $company->id) {
            throw ValidationException::withMessages(['workshop' => 'Workshop does not belong to this company.']);
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($workshop, $isActive, $remark): Workshop {
            return $this->auditedTransaction->run(function () use ($workshop, $isActive, $remark): Workshop {
                $before = $workshop->toArray();
                $workshop->forceFill(['is_active' => $isActive])->save();
                $this->audit->write(
                    AuditAction::Updated,
                    Workshop::class,
                    $workshop->id,
                    remark: $remark,
                    before: $before,
                    after: $workshop->toArray(),
                );

                return $workshop;
            });
        });
    }
}
