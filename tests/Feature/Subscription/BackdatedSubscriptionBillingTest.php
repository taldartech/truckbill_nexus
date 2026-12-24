<?php

use App\Domains\Accounting\Enums\AccountingPeriodStatus;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Subscription\Billing\SubscriptionInvoiceDocumentService;
use App\Domains\Subscription\Billing\SubscriptionInvoiceNumberingService;
use App\Domains\Subscription\Billing\SubscriptionInvoiceService;
use App\Domains\Subscription\Catalogue\BillingPeriodService;
use App\Domains\Subscription\Catalogue\SubscriptionCatalogueAdminService;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Enums\SubscriptionLifecycleStatus;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Lifecycle\SubscriptionStatusEvaluator;
use App\Domains\Subscription\Payments\DirectSubscriptionPaymentService;
use App\Domains\Subscription\Purchase\SubscriptionPurchaseService;
use App\Models\AccountingPeriod;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucher;
use App\Models\City;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\DirectPaymentReceipt;
use App\Models\GstRate;
use App\Models\PlatformBillingProfile;
use App\Models\State;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionTaxSetting;
use App\Models\User;
use App\Support\Audit\AuditEntry;
use Carbon\CarbonImmutable;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 10:00:00', 'Asia/Kolkata'));
    (new SubscriptionCatalogueSeeder)->run();
    backdatedPaySeedBilling();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function backdatedPaySeedBilling(): void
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
 * @return array{admin: User, owner: User, company: Company, plan: SubscriptionPlan, accounting: SubscriptionAddon, profile: PlatformBillingProfile}
 */
function backdatedPaySetup(): array
{
    $admin = User::factory()->superAdmin()->create([
        'password' => Hash::make('secret-123'),
        'email_verified_at' => now(),
    ]);
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('secret-123'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Backdated Billing Logistics');
    $company->forceFill([
        'registered_address' => 'Pune',
        'state_id' => State::query()->where('code', 'MH')->value('id'),
        'state' => 'Maharashtra',
        'city' => 'Pune',
        'pin' => '411001',
        'gstin' => '27AAACT7777E1Z1',
        'pan' => 'AAACT7777E',
    ])->save();
    $catalogue = app(SubscriptionCatalogueAdminService::class)->activeCatalogue();
    $plan = SubscriptionPlan::query()
        ->where('catalogue_version_id', $catalogue->id)
        ->where('module', 'broker')
        ->orderBy('sort_order')
        ->firstOrFail();
    $accounting = SubscriptionAddon::query()
        ->where('catalogue_version_id', $catalogue->id)
        ->where('code', 'accounting')
        ->firstOrFail();
    $profile = PlatformBillingProfile::query()->where('is_active', true)->firstOrFail();

    return compact('admin', 'owner', 'company', 'plan', 'accounting', 'profile');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array{receipt: mixed, intent: mixed, activated: bool}
 */
function backdatedRecord(array $setup, array $overrides = [], bool $activate = true): array
{
    $payment = array_merge([
        'payment_mode' => 'neft',
        'platform_billing_profile_id' => $setup['profile']->id,
        'payment_date' => '2026-12-07',
        'subscription_start_date' => '2026-12-07',
        'invoice_date' => '2026-12-07',
        'transaction_reference' => 'UTRBD'.Str::upper(Str::random(8)),
        'remark' => 'Recorded subscription payment.',
        'activate_immediately' => $activate,
        'confirm_funds_received' => $activate,
    ], $overrides);

    return app(DirectSubscriptionPaymentService::class)->record(
        actor: $setup['admin'],
        company: $setup['company'],
        quoteInput: [
            'plan_ids' => [$setup['plan']->id],
            'addon_ids' => $overrides['addon_ids'] ?? [],
            'tenure' => $overrides['tenure'] ?? 'yearly',
        ],
        paymentInput: $payment,
    );
}

test('current date subscription creation keeps expiry from today and remains active', function () {
    $setup = backdatedPaySetup();
    $result = backdatedRecord($setup);

    $subscription = CompanySubscription::query()
        ->where('company_id', $setup['company']->id)
        ->where('status', 'active')
        ->firstOrFail();
    $period = app(BillingPeriodService::class)->resolveOrFail('yearly', 'initial');
    $expectedEnd = app(BillingPeriodService::class)
        ->addPeriodEnd(CarbonImmutable::parse('2026-12-07', 'Asia/Kolkata'), $period)
        ->toDateString();

    expect($result['activated'])->toBeTrue()
        ->and($subscription->activated_at?->timezone('Asia/Kolkata')->toDateString())->toBe('2026-12-07')
        ->and($subscription->paid_through_date?->toDateString())->toBe($expectedEnd)
        ->and($subscription->created_at?->timezone('Asia/Kolkata')->toDateString())->toBe('2026-12-07')
        ->and(app(SubscriptionStatusEvaluator::class)->evaluate($setup['company']->fresh())['status'])
        ->toBe(SubscriptionLifecycleStatus::Active);
});

test('backdated subscription calculates expiry and status from the selected start date', function () {
    $setup = backdatedPaySetup();
    $createdBefore = now();
    backdatedRecord($setup, [
        'subscription_start_date' => '2026-09-01',
        'payment_date' => '2026-09-02',
        'invoice_date' => '2026-09-03',
        'remark' => 'Sold on 1 September and recorded later.',
    ]);

    $subscription = CompanySubscription::query()
        ->where('company_id', $setup['company']->id)
        ->firstOrFail();
    $period = app(BillingPeriodService::class)->resolveOrFail('yearly', 'initial');
    $expectedEnd = app(BillingPeriodService::class)
        ->addPeriodEnd(CarbonImmutable::parse('2026-09-01', 'Asia/Kolkata'), $period)
        ->toDateString();
    $invoice = SubscriptionInvoice::query()->where('company_id', $setup['company']->id)->firstOrFail();

    expect($subscription->activated_at?->timezone('Asia/Kolkata')->toDateString())->toBe('2026-09-01')
        ->and($subscription->paid_through_date?->toDateString())->toBe($expectedEnd)
        ->and($subscription->created_at?->greaterThanOrEqualTo($createdBefore->copy()->subSecond()))->toBeTrue()
        ->and($invoice->payment_at?->timezone('Asia/Kolkata')->toDateString())->toBe('2026-09-02')
        ->and($invoice->invoice_date?->toDateString())->toBe('2026-09-03')
        ->and($invoice->service_period_start?->toDateString())->toBe('2026-09-01')
        ->and(app(SubscriptionStatusEvaluator::class)->evaluate($setup['company']->fresh())['status'])
        ->toBe(SubscriptionLifecycleStatus::Active)
        ->and(app(CoreModuleEntitlementResolver::class)->entitledModules($setup['company']->fresh()))->not->toBeEmpty();
});

test('expired backdated subscription is not treated as currently active', function () {
    $setup = backdatedPaySetup();
    backdatedRecord($setup, [
        'tenure' => 'monthly',
        'subscription_start_date' => '2026-01-05',
        'payment_date' => '2026-01-06',
        'invoice_date' => '2026-01-07',
        'remark' => 'Historical monthly subscription recorded after expiry.',
    ]);

    $subscription = CompanySubscription::query()
        ->where('company_id', $setup['company']->id)
        ->firstOrFail();
    $decision = app(SubscriptionStatusEvaluator::class)->evaluate($setup['company']->fresh());
    $period = app(BillingPeriodService::class)->resolveOrFail('monthly', 'initial');
    $expectedEnd = app(BillingPeriodService::class)
        ->addPeriodEnd(CarbonImmutable::parse('2026-01-05', 'Asia/Kolkata'), $period)
        ->toDateString();

    expect($subscription->status)->toBe('active')
        ->and($subscription->paid_through_date?->toDateString())->toBe($expectedEnd)
        ->and($decision['status'])->toBe(SubscriptionLifecycleStatus::Restricted)
        ->and(app(CoreModuleEntitlementResolver::class)->entitledModules($setup['company']->fresh()))->toBe([]);

    $current = backdatedRecord($setup, [
        'transaction_reference' => 'UTRBDCURRENT01',
    ]);
    expect($current['activated'])->toBeTrue()
        ->and(CompanySubscription::query()->where('company_id', $setup['company']->id)->count())->toBe(2)
        ->and($subscription->fresh()->paid_through_date?->toDateString())->toBe($expectedEnd);
});

test('overlapping backdated subscription is rejected and existing history is preserved', function () {
    $setup = backdatedPaySetup();
    backdatedRecord($setup, [
        'tenure' => 'monthly',
        'subscription_start_date' => '2026-01-05',
        'payment_date' => '2026-01-05',
        'invoice_date' => '2026-01-05',
        'remark' => 'Historical monthly term started in January 2026.',
    ]);
    $existing = CompanySubscription::query()->where('company_id', $setup['company']->id)->firstOrFail();

    expect(fn () => backdatedRecord($setup, [
        'tenure' => 'monthly',
        'subscription_start_date' => '2026-01-20',
        'payment_date' => '2026-01-20',
        'invoice_date' => '2026-01-20',
        'transaction_reference' => 'UTRBDOVERLAP1',
        'remark' => 'Attempted overlapping historical sale.',
    ]))->toThrow(SubscriptionDomainException::class, 'overlaps');

    expect(CompanySubscription::query()->where('company_id', $setup['company']->id)->count())->toBe(1)
        ->and($existing->fresh()->paid_through_date?->toDateString())->toBe($existing->paid_through_date?->toDateString())
        ->and($existing->fresh()->activated_at?->timezone('Asia/Kolkata')->toDateString())->toBe('2026-01-05');
});

test('backdated creation requires a remark and customer checkout ignores a supplied as of date', function () {
    $setup = backdatedPaySetup();

    expect(fn () => backdatedRecord($setup, [
        'subscription_start_date' => '2026-11-01',
        'remark' => '',
    ]))->toThrow(SubscriptionDomainException::class, 'remark');

    $quote = app(SubscriptionPurchaseService::class)->quote($setup['company'], [
        'plan_ids' => [$setup['plan']->id],
        'tenure' => 'yearly',
        'as_of_date' => '2026-01-01',
        'skip_quote_persist' => true,
    ]);

    expect($quote['service_period_start'])->toBe('2026-12-07');
});

test('backdated invoice uses the selected invoice date for numbering print and payment accounting', function () {
    $setup = backdatedPaySetup();
    $this->actingAs($setup['admin']);
    backdatedRecord($setup, [
        'addon_ids' => [$setup['accounting']->id],
        'subscription_start_date' => '2026-03-10',
        'payment_date' => '2026-03-12',
        'invoice_date' => '2026-03-15',
        'remark' => 'Invoice issued in the previous financial year.',
    ]);

    $pending = SubscriptionInvoice::query()->where('company_id', $setup['company']->id)->firstOrFail();
    $fy = app(SubscriptionInvoiceService::class)->financialYear(CarbonImmutable::parse('2026-03-15', 'Asia/Kolkata'));
    $number = app(SubscriptionInvoiceNumberingService::class)->suggestNext(
        $setup['profile']->supplierRegistrationKey(),
        $fy,
    );

    expect($pending->payment_at?->timezone('Asia/Kolkata')->toDateString())->toBe('2026-03-12')
        ->and($fy)->toBe('2025-2026');

    $approved = app(SubscriptionInvoiceService::class)->approveInvoice(
        $setup['admin'],
        $pending,
        $setup['profile']->id,
        $number,
        '2026-03-15',
        'Issued on the historical invoice date.',
    );

    $html = app(SubscriptionInvoiceDocumentService::class)->renderHtml($approved);
    $printHtml = app(SubscriptionInvoiceDocumentService::class)->renderHtml($approved, true);
    $presentation = app(SubscriptionInvoiceDocumentService::class)->presentation($approved);
    $chrome = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
    $chromeAvailable = is_executable($chrome) || is_executable('/usr/bin/google-chrome') || is_executable('/usr/bin/chromium');
    if ($chromeAvailable) {
        config(['print.chrome_in_tests' => true]);
    }
    $pdf = $this->get(route('admin.subscription-invoices.download', [
        'invoice' => $approved,
        'format' => 'pdf',
    ]));
    $expenseLink = AccountingPostingLink::query()
        ->where('source_id', $approved->id)
        ->where('posting_purpose', 'customer_subscription_expense')
        ->firstOrFail();
    $paymentLink = AccountingPostingLink::query()
        ->where('source_id', $approved->id)
        ->where('posting_purpose', 'customer_subscription_payment')
        ->firstOrFail();
    $expenseVoucher = AccountingVoucher::query()->findOrFail($expenseLink->accounting_voucher_id);
    $paymentVoucher = AccountingVoucher::query()->findOrFail($paymentLink->accounting_voucher_id);

    expect($approved->invoice_date?->toDateString())->toBe('2026-03-15')
        ->and($approved->financial_year)->toBe('2025-2026')
        ->and($approved->invoice_number)->toBe($number)
        ->and($presentation['invoice']['invoice_date'])->toBe('2026-03-15')
        ->and($html)->toContain('March 15, 2026')
        ->and($printHtml)->toContain('March 15, 2026')
        ->and($expenseVoucher->voucher_date->toDateString())->toBe('2026-03-15')
        ->and($paymentVoucher->voucher_date->toDateString())->toBe('2026-03-12')
        ->and(app(CompanyCapabilityResolver::class)->allowsMutate($setup['company']->fresh(), 'accounting'))->toBeTrue();

    $receipt = DirectPaymentReceipt::query()->where('company_id', $setup['company']->id)->firstOrFail();
    $audit = AuditEntry::query()
        ->where('subject_type', 'direct_payment_receipt')
        ->where('subject_id', $receipt->id)
        ->where('remark', 'like', 'Backdated%')
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit?->actor_id)->toBe((string) $setup['admin']->id);

    if ($chromeAvailable) {
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
    } else {
        $pdf->assertStatus(503)
            ->assertSee('The subscription invoice PDF could not be generated.', false);
    }
});

test('closed accounting period blocks backdated invoice approval', function () {
    $setup = backdatedPaySetup();
    backdatedRecord($setup, [
        'addon_ids' => [$setup['accounting']->id],
        'subscription_start_date' => '2026-11-01',
        'payment_date' => '2026-11-02',
        'invoice_date' => '2026-11-03',
        'remark' => 'Backdated invoice inside a closed period.',
    ]);

    AccountingPeriod::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $setup['company']->id,
        'label' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        'status' => AccountingPeriodStatus::Closed,
        'closed_at' => now(),
    ]);

    $pending = SubscriptionInvoice::query()->where('company_id', $setup['company']->id)->firstOrFail();

    expect(fn () => app(SubscriptionInvoiceService::class)->approveInvoice(
        $setup['admin'],
        $pending,
        $setup['profile']->id,
        'TB/2026-2027/000901',
        '2026-11-03',
        'Closed period must block this issue.',
    ))->toThrow(SubscriptionDomainException::class, 'closed accounting period');

    expect($pending->fresh()->isPendingApproval())->toBeTrue();
});

test('pricing quote for a historical start date keeps catalogue discounts and period dates', function () {
    $setup = backdatedPaySetup();
    $current = app(SubscriptionPurchaseService::class)->quote($setup['company'], [
        'plan_ids' => [$setup['plan']->id],
        'tenure' => 'yearly',
        'skip_quote_persist' => true,
    ]);
    $historical = app(SubscriptionPurchaseService::class)->quote($setup['company'], [
        'plan_ids' => [$setup['plan']->id],
        'tenure' => 'yearly',
        'as_of_date' => '2026-09-01',
        'historical_as_of' => true,
        'skip_quote_persist' => true,
    ]);

    expect($historical['service_period_start'])->toBe('2026-09-01')
        ->and($historical['catalogue_version_id'])->not->toBeNull()
        ->and($historical['catalogue_name'])->not->toBeNull()
        ->and($historical['discount_amount'])->toBe($current['discount_amount'])
        ->and($historical['total_payable'])->toBe($current['total_payable']);
});

test('suggested invoice number follows the selected historical invoice financial year', function () {
    $setup = backdatedPaySetup();
    $this->actingAs($setup['admin']);
    backdatedRecord($setup, [
        'subscription_start_date' => '2026-03-10',
        'payment_date' => '2026-03-12',
        'invoice_date' => '2026-03-15',
        'remark' => 'Historical invoice awaiting approval.',
    ]);
    $pending = SubscriptionInvoice::query()->where('company_id', $setup['company']->id)->firstOrFail();

    $this->getJson(route('admin.subscription-invoices.suggested-number', [
        'invoice' => $pending,
        'billing_profile_id' => $setup['profile']->id,
        'invoice_date' => '2026-03-15',
    ]))
        ->assertOk()
        ->assertJsonPath('financial_year', '2025-2026')
        ->assertJsonPath('suggested_invoice_number', 'TB/2025-2026/000001');
});

test('internal users can record a backdated subscription from the existing payment form', function () {
    $setup = backdatedPaySetup();
    $this->actingAs($setup['admin']);

    $this->get(route('admin.direct-payments.create', ['customer_company' => $setup['company']->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/direct-payments/create')
            ->where('today', '2026-12-07'));

    $this->post(route('admin.direct-payments.store'), [
        'customer_company' => $setup['company']->id,
        'plan_ids' => [$setup['plan']->id],
        'addon_ids' => [],
        'tenure' => 'yearly',
        'payment_mode' => 'neft',
        'platform_billing_profile_id' => $setup['profile']->id,
        'subscription_start_date' => '2026-09-01',
        'payment_date' => '2026-09-02',
        'invoice_date' => '2026-09-03',
        'transaction_reference' => 'UTRBDHTTP001',
        'remark' => 'Sold in September and recorded later.',
        'activate_immediately' => true,
        'confirm_funds_received' => true,
    ])->assertRedirect();

    $subscription = CompanySubscription::query()->where('company_id', $setup['company']->id)->firstOrFail();
    $invoice = SubscriptionInvoice::query()->where('company_id', $setup['company']->id)->firstOrFail();

    expect($subscription->activated_at?->timezone('Asia/Kolkata')->toDateString())->toBe('2026-09-01')
        ->and($invoice->invoice_date?->toDateString())->toBe('2026-09-03')
        ->and($invoice->payment_at?->timezone('Asia/Kolkata')->toDateString())->toBe('2026-09-02');
});
