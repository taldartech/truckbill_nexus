<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Subscription\Billing\SubscriptionPreInvoiceDocumentService;
use App\Domains\Subscription\Billing\SubscriptionPreInvoicePaymentService;
use App\Domains\Subscription\Billing\SubscriptionPreInvoiceService;
use App\Domains\Subscription\Catalogue\SubscriptionCatalogueAdminService;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Models\City;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\Crm\Lead;
use App\Models\GstRate;
use App\Models\PlatformBillingProfile;
use App\Models\State;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPreInvoice;
use App\Models\SubscriptionPreInvoicePayment;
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
    preInvoiceSeedBilling();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function preInvoiceSeedBilling(): void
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
function preInvoiceSetup(): array
{
    $admin = User::factory()->superAdmin()->create([
        'password' => Hash::make('secret-123'),
        'email_verified_at' => now(),
    ]);
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('secret-123'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Pre Invoice Logistics');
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
function preInvoicePayload(array $setup, array $overrides = []): array
{
    return array_merge([
        'customer_company' => $setup['company']->id ?? null,
        'customer_name' => $setup['company']->name ?? 'Prospect Transport',
        'billing_address' => '12 Market Road',
        'email' => 'accounts@preinvoice.test',
        'contact_number' => '9876500001',
        'plan_ids' => [$setup['plan']->id],
        'addon_ids' => [],
        'tenure' => 'yearly',
        'pre_invoice_date' => '2026-12-24',
        'platform_billing_profile_id' => $setup['profile']->id,
        'terms' => 'Fees are payable in advance.',
        'remarks' => 'Pre-invoice for annual subscription.',
    ], $overrides);
}

test('creating and sending a pre-invoice does not activate a subscription', function () {
    $setup = preInvoiceSetup();
    $before = CompanySubscription::query()->where('company_id', $setup['company']->id)->pluck('status')->all();

    $preInvoice = app(SubscriptionPreInvoiceService::class)->create(
        $setup['admin'],
        preInvoicePayload($setup),
        finalize: true,
    );

    expect($preInvoice->pre_invoice_number)->toBe('PI/26-27/0001')
        ->and($preInvoice->status)->toBe(SubscriptionPreInvoice::STATUS_AWAITING_PAYMENT)
        ->and($preInvoice->activated_at)->toBeNull();

    $html = app(SubscriptionPreInvoiceDocumentService::class)->renderHtml($preInvoice);
    expect($html)->toContain('PROFORMA INVOICE')
        ->and($html)->toContain('Subscription validity begins upon successful payment verification.')
        ->and($html)->not->toContain('fallback');

    Mail::fake();
    $emailed = app(SubscriptionPreInvoiceDocumentService::class)->dispatchEmail($setup['admin'], $preInvoice);
    expect($emailed->status)->toBe(SubscriptionPreInvoice::STATUS_AWAITING_PAYMENT);

    $after = CompanySubscription::query()->where('company_id', $setup['company']->id)->get();
    expect($after->pluck('status')->all())->toBe($before)
        ->and($after->where('status', 'active')->whereNotNull('paid_through_date')->count())->toBe(0);
});

test('partial and unverified payments do not activate and outstanding ignores uncleared funds', function () {
    $setup = preInvoiceSetup();
    $service = app(SubscriptionPreInvoiceService::class);
    $payments = app(SubscriptionPreInvoicePaymentService::class);
    $preInvoice = $service->create($setup['admin'], preInvoicePayload($setup), finalize: true);
    $half = bcdiv((string) $preInvoice->total_amount, '2', 2);

    $recorded = $payments->record($setup['admin'], $preInvoice, [
        'payment_mode' => 'upi',
        'platform_billing_profile_id' => $setup['profile']->id,
        'payment_date' => '2026-12-24',
        'amount' => $half,
        'transaction_reference' => 'UPI-PARTIAL-1',
    ]);

    $preInvoice = $preInvoice->fresh();
    expect($preInvoice->status)->toBe(SubscriptionPreInvoice::STATUS_AWAITING_PAYMENT)
        ->and($preInvoice->received_amount)->toBe('0.00')
        ->and($recorded->verification_status)->toBe(SubscriptionPreInvoicePayment::STATUS_PENDING_VERIFICATION);

    $payments->verify($setup['admin'], $recorded, confirmFundsReceived: true);
    $preInvoice = $preInvoice->fresh();
    expect($preInvoice->status)->toBe(SubscriptionPreInvoice::STATUS_PARTIALLY_PAID)
        ->and($preInvoice->activated_at)->toBeNull()
        ->and(CompanySubscription::query()->where('company_id', $setup['company']->id)->where('status', 'active')->whereNotNull('paid_through_date')->exists())->toBeFalse();
});

test('full verified payment activates from payment date and creates one final invoice', function () {
    $setup = preInvoiceSetup();
    $service = app(SubscriptionPreInvoiceService::class);
    $payments = app(SubscriptionPreInvoicePaymentService::class);
    $preInvoice = $service->create($setup['admin'], preInvoicePayload($setup), finalize: true);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-28 11:00:00', 'Asia/Kolkata'));

    $first = $payments->record($setup['admin'], $preInvoice, [
        'payment_mode' => 'neft',
        'platform_billing_profile_id' => $setup['profile']->id,
        'payment_date' => '2026-12-28',
        'amount' => $preInvoice->total_amount,
        'transaction_reference' => 'UTR-FULL-1',
    ]);
    $updated = $payments->verify($setup['admin'], $first, confirmFundsReceived: true);

    expect($updated->status)->toBe(SubscriptionPreInvoice::STATUS_PAID)
        ->and($updated->activated_at)->not->toBeNull()
        ->and($updated->final_invoice_id)->not->toBeNull();

    $subscription = CompanySubscription::query()
        ->where('company_id', $setup['company']->id)
        ->where('status', 'active')
        ->first();
    expect($subscription)->not->toBeNull()
        ->and($subscription->activated_at?->timezone('Asia/Kolkata')->toDateString())->toBe('2026-12-28')
        ->and($subscription->paid_through_date?->toDateString() ?? $subscription->common_renewal_date?->toDateString())->toBe('2027-12-27');

    $invoiceCount = SubscriptionInvoice::query()->where('company_id', $setup['company']->id)->count();
    $again = $payments->activateIfReady($setup['admin'], $updated->fresh());
    expect($again->final_invoice_id)->toBe($updated->final_invoice_id)
        ->and(SubscriptionInvoice::query()->where('company_id', $setup['company']->id)->count())->toBe($invoiceCount);

    expect(fn () => $payments->record($setup['admin'], $updated->fresh(), [
        'payment_mode' => 'upi',
        'platform_billing_profile_id' => $setup['profile']->id,
        'payment_date' => '2026-12-28',
        'amount' => '10.00',
        'transaction_reference' => 'UTR-FULL-1',
    ]))->toThrow(SubscriptionDomainException::class);

    $invoice = SubscriptionInvoice::query()->whereKey($updated->final_invoice_id)->first();
    expect($invoice)->not->toBeNull()
        ->and($invoice->amount)->toBe((string) $updated->total_amount)
        ->and($invoice->pricing_snapshot['pre_invoice_id'] ?? null)->toBe($updated->id);
});

test('duplicate transaction references are rejected and cancellation requires a remark', function () {
    $setup = preInvoiceSetup();
    $service = app(SubscriptionPreInvoiceService::class);
    $payments = app(SubscriptionPreInvoicePaymentService::class);
    $preInvoice = $service->create($setup['admin'], preInvoicePayload($setup), finalize: true);

    $payments->record($setup['admin'], $preInvoice, [
        'payment_mode' => 'upi',
        'platform_billing_profile_id' => $setup['profile']->id,
        'payment_date' => '2026-12-24',
        'amount' => '100.00',
        'transaction_reference' => 'UPI-DUP-1',
    ]);

    expect(fn () => $payments->record($setup['admin'], $preInvoice->fresh(), [
        'payment_mode' => 'upi',
        'platform_billing_profile_id' => $setup['profile']->id,
        'payment_date' => '2026-12-24',
        'amount' => '50.00',
        'transaction_reference' => 'UPI-DUP-1',
    ]))->toThrow(SubscriptionDomainException::class);

    expect(fn () => $service->cancel($setup['admin'], $preInvoice->fresh(), 'no'))
        ->toThrow(SubscriptionDomainException::class);

    $cancelled = $service->cancel($setup['admin'], $preInvoice->fresh(), 'Customer postponed the purchase.');
    expect($cancelled->status)->toBe(SubscriptionPreInvoice::STATUS_CANCELLED);
});

test('finalized pre-invoices cannot be edited after a payment is recorded', function () {
    $setup = preInvoiceSetup();
    $service = app(SubscriptionPreInvoiceService::class);
    $payments = app(SubscriptionPreInvoicePaymentService::class);
    $preInvoice = $service->create($setup['admin'], preInvoicePayload($setup), finalize: true);

    $payments->record($setup['admin'], $preInvoice, [
        'payment_mode' => 'upi',
        'platform_billing_profile_id' => $setup['profile']->id,
        'payment_date' => '2026-12-24',
        'amount' => '100.00',
        'transaction_reference' => 'UPI-LOCK-1',
    ]);

    expect(fn () => $service->update($setup['admin'], $preInvoice->fresh(), preInvoicePayload($setup, [
        'remarks' => 'Trying to change the agreed amount.',
    ])))->toThrow(SubscriptionDomainException::class);
});

test('cheque payments cannot be verified until clearance and prospect leads stay unconverted', function () {
    $setup = preInvoiceSetup();
    $lead = Lead::factory()->create([
        'company_name' => 'Prospect Haulage',
        'created_by_user_id' => $setup['admin']->id,
        'state' => 'Maharashtra',
    ]);
    $service = app(SubscriptionPreInvoiceService::class);
    $payments = app(SubscriptionPreInvoicePaymentService::class);

    $preInvoice = $service->create($setup['admin'], preInvoicePayload($setup, [
        'customer_company' => null,
        'crm_lead' => $lead->id,
        'customer_name' => 'Prospect Haulage',
        'state_id' => State::query()->where('code', 'MH')->value('id'),
    ]), finalize: true);

    expect($lead->fresh()->status->value)->not->toBe('converted')
        ->and($preInvoice->company_id)->toBeNull();

    $cheque = $payments->record($setup['admin'], $preInvoice, [
        'payment_mode' => 'cheque',
        'platform_billing_profile_id' => $setup['profile']->id,
        'payment_date' => '2026-12-24',
        'amount' => $preInvoice->total_amount,
        'cheque_number' => 'CHQ1001',
    ]);

    expect(fn () => $payments->verify($setup['admin'], $cheque, confirmFundsReceived: true))
        ->toThrow(SubscriptionDomainException::class);

    $verified = $payments->verify($setup['admin'], $cheque->fresh(), confirmFundsReceived: true, chequeClearedOn: '2026-12-24');
    expect($verified->status)->toBe(SubscriptionPreInvoice::STATUS_PAID)
        ->and($verified->activated_at)->toBeNull()
        ->and($lead->fresh()->status->value)->not->toBe('converted');
});

test('internal admin can open the pre-invoice register and print a proforma', function () {
    $setup = preInvoiceSetup();
    $preInvoice = app(SubscriptionPreInvoiceService::class)->create(
        $setup['admin'],
        preInvoicePayload($setup),
        finalize: true,
    );

    $this->actingAs($setup['admin'])
        ->get(route('admin.pre-invoices.index'))
        ->assertOk();

    $this->actingAs($setup['admin'])
        ->get(route('admin.pre-invoices.print', $preInvoice))
        ->assertOk()
        ->assertSee('PROFORMA INVOICE', false);

    $pdf = $this->actingAs($setup['admin'])
        ->get(route('admin.pre-invoices.download', $preInvoice));
    expect($pdf->status())->toBeIn([200, 503])
        ->and($pdf->headers->get('content-type'))->not->toContain('text/html');
});
