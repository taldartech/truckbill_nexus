<?php

declare(strict_types=1);

use App\Domains\Communications\CommunicationCreditService;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationCreditEntryType;
use App\Domains\WhatsApp\Enums\WhatsAppMessagePurpose;
use App\Domains\WhatsApp\WhatsAppOptOutService;
use App\Models\CommunicationCreditLedgerEntry;
use App\Models\CommunicationDeliveryAttempt;
use App\Models\CommunicationDeliveryRequest;
use App\Models\Company;
use App\Models\WhatsAppInboundMessage;
use Illuminate\Support\Facades\DB;

beforeEach(fn () => configureWhatsApp());

function sentWhatsAppMessage(?string $messageId = 'wamid.1', string $status = 'accepted'): CommunicationDeliveryRequest
{
    $request = CommunicationDeliveryRequest::query()->create([
        'company_id' => Company::factory()->create()->id,
        'event_code' => 'broker.invoice.issued',
        'channel' => 'whatsapp',
        'provider_key' => 'meta_whatsapp',
        'provider_account_ref' => 'phone-test',
        'status' => $status,
        'dedupe_key' => fake()->uuid(),
        'payload' => ['to_whatsapp' => '+919876543210'],
        'recipient_snapshot' => ['recipient_name' => 'Ravi'],
        'queued_at' => now(),
    ]);
    CommunicationDeliveryAttempt::query()->create([
        'delivery_request_id' => $request->id,
        'attempt_number' => 1,
        'status' => $status,
        'provider_key' => 'meta_whatsapp',
        'provider_account_ref' => 'phone-test',
        'provider_reference' => $messageId,
        'attempted_at' => now(),
    ]);

    return $request;
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function whatsAppStatusPayload(string $status, string $messageId = 'wamid.1', array $extra = []): array
{
    return whatsAppWebhookPayload(['statuses' => [[
        'id' => $messageId,
        'status' => $status,
        'timestamp' => (string) now()->getTimestamp(),
        'recipient_id' => '919876543210',
        ...$extra,
    ]]]);
}

test('Meta can verify the webhook only with the right token', function (): void {
    $query = '?hub.mode=subscribe&hub.challenge=12345&hub.verify_token=';

    $this->get('/api/webhooks/whatsapp'.$query.'verify-test')->assertOk()->assertSee('12345');
    $this->get('/api/webhooks/whatsapp'.$query.'wrong')->assertForbidden();

    config(['whatsapp.webhook_verify_token' => null]);
    $this->get('/api/webhooks/whatsapp'.$query)->assertForbidden();
});

test('an event with a wrong signature changes nothing', function (): void {
    $request = sentWhatsAppMessage();

    postWhatsAppWebhook($this, whatsAppStatusPayload('delivered'), 'wrong-secret')->assertUnauthorized();
    $this->postJson('/api/webhooks/whatsapp', whatsAppStatusPayload('delivered'))->assertUnauthorized();

    config(['whatsapp.app_secret' => '']);
    postWhatsAppWebhook($this, whatsAppStatusPayload('delivered'), '')->assertUnauthorized();

    expect($request->refresh()->status)->toBe('accepted');
});

test('delivery updates survive repeats and late arrival', function (): void {
    $request = sentWhatsAppMessage();
    $pricing = ['pricing' => ['billable' => true, 'pricing_model' => 'PMP', 'type' => 'regular', 'category' => 'utility']];

    postWhatsAppWebhook($this, whatsAppStatusPayload('delivered', extra: $pricing))->assertOk();
    postWhatsAppWebhook($this, whatsAppStatusPayload('delivered', extra: $pricing))->assertOk();
    postWhatsAppWebhook($this, whatsAppStatusPayload('sent'))->assertOk();

    expect($request->refresh())
        ->status->toBe('delivered')
        ->is_billable->toBeTrue()
        ->sent_at->not->toBeNull()
        ->delivered_at->not->toBeNull()
        ->read_at->toBeNull();

    postWhatsAppWebhook($this, whatsAppStatusPayload('read'))->assertOk();
    expect($request->refresh())->status->toBe('read')->read_at->not->toBeNull();
});

test('repeated events never use credits twice', function (): void {
    $request = sentWhatsAppMessage();
    $credits = app(CommunicationCreditService::class);
    $credits->record($request->company, CommunicationChannel::WhatsApp, CommunicationCreditEntryType::Included, 5);
    $credits->reserve($request->company, CommunicationChannel::WhatsApp, 1, 'communication_delivery', $request->id);
    $request->update(['credit_micros' => 1, 'credit_state' => 'reserved']);

    postWhatsAppWebhook($this, whatsAppStatusPayload('delivered'))->assertOk();
    $afterFirst = CommunicationCreditLedgerEntry::query()->count();
    postWhatsAppWebhook($this, whatsAppStatusPayload('delivered'))->assertOk();

    expect(CommunicationCreditLedgerEntry::query()->count())->toBe($afterFirst)
        ->and($credits->availableMicros($request->company, CommunicationChannel::WhatsApp))->toBe(4);
});

test('a failed update stores the reason', function (): void {
    $request = sentWhatsAppMessage();

    postWhatsAppWebhook($this, whatsAppStatusPayload('failed', extra: ['errors' => [[
        'code' => 131026, 'title' => 'Message undeliverable', 'error_data' => ['details' => 'Cannot reach 919876543210'],
    ]]]))->assertOk();

    expect($request->refresh())
        ->status->toBe('failed')
        ->last_error_code->toBe('meta_131026')
        ->last_error_message->toContain('Cannot reach')
        ->last_error_message->not->toContain('919876543210');
});

test('an update settles a message whose send timed out', function (): void {
    $request = sentWhatsAppMessage(null, 'reconciliation_required');

    postWhatsAppWebhook($this, whatsAppStatusPayload('delivered', 'wamid.late', [
        'biz_opaque_callback_data' => $request->id.':1',
    ]))->assertOk();

    expect($request->refresh()->status)->toBe('delivered')
        ->and($request->attempts()->sole()->provider_reference)->toBe('wamid.late');
});

test('events for another phone number are ignored', function (): void {
    $request = sentWhatsAppMessage();
    $payload = whatsAppStatusPayload('delivered');
    $payload['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] = 'someone-else';

    postWhatsAppWebhook($this, $payload)->assertOk();

    expect($request->refresh()->status)->toBe('accepted');
});

test('a reply is stored encrypted and linked to the company it answers', function (): void {
    $request = sentWhatsAppMessage();
    $payload = whatsAppWebhookPayload(['messages' => [[
        'id' => 'wamid.in', 'from' => '919876543210', 'timestamp' => '1790000000', 'type' => 'text',
        'text' => ['body' => 'Payment sent'], 'context' => ['id' => 'wamid.1'],
    ]]]);

    postWhatsAppWebhook($this, $payload)->assertOk();
    postWhatsAppWebhook($this, $payload)->assertOk();

    $inbound = WhatsAppInboundMessage::query()->sole();
    $stored = (array) DB::table('whatsapp_inbound_messages')->first();
    expect($inbound->company_id)->toBe($request->company_id)
        ->and($inbound->body_encrypted)->toBe('Payment sent')
        ->and(json_encode($stored))->not->toContain('Payment sent')->not->toContain('919876543210');
});

test('STOP opts a number out and START brings it back', function (): void {
    $reply = fn (string $id, string $text): array => whatsAppWebhookPayload(['messages' => [[
        'id' => $id, 'from' => '919876543210', 'timestamp' => '1790000000', 'type' => 'text', 'text' => ['body' => $text],
    ]]]);
    $optOuts = app(WhatsAppOptOutService::class);

    postWhatsAppWebhook($this, $reply('wamid.stop', 'Stop.'))->assertOk();
    expect($optOuts->isOptedOut('919876543210'))->toBeTrue();

    postWhatsAppWebhook($this, $reply('wamid.start', 'START'))->assertOk();
    expect($optOuts->isOptedOut('919876543210'))->toBeFalse();
});

test('template updates change whether a template can be sent', function (): void {
    $template = mapWhatsAppTemplate(WhatsAppMessagePurpose::WelcomeMessage);
    $target = ['message_template_id' => $template->meta_template_id, 'message_template_name' => $template->name];

    postWhatsAppWebhook($this, whatsAppWebhookPayload([...$target, 'event' => 'REJECTED', 'reason' => 'INVALID_FORMAT'], 'message_template_status_update'))->assertOk();
    expect($template->refresh())->isSendable()->toBeFalse()->rejection_reason->toBe('INVALID_FORMAT');

    postWhatsAppWebhook($this, whatsAppWebhookPayload([...$target, 'event' => 'APPROVED', 'reason' => 'NONE'], 'message_template_status_update'))->assertOk();
    expect($template->refresh()->isSendable())->toBeTrue();

    postWhatsAppWebhook($this, whatsAppWebhookPayload([...$target, 'new_category' => 'MARKETING', 'previous_category' => 'UTILITY'], 'template_category_update'))->assertOk();
    expect($template->refresh()->isSendable())->toBeFalse();
});
