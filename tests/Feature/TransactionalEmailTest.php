<?php

use App\Domains\Crm\CrmLeadAssignmentSettings;
use App\Domains\Crm\Enums\InterestedProduct;
use App\Domains\Crm\Enums\LeadSource;
use App\Domains\Crm\Enums\LeadStatus;
use App\Domains\Crm\Exceptions\CrmDomainException;
use App\Domains\Crm\LeadService;
use App\Domains\Crm\Onboarding\LeadOnboardingService;
use App\Domains\Rbac\RoleAssignmentService;
use App\Mail\LeadCapturedMail;
use App\Mail\OnboardingInvitationMail;
use App\Mail\OnboardingOtpMail;
use App\Mail\OnboardingWelcomeMail;
use App\Mail\SubscriptionInvoiceMail;
use App\Mail\TransactionalMail;
use App\Models\Crm\Lead;
use App\Models\Role;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    config([
        'public_leads.api_key' => 'test-website-lead-key',
        'public_leads.append_enquiry_on_open_duplicate' => true,
        'lead_onboarding.login_url' => 'https://nexus.truckbill.test/login',
    ]);
});

afterEach(function () {
    TenantContextHolder::clear();
});

/**
 * @return array{super: User, admin: User, sales: User}
 */
function mailRecipients(): array
{
    $super = User::factory()->internal()->superAdmin()->create(['email' => 'super@truckbill.test']);
    $admin = app(RoleAssignmentService::class)->createInternalUser($super, [
        'name' => 'Internal Admin',
        'email' => 'admin@truckbill.test',
        'password' => 'password-12345',
    ], Role::query()->where('slug', 'internal.admin')->firstOrFail());
    $sales = User::factory()->internal()->create(['email' => 'sales@truckbill.test']);

    return ['super' => $super, 'admin' => $admin, 'sales' => $sales];
}

function postWebsiteLead(array $overrides = [], array $headers = []): TestResponse
{
    return test()->postJson(route('api.public.leads.store'), array_merge([
        'name' => 'Website Visitor',
        'email' => 'visitor@example.com',
        'mobile' => '9876543210',
        'product_interested_in' => 'broker',
        'source' => 'website_contact',
        'remarks' => 'Call me',
    ], $overrides), array_merge(['Accept' => 'application/json', 'X-Api-Key' => 'test-website-lead-key'], $headers));
}

/**
 * @return array{service: LeadOnboardingService, token: string, lead: Lead}
 */
function onboardingReadyToComplete(User $actor): array
{
    $service = app(LeadOnboardingService::class);
    $lead = Lead::query()->create([
        'contact_name' => 'Asha Transport',
        'email' => 'asha.owner@example.com',
        'source' => LeadSource::Website,
        'interested_product' => InterestedProduct::Broker,
        'status' => LeadStatus::Qualified,
    ]);
    $token = $service->sendInvite($actor, $lead)['plain_token'];
    $otp = $service->sendOtp($token)['plain_otp'];
    $service->verifyOtp($token, $otp);
    $service->acceptPolicies($token, array_keys(config('lead_onboarding.policies')));
    $service->setPassword($token, 'StrongPass123!', 'StrongPass123!');

    return ['service' => $service, 'token' => $token, 'lead' => $lead];
}

test('every TruckBill mailable is queued after commit with retries', function (string $class) {
    $reflection = new ReflectionClass($class);
    $mail = $reflection->newInstanceWithoutConstructor();

    expect($mail)->toBeInstanceOf(TransactionalMail::class)
        ->and($mail)->toBeInstanceOf(ShouldQueueAfterCommit::class)
        ->and($mail->tries)->toBeGreaterThan(1)
        ->and($mail->backoff())->not->toBeEmpty();
})->with([
    LeadCapturedMail::class,
    OnboardingInvitationMail::class,
    OnboardingOtpMail::class,
    OnboardingWelcomeMail::class,
    SubscriptionInvoiceMail::class,
]);

test('website lead queues internal alerts for super and internal admins only', function () {
    Mail::fake();
    ['super' => $super, 'admin' => $admin, 'sales' => $sales] = mailRecipients();

    postWebsiteLead()->assertCreated();

    Mail::assertNothingSent();
    Mail::assertQueuedCount(2);
    Mail::assertQueued(LeadCapturedMail::class, fn (LeadCapturedMail $mail) => $mail->hasTo($super->email)
        && $mail->createdByName === null
        && $mail->lead->email === 'visitor@example.com');
    Mail::assertQueued(LeadCapturedMail::class, fn (LeadCapturedMail $mail) => $mail->hasTo($admin->email));
    Mail::assertNotQueued(LeadCapturedMail::class, fn (LeadCapturedMail $mail) => $mail->hasTo($sales->email)
        || $mail->hasTo('visitor@example.com'));
});

test('automatically assigned website lead also queues the new-lead alert for the assignee', function () {
    Mail::fake();
    ['super' => $super, 'admin' => $admin, 'sales' => $sales] = mailRecipients();
    app(CrmLeadAssignmentSettings::class)->update($super, true, $sales->id);

    postWebsiteLead()->assertCreated();

    $lead = Lead::query()->where('email', 'visitor@example.com')->firstOrFail();
    expect($lead->assigned_to_user_id)->toBe($sales->id);
    Mail::assertQueuedCount(3);
    Mail::assertQueued(LeadCapturedMail::class, fn (LeadCapturedMail $mail) => $mail->hasTo($super->email));
    Mail::assertQueued(LeadCapturedMail::class, fn (LeadCapturedMail $mail) => $mail->hasTo($admin->email));
    Mail::assertQueued(LeadCapturedMail::class, fn (LeadCapturedMail $mail) => $mail->hasTo($sales->email));
});

test('automatically assigned admin receives only one new-lead alert', function () {
    Mail::fake();
    ['super' => $super, 'admin' => $admin] = mailRecipients();
    app(CrmLeadAssignmentSettings::class)->update($super, true, $admin->id);

    postWebsiteLead()->assertCreated();

    Mail::assertQueuedCount(2);
    expect(Mail::queued(LeadCapturedMail::class)->filter(
        fn (LeadCapturedMail $mail): bool => $mail->hasTo($admin->email)
    ))->toHaveCount(1);
    expect(Mail::queued(LeadCapturedMail::class)->filter(
        fn (LeadCapturedMail $mail): bool => $mail->hasTo($super->email)
    ))->toHaveCount(1);
});

test('unassigned website lead keeps the existing admin notification recipients', function () {
    Mail::fake();
    ['super' => $super, 'admin' => $admin, 'sales' => $sales] = mailRecipients();
    app(CrmLeadAssignmentSettings::class)->update($super, false, $sales->id);

    postWebsiteLead()->assertCreated();

    $lead = Lead::query()->where('email', 'visitor@example.com')->firstOrFail();
    expect($lead->assigned_to_user_id)->toBeNull();
    Mail::assertQueuedCount(2);
    Mail::assertQueued(LeadCapturedMail::class, fn (LeadCapturedMail $mail) => $mail->hasTo($super->email));
    Mail::assertQueued(LeadCapturedMail::class, fn (LeadCapturedMail $mail) => $mail->hasTo($admin->email));
    Mail::assertNotQueued(LeadCapturedMail::class, fn (LeadCapturedMail $mail) => $mail->hasTo($sales->email));
});

test('website lead capture succeeds when new-lead mail dispatch fails', function () {
    ['super' => $super, 'sales' => $sales] = mailRecipients();
    app(CrmLeadAssignmentSettings::class)->update($super, true, $sales->id);
    Mail::shouldReceive('to')->andThrow(new RuntimeException('Mail dispatch failed'));

    postWebsiteLead()->assertCreated();

    $lead = Lead::query()->where('email', 'visitor@example.com')->firstOrFail();
    expect($lead->assigned_to_user_id)->toBe($sales->id);
});

test('replayed and appended website enquiries send no further lead alerts', function () {
    Mail::fake();
    mailRecipients();

    postWebsiteLead([], ['Idempotency-Key' => 'idem-1'])->assertCreated();
    postWebsiteLead([], ['Idempotency-Key' => 'idem-1'])->assertOk()->assertJsonPath('meta.replayed', true);
    postWebsiteLead(['remarks' => 'Second enquiry'], ['Idempotency-Key' => 'idem-2'])
        ->assertOk()
        ->assertJsonPath('meta.appended', true);

    Mail::assertQueuedCount(2);
});

test('manual lead creation sends no new-lead alerts; updates and rejected duplicates send nothing', function () {
    Mail::fake();
    ['super' => $super] = mailRecipients();
    $service = app(LeadService::class);

    $lead = $service->create($super, [
        'contact_name' => 'Manual Lead',
        'email' => 'manual@example.com',
        'source' => LeadSource::Referral,
        'interested_product' => InterestedProduct::OwnFleet,
    ]);

    Mail::assertNothingQueued();

    $service->update($super, $lead, ['contact_name' => 'Manual Lead Renamed']);
    expect(fn () => $service->create($super, [
        'contact_name' => 'Manual Lead Again',
        'email' => 'manual@example.com',
        'source' => LeadSource::Referral,
        'interested_product' => InterestedProduct::OwnFleet,
    ]))->toThrow(CrmDomainException::class);

    Mail::assertNothingQueued();
});

test('queued mail is released only after the business transaction commits', function () {
    config(['mail.default' => 'array']);
    $sent = 0;
    Event::listen(MessageSent::class, function () use (&$sent): void {
        $sent++;
    });
    $mail = fn () => new OnboardingWelcomeMail('invitation-rollback', 'Asha', 'https://nexus.truckbill.test/login');

    try {
        DB::transaction(function () use ($mail): void {
            Mail::to('rollback@example.com')->send($mail());
            throw new RuntimeException('business failure');
        });
    } catch (RuntimeException) {
    }
    expect($sent)->toBe(0);

    DB::transaction(fn () => Mail::to('commit@example.com')->send($mail()));
    expect($sent)->toBe(1);
});

test('a delivery key is sent at most once across retries and repeated dispatch', function () {
    config(['mail.default' => 'array']);
    $sent = 0;
    Event::listen(MessageSent::class, function () use (&$sent): void {
        $sent++;
    });

    Mail::to('owner@example.com')->send(new OnboardingWelcomeMail('invitation-once', 'Asha', 'https://nexus.truckbill.test/login'));
    Mail::to('owner@example.com')->send(new OnboardingWelcomeMail('invitation-once', 'Asha', 'https://nexus.truckbill.test/login'));
    Mail::to('owner@example.com')->send(new OnboardingWelcomeMail('invitation-other', 'Asha', 'https://nexus.truckbill.test/login'));

    expect($sent)->toBe(2);
});

test('welcome email is queued once, only after onboarding completes, without the password', function () {
    Mail::fake();
    ['super' => $super] = mailRecipients();
    ['service' => $service, 'token' => $token] = onboardingReadyToComplete($super);

    Mail::assertQueued(OnboardingInvitationMail::class, 1);
    Mail::assertQueued(OnboardingOtpMail::class, 1);
    Mail::assertNotQueued(OnboardingWelcomeMail::class);

    $result = $service->complete($token);

    Mail::assertQueued(OnboardingWelcomeMail::class, function (OnboardingWelcomeMail $mail) use ($result): bool {
        $html = $mail->render();

        return $mail->hasTo($result['user']->email)
            && $mail->loginUrl === 'https://nexus.truckbill.test/login'
            && str_contains($html, 'Hi Asha Transport,')
            && str_contains($html, 'https://nexus.truckbill.test/login')
            && ! str_contains($html, 'StrongPass123!');
    });
    expect(fn () => $service->complete($token))->toThrow(CrmDomainException::class);
    Mail::assertQueued(OnboardingWelcomeMail::class, 1);
});

test('emails render the shared legacy TruckBill layout', function () {
    $lead = Lead::query()->create([
        'contact_name' => 'Layout Lead',
        'email' => 'layout@example.com',
        'source' => LeadSource::Website,
        'interested_product' => InterestedProduct::Partload,
        'status' => LeadStatus::New,
    ]);

    $mails = [
        new LeadCapturedMail($lead, 'super@truckbill.test'),
        new OnboardingInvitationMail('inv-1', 'Asha', 'https://truckbill.in/onboarding/abc', 7),
        new OnboardingOtpMail('otp-1', '482913', 3),
        new OnboardingWelcomeMail('inv-1', 'Asha', 'https://nexus.truckbill.test/login'),
    ];

    foreach ($mails as $mail) {
        $html = $mail->render();
        expect($html)
            ->toContain(config('mail-brand.asset_url').'/logo.png')
            ->toContain('Transport. Billing. Simplified.')
            ->toContain('Need help?')
            ->toContain('mailto:'.config('mail-brand.support_email'))
            ->toContain('#17A762')
            ->toContain('All rights reserved.');
    }

    expect($mails[0]->render())->toContain('Layout Lead')->toContain('View lead')
        ->and($mails[2]->render())->toContain('482913')
        ->and($mails[3]->render())->toContain('Log In to TruckBill');
});
