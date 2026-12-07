<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Subscription\Billing\PlatformBillingProfileService;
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
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Support\Payments\HarnessPaymentGateway;

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    Carbon::setTestNow();
    TenantContextHolder::clear();
});

function tzFreeze(CarbonImmutable $utcInstant): void
{
    CarbonImmutable::setTestNow($utcInstant);
    Carbon::setTestNow($utcInstant);
}

/**
 * @return array{
 *     superAdmin: User,
 *     owner: User,
 *     company: Company,
 *     mhProfile18: PlatformBillingProfile,
 *     gjProfile18: PlatformBillingProfile,
 *     noGstProfile: PlatformBillingProfile,
 *     mh: State,
 *     gj: State,
 *     gst18: GstRate
 * }
 */
function tzFixtureSetup(): array
{
    Mail::fake();

    $mh = State::query()->firstOrCreate(
        ['code' => 'MH'],
        ['id' => (string) Str::uuid(), 'name' => 'Maharashtra', 'gst_code' => '27', 'is_active' => true, 'country_code' => 'IN'],
    );
    $gj = State::query()->firstOrCreate(
        ['code' => 'GJ'],
        ['id' => (string) Str::uuid(), 'name' => 'Gujarat', 'gst_code' => '24', 'is_active' => true, 'country_code' => 'IN'],
    );
    $pune = City::query()->firstOrCreate(
        ['state_id' => $mh->id, 'name_normalized' => 'pune'],
        ['id' => (string) Str::uuid(), 'name' => 'Pune', 'is_active' => true],
    );
    $ahmedabad = City::query()->firstOrCreate(
        ['state_id' => $gj->id, 'name_normalized' => 'ahmedabad'],
        ['id' => (string) Str::uuid(), 'name' => 'Ahmedabad', 'is_active' => true],
    );
    $gst18 = GstRate::query()->firstOrCreate(
        ['rate_percent' => '18.000', 'version' => 1],
        ['id' => (string) Str::uuid(), 'effective_from' => '2025-04-01', 'is_active' => true],
    );

    $superAdmin = User::factory()->internal()->superAdmin()->create(['password' => Hash::make('secret123')]);
    $profiles = app(PlatformBillingProfileService::class);
    $profiles->updateSubscriptionGstRate($superAdmin, $gst18->id);

    $mhProfile18 = $profiles->create($superAdmin, [
        'legal_name' => 'TruckBill TZ MH Profile',
        'pan' => 'AABCT1111A',
        'contact_number' => '9876543210',
        'email' => 'tzmh@truckbill.test',
        'registered_address' => 'Pune MH',
        'state_id' => $mh->id,
        'city_id' => $pune->id,
        'pin_code' => '411001',
        'gstin' => '27AABCT1111A1Z5',
    ]);

    $gjProfile18 = $profiles->create($superAdmin, [
        'legal_name' => 'TruckBill TZ GJ Profile',
        'pan' => 'AABCT2222B',
        'contact_number' => '9876543211',
        'email' => 'tzgj@truckbill.test',
        'registered_address' => 'Ahmedabad GJ',
        'state_id' => $gj->id,
        'city_id' => $ahmedabad->id,
        'pin_code' => '380001',
        'gstin' => '24AABCT2222B1Z5',
    ]);

    $noGstProfile = $profiles->create($superAdmin, [
        'legal_name' => 'TruckBill TZ Non-GST Profile',
        'pan' => 'AABCT3333C',
        'contact_number' => '9876543212',
        'email' => 'tznongst@truckbill.test',
        'registered_address' => 'Pune MH',
        'state_id' => $mh->id,
        'city_id' => $pune->id,
        'pin_code' => '411001',
        'gstin' => null,
    ]);

    $owner = User::factory()->customer()->create(['password' => Hash::make('secret123')]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Timezone Transport Pvt Ltd');
    $company->forceFill([
        'registered_address' => '100 Highway Road, Pune',
        'state_id' => $mh->id,
        'state' => 'Maharashtra',
        'city' => 'Pune',
        'pin' => '411001',
        'gstin' => '27AAACT8888E1Z2',
        'pan' => 'AAACT8888E',
    ])->save();

    return compact('superAdmin', 'owner', 'company', 'mhProfile18', 'gjProfile18', 'noGstProfile', 'mh', 'gj', 'gst18');
}

function tzCreatePaidInvoice(Company $company, CarbonImmutable $paymentUtc, string $key, bool $withGst = true): SubscriptionInvoice
{
    $gateway = new HarnessPaymentGateway;
    $intent = (new PaymentIntentService($gateway))->create($company, 'renewal', $withGst ? '1180.00' : '1000.00', $key);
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
                    'gst_rate_percent' => $withGst ? '18.00' : '0.00',
                    'cgst_amount' => $withGst ? '90.00' : '0.00',
                    'sgst_amount' => $withGst ? '90.00' : '0.00',
                    'igst_amount' => '0.00',
                    'total_tax_amount' => $withGst ? '180.00' : '0.00',
                    'is_inter_state' => false,
                ],
            ],
        ],
    ])->save();

    return app(SubscriptionInvoiceService::class)->createPendingApprovalFromPayment($intent->fresh());
}

test('late evening utc inside same ist calendar day does not double convert into next day', function () {
    // 16:35 UTC = 22:05 IST on 2026-11-30 (exact failure boundary where double +05:30 previously produced 2026-12-01).
    $paymentUtc = CarbonImmutable::parse('2026-11-30 16:35:00', 'UTC');
    tzFreeze($paymentUtc);
    $fx = tzFixtureSetup();

    $invoice = tzCreatePaidInvoice($fx['company'], $paymentUtc, 'late-evening-same-day');
    $service = app(SubscriptionInvoiceService::class);

    expect($invoice->payment_at?->getTimezone()->getName())->toBe('UTC')
        ->and($invoice->payment_at?->toIso8601String())->toBe('2026-11-30T16:35:00+00:00')
        ->and($service->paymentTimestamp($invoice)->getTimezone()->getName())->toBe('Asia/Kolkata')
        ->and($service->paymentTimestamp($invoice)->toDateString())->toBe('2026-11-30');

    $this->actingAs($fx['superAdmin'])
        ->post(route('admin.subscription-invoices.approve', $invoice), [
            'billing_profile_id' => $fx['mhProfile18']->id,
            'invoice_number' => 'TZ-2026-SAME-01',
            'invoice_date' => '2026-11-30',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $approved = $invoice->fresh();
    expect($approved->isApprovedForCustomer())->toBeTrue()
        ->and($approved->invoice_date?->toDateString())->toBe('2026-11-30')
        ->and($approved->approved_at?->getTimezone()->getName())->toBe('UTC')
        ->and($approved->approved_at?->setTimezone('Asia/Kolkata')->toDateString())->toBe('2026-11-30');
});

test('utc to ist date rollover and month end rollover enforce ist payment date cleanly', function () {
    // 2026-11-30 18:45:00 UTC === 2026-12-01 00:15:00 IST (month-end UTC->IST rollover).
    $paymentUtc = CarbonImmutable::parse('2026-11-30 18:45:00', 'UTC');
    tzFreeze($paymentUtc);
    $fx = tzFixtureSetup();

    $invoice = tzCreatePaidInvoice($fx['company'], $paymentUtc, 'month-end-rollover');
    $service = app(SubscriptionInvoiceService::class);

    expect($invoice->payment_at?->toIso8601String())->toBe('2026-11-30T18:45:00+00:00')
        ->and($service->paymentTimestamp($invoice)->toDateString())->toBe('2026-12-01')
        ->and($service->statutoryDeadlineFromPayment($service->paymentTimestamp($invoice))->toDateString())->toBe('2026-12-31');

    // Selecting UTC calendar date 2026-11-30 must be rejected because IST payment date is 2026-12-01.
    expect(fn () => $service->approveInvoice($fx['superAdmin'], $invoice, $fx['mhProfile18']->id, 'TZ-MON-FAIL', '2026-11-30'))
        ->toThrow(SubscriptionDomainException::class, 'Invoice Date (2026-11-30) cannot precede the payment date (2026-12-01).');

    // Selecting IST payment date 2026-12-01 succeeds via HTTP without validation errors.
    $this->actingAs($fx['superAdmin'])
        ->post(route('admin.subscription-invoices.approve', $invoice), [
            'billing_profile_id' => $fx['mhProfile18']->id,
            'invoice_number' => 'TZ-MON-OK',
            'invoice_date' => '2026-12-01',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($invoice->fresh()->isApprovedForCustomer())->toBeTrue()
        ->and($invoice->fresh()->invoice_date?->toDateString())->toBe('2026-12-01');
});

test('year end and financial year utc to ist rollovers derive ist payment date and financial year accurately', function () {
    // Calendar year-end rollover: 2026-12-31 19:00:00 UTC === 2027-01-01 00:30:00 IST (FY 2026-2027).
    $calYearEndUtc = CarbonImmutable::parse('2026-12-31 19:00:00', 'UTC');
    tzFreeze($calYearEndUtc);
    $fx = tzFixtureSetup();
    $service = app(SubscriptionInvoiceService::class);

    $calInvoice = tzCreatePaidInvoice($fx['company'], $calYearEndUtc, 'cal-year-end');
    expect($service->paymentTimestamp($calInvoice)->toDateString())->toBe('2027-01-01');

    expect(fn () => $service->approveInvoice($fx['superAdmin'], $calInvoice, $fx['mhProfile18']->id, 'TZ-YR-FAIL', '2026-12-31'))
        ->toThrow(SubscriptionDomainException::class, 'Invoice Date (2026-12-31) cannot precede the payment date (2027-01-01).');

    $calApproved = $service->approveInvoice($fx['superAdmin'], $calInvoice, $fx['mhProfile18']->id, 'TZ-YR-OK', '2027-01-01');
    expect($calApproved->invoice_date?->toDateString())->toBe('2027-01-01')
        ->and($calApproved->financial_year)->toBe('2026-2027');

    // Indian FY rollover: 2027-03-31 19:00:00 UTC === 2027-04-01 00:30:00 IST (FY 2027-2028).
    $fyEndUtc = CarbonImmutable::parse('2027-03-31 19:00:00', 'UTC');
    tzFreeze($fyEndUtc);
    $fyInvoice = tzCreatePaidInvoice($fx['company'], $fyEndUtc, 'fy-year-end');
    expect($service->paymentTimestamp($fyInvoice)->toDateString())->toBe('2027-04-01');

    $fyApproved = $service->approveInvoice($fx['superAdmin'], $fyInvoice, $fx['mhProfile18']->id, 'TZ-YR-OK', '2027-04-01');
    expect($fyApproved->invoice_date?->toDateString())->toBe('2027-04-01')
        ->and($fyApproved->financial_year)->toBe('2027-2028');
});

test('invoice date equal to preceding and future relative to payment and today ist are enforced cleanly', function () {
    $paymentUtc = CarbonImmutable::parse('2026-11-30 10:00:00', 'UTC'); // 2026-11-30 15:30:00 IST
    tzFreeze($paymentUtc);
    $fx = tzFixtureSetup();
    $service = app(SubscriptionInvoiceService::class);

    $invoice = tzCreatePaidInvoice($fx['company'], $paymentUtc, 'date-bounds');

    // Advance test clock to 2026-12-03 10:00:00 IST (04:30:00 UTC).
    tzFreeze(CarbonImmutable::parse('2026-12-03 04:30:00', 'UTC'));

    // Preceding payment date (2026-11-29 < 2026-11-30) -> HTTP & service reject.
    $this->actingAs($fx['superAdmin'])
        ->post(route('admin.subscription-invoices.approve', $invoice), [
            'billing_profile_id' => $fx['mhProfile18']->id,
            'invoice_number' => 'TZ-PRECEDE',
            'invoice_date' => '2026-11-29',
        ])
        ->assertSessionHasErrors('approval');
    expect($invoice->fresh()->isPendingApproval())->toBeTrue();

    // Future date beyond today IST (2026-12-04 > 2026-12-03) -> HTTP & service reject.
    $this->actingAs($fx['superAdmin'])
        ->post(route('admin.subscription-invoices.approve', $invoice), [
            'billing_profile_id' => $fx['mhProfile18']->id,
            'invoice_number' => 'TZ-FUTURE',
            'invoice_date' => '2026-12-04',
        ])
        ->assertSessionHasErrors('approval');
    expect($invoice->fresh()->isPendingApproval())->toBeTrue();

    // Equal to payment date (2026-11-30 == 2026-11-30) -> allowed cleanly via HTTP!
    $this->actingAs($fx['superAdmin'])
        ->post(route('admin.subscription-invoices.approve', $invoice), [
            'billing_profile_id' => $fx['mhProfile18']->id,
            'invoice_number' => 'TZ-EQUAL-01',
            'invoice_date' => '2026-11-30',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($invoice->fresh()->isApprovedForCustomer())->toBeTrue()
        ->and($invoice->fresh()->invoice_date?->toDateString())->toBe('2026-11-30')
        ->and($service->paymentTimestamp($invoice->fresh())->toDateString())->toBe('2026-11-30');
});

test('statutory 30 day issuance window permits day 30 and rejects day 31 via service and http', function () {
    $paymentUtc = CarbonImmutable::parse('2026-11-01 06:00:00', 'UTC'); // 2026-11-01 11:30:00 IST
    tzFreeze($paymentUtc);
    $fx = tzFixtureSetup();
    $service = app(SubscriptionInvoiceService::class);

    $invoiceDay30 = tzCreatePaidInvoice($fx['company'], $paymentUtc, 'stat-day-30');
    $invoiceDay31 = tzCreatePaidInvoice($fx['company'], $paymentUtc, 'stat-day-31');

    // Day 30 = 2026-12-01 IST -> allowed on day 30.
    tzFreeze(CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC'));
    $this->actingAs($fx['superAdmin'])
        ->post(route('admin.subscription-invoices.approve', $invoiceDay30), [
            'billing_profile_id' => $fx['mhProfile18']->id,
            'invoice_number' => 'TZ-DAY-30',
            'invoice_date' => '2026-12-01',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();
    expect($invoiceDay30->fresh()->isApprovedForCustomer())->toBeTrue()
        ->and($invoiceDay30->fresh()->invoice_date?->toDateString())->toBe('2026-12-01');

    // Day 31 = 2026-12-02 IST -> day 31 invoice date exceeds statutory deadline!
    tzFreeze(CarbonImmutable::parse('2026-12-02 10:00:00', 'UTC'));
    $this->actingAs($fx['superAdmin'])
        ->post(route('admin.subscription-invoices.approve', $invoiceDay31), [
            'billing_profile_id' => $fx['mhProfile18']->id,
            'invoice_number' => 'TZ-DAY-31',
            'invoice_date' => '2026-12-02',
        ])
        ->assertSessionHasErrors('approval');
    expect($invoiceDay31->fresh()->isPendingApproval())->toBeTrue();
    expect(fn () => $service->approveInvoice($fx['superAdmin'], $invoiceDay31->fresh(), $fx['mhProfile18']->id, 'TZ-DAY-31', '2026-12-02'))
        ->toThrow(SubscriptionDomainException::class, 'Statutory GST issuance deadline exceeded');
});

test('gst configuration conflicts reject incompatible billing profiles and model boot normalizes dirty timestamps to utc', function () {
    $paymentUtc = CarbonImmutable::parse('2026-11-30 16:35:00', 'UTC');
    tzFreeze($paymentUtc);
    $fx = tzFixtureSetup();

    $gstInvoice = tzCreatePaidInvoice($fx['company'], $paymentUtc, 'gst-conflict-1', withGst: true);
    $mismatchTaxSplitInvoice = tzCreatePaidInvoice($fx['company'], $paymentUtc, 'gst-conflict-split', withGst: true);
    $mismatchTaxSplitInvoice->forceFill([
        'is_inter_state' => true,
        'cgst_amount' => '0.00',
        'sgst_amount' => '0.00',
        'igst_amount' => '180.00',
    ])->save();

    // 1. Inter-state billing profile (GJ vs MH company on CGST+SGST invoice) -> rejected via HTTP & service.
    $this->actingAs($fx['superAdmin'])
        ->post(route('admin.subscription-invoices.approve', $gstInvoice), [
            'billing_profile_id' => $fx['gjProfile18']->id,
            'invoice_number' => 'TZ-GST-GJ',
            'invoice_date' => '2026-11-30',
        ])
        ->assertSessionHasErrors('approval');
    expect($gstInvoice->fresh()->isPendingApproval())->toBeTrue();

    // 2. Non-GST billing profile on a GST-collected invoice -> rejected via HTTP.
    $this->actingAs($fx['superAdmin'])
        ->post(route('admin.subscription-invoices.approve', $gstInvoice), [
            'billing_profile_id' => $fx['noGstProfile']->id,
            'invoice_number' => 'TZ-GST-NONE',
            'invoice_date' => '2026-11-30',
        ])
        ->assertSessionHasErrors('approval');
    expect($gstInvoice->fresh()->isPendingApproval())->toBeTrue();

    // 3. IGST split recorded on MH company vs MH billing profile expecting CGST+SGST -> rejected via HTTP.
    $this->actingAs($fx['superAdmin'])
        ->post(route('admin.subscription-invoices.approve', $mismatchTaxSplitInvoice), [
            'billing_profile_id' => $fx['mhProfile18']->id,
            'invoice_number' => 'TZ-GST-SPLIT',
            'invoice_date' => '2026-11-30',
        ])
        ->assertSessionHasErrors('approval');
    expect($mismatchTaxSplitInvoice->fresh()->isPendingApproval())->toBeTrue();

    // 4. Direct persistence of an IST CarbonImmutable timestamp must normalize to UTC so no double shift happens.
    $gstInvoice->forceFill([
        'payment_at' => CarbonImmutable::parse('2026-11-30 22:05:00', 'Asia/Kolkata'),
    ])->save();
    $reloaded = $gstInvoice->fresh();
    expect($reloaded->payment_at?->toIso8601String())->toBe('2026-11-30T16:35:00+00:00')
        ->and(app(SubscriptionInvoiceService::class)->paymentTimestamp($reloaded)->toDateString())->toBe('2026-11-30');

    // 5. Compatible MH 18% Billing Profile succeeds cleanly without validation errors.
    $this->actingAs($fx['superAdmin'])
        ->post(route('admin.subscription-invoices.approve', $reloaded), [
            'billing_profile_id' => $fx['mhProfile18']->id,
            'invoice_number' => 'TZ-GST-OK',
            'invoice_date' => '2026-11-30',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();
    expect($reloaded->fresh()->isApprovedForCustomer())->toBeTrue();
});
