<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Subscription\Catalogue\SubscriptionCatalogueAdminService;
use App\Models\City;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\DirectPaymentReceipt;
use App\Models\GstRate;
use App\Models\PaymentIntent;
use App\Models\PlatformBillingProfile;
use App\Models\State;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionTaxSetting;
use App\Models\User;
use App\Support\Files\StoredFile;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 10:00:00', 'Asia/Kolkata'));
    TenantContextHolder::clear();
    Storage::fake('private_files');
    config([
        'files.disk' => 'private_files',
        'files.scanner' => 'pass',
        'files.max_bytes' => 2 * 1024 * 1024,
    ]);
    (new SubscriptionCatalogueSeeder)->run();
    proofPaySeedBilling();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    TenantContextHolder::clear();
});

function proofPaySeedBilling(): void
{
    $mh = State::query()->firstOrCreate(
        ['code' => 'MH'],
        ['id' => (string) Str::uuid(), 'name' => 'Maharashtra', 'gst_code' => '27', 'is_active' => true, 'country_code' => 'IN'],
    );
    City::query()->firstOrCreate(
        ['state_id' => $mh->id, 'name_normalized' => 'pune'],
        ['id' => (string) Str::uuid(), 'name' => 'Pune', 'is_active' => true],
    );
    $gst18 = GstRate::query()->firstOrCreate(
        ['rate_percent' => '18.000', 'version' => 1],
        ['id' => (string) Str::uuid(), 'effective_from' => '2025-04-01', 'is_active' => true],
    );
    $pune = City::query()->firstOrFail();

    if (! PlatformBillingProfile::query()->where('is_active', true)->exists()) {
        PlatformBillingProfile::query()->create([
            'id' => (string) Str::uuid(),
            'legal_name' => 'TruckBill Technologies Pvt Ltd',
            'pan' => 'AAACT1234A',
            'contact_number' => '9876543210',
            'email' => 'billing@truckbill.test',
            'registered_address' => '100 Trade Center',
            'city_id' => $pune->id,
            'city' => 'Pune',
            'state_id' => $mh->id,
            'state_code' => '27',
            'state_name' => 'Maharashtra',
            'pin_code' => '411001',
            'gstin' => '27AAACT1234A1Z5',
            'bank_name' => 'HDFC Bank',
            'bank_account_number' => '50200012345678',
            'bank_ifsc' => 'HDFC0001234',
            'is_active' => true,
        ]);
    }

    if (SubscriptionTaxSetting::current() === null) {
        SubscriptionTaxSetting::query()->create([
            'gst_rate_id' => $gst18->id,
            'gst_rate_percent' => $gst18->rate_percent,
        ]);
    }
}

/**
 * @return array{admin: User, owner: User, company: Company, plan: SubscriptionPlan, profile: PlatformBillingProfile}
 */
function proofPaySetup(): array
{
    $admin = User::factory()->superAdmin()->create([
        'password' => Hash::make('secret-123'),
        'email_verified_at' => now(),
    ]);
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('secret-123'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Proof Pay Logistics');
    $catalogue = app(SubscriptionCatalogueAdminService::class)->activeCatalogue();
    $plan = SubscriptionPlan::query()
        ->where('catalogue_version_id', $catalogue->id)
        ->where('module', 'broker')
        ->orderBy('sort_order')
        ->firstOrFail();
    $profile = PlatformBillingProfile::query()->where('is_active', true)->firstOrFail();

    return compact('admin', 'owner', 'company', 'plan', 'profile');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function proofPayPayload(array $setup, array $overrides = []): array
{
    return array_merge([
        'customer_company' => $setup['company']->id,
        'plan_ids' => [$setup['plan']->id],
        'addon_ids' => [],
        'tenure' => 'yearly',
        'payment_mode' => 'neft',
        'platform_billing_profile_id' => $setup['profile']->id,
        'payment_date' => '2026-12-07',
        'subscription_start_date' => '2026-12-07',
        'invoice_date' => '2026-12-07',
        'transaction_reference' => 'UTRPROOF'.Str::upper(Str::random(6)),
        'remark' => 'Funds received with payment proof.',
        'activate_immediately' => false,
        'confirm_funds_received' => false,
    ], $overrides);
}

test('current date direct payment with proof is recorded privately', function () {
    $setup = proofPaySetup();
    $this->actingAs($setup['admin']);

    $this->post(route('admin.direct-payments.store'), proofPayPayload($setup, [
        'proof' => UploadedFile::fake()->image('deposit-slip.png', 80, 40),
        'transaction_reference' => 'UTRPROOFCURRENT',
    ]))->assertRedirect();

    $receipt = DirectPaymentReceipt::query()->where('company_id', $setup['company']->id)->firstOrFail();
    $file = StoredFile::query()->whereKey($receipt->proof_stored_file_id)->firstOrFail();

    expect($receipt->proof_stored_file_id)->not->toBeNull()
        ->and($file->company_id)->toBe(StoredFile::PLATFORM_SCOPE)
        ->and($file->disk)->toBe('private_files')
        ->and(Storage::disk('private_files')->exists($file->path))->toBeTrue()
        ->and(TenantContextHolder::get())->toBeNull();
});

test('backdated direct payment with proof is recorded', function () {
    $setup = proofPaySetup();
    $this->actingAs($setup['admin']);

    $this->post(route('admin.direct-payments.store'), proofPayPayload($setup, [
        'subscription_start_date' => '2026-09-01',
        'payment_date' => '2026-09-02',
        'invoice_date' => '2026-09-03',
        'remark' => 'Sold in September and recorded later.',
        'proof' => UploadedFile::fake()->create('neft-advice.pdf', 20, 'application/pdf'),
        'transaction_reference' => 'UTRPROOFBACKDATE',
    ]))->assertRedirect();

    $receipt = DirectPaymentReceipt::query()->where('company_id', $setup['company']->id)->firstOrFail();

    expect($receipt->payment_date?->toDateString())->toBe('2026-09-02')
        ->and($receipt->proof_stored_file_id)->not->toBeNull();
});

test('direct payment without proof is recorded', function () {
    $setup = proofPaySetup();
    $this->actingAs($setup['admin']);

    $this->post(route('admin.direct-payments.store'), proofPayPayload($setup, [
        'transaction_reference' => 'UTRPROOFNONE',
    ]))->assertRedirect();

    $receipt = DirectPaymentReceipt::query()->where('company_id', $setup['company']->id)->firstOrFail();

    expect($receipt->proof_stored_file_id)->toBeNull();
});

test('authorized internal user can download a stored payment proof', function () {
    $setup = proofPaySetup();
    $this->actingAs($setup['admin']);

    $this->post(route('admin.direct-payments.store'), proofPayPayload($setup, [
        'proof' => UploadedFile::fake()->image('cheque.png', 60, 30),
        'transaction_reference' => 'UTRPROOFDOWNLOAD',
    ]))->assertRedirect();

    $receipt = DirectPaymentReceipt::query()->where('company_id', $setup['company']->id)->firstOrFail();

    $this->get(route('admin.direct-payments.proof', $receipt))
        ->assertOk()
        ->assertHeader('content-type', 'image/png');
});

test('invalid payment proof returns a validation error instead of http 500', function () {
    $setup = proofPaySetup();
    $this->actingAs($setup['admin']);

    $this->from(route('admin.direct-payments.create', ['customer_company' => $setup['company']->id]))
        ->post(route('admin.direct-payments.store'), proofPayPayload($setup, [
            'proof' => UploadedFile::fake()->create('notes.txt', 10, 'text/plain'),
            'transaction_reference' => 'UTRPROOFINVALID',
        ]))
        ->assertRedirect()
        ->assertSessionHasErrors('proof');

    expect(DirectPaymentReceipt::query()->where('company_id', $setup['company']->id)->count())->toBe(0)
        ->and(PaymentIntent::query()->where('company_id', $setup['company']->id)->count())->toBe(0)
        ->and(CompanySubscription::query()->where('company_id', $setup['company']->id)->count())->toBe(0);
});

test('unauthorized users cannot download payment proof', function () {
    $setup = proofPaySetup();
    $this->actingAs($setup['admin']);

    $this->post(route('admin.direct-payments.store'), proofPayPayload($setup, [
        'proof' => UploadedFile::fake()->image('slip.png', 40, 20),
        'transaction_reference' => 'UTRPROOFDENIED',
    ]))->assertRedirect();

    $receipt = DirectPaymentReceipt::query()->where('company_id', $setup['company']->id)->firstOrFail();

    $this->actingAs($setup['owner'])
        ->get(route('admin.direct-payments.proof', $receipt))
        ->assertForbidden();
});

test('retrying after a failed proof upload does not create duplicate payments', function () {
    $setup = proofPaySetup();
    $this->actingAs($setup['admin']);
    $payload = proofPayPayload($setup, [
        'transaction_reference' => 'UTRPROOFRETRY',
        'proof' => UploadedFile::fake()->create('bad.exe', 10, 'application/octet-stream'),
    ]);

    $this->from(route('admin.direct-payments.create', ['customer_company' => $setup['company']->id]))
        ->post(route('admin.direct-payments.store'), $payload)
        ->assertRedirect()
        ->assertSessionHasErrors('proof');

    expect(DirectPaymentReceipt::query()->count())->toBe(0)
        ->and(PaymentIntent::query()->where('company_id', $setup['company']->id)->count())->toBe(0)
        ->and(CompanySubscription::query()->where('company_id', $setup['company']->id)->count())->toBe(0);

    $this->post(route('admin.direct-payments.store'), proofPayPayload($setup, [
        'transaction_reference' => 'UTRPROOFRETRY',
        'proof' => UploadedFile::fake()->image('retry-slip.png', 50, 25),
    ]))->assertRedirect();

    expect(DirectPaymentReceipt::query()->where('company_id', $setup['company']->id)->count())->toBe(1)
        ->and(PaymentIntent::query()->where('company_id', $setup['company']->id)->count())->toBe(1)
        ->and(CompanySubscription::query()->where('company_id', $setup['company']->id)->count())->toBe(1);
});
