<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';

use App\Domains\Communications\CommunicationConsentException;
use App\Domains\Communications\CommunicationDispatchService;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\WhatsApp\Enums\WhatsAppMessagePurpose;
use App\Domains\WhatsApp\Exceptions\WhatsAppApiException;
use App\Domains\WhatsApp\WhatsAppPhoneNumber;
use App\Domains\WhatsApp\WhatsAppService;
use App\Domains\WhatsApp\WhatsAppTemplateService;
use App\Jobs\ProcessCommunicationDeliveryJob;
use App\Models\CommunicationConsent;
use App\Models\CommunicationDeliveryRequest;
use App\Models\User;
use App\Models\WhatsAppOptOut;
use App\Models\WhatsAppTemplate;
use Database\Seeders\CommunicationFoundationSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * @return array<string, mixed>
 */
function whatsAppMessagingWorkspace(): array
{
    configureWhatsApp();
    test()->seed(CommunicationFoundationSeeder::class);
    $ctx = tripWorkspace();
    tripGrantMany('customer.admin', [PermissionCodes::WHATSAPP_SEND]);
    enableWhatsAppForCompany($ctx['company'], [$ctx['member']]);
    grantWhatsAppConsent($ctx['company'], 'party', 'party-1');
    mapWhatsAppTemplate(WhatsAppMessagePurpose::QuotationRequest);

    return $ctx;
}

/**
 * @param  array<string, mixed>  $ctx
 */
function queueWhatsAppQuotation(array $ctx, ?User $sender = null, string $phone = '98765 43210', string $dedupeKey = 'wa-test'): CommunicationDeliveryRequest
{
    return app(CommunicationDispatchService::class)->queue(
        $ctx['company'],
        'enquiry.quotation_requested',
        CommunicationChannel::WhatsApp,
        ['to_whatsapp' => $phone, 'body' => 'Free text that must never be sent', 'template_variables' => ['enquiry_number' => 'ENQ-1']],
        ['subject_type' => 'party', 'subject_id' => 'party-1', 'recipient_name' => 'Ravi Transport'],
        dedupeKey: $dedupeKey,
        creditMicros: 0,
        actor: $sender ?? $ctx['owner'],
        branch: $ctx['branch'],
    );
}

function runWhatsAppJob(CommunicationDeliveryRequest $request): CommunicationDeliveryRequest
{
    app()->call([new ProcessCommunicationDeliveryJob($request->id), 'handle']);

    return $request->refresh();
}

test('a message goes to Meta as an approved template and its identifier is stored', function (): void {
    $ctx = whatsAppMessagingWorkspace();
    Queue::fake([ProcessCommunicationDeliveryJob::class]);
    Http::fake(['graph.facebook.com/v27.0/phone-test/messages' => Http::response(['messages' => [['id' => 'wamid.1']]])]);

    $request = queueWhatsAppQuotation($ctx);
    expect($request->status)->toBe('queued')
        ->and($request->initiated_by_user_id)->toBe($ctx['owner']->id)
        ->and($request->message_category)->toBe('UTILITY')
        ->and($request->rendered_body)->toContain('ENQ-1')->not->toContain('Free text');
    Http::assertNothingSent();

    $request = runWhatsAppJob($request);

    expect($request->status)->toBe(CommunicationDeliveryStatus::Accepted->value)
        ->and($request->attempts()->sole()->provider_reference)->toBe('wamid.1');
    Http::assertSent(fn (Request $sent): bool => $sent->hasHeader('Authorization', 'Bearer token-test')
        && $sent['to'] === '919876543210'
        && $sent['type'] === 'template'
        && $sent['template']['name'] === 'quotation_request'
        && $sent['template']['language']['code'] === 'en'
        && $sent['template']['components'][0]['parameters'][1] === ['type' => 'text', 'text' => 'ENQ-1', 'parameter_name' => 'enquiry_number']
        && $sent['biz_opaque_callback_data'] === $request->id.':1');
});

test('a number outside India stays valid from queueing to dispatch', function (): void {
    $ctx = whatsAppMessagingWorkspace();
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.us']]])]);

    $request = queueWhatsAppQuotation($ctx, phone: '+1 415 555 0123')->refresh();

    expect($request->status)->toBe('accepted');
    Http::assertSent(fn (Request $sent): bool => $sent['to'] === '14155550123');
});

test('phone numbers are normalized or refused', function (string $input, ?string $expected): void {
    expect(WhatsAppPhoneNumber::normalize($input))->toBe($expected);
})->with([
    'local' => ['98765 43210', '919876543210'],
    'leading zero' => ['09876543210', '919876543210'],
    'country code' => ['+91-98765-43210', '919876543210'],
    'foreign' => ['+971 50 123 4567', '971501234567'],
    'foreign without plus' => ['971501234567', null],
    'landline' => ['022 2345 6789', null],
    'empty' => ['', null],
]);

test('a message is refused before it is queued', function (Closure $arrange, string $message): void {
    $ctx = whatsAppMessagingWorkspace();
    $sender = $arrange($ctx);

    expect(fn () => queueWhatsAppQuotation($ctx, $sender))
        ->toThrow(CommunicationConsentException::class, $message);
    expect(CommunicationDeliveryRequest::query()->count())->toBe(0);
})->with([
    'company switched off' => [function (array $ctx): void {
        enableWhatsAppForCompany($ctx['company'])->update(['customer_messages_enabled' => false]);
    }, 'has not switched on WhatsApp'],
    'message type switched off' => [function (array $ctx): void {
        enableWhatsAppForCompany($ctx['company'])->update(['enabled_purposes' => []]);
    }, 'is not switched on for WhatsApp'],
    'customer messages switched off for the platform' => [function (): void {
        config(['whatsapp.customer_messages_enabled' => false]);
    }, 'is not available yet'],
    'sender not chosen by the owner' => [function (array $ctx): User {
        enableWhatsAppForCompany($ctx['company']);

        return $ctx['member'];
    }, 'You are not authorized'],
    'sender without the permission' => [function (array $ctx): User {
        enableWhatsAppForCompany($ctx['company'], [$ctx['viewer']]);

        return $ctx['viewer'];
    }, 'You are not authorized'],
    'recipient opted out' => [function (): void {
        WhatsAppOptOut::query()->create([
            'phone_hash' => WhatsAppPhoneNumber::hash('919876543210'),
            'masked_phone' => '+91••••••3210',
            'source' => 'whatsapp_reply',
            'opted_out_at' => now(),
        ]);
    }, 'asked not to receive'],
    'no consent' => [function (): void {
        CommunicationConsent::query()->update(['status' => 'withdrawn']);
    }, 'Recipient consent is required'],
    'template no longer approved' => [function (): void {
        WhatsAppTemplate::query()->update(['status' => 'PAUSED']);
    }, 'No approved WhatsApp template'],
    'template became marketing' => [function (): void {
        WhatsAppTemplate::query()->update(['category' => 'MARKETING']);
    }, 'No approved WhatsApp template'],
]);

test('an authorized user with the permission can send', function (): void {
    $ctx = whatsAppMessagingWorkspace();
    Queue::fake([ProcessCommunicationDeliveryJob::class]);

    expect(queueWhatsAppQuotation($ctx, $ctx['member'])->initiated_by_user_id)->toBe($ctx['member']->id);
});

test('checks run again just before dispatch', function (Closure $change, string $code): void {
    $ctx = whatsAppMessagingWorkspace();
    Queue::fake([ProcessCommunicationDeliveryJob::class]);
    $request = queueWhatsAppQuotation($ctx, $ctx['member']);

    $change($ctx);
    $request = runWhatsAppJob($request);

    expect($request->status)->toBe('cancelled')->and($request->last_error_code)->toBe($code);
    Http::assertNothingSent();
})->with([
    'integration switched off' => [fn () => config(['whatsapp.enabled' => false]), 'whatsapp_disabled'],
    'sender removed' => [fn (array $ctx) => enableWhatsAppForCompany($ctx['company']), 'sender_not_authorized'],
    'consent withdrawn' => [fn () => CommunicationConsent::query()->update(['status' => 'withdrawn']), 'consent_withdrawn'],
    'template paused' => [fn () => WhatsAppTemplate::query()->update(['status' => 'PAUSED']), 'template_unavailable'],
]);

test('the same dedupe key never sends twice', function (): void {
    $ctx = whatsAppMessagingWorkspace();
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.once']]])]);

    $first = queueWhatsAppQuotation($ctx);
    $second = queueWhatsAppQuotation($ctx);
    runWhatsAppJob($second);

    expect($second->id)->toBe($first->id);
    Http::assertSentCount(1);
});

test('a throttled message is retried and a timed out message is not', function (): void {
    $ctx = whatsAppMessagingWorkspace();
    Queue::fake([ProcessCommunicationDeliveryJob::class]);
    $throttled = queueWhatsAppQuotation($ctx, dedupeKey: 'throttled');
    $timedOut = queueWhatsAppQuotation($ctx, dedupeKey: 'timed-out');

    Http::fakeSequence('graph.facebook.com/*')
        ->push(['error' => ['code' => 130429, 'message' => 'Rate limit hit']], 429)
        ->pushFailedConnection('timed out');

    $throttled = runWhatsAppJob($throttled);
    expect($throttled->status)->toBe('queued')
        ->and($throttled->next_retry_at)->not->toBeNull()
        ->and($throttled->last_error_code)->toBe('meta_130429');

    $timedOut = runWhatsAppJob($timedOut);
    expect($timedOut->status)->toBe('reconciliation_required')->and($timedOut->next_retry_at)->toBeNull();

    runWhatsAppJob($timedOut);
    Http::assertSentCount(2);
});

test('a permanent rejection fails once and hides phone numbers in the reason', function (): void {
    $ctx = whatsAppMessagingWorkspace();
    Http::fake(['graph.facebook.com/*' => Http::response([
        'error' => ['code' => 131030, 'message' => 'Recipient 919876543210 not in allowed list'],
    ], 400)]);

    $request = queueWhatsAppQuotation($ctx)->refresh();

    expect($request->status)->toBe('failed')
        ->and($request->last_error_code)->toBe('meta_131030')
        ->and($request->last_error_message)->not->toContain('919876543210');
});

test('templates are synchronized across pages and missing ones are retired', function (): void {
    configureWhatsApp();
    $old = mapWhatsAppTemplate(WhatsAppMessagePurpose::WelcomeMessage, ['name' => 'gone']);
    $remote = fn (string $id, string $name, string $status): array => [
        'id' => $id, 'name' => $name, 'language' => 'en', 'status' => $status, 'category' => 'UTILITY',
        'parameter_format' => 'NAMED',
        'components' => [['type' => 'HEADER', 'format' => 'DOCUMENT'], ['type' => 'BODY', 'text' => 'Hi {{company_name}}.']],
    ];
    Http::fakeSequence('graph.facebook.com/v27.0/waba-test/message_templates*')
        ->push(['data' => [$remote('1', 'first', 'APPROVED')], 'paging' => ['cursors' => ['after' => 'next'], 'next' => 'https://graph.facebook.com/next']])
        ->push(['data' => [$remote('2', 'second', 'PENDING')]]);

    expect(app(WhatsAppTemplateService::class)->synchronize())->toBe(2);

    expect(WhatsAppTemplate::query()->where('name', 'first')->sole())
        ->header_format->toBe('DOCUMENT')
        ->isSendable()->toBeTrue()
        ->and(WhatsAppTemplate::query()->where('name', 'second')->sole()->isSendable())->toBeFalse()
        ->and($old->refresh()->status)->toBe('DELETED');
});

test('a template that does not name the transport company cannot be mapped to a customer message', function (): void {
    configureWhatsApp();
    $template = mapWhatsAppTemplate(WhatsAppMessagePurpose::DeliveryConfirmation, ['body_text' => 'Hello {{recipient_name}}, {{lr_number}} is delivered.']);

    expect(app(WhatsAppTemplateService::class)->problemFor(WhatsAppMessagePurpose::DeliveryConfirmation, $template))->not->toBeNull();
});

test('nothing is requested from Meta while the integration is off', function (): void {
    configureWhatsApp();
    config(['whatsapp.enabled' => false]);
    Http::fake();

    expect(fn () => app(WhatsAppService::class)->testConnection())->toThrow(WhatsAppApiException::class, 'switched off');
    Http::assertNothingSent();
});

test('a lost connection while reading from Meta can be tried again', function (): void {
    configureWhatsApp();
    Http::fake(fn () => throw new ConnectionException('timed out'));

    try {
        app(WhatsAppService::class)->phoneNumbers();
        $this->fail('Expected an exception.');
    } catch (WhatsAppApiException $exception) {
        expect($exception->retryable)->toBeTrue()->and($exception->outcomeUnknown)->toBeFalse();
    }
});
