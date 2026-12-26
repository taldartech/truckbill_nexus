<?php

namespace App\Domains\Master\Party;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Consignment\Enums\PartloadChargeType;
use App\Domains\Document\DocumentParentTypes;
use App\Domains\Document\DocumentTypeCatalog;
use App\Domains\Geography\Concerns\ResolvesAddressGeography;
use App\Domains\Master\Party\Enums\DriverType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\Exceptions\PartyDomainException;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Entitlement\SubscriptionEntitlementGate;
use App\Domains\Subscription\Enums\SubscriptionLifecycleStatus;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Tax\Exceptions\TaxDomainException;
use App\Domains\Tax\TransporterTdsCalculationResult;
use App\Domains\Tax\TransporterTdsCalculationService;
use App\Models\Branch;
use App\Models\BranchRoleAssignment;
use App\Models\Company;
use App\Models\DocumentAttachment;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\State;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDriverAssignment;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Party master multi-role service (P3-WS-1).
 *
 * Company Data Visibility setting remains Deferred — callers choose shared
 * (branch_id null) vs branch-scoped (branch_id set) explicitly.
 */
final class PartyService
{
    /** @var list<string> */
    private const PARTY_FIELDS = [
        'name',
        'short_name',
        'contact_person',
        'contact_number',
        'email',
        'gstin',
        'pan',
        'is_gst_applicable',
        'state',
        'state_id',
        'city',
        'city_id',
        'address',
        'bank_name',
        'bank_account_holder_name',
        'bank_account_number',
        'bank_ifsc',
        'bank_short_name',
        'bank_beneficiary_id',
        'default_bilty_charge',
        'default_bilty_charge_type',
        'default_surcharge',
        'default_surcharge_type',
        'default_handling_charge',
        'default_handling_charge_type',
    ];

    /** @var list<string> */
    private const CHARGE_DEFAULT_FIELDS = [
        'default_bilty_charge',
        'default_bilty_charge_type',
        'default_surcharge',
        'default_surcharge_type',
        'default_handling_charge',
        'default_handling_charge_type',
    ];

    use ResolvesAddressGeography;

    public function __construct(
        private readonly CompanyAccessService $access = new CompanyAccessService,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly PartyRoleAttributeValidator $roleAttributes = new PartyRoleAttributeValidator,
        private readonly TransporterTdsCalculationService $transporterTds = new TransporterTdsCalculationService,
        private readonly PartyRoleDependencyGuard $roleDependencies = new PartyRoleDependencyGuard,
        private readonly PartySearch $search = new PartySearch,
        private readonly CoreModuleEntitlementResolver $entitlements = new CoreModuleEntitlementResolver,
        private readonly DriverTypePolicy $driverTypes = new DriverTypePolicy,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array{role: string, attributes?: array<string, mixed>}>  $roles
     */
    public function create(
        User $actor,
        Company $company,
        ?Branch $branch,
        array $attributes,
        array $roles,
        string $remark = 'Create party',
        ?Branch $contextBranch = null,
        ?SubscriptionModule $module = null,
    ): Party {
        $this->assertSubscriptionWritable($company);

        if ($branch !== null && $branch->company_id !== $company->id) {
            throw new PartyDomainException('Branch does not belong to company.');
        }

        if ($contextBranch !== null && $contextBranch->company_id !== $company->id) {
            throw new PartyDomainException('Branch does not belong to company.');
        }

        if ($branch !== null && $contextBranch !== null && $branch->id !== $contextBranch->id) {
            throw new PartyDomainException('Branch does not match active branch context.');
        }

        $authBranch = $branch ?? $contextBranch;
        $this->assertCanCreate($actor, $company, $authBranch);

        if ($roles === []) {
            throw ValidationException::withMessages(['roles' => 'At least one party role is required.']);
        }

        $attributes = $this->withResolvedGeography($attributes);
        $attributes = $this->sanitizeDefaultChargeAttributes(
            $actor,
            $company,
            $authBranch,
            $attributes,
            $this->submittedRoleValues($roles),
        );
        $normalizedRoles = $this->normalizeRolePayloads($roles, $attributes, $company, $module);
        $this->roleAttributes->validatePartyAttributes(
            $attributes,
            array_column($normalizedRoles, 'role'),
        );

        return $this->auditedTransaction->run(function () use ($actor, $company, $branch, $attributes, $normalizedRoles): Party {
            return $this->withTenant($actor, $company, $branch, function () use ($company, $branch, $attributes, $normalizedRoles): Party {
                $party = Party::query()->create([
                    ...$this->normalizeFieldValues(collect($attributes)->only(self::PARTY_FIELDS)->all()),
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $branch?->id,
                    'is_gst_applicable' => $this->resolveGstApplicableOnCreate(
                        $attributes,
                        array_column($normalizedRoles, 'role'),
                    ),
                ]);

                foreach ($normalizedRoles as $rolePayload) {
                    PartyRole::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'party_id' => $party->id,
                        'role' => $rolePayload['role'],
                        'role_attributes' => $rolePayload['attributes'],
                    ]);
                }

                $this->audit->write(
                    AuditAction::Created,
                    Party::class,
                    $party->id,
                    remark: null,
                    before: null,
                    after: $party->load('roles')->toArray(),
                );

                return $party->fresh(['roles']) ?? $party;
            });
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array{role: string, attributes?: array<string, mixed>}>|null  $roles
     */
    public function update(
        User $actor,
        Party $party,
        array $attributes,
        string $remark,
        ?array $roles = null,
        ?Branch $contextBranch = null,
        ?SubscriptionModule $module = null,
    ): Party {
        $company = $party->company()->firstOrFail();
        $this->assertSubscriptionWritable($company);
        $targetBranch = $this->resolveTargetBranch($company, $party, $contextBranch);

        $this->assertCanEdit($actor, $company, $targetBranch);

        $attributes = $this->withResolvedGeography($attributes);
        $attributes = $this->sanitizeDefaultChargeAttributes(
            $actor,
            $company,
            $targetBranch ?? $this->resolveActorBranch($actor, $company),
            $attributes,
            $roles === null ? $this->activeRoleValues($party) : $this->submittedRoleValues($roles),
            isUpdate: true,
        );

        $mergedPartyAttributes = array_merge(
            $party->only(self::PARTY_FIELDS),
            collect($attributes)->only(self::PARTY_FIELDS)->all(),
        );

        $normalizedRoles = null;
        if ($roles !== null) {
            if ($roles === []) {
                throw ValidationException::withMessages(['roles' => 'At least one party role is required.']);
            }
            $normalizedRoles = $this->normalizeRolePayloads(
                $roles,
                $mergedPartyAttributes,
                $company,
                $module,
                $this->activeRoleValues($party),
                $this->storedDriverType($party),
            );
            $submittedRoles = array_column($normalizedRoles, 'role');
            $this->roleAttributes->validatePartyAttributes($mergedPartyAttributes, $submittedRoles);
            $this->roleDependencies->assertRemovable(
                $party,
                array_values(array_diff($this->activeRoleValues($party), $submittedRoles)),
                $submittedRoles,
            );
        } else {
            $this->roleAttributes->validatePartyAttributes($mergedPartyAttributes, $this->activeRoleValues($party));
        }

        $branch = $targetBranch;

        return $this->auditedTransaction->run(function () use ($actor, $party, $company, $branch, $attributes, $remark, $normalizedRoles): Party {
            return $this->withTenant($actor, $company, $branch, function () use ($party, $company, $attributes, $remark, $normalizedRoles): Party {
                $before = $party->load('roles')->toArray();
                $fill = $this->normalizeFieldValues(collect($attributes)->only(self::PARTY_FIELDS)->all());

                $party->fill($fill);
                $party->save();

                if ($normalizedRoles !== null) {
                    $this->applyRoleSync($party, $company, $normalizedRoles, $remark);
                }

                $this->audit->write(
                    AuditAction::Updated,
                    Party::class,
                    $party->id,
                    remark: $remark,
                    before: $before,
                    after: $party->fresh(['roles'])?->toArray(),
                );

                return $party->fresh(['roles']) ?? $party;
            });
        });
    }

    public function softDelete(User $actor, Party $party, string $remark, ?Branch $contextBranch = null): void
    {
        $company = $party->company()->firstOrFail();
        $this->assertSubscriptionWritable($company);
        $branch = $this->resolveTargetBranch($company, $party, $contextBranch);

        $this->assertCanDelete($actor, $company, $branch);

        $this->auditedTransaction->run(function () use ($actor, $party, $company, $branch, $remark): void {
            $this->withTenant($actor, $company, $branch, function () use ($actor, $company, $party, $remark): void {
                $before = $party->toArray();
                $today = CarbonImmutable::now(filled($company->timezone) ? (string) $company->timezone : 'Asia/Kolkata')->toDateString();

                $openAssignments = VehicleDriverAssignment::query()
                    ->where('company_id', $company->id)
                    ->where('driver_party_id', $party->id)
                    ->whereNull('deleted_at')
                    ->when($party->branch_id !== null, function (Builder $query) use ($party): void {
                        $query->where(function (Builder $branchScope) use ($party): void {
                            $branchScope->whereNull('branch_id')
                                ->orWhere('branch_id', $party->branch_id);
                        });
                    })
                    ->where(function (Builder $query) use ($today): void {
                        $query->whereNull('assigned_to')
                            ->orWhereDate('assigned_to', '>=', $today);
                    })
                    ->get();

                foreach ($openAssignments as $assignment) {
                    $assignmentBefore = $assignment->toArray();
                    $closedTo = $assignment->assigned_from->toDateString() > $today
                        ? $assignment->assigned_from->toDateString()
                        : $today;
                    $assignment->forceFill([
                        'assigned_to' => $closedTo,
                        'updated_by_user_id' => $actor->id,
                    ])->save();

                    $this->audit->write(
                        AuditAction::Updated,
                        VehicleDriverAssignment::class,
                        $assignment->id,
                        remark: 'Closed driver assignment upon driver soft delete',
                        before: $assignmentBefore,
                        after: $assignment->fresh()?->toArray(),
                    );
                }

                Vehicle::query()
                    ->where('company_id', $company->id)
                    ->where('primary_driver_party_id', $party->id)
                    ->whereNull('deleted_at')
                    ->when($party->branch_id !== null, function (Builder $query) use ($party): void {
                        $query->where(function (Builder $branchScope) use ($party): void {
                            $branchScope->whereNull('branch_id')
                                ->orWhere('branch_id', $party->branch_id);
                        });
                    })
                    ->update(['primary_driver_party_id' => null]);

                $party->delete();

                $this->audit->write(
                    AuditAction::Deleted,
                    Party::class,
                    $party->id,
                    remark: $remark,
                    before: $before,
                    after: null,
                );
            });
        });
    }

    /**
     * @return LengthAwarePaginator<int, Party>
     */
    public function search(
        User $actor,
        Company $company,
        Branch $branch,
        ?string $query = null,
        ?string $role = null,
        int $perPage = 15,
        ?string $stateId = null,
        ?string $city = null,
        bool $deleted = false,
        ?int $licenseExpiringWithinDays = null,
        ?DriverType $driverType = null,
    ): LengthAwarePaginator {
        $this->assertCanView($actor, $company, $branch);

        $builder = Party::query()
            ->when($deleted, fn (Builder $q) => $q->onlyTrashed())
            ->visibleInBranch($company->id, $branch->id)
            ->with(['roles' => fn ($q) => $q->whereNull('deactivated_at')]);

        $this->search->apply($builder, $query ?? '');

        if ($role !== null && $role !== '') {
            $builder->whereHas('roles', function ($q) use ($role, $driverType): void {
                $q->where('role', $role)->whereNull('deactivated_at');
                if ($driverType !== null && $role === PartyRoleType::Driver->value) {
                    $q->where('role_attributes->driver_type', $driverType->value);
                }
            });
        }

        if ($licenseExpiringWithinDays !== null && $role === PartyRoleType::Driver->value) {
            $matchingIds = $this->driverIdsWithLicenceExpiringWithin($company, max(0, $licenseExpiringWithinDays));
            $builder->whereIn('id', $matchingIds === [] ? ['00000000-0000-0000-0000-000000000000'] : $matchingIds);
        }

        if ($stateId !== null && $stateId !== '') {
            $stateName = State::query()->whereKey($stateId)->value('name');
            $builder->where(function (Builder $q) use ($stateId, $stateName): void {
                $q->where('state_id', $stateId);
                if (is_string($stateName)) {
                    $q->orWhere(fn (Builder $legacy) => $legacy->whereNull('state_id')->whereRaw('LOWER(state) = ?', [mb_strtolower($stateName)]));
                }
            });
        }

        if ($city !== null && trim($city) !== '') {
            CaseInsensitiveLike::whereContains($builder, 'city', $city);
        }

        return $builder->paginate($perPage);
    }

    /**
     * @return list<string>
     */
    private function driverIdsWithLicenceExpiringWithin(Company $company, int $days): array
    {
        $timezone = $company->timezone ?: 'Asia/Kolkata';
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $cutoff = $today->addDays($days);

        $roles = PartyRole::query()
            ->where('company_id', $company->id)
            ->where('role', PartyRoleType::Driver->value)
            ->whereNull('deleted_at')
            ->whereNull('deactivated_at')
            ->get(['party_id', 'role_attributes']);

        $partyIds = $roles->pluck('party_id')->all();
        if ($partyIds === []) {
            return [];
        }

        $docExpiries = [];
        $attachments = DocumentAttachment::query()
            ->where('company_id', $company->id)
            ->where('parent_type', DocumentParentTypes::PARTY)
            ->whereIn('parent_id', $partyIds)
            ->where('document_type', DocumentTypeCatalog::DRIVING_LICENCE)
            ->where('is_current', true)
            ->whereNull('deleted_at')
            ->orderByDesc('created_at')
            ->get(['parent_id', 'expires_on']);

        foreach ($attachments as $attachment) {
            if (! isset($docExpiries[$attachment->parent_id]) && $attachment->expires_on !== null) {
                $docExpiries[$attachment->parent_id] = $attachment->expires_on->toDateString();
            }
        }

        $matching = [];
        foreach ($roles as $role) {
            $attrs = is_array($role->role_attributes) ? $role->role_attributes : [];
            $rawExpiry = filled($attrs['license_expiry'] ?? null)
                ? (string) $attrs['license_expiry']
                : ($docExpiries[$role->party_id] ?? null);

            if (! is_string($rawExpiry) || trim($rawExpiry) === '') {
                continue;
            }

            try {
                $expiryDate = CarbonImmutable::createFromFormat('!Y-m-d', trim($rawExpiry));
            } catch (InvalidFormatException) {
                continue;
            }

            if ($expiryDate !== null && $expiryDate->betweenIncluded($today, $cutoff)) {
                $matching[] = (string) $role->party_id;
            }
        }

        return array_values(array_unique($matching));
    }

    /**
     * Compare stored transporter applicable TDS % against live TDS rule calculation.
     *
     * @return array{
     *     has_mismatch: bool,
     *     stored_rate: string,
     *     calculated_rate: string,
     *     result: TransporterTdsCalculationResult
     * }|null
     */
    public function transporterTdsMismatch(Party $party): ?array
    {
        $role = $this->activePayableRoles($party)->first();

        if ($role === null) {
            return null;
        }

        $attrs = is_array($role->role_attributes) ? $role->role_attributes : [];
        $context = $this->transporterTds->buildContextFromTransporter(['pan' => $party->pan], $attrs);

        try {
            $result = $this->transporterTds->calculate($context);
        } catch (TaxDomainException) {
            return null;
        }

        $rawStored = $attrs['applicable_tds_rate'] ?? $attrs['tds_percentage'] ?? null;
        if (! is_numeric($rawStored)) {
            return null;
        }

        $storedRate = number_format((float) $rawStored, 3, '.', '');
        $calculatedRate = number_format((float) $result->calculatedRate, 3, '.', '');

        return [
            'has_mismatch' => bccomp($storedRate, $calculatedRate, 3) !== 0,
            'stored_rate' => $storedRate,
            'calculated_rate' => $calculatedRate,
            'result' => $result,
        ];
    }

    /**
     * Refresh stored transporter TDS % from current rules and clear manual override state.
     *
     * @return array{
     *     party: Party,
     *     previous_rate: string,
     *     new_rate: string,
     *     result: TransporterTdsCalculationResult
     * }
     */
    public function refreshTransporterTds(User $actor, Party $party, ?Branch $contextBranch = null): array
    {
        $company = $party->company()->firstOrFail();
        $this->assertSubscriptionWritable($company);
        $branch = $this->resolveTargetBranch($company, $party, $contextBranch);

        $this->assertCanEdit($actor, $company, $branch);

        $mismatch = $this->transporterTdsMismatch($party);
        if ($mismatch === null) {
            throw ValidationException::withMessages([
                'tds' => 'Transporter TDS rules could not be evaluated for this party.',
            ]);
        }

        if (! $mismatch['has_mismatch']) {
            throw ValidationException::withMessages([
                'tds' => 'TDS % already matches the applicable rule rate.',
            ]);
        }

        $roles = $this->activePayableRoles($party);

        $result = $mismatch['result'];

        $this->auditedTransaction->run(function () use ($actor, $company, $branch, $roles, $result, $mismatch): void {
            $this->withTenant($actor, $company, $branch, function () use ($roles, $result, $mismatch): void {
                foreach ($roles as $role) {
                    $before = $role->toArray();
                    $attrs = is_array($role->role_attributes) ? $role->role_attributes : [];
                    unset($attrs['tds_percentage'], $attrs['tds_override'], $attrs['tds_adjustment_remark']);
                    $attrs['calculated_tds_rate'] = $result->calculatedRate;
                    $attrs['applicable_tds_rate'] = $result->calculatedRate;

                    $role->role_attributes = $attrs;
                    $role->save();

                    $this->audit->write(
                        AuditAction::Updated,
                        PartyRole::class,
                        $role->id,
                        remark: 'Refreshed TDS % from '.$mismatch['stored_rate'].'% to '.$result->calculatedRate.'%',
                        before: $before,
                        after: $role->fresh()?->toArray(),
                    );
                }
            });
        });

        return [
            'party' => $party->fresh(['roles']) ?? $party,
            'previous_rate' => $mismatch['stored_rate'],
            'new_rate' => $result->calculatedRate,
            'result' => $result,
        ];
    }

    /**
     * Active Truck Owner / Transporter roles. A Party holding both shares one TDS profile, so both are kept in sync.
     *
     * @return Collection<int, PartyRole>
     */
    private function activePayableRoles(Party $party): Collection
    {
        return $party->roles()
            ->whereIn('role', PartyRoleType::payableFamilyValues())
            ->whereNull('deleted_at')
            ->whereNull('deactivated_at')
            ->orderBy('role')
            ->get();
    }

    /**
     * Upsert submitted roles and deactivate omitted ones; role details are retained on removal (Rules §6).
     *
     * @param  list<array{role: string, attributes: array<string, mixed>}>  $normalizedRoles
     */
    private function applyRoleSync(Party $party, Company $company, array $normalizedRoles, string $remark): void
    {
        $removed = PartyRole::query()
            ->where('party_id', $party->id)
            ->whereNull('deactivated_at')
            ->whereNotIn('role', array_column($normalizedRoles, 'role'))
            ->get();
        foreach ($removed as $partyRole) {
            $before = $partyRole->toArray();
            $partyRole->deactivated_at = now();
            $partyRole->save();

            $this->audit->write(
                AuditAction::Updated,
                PartyRole::class,
                $partyRole->id,
                remark: $remark,
                before: $before,
                after: $partyRole->fresh()?->toArray(),
            );
        }

        foreach ($normalizedRoles as $rolePayload) {
            $existing = PartyRole::query()
                ->where('party_id', $party->id)
                ->where('role', $rolePayload['role'])
                ->first();

            if ($existing !== null && $existing->isActive()) {
                $before = $existing->toArray();
                $existing->role_attributes = $rolePayload['attributes'];
                $existing->save();

                $this->audit->write(
                    AuditAction::Updated,
                    PartyRole::class,
                    $existing->id,
                    remark: $remark,
                    before: $before,
                    after: $existing->fresh()?->toArray(),
                );

                continue;
            }

            if ($existing !== null) {
                $before = $existing->toArray();
                $existing->deactivated_at = null;
                $existing->role_attributes = $rolePayload['attributes'];
                $existing->save();

                $this->audit->write(
                    AuditAction::Updated,
                    PartyRole::class,
                    $existing->id,
                    remark: $remark,
                    before: $before,
                    after: $existing->fresh()?->toArray(),
                );

                continue;
            }

            $created = PartyRole::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'party_id' => $party->id,
                'role' => $rolePayload['role'],
                'role_attributes' => $rolePayload['attributes'],
            ]);

            $this->audit->write(
                AuditAction::Created,
                PartyRole::class,
                $created->id,
                remark: $remark,
                before: null,
                after: $created->toArray(),
            );
        }
    }

    /**
     * A newly added Truck Owner or Transporter role starts with zero goods vehicles; existing roles keep their stored count.
     *
     * @param  list<array{role?: string, attributes?: array<string, mixed>}>  $roles
     * @param  array<string, mixed>  $partyAttributes
     * @param  list<string>  $existingRoleValues
     * @return list<array{role: string, attributes: array<string, mixed>}>
     */
    private function normalizeRolePayloads(
        array $roles,
        array $partyAttributes,
        Company $company,
        ?SubscriptionModule $module,
        array $existingRoleValues = [],
        ?DriverType $existingDriverType = null,
    ): array {
        $seen = [];
        $normalized = [];

        foreach ($roles as $rolePayload) {
            $role = $rolePayload['role'] ?? null;
            if (! is_string($role) || PartyRoleType::tryFrom($role) === null) {
                throw ValidationException::withMessages(['roles' => 'Invalid party role.']);
            }

            $submittedRole = PartyRoleType::from($role);
            $roleType = $submittedRole->canonicalMasterRole();
            $role = $roleType->value;
            if (isset($seen[$role])) {
                if ($submittedRole->isObsoleteMasterRole()) {
                    continue;
                }
                throw ValidationException::withMessages(['roles' => 'Duplicate party role: '.$role.'.']);
            }
            $seen[$role] = true;
            $submittedAttributes = $rolePayload['attributes'] ?? [];
            if (
                $roleType->isPayableFamily()
                && ! in_array($role, $existingRoleValues, true)
                && ! filled($submittedAttributes['goods_vehicles_count'] ?? null)
            ) {
                $submittedAttributes['goods_vehicles_count'] = 0;
            }
            if ($roleType === PartyRoleType::Driver) {
                $submittedAttributes['driver_type'] = $this->driverTypes->resolve(
                    $company,
                    $submittedAttributes['driver_type'] ?? null,
                    $module,
                    $existingDriverType,
                )->value;
            }
            $attributes = $this->roleAttributes->validateAndNormalize(
                $roleType,
                $submittedAttributes,
                $partyAttributes,
            );
            $attributes = $this->applyTransporterTdsRates($roleType, $attributes, $partyAttributes);

            $normalized[] = [
                'role' => $role,
                'attributes' => $attributes,
            ];
        }

        return $normalized;
    }

    private function storedDriverType(Party $party): ?DriverType
    {
        $role = $party->roles()
            ->where('role', PartyRoleType::Driver->value)
            ->whereNull('deleted_at')
            ->whereNull('deactivated_at')
            ->first();
        $attributes = $role !== null && is_array($role->role_attributes) ? $role->role_attributes : [];

        return DriverType::tryFrom((string) ($attributes['driver_type'] ?? ''));
    }

    /**
     * Persist last calculated / applicable TDS rates for transporter roles.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $partyAttributes
     * @return array<string, mixed>
     */
    private function applyTransporterTdsRates(
        PartyRoleType $role,
        array $attributes,
        array $partyAttributes,
    ): array {
        if (! $role->isPayableFamily()) {
            return $attributes;
        }

        $context = $this->transporterTds->buildContextFromTransporter($partyAttributes, $attributes);
        $override = filter_var($attributes['tds_override'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            ?? (bool) ($attributes['tds_override'] ?? false);

        try {
            $result = $this->transporterTds->calculate(
                $context,
                overrideRate: $override && isset($attributes['tds_percentage'])
                    ? (string) $attributes['tds_percentage']
                    : null,
                overrideRemark: $override ? ($attributes['tds_adjustment_remark'] ?? null) : null,
                allowOverride: $override,
            );
        } catch (ValidationException $e) {
            throw $e;
        } catch (TaxDomainException) {
            // Optional enrichment — reference TDS rules may not be seeded yet.
            return $attributes;
        }

        $attributes['calculated_tds_rate'] = $result->calculatedRate;
        $attributes['applicable_tds_rate'] = $result->applicableRate;

        return $attributes;
    }

    /**
     * Trim submitted Party fields and upper-case tax and bank identifiers; blanks become null.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function normalizeFieldValues(array $fields): array
    {
        foreach ($fields as $key => $value) {
            if (! is_string($value)) {
                continue;
            }
            $value = trim($value);
            if (in_array($key, ['gstin', 'pan', 'bank_ifsc'], true)) {
                $value = strtoupper($value);
            }
            $fields[$key] = $value === '' ? null : $value;
        }

        return $fields;
    }

    /**
     * @param  list<array{role?: mixed, attributes?: array<string, mixed>}>  $roles
     * @return list<string>
     */
    private function submittedRoleValues(array $roles): array
    {
        return array_values(array_filter(array_column($roles, 'role'), is_string(...)));
    }

    /**
     * @return list<string>
     */
    private function activeRoleValues(Party $party): array
    {
        return array_values(array_map(
            'strval',
            $party->roles()->whereNull('deactivated_at')->pluck('role')->all(),
        ));
    }

    private function assertCanView(User $actor, Company $company, Branch $branch): void
    {
        $this->assertCompanyBranchAccess($actor, $company, $branch);

        if ($this->access->isCompanyOwner($actor, $company)) {
            return;
        }

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_VIEW, $company, $branch)) {
            throw new PartyDomainException('Not authorized to view parties.');
        }
    }

    private function assertCanCreate(User $actor, Company $company, ?Branch $branch): void
    {
        $this->assertBranchWritable($branch);
        $this->assertBranchOrCompanyPermission(
            $actor,
            $company,
            $branch,
            [PermissionCodes::PLATFORM_CREATE],
            'Not authorized to create parties.',
        );
    }

    private function assertCanEdit(User $actor, Company $company, ?Branch $branch): void
    {
        $this->assertBranchWritable($branch);
        $this->assertBranchOrCompanyPermission(
            $actor,
            $company,
            $branch,
            [PermissionCodes::PLATFORM_EDIT],
            'Not authorized to edit parties.',
        );
    }

    /**
     * @param  list<string>  $allowedCodes
     */
    private function assertBranchOrCompanyPermission(
        User $actor,
        Company $company,
        ?Branch $branch,
        array $allowedCodes,
        string $errorMessage,
    ): void {
        if ($branch === null) {
            if ($this->access->isCompanyOwner($actor, $company) && $company->isActive()) {
                return;
            }

            $membership = $this->access->activeMembership($actor, $company);
            if ($membership === null || ! $company->isActive()) {
                throw new PartyDomainException($errorMessage);
            }

            $anyBranch = $company->branches()->whereNull('deactivated_at')->get()
                ->first(fn (Branch $b): bool => $this->actorHasAnyPermission($actor, $company, $b, $allowedCodes));

            if ($anyBranch === null) {
                throw new PartyDomainException($errorMessage);
            }

            return;
        }

        $this->assertCompanyBranchAccess($actor, $company, $branch);

        if ($this->access->isCompanyOwner($actor, $company)) {
            return;
        }

        if (! $this->actorHasAnyPermission($actor, $company, $branch, $allowedCodes)) {
            throw new PartyDomainException($errorMessage);
        }
    }

    /**
     * @param  list<string>  $codes
     */
    private function actorHasAnyPermission(User $actor, Company $company, Branch $branch, array $codes): bool
    {
        foreach ($codes as $code) {
            if ($this->authorizer->allowsCustomer($actor, $code, $company, $branch)) {
                return true;
            }
        }

        return false;
    }

    private function assertCanDelete(User $actor, Company $company, ?Branch $branch): void
    {
        $this->assertBranchWritable($branch);
        $this->assertBranchOrCompanyPermission(
            $actor,
            $company,
            $branch,
            [PermissionCodes::PLATFORM_DELETE],
            'Not authorized to delete parties.',
        );
    }

    private function assertBranchWritable(?Branch $branch): void
    {
        if ($branch !== null && ! $branch->isActive()) {
            throw new PartyDomainException('This branch is deactivated. Party records cannot be changed.');
        }
    }

    private function assertSubscriptionWritable(Company $company): void
    {
        $decision = app(SubscriptionEntitlementGate::class)->evaluate($company);
        if (in_array($decision['status'], [
            SubscriptionLifecycleStatus::PaidGrace,
            SubscriptionLifecycleStatus::Restricted,
            SubscriptionLifecycleStatus::Cancelled,
            SubscriptionLifecycleStatus::PendingPayment,
        ], true)) {
            throw new PartyDomainException(
                $decision['restriction_reason'] ?? 'Current subscription status does not permit party modifications.',
            );
        }
    }

    private function resolveTargetBranch(Company $company, Party $party, ?Branch $contextBranch): ?Branch
    {
        if ($contextBranch !== null && $contextBranch->company_id !== $company->id) {
            throw new PartyDomainException('Branch does not belong to company.');
        }

        if ($party->branch_id !== null) {
            $partyBranch = Branch::query()
                ->where('company_id', $company->id)
                ->whereKey($party->branch_id)
                ->first();

            if ($partyBranch === null) {
                throw new PartyDomainException('Party branch is missing or inaccessible.');
            }

            if ($contextBranch !== null && $contextBranch->id !== $partyBranch->id) {
                throw new PartyDomainException('Party does not belong to the selected branch.');
            }

            return $partyBranch;
        }

        return $contextBranch;
    }

    private function assertCompanyBranchAccess(User $actor, Company $company, Branch $branch): void
    {
        if ($branch->company_id !== $company->id) {
            throw new PartyDomainException('Branch does not belong to company.');
        }

        if (! $company->isActive()) {
            throw new PartyDomainException('Company is not active.');
        }

        if (! $this->access->isCompanyOwner($actor, $company)
            && $this->access->activeMembership($actor, $company) === null) {
            throw new PartyDomainException('Company access denied.');
        }

        if (! $this->access->canAccessBranch($actor, $company, $branch)) {
            throw new PartyDomainException('Branch access denied.');
        }
    }

    private function resolveActorBranch(User $actor, Company $company): ?Branch
    {
        if ($this->access->isCompanyOwner($actor, $company)) {
            return $company->branches()->whereNull('deactivated_at')->orderBy('name')->first();
        }

        return $company->branches()->whereNull('deactivated_at')->get()
            ->first(fn (Branch $b) => $this->access->canAccessBranch($actor, $company, $b));
    }

    /**
     * GST applicability is only meaningful for customer-family and vendor roles.
     * Driver/transporter-only creates must not inherit a silent "yes" default.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $roleValues
     */
    private function resolveGstApplicableOnCreate(array $attributes, array $roleValues): bool
    {
        if (array_key_exists('is_gst_applicable', $attributes)) {
            return (bool) $attributes['is_gst_applicable'];
        }

        $roles = array_values(array_unique(array_filter($roleValues, is_string(...))));
        $needsGstRoles = array_intersect($roles, [
            PartyRoleType::Customer->value,
            PartyRoleType::GeneralVendor->value,
            PartyRoleType::PumpVendor->value,
        ]);

        return $needsGstRoles !== [];
    }

    /**
     * Partload Default Charges apply only while the company holds an active Partload entitlement.
     */
    public function canManagePartloadDefaultCharges(User $actor, Company $company, ?Branch $branch): bool
    {
        return $this->isPartloadEntitled($company)
            && $this->canManageDefaultCharges($actor, $company, $branch);
    }

    public function isPartloadEntitled(Company $company): bool
    {
        return $this->entitlements->isEntitled($company, SubscriptionModule::Partload);
    }

    public function canManageDefaultCharges(User $actor, Company $company, ?Branch $branch): bool
    {
        if ($this->access->isCompanyOwner($actor, $company)) {
            return true;
        }

        $query = BranchRoleAssignment::query()
            ->where('company_id', $company->id)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->whereHas('membership', function ($q) use ($actor): void {
                $q->where('user_id', $actor->id)
                    ->whereNull('deactivated_at')
                    ->whereNull('deleted_at');
            })
            ->whereHas('branchAssignment', function ($q): void {
                $q->whereNull('deactivated_at')->whereNull('deleted_at');
            })
            ->whereHas('role', function ($q): void {
                $q->where('slug', 'customer.admin')
                    ->whereNull('deactivated_at')
                    ->whereNull('deleted_at');
            });

        if ($branch !== null) {
            $query->where('branch_id', $branch->id);
        }

        return $query->exists();
    }

    /**
     * Only Company Owners and Customer Admins may configure Partload party default charges, and only for
     * Customer-role parties of a Partload-entitled company. Otherwise the submitted values are ignored:
     * null on create, existing stored values retained on update.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $roleValues
     * @return array<string, mixed>
     */
    private function sanitizeDefaultChargeAttributes(
        User $actor,
        Company $company,
        ?Branch $branch,
        array $attributes,
        array $roleValues,
        bool $isUpdate = false,
    ): array {
        $aliasMap = [
            'bilty_charge' => 'default_bilty_charge',
            'bilty_charge_type' => 'default_bilty_charge_type',
            'surcharge' => 'default_surcharge',
            'surcharge_type' => 'default_surcharge_type',
            'handling_charge' => 'default_handling_charge',
            'handling_charge_type' => 'default_handling_charge_type',
        ];
        foreach ($aliasMap as $alias => $canonical) {
            if (array_key_exists($alias, $attributes) && ! array_key_exists($canonical, $attributes)) {
                $attributes[$canonical] = $attributes[$alias];
            }
            unset($attributes[$alias]);
        }

        if (
            ! in_array(PartyRoleType::Customer->value, $roleValues, true)
            || ! $this->canManagePartloadDefaultCharges($actor, $company, $branch)
        ) {
            foreach (self::CHARGE_DEFAULT_FIELDS as $field) {
                if ($isUpdate) {
                    unset($attributes[$field]);
                } else {
                    $attributes[$field] = str_ends_with($field, '_type') ? 'fixed' : null;
                }
            }

            return $attributes;
        }

        $triples = [
            ['default_bilty_charge', 'default_bilty_charge_type', 'Default bilty charge'],
            ['default_surcharge', 'default_surcharge_type', 'Default surcharge'],
            ['default_handling_charge', 'default_handling_charge_type', 'Default handling charge'],
        ];

        $errors = [];
        foreach ($triples as [$amountKey, $typeKey, $label]) {
            $hasAmount = array_key_exists($amountKey, $attributes);
            $hasType = array_key_exists($typeKey, $attributes);
            if (! $hasAmount && ! $hasType) {
                continue;
            }

            $typeRaw = $attributes[$typeKey] ?? PartloadChargeType::Fixed->value;
            $typeStr = is_string($typeRaw) ? strtolower(trim($typeRaw)) : '';
            if ($typeStr === '') {
                $typeStr = PartloadChargeType::Fixed->value;
            }
            $typeEnum = PartloadChargeType::tryFrom($typeStr);
            if ($typeEnum === null) {
                $errors[$typeKey] = "{$label} type must be Fixed or Percentage.";

                continue;
            }
            $attributes[$typeKey] = $typeEnum->value;

            if (! $hasAmount || $attributes[$amountKey] === null || $attributes[$amountKey] === '') {
                $attributes[$amountKey] = null;

                continue;
            }

            if (! is_numeric($attributes[$amountKey])) {
                $errors[$amountKey] = "{$label} must be a valid number.";

                continue;
            }

            $numericValue = (float) $attributes[$amountKey];
            if ($numericValue < 0) {
                $errors[$amountKey] = "{$label} cannot be negative.";

                continue;
            }

            if ($typeEnum === PartloadChargeType::Percentage && $numericValue > 100) {
                $errors[$amountKey] = "{$label} percentage cannot exceed 100%.";

                continue;
            }

            $attributes[$amountKey] = number_format($numericValue, 2, '.', '');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $attributes;
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function withTenant(User $actor, Company $company, ?Branch $branch, callable $callback): mixed
    {
        $previous = TenantContextHolder::get();
        TenantContextHolder::set(new TenantContext(
            companyId: $company->id,
            branchId: $branch?->id,
            ownerId: (string) $company->owner_user_id,
            isInternal: $actor->isInternal(),
            isOwnerScope: $this->access->isCompanyOwner($actor, $company),
        ));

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
