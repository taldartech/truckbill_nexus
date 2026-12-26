<?php

namespace Database\Seeders\Demo;

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Company\Enums\DataVisibility;
use App\Domains\Identity\Enums\IdentityType;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Subscription\Contract\CompanySubscriptionContractService;
use App\Domains\Subscription\Enums\SubscriptionTenure;
use App\Domains\Subscription\Lifecycle\SubscriptionLifecycleService;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\City;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\CompanySubscription;
use App\Models\OwnerCatalogueItem;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\Role;
use App\Models\Station;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\Vehicle;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Deterministic master seeder for all 7 company module combinations.
 *
 * Seeds companies, 2-4 branches per company, users/roles, subscriptions/add-ons,
 * stations, customers, transporters, drivers, goods, own & hired vehicles, and
 * bank/cash accounts, returning a structured context array for downstream seeders.
 */
class DemoMasterSeeder extends Seeder
{
    private const DEFAULT_SEED = 20261216;
    private const DEFAULT_PASSWORD = 'DemoPassword@123';

    /**
     * @var array<string, array{name: string, modules: list<string>, branches: list<string>, addons: list<string>}>
     */
    private const COMPANY_MATRIX = [
        'ownfleet_only' => [
            'name' => 'Demo OwnFleet Logistics Pvt Ltd',
            'modules' => ['ownfleet'],
            'branches' => ['Mumbai HQ', 'Pune Depot'],
            'addons' => ['vehicle_documents', 'tyre', 'vehicle_maintenance', 'accounting', 'extra_branch'],
        ],
        'broker_only' => [
            'name' => 'Demo Broker Freight Solutions',
            'modules' => ['broker'],
            'branches' => ['Delhi HQ', 'Jaipur Branch'],
            'addons' => ['lorry_hire_voucher', 'invoice', 'accounting', 'extra_branch'],
        ],
        'partload_only' => [
            'name' => 'Demo Partload Express Carriers',
            'modules' => ['partload'],
            'branches' => ['Ahmedabad HQ', 'Surat Hub', 'Vadodara Hub'],
            'addons' => ['challan_main_challan', 'inward_dr', 'accounting', 'extra_branch'],
        ],
        'ownfleet_broker' => [
            'name' => 'Demo OwnFleet & Broker Transport',
            'modules' => ['ownfleet', 'broker'],
            'branches' => ['Bengaluru HQ', 'Chennai Branch', 'Hyderabad Branch'],
            'addons' => ['vehicle_documents', 'lorry_hire_voucher', 'invoice', 'accounting', 'extra_branch'],
        ],
        'ownfleet_partload' => [
            'name' => 'Demo OwnFleet & Partload Cargo',
            'modules' => ['ownfleet', 'partload'],
            'branches' => ['Kolkata HQ', 'Siliguri Hub', 'Patna Hub'],
            'addons' => ['vehicle_documents', 'challan_main_challan', 'inward_dr', 'accounting', 'extra_branch'],
        ],
        'broker_partload' => [
            'name' => 'Demo Broker & Partload Syndicate',
            'modules' => ['broker', 'partload'],
            'branches' => ['Indore HQ', 'Bhopal Branch', 'Nagpur Branch'],
            'addons' => ['lorry_hire_voucher', 'invoice', 'challan_main_challan', 'accounting', 'extra_branch'],
        ],
        'all_three' => [
            'name' => 'Demo Nexus All-In-One Logistics',
            'modules' => ['ownfleet', 'broker', 'partload'],
            'branches' => ['Mumbai Central HQ', 'Pune Hub', 'Delhi North Hub', 'Ahmedabad West Hub'],
            'addons' => [
                'vehicle_documents',
                'tyre',
                'lorry_hire_voucher',
                'invoice',
                'challan_main_challan',
                'inward_dr',
                'accounting',
                'extra_branch',
                'extra_user',
            ],
        ],
    ];

    public function run(): void
    {
        $this->seedDemoMasters();
    }

    /**
     * Seed all 7 company combinations and return a structured context array.
     *
     * @return array{
     *     companies: array<string, Company>,
     *     branches: array<string, list<Branch>>,
     *     masters: array<string, array<string, mixed>>
     * }
     */
    public function seedDemoMasters(int $seed = self::DEFAULT_SEED): array
    {
        mt_srand($seed);

        $workspace = app(CompanyWorkspaceService::class);
        $rbac = app(RoleAssignmentService::class);
        $contracts = app(CompanySubscriptionContractService::class);
        $lifecycle = app(SubscriptionLifecycleService::class);

        $context = [
            'companies' => [],
            'branches' => [],
            'masters' => [],
        ];

        $companyIndex = 0;
        foreach (self::COMPANY_MATRIX as $key => $spec) {
            $companyIndex++;
            $owner = $this->ensureUser(
                email: "owner.{$key}@demo.truckbill.test",
                name: "Owner ({$key})",
            );

            $company = $this->ensureCompany($workspace, $owner, $spec['name'], $spec['branches'][0]);
            $branches = $this->ensureBranches($workspace, $company, $spec['branches']);
            $headBranch = $branches[0];

            $staff = $this->seedStaffAndRoles($workspace, $rbac, $owner, $company, $branches, $key);
            $subscription = $this->ensureSubscription(
                $contracts,
                $lifecycle,
                $owner,
                $company,
                $spec['modules'],
                $spec['addons'],
            );

            $stations = $this->seedStations($company, $key);
            $customers = $this->seedParties($company, $headBranch, $key, PartyRoleType::Customer, 2);
            $transporters = $this->seedParties($company, $headBranch, $key, PartyRoleType::Transporter, 2);
            $drivers = $this->seedParties($company, $headBranch, $key, PartyRoleType::Driver, 2);
            $goods = $this->seedGoods($owner, $company, $key);
            $truckType = $this->ensureTruckType($owner, $company);
            $vehicles = $this->seedVehicles(
                $company,
                $headBranch,
                $key,
                $companyIndex,
                $truckType,
                $drivers[0],
                $transporters[0],
            );
            $accounts = $this->seedAccounts($company, $headBranch, $key);

            $context['companies'][$key] = $company;
            $context['branches'][$key] = $branches;
            $context['masters'][$key] = [
                'owner' => $owner,
                'staff' => $staff,
                'subscription' => $subscription,
                'stations' => $stations,
                'customers' => $customers,
                'transporters' => $transporters,
                'drivers' => $drivers,
                'goods' => $goods,
                'truck_type' => $truckType,
                'vehicles' => $vehicles,
                'accounts' => $accounts,
            ];
        }

        return $context;
    }

    private function ensureUser(string $email, string $name): User
    {
        return User::query()->firstOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'identity_type' => IdentityType::Customer,
                'password' => Hash::make(self::DEFAULT_PASSWORD),
                'email_verified_at' => CarbonImmutable::now(),
            ],
        );
    }

    private function ensureCompany(
        CompanyWorkspaceService $workspace,
        User $owner,
        string $companyName,
        string $headBranchName,
    ): Company {
        $company = Company::query()
            ->where('owner_user_id', $owner->id)
            ->where('name', $companyName)
            ->first();

        if ($company === null) {
            $company = $workspace->createCompany($owner, $companyName, $headBranchName);
        }

        if ($company->data_visibility !== DataVisibility::SharedData) {
            $company->forceFill(['data_visibility' => DataVisibility::SharedData])->save();
        }

        return $company;
    }

    /**
     * @param list<string> $branchNames
     * @return list<Branch>
     */
    private function ensureBranches(CompanyWorkspaceService $workspace, Company $company, array $branchNames): array
    {
        $branches = [];
        foreach ($branchNames as $index => $branchName) {
            $branch = $company->branches()
                ->where('name', $branchName)
                ->whereNull('deactivated_at')
                ->first();

            if ($branch === null && $index === 0) {
                $branch = $company->branches()->whereNull('deactivated_at')->orderBy('created_at')->first();
                if ($branch !== null && $branch->name !== $branchName) {
                    $branch->forceFill(['name' => $branchName])->save();
                }
            }

            if ($branch === null) {
                $branch = $workspace->createBranch($company, $branchName, 'Demo master seed branch');
            }

            $branches[] = $branch;
        }

        return $branches;
    }

    /**
     * @param list<Branch> $branches
     * @return list<User>
     */
    private function seedStaffAndRoles(
        CompanyWorkspaceService $workspace,
        RoleAssignmentService $rbac,
        User $owner,
        Company $company,
        array $branches,
        string $key,
    ): array {
        $ownerMembership = CompanyMembership::query()
            ->where('company_id', $company->id)
            ->where('user_id', $owner->id)
            ->whereNull('deactivated_at')
            ->first();

        if ($ownerMembership !== null) {
            foreach ($branches as $branch) {
                $assignment = $this->ensureBranchAssignment($workspace, $ownerMembership, $branch);
                $this->ensureBranchRole($rbac, $owner, $ownerMembership, $branch, $assignment, 'manager');
            }
        }

        $manager = $this->ensureUser("manager.{$key}@demo.truckbill.test", "Manager ({$key})");
        $operator = $this->ensureUser("operator.{$key}@demo.truckbill.test", "Operator ({$key})");

        foreach ([[$manager, 'manager'], [$operator, 'operator']] as [$staffUser, $roleCode]) {
            $membership = CompanyMembership::query()->firstOrCreate(
                ['company_id' => $company->id, 'user_id' => $staffUser->id],
                ['id' => (string) Str::uuid()],
            );

            foreach ($branches as $branch) {
                $assignment = $this->ensureBranchAssignment($workspace, $membership, $branch);
                $this->ensureBranchRole($rbac, $owner, $membership, $branch, $assignment, $roleCode);
            }
        }

        return [$manager, $operator];
    }

    private function ensureBranchAssignment(
        CompanyWorkspaceService $workspace,
        CompanyMembership $membership,
        Branch $branch,
    ): BranchAssignment {
        $existing = BranchAssignment::query()
            ->where('company_membership_id', $membership->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deactivated_at')
            ->first();

        return $existing ?? BranchAssignment::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $branch->company_id,
            'company_membership_id' => $membership->id,
            'branch_id' => $branch->id,
        ]);
    }

    private function ensureBranchRole(
        RoleAssignmentService $rbac,
        User $actor,
        CompanyMembership $membership,
        Branch $branch,
        BranchAssignment $assignment,
        string $roleCode,
    ): void {
        $role = Role::query()->where('slug', $roleCode)->first();
        if ($role === null) {
            return;
        }

        $rbac->assignBranchRole($actor, $membership, $branch, $assignment, $role);
    }

    /**
     * @param list<string> $modules
     * @param list<string> $addonCodes
     */
    private function ensureSubscription(
        CompanySubscriptionContractService $contracts,
        SubscriptionLifecycleService $lifecycle,
        User $owner,
        Company $company,
        array $modules,
        array $addonCodes,
    ): ?CompanySubscription {
        $existing = CompanySubscription::query()
            ->where('company_id', $company->id)
            ->where('status', 'active')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $catalogue = SubscriptionCatalogueVersion::query()
            ->where('is_active', true)
            ->orderByDesc('created_at')
            ->first();

        if ($catalogue === null) {
            return null;
        }

        $planIds = SubscriptionPlan::query()
            ->where('catalogue_version_id', $catalogue->id)
            ->whereIn('module', $modules)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get()
            ->unique('module')
            ->pluck('id')
            ->map(static fn ($id): string => (string) $id)
            ->values()
            ->all();

        if ($planIds === []) {
            return null;
        }

        $addonIds = SubscriptionAddon::query()
            ->where('catalogue_version_id', $catalogue->id)
            ->whereIn('code', $addonCodes)
            ->where('is_active', true)
            ->pluck('id')
            ->map(static fn ($id): string => (string) $id)
            ->values()
            ->all();

        $paidThrough = CarbonImmutable::now()->addYear();
        $draft = $contracts->createDraftContract(
            actor: $owner,
            company: $company,
            catalogue: $catalogue,
            planIds: $planIds,
            addonIds: $addonIds,
            tenure: SubscriptionTenure::Yearly,
            commonRenewalDate: $paidThrough,
            remark: 'DemoMasterSeeder: deterministic subscription',
        );

        return $lifecycle->activateAfterVerifiedPayment(
            $draft,
            $paidThrough,
            $owner,
            'DemoMasterSeeder: activate subscription',
        );
    }

    /**
     * @return list<Station>
     */
    private function seedStations(Company $company, string $key): array
    {
        $cityNames = ['Mumbai', 'Pune', 'Delhi', 'Ahmedabad'];
        $stations = [];

        foreach ($cityNames as $cityName) {
            $city = City::query()
                ->whereRaw('lower(name) = ?', [strtolower($cityName)])
                ->where('is_active', true)
                ->first();

            $station = Station::query()->firstOrCreate(
                [
                    'owner_user_id' => $company->owner_user_id,
                    'name' => "{$cityName} ({$key})",
                ],
                [
                    'id' => (string) Str::uuid(),
                    'city_id' => $city?->id,
                    'state_id' => $city?->state_id,
                    'is_active' => true,
                ],
            );

            $stations[] = $station;
        }

        return $stations;
    }

    /**
     * @return list<Party>
     */
    private function seedParties(
        Company $company,
        Branch $branch,
        string $key,
        PartyRoleType $roleType,
        int $count,
    ): array {
        $parties = [];
        $label = ucfirst($roleType->value);

        for ($i = 1; $i <= $count; $i++) {
            $name = "Demo {$label} {$i} ({$key})";
            $party = Party::query()->firstOrCreate(
                [
                    'company_id' => $company->id,
                    'name' => $name,
                ],
                [
                    'id' => (string) Str::uuid(),
                    'branch_id' => $branch->id,
                    'contact_number' => '98'.str_pad((string) (abs(crc32("{$key}-{$roleType->value}-{$i}")) % 100000000), 8, '0', STR_PAD_LEFT),
                ],
            );

            PartyRole::query()->firstOrCreate(
                [
                    'company_id' => $company->id,
                    'party_id' => $party->id,
                    'role' => $roleType->value,
                ],
                [
                    'id' => (string) Str::uuid(),
                ],
            );

            $parties[] = $party;
        }

        return $parties;
    }

    /**
     * @return list<OwnerCatalogueItem>
     */
    private function seedGoods(User $owner, Company $company, string $key): array
    {
        $items = [];
        foreach (['FMCG Cartons', 'Steel Coils', 'Industrial Machinery'] as $goodsName) {
            $items[] = OwnerCatalogueItem::query()->firstOrCreate(
                [
                    'owner_user_id' => $owner->id,
                    'catalogue_type' => OwnerCatalogueType::GoodsType->value,
                    'name' => "{$goodsName} ({$key})",
                ],
                [
                    'id' => (string) Str::uuid(),
                    'code' => strtoupper(Str::slug($goodsName, '_')),
                    'attributes' => [],
                    'is_active' => true,
                    'sort_order' => 10,
                ],
            );
        }

        return $items;
    }

    private function ensureTruckType(User $owner, Company $company): OwnerCatalogueItem
    {
        return OwnerCatalogueItem::query()->firstOrCreate(
            [
                'owner_user_id' => $owner->id,
                'catalogue_type' => OwnerCatalogueType::TruckType->value,
                'name' => '32ft Multi-Axle Container',
            ],
            [
                'id' => (string) Str::uuid(),
                'code' => '32FT_MXL',
                'attributes' => [],
                'is_active' => true,
                'sort_order' => 10,
            ],
        );
    }

    /**
     * @return array{own: Vehicle, hired: Vehicle}
     */
    private function seedVehicles(
        Company $company,
        Branch $branch,
        string $key,
        int $companyIndex,
        OwnerCatalogueItem $truckType,
        Party $driver,
        Party $transporter,
    ): array {
        $num = str_pad((string) $companyIndex, 2, '0', STR_PAD_LEFT);

        $own = Vehicle::query()->firstOrCreate(
            [
                'company_id' => $company->id,
                'registration_number' => "MH12DM{$num}01",
            ],
            [
                'id' => (string) Str::uuid(),
                'branch_id' => $branch->id,
                'ownership' => VehicleOwnership::Own->value,
                'truck_type_id' => $truckType->id,
                'primary_driver_party_id' => $driver->id,
                'vehicle_type' => 'truck',
                'make' => 'Tata',
                'model' => 'Prima',
                'manufacture_year' => 2023,
                'is_active' => true,
            ],
        );

        $hired = Vehicle::query()->firstOrCreate(
            [
                'company_id' => $company->id,
                'registration_number' => "MH14HR{$num}02",
            ],
            [
                'id' => (string) Str::uuid(),
                'branch_id' => $branch->id,
                'ownership' => VehicleOwnership::Market->value,
                'truck_type_id' => $truckType->id,
                'owner_party_id' => $transporter->id,
                'is_active' => true,
            ],
        );

        return ['own' => $own, 'hired' => $hired];
    }

    /**
     * @return array{bank: BankCashAccount, cash: BankCashAccount}
     */
    private function seedAccounts(Company $company, Branch $branch, string $key): array
    {
        $bank = BankCashAccount::query()->firstOrCreate(
            [
                'company_id' => $company->id,
                'name' => "Demo Bank ({$key})",
            ],
            [
                'id' => (string) Str::uuid(),
                'branch_id' => $branch->id,
                'account_kind' => 'bank',
                'bank_name' => 'Demo Bank of India',
                'account_number' => 'DEMO'.substr((string) abs(crc32($key)), 0, 10),
                'ifsc' => 'DEMO0001234',
                'account_holder_name' => $company->name,
                'is_active' => true,
            ],
        );

        $cash = BankCashAccount::query()->firstOrCreate(
            [
                'company_id' => $company->id,
                'name' => "Demo Cash ({$key})",
            ],
            [
                'id' => (string) Str::uuid(),
                'branch_id' => $branch->id,
                'account_kind' => 'cash',
                'is_active' => true,
            ],
        );

        return ['bank' => $bank, 'cash' => $cash];
    }
}
