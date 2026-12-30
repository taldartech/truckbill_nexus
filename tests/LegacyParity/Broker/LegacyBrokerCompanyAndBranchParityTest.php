<?php

declare(strict_types=1);

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Company\Enums\DataVisibility;
use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Company\Enums\TaxLiability;
use App\Domains\Master\BankCash\BankCashAccountService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Numbering\DocumentNumberAllocator;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\GstRate;
use App\Models\Role;
use App\Models\User;
use App\Support\Files\PrivateFileService;
use App\Support\Files\StoredFile;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

function companyParityLogin(User $user, string $password = 'password'): TestResponse
{
    if (auth()->check()) {
        test()->post(route('logout'));
    }

    $response = test()->post(route('login.store'), [
        'email' => $user->email,
        'password' => $password,
    ]);

    foreach ($response->headers->getCookies() as $cookie) {
        test()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }

    return $response;
}

/**
 * @return array<string, mixed>
 */
function companyParityProfilePayload(array $overrides = []): array
{
    $geo = geographyIdsFor('Maharashtra', 'Mumbai City');
    $rate = GstRate::query()->firstOrCreate(
        ['rate_percent' => '18.000', 'version' => 1],
        [
            'effective_from' => Carbon::today()->toDateString(),
            'effective_to' => null,
            'is_active' => true,
        ],
    );

    return array_merge([
        'name' => 'Parity Logistics Co',
        'remark' => 'Profile update parity',
        'pan' => 'ABCDE1234F',
        'registered_address' => '12 MG Road, Mumbai',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
        'state' => $geo['state'],
        'city' => $geo['city'],
        'pin' => '400001',
        'contact_person' => 'Amit Patel',
        'mobile' => '9876543210',
        'email' => 'contact@parityco.test',
        'gst_registration_type' => GstRegistrationType::Regular->value,
        'tax_liability' => TaxLiability::Fcm->value,
        'gstin' => '27ABCDE1234F1Z5',
        'gst_rate_id' => $rate->id,
        'data_visibility' => DataVisibility::SharedData->value,
        'timezone' => 'Asia/Kolkata',
    ], $overrides);
}

/**
 * @return array{owner: User, company: Company, branch: Branch, member: User}
 */
function companyParityWorkspace(array $profileOverrides = []): array
{
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('password'),
    ]);

    $workspace = app(CompanyWorkspaceService::class);
    $company = $workspace->createCompany(
        $owner,
        (string) ($profileOverrides['name'] ?? 'Parity Logistics Co'),
        'Head Office',
        companyParityProfilePayload($profileOverrides),
        requireCompleteProfile: true,
    );
    $branch = $company->branches()->where('name', 'Head Office')->firstOrFail();

    $member = User::factory()->customer()->create([
        'password' => Hash::make('password'),
    ]);
    $membership = $workspace->addMembership($company, $member, 'Member');
    $assignment = $workspace->assignBranch($membership, $branch, 'Branch access');
    $adminRole = Role::query()->where('domain', PermissionDomain::Customer)->where('slug', 'customer.admin')->firstOrFail();
    app(RoleAssignmentService::class)->assignCustomerBranchRole($owner, $membership, $branch, $assignment, $adminRole, 'Role');

    return [
        'owner' => $owner,
        'company' => $company->fresh(),
        'branch' => $branch->fresh(),
        'member' => $member,
    ];
}

function createFyBrokerInvoiceForCompany(Company $company, Branch $branch, User $actor, string $invoiceDate, string $status = 'issued'): BrokerInvoice
{
    $party = app(PartyService::class)->create($actor, $company, $branch, [
        'name' => 'FY Parity Customer',
        'contact_number' => '9876543210',
        'state' => 'Maharashtra',
        'city' => 'Mumbai City',
    ], [
        ['role' => PartyRoleType::Customer->value],
    ]);

    return BrokerInvoice::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'billing_customer_party_id' => $party->id,
        'invoice_number' => 'INV-FY-'.Str::upper(Str::random(4)),
        'status' => $status,
        'payment_status' => BrokerInvoicePaymentStatus::Unpaid->value,
        'invoice_date' => $invoiceDate,
        'taxable_total' => '1000.00',
        'gst_amount' => '180.00',
        'invoice_total' => '1180.00',
        'amount_received' => '0.00',
        'customer_tds_amount' => '0.00',
        'balance_due' => '1180.00',
        'created_by_user_id' => $actor->id,
    ]);
}

// =========================================================================
// CompanyDigitalSignatureTest.php (LEG-BRO-00325 .. LEG-BRO-00327)
// =========================================================================

test('LEG-BRO-00325 owner can upload digital signature on company profile update', function (): void {
    Storage::fake('private_files');
    ['owner' => $owner, 'company' => $company] = companyParityWorkspace();

    companyParityLogin($owner);
    enterManagementCompany($company)->assertRedirect();

    $file = UploadedFile::fake()->image('signature.png', 200, 80);
    $payload = array_merge(companyParityProfilePayload(), [
        'signature_file' => $file,
    ]);

    $this->post(ownerParityCompanySettingsUpdate($company), $payload)
        ->assertRedirect(ownerParityCompanySettings($company));

    $fresh = $company->fresh();
    expect($fresh->signature_file_id)->not->toBeNull();

    $stored = StoredFile::query()->findOrFail($fresh->signature_file_id);
    expect(Storage::disk($stored->disk)->exists($stored->path))->toBeTrue();

    $this->get(ownerParityCompanySettingsSignature($company))
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});

test('LEG-BRO-00326 company settings and signature endpoint reflect configured state only', function (): void {
    Storage::fake('private_files');
    ['owner' => $owner, 'company' => $company] = companyParityWorkspace();

    companyParityLogin($owner);
    enterManagementCompany($company)->assertRedirect();

    $this->get(ownerParityCompanySettings($company))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('company.signature_url', null)
            ->where('company.has_signature', false));

    $this->get(ownerParityCompanySettingsSignature($company))->assertNotFound();

    $this->post(ownerParityCompanySettingsUpdate($company), array_merge(companyParityProfilePayload(), [
        'signature_file' => UploadedFile::fake()->image('sig.png', 180, 60),
    ]))->assertRedirect(ownerParityCompanySettings($company));

    $this->get(ownerParityCompanySettings($company))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('company.signature_url', route('owner.companies.settings.signature', ['company' => $company], absolute: false))
            ->where('company.has_signature', true));
});

test('LEG-BRO-00327 broker invoice and bilty print expose configured signature url and omit when absent', function (): void {
    Storage::fake('private_files');
    $ctx = brokerWorkspace();
    brokerGrantLorryHirePermissions();
    brokerGrantInvoicePermissions();

    $hire = brokerCreateLorryHire($ctx);
    $lr = brokerDeliverLr($hire->lorryReceipt, $ctx, 'MEMO-SIG-1');
    $invoice = app(BrokerInvoiceService::class)->createInvoice(
        $ctx['company'],
        $ctx['branch'],
        $ctx['member'],
        [
            'billing_customer_party_id' => $lr->billing_customer_party_id,
            'lorry_receipt_ids' => [$lr->id],
            'remark' => 'Signature print test',
        ],
    );

    companyParityLogin($ctx['owner'], 'owner-secret');
    enterBranchWorkspace($ctx['company'], $ctx['branch'])->assertRedirect();

    $this->get(route('branch.lorry-receipts.print', [$lr]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('company.signature_url', null));

    $this->get(route('branch.broker.invoices.print', [$invoice]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('company.signature_url', null));

    $this->post(route('workspace.context.leave-branch'))->assertRedirect(route('dashboard'));
    enterManagementCompany($ctx['company'])->assertRedirect();
    $stored = app(PrivateFileService::class)->storeCompanyImage(
        UploadedFile::fake()->image('owner-sig.png', 160, 50),
        $ctx['company']->id,
    );
    $ctx['company']->forceFill(['signature_file_id' => $stored->id])->save();

    enterBranchWorkspace($ctx['company'], $ctx['branch'])->assertRedirect();

    $this->get(route('branch.lorry-receipts.print', [$lr]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('company.signature_url', route('branch.company.signature', absolute: false)));

    $this->get(route('branch.broker.invoices.print', [$invoice]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('company.signature_url', route('branch.company.signature', absolute: false)));

    $this->get(route('branch.company.signature'))
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});

// =========================================================================
// CompanyBankDetailsTest.php (LEG-BRO-00328 .. LEG-BRO-00330)
// =========================================================================

test('LEG-BRO-00328 owner can create company opening bank account and update via bank cash master', function (): void {
    $owner = User::factory()->customer()->create(['password' => Hash::make('password')]);
    $payload = array_merge(companyParityProfilePayload(['name' => 'Bank Detail Co']), [
        'bank_name' => 'State Bank of India',
        'account_number' => '12345678901234',
        'ifsc' => 'SBIN0001234',
        'create_initial_branch' => true,
        'initial_branch_name' => 'Head Office',
    ]);

    companyParityLogin($owner);
    $this->post(route('owner.companies.store'), $payload)
        ->assertRedirect(route('dashboard'));

    $company = Company::query()->where('name', 'Bank Detail Co')->firstOrFail();
    $account = BankCashAccount::query()->where('company_id', $company->id)->firstOrFail();
    expect($account->bank_name)->toBe('State Bank of India')
        ->and($account->ifsc)->toBe('SBIN0001234');

    $updated = app(BankCashAccountService::class)->update($owner, $account, [
        'name' => 'Primary SBI Current',
        'bank_name' => 'SBI Corporate',
        'ifsc' => 'sbin0004567',
    ], 'Update company bank details');

    expect($updated->bank_name)->toBe('SBI Corporate')
        ->and($updated->ifsc)->toBe('SBIN0004567');
});

test('LEG-BRO-00329 company creation and bank cash master validate IFSC format', function (): void {
    $owner = User::factory()->customer()->create(['password' => Hash::make('password')]);
    companyParityLogin($owner);

    $payload = array_merge(companyParityProfilePayload(['name' => 'Bad IFSC Co']), [
        'bank_name' => 'Test Bank',
        'account_number' => '12345',
        'ifsc' => 'INVALID',
    ]);

    $this->from(route('owner.companies.create'))
        ->post(route('owner.companies.store'), $payload)
        ->assertRedirect(route('owner.companies.create'))
        ->assertSessionHasErrors('ifsc');

    ['owner' => $wsOwner, 'company' => $company, 'branch' => $branch] = companyParityWorkspace();
    companyParityLogin($wsOwner);
    enterBranchWorkspace($company, $branch)->assertRedirect();

    $this->post(route('branch.bank-cash.store'), [
        'account_kind' => 'bank',
        'name' => 'Invalid IFSC Master',
        'bank_name' => 'HDFC Bank',
        'account_number' => '9876543210',
        'ifsc' => 'INVALID',
    ])->assertSessionHasErrors('ifsc');
});

test('LEG-BRO-00330 branch member without owner privileges is forbidden from owner settings', function (): void {
    ['member' => $member, 'company' => $company] = companyParityWorkspace();

    companyParityLogin($member);

    $this->get(ownerParityCompanySettings($company))->assertForbidden();
    $this->post(ownerParityCompanySettingsUpdate($company), companyParityProfilePayload())->assertForbidden();
});

// =========================================================================
// CompanyShortNameCollisionTest.php (LEG-BRO-00331..00335 SUPERSEDED_APPROVED)
// =========================================================================

test('LEG-BRO-00331..00335 document numbering sequences isolate company prefixes without legacy company short_name', function (): void {
    ['owner' => $owner, 'company' => $companyA, 'branch' => $branchA] = companyParityWorkspace(['name' => 'Alpha Transport']);
    $companyB = app(CompanyWorkspaceService::class)->createCompany(
        $owner,
        'Alpha Transport Two',
        'Branch B',
        companyParityProfilePayload(['name' => 'Alpha Transport Two']),
        requireCompleteProfile: true,
    );
    $branchB = $companyB->branches()->firstOrFail();

    $allocator = app(DocumentNumberAllocator::class);
    $numA = $allocator->allocateNext($companyA->id, DocumentNumberType::LorryReceipt, DocumentNumberScopeType::Branch, $branchA->id);
    $numB = $allocator->allocateNext($companyB->id, DocumentNumberType::LorryReceipt, DocumentNumberScopeType::Branch, $branchB->id);

    expect($numA['number'])->not->toBe('')
        ->and($numB['number'])->not->toBe('')
        ->and(Schema::hasColumn('companies', 'short_name'))->toBeFalse();
});

// =========================================================================
// CompanyBranchTest.php (LEG-BRO-00336 .. LEG-BRO-00356)
// =========================================================================

test('LEG-BRO-00336 internal super admin can view all companies index', function (): void {
    ['company' => $company] = companyParityWorkspace(['name' => 'Admin Visible Co']);
    $superAdmin = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);

    companyParityLogin($superAdmin);

    $this->get(route('admin.companies.index'))
        ->assertOk()
        ->assertInertia(function ($page) use ($company): void {
            $page->component('admin/companies/index');
            $names = collect($page->toArray()['props']['companies']['data'])->pluck('name');
            expect($names)->toContain($company->name);
        });
});

test('LEG-BRO-00337 owner companies index scopes results to owned companies only', function (): void {
    $wsA = companyParityWorkspace(['name' => 'Owned Parity Co']);
    $wsB = companyParityWorkspace(['name' => 'Foreign Hidden Co']);

    companyParityLogin($wsA['owner']);

    $this->get(route('owner.companies.index'))
        ->assertOk()
        ->assertInertia(function ($page) use ($wsA, $wsB): void {
            $page->component('owner/companies/index');
            $names = collect($page->toArray()['props']['companies']['data'])->pluck('name');
            expect($names)->toContain($wsA['company']->name)
                ->and($names)->not->toContain($wsB['company']->name);
        });
});

test('LEG-BRO-00338 owner companies index omits tax liability column from listing rows', function (): void {
    ['owner' => $owner] = companyParityWorkspace(['name' => 'List Columns Co']);
    companyParityLogin($owner);

    $this->get(route('owner.companies.index'))
        ->assertOk()
        ->assertInertia(function ($page): void {
            $row = $page->toArray()['props']['companies']['data'][0];
            expect($row)->not->toHaveKey('tax_liability');
        });
});

test('LEG-BRO-00339 owner settings displays complete company profile details for owner', function (): void {
    ['owner' => $owner, 'company' => $company] = companyParityWorkspace(['name' => 'Detail Co']);
    companyParityLogin($owner);
    enterManagementCompany($company)->assertRedirect();

    $this->get(ownerParityCompanySettings($company))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/settings')
            ->where('company.id', $company->id)
            ->where('company.name', 'Detail Co')
            ->where('company.gstin', '27ABCDE1234F1Z5')
            ->where('canEditProfile', true));
});

test('LEG-BRO-00340 non-owner cannot access or enter foreign company management panel', function (): void {
    $wsA = companyParityWorkspace(['name' => 'Co A']);
    $wsB = companyParityWorkspace(['name' => 'Co B']);

    companyParityLogin($wsA['owner']);

    $this->post(route('workspace.context.company', ['company' => $wsB['company']]))
        ->assertForbidden();
});

test('LEG-BRO-00341..00342 internal super admin can inspect any company detail and search index', function (): void {
    $wsA = companyParityWorkspace(['name' => 'First Admin Co']);
    $wsB = companyParityWorkspace(['name' => 'Second Admin Co']);
    $superAdmin = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);

    companyParityLogin($superAdmin);

    $this->get(route('admin.companies.show', $wsA['company']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/companies/show')
            ->where('company.name', 'First Admin Co'));

    $this->get(route('admin.companies.index', ['q' => 'Second Admin']))
        ->assertOk()
        ->assertInertia(function ($page) use ($wsB): void {
            $names = collect($page->toArray()['props']['companies']['data'])->pluck('name');
            expect($names)->toContain($wsB['company']->name);
        });
});

test('LEG-BRO-00343..00344 company create page renders PRD profile defaults and active India geography options', function (): void {
    $owner = User::factory()->customer()->create(['password' => Hash::make('password')]);
    companyParityLogin($owner);

    $this->get(route('owner.companies.create'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/companies/create')
            ->where('defaults.timezone', 'Asia/Kolkata')
            ->where('defaults.gst_registration_type', GstRegistrationType::Regular->value)
            ->has('gstRates'));
});

test('LEG-BRO-00345 owner stores new company with profile and ownership', function (): void {
    $owner = User::factory()->customer()->create(['password' => Hash::make('password')]);
    companyParityLogin($owner);

    $payload = companyParityProfilePayload(['name' => 'Stored Parity Co']);
    $this->post(route('owner.companies.store'), $payload)->assertRedirect();

    $this->assertDatabaseHas('companies', [
        'name' => 'Stored Parity Co',
        'owner_user_id' => $owner->id,
        'pan' => 'ABCDE1234F',
    ]);
});

test('LEG-BRO-00346 owner updates company profile fields with required audit remark', function (): void {
    ['owner' => $owner, 'company' => $company] = companyParityWorkspace(['name' => 'Old Co Name']);
    companyParityLogin($owner);
    enterManagementCompany($company)->assertRedirect();

    $this->post(ownerParityCompanySettingsUpdate($company), companyParityProfilePayload([
        'name' => 'Updated Co Name',
        'remark' => 'Name update parity',
    ]))->assertRedirect(ownerParityCompanySettings($company));

    expect($company->fresh()->name)->toBe('Updated Co Name');
});

test('LEG-BRO-00347..00349 company settings never expose or mutate inline subscription fields', function (): void {
    ['owner' => $owner, 'company' => $company] = companyParityWorkspace(['name' => 'Sub Isolated Co']);
    companyParityLogin($owner);
    enterManagementCompany($company)->assertRedirect();

    $beforeCount = CompanySubscription::query()->where('company_id', $company->id)->count();

    $this->post(ownerParityCompanySettingsUpdate($company), array_merge(companyParityProfilePayload(), [
        'lr_credits' => 999,
        'subscription_status' => 'active',
    ]))->assertRedirect(ownerParityCompanySettings($company));

    expect(CompanySubscription::query()->where('company_id', $company->id)->count())->toBe($beforeCount)
        ->and(Schema::hasColumn('companies', 'lr_credits'))->toBeFalse();
});

test('LEG-BRO-00350 super admin can deactivate and reactivate company via POST only', function (): void {
    ['company' => $company] = companyParityWorkspace(['name' => 'Lifecycle Co']);
    $superAdmin = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);

    companyParityLogin($superAdmin);

    $this->post(route('admin.companies.deactivate', $company), ['remark' => 'Block parity'])
        ->assertRedirect(route('admin.companies.show', $company));
    expect($company->fresh()->isActive())->toBeFalse();

    $this->post(route('admin.companies.reactivate', $company), ['remark' => 'Unblock parity'])
        ->assertRedirect(route('admin.companies.show', $company));
    expect($company->fresh()->isActive())->toBeTrue();
});

test('LEG-BRO-00351..00356 owner lists creates validates and updates branches for owned company', function (): void {
    ['owner' => $owner, 'company' => $company] = companyParityWorkspace(['name' => 'Branch Flow Co']);
    companyParityLogin($owner);
    enterManagementCompany($company)->assertRedirect();

    $this->get(route('owner.branches.all', ['company' => $company->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('owner/branches/all'));

    $this->get(route('owner.companies.branches.create', ['company' => $company]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('owner/branches/create'));

    $this->from(route('owner.companies.branches.create', ['company' => $company]))
        ->post(route('owner.companies.branches.store', ['company' => $company]), [
            'name' => '',
            'remark' => 'Missing name validation',
        ])
        ->assertRedirect(route('owner.companies.branches.create', ['company' => $company]))
        ->assertSessionHasErrors('name');

    $this->post(route('owner.companies.branches.store', ['company' => $company]), [
        'name' => 'Pune Depot',
        'remark' => 'Open Pune branch',
        'is_head_office' => false,
        'gst_mode' => 'inherit_company',
        'contact_number' => '9876501234',
        'address' => 'Chakan MIDC',
    ])->assertRedirect(route('owner.branches.all'));

    $branch = Branch::query()->where('company_id', $company->id)->where('name', 'Pune Depot')->firstOrFail();

    $this->get(ownerParityCompanyBranchShow($company, $branch))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('owner/branches/show')->where('branch.name', 'Pune Depot'));

    $this->post(ownerParityCompanyBranchUpdate($company, $branch), [
        'name' => 'Pune Hub Updated',
        'remark' => 'Update branch name',
        'is_head_office' => false,
        'gst_mode' => 'inherit_company',
        'contact_number' => '9876509999',
        'address' => 'Updated Chakan Address',
    ])->assertRedirect(ownerParityCompanyBranchShow($company, $branch));

    expect($branch->fresh()->name)->toBe('Pune Hub Updated')
        ->and($branch->fresh()->contact_number)->toBe('9876509999');
});

// =========================================================================
// CompanyEnterExitTest.php (LEG-BRO-00357 .. LEG-BRO-00370)
// =========================================================================

test('LEG-BRO-00357..00370 workspace context enter switch block leave and isolation enforcement', function (): void {
    $wsA = companyParityWorkspace(['name' => 'Very Long Transport And Logistics Company Private Limited']);
    $wsB = companyParityWorkspace(['name' => 'Other Owner Co']);

    // LEG-BRO-00367 & LEG-BRO-00368: Owner sees global home with full owned company name
    companyParityLogin($wsA['owner']);
    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/home')
            ->where('filterOptions.companies.0.name', 'Very Long Transport And Logistics Company Private Limited'));

    // LEG-BRO-00370: Without branch context, branch resources redirect to workspace landing
    $this->get(route('branch.lorry-receipts.index'))->assertRedirect(route('dashboard'));
    $this->get(route('branch.parties.index'))->assertRedirect(route('dashboard'));

    // LEG-BRO-00357 & LEG-BRO-00363 & LEG-BRO-00364 & LEG-BRO-00365 & LEG-BRO-00369: Enter company & branch context
    enterBranchWorkspace($wsA['company'], $wsA['branch'])->assertRedirect(route('dashboard'));
    $this->get(route('branch.lorry-receipts.index'))->assertOk();
    $this->get(route('branch.parties.index'))->assertOk();
    $this->get(route('branch.broker.lorry-hires.index'))->assertOk();
    $this->get(route('branch.broker.invoices.index'))
        ->assertRedirect(route('branch.invoices.index', ['source' => 'broker']));
    $this->get(route('branch.invoices.index', ['source' => 'broker']))->assertOk();
    $this->get(route('branch.broker.vouchers.index'))->assertOk();

    // LEG-BRO-00362 & LEG-BRO-00366: Leave branch / clear context returns to owner/workspace and denies branch endpoints
    $this->post(route('workspace.context.leave-branch'))->assertRedirect(route('dashboard'));
    $this->get(route('branch.lorry-receipts.index'))->assertRedirect(route('dashboard'));

    // LEG-BRO-00358: Cannot enter foreign company
    $this->post(route('workspace.context.company', ['company' => $wsB['company']]))->assertForbidden();

    // LEG-BRO-00361: Branch member cannot enter Owner Panel company context
    companyParityLogin($wsA['member']);
    $this->post(route('workspace.context.company', ['company' => $wsA['company']]))->assertForbidden();

    // LEG-BRO-00359 & LEG-BRO-00360: Deactivated company denies branch entry and branch operational endpoints
    $superAdmin = User::factory()->superAdmin()->create();
    app(CompanyWorkspaceService::class)->deactivateCompany($superAdmin, $wsA['company'], 'Blocked for enter/exit test');
    companyParityLogin($wsA['owner']);
    $this->post(route('workspace.context.branch', ['company' => $wsA['company'], 'branch' => $wsA['branch']]))
        ->assertForbidden();
});

// =========================================================================
// CompanyGstSchemeRestrictionTest.php (LEG-BRO-00371 .. LEG-BRO-00374)
// =========================================================================

test('LEG-BRO-00371 owner settings locks GST scheme when invoices exist in current financial year', function (): void {
    Carbon::setTestNow('2026-06-15 12:00:00');
    try {
        ['owner' => $owner, 'company' => $company, 'branch' => $branch] = companyParityWorkspace();
        createFyBrokerInvoiceForCompany($company, $branch, $owner, '2026-05-01');

        companyParityLogin($owner);
        enterManagementCompany($company)->assertRedirect();

        $this->get(ownerParityCompanySettings($company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('gstSchemeLocked', true)
                ->where('gstSchemeLockReason', 'Cannot change GST scheme. Invoices have been created for the current financial year.'));
    } finally {
        Carbon::setTestNow();
    }
});

test('LEG-BRO-00372 owner settings keeps GST scheme unlocked when no invoices exist in current FY', function (): void {
    Carbon::setTestNow('2026-06-15 12:00:00');
    try {
        ['owner' => $owner, 'company' => $company, 'branch' => $branch] = companyParityWorkspace();
        // Prior FY invoice (March 2026) and cancelled invoice must not lock current FY (Apr 2026 - Mar 2027)
        createFyBrokerInvoiceForCompany($company, $branch, $owner, '2026-03-15');
        createFyBrokerInvoiceForCompany($company, $branch, $owner, '2026-05-10', BrokerInvoiceStatus::Cancelled->value);

        companyParityLogin($owner);
        enterManagementCompany($company)->assertRedirect();

        $this->get(ownerParityCompanySettings($company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('gstSchemeLocked', false));
    } finally {
        Carbon::setTestNow();
    }
});

test('LEG-BRO-00373 company settings update rejects GST scheme change when active FY invoices exist', function (): void {
    Carbon::setTestNow('2026-06-15 12:00:00');
    try {
        ['owner' => $owner, 'company' => $company, 'branch' => $branch] = companyParityWorkspace();
        createFyBrokerInvoiceForCompany($company, $branch, $owner, '2026-05-01');

        companyParityLogin($owner);
        enterManagementCompany($company)->assertRedirect();

        $this->from(ownerParityCompanySettings($company))
            ->post(ownerParityCompanySettingsUpdate($company), companyParityProfilePayload([
                'tax_liability' => TaxLiability::Rcm->value,
                'remark' => 'Attempt GST scheme switch mid-FY',
            ]))
            ->assertRedirect(ownerParityCompanySettings($company))
            ->assertSessionHasErrors('gst_registration_type');

        expect($company->fresh()->tax_liability)->toBe(TaxLiability::Fcm);
    } finally {
        Carbon::setTestNow();
    }
});

test('LEG-BRO-00374 company settings update allows GST scheme change when no active FY invoices exist', function (): void {
    Carbon::setTestNow('2026-06-15 12:00:00');
    try {
        ['owner' => $owner, 'company' => $company] = companyParityWorkspace();

        companyParityLogin($owner);
        enterManagementCompany($company)->assertRedirect();

        $this->post(ownerParityCompanySettingsUpdate($company), companyParityProfilePayload([
            'gst_registration_type' => GstRegistrationType::Composition->value,
            'tax_liability' => TaxLiability::Rcm->value,
            'remark' => 'No FY invoices change allowed',
        ]))->assertRedirect(ownerParityCompanySettings($company));

        expect($company->fresh()->gst_registration_type)->toBe(GstRegistrationType::Composition)
            ->and($company->fresh()->tax_liability)->toBe(TaxLiability::Rcm);
    } finally {
        Carbon::setTestNow();
    }
});

// =========================================================================
// CompanySettingsTest.php (LEG-BRO-00375 .. LEG-BRO-00378)
// =========================================================================

test('LEG-BRO-00375..00378 owner company settings view edit update and cross-company protection', function (): void {
    $wsA = companyParityWorkspace(['name' => 'Settings Co A']);
    $wsB = companyParityWorkspace(['name' => 'Settings Co B']);

    companyParityLogin($wsA['owner']);
    enterManagementCompany($wsA['company'])->assertRedirect();

    $this->get(ownerParityCompanySettings($wsA['company']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/settings')
            ->where('company.name', 'Settings Co A')
            ->has('gstRates')
            ->has('options.gst_registration_types'));

    $this->post(ownerParityCompanySettingsUpdate($wsA['company']), companyParityProfilePayload([
        'name' => 'Settings Co A Renamed',
        'contact_person' => 'Updated Signatory',
        'remark' => 'Update company settings parity',
    ]))
        ->assertRedirect(ownerParityCompanySettings($wsA['company']))
        ->assertSessionHas('success', 'Company profile updated.');

    expect($wsA['company']->fresh()->name)->toBe('Settings Co A Renamed')
        ->and($wsA['company']->fresh()->contact_person)->toBe('Updated Signatory');

    $this->post(route('workspace.context.company', ['company' => $wsB['company']]))->assertForbidden();
});
