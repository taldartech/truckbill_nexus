<?php

declare(strict_types=1);

use App\Domains\Communications\CommunicationCreditService;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationCreditEntryType;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Domains\Communications\Webhooks\CommunicationCallbackProcessor;
use App\Models\CommunicationDeliveryAttempt;
use App\Models\CommunicationDeliveryRequest;
use App\Models\CommunicationWebhookReceipt;
use App\Models\Company;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

function signCommunicationCallback(string $body, string $secret, ?int $timestamp = null): array
{
    $ts = (string) ($timestamp ?? now()->getTimestamp());
    $sig = 'sha256='.hash_hmac('sha256', $ts.'.'.$body, $secret);

    return [
        'X-Communication-Timestamp' => $ts,
        'X-Communication-Signature' => $sig,
    ];
}

function createAttemptForCallback(
    Company $company,
    CommunicationChannel $channel,
    string $providerKey,
    string $providerAccountRef,
    string $providerReference,
    CommunicationDeliveryStatus $status = CommunicationDeliveryStatus::Accepted,
    int $creditMicros = 0,
): CommunicationDeliveryRequest {
    $delivery = CommunicationDeliveryRequest::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'event_code' => 'document.manual_share',
        'channel' => $channel->value,
        'provider_key' => $providerKey,
        'provider_account_ref' => $providerAccountRef,
        'status' => $status->value,
        'dedupe_key' => 'cb-'.Str::uuid()->toString(),
        'payload' => [
            'body' => 'Hello',
            '_credit_micros' => $creditMicros,
        ],
        'recipient_snapshot' => ['mobile' => '9876543210'],
        'queued_at' => now(),
    ]);

    CommunicationDeliveryAttempt::query()->create([
        'delivery_request_id' => $delivery->id,
        'attempt_number' => 1,
        'status' => $status->value,
        'provider_key' => $providerKey,
        'provider_account_ref' => $providerAccountRef,
        'provider_reference' => $providerReference,
        'provider_response' => 'accepted',
        'attempted_at' => now(),
    ]);

    return $delivery;
}

test('unsigned communication callback is rejected and never updates delivery state', function (): void {
    config()->set('communications.providers.http_sms.webhook_secret', 'sms-webhook-secret-123');
    config()->set('communications.providers.http_sms.account_ref', 'sms-acct-1');

    $company = Company::factory()->create();
    $delivery = createAttemptForCallback($company, CommunicationChannel::Sms, 'http_sms', 'sms-acct-1', 'msg-unsigned-1');

    $this->postJson('/webhooks/communications/http_sms', [
        'provider_reference' => 'msg-unsigned-1',
        'status' => 'delivered',
    ])->assertStatus(401)->assertJsonPath('accepted', false);

    expect($delivery->fresh()?->status)->toBe(CommunicationDeliveryStatus::Accepted->value);
    expect(CommunicationWebhookReceipt::query()->where('processing_status', 'rejected')->count())->toBe(1);
});

test('invalid signature or stale timestamp on communication callback is rejected', function (): void {
    config()->set('communications.providers.http_sms.webhook_secret', 'sms-webhook-secret-123');
    config()->set('communications.providers.http_sms.account_ref', 'sms-acct-1');

    $company = Company::factory()->create();
    $delivery = createAttemptForCallback($company, CommunicationChannel::Sms, 'http_sms', 'sms-acct-1', 'msg-bad-sig-1');

    $raw = json_encode([
        'provider_reference' => 'msg-bad-sig-1',
        'status' => 'delivered',
    ], JSON_THROW_ON_ERROR);

    // Wrong signature
    $this->call(
        'POST',
        '/webhooks/communications/http_sms',
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_COMMUNICATION_TIMESTAMP' => (string) now()->getTimestamp(),
            'HTTP_X_COMMUNICATION_SIGNATURE' => 'sha256=deadbeef',
        ],
        $raw,
    )->assertStatus(401);

    // Stale timestamp outside replay window
    $staleTs = now()->subMinutes(15)->getTimestamp();
    $staleHeaders = signCommunicationCallback($raw, 'sms-webhook-secret-123', $staleTs);
    $this->call(
        'POST',
        '/webhooks/communications/http_sms',
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_COMMUNICATION_TIMESTAMP' => $staleHeaders['X-Communication-Timestamp'],
            'HTTP_X_COMMUNICATION_SIGNATURE' => $staleHeaders['X-Communication-Signature'],
        ],
        $raw,
    )->assertStatus(401);

    expect($delivery->fresh()?->status)->toBe(CommunicationDeliveryStatus::Accepted->value);
});

test('unknown or unconfigured communication callback provider is rejected', function (): void {
    $this->postJson('/webhooks/communications/unknown_vendor', [
        'provider_reference' => 'ref-1',
        'status' => 'delivered',
    ])->assertStatus(404)->assertJsonPath('accepted', false);

    // Sandbox callbacks must be rejected in production even with a valid signature
    config()->set('communications.callbacks.sandbox_webhook_secret', 'sandbox-secret');
    $raw = json_encode(['provider_reference' => 'ref-1', 'status' => 'delivered'], JSON_THROW_ON_ERROR);
    $headers = signCommunicationCallback($raw, 'sandbox-secret');

    $originalEnv = app()->environment();
    app()->detectEnvironment(static fn (): string => 'production');
    try {
        $this->call(
            'POST',
            '/webhooks/communications/sandbox_sms',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_COMMUNICATION_TIMESTAMP' => $headers['X-Communication-Timestamp'],
                'HTTP_X_COMMUNICATION_SIGNATURE' => $headers['X-Communication-Signature'],
            ],
            $raw,
        )->assertStatus(404);
    } finally {
        app()->detectEnvironment(static fn (): string => $originalEnv);
    }
});

test('missing or invalid status is rejected and never defaults to delivered', function (): void {
    config()->set('communications.providers.http_sms.webhook_secret', 'sms-webhook-secret-123');
    config()->set('communications.providers.http_sms.account_ref', 'sms-acct-1');

    $company = Company::factory()->create();
    $delivery = createAttemptForCallback($company, CommunicationChannel::Sms, 'http_sms', 'sms-acct-1', 'msg-bad-status');

    foreach ([
        ['provider_reference' => 'msg-bad-status'],
        ['provider_reference' => 'msg-bad-status', 'status' => ''],
        ['provider_reference' => 'msg-bad-status', 'status' => 'unknown_magic_status'],
    ] as $payload) {
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $headers = signCommunicationCallback($raw, 'sms-webhook-secret-123');

        $this->call(
            'POST',
            '/webhooks/communications/http_sms',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_COMMUNICATION_TIMESTAMP' => $headers['X-Communication-Timestamp'],
                'HTTP_X_COMMUNICATION_SIGNATURE' => $headers['X-Communication-Signature'],
            ],
            $raw,
        )->assertStatus(422);
    }

    expect($delivery->fresh()?->status)->toBe(CommunicationDeliveryStatus::Accepted->value);
});

test('cross-provider and cross-company provider references are strictly isolated', function (): void {
    config()->set('communications.providers.http_sms.webhook_secret', 'sms-webhook-secret-123');
    config()->set('communications.providers.http_sms.account_ref', 'sms-acct-company-a');

    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();

    // Same external reference 'shared-ref-99' belongs to sandbox_whatsapp (different provider) and to sms-acct-company-b (different account)
    $waDelivery = createAttemptForCallback($companyA, CommunicationChannel::WhatsApp, 'sandbox_whatsapp', 'sandbox_whatsapp', 'shared-ref-99');
    $smsBDelivery = createAttemptForCallback($companyB, CommunicationChannel::Sms, 'http_sms', 'sms-acct-company-b', 'shared-ref-99');
    $smsADelivery = createAttemptForCallback($companyA, CommunicationChannel::Sms, 'http_sms', 'sms-acct-company-a', 'ref-company-a');

    // Attempt 1: http_sms callback for 'shared-ref-99' must NOT touch sandbox_whatsapp OR sms-acct-company-b
    $raw1 = json_encode([
        'provider_reference' => 'shared-ref-99',
        'status' => 'delivered',
        'event_id' => 'evt-collision-1',
    ], JSON_THROW_ON_ERROR);
    $h1 = signCommunicationCallback($raw1, 'sms-webhook-secret-123');

    $this->call(
        'POST',
        '/webhooks/communications/http_sms',
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_COMMUNICATION_TIMESTAMP' => $h1['X-Communication-Timestamp'],
            'HTTP_X_COMMUNICATION_SIGNATURE' => $h1['X-Communication-Signature'],
        ],
        $raw1,
    )->assertOk()->assertJsonPath('matched', false);

    expect($waDelivery->fresh()?->status)->toBe(CommunicationDeliveryStatus::Accepted->value);
    expect($smsBDelivery->fresh()?->status)->toBe(CommunicationDeliveryStatus::Accepted->value);

    // Attempt 2: HTTP payload trying to inject another company_id is blocked at tenant boundary (403)
    $raw2 = json_encode([
        'provider_reference' => 'ref-company-a',
        'status' => 'delivered',
        'company_id' => $companyB->id,
        'event_id' => 'evt-cross-company-1',
    ], JSON_THROW_ON_ERROR);
    $h2 = signCommunicationCallback($raw2, 'sms-webhook-secret-123');

    $this->call(
        'POST',
        '/webhooks/communications/http_sms',
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_COMMUNICATION_TIMESTAMP' => $h2['X-Communication-Timestamp'],
            'HTTP_X_COMMUNICATION_SIGNATURE' => $h2['X-Communication-Signature'],
        ],
        $raw2,
    )->assertStatus(403);

    // Attempt 3: Processor-level claimed_company_id mismatch is also rejected (422) and recorded
    $processorResult = app(CommunicationCallbackProcessor::class)->process([
        'provider_key' => 'http_sms',
        'events' => [[
            'provider_event_id' => 'evt-cross-company-proc-1',
            'provider_reference' => 'ref-company-a',
            'provider_account_ref' => 'sms-acct-company-a',
            'claimed_company_id' => $companyB->id,
            'status' => CommunicationDeliveryStatus::Delivered,
            'reported_status' => 'delivered',
            'event_timestamp' => CarbonImmutable::now(),
        ]],
        'payload_hash' => hash('sha256', $raw2),
        'raw_payload' => ['provider_reference' => 'ref-company-a'],
    ]);
    expect($processorResult['http_status'])->toBe(422);

    // Attempt 4: Provider account mismatch is rejected (422) even with valid signature
    $raw3 = json_encode([
        'provider_reference' => 'ref-company-a',
        'provider_account_ref' => 'sms-acct-company-b',
        'status' => 'delivered',
        'event_id' => 'evt-cross-acct-1',
    ], JSON_THROW_ON_ERROR);
    $h3 = signCommunicationCallback($raw3, 'sms-webhook-secret-123');

    $this->call(
        'POST',
        '/webhooks/communications/http_sms',
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_COMMUNICATION_TIMESTAMP' => $h3['X-Communication-Timestamp'],
            'HTTP_X_COMMUNICATION_SIGNATURE' => $h3['X-Communication-Signature'],
        ],
        $raw3,
    )->assertStatus(422);

    expect($smsADelivery->fresh()?->status)->toBe(CommunicationDeliveryStatus::Accepted->value);
});

test('valid callbacks are idempotent, out-of-order safe, authenticate meta whatsapp, and reconcile credits', function (): void {
    config()->set('communications.providers.meta_whatsapp.app_secret', 'meta-app-secret-abc');
    config()->set('communications.providers.meta_whatsapp.phone_number_id', 'pnid-1001');

    $company = Company::factory()->create();
    $otherCompany = Company::factory()->create();

    $credits = app(CommunicationCreditService::class);
    $credits->record($company, CommunicationChannel::WhatsApp, CommunicationCreditEntryType::Included, 5_000_000);
    $delivery = createAttemptForCallback(
        $company,
        CommunicationChannel::WhatsApp,
        'meta_whatsapp',
        'pnid-1001',
        'wamid.HBgM999',
        CommunicationDeliveryStatus::Accepted,
        creditMicros: 1_000_000,
    );
    $credits->reserve($company, CommunicationChannel::WhatsApp, 1_000_000, 'communication_delivery', $delivery->id);

    $otherDelivery = createAttemptForCallback(
        $otherCompany,
        CommunicationChannel::WhatsApp,
        'meta_whatsapp',
        'pnid-1001',
        'wamid.OTHER',
    );

    $nowTs = (string) now()->getTimestamp();
    $deliveredPayload = json_encode([
        'entry' => [[
            'changes' => [[
                'value' => [
                    'metadata' => ['phone_number_id' => 'pnid-1001'],
                    'statuses' => [[
                        'id' => 'wamid.HBgM999',
                        'status' => 'delivered',
                        'timestamp' => $nowTs,
                    ]],
                ],
            ]],
        ]],
    ], JSON_THROW_ON_ERROR);

    $metaSig = 'sha256='.hash_hmac('sha256', $deliveredPayload, 'meta-app-secret-abc');

    // First delivered callback transitions Accepted -> Delivered
    $this->call(
        'POST',
        '/webhooks/communications/meta_whatsapp',
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $metaSig,
        ],
        $deliveredPayload,
    )->assertOk()->assertJsonPath('matched', true);

    expect($delivery->fresh()?->status)->toBe(CommunicationDeliveryStatus::Delivered->value);
    expect($otherDelivery->fresh()?->status)->toBe(CommunicationDeliveryStatus::Accepted->value);

    // Replay of identical delivered callback is idempotent
    $this->call(
        'POST',
        '/webhooks/communications/meta_whatsapp',
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $metaSig,
        ],
        $deliveredPayload,
    )->assertOk()->assertJsonPath('duplicate', true);

    // Out-of-order earlier 'sent' event must NOT regress Delivered -> Sent
    $sentPayload = json_encode([
        'entry' => [[
            'changes' => [[
                'value' => [
                    'metadata' => ['phone_number_id' => 'pnid-1001'],
                    'statuses' => [[
                        'id' => 'wamid.HBgM999',
                        'status' => 'sent',
                        'timestamp' => (string) (now()->getTimestamp() - 5),
                    ]],
                ],
            ]],
        ]],
    ], JSON_THROW_ON_ERROR);

    $this->call(
        'POST',
        '/webhooks/communications/meta_whatsapp',
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $sentPayload, 'meta-app-secret-abc'),
        ],
        $sentPayload,
    )->assertOk()->assertJsonPath('ignored', true);

    expect($delivery->fresh()?->status)->toBe(CommunicationDeliveryStatus::Delivered->value);

    // Failed callback after Delivered is an invalid state transition (422) and does NOT release credits
    $failedPayload = json_encode([
        'entry' => [[
            'changes' => [[
                'value' => [
                    'metadata' => ['phone_number_id' => 'pnid-1001'],
                    'statuses' => [[
                        'id' => 'wamid.HBgM999',
                        'status' => 'failed',
                        'timestamp' => (string) now()->getTimestamp(),
                    ]],
                ],
            ]],
        ]],
    ], JSON_THROW_ON_ERROR);

    $this->call(
        'POST',
        '/webhooks/communications/meta_whatsapp',
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $failedPayload, 'meta-app-secret-abc'),
        ],
        $failedPayload,
    )->assertStatus(422);

    expect($delivery->fresh()?->status)->toBe(CommunicationDeliveryStatus::Delivered->value);
    expect($credits->availableMicros($company, CommunicationChannel::WhatsApp))->toBe(4_000_000);
});
