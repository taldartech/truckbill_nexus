<?php

declare(strict_types=1);

use App\Domains\Communications\CommunicationCreditService;
use App\Domains\Communications\CommunicationDispatchService;
use App\Domains\Communications\CommunicationProviderRegistry;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationCreditEntryType;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Domains\Company\CompanyWorkspaceService;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Jobs\ProcessCommunicationDeliveryJob;
use App\Models\CommunicationConsent;
use App\Models\CommunicationCreditLedgerEntry;
use App\Models\CommunicationDeliveryRequest;
use App\Models\Company;
use App\Models\CompanySubscriptionTrial;
use App\Models\User;
use Database\Seeders\CommunicationFoundationSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

function grantCommunicationConsent(Company $company, string $subjectId, string $channel): void
{
    CompanySubscriptionTrial::query()->firstOrCreate(
        ['company_id' => $company->id],
        [
            'owner_user_id' => $company->owner_user_id,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(13),
            'modules_json' => ['broker'],
        ],
    );

    CommunicationConsent::query()->create([
        'company_id' => $company->id,
        'subject_type' => 'party',
        'subject_id' => $subjectId,
        'channel' => $channel,
        'status' => 'granted',
        'consented_at' => now(),
    ]);
}

test('communication credits reserve and release on failed delivery', function (): void {
    $this->seed(CommunicationFoundationSeeder::class);
    Mail::fake();
    Queue::fake();

    $company = Company::factory()->create();
    grantCommunicationConsent($company, 'party-email-1', 'email');
    $credits = app(CommunicationCreditService::class);

    $credits->record(
        $company,
        CommunicationChannel::Email,
        CommunicationCreditEntryType::Included,
        5_000_000,
    );

    expect($credits->availableMicros($company, CommunicationChannel::Email))->toBe(5_000_000);

    $request = app(CommunicationDispatchService::class)->queue(
        $company,
        'document.manual_share',
        CommunicationChannel::Email,
        ['subject' => 'Test', 'body' => 'Hello'],
        ['email' => 'ops@example.test', 'subject_type' => 'party', 'subject_id' => 'party-email-1'],
        creditMicros: 1_000_000,
    );

    expect(CommunicationCreditLedgerEntry::query()->where('company_id', $company->id)->count())->toBe(2);
    expect($credits->availableMicros($company, CommunicationChannel::Email))->toBe(4_000_000);
    Queue::assertPushed(ProcessCommunicationDeliveryJob::class);

    $job = new ProcessCommunicationDeliveryJob($request->id);
    $job->handle(app(CommunicationProviderRegistry::class), $credits);

    $request->refresh();
    expect($request->status)->toBe(CommunicationDeliveryStatus::Failed->value);
    expect($credits->availableMicros($company, CommunicationChannel::Email))->toBe(5_000_000);
});

test('duplicate communication delivery dedupes on company and dedupe key', function (): void {
    $this->seed(CommunicationFoundationSeeder::class);
    $company = Company::factory()->create();
    grantCommunicationConsent($company, 'party-sms-1', 'sms');
    $dispatch = app(CommunicationDispatchService::class);

    $first = $dispatch->queue(
        $company,
        'document.manual_share',
        CommunicationChannel::Sms,
        ['to_mobile' => '9876543210', 'body' => 'Hi'],
        ['mobile' => '9876543210', 'subject_type' => 'party', 'subject_id' => 'party-sms-1'],
        dedupeKey: 'dedupe-1',
        creditMicros: 0,
    );

    $second = $dispatch->queue(
        $company,
        'document.manual_share',
        CommunicationChannel::Sms,
        ['to_mobile' => '9876543210', 'body' => 'Hi'],
        ['mobile' => '9876543210', 'subject_type' => 'party', 'subject_id' => 'party-sms-1'],
        dedupeKey: 'dedupe-1',
        creditMicros: 0,
    );

    expect($second->id)->toBe($first->id);
    expect(CommunicationDeliveryRequest::query()->count())->toBe(1);
});

test('deactivating a membership emits an in-app notification after commit', function (): void {
    $this->seed(CommunicationFoundationSeeder::class);

    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $workspace = app(CompanyWorkspaceService::class);
    $company = $workspace->createCompany($owner, 'Notify Co');
    $member = User::factory()->customer()->create(['email_verified_at' => now()]);
    $membership = $workspace->addMembership($company, $member, 'Join');

    loginOwnerPanelCustomer($owner);
    $this->withoutMiddleware([
        EnsureEmailIsVerified::class,
        EnforceWebSessionPolicy::class,
    ]);

    $this->post(route('owner.companies.users.deactivate', [
        'company' => $company,
        'membership' => $membership,
    ]), ['remark' => 'Left organisation'])
        ->assertRedirect();

    $membership->refresh();
    $user = $membership->user;
    expect($user)->not->toBeNull();

    /** @var User $user */
    $this->assertDatabaseHas('in_app_notifications', [
        'recipient_user_id' => $user->id,
        'event_code' => 'user.membership.deactivated',
        'company_id' => $company->id,
    ]);
});
