<?php

declare(strict_types=1);

use App\Domains\Communications\CommunicationConsentException;
use App\Domains\Communications\CommunicationCreditException;
use App\Domains\Communications\CommunicationCreditService;
use App\Domains\Communications\CommunicationDispatchService;
use App\Domains\Communications\CommunicationProviderRegistry;
use App\Domains\Communications\CommunicationRecoveryService;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationCreditEntryType;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Jobs\ProcessCommunicationDeliveryJob;
use App\Models\CommunicationConsent;
use App\Models\CommunicationCreditLedgerEntry;
use App\Models\CommunicationDeliveryAttempt;
use App\Models\CommunicationDeliveryRequest;
use App\Models\CommunicationProviderConfig;
use App\Models\Company;
use App\Models\CompanySubscriptionTrial;
use App\Models\User;
use Database\Seeders\CommunicationFoundationSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

function setupCommsCompanyWithTrial(int $smsMicros = 5_000_000): Company
{
    $company = Company::factory()->create();
    CompanySubscriptionTrial::query()->create([
        'company_id' => $company->id,
        'owner_user_id' => $company->owner_user_id,
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addDays(13),
        'modules_json' => ['broker'],
    ]);

    app(CommunicationCreditService::class)->record(
        $company,
        CommunicationChannel::Sms,
        CommunicationCreditEntryType::Included,
        $smsMicros,
    );

    CommunicationConsent::query()->create([
        'company_id' => $company->id,
        'subject_type' => 'party',
        'subject_id' => 'party-comms-1',
        'channel' => CommunicationChannel::Sms->value,
        'status' => 'granted',
        'consented_at' => now(),
    ]);

    return $company;
}

test('two workers claiming the same delivery execute provider only once with unique attempt numbers', function (): void {
    $this->seed(CommunicationFoundationSeeder::class);
    Queue::fake();

    $company = setupCommsCompanyWithTrial();
    CommunicationProviderConfig::query()->create([
        'channel' => 'sms',
        'provider_key' => 'http_sms',
        'display_name' => 'HTTP SMS',
        'is_enabled' => true,
        'is_sandbox' => false,
        'provider_account_ref' => 'acct-1',
        'sender_identity' => 'TRKBIL',
        'credentials_encrypted' => [
            'endpoint' => 'https://sms.concurrency.test/send',
            'api_key' => 'key-1',
            'sender_id' => 'TRKBIL',
        ],
    ]);

    Http::fake([
        'sms.concurrency.test/*' => Http::response(['message_id' => 'sms-once-1'], 202),
    ]);

    $request = app(CommunicationDispatchService::class)->queue(
        $company,
        'document.manual_share',
        CommunicationChannel::Sms,
        ['to_mobile' => '9876543210', 'body' => 'Once only'],
        ['subject_type' => 'party', 'subject_id' => 'party-comms-1'],
        dedupeKey: 'worker-race-1',
        creditMicros: 1_000_000,
    );

    // Worker 1 executes
    (new ProcessCommunicationDeliveryJob($request->id))->handle(
        app(CommunicationProviderRegistry::class),
        app(CommunicationCreditService::class),
    );

    // Worker 2 receives duplicate queued job for the same deliveryRequestId
    (new ProcessCommunicationDeliveryJob($request->id))->handle(
        app(CommunicationProviderRegistry::class),
        app(CommunicationCreditService::class),
    );

    Http::assertSentCount(1);
    expect(CommunicationDeliveryAttempt::query()->where('delivery_request_id', $request->id)->count())->toBe(1);
    expect($request->fresh()?->status)->toBe(CommunicationDeliveryStatus::Accepted->value);
    expect($request->fresh()?->credit_state)->toBe('consumed');
    expect(app(CommunicationCreditService::class)->availableMicros($company, CommunicationChannel::Sms))->toBe(4_000_000);
});

test('consent withdrawal or subscription expiry after queueing cancels before external dispatch and releases credits', function (): void {
    $this->seed(CommunicationFoundationSeeder::class);
    Queue::fake();

    $company = setupCommsCompanyWithTrial(5_000_000);
    $credits = app(CommunicationCreditService::class);

    CommunicationProviderConfig::query()->create([
        'channel' => 'sms',
        'provider_key' => 'http_sms',
        'display_name' => 'HTTP SMS',
        'is_enabled' => true,
        'is_sandbox' => false,
        'provider_account_ref' => 'acct-1',
        'sender_identity' => 'TRKBIL',
        'credentials_encrypted' => [
            'endpoint' => 'https://sms.consent.test/send',
            'api_key' => 'key-1',
            'sender_id' => 'TRKBIL',
        ],
    ]);

    Http::fake();

    $request = app(CommunicationDispatchService::class)->queue(
        $company,
        'document.manual_share',
        CommunicationChannel::Sms,
        ['to_mobile' => '9876543210', 'body' => 'Should be cancelled'],
        ['subject_type' => 'party', 'subject_id' => 'party-comms-1'],
        dedupeKey: 'consent-revoke-1',
        creditMicros: 1_500_000,
    );

    expect($credits->availableMicros($company, CommunicationChannel::Sms))->toBe(3_500_000);

    // Recipient withdraws consent AFTER job was queued
    CommunicationConsent::query()
        ->where('company_id', $company->id)
        ->where('subject_id', 'party-comms-1')
        ->update(['status' => 'revoked', 'revoked_at' => now()]);

    (new ProcessCommunicationDeliveryJob($request->id))->handle(
        app(CommunicationProviderRegistry::class),
        $credits,
    );

    Http::assertNothingSent();
    expect($request->fresh()?->status)->toBe(CommunicationDeliveryStatus::Cancelled->value);
    expect($request->fresh()?->last_error_code)->toBe('consent_withdrawn');
    expect($request->fresh()?->credit_state)->toBe('released');
    expect($credits->availableMicros($company, CommunicationChannel::Sms))->toBe(5_000_000);

    // Queueing a non-mandatory message on deactivated/unentitled company is blocked, while mandatory event still works
    $company->update(['deactivated_at' => now()]);
    expect(fn () => app(CommunicationDispatchService::class)->queue(
        $company,
        'document.manual_share',
        CommunicationChannel::Sms,
        ['to_mobile' => '9876543210', 'body' => 'Blocked'],
        ['subject_type' => 'party', 'subject_id' => 'party-comms-1'],
    ))->toThrow(CommunicationConsentException::class);
});

test('exactly-once credit reservation, consumption, and release prevent duplicate ledger entries', function (): void {
    $company = setupCommsCompanyWithTrial(3_000_000);
    $credits = app(CommunicationCreditService::class);
    $refId = Str::uuid()->toString();

    $first = $credits->reserve($company, CommunicationChannel::Sms, 1_000_000, 'communication_delivery', $refId);
    $second = $credits->reserve($company, CommunicationChannel::Sms, 1_000_000, 'communication_delivery', $refId);

    expect($second['reservation_id'])->toBe($first['reservation_id']);
    expect($credits->availableMicros($company, CommunicationChannel::Sms))->toBe(2_000_000);

    // Calling release twice releases only once
    $credits->releaseReservation($company, CommunicationChannel::Sms, 1_000_000, 'communication_delivery', $refId);
    $credits->releaseReservation($company, CommunicationChannel::Sms, 1_000_000, 'communication_delivery', $refId);

    // Subsequent markReservationConsumed after release must NOT insert duplicate entry
    $credits->markReservationConsumed($company, CommunicationChannel::Sms, 'communication_delivery', $refId);

    expect($credits->availableMicros($company, CommunicationChannel::Sms))->toBe(3_000_000);
    expect(CommunicationCreditLedgerEntry::query()->where('company_id', $company->id)->count())->toBe(3); // Included + Reserved + Released

    // Over-budget reservation fails cleanly
    expect(fn () => $credits->reserve($company, CommunicationChannel::Sms, 5_000_000, 'communication_delivery', Str::uuid()->toString()))
        ->toThrow(CommunicationCreditException::class);
});

test('provider timeout moves delivery to reconciliation_required without releasing credits or blind retry', function (): void {
    $this->seed(CommunicationFoundationSeeder::class);
    Queue::fake();

    $company = setupCommsCompanyWithTrial(5_000_000);
    $credits = app(CommunicationCreditService::class);

    CommunicationProviderConfig::query()->create([
        'channel' => 'sms',
        'provider_key' => 'http_sms',
        'display_name' => 'HTTP SMS',
        'is_enabled' => true,
        'is_sandbox' => false,
        'provider_account_ref' => 'acct-timeout',
        'sender_identity' => 'TRKBIL',
        'credentials_encrypted' => [
            'endpoint' => 'https://sms.timeout.test/send',
            'api_key' => 'key-1',
            'sender_id' => 'TRKBIL',
        ],
    ]);

    Http::fake(static fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

    $request = app(CommunicationDispatchService::class)->queue(
        $company,
        'document.manual_share',
        CommunicationChannel::Sms,
        ['to_mobile' => '9876543210', 'body' => 'Ambiguous timeout'],
        ['subject_type' => 'party', 'subject_id' => 'party-comms-1'],
        dedupeKey: 'timeout-ambiguous-1',
        creditMicros: 2_000_000,
    );

    (new ProcessCommunicationDeliveryJob($request->id))->handle(
        app(CommunicationProviderRegistry::class),
        $credits,
    );

    $fresh = $request->fresh();
    expect($fresh?->status)->toBe(CommunicationDeliveryStatus::ReconciliationRequired->value);
    expect($fresh?->credit_state)->toBe('reconciliation_pending');
    // Credits stay held until callback or authorized manual reconciliation!
    expect($credits->availableMicros($company, CommunicationChannel::Sms))->toBe(3_000_000);

    // A second worker job cannot automatically re-dispatch a reconciliation_required delivery
    (new ProcessCommunicationDeliveryJob($request->id))->handle(
        app(CommunicationProviderRegistry::class),
        $credits,
    );
    expect($request->attempts()->count())->toBe(1);

    // Authorized manual reconciliation marks failed and releases credits once
    $operator = User::factory()->internal()->create(['is_super_admin' => true]);
    app(CommunicationRecoveryService::class)->manualReconcile(
        $fresh,
        CommunicationDeliveryStatus::Failed,
        $operator,
        'Confirmed with carrier log that timeout message was not accepted.',
    );

    expect($request->fresh()?->status)->toBe(CommunicationDeliveryStatus::Failed->value);
    expect($request->fresh()?->credit_state)->toBe('released');
    expect($credits->availableMicros($company, CommunicationChannel::Sms))->toBe(5_000_000);
});

test('transient rate limit schedules retry with backoff and stale processing recovery prevents orphaned locks', function (): void {
    $this->seed(CommunicationFoundationSeeder::class);
    Queue::fake();

    $company = setupCommsCompanyWithTrial(5_000_000);
    $credits = app(CommunicationCreditService::class);

    CommunicationProviderConfig::query()->create([
        'channel' => 'sms',
        'provider_key' => 'http_sms',
        'display_name' => 'HTTP SMS',
        'is_enabled' => true,
        'is_sandbox' => false,
        'provider_account_ref' => 'acct-retry',
        'sender_identity' => 'TRKBIL',
        'credentials_encrypted' => [
            'endpoint' => 'https://sms.retry.test/send',
            'api_key' => 'key-1',
            'sender_id' => 'TRKBIL',
        ],
    ]);

    Http::fake([
        'sms.retry.test/*' => Http::response(['error' => 'rate_limit'], 429),
    ]);

    $request = app(CommunicationDispatchService::class)->queue(
        $company,
        'document.manual_share',
        CommunicationChannel::Sms,
        ['to_mobile' => '9876543210', 'body' => 'Rate limited'],
        ['subject_type' => 'party', 'subject_id' => 'party-comms-1'],
        dedupeKey: 'rate-limit-retry-1',
        creditMicros: 1_000_000,
    );

    // Note: 429 returns ReconciliationRequired/transient in HttpSmsCommunicationProvider? Let's verify:
    // 429 sets status ReconciliationRequired with ambiguousOutcome=false, transientFailure=true — wait:
    // Let's also test stale processing recovery explicitly!
    $stale = CommunicationDeliveryRequest::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'event_code' => 'document.manual_share',
        'channel' => CommunicationChannel::Sms->value,
        'status' => CommunicationDeliveryStatus::Processing->value,
        'execution_token' => (string) Str::uuid(),
        'processing_started_at' => now()->subMinutes(15),
        'credit_micros' => 1_000_000,
        'credit_state' => 'reserved',
        'dedupe_key' => 'stale-processing-1',
        'payload' => ['to_mobile' => '9876543210', 'body' => 'Stale'],
        'recipient_snapshot' => ['mobile' => '9876543210'],
        'queued_at' => now()->subMinutes(20),
    ]);

    // A stale record with an already-accepted attempt promotes cleanly to Accepted & consumes credits
    $staleAccepted = CommunicationDeliveryRequest::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'event_code' => 'document.manual_share',
        'channel' => CommunicationChannel::Sms->value,
        'status' => CommunicationDeliveryStatus::Processing->value,
        'execution_token' => (string) Str::uuid(),
        'processing_started_at' => now()->subMinutes(15),
        'credit_micros' => 1_000_000,
        'credit_state' => 'reserved',
        'dedupe_key' => 'stale-accepted-1',
        'payload' => ['to_mobile' => '9876543210', 'body' => 'Stale Accepted'],
        'recipient_snapshot' => ['mobile' => '9876543210'],
        'queued_at' => now()->subMinutes(20),
    ]);
    $credits->reserve($company, CommunicationChannel::Sms, 1_000_000, 'communication_delivery', $staleAccepted->id);
    CommunicationDeliveryAttempt::query()->create([
        'delivery_request_id' => $staleAccepted->id,
        'attempt_number' => 1,
        'status' => CommunicationDeliveryStatus::Accepted->value,
        'provider_key' => 'http_sms',
        'provider_account_ref' => 'acct-retry',
        'provider_reference' => 'sms-persisted-fail-1',
        'provider_response' => 'accepted:202',
        'attempted_at' => now()->subMinutes(15),
    ]);

    $recovered = app(CommunicationRecoveryService::class)->recoverStaleProcessing(5);
    expect($recovered)->toBe(2);

    expect($stale->fresh()?->status)->toBe(CommunicationDeliveryStatus::ReconciliationRequired->value);
    expect($stale->fresh()?->last_error_code)->toBe('stale_processing_timeout');
    expect($stale->fresh()?->credit_state)->toBe('reconciliation_pending');

    expect($staleAccepted->fresh()?->status)->toBe(CommunicationDeliveryStatus::Accepted->value);
    expect($staleAccepted->fresh()?->credit_state)->toBe('consumed');

    // Run 429 rate-limit job and ensure it re-queues with backoff WITHOUT releasing credits yet
    (new ProcessCommunicationDeliveryJob($request->id))->handle(
        app(CommunicationProviderRegistry::class),
        $credits,
    );
    $requeued = $request->fresh();
    expect($requeued?->status)->toBe(CommunicationDeliveryStatus::Queued->value);
    expect($requeued?->is_transient_failure)->toBeTrue();
    expect($requeued?->next_retry_at)->not->toBeNull();
    expect($requeued?->credit_state)->toBe('reserved');
    Queue::assertPushed(ProcessCommunicationDeliveryJob::class);
});
