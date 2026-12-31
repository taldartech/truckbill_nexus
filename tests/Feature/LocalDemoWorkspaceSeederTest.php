<?php

use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucher;
use App\Models\BankCashAccount;
use App\Models\BrokerInvoice;
use App\Models\CommunicationDeliveryRequest;
use App\Models\Company;
use App\Models\Enquiry;
use App\Models\EnquiryExternalReference;
use App\Models\LinkedBiltyGroup;
use App\Models\LinkedBiltyGroupMember;
use App\Models\LinkedBiltyGroupPaymentIdempotency;
use App\Models\LorryHire;
use App\Models\LorryHireCustomAmount;
use App\Models\LorryHireRevision;
use App\Models\LorryReceipt;
use App\Models\Party;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\TransporterBookBalanceEntry;
use App\Models\TransporterVoucher;
use App\Models\Trip;
use App\Models\TripTollTransaction;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleFastag;
use App\Models\WhatsAppCompanySetting;
use App\Support\Database\SoftDeleteUniqueIndex;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\LocalDemoWorkspaceSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    TenantContextHolder::clear();
    Mail::fake();
    Http::fake();
});

afterEach(function () {
    TenantContextHolder::clear();
    config([
        'local_demo.password' => null,
        'local_demo.profile' => 'standard',
    ]);
});

function demoPassword(): string
{
    return 'demo-test-password-not-for-production';
}

function runLocalDemoSeeder(string $profile = 'small'): void
{
    config([
        'local_demo.password' => demoPassword(),
        'local_demo.profile' => $profile,
    ]);

    (new LocalDemoWorkspaceSeeder)->run();
}

test('local demo seeder refuses production environment', function () {
    App::detectEnvironment(fn () => 'production');

    config([
        'local_demo.password' => demoPassword(),
        'local_demo.profile' => 'small',
    ]);

    expect(fn () => (new LocalDemoWorkspaceSeeder)->run())
        ->toThrow(RuntimeException::class, 'refused');
})->after(function () {
    App::detectEnvironment(fn () => 'testing');
});

test('local demo seeder requires password env', function () {
    config([
        'local_demo.password' => '',
        'local_demo.profile' => 'small',
    ]);

    expect(fn () => (new LocalDemoWorkspaceSeeder)->run())
        ->toThrow(RuntimeException::class, 'LOCAL_DEMO_PASSWORD');
});

test('local demo seeder creates isolated companies roles masters and enquiries idempotently', function () {
    runLocalDemoSeeder('small');

    $ownerA = User::query()->where('email', LocalDemoWorkspaceSeeder::OWNER_A_EMAIL)->firstOrFail();
    $ownerB = User::query()->where('email', LocalDemoWorkspaceSeeder::OWNER_B_EMAIL)->firstOrFail();
    $companyA = Company::query()->where('owner_user_id', $ownerA->id)->where('name', LocalDemoWorkspaceSeeder::COMPANY_A_NAME)->firstOrFail();
    $companyB = Company::query()->where('owner_user_id', $ownerB->id)->where('name', LocalDemoWorkspaceSeeder::COMPANY_B_NAME)->firstOrFail();

    $companyC = Company::query()->where('owner_user_id', $ownerA->id)->where('name', LocalDemoWorkspaceSeeder::COMPANY_C_NAME)->firstOrFail();
    $companyD = Company::query()->where('owner_user_id', $ownerA->id)->where('name', LocalDemoWorkspaceSeeder::COMPANY_D_NAME)->firstOrFail();
    $ownerBroker = User::query()->where('email', LocalDemoWorkspaceSeeder::OWNER_BROKER_EMAIL)->firstOrFail();
    $companyBroker = Company::query()->where('owner_user_id', $ownerBroker->id)->where('name', LocalDemoWorkspaceSeeder::COMPANY_BROKER_NAME)->firstOrFail();

    expect($companyA->id)->not->toBe($companyB->id)
        ->and($companyBroker->id)->not->toBe($companyA->id)
        ->and($companyA->branches()->whereNull('deactivated_at')->count())->toBeGreaterThanOrEqual(2)
        ->and($companyB->branches()->whereNull('deactivated_at')->count())->toBeGreaterThanOrEqual(2)
        ->and($companyC->branches()->whereNull('deactivated_at')->count())->toBe(1)
        ->and($companyD->deactivated_at)->not->toBeNull()
        ->and($companyBroker->branches()->whereNull('deactivated_at')->count())->toBe(1)
        ->and(Company::query()->where('owner_user_id', $ownerA->id)->count())->toBeGreaterThanOrEqual(3);

    expect(User::query()->where('email', LocalDemoWorkspaceSeeder::MANAGER_A_EMAIL)->exists())->toBeTrue()
        ->and(User::query()->where('email', LocalDemoWorkspaceSeeder::NO_ACCESS_EMAIL)->exists())->toBeTrue();

    expect(Hash::check(demoPassword(), $ownerA->password))->toBeTrue();

    $login = $this->post(route('login.store'), [
        'email' => LocalDemoWorkspaceSeeder::OWNER_A_EMAIL,
        'password' => demoPassword(),
    ]);
    $login->assertRedirect();

    $partyAIds = Party::query()->where('company_id', $companyA->id)->pluck('id');
    $partyBIds = Party::query()->where('company_id', $companyB->id)->pluck('id');
    expect($partyAIds->intersect($partyBIds)->isEmpty())->toBeTrue();

    $enquiriesA = Enquiry::query()->where('company_id', $companyA->id)->whereNull('deleted_at')->get();
    $enquiriesB = Enquiry::query()->where('company_id', $companyB->id)->whereNull('deleted_at')->get();

    expect($enquiriesA)->not->toBeEmpty()
        ->and($enquiriesB)->not->toBeEmpty()
        ->and($enquiriesA->pluck('enquiry_number')->unique()->count())->toBe($enquiriesA->count())
        ->and($enquiriesA->every(fn (Enquiry $e) => $e->goodsRows()->whereNull('deleted_at')->count() >= 1))->toBeTrue()
        ->and($enquiriesA->contains(fn (Enquiry $e) => $e->source->value === 'website'))->toBeTrue()
        ->and($enquiriesA->contains(fn (Enquiry $e) => $e->branch_id !== null && $e->source->value === 'website'))->toBeTrue()
        ->and($enquiriesA->contains(fn (Enquiry $e) => $e->status->value === 'converted'))->toBeTrue();

    $converted = $enquiriesA->first(fn (Enquiry $e) => $e->status->value === 'converted');
    expect($converted)->not->toBeNull()
        ->and($converted?->instructions)->toContain('demo-cdf-convert:'.$companyA->id)
        ->and($converted?->conversion)->not->toBeNull()
        ->and($converted?->conversion?->lorryReceiptLinks()->count())->toBeGreaterThanOrEqual(1);

    expect(EnquiryExternalReference::query()->where('company_id', $companyA->id)->count())->toBeGreaterThanOrEqual(1);

    expect(LorryHire::query()->where('company_id', $companyA->id)->whereNull('deleted_at')->count())
        ->toBeGreaterThanOrEqual(2)
        ->and(TransporterVoucher::query()->where('company_id', $companyA->id)->whereNull('deleted_at')->count())
        ->toBeGreaterThanOrEqual(2)
        ->and(BrokerInvoice::query()->where('company_id', $companyA->id)->whereNull('deleted_at')->count())
        ->toBeGreaterThanOrEqual(1)
        ->and(LinkedBiltyGroup::query()->where('company_id', $companyA->id)->whereNull('deleted_at')->count())
        ->toBeGreaterThanOrEqual(1)
        ->and(LorryHireCustomAmount::query()->where('company_id', $companyA->id)->where('amount', '1500.00')->exists())
        ->toBeTrue()
        ->and(LorryHireRevision::query()->where('company_id', $companyA->id)->exists())
        ->toBeTrue();

    $roundTripLead = LorryReceipt::query()
        ->where('company_id', $companyA->id)
        ->where('external_gr_number', 'demo-ownfleet:'.$companyA->id.':round-trip-pending')
        ->whereNull('deleted_at')
        ->firstOrFail();
    $roundTripBilties = LorryReceipt::query()
        ->where('trip_id', $roundTripLead->trip_id)
        ->whereNull('deleted_at')
        ->with('billingCustomer')
        ->orderBy('trip_sequence_no')
        ->get();
    expect($roundTripBilties->pluck('billingCustomer.name')->all())->toBe(['Alpha Retail Customer', 'Alpha Return Customer']);

    $managerRole = Role::query()->where('slug', LocalDemoWorkspaceSeeder::ROLE_MANAGER)->firstOrFail();
    $codes = RolePermission::query()
        ->where('role_id', $managerRole->id)
        ->whereNull('deactivated_at')
        ->with('permission')
        ->get()
        ->pluck('permission.code');

    expect($codes)->toContain('enquiry.view', 'enquiry.create', 'enquiry.edit')
        ->and($codes)->not->toContain('enquiry.delete', 'lr.number.adjust');

    $defaultAdmin = Role::query()->where('slug', 'customer.admin')->firstOrFail();
    $adminEnquiryGrants = RolePermission::query()
        ->where('role_id', $defaultAdmin->id)
        ->whereNull('deactivated_at')
        ->whereHas('permission', fn ($q) => $q->where('code', 'enquiry.create'))
        ->count();
    expect($adminEnquiryGrants)->toBe(1);

    $companyACount = Company::query()->where('name', LocalDemoWorkspaceSeeder::COMPANY_A_NAME)->count();
    $companyBrokerCount = Company::query()->where('name', LocalDemoWorkspaceSeeder::COMPANY_BROKER_NAME)->count();
    $brokerEntryCount = TransporterBookBalanceEntry::query()->where('company_id', $companyBroker->id)->count();
    $companyABookEntries = TransporterBookBalanceEntry::query()->where('company_id', $companyA->id)->get();
    $companyABookBalance = $companyABookEntries->reduce(
        fn (string $carry, TransporterBookBalanceEntry $entry): string => bcadd($carry, (string) $entry->amount, 2),
        '0.00',
    );
    $linkedGroupA = LinkedBiltyGroup::query()
        ->where('company_id', $companyA->id)
        ->whereNull('deleted_at')
        ->with(['members.lorryReceipt.lorryHire'])
        ->firstOrFail();
    $linkedVouchersA = TransporterVoucher::query()
        ->where('company_id', $companyA->id)
        ->where('linked_bilty_group_id', $linkedGroupA->id)
        ->whereNull('deleted_at')
        ->orderByDesc('amount')
        ->get();
    $accountingVoucherCountA = AccountingVoucher::query()->where('company_id', $companyA->id)->count();
    $enquiryACount = Enquiry::query()->where('company_id', $companyA->id)->whereNull('deleted_at')->count();
    $userACount = User::query()->where('email', LocalDemoWorkspaceSeeder::OWNER_A_EMAIL)->count();

    expect($linkedVouchersA)->toHaveCount(2)
        ->and($linkedVouchersA->pluck('amount')->all())->toBe(['310.00', '190.00'])
        ->and($linkedGroupA->members->pluck('share_amount')->sort()->values()->all())->toBe(['190.00', '310.00'])
        ->and($linkedGroupA->members->map(fn (LinkedBiltyGroupMember $m) => $m->lorryReceipt?->lorryHire?->paid_amount)->sort()->values()->all())
        ->toBe(['190.00', '310.00'])
        ->and($linkedGroupA->members->map(fn (LinkedBiltyGroupMember $m) => $m->lorryReceipt?->lorryHire?->outstanding_amount)->sort()->values()->all())
        ->toBe(['3610.00', '5890.00'])
        ->and($companyABookBalance)->toBe('9700.00')
        ->and($accountingVoucherCountA)->toBeGreaterThanOrEqual(1)
        ->and(AccountingPostingLink::query()->where('company_id', $companyA->id)->exists())->toBeTrue()
        ->and(AccountingPostingLink::query()->where('company_id', $companyA->id)->whereIn('source_id', $linkedVouchersA->pluck('id')->all())->count())->toBe(2)
        ->and(AccountingVoucher::query()->where('company_id', $companyBroker->id)->count())->toBe(0)
        ->and(app(CompanyCapabilityResolver::class)->resolve($companyBroker)['active_modules'])->toBe(['broker'])
        ->and($brokerEntryCount)->toBeGreaterThanOrEqual(2);

    runLocalDemoSeeder('small');

    expect(Company::query()->where('name', LocalDemoWorkspaceSeeder::COMPANY_A_NAME)->count())->toBe($companyACount)
        ->and(Company::query()->where('name', LocalDemoWorkspaceSeeder::COMPANY_BROKER_NAME)->count())->toBe($companyBrokerCount)
        ->and(TransporterBookBalanceEntry::query()->where('company_id', $companyBroker->id)->count())->toBe($brokerEntryCount)
        ->and(TransporterVoucher::query()->where('company_id', $companyA->id)->where('linked_bilty_group_id', $linkedGroupA->id)->whereNull('deleted_at')->count())->toBe(2)
        ->and(AccountingVoucher::query()->where('company_id', $companyA->id)->count())->toBe($accountingVoucherCountA)
        ->and(Enquiry::query()->where('company_id', $companyA->id)->whereNull('deleted_at')->count())->toBe($enquiryACount)
        ->and(User::query()->where('email', LocalDemoWorkspaceSeeder::OWNER_A_EMAIL)->count())->toBe($userACount)
        ->and(BankCashAccount::query()->where('company_id', $companyA->id)->where('name', 'Demo Operating Account')->count())->toBe(1)
        ->and(BankCashAccount::query()->where('company_id', $companyA->id)->where('name', 'Demo Broker Settlement Account')->count())->toBe(1)
        ->and(BankCashAccount::query()->where('name', 'like', 'Demo Operating Account demo-bank:%')->exists())->toBeFalse()
        ->and(BankCashAccount::query()->where('name', 'like', 'demo-bank:%')->exists())->toBeFalse()
        ->and(TripTollTransaction::query()->where('company_id', $companyA->id)->count())->toBe(2)
        ->and(VehicleFastag::query()->where('company_id', $companyA->id)->count())->toBe(1)
        ->and(CommunicationDeliveryRequest::query()->where('company_id', $companyA->id)->where('channel', 'whatsapp')->count())->toBe(3)
        ->and(WhatsAppCompanySetting::query()->where('company_id', $companyA->id)->sole()->alerts_enabled)->toBeFalse();

    Http::assertNothingSent();
    Mail::assertNothingSent();

    expect(LorryReceipt::query()->where('trip_id', $roundTripLead->trip_id)->whereNull('deleted_at')->count())->toBe(2);
});

test('local demo seeder upgrades existing workspace with unpaid linked bilty group via combined payment', function () {
    runLocalDemoSeeder('small');

    $companyA = Company::query()->where('name', LocalDemoWorkspaceSeeder::COMPANY_A_NAME)->firstOrFail();
    $linkedGroup = LinkedBiltyGroup::query()
        ->where('company_id', $companyA->id)
        ->whereNull('deleted_at')
        ->with('members.lorryReceipt.lorryHire')
        ->firstOrFail();

    TransporterVoucher::query()
        ->where('company_id', $companyA->id)
        ->where('linked_bilty_group_id', $linkedGroup->id)
        ->forceDelete();
    LinkedBiltyGroupPaymentIdempotency::query()
        ->where('company_id', $companyA->id)
        ->where('linked_bilty_group_id', $linkedGroup->id)
        ->delete();

    $vouchers = app(TransporterVoucherService::class);
    foreach ($linkedGroup->members as $member) {
        $member->forceFill(['share_amount' => '0.00'])->save();
        $hire = $member->lorryReceipt?->lorryHire;
        if ($hire !== null) {
            $vouchers->refreshHireBalances($hire);
        }
    }

    runLocalDemoSeeder('small');

    $upgradedVouchers = TransporterVoucher::query()
        ->where('company_id', $companyA->id)
        ->where('linked_bilty_group_id', $linkedGroup->id)
        ->whereNull('deleted_at')
        ->orderByDesc('amount')
        ->get();

    expect($upgradedVouchers)->toHaveCount(2)
        ->and($upgradedVouchers->pluck('amount')->all())->toBe(['310.00', '190.00'])
        ->and($linkedGroup->fresh('members')->members->pluck('share_amount')->sort()->values()->all())->toBe(['190.00', '310.00']);
});

test('local demo seeder realigns existing sales persona password', function () {
    runLocalDemoSeeder('small');

    $sales = User::query()->where('email', 'sales.demo@demo.test')->firstOrFail();
    $sales->forceFill(['password' => Hash::make('stale-demo-password')])->save();

    runLocalDemoSeeder('small');

    expect(Hash::check(demoPassword(), $sales->fresh()->password))->toBeTrue();
});

test('database seeder does not invoke local demo workspace seeder', function () {
    $source = file_get_contents(database_path('seeders/DatabaseSeeder.php'));

    expect($source)->toContain('RbacSeeder')
        ->and($source)->not->toContain('$this->call(LocalDemoWorkspaceSeeder')
        ->and($source)->not->toContain("call('LocalDemoWorkspaceSeeder");

    (new RbacSeeder)->run();

    expect(User::query()->where('email', LocalDemoWorkspaceSeeder::OWNER_A_EMAIL)->exists())->toBeFalse();
});

test('local demo seeder archives trip vehicle and invoice clones without writing generated columns', function () {
    runLocalDemoSeeder('small');

    $company = Company::query()->where('name', LocalDemoWorkspaceSeeder::COMPANY_A_NAME)->firstOrFail();

    $archivedTrips = Trip::query()->where('company_id', $company->id)->onlyTrashed()->count();
    $archivedVehicles = Vehicle::query()->where('company_id', $company->id)->onlyTrashed()->count();
    $archivedInvoices = BrokerInvoice::query()->where('company_id', $company->id)->onlyTrashed()->count();
    $archivedReceipts = LorryReceipt::query()->where('company_id', $company->id)->onlyTrashed()->count();

    expect($archivedTrips)->toBeGreaterThanOrEqual(1)
        ->and($archivedVehicles)->toBeGreaterThanOrEqual(1)
        ->and($archivedInvoices)->toBeGreaterThanOrEqual(1)
        ->and($archivedReceipts)->toBeGreaterThanOrEqual(1);

    $tripGeneratedColumns = SoftDeleteUniqueIndex::generatedColumnNames('trips');
    if (SoftDeleteUniqueIndex::isMysqlFamily()) {
        expect($tripGeneratedColumns)->toContain('trips_company_lr_active_unique_ak');
    } else {
        expect($tripGeneratedColumns)->toBe([]);
    }

    runLocalDemoSeeder('small');

    expect(Trip::query()->where('company_id', $company->id)->onlyTrashed()->count())->toBe($archivedTrips)
        ->and(Vehicle::query()->where('company_id', $company->id)->onlyTrashed()->count())->toBe($archivedVehicles)
        ->and(BrokerInvoice::query()->where('company_id', $company->id)->onlyTrashed()->count())->toBe($archivedInvoices)
        ->and(LorryReceipt::query()->where('company_id', $company->id)->onlyTrashed()->count())->toBe($archivedReceipts);
});
