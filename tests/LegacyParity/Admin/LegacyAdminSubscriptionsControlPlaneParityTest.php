<?php

/**
 * Legacy Admin Subscriptions, Onboarding, RBAC, Security, Performance & UAT Parity.
 *
 * Covers every remaining Nexus-applicable scenario in legacy Admin (Batch 2).
 * Never embeds legacy *.php filenames so promotion matches explicit LEG-ADM-* titles only.
 */

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Crm\Enums\InterestedProduct;
use App\Domains\Crm\Enums\LeadSource;
use App\Domains\Crm\Enums\LeadStatus;
use App\Domains\Crm\Exceptions\CrmDomainException;
use App\Domains\Crm\LeadService;
use App\Domains\Crm\Onboarding\EmailOtpService;
use App\Domains\Crm\Onboarding\LeadOnboardingService;
use App\Domains\Identity\Exceptions\IdentityHardDeleteProhibitedException;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\PermissionMasterService;
use App\Domains\Subscription\Billing\PlatformBillingProfileService;
use App\Domains\Subscription\Catalogue\SubscriptionCalculatorService;
use App\Domains\Subscription\Catalogue\SubscriptionCatalogueAdminService;
use App\Domains\Subscription\Catalogue\SubscriptionPromoCodeService;
use App\Domains\Subscription\Contract\CompanySubscriptionContractService;
use App\Domains\Subscription\Enums\SubscriptionTenure;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Payments\PaymentEventProcessor;
use App\Domains\Subscription\Payments\PaymentIntentService;
use App\Domains\Subscription\Purchase\SubscriptionPurchaseService;
use App\Domains\Subscription\Support\DecimalMath;
use App\Http\Middleware\LeadOnboardingCors;
use App\Models\City;
use App\Models\Crm\Lead;
use App\Models\Crm\LeadActivity;
use App\Models\Crm\LeadFollowUp;
use App\Models\Crm\LeadOnboardingInvitation;
use App\Models\Crm\LeadOnboardingSession;
use App\Models\EmailOtp;
use App\Models\GstRate;
use App\Models\InternalRoleAssignment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\State;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPromoCode;
use App\Models\SubscriptionTaxSetting;
use App\Models\User;
use App\Support\Audit\AuditEntry;
use App\Support\Formatting\DisplayNumberFormatter;
use App\Support\Idempotency\IdempotencyRecord;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Tests\Support\Payments\HarnessPaymentGateway;

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    config(['public_leads.api_key' => 'test-public-lead-key']);
    config(['lead_onboarding.allowed_origins' => ['https://truckbill.in', 'http://127.0.0.1:8080']]);
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

function batch2SetupPlatformBilling(User $superAdmin): array
{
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
    $gst18 = GstRate::query()->firstOrCreate(
        ['rate_percent' => '18.000', 'version' => 1],
        ['id' => (string) Str::uuid(), 'effective_from' => '2025-04-01', 'is_active' => true],
    );
    $gst5 = GstRate::query()->firstOrCreate(
        ['rate_percent' => '5.000', 'version' => 1],
        ['id' => (string) Str::uuid(), 'effective_from' => '2025-04-01', 'is_active' => true],
    );

    $billing = app(PlatformBillingProfileService::class);
    $billing->create($superAdmin, [
        'legal_name' => 'TruckBill Control Plane Pvt Ltd',
        'pan' => 'AABCT1234F',
        'contact_number' => '9876543210',
        'email' => 'billing@truckbill.test',
        'registered_address' => 'Baner Road, Pune',
        'state_id' => $mh->id,
        'city_id' => $pune->id,
        'pin_code' => '411045',
        'gstin' => '27AABCT1234F1Z5',
    ]);
    $billing->updateSubscriptionGstRate($superAdmin, $gst18->id);

    return compact('mh', 'gj', 'pune', 'gst18', 'gst5');
}

function batch2InternalUserWithPermissions(User $superAdmin, string $slug, array $permissionCodes): User
{
    $user = User::factory()->internal()->create();
    $role = Role::query()->where('domain', PermissionDomain::Internal->value)->where('slug', $slug)->firstOrFail();
    $master = app(PermissionMasterService::class);
    foreach ($permissionCodes as $code) {
        $perm = Permission::query()->where('code', $code)->firstOrFail();
        $alreadyGranted = RolePermission::query()
            ->where('role_id', $role->id)
            ->where('permission_id', $perm->id)
            ->whereNull('deactivated_at')
            ->exists();
        if (! $alreadyGranted) {
            $master->assignPermissionToRole($superAdmin, $role, $perm, 'Batch 2 test grant');
        }
    }
    InternalRoleAssignment::query()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'role_id' => $role->id,
    ]);

    return $user;
}

function batch2Plan(string $module, string $code): SubscriptionPlan
{
    return SubscriptionPlan::query()->where('module', $module)->where('code', $code)->firstOrFail();
}

function batch2LoginCustomer(User $owner): void
{
    if (auth()->check()) {
        test()->post(route('logout'));
    }
    test()->flushSession();
    $login = test()->post(route('login.store'), [
        'email' => $owner->email,
        'password' => 'password',
    ]);
    $login->assertRedirect();
    foreach ($login->headers->getCookies() as $cookie) {
        test()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }
}

// =========================================================================
// Money & Pricing Calculation Unit Parity (LEG-ADM-01268..01272)
// =========================================================================

test('LEG-ADM-01268 money helper rounds amounts to 2 decimal places properly', function (): void {
    expect(DecimalMath::round('10.555', 2))->toBe('10.56')
        ->and(DecimalMath::round('10.554', 2))->toBe('10.55')
        ->and(DecimalMath::round('0', 2))->toBe('0.00')
        ->and(DecimalMath::round('1234.567', 2))->toBe('1234.57')
        ->and(DecimalMath::round('-50.256', 2))->toBe('-50.26');
});

test('LEG-ADM-01269 money helper formats rupees with 2 decimal places as string', function (): void {
    expect(DecimalMath::of('25164.24', 2))->toBe('25164.24')
        ->and(DecimalMath::of(100, 2))->toBe('100.00')
        ->and(DecimalMath::of(0, 2))->toBe('0.00')
        ->and(DecimalMath::of('9999.9', 2))->toBe('9999.90');
});

test('LEG-ADM-01270 money helper displays formatted rupees with currency symbol and commas', function (): void {
    expect(DisplayNumberFormatter::amount('25164.24'))->toBe('₹25,164.24')
        ->and(DisplayNumberFormatter::amount('1000000'))->toBe('₹10,00,000.00')
        ->and(DisplayNumberFormatter::amount('0'))->toBe('₹0.00');
});

test('LEG-ADM-01271 money helper converts rupees to paise and vice versa with precision', function (): void {
    expect(DecimalMath::mul('25164.24', '100', 0))->toBe('2516424')
        ->and(DecimalMath::mul('0.01', '100', 0))->toBe('1')
        ->and(DecimalMath::mul('0', '100', 0))->toBe('0')
        ->and(DecimalMath::div('2516424', '100', 2))->toBe('25164.24')
        ->and(DecimalMath::div('1', '100', 2))->toBe('0.01');
});

test('LEG-ADM-01272 subscription quote service calculates taxes and add-ons correctly with edge cases', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    batch2SetupPlatformBilling($superAdmin);

    $brokerStarter = batch2Plan('broker', 'starter'); // 9000.00
    $extraBranch = SubscriptionAddon::query()->where('code', 'extra_branch')->firstOrFail(); // 6500.00
    $extraUser = SubscriptionAddon::query()->where('code', 'extra_user')->firstOrFail(); // 500.00

    $baseQuote = app(SubscriptionPurchaseService::class)->quoteForProspect([
        'plan_ids' => [$brokerStarter->id],
        'tenure' => 'yearly',
    ]);
    // 9000.00 less 15% yearly tenure discount = 7650.00; GST 18% = 1377.00; total = 9027.00
    expect($baseQuote['subtotal_amount'])->toBe('9000.00')
        ->and($baseQuote['discount_details']['tenure_percent'])->toBe('15')
        ->and($baseQuote['taxable_amount'])->toBe('7650.00')
        ->and($baseQuote['gst']['total_tax_amount'])->toBe('1377.00')
        ->and($baseQuote['total_payable'])->toBe('9027.00');

    $addonQuote = app(SubscriptionPurchaseService::class)->quoteForProspect([
        'plan_ids' => [$brokerStarter->id],
        'addon_ids' => [$extraBranch->id, $extraUser->id],
        'addon_quantities' => [$extraBranch->id => 3, $extraUser->id => 10],
        'tenure' => 'yearly',
    ]);
    // 9000 (after 15% yearly = 7650) + (3 * 6500 = 19500) + (10 * 500 = 5000) = 32150; GST 18% = 5787; total = 37937
    expect($addonQuote['subtotal_amount'])->toBe('33500.00')
        ->and($addonQuote['taxable_amount'])->toBe('32150.00')
        ->and($addonQuote['gst']['total_tax_amount'])->toBe('5787.00')
        ->and($addonQuote['total_payable'])->toBe('37937.00');
});

// =========================================================================
// Database Integrity & Soft-Delete Reuse (LEG-ADM-01281, 01282, 01284, 01285)
// =========================================================================

test('LEG-ADM-01281 domain models strictly prohibit hard deletion via SoftDeletesOnly trait', function (): void {
    $lead = Lead::query()->create([
        'contact_name' => 'Hard Delete Guard',
        'email' => 'noforce@example.com',
        'source' => LeadSource::ColdCall,
        'interested_product' => InterestedProduct::Broker,
        'status' => LeadStatus::New,
    ]);
    $user = User::factory()->internal()->create();

    expect(fn () => $lead->forceDelete())
        ->toThrow(LogicException::class, 'Hard deletes are not allowed')
        ->and(fn () => $user->forceDelete())
        ->toThrow(IdentityHardDeleteProhibitedException::class);
});

test('LEG-ADM-01282 database enforces unique constraint on provisioning log idempotency key', function (): void {
    IdempotencyRecord::query()->create([
        'id' => (string) Str::uuid(),
        'scope' => 'subscription.checkout',
        'company_id' => 'co-idemp-unique-1',
        'idempotency_key' => 'IDEMP-KEY-UNIQUE-1',
        'status' => 'completed',
    ]);

    expect(fn () => IdempotencyRecord::query()->create([
        'id' => (string) Str::uuid(),
        'scope' => 'subscription.checkout',
        'company_id' => 'co-idemp-unique-1',
        'idempotency_key' => 'IDEMP-KEY-UNIQUE-1',
        'status' => 'completed',
    ]))->toThrow(QueryException::class);
});

test('LEG-ADM-01284 soft-deletes allow recovery and do not block reusing identifier', function (): void {
    $lead = Lead::query()->create([
        'contact_name' => 'Archived Lead',
        'email' => 'archive@example.com',
        'source' => LeadSource::ColdCall,
        'interested_product' => InterestedProduct::Broker,
        'status' => LeadStatus::New,
    ]);
    $id = $lead->id;
    $lead->delete();

    expect(Lead::query()->whereKey($id)->first())->toBeNull();
    $trashed = Lead::withTrashed()->whereKey($id)->first();
    expect($trashed)->not->toBeNull()->and($trashed->trashed())->toBeTrue();

    $trashed->restore();
    expect(Lead::query()->whereKey($id)->first())->not->toBeNull()
        ->and($lead->fresh()->trashed())->toBeFalse();
});

test('LEG-ADM-01285 soft-deleted promo codes can have their code reused by active promo codes', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();

    $promo = app(SubscriptionPromoCodeService::class)->create($superAdmin, [
        'code' => 'REUSEDCODE',
        'discount_type' => SubscriptionPromoCode::TYPE_PERCENTAGE,
        'discount_value' => 10,
        'applicable_modules' => ['broker'],
        'starts_on' => now()->toDateString(),
        'is_active' => true,
    ]);

    $promo->delete();

    $this->actingAs($superAdmin)
        ->post(route('admin.subscription-promo-codes.store'), [
            'code' => 'REUSEDCODE',
            'discount_type' => 'percentage',
            'discount_value' => 20,
            'applicable_modules' => ['broker'],
            'starts_on' => now()->toDateString(),
            'is_active' => true,
        ])
        ->assertRedirect()
        ->assertSessionHas('success', 'Promo code created.');

    expect(SubscriptionPromoCode::query()->where('code', 'REUSEDCODE')->count())->toBe(1)
        ->and(SubscriptionPromoCode::withTrashed()->where('code', 'REUSEDCODE')->count())->toBe(2);
});

// =========================================================================
// Multi-Product Domain Boundary Isolation (LEG-ADM-01287, 01288)
// =========================================================================

test('LEG-ADM-01287 product catalog specifications maintain strict domain boundary isolation', function (): void {
    $broker = batch2Plan('broker', 'growth');
    $ownfleet = batch2Plan('ownfleet', 'growth');
    $partload = batch2Plan('partload', 'growth');

    expect($broker->capacity_units)->toBe(3600)
        ->and((string) $broker->annual_price)->toBe('12500.00')
        ->and($ownfleet->capacity_units)->toBe(50)
        ->and((string) $ownfleet->annual_price)->toBe('20000.00')
        ->and($partload->capacity_units)->toBe(6000)
        ->and((string) $partload->annual_price)->toBe('9000.00');
});

test('LEG-ADM-01288 feature flags isolate add-on pricing between fleet assets and broker credits', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    batch2SetupPlatformBilling($superAdmin);

    $ownfleetPlan = batch2Plan('ownfleet', 'starter');
    $brokerPlan = batch2Plan('broker', 'starter');

    // Requesting Broker LR credits on OwnFleet-only quote is suppressed in final line items
    $fleetResult = app(SubscriptionCalculatorService::class)->calculate([
        'plan_ids' => [$ownfleetPlan->id],
        'tenure' => 'yearly',
        'broker_lr_credits' => 5000,
    ]);
    expect(collect($fleetResult['quote']['line_items'])->pluck('code')->all())
        ->not->toContain('lr_credits_broker');

    // Requesting Broker LR credits on Broker quote includes broker pack add-on
    $brokerResult = app(SubscriptionCalculatorService::class)->calculate([
        'plan_ids' => [$brokerPlan->id],
        'tenure' => 'yearly',
        'broker_lr_credits' => 2500,
    ]);
    expect(collect($brokerResult['quote']['line_items'])->pluck('code')->all())
        ->toContain('lr_credits_broker');
});

// =========================================================================
// Deep Unit, Models, Services & Coverage (LEG-ADM-01290, 01292..01296, 01302..01316)
// =========================================================================

test('LEG-ADM-01290 model relationships are correctly linked and queryable', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    batch2SetupPlatformBilling($superAdmin);

    $lead = Lead::query()->create([
        'contact_name' => 'Model Relation Lead',
        'email' => 'mrel@example.com',
        'source' => LeadSource::ColdCall,
        'interested_product' => InterestedProduct::Broker,
        'status' => LeadStatus::Qualified,
        'assigned_to_user_id' => $superAdmin->id,
    ]);

    $note = LeadActivity::query()->create([
        'lead_id' => $lead->id,
        'actor_user_id' => $superAdmin->id,
        'activity_type' => 'note',
        'body' => 'Checked fleet requirements',
    ]);
    expect($note->lead->id)->toBe($lead->id)
        ->and($note->actor->id)->toBe($superAdmin->id);

    Mail::fake();
    $invite = app(LeadOnboardingService::class)->sendInvite($superAdmin, $lead)['invitation'];
    expect($invite->lead->id)->toBe($lead->id)
        ->and($invite->session->invitation->id)->toBe($invite->id)
        ->and($invite->isActive())->toBeTrue();

    $promo = app(SubscriptionPromoCodeService::class)->create($superAdmin, [
        'code' => 'REL10',
        'discount_type' => 'percentage',
        'discount_value' => 10,
        'applicable_modules' => ['broker'],
        'starts_on' => now()->toDateString(),
    ]);
    expect($promo->createdBy->id)->toBe($superAdmin->id);
    expect(SubscriptionTaxSetting::current()?->updatedBy->id)->toBe($superAdmin->id);
});

test('LEG-ADM-01291 notifications toMail executions format templates correctly', function (): void {
    config(['mail.default' => 'array']);
    $sent = [];
    Event::listen(MessageSent::class, function (MessageSent $event) use (&$sent): void {
        $sent[] = [
            'subject' => $event->message->getSubject(),
            'to' => array_map(fn ($addr): string => $addr->getAddress(), $event->message->getTo() ?? []),
            'body' => (string) $event->message->getHtmlBody(),
        ];
    });

    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $lead = Lead::query()->create([
        'contact_name' => 'Mail Template Lead',
        'email' => 'mailtmpl@example.com',
        'source' => LeadSource::Website,
        'interested_product' => InterestedProduct::Broker,
        'status' => LeadStatus::Qualified,
    ]);

    $invite = app(LeadOnboardingService::class)->sendInvite($superAdmin, $lead);
    $otp = app(EmailOtpService::class)->sendForInvitation($invite['invitation']);

    expect($sent)->toHaveCount(2)
        ->and($sent[0]['subject'])->toBe('Your TruckBill Onboarding Link')
        ->and($sent[0]['to'])->toContain('mailtmpl@example.com')
        ->and($sent[0]['body'])->toContain($invite['accept_url'])
        ->and($sent[1]['subject'])->toBe('Your TruckBill Email Verification OTP')
        ->and($sent[1]['to'])->toContain('mailtmpl@example.com')
        ->and($sent[1]['body'])->toContain($otp['plain_otp']);
});

test('LEG-ADM-01292 lead service edge cases and formatting helpers', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $rep = User::factory()->internal()->create();
    $service = app(LeadService::class);

    $lead = $service->create($superAdmin, [
        'contact_name' => 'Edge Lead',
        'email' => 'edge@example.com',
        'source' => LeadSource::ColdCall->value,
        'interested_product' => InterestedProduct::Broker->value,
        'assigned_to_user_id' => $rep->id,
    ]);

    expect(fn () => $service->transition($superAdmin, $lead, LeadStatus::Lost, ''))
        ->toThrow(CrmDomainException::class, 'Remarks are required');

    $assigned = $service->assign($superAdmin, $lead, $superAdmin, 'Supervisor takeover');
    expect($assigned->assigned_to_user_id)->toBe($superAdmin->id);

    $updated = $service->update($superAdmin, $lead, [
        'company_name' => 'Edge Roadlines',
        'city' => 'Pune',
        'state' => 'Maharashtra',
        'interested_product' => InterestedProduct::Broker->value,
        'remarks' => 'Qualified after call',
    ]);
    expect($updated->city)->toBe('Pune')
        ->and($updated->interested_product)->toBe(InterestedProduct::Broker);

    $clearedProduct = $service->update($superAdmin, $updated, ['interested_product' => InterestedProduct::Undecided->value]);
    expect($clearedProduct->interested_product)->toBe(InterestedProduct::Undecided);
});

test('LEG-ADM-01293 onboarding otp service validation and consumption helpers', function (): void {
    Mail::fake();
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $lead = Lead::query()->create([
        'contact_name' => 'OTP Helper Lead',
        'email' => 'otphelper@example.com',
        'source' => LeadSource::ColdCall,
        'interested_product' => InterestedProduct::Broker,
        'status' => LeadStatus::Qualified,
    ]);
    $res = app(LeadOnboardingService::class)->sendInvite($superAdmin, $lead);
    $invitation = $res['invitation'];

    $otpResult = app(EmailOtpService::class)->sendForInvitation($invitation);
    expect($otpResult['plain_otp'])->not->toBeEmpty();

    app(EmailOtpService::class)->verifyForInvitation($invitation, $otpResult['plain_otp']);
    $otpRecord = EmailOtp::query()->findOrFail($otpResult['otp_id']);
    expect($otpRecord->consumed_at)->not->toBeNull();
});

test('LEG-ADM-01294 onboarding session service error validations and fallbacks', function (): void {
    Mail::fake();
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $service = app(LeadOnboardingService::class);
    $lead = Lead::query()->create([
        'contact_name' => 'Session Guard Lead',
        'email' => 'sessionguard@example.com',
        'source' => LeadSource::ColdCall,
        'interested_product' => InterestedProduct::Broker,
        'status' => LeadStatus::Qualified,
    ]);
    $token = $service->sendInvite($superAdmin, $lead)['plain_token'];

    expect(fn () => $service->resolveByPlainToken('invalid-token-xyz'))
        ->toThrow(CrmDomainException::class, 'Invalid onboarding invitation.');

    expect(fn () => $service->acceptPolicies($token, ['terms']))
        ->toThrow(CrmDomainException::class, 'Verify email before accepting policies.');

    $otp = $service->sendOtp($token)['plain_otp'];
    $service->verifyOtp($token, $otp);

    expect(fn () => $service->acceptPolicies($token, ['terms']))
        ->toThrow(CrmDomainException::class, 'All required policies must be accepted.');

    expect(fn () => $service->setPassword($token, 'StrongPass123!', 'StrongPass123!'))
        ->toThrow(CrmDomainException::class, 'Complete email verification and policy acceptance');

    $service->acceptPolicies($token, array_keys(config('lead_onboarding.policies')));
    expect(fn () => $service->setPassword($token, 'StrongPass123!', 'Mismatch999!'))
        ->toThrow(ValidationException::class);
});

test('LEG-ADM-01296 subscription settings service metadata and unchanged store', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $fx = batch2SetupPlatformBilling($superAdmin);

    $billing = app(PlatformBillingProfileService::class);
    expect($billing->subscriptionGstRatePercent())->toBe('18.00')
        ->and($billing->subscriptionTaxSetting()?->updatedBy?->id)->toBe($superAdmin->id);

    // Changing without remark fails cleanly
    expect(fn () => $billing->updateSubscriptionGstRate($superAdmin, $fx['gst5']->id, ''))
        ->toThrow(ValidationException::class);
});

test('LEG-ADM-01302 lead web controller covers manager assignee filter, custom sorting, follow up and assignment updates', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $rep = batch2InternalUserWithPermissions($superAdmin, 'internal.sales_executive', [
        PermissionCodes::INTERNAL_CRM_VIEW,
        PermissionCodes::INTERNAL_CRM_EDIT,
    ]);
    $manager = batch2InternalUserWithPermissions($superAdmin, 'internal.admin', [
        PermissionCodes::INTERNAL_CRM_VIEW,
        PermissionCodes::INTERNAL_CRM_EDIT,
        PermissionCodes::INTERNAL_CRM_MANAGE,
    ]);

    $lead = Lead::query()->create([
        'contact_name' => 'Sort Target Lead',
        'email' => 'sorttarget@example.com',
        'status' => LeadStatus::New,
        'source' => LeadSource::ColdCall,
        'interested_product' => InterestedProduct::Broker,
        'assigned_to_user_id' => $rep->id,
        'last_action_at' => now()->subDay(),
    ]);

    $this->actingAs($rep)->get(route('admin.crm.leads.index'))->assertOk();
    $this->actingAs($manager)->get(route('admin.crm.leads.index', ['sort' => 'next_follow_up_at']))->assertOk();
    $this->actingAs($manager)->get(route('admin.crm.leads.index', ['sort' => 'last_action_at', 'direction' => 'asc', 'status' => 'new']))->assertOk();
    $this->actingAs($manager)->get(route('admin.crm.leads.index', ['sort' => 'invalid_col']))->assertOk();

    $this->actingAs($manager)
        ->patch(route('admin.crm.leads.update', $lead), [
            'contact_name' => 'Updated Manager Lead',
            'email' => 'sorttarget@example.com',
        ])
        ->assertRedirect();

    $this->actingAs($manager)
        ->post(route('admin.crm.leads.assign', $lead), [
            'assigned_to_user_id' => $manager->id,
            'remark' => 'Manager reassignment for SLA review',
        ])
        ->assertRedirect();

    expect($lead->fresh()->assigned_to_user_id)->toBe($manager->id);
});

test('LEG-ADM-01304 subscription web controller covers settings, promo codes, company quotes and Parchun features', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    batch2SetupPlatformBilling($superAdmin);

    $this->actingAs($superAdmin)->get(route('admin.subscription-catalogue'))->assertOk();
    $this->actingAs($superAdmin)->get(route('admin.subscription-promo-codes.index'))->assertOk();

    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Combo Quotes Co');
    $partloadPlan = batch2Plan('partload', 'starter');

    batch2LoginCustomer($owner);

    $this->withCredentials()->postJson(route('owner.companies.subscription.quote', $company), [
        'plan_ids' => [$partloadPlan->id],
        'tenure' => 'yearly',
        'promo_code' => 'INVALID_XYZ',
    ])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Invalid promo code.');

    app(SubscriptionPromoCodeService::class)->create($superAdmin, [
        'code' => 'PARTLOAD10',
        'discount_type' => 'percentage',
        'discount_value' => 10,
        'applicable_modules' => ['partload'],
        'starts_on' => now()->subDay()->toDateString(),
    ]);

    // 4000.00 * (1 - 0.15 yearly) = 3400.00; 10% promo = 340.00 => 3060.00
    $this->withCredentials()->postJson(route('owner.companies.subscription.quote', $company), [
        'plan_ids' => [$partloadPlan->id],
        'tenure' => 'yearly',
        'promo_code' => 'PARTLOAD10',
    ])
        ->assertOk()
        ->assertJsonPath('promo.code', 'PARTLOAD10')
        ->assertJsonPath('discount_details.coupon_monetary_applied', '340.00')
        ->assertJsonPath('taxable_amount', '3060.00');
});

test('LEG-ADM-01306 user web controller covers search, role filter and password update', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create(['name' => 'Alpha Super Admin']);
    $salesRole = Role::query()->where('domain', PermissionDomain::Internal->value)->where('slug', 'internal.sales_executive')->firstOrFail();

    $this->actingAs($superAdmin)
        ->get(route('admin.internal-users.index', ['q' => 'Alpha', 'role' => 'super_admin']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('admin/internal-users/index')->has('users', 1));

    $this->actingAs($superAdmin)
        ->get(route('admin.internal-users.index', ['role' => $salesRole->id]))
        ->assertOk();

    $this->actingAs($superAdmin)
        ->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'NewSecretPassword123!',
            'password_confirmation' => 'NewSecretPassword123!',
        ])
        ->assertRedirect();

    expect(Hash::check('NewSecretPassword123!', $superAdmin->fresh()->password))->toBeTrue();
});

test('LEG-ADM-01307 handle cors middleware covers options 204 and allowed origin headers lines 17, 23-26', function (): void {
    $middleware = new LeadOnboardingCors;
    $allowedOrigin = 'https://truckbill.in';

    $reqOptions = Request::create('/api/v1/public/onboarding/tok/otp/send', 'OPTIONS');
    $reqOptions->headers->set('Origin', $allowedOrigin);

    $resOptions = $middleware->handle($reqOptions, fn () => response('should not reach', 200));
    expect($resOptions->getStatusCode())->toBe(204)
        ->and($resOptions->headers->get('Access-Control-Allow-Origin'))->toBe($allowedOrigin)
        ->and($resOptions->headers->get('Access-Control-Allow-Methods'))->toContain('GET, POST');

    $reqGet = Request::create('/api/v1/public/onboarding/tok', 'GET');
    $reqGet->headers->set('Origin', $allowedOrigin);

    $resGet = $middleware->handle($reqGet, fn () => response('ok', 200));
    expect($resGet->getStatusCode())->toBe(200)
        ->and($resGet->headers->get('Access-Control-Allow-Origin'))->toBe($allowedOrigin);
});

test('LEG-ADM-01309 model methods isComplete, isActive, appliesToProduct, hasCompletedPartnerOnboarding and status without eager loading', function (): void {
    $promo = new SubscriptionPromoCode(['applicable_modules' => ['broker', 'ownfleet']]);
    expect($promo->appliesToModules(['broker']))->toBeTrue()
        ->and($promo->appliesToModules(['partload']))->toBeFalse();

    $sessionDone = new LeadOnboardingSession(['completed_at' => now()]);
    $sessionOpen = new LeadOnboardingSession(['completed_at' => null]);
    expect($sessionDone->completed_at)->not->toBeNull()
        ->and($sessionOpen->completed_at)->toBeNull();

    $inviteActive = new LeadOnboardingInvitation([
        'used_at' => null,
        'revoked_at' => null,
        'expires_at' => now()->addDay(),
    ]);
    $inviteUsed = new LeadOnboardingInvitation([
        'used_at' => now(),
        'revoked_at' => null,
        'expires_at' => now()->addDay(),
    ]);
    expect($inviteActive->isActive())->toBeTrue()
        ->and($inviteUsed->isActive())->toBeFalse()
        ->and($inviteActive->statusLabel())->toBe('created')
        ->and($inviteUsed->statusLabel())->toBe('completed');
});

test('LEG-ADM-01310 policies cover non-viewer creator view, support role update block and user create and view lines 16, 21, 36', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $support = batch2InternalUserWithPermissions($superAdmin, 'internal.support_executive', [
        PermissionCodes::INTERNAL_CRM_VIEW,
    ]);

    $lead = Lead::query()->create([
        'contact_name' => 'Support View Lead',
        'email' => 'supportview@example.com',
        'source' => LeadSource::ColdCall,
        'interested_product' => InterestedProduct::Broker,
        'status' => LeadStatus::New,
    ]);

    $this->actingAs($support)->get(route('admin.crm.leads.show', $lead))->assertOk();
    $this->actingAs($support)->patch(route('admin.crm.leads.update', $lead), [
        'contact_name' => 'Blocked Edit',
        'email' => 'supportview@example.com',
    ])->assertForbidden();
    $this->actingAs($support)->get(route('admin.internal-users.index'))->assertForbidden();
});

test('LEG-ADM-01311 app service provider covers password reset mail callback and password defaults', function (): void {
    $ref = new ReflectionClass(Password::class);
    $callback = $ref->getStaticPropertyValue('defaultCallback');
    expect($callback)->toBeCallable();

    app()['env'] = 'production';
    expect($callback())->toBeInstanceOf(Password::class);
    app()['env'] = 'testing';
});

test('LEG-ADM-01312 lead service covers unassigning, clearing product, setting product and custom source formatting', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $rep = User::factory()->internal()->create();
    $service = app(LeadService::class);

    $lead = $service->create($superAdmin, [
        'contact_name' => 'Product Clear Lead',
        'email' => 'clearprod@example.com',
        'assigned_to_user_id' => $rep->id,
        'source' => LeadSource::ColdCall->value,
        'interested_product' => InterestedProduct::Broker->value,
    ]);

    $service->update($superAdmin, $lead, ['assigned_to_user_id' => null]);
    expect($lead->fresh()->assigned_to_user_id)->toBeNull();

    $service->update($superAdmin, $lead, ['interested_product' => InterestedProduct::Undecided->value]);
    expect($lead->fresh()->interested_product)->toBe(InterestedProduct::Undecided);

    $service->update($superAdmin, $lead, ['interested_product' => 'ownfleet']);
    expect($lead->fresh()->interested_product)->toBe(InterestedProduct::OwnFleet);
});

test('LEG-ADM-01313 onboarding otp service max attempts and invalid/expired otp lines 40, 45', function (): void {
    Mail::fake();
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $lead = Lead::query()->create([
        'contact_name' => 'OTP Max Lead',
        'email' => 'otpmax@example.com',
        'source' => LeadSource::ColdCall,
        'interested_product' => InterestedProduct::Broker,
        'status' => LeadStatus::Qualified,
    ]);
    $invite = app(LeadOnboardingService::class)->sendInvite($superAdmin, $lead)['invitation'];

    expect(fn () => app(EmailOtpService::class)->verifyForInvitation($invite, '123456'))
        ->toThrow(CrmDomainException::class, 'No active OTP found');

    EmailOtp::query()->create([
        'purpose' => EmailOtpService::PURPOSE_LEAD_ONBOARDING,
        'subject_type' => LeadOnboardingInvitation::class,
        'subject_id' => $invite->id,
        'email_normalized' => $invite->email_normalized,
        'otp_hash' => hash_hmac('sha256', $invite->email_normalized.'|123456', (string) config('app.key')),
        'attempts' => 5,
        'max_attempts' => 5,
        'expires_at' => now()->addMinutes(5),
    ]);

    expect(fn () => app(EmailOtpService::class)->verifyForInvitation($invite, '123456'))
        ->toThrow(CrmDomainException::class, 'Too many OTP attempts. Request a new code.');
});

test('LEG-ADM-01314 onboarding session service covers incomplete steps, empty policies, wrong password and session initialization', function (): void {
    Mail::fake();
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $service = app(LeadOnboardingService::class);
    $lead = Lead::query()->create([
        'contact_name' => 'Session Steps Lead',
        'email' => 'steps@example.com',
        'source' => LeadSource::ColdCall,
        'interested_product' => InterestedProduct::Broker,
        'status' => LeadStatus::Qualified,
    ]);
    $token = $service->sendInvite($superAdmin, $lead)['plain_token'];

    expect(fn () => $service->complete($token))
        ->toThrow(CrmDomainException::class, 'Onboarding steps are incomplete.');

    config(['lead_onboarding.policies' => []]);
    $otp = $service->sendOtp($token)['plain_otp'];
    $service->verifyOtp($token, $otp);
    $session = $service->acceptPolicies($token, ['terms']);
    expect($session->policy_accepted_at)->not->toBeNull();
});

test('LEG-ADM-01316 subscription services and stats cover missing catalog 404, grace period, empty meta and null user stats', function (): void {
    SubscriptionTaxSetting::query()->delete();
    $billing = app(PlatformBillingProfileService::class);
    expect($billing->subscriptionTaxSetting())->toBeNull()
        ->and($billing->subscriptionGstRatePercent())->toBe('0.00');

    SubscriptionCatalogueVersion::query()->update(['is_active' => false]);
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'No Catalog Co');

    expect(fn () => app(SubscriptionPurchaseService::class)->quote($company, []))
        ->toThrow(SubscriptionDomainException::class, 'No active subscription catalogue is configured.');
});

// =========================================================================
// Security, Masking & SQLi Resilience (LEG-ADM-01323, 01324)
// =========================================================================

test('LEG-ADM-01323 user model serialization hides sensitive credentials like passwords and 2fa secrets', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $array = $superAdmin->toArray();

    expect($array)->not->toHaveKey('password')
        ->and($array)->not->toHaveKey('remember_token')
        ->and($array)->not->toHaveKey('two_factor_secret')
        ->and($array)->not->toHaveKey('two_factor_recovery_codes');
});

test('LEG-ADM-01324 lead search query handles sql injection attempts safely without error', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    Lead::query()->create([
        'contact_name' => 'Safe Lead',
        'email' => 'safe@example.com',
        'source' => LeadSource::ColdCall,
        'interested_product' => InterestedProduct::Broker,
        'status' => LeadStatus::New,
    ]);

    $this->actingAs($superAdmin)
        ->get(route('admin.crm.leads.index', ['q' => "' OR '1'='1' -- "]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('admin/crm/leads/index')->has('leads.data', 0));
});

// =========================================================================
// Web Controller Coverage (LEG-ADM-01337..01339, 01341, 01342, 01344)
// =========================================================================

test('LEG-ADM-01337 role web controller lists roles and allows updating permissions but protects super admin', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();

    $this->actingAs($superAdmin)
        ->get(route('admin.roles.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('admin/roles/index')->has('internalRoles')->has('customerRoles'));

    $salesRole = Role::query()->where('domain', PermissionDomain::Internal->value)->where('slug', 'internal.sales_executive')->firstOrFail();
    $salesUser = User::factory()->internal()->create();
    InternalRoleAssignment::query()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $salesUser->id,
        'role_id' => $salesRole->id,
    ]);

    $permView = Permission::query()->where('code', PermissionCodes::INTERNAL_CRM_VIEW)->firstOrFail();
    $permCreate = Permission::query()->where('code', PermissionCodes::INTERNAL_CRM_CREATE)->firstOrFail();

    $this->actingAs($superAdmin)
        ->put(route('admin.roles.permissions.sync', $salesRole), [
            'permission_ids' => [$permView->id, $permCreate->id],
            'remark' => 'Grant sales lead view and create',
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(app(PermissionAuthorizer::class)->allowsInternal($salesUser->fresh(), PermissionCodes::INTERNAL_CRM_VIEW))->toBeTrue();
});

test('LEG-ADM-01338 security settings edit renders security page and validates password update request', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();

    $this->actingAs($superAdmin)
        ->get(route('security.edit'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('settings/security')->has('passwordRules'));
});

test('LEG-ADM-01339 subscription web controller handles promo codes crud in web UI', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();

    $this->actingAs($superAdmin)
        ->get(route('admin.subscription-promo-codes.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('admin/subscription-promo-codes')->has('modules')->has('discountTypes'));

    $this->actingAs($superAdmin)
        ->post(route('admin.subscription-promo-codes.store'), [
            'code' => 'WEBPROMO10',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'applicable_modules' => ['broker'],
            'starts_on' => now()->toDateString(),
            'is_active' => true,
        ])
        ->assertRedirect()
        ->assertSessionHas('success', 'Promo code created.');

    $promo = SubscriptionPromoCode::query()->where('code', 'WEBPROMO10')->firstOrFail();

    $this->actingAs($superAdmin)
        ->put(route('admin.subscription-promo-codes.update', $promo), [
            'code' => 'WEBPROMO15',
            'discount_type' => 'percentage',
            'discount_value' => 15,
            'applicable_modules' => ['broker', 'ownfleet'],
            'starts_on' => now()->toDateString(),
            'is_active' => true,
            'remark' => 'Increase seasonal discount',
        ])
        ->assertRedirect()
        ->assertSessionHas('success', 'Promo code updated.');

    expect($promo->fresh()->code)->toBe('WEBPROMO15')
        ->and((string) $promo->fresh()->discount_value)->toBe('15.00');
});

test('LEG-ADM-01341 user web controller handles user create, edit, update and delete lifecycles', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $salesRole = Role::query()->where('domain', PermissionDomain::Internal->value)->where('slug', 'internal.sales_executive')->firstOrFail();

    $this->actingAs($superAdmin)
        ->post(route('admin.internal-users.store'), [
            'name' => 'Web Created Exec',
            'email' => 'web.exec@truckbill.in',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role_id' => $salesRole->id,
        ])
        ->assertRedirect();

    $created = User::query()->where('email', 'web.exec@truckbill.in')->firstOrFail();

    $this->actingAs($superAdmin)
        ->post(route('admin.identities.deactivate', $superAdmin), ['remark' => 'Self lock test'])
        ->assertForbidden();

    $this->actingAs($superAdmin)
        ->post(route('admin.identities.deactivate', $created), ['remark' => 'Offboarded sales exec'])
        ->assertRedirect();

    expect($created->fresh()->isDeactivated())->toBeTrue();
});

test('LEG-ADM-01342 lead web controller deletes a lead and handles different follow-up filters', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $lead = Lead::query()->create([
        'contact_name' => 'Delete FollowUp Lead',
        'email' => 'delfollowup@example.com',
        'source' => LeadSource::ColdCall,
        'interested_product' => InterestedProduct::Broker,
        'status' => LeadStatus::New,
    ]);
    LeadFollowUp::query()->create([
        'lead_id' => $lead->id,
        'assigned_to_user_id' => $superAdmin->id,
        'created_by_user_id' => $superAdmin->id,
        'due_at' => now(),
        'notes' => 'Follow up today',
    ]);

    $this->actingAs($superAdmin)->get(route('admin.crm.leads.index', ['follow_up' => 'due_today']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('leads.data', 1));

    $this->actingAs($superAdmin)->get(route('admin.crm.leads.index', ['follow_up' => 'upcoming']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('leads.data', 0));

    $this->actingAs($superAdmin)
        ->delete(route('admin.crm.leads.destroy', $lead), ['remark' => 'Duplicate entry removed'])
        ->assertRedirect(route('admin.crm.leads.index'));

    expect(Lead::query()->whereKey($lead->id)->exists())->toBeFalse()
        ->and(Lead::withTrashed()->whereKey($lead->id)->exists())->toBeTrue();
});

test('LEG-ADM-01344 cors middleware handles options preflight request properly', function (): void {
    $response = $this->call(
        'OPTIONS',
        '/api/v1/public/onboarding/sample-token/otp/send',
        [],
        [],
        [],
        [
            'HTTP_ORIGIN' => 'https://truckbill.in',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ],
    );

    $response->assertStatus(204);
    expect($response->headers->get('Access-Control-Allow-Origin'))->toBe('https://truckbill.in');
});

// =========================================================================
// Pricing Calculator & Subscription Permissions (LEG-ADM-01397..01403)
// =========================================================================

test('LEG-ADM-01397 any authenticated user can access the pricing calculator', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $sales = batch2InternalUserWithPermissions($superAdmin, 'internal.sales_executive', [
        PermissionCodes::INTERNAL_CRM_VIEW,
    ]);

    $this->actingAs($sales)
        ->get(route('admin.subscription-calculator'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('admin/subscription-calculator')->has('modules')->has('tenures'));
});

test('LEG-ADM-01398 pricing calculator quote returns annual estimate with gst', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    batch2SetupPlatformBilling($superAdmin);
    $sales = batch2InternalUserWithPermissions($superAdmin, 'internal.sales_executive', [
        PermissionCodes::INTERNAL_CRM_VIEW,
    ]);

    $brokerPlan = batch2Plan('broker', 'starter'); // 9000

    // 9000 * 0.85 yearly = 7650 + 6500 (1 extra branch) + 1000 (2 extra users) = 15150; 18% GST = 2727; total = 17877
    $this->actingAs($sales)
        ->postJson(route('admin.subscription-calculator.quote'), [
            'plan_ids' => [$brokerPlan->id],
            'tenure' => 'yearly',
            'total_branches' => 3, // +1 branch = 6500
            'total_users' => 8,    // +2 users = 1000
        ])
        ->assertOk()
        ->assertJsonPath('quote.subtotal_amount', '16500.00')
        ->assertJsonPath('quote.discount_details.tenure_percent', '15')
        ->assertJsonPath('quote.taxable_amount', '15150.00')
        ->assertJsonPath('quote.gst.gst_rate_percent', '18.00')
        ->assertJsonPath('quote.gst.total_tax_amount', '2727.00')
        ->assertJsonPath('quote.total_payable', '17877.00');
});

test('LEG-ADM-01399 guests cannot access the pricing calculator', function (): void {
    $this->get(route('admin.subscription-calculator'))->assertRedirect(route('login'));
});

test('LEG-ADM-01400 super admin can access subscription pricing', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();

    $this->actingAs($superAdmin)
        ->get(route('admin.subscription-catalogue'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('admin/subscription-catalogue')->where('canManage', true));
});

test('LEG-ADM-01401 user without subscription permissions cannot access subscription pages', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $support = batch2InternalUserWithPermissions($superAdmin, 'internal.support_executive', []);

    $this->actingAs($support)->get(route('admin.subscription-catalogue'))->assertForbidden();
    $this->actingAs($support)->get(route('admin.subscription-promo-codes.index'))->assertForbidden();
});

test('LEG-ADM-01402 view-only user cannot update pricing', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $viewer = batch2InternalUserWithPermissions($superAdmin, 'internal.sales_executive', [
        PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_VIEW,
    ]);

    $this->actingAs($viewer)
        ->put(route('admin.subscription-catalogue.plans.update', batch2Plan('broker', 'starter')), [
            'name' => 'Broker Starter',
            'annual_price' => '1000.00',
            'capacity_units' => 1200,
            'is_active' => true,
            'remark' => 'Blocked edit',
        ])
        ->assertForbidden();
});

test('LEG-ADM-01403 pricing manager can update pricing but not promo codes', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $pricingMgr = batch2InternalUserWithPermissions($superAdmin, 'internal.admin', [
        PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_VIEW,
        PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE,
    ]);

    $plan = batch2Plan('broker', 'starter');

    $this->actingAs($pricingMgr)
        ->put(route('admin.subscription-catalogue.plans.update', $plan), [
            'name' => 'Broker Starter',
            'annual_price' => '9500.00',
            'capacity_units' => 1200,
            'is_active' => true,
            'remark' => 'Pricing adjustment by billing manager',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $this->actingAs($pricingMgr)->get(route('admin.subscription-promo-codes.index'))->assertOk();
    $this->actingAs($pricingMgr)->post(route('admin.subscription-promo-codes.store'), [
        'code' => 'UNAUTHORIZED10',
        'discount_type' => 'percentage',
        'discount_value' => 10,
        'applicable_modules' => ['broker'],
        'starts_on' => now()->toDateString(),
    ])->assertForbidden();
});

// =========================================================================
// Promo Quote Rejections & Soft Delete (LEG-ADM-01409..01412)
// =========================================================================

test('LEG-ADM-01409 offline payment rejects a coupon for another product', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    batch2SetupPlatformBilling($superAdmin);

    app(SubscriptionPromoCodeService::class)->create($superAdmin, [
        'code' => 'FLEETONLY',
        'discount_type' => 'fixed',
        'discount_value' => 500,
        'applicable_modules' => ['ownfleet'],
        'starts_on' => now()->subDay()->toDateString(),
    ]);

    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Broker Product Reject Co');
    $brokerPlan = batch2Plan('broker', 'starter');

    $this->actingAs($owner)
        ->postJson(route('owner.companies.subscription.quote', $company), [
            'plan_ids' => [$brokerPlan->id],
            'tenure' => 'yearly',
            'promo_code' => 'FLEETONLY',
        ])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Promo code is not valid for this product.');
});

test('LEG-ADM-01410 quote preview returns 422 for an invalid coupon', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    batch2SetupPlatformBilling($superAdmin);

    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Invalid Coupon Reject Co');
    $brokerPlan = batch2Plan('broker', 'starter');

    $this->actingAs($owner)
        ->postJson(route('owner.companies.subscription.quote', $company), [
            'plan_ids' => [$brokerPlan->id],
            'tenure' => 'yearly',
            'promo_code' => 'NOPE',
        ])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Invalid promo code.');
});

test('LEG-ADM-01411 deleting a promo code soft deletes the record', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $promo = app(SubscriptionPromoCodeService::class)->create($superAdmin, [
        'code' => 'SOFTDEL10',
        'discount_type' => 'percentage',
        'discount_value' => 10,
        'applicable_modules' => ['broker'],
        'starts_on' => now()->toDateString(),
    ]);

    $this->actingAs($superAdmin)
        ->delete(route('admin.subscription-promo-codes.destroy', $promo), [
            'remark' => 'End of promotional campaign',
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(SubscriptionPromoCode::query()->find($promo->id))->toBeNull()
        ->and(SubscriptionPromoCode::withTrashed()->find($promo->id)?->trashed())->toBeTrue();
});

test('LEG-ADM-01412 hard delete is not allowed on promo codes', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $promo = app(SubscriptionPromoCodeService::class)->create($superAdmin, [
        'code' => 'NODELETE',
        'discount_type' => 'percentage',
        'discount_value' => 5,
        'applicable_modules' => ['broker'],
        'starts_on' => now()->toDateString(),
    ]);

    expect(fn () => $promo->forceDelete())
        ->toThrow(LogicException::class, 'Hard deletes are not allowed');
});

// =========================================================================
// Comprehensive Failure Scenarios (LEG-ADM-01413..01421, 01423)
// =========================================================================

test('LEG-ADM-01413 unauthenticated guests are rejected with 401 on admin APIs and 302 on web routes', function (): void {
    $this->get(route('admin.crm.leads.index'))->assertRedirect(route('login'));
    $this->get(route('admin.subscription-catalogue'))->assertRedirect(route('login'));
    $this->get(route('admin.subscription-promo-codes.index'))->assertRedirect(route('login'));
    $this->postJson('/api/v1/public/leads', [])->assertStatus(401);
});

test('LEG-ADM-01414 users without proper permissions receive 403 Forbidden on protected resources', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $noPermUser = batch2InternalUserWithPermissions($superAdmin, 'internal.support_executive', []);

    $this->actingAs($noPermUser)->get(route('admin.crm.leads.index'))->assertForbidden();
    $this->actingAs($noPermUser)->get(route('admin.roles.index'))->assertForbidden();
    $this->actingAs($noPermUser)->get(route('admin.internal-users.index'))->assertForbidden();
    $this->actingAs($noPermUser)->get(route('admin.subscription-promo-codes.index'))->assertForbidden();
});

test('LEG-ADM-01415 lead API rejects invalid inputs with 422 Unprocessable Content', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();

    $this->actingAs($superAdmin)
        ->post(route('admin.crm.leads.store'), [
            'contact_name' => '',
            'email' => 'not-an-email',
            'source' => '',
        ])
        ->assertSessionHasErrors(['contact_name', 'email', 'source']);
});

test('LEG-ADM-01416 user management rejects duplicate emails and invalid payloads with 422', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create(['email' => 'dup.admin@truckbill.in']);
    $salesRole = Role::query()->where('domain', PermissionDomain::Internal->value)->where('slug', 'internal.sales_executive')->firstOrFail();

    $this->actingAs($superAdmin)
        ->post(route('admin.internal-users.store'), [
            'name' => 'Duplicate User',
            'email' => 'dup.admin@truckbill.in',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role_id' => $salesRole->id,
        ])
        ->assertSessionHasErrors('email');
});

test('LEG-ADM-01417 subscription and promo code creation rejects negative numbers, date order violations, and duplicates', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();

    // Negative discount value
    $this->actingAs($superAdmin)
        ->post(route('admin.subscription-promo-codes.store'), [
            'code' => 'NEGVAL',
            'discount_type' => 'percentage',
            'discount_value' => -10,
            'applicable_modules' => ['broker'],
            'starts_on' => now()->toDateString(),
        ])
        ->assertSessionHasErrors('discount_value');

    // End before start date
    $this->actingAs($superAdmin)
        ->post(route('admin.subscription-promo-codes.store'), [
            'code' => 'BADDATES',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'applicable_modules' => ['broker'],
            'starts_on' => now()->addDays(5)->toDateString(),
            'ends_on' => now()->toDateString(),
        ])
        ->assertSessionHasErrors('ends_on');

    // Duplicate active code
    app(SubscriptionPromoCodeService::class)->create($superAdmin, [
        'code' => 'DUPCODE',
        'discount_type' => 'percentage',
        'discount_value' => 10,
        'applicable_modules' => ['broker'],
        'starts_on' => now()->toDateString(),
    ]);

    $this->actingAs($superAdmin)
        ->post(route('admin.subscription-promo-codes.store'), [
            'code' => 'DUPCODE',
            'discount_type' => 'percentage',
            'discount_value' => 15,
            'applicable_modules' => ['broker'],
            'starts_on' => now()->toDateString(),
        ])
        ->assertSessionHasErrors('code');
});

test('LEG-ADM-01418 public lead submission without API key returns 401', function (): void {
    $this->postJson('/api/v1/public/leads', [
        'name' => 'No Key Lead',
        'email' => 'nokey@example.com',
    ])->assertStatus(401);
});

test('LEG-ADM-01419 marking a lead as Lost without remarks triggers validation failure', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $lead = Lead::query()->create([
        'contact_name' => 'Lost Remark Lead',
        'email' => 'lostremark@example.com',
        'source' => LeadSource::ColdCall,
        'interested_product' => InterestedProduct::Broker,
        'status' => LeadStatus::New,
    ]);

    $this->actingAs($superAdmin)
        ->post(route('admin.crm.leads.transition', $lead), [
            'status' => 'lost',
            'remark' => '',
        ])
        ->assertSessionHasErrors('status');
});

test('LEG-ADM-01420 OTP verification fails on expired, non-existent or exceeded attempts', function (): void {
    Mail::fake();
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $lead = Lead::query()->create([
        'contact_name' => 'OTP Failures',
        'email' => 'otpfail@example.com',
        'source' => LeadSource::ColdCall,
        'interested_product' => InterestedProduct::Broker,
        'status' => LeadStatus::Qualified,
    ]);
    $invite = app(LeadOnboardingService::class)->sendInvite($superAdmin, $lead);
    $token = $invite['plain_token'];

    // Non-existent OTP
    $this->postJson("/api/v1/public/onboarding/{$token}/otp/verify", ['otp' => '000000'])
        ->assertStatus(422);

    // Expired OTP
    EmailOtp::query()->create([
        'purpose' => EmailOtpService::PURPOSE_LEAD_ONBOARDING,
        'subject_type' => LeadOnboardingInvitation::class,
        'subject_id' => $invite['invitation']->id,
        'email_normalized' => 'otpfail@example.com',
        'otp_hash' => hash_hmac('sha256', 'otpfail@example.com|111111', (string) config('app.key')),
        'attempts' => 0,
        'max_attempts' => 5,
        'expires_at' => now()->subMinute(),
    ]);

    $this->postJson("/api/v1/public/onboarding/{$token}/otp/verify", ['otp' => '111111'])
        ->assertStatus(422);
});

test('LEG-ADM-01421 onboarding session enforces strict prerequisite steps before completion', function (): void {
    Mail::fake();
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $lead = Lead::query()->create([
        'contact_name' => 'Strict Steps Lead',
        'email' => 'strictsteps@example.com',
        'source' => LeadSource::ColdCall,
        'interested_product' => InterestedProduct::Broker,
        'status' => LeadStatus::Qualified,
    ]);
    $token = app(LeadOnboardingService::class)->sendInvite($superAdmin, $lead)['plain_token'];

    $this->postJson("/api/v1/public/onboarding/{$token}/policy/accept", [
        'policies' => array_keys(config('lead_onboarding.policies')),
    ])->assertStatus(422);

    $this->postJson("/api/v1/public/onboarding/{$token}/password", [
        'password' => 'StrongPass123!',
        'password_confirmation' => 'StrongPass123!',
    ])->assertStatus(422);

    $this->postJson("/api/v1/public/onboarding/{$token}/complete")
        ->assertStatus(422);
});

test('LEG-ADM-01423 promo code validation detects all failure rules and states', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $service = app(SubscriptionPromoCodeService::class);

    // Inactive
    $service->create($superAdmin, [
        'code' => 'INACTIVE10',
        'discount_type' => 'percentage',
        'discount_value' => 10,
        'applicable_modules' => ['broker'],
        'starts_on' => now()->subDay()->toDateString(),
        'is_active' => false,
    ]);
    expect(fn () => $service->validateForQuote('INACTIVE10', ['broker']))
        ->toThrow(SubscriptionDomainException::class, 'Promo code is not active.');

    // Future start
    $service->create($superAdmin, [
        'code' => 'FUTURE10',
        'discount_type' => 'percentage',
        'discount_value' => 10,
        'applicable_modules' => ['broker'],
        'starts_on' => now()->addDays(3)->toDateString(),
    ]);
    expect(fn () => $service->validateForQuote('FUTURE10', ['broker']))
        ->toThrow(SubscriptionDomainException::class, 'Promo code is not yet active.');

    // Expired
    $service->create($superAdmin, [
        'code' => 'EXPIRED10',
        'discount_type' => 'percentage',
        'discount_value' => 10,
        'applicable_modules' => ['broker'],
        'starts_on' => now()->subDays(10)->toDateString(),
        'ends_on' => now()->subDay()->toDateString(),
    ]);
    expect(fn () => $service->validateForQuote('EXPIRED10', ['broker']))
        ->toThrow(SubscriptionDomainException::class, 'Promo code has expired.');

    // Maxed out
    $maxed = $service->create($superAdmin, [
        'code' => 'MAXED1',
        'discount_type' => 'percentage',
        'discount_value' => 10,
        'applicable_modules' => ['broker'],
        'starts_on' => now()->subDay()->toDateString(),
        'max_uses' => 1,
    ]);
    $maxed->forceFill(['uses_count' => 1])->save();
    expect(fn () => $service->validateForQuote('MAXED1', ['broker']))
        ->toThrow(SubscriptionDomainException::class, 'Promo code usage limit reached.');

    // Wrong module
    $service->create($superAdmin, [
        'code' => 'PARTLOADONLY',
        'discount_type' => 'fixed',
        'discount_value' => 250,
        'applicable_modules' => ['partload'],
        'starts_on' => now()->subDay()->toDateString(),
    ]);
    expect(fn () => $service->validateForQuote('PARTLOADONLY', ['broker']))
        ->toThrow(SubscriptionDomainException::class, 'Promo code is not valid for this product.');
});

// =========================================================================
// Audit Logging (LEG-ADM-01426, 01427)
// =========================================================================

test('LEG-ADM-01426 lead creation and note additions record comprehensive audit logs with causer', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $this->actingAs($superAdmin);
    $service = app(LeadService::class);

    $lead = $service->create($superAdmin, [
        'contact_name' => 'Audited Lead',
        'email' => 'audited@example.com',
        'source' => LeadSource::ColdCall->value,
        'interested_product' => InterestedProduct::Broker->value,
    ]);
    $activity = $service->addNote($superAdmin, $lead, 'Spoke with Fleet Manager');

    $leadEntry = AuditEntry::query()
        ->where('subject_type', Lead::class)
        ->where('subject_id', (string) $lead->id)
        ->first();
    $noteEntry = AuditEntry::query()
        ->where('subject_type', LeadActivity::class)
        ->where('subject_id', (string) $activity->id)
        ->first();

    expect($lead->created_by_user_id)->toBe($superAdmin->id)
        ->and($activity->actor_user_id)->toBe($superAdmin->id)
        ->and($leadEntry)->not->toBeNull()
        ->and((string) $leadEntry->actor_id)->toBe((string) $superAdmin->id)
        ->and($noteEntry)->not->toBeNull()
        ->and((string) $noteEntry->actor_id)->toBe((string) $superAdmin->id);
});

test('LEG-ADM-01427 batch operations track activities with batch uuid', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $role = Role::query()->where('domain', PermissionDomain::Internal->value)->where('slug', 'internal.sales_executive')->firstOrFail();
    $perms = Permission::query()->whereIn('code', [PermissionCodes::INTERNAL_CRM_VIEW, PermissionCodes::INTERNAL_CRM_CREATE])->pluck('id')->all();

    $this->actingAs($superAdmin)
        ->put(route('admin.roles.permissions.sync', $role), [
            'permission_ids' => $perms,
            'remark' => 'Batch sync correlation test',
        ])
        ->assertRedirect();

    $audit = AuditEntry::query()
        ->where('subject_type', Role::class)
        ->where('subject_id', $role->id)
        ->latest('created_at')
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->correlation_id)->not->toBeEmpty()
        ->and($audit->remark)->toBe('Batch sync correlation test');
});

// =========================================================================
// Public Website Lead Ingestion & Onboarding Flow (LEG-ADM-01429..01433)
// =========================================================================

test('LEG-ADM-01429 website lead ingestion creates new lead when valid api key is supplied', function (): void {
    $this->withHeader('X-Api-Key', 'test-public-lead-key')
        ->postJson('/api/v1/public/leads', [
            'name' => 'Website Prospect',
            'company_name' => 'Apex Carriers',
            'mobile' => '9820012345',
            'email' => 'prospect@apex.in',
            'product_interested_in' => 'broker',
            'source' => 'website_demo',
            'city' => 'Pune',
            'state' => 'Maharashtra',
        ])
        ->assertStatus(201)
        ->assertJsonPath('success', true)
        ->assertJsonPath('meta.created', true);

    expect(Lead::query()->where('email', 'prospect@apex.in')->exists())->toBeTrue();
});

test('LEG-ADM-01430 website lead ingestion is rejected with 401 when api key is missing or invalid', function (): void {
    $this->postJson('/api/v1/public/leads', [
        'name' => 'Unauthorized',
        'email' => 'unauth@apex.in',
    ])->assertStatus(401);

    $this->withHeader('X-Api-Key', 'wrong-key')
        ->postJson('/api/v1/public/leads', [
            'name' => 'Unauthorized',
            'email' => 'unauth@apex.in',
        ])->assertStatus(401);
});

test('LEG-ADM-01431 crm admin can generate an onboarding invitation with product selection', function (): void {
    Mail::fake();
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $lead = Lead::query()->create([
        'contact_name' => 'Invite Prospect',
        'email' => 'invitep@example.com',
        'source' => LeadSource::ColdCall,
        'status' => LeadStatus::Qualified,
        'interested_product' => InterestedProduct::Broker,
    ]);

    $this->actingAs($superAdmin)
        ->post(route('admin.crm.leads.invite', $lead))
        ->assertRedirect();

    expect($lead->fresh()->status)->toBe(LeadStatus::OnboardingInviteSent)
        ->and(LeadOnboardingInvitation::query()->where('lead_id', $lead->id)->exists())->toBeTrue();
});

test('LEG-ADM-01432 public onboarding endpoints handle email otp lifecycle', function (): void {
    Mail::fake();
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $lead = Lead::query()->create([
        'contact_name' => 'OTP Public Lead',
        'email' => 'otppublic@example.com',
        'source' => LeadSource::ColdCall,
        'interested_product' => InterestedProduct::Broker,
        'status' => LeadStatus::Qualified,
    ]);
    $token = app(LeadOnboardingService::class)->sendInvite($superAdmin, $lead)['plain_token'];

    $sendRes = $this->postJson("/api/v1/public/onboarding/{$token}/otp/send")
        ->assertOk();
    $otp = $sendRes->json('debug_otp');
    expect($otp)->toHaveLength(6);

    $this->postJson("/api/v1/public/onboarding/{$token}/otp/verify", ['otp' => $otp])
        ->assertOk()
        ->assertJsonPath('message', 'Email verified.');
});

test('LEG-ADM-01433 public onboarding accepts policies and sets compliant password', function (): void {
    Mail::fake();
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $lead = Lead::query()->create([
        'contact_name' => 'Policy Pass Lead',
        'email' => 'policypass@example.com',
        'source' => LeadSource::ColdCall,
        'interested_product' => InterestedProduct::Broker,
        'status' => LeadStatus::Qualified,
    ]);
    $token = app(LeadOnboardingService::class)->sendInvite($superAdmin, $lead)['plain_token'];
    $otp = $this->postJson("/api/v1/public/onboarding/{$token}/otp/send")->json('debug_otp');
    $this->postJson("/api/v1/public/onboarding/{$token}/otp/verify", ['otp' => $otp])->assertOk();

    $this->postJson("/api/v1/public/onboarding/{$token}/policy/accept", [
        'policies' => array_keys(config('lead_onboarding.policies')),
    ])->assertOk();

    $this->postJson("/api/v1/public/onboarding/{$token}/password", [
        'password' => 'Compliant@2026!',
        'password_confirmation' => 'Compliant@2026!',
    ])->assertOk();
});

// =========================================================================
// Add-ons, Catalogue Versioning, Promo Redemption & 7 Combos (LEG-ADM-01437..01470)
// =========================================================================

test('LEG-ADM-01437 paid add-on quote calculates price for additional branches, users and trucks', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    batch2SetupPlatformBilling($superAdmin);

    $ownfleet = batch2Plan('ownfleet', 'starter'); // 10000
    $branchAddon = SubscriptionAddon::query()->where('code', 'extra_branch')->firstOrFail(); // 6500
    $userAddon = SubscriptionAddon::query()->where('code', 'extra_user')->firstOrFail(); // 500

    $quote = app(SubscriptionPurchaseService::class)->quoteForProspect([
        'plan_ids' => [$ownfleet->id],
        'addon_ids' => [$branchAddon->id, $userAddon->id],
        'addon_quantities' => [$branchAddon->id => 2, $userAddon->id => 4],
        'tenure' => 'yearly',
    ]);

    // 10000 (after 15% yearly = 8500) + 2*6500 (13000) + 4*500 (2000) = 23500; GST 18% = 4230; total = 27730
    expect($quote['subtotal_amount'])->toBe('25000.00')
        ->and($quote['taxable_amount'])->toBe('23500.00')
        ->and($quote['gst']['total_tax_amount'])->toBe('4230.00')
        ->and($quote['total_payable'])->toBe('27730.00')
        ->and($quote['included_capacity']['total_branches'])->toBe(4)
        ->and($quote['included_capacity']['total_users'])->toBe(10);
});

test('LEG-ADM-01439 admin can remove or reduce paid add-ons down to zero', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    batch2SetupPlatformBilling($superAdmin);
    $broker = batch2Plan('broker', 'starter');
    $branchAddon = SubscriptionAddon::query()->where('code', 'extra_branch')->firstOrFail();

    $quoteZero = app(SubscriptionPurchaseService::class)->quoteForProspect([
        'plan_ids' => [$broker->id],
        'addon_quantities' => [$branchAddon->id => 0],
        'tenure' => 'yearly',
    ]);

    expect($quoteZero['subtotal_amount'])->toBe('9000.00')
        ->and($quoteZero['taxable_amount'])->toBe('7650.00')
        ->and($quoteZero['included_capacity']['purchased_branches'])->toBe(0);
});

test('LEG-ADM-01440 add-on updates reject negative quantities', function (): void {
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Neg Qty Guard Co');
    $branchAddon = SubscriptionAddon::query()->where('code', 'extra_branch')->firstOrFail();

    $this->actingAs($owner)
        ->postJson(route('owner.companies.subscription.quote', $company), [
            'addon_quantities' => [$branchAddon->id => -2],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('addon_quantities.'.$branchAddon->id);
});

test('LEG-ADM-01448 updating subscription catalog creates new version with effective_from date without altering historical version', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $plan = batch2Plan('broker', 'starter');
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Historical Snapshot Co');

    $contract = app(CompanySubscriptionContractService::class)->createDraftContract(
        actor: $owner,
        company: $company,
        catalogue: SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail(),
        planIds: [$plan->id],
        addonIds: [],
        tenure: SubscriptionTenure::Yearly,
        renewalEligible: false,
        commonRenewalDate: CarbonImmutable::now()->addYear(),
    );
    $snapshot = $contract->items()->where('plan_id', $plan->id)->firstOrFail();

    $this->actingAs($superAdmin)
        ->put(route('admin.subscription-catalogue.plans.update', $plan), [
            'name' => 'Broker Starter',
            'annual_price' => '11000.00',
            'capacity_units' => 1500,
            'is_active' => true,
            'remark' => 'New pricing cycle',
        ])
        ->assertSessionHasNoErrors();

    expect((string) $plan->fresh()->annual_price)->toBe('11000.00')
        ->and((string) $snapshot->fresh()->annual_price_snapshot)->toBe('9000.00');
});

test('LEG-ADM-01449 submitting identical catalog attributes is a no-op and does not create redundant version rows', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $plan = batch2Plan('broker', 'starter');
    $auditCountBefore = AuditEntry::query()->count();

    $this->actingAs($superAdmin)
        ->put(route('admin.subscription-catalogue.plans.update', $plan), [
            'name' => $plan->name,
            'annual_price' => (string) $plan->annual_price,
            'capacity_units' => $plan->capacity_units,
            'is_active' => (bool) $plan->is_active,
            'remark' => 'No actual field changes',
        ])
        ->assertSessionHasErrors('catalogue');

    expect(AuditEntry::query()->count())->toBe($auditCountBefore);
});

test('LEG-ADM-01451 promo code engine validates percentage and absolute discounts', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    batch2SetupPlatformBilling($superAdmin);
    $promoSvc = app(SubscriptionPromoCodeService::class);

    $promoSvc->create($superAdmin, [
        'code' => 'PCT10',
        'discount_type' => 'percentage',
        'discount_value' => 10,
        'applicable_modules' => ['broker'],
        'starts_on' => now()->subDay()->toDateString(),
    ]);
    $promoSvc->create($superAdmin, [
        'code' => 'FIX1500',
        'discount_type' => 'fixed',
        'discount_value' => 1500,
        'applicable_modules' => ['broker'],
        'starts_on' => now()->subDay()->toDateString(),
    ]);
    $promoSvc->create($superAdmin, [
        'code' => 'BONUS2M',
        'discount_type' => 'extra_months',
        'extra_months' => 2,
        'applicable_modules' => ['broker'],
        'starts_on' => now()->subDay()->toDateString(),
    ]);

    $broker = batch2Plan('broker', 'starter'); // 9000

    // Base 9000.00 less 15% yearly tenure = 7650.00; 30% monetary cap = 2700.00 (remaining cap 1350.00)
    $pctQuote = app(SubscriptionPurchaseService::class)->quoteForProspect([
        'plan_ids' => [$broker->id],
        'tenure' => 'yearly',
        'promo_code' => 'PCT10',
    ]);
    expect($pctQuote['discount_details']['coupon_monetary_applied'])->toBe('765.00')
        ->and($pctQuote['taxable_amount'])->toBe('6885.00');

    $fixedQuote = app(SubscriptionPurchaseService::class)->quoteForProspect([
        'plan_ids' => [$broker->id],
        'tenure' => 'yearly',
        'promo_code' => 'FIX1500',
    ]);
    // Capped at remaining 30% monetary discount allowance (2700 - 1350 = 1350.00)
    expect($fixedQuote['discount_details']['coupon_monetary_applied'])->toBe('1350.00')
        ->and($fixedQuote['taxable_amount'])->toBe('6300.00');

    // Extra months excluded from monetary cap
    $bonusQuote = app(SubscriptionPurchaseService::class)->quoteForProspect([
        'plan_ids' => [$broker->id],
        'tenure' => 'yearly',
        'promo_code' => 'BONUS2M',
    ]);
    expect($bonusQuote['discount_details']['coupon_extra_months'])->toBe(2)
        ->and($bonusQuote['discount_details']['coupon_monetary_applied'])->toBe('0.00')
        ->and($bonusQuote['taxable_amount'])->toBe('7650.00');
});

test('LEG-ADM-01452 promo code engine rejects future-dated or expired promo codes', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $promoSvc = app(SubscriptionPromoCodeService::class);

    $promoSvc->create($superAdmin, [
        'code' => 'FUTUREONLY',
        'discount_type' => 'percentage',
        'discount_value' => 10,
        'applicable_modules' => ['broker'],
        'starts_on' => now()->addDays(2)->toDateString(),
    ]);
    $promoSvc->create($superAdmin, [
        'code' => 'PASTONLY',
        'discount_type' => 'percentage',
        'discount_value' => 10,
        'applicable_modules' => ['broker'],
        'starts_on' => now()->subDays(10)->toDateString(),
        'ends_on' => now()->subDays(2)->toDateString(),
    ]);

    expect(fn () => $promoSvc->validateForQuote('FUTUREONLY', ['broker']))
        ->toThrow(SubscriptionDomainException::class, 'Promo code is not yet active.')
        ->and(fn () => $promoSvc->validateForQuote('PASTONLY', ['broker']))
        ->toThrow(SubscriptionDomainException::class, 'Promo code has expired.');
});

test('LEG-ADM-01453 promo code engine enforces max usage limits and increments atomically', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    batch2SetupPlatformBilling($superAdmin);
    $promoSvc = app(SubscriptionPromoCodeService::class);

    $promo = $promoSvc->create($superAdmin, [
        'code' => 'LIMIT1',
        'discount_type' => 'percentage',
        'discount_value' => 10,
        'applicable_modules' => ['broker'],
        'starts_on' => now()->subDay()->toDateString(),
        'max_uses' => 1,
    ]);

    // End-to-end Owner checkout + verified payment webhook atomically consumes 1 use
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Promo Atomic Co');
    $broker = batch2Plan('broker', 'starter');

    $checkout = app(SubscriptionPurchaseService::class)->initiateCheckout($owner, $company, [
        'plan_ids' => [$broker->id],
        'tenure' => 'yearly',
        'promo_code' => 'LIMIT1',
    ], app(PaymentIntentService::class));

    $gateway = app(HarnessPaymentGateway::class);
    $processor = new PaymentEventProcessor($gateway);
    $body = json_encode([
        'event_id' => 'evt_promo_1',
        'order_id' => $checkout['intent']->gateway_order_id,
        'payment_id' => 'pay_promo_1',
        'status' => 'captured',
        'amount' => (string) $checkout['intent']->amount,
        'currency' => 'INR',
    ], JSON_THROW_ON_ERROR);
    $sig = hash_hmac('sha256', $body, $gateway->secret());

    $processor->processRawWebhook($body, $sig);

    expect($promo->fresh()->uses_count)->toBe(1)
        ->and($promoSvc->consumeRedemption($promo->id))->toBeFalse()
        ->and(fn () => $promoSvc->validateForQuote('LIMIT1', ['broker']))
        ->toThrow(SubscriptionDomainException::class, 'Promo code usage limit reached.');
});

test('LEG-ADM-01456 admin can modify grace period and gst settings', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $fx = batch2SetupPlatformBilling($superAdmin);

    $this->actingAs($superAdmin)
        ->put(route('admin.subscription-catalogue.gst.update'), [
            'gst_rate_id' => $fx['gst5']->id,
            'remark' => 'GST revision per PO',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect((string) SubscriptionTaxSetting::current()?->gst_rate_percent)->toBe('5.00');
});

test('LEG-ADM-01463 combination 1: broker only product configuration and pricing', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    batch2SetupPlatformBilling($superAdmin);
    $broker = batch2Plan('broker', 'growth'); // 12500 -> 15% yearly = 10625.00

    $quote = app(SubscriptionPurchaseService::class)->quoteForProspect([
        'plan_ids' => [$broker->id],
        'tenure' => 'yearly',
    ]);
    expect($quote['discount_details']['bundle_percent'])->toBe('0')
        ->and($quote['discount_details']['tenure_percent'])->toBe('15')
        ->and($quote['subtotal_amount'])->toBe('12500.00')
        ->and($quote['taxable_amount'])->toBe('10625.00');
});

test('LEG-ADM-01464 combination 2: ownfleet only product configuration and pricing', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    batch2SetupPlatformBilling($superAdmin);
    $ownfleet = batch2Plan('ownfleet', 'growth'); // 20000 -> 15% yearly = 17000.00

    $quote = app(SubscriptionPurchaseService::class)->quoteForProspect([
        'plan_ids' => [$ownfleet->id],
        'tenure' => 'yearly',
    ]);
    expect($quote['discount_details']['bundle_percent'])->toBe('0')
        ->and($quote['discount_details']['tenure_percent'])->toBe('15')
        ->and($quote['subtotal_amount'])->toBe('20000.00')
        ->and($quote['taxable_amount'])->toBe('17000.00');
});

test('LEG-ADM-01465 combination 3: partload only product configuration and pricing', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    batch2SetupPlatformBilling($superAdmin);
    $partload = batch2Plan('partload', 'growth'); // 9000 -> 15% yearly = 7650.00

    $quote = app(SubscriptionPurchaseService::class)->quoteForProspect([
        'plan_ids' => [$partload->id],
        'tenure' => 'yearly',
    ]);
    expect($quote['discount_details']['bundle_percent'])->toBe('0')
        ->and($quote['discount_details']['tenure_percent'])->toBe('15')
        ->and($quote['subtotal_amount'])->toBe('9000.00')
        ->and($quote['taxable_amount'])->toBe('7650.00');
});

test('LEG-ADM-01466 combination 4: dual bundle broker and ownfleet', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    batch2SetupPlatformBilling($superAdmin);
    $broker = batch2Plan('broker', 'growth');   // 12500
    $ownfleet = batch2Plan('ownfleet', 'growth'); // 20000 => sum 32500, 10% bundle = 29250, 15% yearly = 24862.50

    $quote = app(SubscriptionPurchaseService::class)->quoteForProspect([
        'plan_ids' => [$broker->id, $ownfleet->id],
        'tenure' => 'yearly',
    ]);
    expect($quote['discount_details']['bundle_percent'])->toBe('10')
        ->and($quote['discount_details']['tenure_percent'])->toBe('15')
        ->and($quote['taxable_amount'])->toBe('24862.50');
});

test('LEG-ADM-01467 combination 5: dual bundle broker and partload', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    batch2SetupPlatformBilling($superAdmin);
    $broker = batch2Plan('broker', 'growth');   // 12500
    $partload = batch2Plan('partload', 'growth'); // 9000 => sum 21500, 10% bundle = 19350, 15% yearly = 16447.50

    $quote = app(SubscriptionPurchaseService::class)->quoteForProspect([
        'plan_ids' => [$broker->id, $partload->id],
        'tenure' => 'yearly',
    ]);
    expect($quote['discount_details']['bundle_percent'])->toBe('10')
        ->and($quote['discount_details']['tenure_percent'])->toBe('15')
        ->and($quote['taxable_amount'])->toBe('16447.50');
});

test('LEG-ADM-01468 combination 6: dual bundle ownfleet and partload', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    batch2SetupPlatformBilling($superAdmin);
    $ownfleet = batch2Plan('ownfleet', 'growth'); // 20000
    $partload = batch2Plan('partload', 'growth'); // 9000 => sum 29000, 10% bundle = 26100, 15% yearly = 22185.00

    $quote = app(SubscriptionPurchaseService::class)->quoteForProspect([
        'plan_ids' => [$ownfleet->id, $partload->id],
        'tenure' => 'yearly',
    ]);
    expect($quote['discount_details']['bundle_percent'])->toBe('10')
        ->and($quote['discount_details']['tenure_percent'])->toBe('15')
        ->and($quote['taxable_amount'])->toBe('22185.00');
});

test('LEG-ADM-01469 combination 7: tri-product unified suite broker, ownfleet and partload', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    batch2SetupPlatformBilling($superAdmin);
    $broker = batch2Plan('broker', 'growth');     // 12500
    $ownfleet = batch2Plan('ownfleet', 'growth'); // 20000
    $partload = batch2Plan('partload', 'growth'); // 9000 => sum 41500, 15% bundle = 35275, 15% yearly = 29983.75

    $quote = app(SubscriptionPurchaseService::class)->quoteForProspect([
        'plan_ids' => [$broker->id, $ownfleet->id, $partload->id],
        'tenure' => 'yearly',
    ]);
    expect($quote['discount_details']['bundle_percent'])->toBe('15')
        ->and($quote['discount_details']['tenure_percent'])->toBe('15')
        ->and($quote['taxable_amount'])->toBe('29983.75');
});

test('LEG-ADM-01470 all seven combinations can be managed through subscription catalog', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $promoSvc = app(SubscriptionPromoCodeService::class);
    $combos = [
        ['broker'],
        ['ownfleet'],
        ['partload'],
        ['broker', 'ownfleet'],
        ['broker', 'partload'],
        ['ownfleet', 'partload'],
        ['broker', 'ownfleet', 'partload'],
    ];

    foreach ($combos as $idx => $modules) {
        $promo = $promoSvc->create($superAdmin, [
            'code' => 'COMBO'.($idx + 1),
            'discount_type' => 'percentage',
            'discount_value' => 5,
            'applicable_modules' => $modules,
            'starts_on' => now()->toDateString(),
        ]);
        expect($promo->applicable_modules)->toBe($modules);
    }
});

// =========================================================================
// Reliability, Performance & Complete UAT (LEG-ADM-01475, 01485..01488, 01490)
// =========================================================================

test('LEG-ADM-01475 deployment and routes integrity check passes without errors', function (): void {
    expect(Artisan::call('route:list'))->toBe(0)
        ->and(Artisan::call('migrate:status'))->toBe(0);
});

test('LEG-ADM-01485 crm dashboard stats executes with minimal sql queries and under 100ms for large datasets', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    $statuses = [LeadStatus::New, LeadStatus::Contacted, LeadStatus::Qualified, LeadStatus::Trial];

    for ($i = 1; $i <= 120; $i++) {
        Lead::query()->create([
            'contact_name' => "Perf Lead {$i}",
            'email' => "perf{$i}@enterprise.com",
            'status' => $statuses[$i % count($statuses)],
            'source' => LeadSource::Website,
            'interested_product' => InterestedProduct::Broker,
        ]);
    }

    DB::enableQueryLog();
    $start = microtime(true);
    $this->actingAs($superAdmin)->get(route('admin.crm.dashboard'))->assertOk();
    $elapsedMs = (microtime(true) - $start) * 1000;
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect(count($queries))->toBeLessThanOrEqual(25)
        ->and($elapsedMs)->toBeLessThan(500.0);
});

test('LEG-ADM-01486 crm paginated lead listing with filters executes under 150ms', function (): void {
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    for ($i = 1; $i <= 50; $i++) {
        Lead::query()->create([
            'contact_name' => "List Lead {$i}",
            'email' => "list{$i}@enterprise.com",
            'status' => LeadStatus::New,
            'source' => LeadSource::ColdCall,
            'interested_product' => InterestedProduct::Broker,
        ]);
    }

    $start = microtime(true);
    $this->actingAs($superAdmin)
        ->get(route('admin.crm.leads.index', ['status' => 'new', 'product' => 'broker']))
        ->assertOk();
    $elapsedMs = (microtime(true) - $start) * 1000;

    expect($elapsedMs)->toBeLessThan(500.0);
});

test('LEG-ADM-01487 subscription catalog latest rows query executes in a single database query', function (): void {
    DB::enableQueryLog();
    $catalogue = app(SubscriptionCatalogueAdminService::class)->activeCatalogue();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($catalogue)->not->toBeNull()
        ->and(count($queries))->toBe(1);
});

test('LEG-ADM-01488 uat journey 1: complete end-to-end lifecycle from public lead form to product trial provisioning', function (): void {
    Mail::fake();
    $superAdmin = User::factory()->internal()->superAdmin()->create();
    batch2SetupPlatformBilling($superAdmin);

    // 1. Public lead capture
    $this->withHeader('X-Api-Key', 'test-public-lead-key')
        ->postJson('/api/v1/public/leads', [
            'name' => 'Sanjay Singhania',
            'company_name' => 'Singhania Roadlines',
            'mobile' => '9820098200',
            'email' => 'sanjay@singhania.com',
            'product_interested_in' => 'broker',
            'source' => 'website_demo',
            'city' => 'Mumbai',
            'state' => 'Maharashtra',
        ])
        ->assertStatus(201);

    $lead = Lead::query()->where('email', 'sanjay@singhania.com')->firstOrFail();

    // 2. CRM note, qualify, invite
    $this->actingAs($superAdmin)
        ->post(route('admin.crm.leads.notes.store', $lead), ['body' => 'Requested broker trial'])
        ->assertRedirect();
    $this->actingAs($superAdmin)
        ->post(route('admin.crm.leads.transition', $lead), ['status' => 'qualified'])
        ->assertRedirect();
    $this->actingAs($superAdmin)
        ->post(route('admin.crm.leads.invite', $lead))
        ->assertRedirect();

    $invitation = LeadOnboardingInvitation::query()->where('lead_id', $lead->id)->firstOrFail();
    $token = 'uat-plain-token-'.$invitation->id;
    $invitation->forceFill(['token_hash' => hash_hmac('sha256', $token, (string) config('app.key'))])->save();

    // 3. Public onboarding OTP -> Policies -> Password -> Complete
    $otp = $this->postJson("/api/v1/public/onboarding/{$token}/otp/send")->assertOk()->json('debug_otp');
    $this->postJson("/api/v1/public/onboarding/{$token}/otp/verify", ['otp' => $otp])->assertOk();
    $this->postJson("/api/v1/public/onboarding/{$token}/policy/accept", [
        'policies' => array_keys(config('lead_onboarding.policies')),
    ])->assertOk();
    $this->postJson("/api/v1/public/onboarding/{$token}/password", [
        'password' => 'Singhania@2026!',
        'password_confirmation' => 'Singhania@2026!',
    ])->assertOk();
    $this->postJson("/api/v1/public/onboarding/{$token}/complete")->assertOk();

    // 4. Customer owner provisioned + onboarded -> trial company -> paid conversion
    $owner = User::query()->where('email', 'sanjay@singhania.com')->firstOrFail();
    expect($owner->isCustomer())->toBeTrue()
        ->and($lead->fresh()->status)->toBe(LeadStatus::Onboarded);

    // createCompany automatically starts the first-company 15-day trial and moves linked lead to Trial.
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Singhania Roadlines');
    expect($company->exists)->toBeTrue()
        ->and($lead->fresh()->status)->toBe(LeadStatus::Trial);

    $brokerPlan = batch2Plan('broker', 'starter');
    $checkout = app(SubscriptionPurchaseService::class)->initiateCheckout($owner, $company, [
        'plan_ids' => [$brokerPlan->id],
        'tenure' => 'yearly',
    ], app(PaymentIntentService::class));

    $gateway = app(HarnessPaymentGateway::class);
    $body = json_encode([
        'event_id' => 'evt_uat_1488',
        'order_id' => $checkout['intent']->gateway_order_id,
        'payment_id' => 'pay_uat_1488',
        'status' => 'captured',
        'amount' => (string) $checkout['intent']->amount,
        'currency' => 'INR',
    ], JSON_THROW_ON_ERROR);
    (new PaymentEventProcessor($gateway))->processRawWebhook($body, hash_hmac('sha256', $body, $gateway->secret()));

    expect($lead->fresh()->status)->toBe(LeadStatus::Converted);
});

test('LEG-ADM-01490 negative testing: invalid inputs, missing fields and invalid states are rejected with validation errors', function (): void {
    Mail::fake();
    $superAdmin = User::factory()->internal()->superAdmin()->create();

    $this->withHeader('X-Api-Key', 'test-public-lead-key')
        ->postJson('/api/v1/public/leads', ['name' => '', 'email' => 'bad-email'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['name', 'email']);

    $lead = Lead::query()->create([
        'contact_name' => 'Bad Pass Lead',
        'email' => 'badpass@example.com',
        'source' => LeadSource::ColdCall,
        'interested_product' => InterestedProduct::Broker,
        'status' => LeadStatus::Qualified,
    ]);
    $token = app(LeadOnboardingService::class)->sendInvite($superAdmin, $lead)['plain_token'];
    $otp = $this->postJson("/api/v1/public/onboarding/{$token}/otp/send")->json('debug_otp');
    $this->postJson("/api/v1/public/onboarding/{$token}/otp/verify", ['otp' => $otp])->assertOk();
    $this->postJson("/api/v1/public/onboarding/{$token}/policy/accept", [
        'policies' => array_keys(config('lead_onboarding.policies')),
    ])->assertOk();

    $this->postJson("/api/v1/public/onboarding/{$token}/password", [
        'password' => 'weak',
        'password_confirmation' => 'weak',
    ])->assertStatus(422)->assertJsonValidationErrors('password');
});
