<?php

use App\Domains\Communications\CommunicationRecipientResolver;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Subscription\Contract\CompanySubscriptionContractService;
use App\Domains\Subscription\Enums\SubscriptionLifecycleStatus;
use App\Domains\Subscription\Enums\SubscriptionTenure;
use App\Domains\Subscription\Lifecycle\SubscriptionLifecycleService;
use App\Domains\Subscription\Payments\PaymentEventProcessor;
use App\Domains\Subscription\Payments\PaymentIntentService;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\CommunicationEvent;
use App\Models\Company;
use App\Models\CompanyCommunicationPreference;
use App\Models\CompanySubscription;
use App\Models\CompanySubscriptionTrial;
use App\Models\InAppNotification;
use App\Models\NotificationPreference;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\CommunicationFoundationSeeder;
use Tests\Support\Payments\HarnessPaymentGateway;

beforeEach(function (): void {
    $this->seed(CommunicationFoundationSeeder::class);
});

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

/**
 * @return array{owner: User, company: Company}
 */
function subscriptionAlertOwnerCompany(string $name): array
{
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, $name);

    return ['owner' => $owner, 'company' => $company];
}

function subscriptionAlertDisableInApp(Company $company, User $owner, string $eventCode): void
{
    CompanyCommunicationPreference::query()->create([
        'company_id' => $company->id,
        'branch_id' => null,
        'branch_scope_key' => CompanyCommunicationPreference::scopeKeyFor(null),
        'event_code' => $eventCode,
        'channel' => CommunicationChannel::InApp->value,
        'enabled' => false,
        'dispatch_mode' => 'manual',
        'recipient_roles' => ['operator'],
    ]);

    NotificationPreference::query()->create([
        'user_id' => $owner->id,
        'company_id' => $company->id,
        'event_code' => $eventCode,
        'channel' => CommunicationChannel::InApp->value,
        'enabled' => false,
    ]);
}

function subscriptionAlertActivatePaid(
    User $owner,
    Company $company,
    SubscriptionLifecycleService $lifecycle,
    string $paidThrough,
): CompanySubscription {
    $catalogue = SubscriptionCatalogueVersion::query()->where('code', 'v2026-initial')->firstOrFail();
    $plan = SubscriptionPlan::query()
        ->where('catalogue_version_id', $catalogue->id)
        ->where('is_active', true)
        ->firstOrFail();
    test()->actingAs($owner);
    $draft = app(CompanySubscriptionContractService::class)->createDraftContract(
        actor: $owner,
        company: $company,
        catalogue: $catalogue,
        planIds: [$plan->id],
        tenure: SubscriptionTenure::Yearly,
        commonRenewalDate: CarbonImmutable::parse('2027-01-01'),
    );

    return $lifecycle->activateAfterVerifiedPayment(
        $draft,
        CarbonImmutable::parse($paidThrough),
        $owner,
    );
}

test('a failed subscription payment writes one in-app alert that preferences cannot disable', function (): void {
    ['owner' => $owner, 'company' => $company] = subscriptionAlertOwnerCompany('Fail Alert Co');
    subscriptionAlertDisableInApp($company, $owner, 'admin.subscription.payment_failed');
    $catalogue = SubscriptionCatalogueVersion::query()->where('code', 'v2026-initial')->firstOrFail();
    $plan = SubscriptionPlan::query()
        ->where('catalogue_version_id', $catalogue->id)
        ->where('is_active', true)
        ->firstOrFail();
    $this->actingAs($owner);
    $draft = app(CompanySubscriptionContractService::class)->createDraftContract(
        actor: $owner,
        company: $company,
        catalogue: $catalogue,
        planIds: [$plan->id],
        tenure: SubscriptionTenure::Yearly,
        commonRenewalDate: CarbonImmutable::parse('2027-01-01'),
    );
    $draft->forceFill(['status' => 'pending_payment'])->save();
    $gateway = new HarnessPaymentGateway;
    $intent = (new PaymentIntentService($gateway))->create(
        $company,
        'subscription_activation',
        '500.00',
        'fail-alert-1',
        subscription: $draft,
    );
    $event = [
        'event_id' => 'evt_fail_alert',
        'event_type' => 'payment.failed',
        'order_id' => $intent->gateway_order_id,
        'payment_id' => 'pay_fail_alert',
        'status' => 'failed',
        'amount' => '500.00',
        'currency' => 'INR',
    ];

    $signed = $gateway->signWebhook($event);
    (new PaymentEventProcessor($gateway))->processVerifiedEvent(
        $signed['raw'],
        $signed['signature'],
        $event,
        $gateway->secret(),
    );

    $notification = InAppNotification::query()
        ->where('company_id', $company->id)
        ->where('event_code', 'admin.subscription.payment_failed')
        ->sole();
    expect(CommunicationEvent::query()->where('code', 'admin.subscription.payment_failed')->firstOrFail()->mandatory)->toBeTrue()
        ->and($notification->recipient_user_id)->toBe($owner->id)
        ->and($notification->body)->toContain('500.00');

    $event['event_id'] = 'evt_fail_alert_repeat';
    $repeat = $gateway->signWebhook($event);
    (new PaymentEventProcessor($gateway))->processVerifiedEvent(
        $repeat['raw'],
        $repeat['signature'],
        $event,
        $gateway->secret(),
    );

    expect(InAppNotification::query()
        ->where('company_id', $company->id)
        ->where('event_code', 'admin.subscription.payment_failed')
        ->count())->toBe(1);
});

test('the lifecycle command writes one grace alert and a repeat run does not write another', function (): void {
    $frozen = CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC');
    Carbon::setTestNow($frozen);
    CarbonImmutable::setTestNow($frozen);
    ['owner' => $owner, 'company' => $company] = subscriptionAlertOwnerCompany('Grace Alert Co');
    subscriptionAlertDisableInApp($company, $owner, 'admin.subscription.grace_started');
    $lifecycle = app(SubscriptionLifecycleService::class);
    subscriptionAlertActivatePaid($owner, $company, $lifecycle, '2026-06-14');

    expect($lifecycle->effectiveStatus($company)['status'])->toBe(SubscriptionLifecycleStatus::PaidGrace);

    $this->artisan('subscription:evaluate-lifecycle')->assertSuccessful();

    $notification = InAppNotification::query()
        ->where('company_id', $company->id)
        ->where('event_code', 'admin.subscription.grace_started')
        ->sole();
    expect($notification->recipient_user_id)->toBe($owner->id)
        ->and(InAppNotification::query()
            ->where('company_id', $company->id)
            ->where('event_code', 'admin.subscription.restricted')
            ->count())->toBe(0);

    $this->artisan('subscription:evaluate-lifecycle')->assertSuccessful();

    expect(InAppNotification::query()
        ->where('company_id', $company->id)
        ->where('event_code', 'admin.subscription.grace_started')
        ->count())->toBe(1);
});

test('an in-term subscription does not write a grace or restricted alert', function (): void {
    $clock = new SubscriptionClock;
    $clock->freeze(CarbonImmutable::parse('2026-01-20 12:00:00', 'UTC'));
    ['owner' => $owner, 'company' => $company] = subscriptionAlertOwnerCompany('Active Alert Co');
    $lifecycle = new SubscriptionLifecycleService(clock: $clock);
    subscriptionAlertActivatePaid($owner, $company, $lifecycle, '2026-02-01');

    expect($lifecycle->effectiveStatus($company)['status'])->toBe(SubscriptionLifecycleStatus::Active);

    expect($lifecycle->dispatchDueLifecycleAlerts())->toBe(0)
        ->and(InAppNotification::query()->where('company_id', $company->id)->whereIn('event_code', [
            'admin.subscription.grace_started',
            'admin.subscription.restricted',
        ])->count())->toBe(0);
});

test('a paid subscription past grace writes one restricted alert that preferences cannot disable', function (): void {
    $clock = new SubscriptionClock;
    $clock->freeze(CarbonImmutable::parse('2026-02-12 00:00:00', 'UTC'));
    ['owner' => $owner, 'company' => $company] = subscriptionAlertOwnerCompany('Restricted Alert Co');
    subscriptionAlertDisableInApp($company, $owner, 'admin.subscription.restricted');
    $lifecycle = new SubscriptionLifecycleService(clock: $clock);
    subscriptionAlertActivatePaid($owner, $company, $lifecycle, '2026-02-01');

    expect($lifecycle->effectiveStatus($company)['status'])->toBe(SubscriptionLifecycleStatus::Restricted);

    $lifecycle->dispatchDueLifecycleAlerts();

    $notification = InAppNotification::query()
        ->where('company_id', $company->id)
        ->where('event_code', 'admin.subscription.restricted')
        ->sole();
    expect($notification->recipient_user_id)->toBe($owner->id)
        ->and(InAppNotification::query()
            ->where('company_id', $company->id)
            ->where('event_code', 'admin.subscription.grace_started')
            ->count())->toBe(0);

    $lifecycle->dispatchDueLifecycleAlerts();

    expect(InAppNotification::query()
        ->where('company_id', $company->id)
        ->where('event_code', 'admin.subscription.restricted')
        ->count())->toBe(1);
});

test('an expired trial with no paid subscription writes one restricted alert', function (): void {
    $clock = new SubscriptionClock;
    $clock->freeze(CarbonImmutable::parse('2026-01-17 00:00:00', 'UTC'));
    ['owner' => $owner, 'company' => $company] = subscriptionAlertOwnerCompany('Trial Restricted Co');
    subscriptionAlertDisableInApp($company, $owner, 'admin.subscription.restricted');
    CompanySubscriptionTrial::query()->where('company_id', $company->id)->update([
        'starts_at' => CarbonImmutable::parse('2026-01-01 00:00:00', 'UTC'),
        'ends_at' => CarbonImmutable::parse('2026-01-16 00:00:00', 'UTC'),
    ]);
    $lifecycle = new SubscriptionLifecycleService(clock: $clock);

    expect($lifecycle->effectiveStatus($company)['status'])->toBe(SubscriptionLifecycleStatus::Restricted);

    $lifecycle->dispatchDueLifecycleAlerts();
    $lifecycle->dispatchDueLifecycleAlerts();

    $notification = InAppNotification::query()
        ->where('company_id', $company->id)
        ->where('event_code', 'admin.subscription.restricted')
        ->sole();
    expect($notification->recipient_user_id)->toBe($owner->id);
});

test('an in-app preference still disables a non-mandatory event', function (): void {
    ['owner' => $owner, 'company' => $company] = subscriptionAlertOwnerCompany('Optional Alert Co');
    subscriptionAlertDisableInApp($company, $owner, 'bilty.created');

    $optional = app(CommunicationRecipientResolver::class)->resolvePolicy(
        $company,
        null,
        'bilty.created',
        CommunicationChannel::InApp,
    );
    $mandatory = app(CommunicationRecipientResolver::class)->resolvePolicy(
        $company,
        null,
        'admin.subscription.trial_expiring',
        CommunicationChannel::InApp,
    );

    expect($optional['enabled'])->toBeFalse()
        ->and($mandatory['enabled'])->toBeTrue()
        ->and($mandatory['recipient_roles'])->toBe([]);
});
