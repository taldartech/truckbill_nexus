<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Subscription\Billing\PlatformBillingProfileService;
use App\Domains\Subscription\Billing\SubscriptionInvoiceNumberingService;
use App\Domains\Subscription\Billing\SubscriptionInvoiceService;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Payments\PaymentIntentService;
use App\Models\City;
use App\Models\Company;
use App\Models\GstRate;
use App\Models\PlatformBillingProfile;
use App\Models\State;
use App\Models\SubscriptionInvoice;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Support\Payments\HarnessPaymentGateway;

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    Mail::fake();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Kolkata'));
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    TenantContextHolder::clear();
});

/**
 * @return array{superAdmin: User, company: Company, profile: PlatformBillingProfile, fy: string, registrationKey: string}
 */
function numberingFixture(): array
{
    $mh = State::query()->firstOrCreate(
        ['code' => 'MH'],
        ['id' => (string) Str::uuid(), 'name' => 'Maharashtra', 'gst_code' => '27', 'is_active' => true, 'country_code' => 'IN'],
    );
    $pune = City::query()->firstOrCreate(
        ['state_id' => $mh->id, 'name_normalized' => 'pune'],
        ['id' => (string) Str::uuid(), 'name' => 'Pune', 'is_active' => true],
    );
    $gst18 = GstRate::query()->firstOrCreate(
        ['rate_percent' => '18.000', 'version' => 1],
        ['id' => (string) Str::uuid(), 'effective_from' => '2025-04-01', 'is_active' => true],
    );

    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $profiles = app(PlatformBillingProfileService::class);
    $profiles->updateSubscriptionGstRate($superAdmin, $gst18->id);

    $profile = $profiles->create($superAdmin, [
        'legal_name' => 'TruckBill Numbering Profile',
        'pan' => 'AABCT9999Z',
        'contact_number' => '9876543299',
        'email' => 'numbering@truckbill.test',
        'registered_address' => 'Pune MH',
        'state_id' => $mh->id,
        'city_id' => $pune->id,
        'pin_code' => '411001',
        'gstin' => '27AABCT9999Z1Z8',
    ]);

    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Numbering Transport Pvt Ltd');
    $company->forceFill([
        'registered_address' => 'Pune',
        'state_id' => $mh->id,
        'state' => 'Maharashtra',
        'city' => 'Pune',
        'pin' => '411001',
        'gstin' => '27AAACT7777E1Z1',
        'pan' => 'AAACT7777E',
    ])->save();

    $invoiceService = app(SubscriptionInvoiceService::class);
    $fy = $invoiceService->financialYear(CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata'));

    return [
        'superAdmin' => $superAdmin,
        'company' => $company,
        'profile' => $profile,
        'fy' => $fy,
        'registrationKey' => $profile->supplierRegistrationKey(),
    ];
}

function numberingSeedIssued(
    Company $company,
    string $registrationKey,
    string $financialYear,
    string $invoiceNumber,
): void {
    SubscriptionInvoice::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'status' => SubscriptionInvoice::STATUS_ISSUED,
        'document_type' => 'tax_invoice',
        'supplier_registration_key' => $registrationKey,
        'financial_year' => $financialYear,
        'invoice_number' => $invoiceNumber,
        'approved_number' => $invoiceNumber,
        'approved_at' => now(),
        'issued_at' => now(),
        'amount' => '1180.00',
        'currency' => 'INR',
        'taxable_amount' => '1000.00',
        'subtotal_amount' => '1000.00',
        'discount_amount' => '0.00',
        'gst_rate_percent' => '18.00',
        'cgst_amount' => '90.00',
        'sgst_amount' => '90.00',
        'igst_amount' => '0.00',
        'total_tax_amount' => '180.00',
        'is_inter_state' => false,
    ]);
}

function numberingCreatePending(Company $company, string $key): SubscriptionInvoice
{
    $paymentUtc = CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Kolkata')->utc();
    CarbonImmutable::setTestNow($paymentUtc);

    $gateway = new HarnessPaymentGateway;
    $intent = (new PaymentIntentService($gateway))->create($company, 'renewal', '1180.00', $key);
    $intent->timestamps = false;
    $intent->forceFill([
        'status' => 'paid',
        'verification_status' => 'verified',
        'gateway_payment_id' => 'pay_'.$key,
        'created_at' => $paymentUtc,
        'updated_at' => $paymentUtc,
        'meta' => [
            'quote' => [
                'taxable_amount' => '1000.00',
                'subtotal_amount' => '1000.00',
                'discount_amount' => '0.00',
                'gst' => [
                    'gst_rate_percent' => '18.00',
                    'cgst_amount' => '90.00',
                    'sgst_amount' => '90.00',
                    'igst_amount' => '0.00',
                    'total_tax_amount' => '180.00',
                    'is_inter_state' => false,
                ],
            ],
        ],
    ])->save();

    return app(SubscriptionInvoiceService::class)->createPendingApprovalFromPayment($intent->fresh());
}

test('suggestNext starts at one and increments from max numeric sequence', function () {
    $fx = numberingFixture();
    $numbering = app(SubscriptionInvoiceNumberingService::class);

    expect($numbering->suggestNext($fx['registrationKey'], $fx['fy']))
        ->toBe('TB/'.$fx['fy'].'/000001');

    numberingSeedIssued($fx['company'], $fx['registrationKey'], $fx['fy'], 'TB/'.$fx['fy'].'/000125');
    numberingSeedIssued($fx['company'], $fx['registrationKey'], $fx['fy'], 'TB/'.$fx['fy'].'/000099');

    expect($numbering->suggestNext($fx['registrationKey'], $fx['fy']))
        ->toBe('TB/'.$fx['fy'].'/000126');
});

test('suggestNext advances past manually jumped issued numbers', function () {
    $fx = numberingFixture();
    $numbering = app(SubscriptionInvoiceNumberingService::class);
    $invoices = app(SubscriptionInvoiceService::class);

    $pending = numberingCreatePending($fx['company'], 'numbering-manual-jump');
    $manualNumber = 'TB/'.$fx['fy'].'/000130';

    $invoices->approveInvoice($fx['superAdmin'], $pending, $fx['profile']->id, $manualNumber, '2026-12-01');

    expect($numbering->suggestNext($fx['registrationKey'], $fx['fy']))
        ->toBe('TB/'.$fx['fy'].'/000131');
});

test('approveInvoice rejects duplicate numbers for supplier and financial year', function () {
    $fx = numberingFixture();
    $invoices = app(SubscriptionInvoiceService::class);

    $first = numberingCreatePending($fx['company'], 'numbering-dup-a');
    $second = numberingCreatePending($fx['company'], 'numbering-dup-b');

    $shared = 'TB/'.$fx['fy'].'/000040';
    $invoices->approveInvoice($fx['superAdmin'], $first, $fx['profile']->id, $shared, '2026-12-01');

    expect(fn () => $invoices->approveInvoice($fx['superAdmin'], $second, $fx['profile']->id, $shared, '2026-12-01'))
        ->toThrow(SubscriptionDomainException::class, 'already issued');
});

test('extractSequenceInt reads zero padded numeric suffix', function () {
    $numbering = app(SubscriptionInvoiceNumberingService::class);

    expect($numbering->extractSequenceInt('TB/2026-2027/000126'))->toBe(126)
        ->and($numbering->extractSequenceInt('CUSTOM-FY/9'))->toBe(9)
        ->and($numbering->extractSequenceInt('NO-DIGITS'))->toBeNull();
});
