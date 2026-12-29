<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Accounting\AccountingPeriodService;
use App\Domains\Accounting\ChartOfAccountsBootstrapService;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Company\Enums\DataVisibility;
use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Company\Enums\TaxLiability;
use App\Domains\Geography\GeographyLookupService;
use App\Domains\Master\BankCash\BankCashAccountService;
use App\Domains\Master\Catalogue\DefaultExpenseCategoryCatalogue;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\TyreLayout\TyreLayoutService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Master\Vehicle\VehicleService;
use App\Domains\Numbering\DocumentNumberConfigurationService;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\PrintTemplateConfigurationService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Subscription\Catalogue\EffectiveCatalogueResolver;
use App\Domains\Subscription\Contract\CompanySubscriptionContractService;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Enums\SubscriptionTenure;
use App\Domains\Subscription\Lifecycle\SubscriptionLifecycleService;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\BranchRoleAssignment;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\CompanySubscription;
use App\Models\DocumentNumberConfiguration;
use App\Models\GstRate;
use App\Models\OwnerCatalogueItem;
use App\Models\OwnerTyreLayout;
use App\Models\Party;
use App\Models\PrintTemplateConfiguration;
use App\Models\Role;
use App\Models\Station;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Opt-in workflow demo companies for local, testing, and explicitly approved demo environments.
 *
 * Never called by DatabaseSeeder. Does not create bilties, challans, invoices, or expenses.
 *
 *   LOCAL_DEMO_PASSWORD=... php artisan db:seed --class=WorkflowDemoCompanySeeder
 */
class WorkflowDemoCompanySeeder extends Seeder
{
    public const OWNER_EMAIL = 'owner.alpha@demo.test';

    public const FALLBACK_OWNER_EMAIL = 'owner.workflow@demo.test';

    public const COMPANY_BROKER = 'Demo Broker Logistics';

    public const COMPANY_PARTLOAD = 'Demo Partload Transport';

    public const COMPANY_OWNFLEET = 'Demo OwnFleet Logistics';

    public function run(): void
    {
        $this->assertEnvironmentAllowed();

        $this->call(RbacSeeder::class);
        $this->call(IndiaGeographySeeder::class);
        $this->call(PaymentModeSeeder::class);
        $this->call(GstRateSeeder::class);
        $this->call(SubscriptionCatalogueSeeder::class);
        $this->call(TdsReferenceRulesSeeder::class);

        $owner = $this->resolveOwner();
        $this->ensureOwnerStations($owner);
        $this->ensureOwnerCatalogues($owner);

        foreach ($this->companyDefinitions() as $definition) {
            $this->seedCompany($owner, $definition);
        }

        Auth::logout();

        $this->command?->info('Workflow demo companies ready.');
        $this->command?->info('Owner: '.$owner->email);
        $this->command?->info('Companies: '.self::COMPANY_BROKER.', '.self::COMPANY_PARTLOAD.', '.self::COMPANY_OWNFLEET);
        $this->command?->warn('Not invoked by DatabaseSeeder. Never run in production.');
    }

    private function assertEnvironmentAllowed(): void
    {
        if (App::environment('production')) {
            throw new RuntimeException('WorkflowDemoCompanySeeder refused: production is not allowed.');
        }

        if (App::environment(['local', 'testing'])) {
            return;
        }

        if ((bool) config('local_demo.allow_workflow_seed', false)) {
            return;
        }

        throw new RuntimeException(
            'WorkflowDemoCompanySeeder refused: environment is not local/testing and WORKFLOW_DEMO_SEED_ALLOWED is not enabled.'
        );
    }

    private function resolveOwner(): User
    {
        $existing = User::query()->where('email', self::OWNER_EMAIL)->first()
            ?? User::query()->where('email', self::FALLBACK_OWNER_EMAIL)->first();

        if ($existing !== null) {
            return $existing;
        }

        $password = trim((string) config('local_demo.password', ''));
        if ($password === '') {
            throw new RuntimeException(
                'Set LOCAL_DEMO_PASSWORD before creating the workflow demo owner (value is never committed).'
            );
        }

        return User::factory()->customer()->create([
            'name' => 'Demo Workflow Owner',
            'email' => self::FALLBACK_OWNER_EMAIL,
            'password' => Hash::make($password),
            'email_verified_at' => now(),
        ]);
    }

    /**
     * @return list<array{
     *     name: string,
     *     module: string,
     *     city: string,
     *     state: string,
     *     pin: string,
     *     address: string,
     *     mobile: string,
     *     email: string,
     *     contact_person: string,
     *     pan: string,
     *     gstin: string,
     *     bank_account: string,
     *     print_document: string,
     *     print_template: string
     * }>
     */
    private function companyDefinitions(): array
    {
        return [
            [
                'name' => self::COMPANY_BROKER,
                'module' => 'broker',
                'city' => 'Mumbai',
                'state' => 'Maharashtra',
                'pin' => '400001',
                'address' => '12 Demo Broker Yard, Andheri East',
                'mobile' => '9811100101',
                'email' => 'broker.demo@demo.test',
                'contact_person' => 'Demo Broker Manager',
                'pan' => 'AABCD1111A',
                'gstin' => '27AABCD1111A1Z5',
                'bank_account' => '50100011110001',
                'print_document' => PrintDocumentType::BrokerBilty->value,
                'print_template' => 'standard',
            ],
            [
                'name' => self::COMPANY_PARTLOAD,
                'module' => 'partload',
                'city' => 'Ahmedabad',
                'state' => 'Gujarat',
                'pin' => '380001',
                'address' => '45 Demo Partload Hub, Naroda',
                'mobile' => '9811100102',
                'email' => 'partload.demo@demo.test',
                'contact_person' => 'Demo Partload Manager',
                'pan' => 'AABCE2222B',
                'gstin' => '24AABCE2222B1Z5',
                'bank_account' => '50100011110002',
                'print_document' => PrintDocumentType::PartloadBilty->value,
                'print_template' => 'partload',
            ],
            [
                'name' => self::COMPANY_OWNFLEET,
                'module' => 'ownfleet',
                'city' => 'Pune',
                'state' => 'Maharashtra',
                'pin' => '411001',
                'address' => '8 Demo OwnFleet Depot, Hadapsar',
                'mobile' => '9811100103',
                'email' => 'ownfleet.demo@demo.test',
                'contact_person' => 'Demo OwnFleet Manager',
                'pan' => 'AABCF3333C',
                'gstin' => '27AABCF3333C1Z5',
                'bank_account' => '50100011110003',
                'print_document' => PrintDocumentType::OwnfleetBilty->value,
                'print_template' => 'ownfleet_bilty',
            ],
        ];
    }

    /**
     * @param  array<string, string>  $definition
     */
    private function seedCompany(User $owner, array $definition): void
    {
        $workspace = app(CompanyWorkspaceService::class);
        $company = Company::query()
            ->where('owner_user_id', $owner->id)
            ->where('name', $definition['name'])
            ->first();

        if ($company === null) {
            $company = $workspace->createCompany(
                $owner,
                $definition['name'],
                'Head Office',
                $this->companyProfile($definition),
                true,
            );
        } elseif (! filled($company->gstin) || ! filled($company->registered_address) || ! filled($company->email)) {
            $company = $workspace->updateCompany(
                $company,
                $definition['name'],
                'Workflow demo: complete company profile',
                $this->companyProfile($definition),
                true,
            );
        }

        $head = $this->ensureHeadOffice($workspace, $company);
        $this->ensureOwnerBranchAccess($owner, $company, $head);
        $this->ensureStarterSubscription($owner, $company, $definition['module']);

        Auth::login($owner);
        app(CompanyAccessService::class)->activateContext($owner, $company, $head);

        app(DefaultExpenseCategoryCatalogue::class)->ensureForCompany($company);
        app(ChartOfAccountsBootstrapService::class)->ensureDefaults($company);
        app(AccountingPeriodService::class)->ensureCurrentFinancialYear($company);
        $this->ensureBankAndCash($owner, $company, $head, $definition);
        $this->ensureDocumentNumbering($owner, $company);
        $this->ensurePrintTemplate($owner, $company, $definition);
        $this->ensureWorkflowMasters($owner, $company, $definition['module']);

        CompanyCapabilityResolver::invalidate($company);
    }

    /**
     * @param  array<string, string>  $definition
     * @return array<string, mixed>
     */
    private function companyProfile(array $definition): array
    {
        $geography = app(GeographyLookupService::class);
        $stateId = $geography->findActiveStateIdByName($definition['state']);
        $cityId = $stateId !== null ? $geography->findActiveCityIdByName($stateId, $definition['city']) : null;
        if ($stateId === null || $cityId === null) {
            throw new RuntimeException('Workflow demo geography is missing for '.$definition['city'].', '.$definition['state'].'.');
        }

        $gstRate = GstRate::query()
            ->where('is_active', true)
            ->where('rate_percent', 18)
            ->orderByDesc('effective_from')
            ->first()
            ?? GstRate::query()->where('is_active', true)->orderByDesc('rate_percent')->first();

        if ($gstRate === null) {
            throw new RuntimeException('Workflow demo GST rate is missing. Run GstRateSeeder first.');
        }

        return [
            'registered_address' => $definition['address'],
            'state_id' => $stateId,
            'city_id' => $cityId,
            'pin' => $definition['pin'],
            'contact_person' => $definition['contact_person'],
            'mobile' => $definition['mobile'],
            'email' => $definition['email'],
            'pan' => $definition['pan'],
            'gst_registration_type' => GstRegistrationType::Regular->value,
            'tax_liability' => TaxLiability::Fcm->value,
            'gstin' => $definition['gstin'],
            'gst_rate_id' => $gstRate->id,
            'data_visibility' => DataVisibility::SharedData->value,
            'timezone' => 'Asia/Kolkata',
        ];
    }

    private function ensureHeadOffice(CompanyWorkspaceService $workspace, Company $company): Branch
    {
        $head = $company->branches()->where('name', 'Head Office')->whereNull('deactivated_at')->first()
            ?? $company->branches()->whereNull('deactivated_at')->orderBy('created_at')->firstOrFail();

        if ($head->name !== 'Head Office' || ! $head->is_head_office) {
            $head = $workspace->updateBranch($head, 'Head Office', 'Workflow demo: designate Head Office', [
                'is_head_office' => true,
            ]);
        }

        return $head;
    }

    private function ensureOwnerBranchAccess(User $owner, Company $company, Branch $head): void
    {
        $membership = CompanyMembership::query()
            ->where('company_id', $company->id)
            ->where('user_id', $owner->id)
            ->whereNull('deactivated_at')
            ->firstOrFail();

        $assignment = BranchAssignment::query()
            ->where('company_membership_id', $membership->id)
            ->where('branch_id', $head->id)
            ->whereNull('deactivated_at')
            ->first();

        if ($assignment === null) {
            $assignment = app(CompanyWorkspaceService::class)->assignBranch(
                $membership,
                $head,
                'Workflow demo: owner Head Office access',
            );
        }

        $hasRole = BranchRoleAssignment::query()
            ->where('company_membership_id', $membership->id)
            ->where('branch_id', $head->id)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->exists();

        if ($hasRole) {
            return;
        }

        $role = Role::query()
            ->where('domain', PermissionDomain::Customer->value)
            ->where('slug', 'customer.admin')
            ->firstOrFail();

        app(RoleAssignmentService::class)->assignCustomerBranchRole(
            $owner,
            $membership,
            $head,
            $assignment,
            $role,
            'Workflow demo: assign customer.admin',
        );
    }

    private function ensureStarterSubscription(User $owner, Company $company, string $module): void
    {
        $active = CompanySubscription::query()
            ->where('company_id', $company->id)
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->first();

        if ($active !== null) {
            CompanyCapabilityResolver::invalidate($company);

            return;
        }

        $paidThrough = CarbonImmutable::now('Asia/Kolkata')->addYear();
        $open = CompanySubscription::query()
            ->where('company_id', $company->id)
            ->whereIn('status', ['draft', 'pending_payment'])
            ->whereNull('deleted_at')
            ->orderByDesc('created_at')
            ->first();

        if ($open === null) {
            $catalogue = app(EffectiveCatalogueResolver::class)->resolveLiveOrFail();
            $plan = SubscriptionPlan::query()
                ->where('catalogue_version_id', $catalogue->id)
                ->where('module', $module)
                ->where('code', 'starter')
                ->where('is_active', true)
                ->first();

            if ($plan === null) {
                throw new RuntimeException('Starter plan is missing for module '.$module.'.');
            }

            $open = app(CompanySubscriptionContractService::class)->createDraftContract(
                actor: $owner,
                company: $company,
                catalogue: $catalogue,
                planIds: [(string) $plan->id],
                tenure: SubscriptionTenure::Yearly,
                commonRenewalDate: $paidThrough,
                addonIds: [],
                remark: 'Workflow demo: yearly starter subscription draft',
            );
        }

        app(SubscriptionLifecycleService::class)->activateAfterVerifiedPayment(
            $open,
            $paidThrough,
            $owner,
            'Workflow demo: activate yearly starter subscription without payment gateway',
        );
    }

    /**
     * @param  array<string, string>  $definition
     */
    private function ensureBankAndCash(User $owner, Company $company, Branch $head, array $definition): void
    {
        $accounts = app(BankCashAccountService::class);

        if (! BankCashAccount::query()->where('company_id', $company->id)->where('account_kind', 'bank')->where('name', 'Demo Operating Account')->exists()) {
            $accounts->create($owner, $company, $head, [
                'account_kind' => 'bank',
                'name' => 'Demo Operating Account',
                'bank_name' => 'Demo Bank of India',
                'account_number' => $definition['bank_account'],
                'ifsc' => 'DEMO0001234',
                'account_holder_name' => $definition['name'],
                'is_active' => true,
            ], 'Workflow demo: operating bank account');
        }

        if (! BankCashAccount::query()->where('company_id', $company->id)->where('account_kind', 'cash')->where('name', 'Demo Cash Account')->exists()) {
            $accounts->create($owner, $company, $head, [
                'account_kind' => 'cash',
                'name' => 'Demo Cash Account',
                'is_active' => true,
            ], 'Workflow demo: cash account');
        }
    }

    private function ensureDocumentNumbering(User $owner, Company $company): void
    {
        $exists = DocumentNumberConfiguration::query()
            ->where('company_id', $company->id)
            ->where('document_type', DocumentNumberType::LorryReceipt->value)
            ->whereNull('branch_id')
            ->exists();

        if ($exists) {
            return;
        }

        $service = app(DocumentNumberConfigurationService::class);
        $format = $service->resolvedFormat($company->id, DocumentNumberType::LorryReceipt, null);

        $service->save($company, $owner, DocumentNumberType::LorryReceipt, [
            'numbering_scope' => DocumentNumberScopeType::Company->value,
            'numbering_pattern' => $format['numbering_pattern'],
            'starting_number' => 1,
            'number_of_digits' => $format['number_of_digits'],
            'next_number' => 1,
            'reset_frequency' => $format['reset_frequency']->value,
            'remark' => 'Workflow demo: default bilty numbering',
        ]);
    }

    /**
     * @param  array<string, string>  $definition
     */
    private function ensurePrintTemplate(User $owner, Company $company, array $definition): void
    {
        $exists = PrintTemplateConfiguration::query()
            ->where('company_id', $company->id)
            ->whereNull('branch_id')
            ->where('document_type', $definition['print_document'])
            ->exists();

        if ($exists) {
            return;
        }

        app(PrintTemplateConfigurationService::class)->save(
            $owner,
            $company,
            null,
            $definition['print_document'],
            $definition['print_template'],
        );
    }

    private function ensureOwnerStations(User $owner): void
    {
        foreach ([
            ['Mumbai Yard', 'Maharashtra', 'Mumbai'],
            ['Pune Hub', 'Maharashtra', 'Pune'],
            ['Ahmedabad Depot', 'Gujarat', 'Ahmedabad'],
            ['Surat Yard', 'Gujarat', 'Surat'],
        ] as [$name, $state, $city]) {
            $this->ensureStation($owner, $name, $state, $city);
        }
    }

    private function ensureOwnerCatalogues(User $owner): void
    {
        $this->ensureCatalogue($owner, OwnerCatalogueType::GoodsType, 'General Cargo', '2523');
        $this->ensureCatalogue($owner, OwnerCatalogueType::GoodsType, 'Ceramic Tiles', '6907');
        $this->ensureCatalogue($owner, OwnerCatalogueType::PackageType, 'Bag');
        $this->ensureCatalogue($owner, OwnerCatalogueType::PackageType, 'Box');
        $this->ensureCatalogue($owner, OwnerCatalogueType::TruckType, 'Tata 407');
    }

    private function ensureWorkflowMasters(User $owner, Company $company, string $module): void
    {
        $parties = app(PartyService::class);
        $prefix = 'workflow-demo:'.$company->id;

        $this->ensureParty($parties, $owner, $company, $prefix.':customer', $company->name.' Customer', [
            ['role' => PartyRoleType::Customer->value, 'attributes' => []],
        ], 'Mumbai');
        $this->ensureParty($parties, $owner, $company, $prefix.':consignor', $company->name.' Consignor', [
            ['role' => PartyRoleType::Customer->value, 'attributes' => []],
        ], 'Pune');
        $this->ensureParty($parties, $owner, $company, $prefix.':consignee', $company->name.' Consignee', [
            ['role' => PartyRoleType::Customer->value, 'attributes' => []],
        ], 'Ahmedabad');

        // Broker bilty create requires a driver even though Broker demos do not list drivers as a separate master.
        if ($module === 'broker' || $module === 'partload') {
            $transporter = $this->ensureParty($parties, $owner, $company, $prefix.':transporter', $company->name.' Transporter', [
                [
                    'role' => PartyRoleType::TruckOwner->value,
                    'attributes' => [
                        'pan' => 'TRNPA'.str_pad(substr((string) abs(crc32($company->id)), 0, 4), 4, '0').'K',
                        'pan_status' => 'active',
                        'declaration' => true,
                        'goods_vehicles_count' => 2,
                    ],
                ],
                [
                    'role' => PartyRoleType::Transporter->value,
                    'attributes' => [
                        'pan' => 'TRNPA'.str_pad(substr((string) abs(crc32($company->id)), 0, 4), 4, '0').'K',
                        'pan_status' => 'active',
                        'declaration' => true,
                        'goods_vehicles_count' => 2,
                    ],
                ],
            ], 'Mumbai');

            $driver = $this->ensureParty($parties, $owner, $company, $prefix.':driver', $company->name.' Driver', [
                [
                    'role' => PartyRoleType::Driver->value,
                    'attributes' => [
                        'driver_type' => 'temporary',
                        'license_number' => 'MH12DEM'.str_pad(substr((string) abs(crc32($company->id.'driver')), 0, 5), 5, '0'),
                        'license_expiry' => CarbonImmutable::now()->addYears(3)->toDateString(),
                    ],
                ],
            ], 'Mumbai');

            $this->ensureVehicle(
                $owner,
                $company,
                $module === 'broker' ? 'MH12BR1001' : 'GJ01PL1001',
                VehicleOwnership::Market,
                $transporter->id,
                $driver->id,
            );
        }

        if ($module === 'ownfleet') {
            $driver = $this->ensureParty($parties, $owner, $company, $prefix.':driver', $company->name.' Driver', [
                [
                    'role' => PartyRoleType::Driver->value,
                    'attributes' => [
                        'driver_type' => 'permanent',
                        'license_number' => 'MH12OF'.str_pad(substr((string) abs(crc32($company->id.'driver')), 0, 6), 6, '0'),
                        'license_expiry' => CarbonImmutable::now()->addYears(3)->toDateString(),
                    ],
                ],
            ], 'Pune');

            $this->ensureParty($parties, $owner, $company, $prefix.':fuel', $company->name.' Fuel Vendor', [
                ['role' => PartyRoleType::PumpVendor->value, 'attributes' => []],
            ], 'Pune');

            $this->ensureVehicle(
                $owner,
                $company,
                'MH12OF1001',
                VehicleOwnership::Own,
                null,
                $driver->id,
                $this->ensureTyreLayout($owner, $company)->id,
            );
        }
    }

    /**
     * @param  list<array{role: string, attributes: array<string, mixed>}>  $roles
     */
    private function ensureParty(
        PartyService $parties,
        User $owner,
        Company $company,
        string $fixtureKey,
        string $name,
        array $roles,
        string $city,
    ): Party {
        $email = 'w'.substr(hash('sha256', $fixtureKey), 0, 20).'@party.demo.test';
        $existing = Party::query()
            ->where('company_id', $company->id)
            ->where('email', $email)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $pan = null;
        foreach ($roles as $role) {
            if (isset($role['attributes']['pan'])) {
                $pan = $role['attributes']['pan'];
                break;
            }
        }

        return $parties->create(
            actor: $owner,
            company: $company,
            branch: null,
            attributes: [
                'name' => $name,
                'contact_person' => 'Demo Contact',
                'contact_number' => '98'.str_pad(substr((string) abs(crc32($fixtureKey)), 0, 8), 8, '0'),
                'email' => $email,
                'pan' => $pan,
                'state' => in_array($city, ['Ahmedabad', 'Surat'], true) ? 'Gujarat' : 'Maharashtra',
                'city' => $city,
                'address' => 'Demo address for '.$name,
                'is_gst_applicable' => false,
            ],
            roles: $roles,
            remark: 'Workflow demo: create party',
        );
    }

    private function ensureVehicle(
        User $owner,
        Company $company,
        string $registration,
        VehicleOwnership $ownership,
        ?string $ownerPartyId,
        ?string $driverPartyId,
        ?string $tyreLayoutId = null,
    ): void {
        $existing = Vehicle::query()
            ->where('company_id', $company->id)
            ->where('registration_number', $registration)
            ->first();

        if ($existing !== null) {
            return;
        }

        $truckTypeId = OwnerCatalogueItem::query()
            ->where('owner_user_id', $owner->id)
            ->where('catalogue_type', OwnerCatalogueType::TruckType->value)
            ->where('name', 'Tata 407')
            ->value('id');

        app(VehicleService::class)->create($owner, $company, null, [
            'registration_number' => $registration,
            'ownership' => $ownership->value,
            'truck_type_id' => $truckTypeId,
            'owner_party_id' => $ownerPartyId,
            'primary_driver_party_id' => $driverPartyId,
            'tyre_layout_id' => $tyreLayoutId,
            'is_active' => true,
        ], 'Workflow demo: create vehicle');
    }

    private function ensureTyreLayout(User $owner, Company $company): OwnerTyreLayout
    {
        $existing = OwnerTyreLayout::query()
            ->where('owner_user_id', $owner->id)
            ->whereRaw('lower(name) = ?', ['6-wheel layout'])
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return app(TyreLayoutService::class)->create($owner, $company, [
            'name' => '6-Wheel Layout',
            'spare_tyre_count' => 1,
            'axles' => [
                ['sequence' => 1, 'configuration' => 'single'],
                ['sequence' => 2, 'configuration' => 'dual'],
                ['sequence' => 3, 'configuration' => 'dual'],
            ],
            'remark' => 'Workflow demo tyre layout',
        ]);
    }

    private function ensureStation(User $owner, string $name, string $stateName, string $cityName): void
    {
        $existing = Station::query()
            ->where('owner_user_id', $owner->id)
            ->where('name', $name)
            ->first();

        if ($existing !== null) {
            return;
        }

        $geography = app(GeographyLookupService::class);
        $stateId = $geography->findActiveStateIdByName($stateName);
        $cityId = $stateId !== null ? $geography->findActiveCityIdByName($stateId, $cityName) : null;
        if ($stateId === null || $cityId === null) {
            throw new RuntimeException("Workflow demo station geography {$cityName}, {$stateName} is missing.");
        }

        $resolved = $geography->resolveAddressFields($stateId, $cityId);
        Station::query()->create([
            'id' => (string) Str::uuid(),
            'owner_user_id' => $owner->id,
            'name' => $name,
            'state_id' => $resolved['state_id'],
            'state' => $resolved['state'],
            'city_id' => $resolved['city_id'],
            'city' => $resolved['city'],
            'is_active' => true,
        ]);
    }

    private function ensureCatalogue(User $owner, OwnerCatalogueType $type, string $name, ?string $hsnCode = null): void
    {
        $item = OwnerCatalogueItem::query()->firstOrCreate(
            [
                'owner_user_id' => $owner->id,
                'catalogue_type' => $type->value,
                'name' => $name,
            ],
            [
                'id' => (string) Str::uuid(),
                'code' => $type->usesCode() ? strtoupper(Str::slug($name, '_')) : null,
                'hsn_code' => $type === OwnerCatalogueType::GoodsType ? $hsnCode : null,
                'attributes' => [],
                'is_active' => true,
                'sort_order' => 10,
            ],
        );

        if ($type === OwnerCatalogueType::GoodsType && $hsnCode !== null && ! filled($item->hsn_code)) {
            $item->forceFill(['hsn_code' => $hsnCode])->save();
        }
    }
}
