<?php

use App\Domains\Accounting\OperationalAccountingPoster;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Subscription\Billing\SubscriptionInvoiceCollectionService;
use App\Domains\Subscription\Billing\SubscriptionInvoiceDocumentService;
use App\Domains\Subscription\Billing\SubscriptionInvoiceIssuanceService;
use App\Domains\Subscription\Billing\SubscriptionInvoiceNumberingService;
use App\Domains\Subscription\Billing\SubscriptionInvoiceService;
use App\Domains\Subscription\Catalogue\SubscriptionCatalogueAdminService;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Payments\DirectSubscriptionPaymentService;
use App\Models\AccountingPostingLink;
use App\Models\City;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\Crm\Lead;
use App\Models\GstRate;
use App\Models\PlatformBillingProfile;
use App\Models\State;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionInvoicePayment;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionTaxSetting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-24 10:00:00', 'Asia/Kolkata'));
    (new SubscriptionCatalogueSeeder)->run();
    invoiceFirstSeedBilling();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function invoiceFirstSeedBilling(): void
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
function invoiceFirstSetup(): array
{
    $admin = User::factory()->superAdmin()->create([
        'password' => Hash::make('secret-123'),
        'email_verified_at' => now(),
    ]);
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('secret-123'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Invoice First Logistics');
    $catalogue = app(SubscriptionCatalogueAdminService::class)->activeCatalogue();
    $plan = SubscriptionPlan::query()
        ->where('catalogue_version_id', $catalogue->id)
        ->where('module', 'broker')
        ->where('code', 'like', '%micro%')
        ->first()
        ?? SubscriptionPlan::query()
            ->where('catalogue_version_id', $catalogue->id)
            ->where('module', 'broker')
            ->orderBy('sort_order')
            ->firstOrFail();
    $profile = PlatformBillingProfile::query()->where('is_active', true)->firstOrFail();

    return compact('admin', 'owner', 'company', 'plan', 'profile');
}

/**
 * @param  array{admin: User, company?: Company, plan: SubscriptionPlan, profile: PlatformBillingProfile}  $setup
 * @return array<string, mixed>
 */
function invoiceFirstPayload(array $setup, array $overrides = []): array
{
    return array_merge([
        'customer_company' => $setup['company']->id ?? null,
        'customer_name' => $setup['company']->name ?? 'Prospect Transport',
        'billing_address' => '12 Market Road',
        'email' => 'accounts@invoicefirst.test',
        'contact_number' => '9876500001',
        'plan_ids' => [$setup['plan']->id],
        'addon_ids' => [],
        'tenure' => 'yearly',
        'invoice_date' => '2026-12-24',
        'platform_billing_profile_id' => $setup['profile']->id,
        'remarks' => 'Invoice-first annual subscription.',
    ], $overrides);
}

function invoiceFirstApprove(array $setup, SubscriptionInvoice $invoice): SubscriptionInvoice
{
    $fy = app(SubscriptionInvoiceService::class)->financialYear(
        CarbonImmutable::parse($invoice->invoice_date?->toDateString() ?? '2026-12-24', 'Asia/Kolkata'),
    );
    $number = app(SubscriptionInvoiceNumberingService::class)->suggestNext(
        $setup['profile']->supplierRegistrationKey(),
        $fy,
    );

    return app(SubscriptionInvoiceService::class)->approveInvoice(
        $setup['admin'],
        $invoice,
        $setup['profile']->id,
        $number,
        $invoice->invoice_date?->toDateString() ?? '2026-12-24',
        $invoice->invoice_date?->lt(CarbonImmutable::now('Asia/Kolkata')->startOfDay())
            ? 'Authorized backdated invoice issuance.'
            : null,
    );
}

test('generating and sending a tax invoice before payment does not activate a subscription', function () {
    $setup = invoiceFirstSetup();
    $before = CompanySubscription::query()->where('company_id', $setup['company']->id)->pluck('status')->all();

    $invoice = app(SubscriptionInvoiceIssuanceService::class)->create(
        $setup['admin'],
        invoiceFirstPayload($setup),
    );

    expect($invoice->invoice_number)->toBeNull()
        ->and($invoice->status)->toBe(SubscriptionInvoice::STATUS_PENDING_APPROVAL)
        ->and($invoice->payment_status)->toBe(SubscriptionInvoice::PAYMENT_UNPAID)
        ->and($invoice->collection_mode)->toBe(SubscriptionInvoice::COLLECTION_INVOICE_FIRST)
        ->and($invoice->invoice_date?->toDateString())->toBe('2026-12-24')
        ->and($invoice->service_period_start?->toDateString())->toBe('2026-12-24')
        ->and($invoice->service_period_end?->toDateString())->toBe('2027-12-23')
        ->and($invoice->activated_at)->toBeNull();

    $approved = invoiceFirstApprove($setup, $invoice);
    $html = app(SubscriptionInvoiceDocumentService::class)->renderHtml($approved);
    expect($html)->toContain('TAX INVOICE')
        ->and($html)->not->toContain('PROFORMA INVOICE')
        ->and($approved->invoice_number)->not->toBeNull()
        ->and($approved->invoice_number)->not->toStartWith('PI/');

    Mail::fake();
    $emailed = app(SubscriptionInvoiceDocumentService::class)->dispatchEmail($approved);
    expect($emailed->activated_at)->toBeNull()
        ->and($emailed->email_status)->toBeIn(['sent', 'failed']);

    $after = CompanySubscription::query()->where('company_id', $setup['company']->id)->get();
    expect($after->pluck('status')->all())->toBe($before)
        ->and($after->where('status', 'active')->whereNotNull('paid_through_date')->count())->toBe(0);
});

test('partial and unverified payments do not activate and outstanding ignores uncleared funds', function () {
    $setup = invoiceFirstSetup();
    $invoice = app(SubscriptionInvoiceIssuanceService::class)->create($setup['admin'], invoiceFirstPayload($setup));
    $payments = app(SubscriptionInvoiceCollectionService::class);
    $half = bcdiv((string) $invoice->amount, '2', 2);

    $recorded = $payments->record($setup['admin'], $invoice, [
        'payment_mode' => 'upi',
        'platform_billing_profile_id' => $setup['profile']->id,
        'payment_date' => '2026-12-24',
        'amount' => $half,
        'transaction_reference' => 'UPI-PARTIAL-1',
    ]);

    $invoice = $invoice->fresh();
    expect($invoice->payment_status)->toBe(SubscriptionInvoice::PAYMENT_UNPAID)
        ->and($invoice->received_amount)->toBe('0.00')
        ->and($recorded->verification_status)->toBe(SubscriptionInvoicePayment::STATUS_PENDING_VERIFICATION);

    $payments->verify($setup['admin'], $recorded, confirmFundsReceived: true);
    $invoice = $invoice->fresh();
    expect($invoice->payment_status)->toBe(SubscriptionInvoice::PAYMENT_PARTIALLY_PAID)
        ->and($invoice->activated_at)->toBeNull()
        ->and(CompanySubscription::query()->where('company_id', $setup['company']->id)->where('status', 'active')->whereNotNull('paid_through_date')->exists())->toBeFalse();
});

test('full verified payment activates from the invoice date and does not create a second invoice', function () {
    $setup = invoiceFirstSetup();
    $invoice = app(SubscriptionInvoiceIssuanceService::class)->create($setup['admin'], invoiceFirstPayload($setup));
    $approved = invoiceFirstApprove($setup, $invoice);
    $payments = app(SubscriptionInvoiceCollectionService::class);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-28 11:00:00', 'Asia/Kolkata'));

    $first = $payments->record($setup['admin'], $approved, [
        'payment_mode' => 'neft',
        'platform_billing_profile_id' => $setup['profile']->id,
        'payment_date' => '2026-12-28',
        'amount' => $approved->amount,
        'transaction_reference' => 'UTR-FULL-1',
    ]);
    $updated = $payments->verify($setup['admin'], $first, confirmFundsReceived: true);

    expect($updated->payment_status)->toBe(SubscriptionInvoice::PAYMENT_PAID)
        ->and($updated->activated_at)->not->toBeNull()
        ->and($updated->id)->toBe($approved->id)
        ->and($updated->invoice_number)->toBe($approved->invoice_number);

    $subscription = CompanySubscription::query()
        ->where('company_id', $setup['company']->id)
        ->where('status', 'active')
        ->first();
    expect($subscription)->not->toBeNull()
        ->and($subscription->paid_through_date?->toDateString() ?? $subscription->common_renewal_date?->toDateString())->toBe('2027-12-23');

    $invoiceCount = SubscriptionInvoice::query()->where('company_id', $setup['company']->id)->count();
    $again = $payments->activateIfReady($setup['admin'], $updated->fresh());
    expect($again->id)->toBe($updated->id)
        ->and(SubscriptionInvoice::query()->where('company_id', $setup['company']->id)->count())->toBe($invoiceCount);

    expect(fn () => $payments->record($setup['admin'], $updated->fresh(), [
        'payment_mode' => 'upi',
        'platform_billing_profile_id' => $setup['profile']->id,
        'payment_date' => '2026-12-28',
        'amount' => '10.00',
        'transaction_reference' => 'UTR-FULL-1',
    ]))->toThrow(SubscriptionDomainException::class);
});

test('late payment after the invoiced period does not grant active access', function () {
    $setup = invoiceFirstSetup();
    $invoice = app(SubscriptionInvoiceIssuanceService::class)->create(
        $setup['admin'],
        invoiceFirstPayload($setup),
    );
    $approved = invoiceFirstApprove($setup, $invoice);
    $payments = app(SubscriptionInvoiceCollectionService::class);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2028-01-02 11:00:00', 'Asia/Kolkata'));

    $recorded = $payments->record($setup['admin'], $approved, [
        'payment_mode' => 'upi',
        'platform_billing_profile_id' => $setup['profile']->id,
        'payment_date' => '2028-01-02',
        'amount' => $approved->amount,
        'transaction_reference' => 'UPI-LATE-1',
    ]);
    $updated = $payments->verify($setup['admin'], $recorded, confirmFundsReceived: true);

    expect($updated->payment_status)->toBe(SubscriptionInvoice::PAYMENT_PAID)
        ->and($updated->activated_at)->toBeNull()
        ->and(CompanySubscription::query()->where('company_id', $setup['company']->id)->where('status', 'active')->whereNotNull('paid_through_date')->exists())->toBeFalse();
});

test('backdated invoice-first issuance uses the invoice date as the subscription start', function () {
    $setup = invoiceFirstSetup();
    $invoice = app(SubscriptionInvoiceIssuanceService::class)->create(
        $setup['admin'],
        invoiceFirstPayload($setup, [
            'invoice_date' => '2026-12-20',
            'remarks' => 'Authorized backdated annual invoice.',
        ]),
    );

    expect($invoice->invoice_date?->toDateString())->toBe('2026-12-20')
        ->and($invoice->service_period_start?->toDateString())->toBe('2026-12-20')
        ->and($invoice->service_period_end?->toDateString())->toBe('2027-12-19');
});

test('invoice-first accounting posts the receivable on the invoice date and receipts on payment dates', function () {
    $setup = invoiceFirstSetup();
    $accounting = SubscriptionAddon::query()->where('code', 'accounting')->firstOrFail();
    $invoice = app(SubscriptionInvoiceIssuanceService::class)->create(
        $setup['admin'],
        invoiceFirstPayload($setup, ['addon_ids' => [$accounting->id]]),
    );
    $approved = invoiceFirstApprove($setup, $invoice);

    $paymentLink = AccountingPostingLink::query()
        ->where('source_id', $approved->id)
        ->where('posting_purpose', 'customer_subscription_payment')
        ->first();

    expect($paymentLink)->toBeNull();

    $payments = app(SubscriptionInvoiceCollectionService::class);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-28 11:00:00', 'Asia/Kolkata'));
    $recorded = $payments->record($setup['admin'], $approved, [
        'payment_mode' => 'neft',
        'platform_billing_profile_id' => $setup['profile']->id,
        'payment_date' => '2026-12-28',
        'amount' => $approved->amount,
        'transaction_reference' => 'UTR-ACC-1',
    ]);
    $payments->verify($setup['admin'], $recorded, confirmFundsReceived: true);

    $receipt = AccountingPostingLink::query()
        ->where('source_id', $approved->id)
        ->where('posting_purpose', 'sub_rcpt:'.$recorded->id)
        ->first();
    expect($receipt)->not->toBeNull()
        ->and(AccountingPostingLink::query()->where('source_id', $approved->id)->where('posting_purpose', 'customer_subscription_expense')->count())->toBe(1);

    app(OperationalAccountingPoster::class)->postSubscriptionExpenseForCustomer(
        $approved->fresh() ?? $approved,
        $setup['company'],
        $setup['owner'],
    );
    expect(AccountingPostingLink::query()->where('source_id', $approved->id)->where('posting_purpose', 'customer_subscription_expense')->count())->toBe(1);
});

test('payment-first direct payment still activates and queues one pending tax invoice', function () {
    $setup = invoiceFirstSetup();
    $service = app(DirectSubscriptionPaymentService::class);
    $recorded = $service->record(
        actor: $setup['admin'],
        company: $setup['company'],
        quoteInput: [
            'plan_ids' => [$setup['plan']->id],
            'addon_ids' => [],
            'tenure' => 'yearly',
        ],
        paymentInput: [
            'payment_mode' => 'upi',
            'platform_billing_profile_id' => $setup['profile']->id,
            'payment_date' => '2026-12-24',
            'subscription_start_date' => '2026-12-24',
            'invoice_date' => '2026-12-24',
            'transaction_reference' => 'UPI-PAYFIRST-1',
            'remark' => 'Funds received for payment-first compatibility.',
            'activate_immediately' => false,
            'confirm_funds_received' => false,
        ],
    );
    $service->verifyAndActivate($setup['admin'], $recorded['receipt']->fresh(), confirmFundsReceived: true);

    $invoices = SubscriptionInvoice::query()->where('company_id', $setup['company']->id)->get();
    expect($invoices)->toHaveCount(1)
        ->and($invoices->first()?->collection_mode)->toBe(SubscriptionInvoice::COLLECTION_PAYMENT_FIRST)
        ->and($invoices->first()?->payment_status)->toBe(SubscriptionInvoice::PAYMENT_PAID)
        ->and(CompanySubscription::query()->where('company_id', $setup['company']->id)->where('status', 'active')->whereNotNull('paid_through_date')->exists())->toBeTrue();
});

test('duplicate transaction references are rejected and cancellation requires a remark', function () {
    $setup = invoiceFirstSetup();
    $issuance = app(SubscriptionInvoiceIssuanceService::class);
    $payments = app(SubscriptionInvoiceCollectionService::class);
    $invoice = $issuance->create($setup['admin'], invoiceFirstPayload($setup));

    $payments->record($setup['admin'], $invoice, [
        'payment_mode' => 'upi',
        'platform_billing_profile_id' => $setup['profile']->id,
        'payment_date' => '2026-12-24',
        'amount' => '100.00',
        'transaction_reference' => 'UPI-DUP-1',
    ]);

    expect(fn () => $payments->record($setup['admin'], $invoice->fresh(), [
        'payment_mode' => 'upi',
        'platform_billing_profile_id' => $setup['profile']->id,
        'payment_date' => '2026-12-24',
        'amount' => '50.00',
        'transaction_reference' => 'UPI-DUP-1',
    ]))->toThrow(SubscriptionDomainException::class);

    expect(fn () => $issuance->cancel($setup['admin'], $invoice->fresh(), 'no'))
        ->toThrow(SubscriptionDomainException::class);
});

test('pending invoices cannot be edited after a payment is recorded', function () {
    $setup = invoiceFirstSetup();
    $issuance = app(SubscriptionInvoiceIssuanceService::class);
    $payments = app(SubscriptionInvoiceCollectionService::class);
    $invoice = $issuance->create($setup['admin'], invoiceFirstPayload($setup));

    $payments->record($setup['admin'], $invoice, [
        'payment_mode' => 'upi',
        'platform_billing_profile_id' => $setup['profile']->id,
        'payment_date' => '2026-12-24',
        'amount' => '100.00',
        'transaction_reference' => 'UPI-LOCK-1',
    ]);

    expect(fn () => $issuance->update($setup['admin'], $invoice->fresh(), invoiceFirstPayload($setup, [
        'remarks' => 'Trying to change the agreed amount.',
    ])))->toThrow(SubscriptionDomainException::class);
});

test('cheque payments cannot be verified until clearance and prospect leads stay unconverted', function () {
    $setup = invoiceFirstSetup();
    $lead = Lead::factory()->create([
        'company_name' => 'Prospect Haulage',
        'created_by_user_id' => $setup['admin']->id,
        'state' => 'Maharashtra',
    ]);
    $invoice = app(SubscriptionInvoiceIssuanceService::class)->create($setup['admin'], invoiceFirstPayload($setup, [
        'customer_company' => null,
        'crm_lead' => $lead->id,
        'customer_name' => 'Prospect Haulage',
        'state_id' => State::query()->where('code', 'MH')->value('id'),
    ]));

    expect($lead->fresh()->status->value)->not->toBe('converted')
        ->and($invoice->company_id)->toBeNull();

    $payments = app(SubscriptionInvoiceCollectionService::class);
    $cheque = $payments->record($setup['admin'], $invoice, [
        'payment_mode' => 'cheque',
        'platform_billing_profile_id' => $setup['profile']->id,
        'payment_date' => '2026-12-24',
        'amount' => $invoice->amount,
        'cheque_number' => 'CHQ1001',
    ]);

    expect(fn () => $payments->verify($setup['admin'], $cheque, confirmFundsReceived: true))
        ->toThrow(SubscriptionDomainException::class);

    $verified = $payments->verify($setup['admin'], $cheque->fresh(), confirmFundsReceived: true, chequeClearedOn: '2026-12-24');
    expect($verified->payment_status)->toBe(SubscriptionInvoice::PAYMENT_PAID)
        ->and($verified->activated_at)->toBeNull()
        ->and($lead->fresh()->status->value)->not->toBe('converted');
});

test('complete payment before approval does not activate until the tax invoice is approved', function () {
    $setup = invoiceFirstSetup();
    $invoice = app(SubscriptionInvoiceIssuanceService::class)->create($setup['admin'], invoiceFirstPayload($setup));
    $payments = app(SubscriptionInvoiceCollectionService::class);

    $recorded = $payments->record($setup['admin'], $invoice, [
        'payment_mode' => 'upi',
        'platform_billing_profile_id' => $setup['profile']->id,
        'payment_date' => '2026-12-24',
        'amount' => $invoice->amount,
        'transaction_reference' => 'UPI-PREAPPROVE-1',
    ]);
    $paid = $payments->verify($setup['admin'], $recorded, confirmFundsReceived: true);

    expect($paid->payment_status)->toBe(SubscriptionInvoice::PAYMENT_PAID)
        ->and($paid->activated_at)->toBeNull()
        ->and(CompanySubscription::query()->where('company_id', $setup['company']->id)->where('status', 'active')->whereNotNull('paid_through_date')->exists())->toBeFalse();

    $approved = invoiceFirstApprove($setup, $paid->fresh() ?? $paid);
    $activated = $payments->activateIfReady($setup['admin'], $approved);

    expect($activated->activated_at)->not->toBeNull()
        ->and($activated->invoice_number)->toBe($approved->invoice_number)
        ->and(SubscriptionInvoice::query()->where('company_id', $setup['company']->id)->count())->toBe(1);
});

test('a second open invoice cannot overlap the same subscription period', function () {
    $setup = invoiceFirstSetup();
    $issuance = app(SubscriptionInvoiceIssuanceService::class);
    $issuance->create($setup['admin'], invoiceFirstPayload($setup));

    expect(fn () => $issuance->create($setup['admin'], invoiceFirstPayload($setup)))
        ->toThrow(SubscriptionDomainException::class);
});

test('internal admin can open the invoice register and print an approved tax invoice', function () {
    $setup = invoiceFirstSetup();
    $invoice = app(SubscriptionInvoiceIssuanceService::class)->create(
        $setup['admin'],
        invoiceFirstPayload($setup),
    );
    $approved = invoiceFirstApprove($setup, $invoice);

    $this->actingAs($setup['admin'])
        ->get(route('admin.subscription-invoices'))
        ->assertOk();

    $this->actingAs($setup['admin'])
        ->get(route('admin.pre-invoices.index'))
        ->assertRedirect(route('admin.subscription-invoices'));

    $this->actingAs($setup['admin'])
        ->get(route('admin.subscription-invoices.download', ['invoice' => $approved, 'print' => 1]))
        ->assertOk()
        ->assertSee('TAX INVOICE', false);
});
