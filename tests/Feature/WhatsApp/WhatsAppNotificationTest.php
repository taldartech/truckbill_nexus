<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/FtlInvoiceHelpers.php';

use App\Domains\Auth\WebSessionService;
use App\Domains\Communications\OperationalNotificationBridge;
use App\Domains\Support\SupportNotificationDispatcher;
use App\Domains\WhatsApp\Enums\WhatsAppMessagePurpose;
use App\Jobs\ProcessCommunicationDeliveryJob;
use App\Models\BrokerInvoice;
use App\Models\CommunicationConsent;
use App\Models\CommunicationDeliveryRequest;
use App\Models\Company;
use App\Models\CompanyCommunicationPreference;
use App\Models\CustomerWebSession;
use App\Models\InAppNotification;
use App\Models\LrEwayBill;
use App\Models\PartyRole;
use App\Models\PaymentIntent;
use App\Models\Support\SupportTicket;
use App\Models\User;
use App\Models\WhatsAppCompanySetting;
use App\Support\Audit\AuditEntry;
use Carbon\CarbonImmutable;
use Database\Seeders\CommunicationFoundationSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * @return array<string, mixed>
 */
function whatsAppNotificationWorkspace(): array
{
    configureWhatsApp();
    test()->seed(CommunicationFoundationSeeder::class);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-15 11:00', 'Asia/Kolkata'));
    test()->travelTo(CarbonImmutable::getTestNow());
    $ctx = ftlTestWorkspace();
    enableWhatsAppForCompany($ctx['company']);
    grantWhatsAppConsent($ctx['company'], 'company', $ctx['company']->id);

    return $ctx;
}

function sendAutomatically(Company $company, WhatsAppMessagePurpose $purpose): void
{
    mapWhatsAppTemplate($purpose);
    foreach ($purpose->eventCodes() as $eventCode) {
        CompanyCommunicationPreference::query()->create([
            'company_id' => $company->id,
            'branch_scope_key' => 'company',
            'event_code' => $eventCode,
            'channel' => 'whatsapp',
            'enabled' => true,
            'dispatch_mode' => 'auto',
        ]);
    }
}

/**
 * @param  array<string, mixed>  $ctx
 */
function vehicleDocumentExpires(array $ctx): void
{
    app(OperationalNotificationBridge::class)->fleetDocumentExpiring(
        $ctx['company'], $ctx['branch'], (string) Str::uuid(), 'MH12AB1234', 'Insurance', '2026-07-30', 15,
    );
}

/**
 * @param  array<string, mixed>  $ctx
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function whatsAppSettingsInput(array $ctx, array $overrides = []): array
{
    test()->flushSession();
    CustomerWebSession::query()->delete();
    test()->actingAs($ctx['owner']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);

    return [
        'alerts_enabled' => true,
        'alert_phone' => '98111 22233',
        'alert_consent' => true,
        'customer_messages_enabled' => true,
        'customer_messages_confirmed' => true,
        'enabled_purposes' => ['transport_invoice', 'outstanding_payment_reminder'],
        'automatic_purposes' => ['vehicle_document_expiry', 'outstanding_payment_reminder'],
        'authorized_user_ids' => [$ctx['member']->id],
        ...$overrides,
    ];
}

test('a company alert is sent once on WhatsApp alongside the in-app notification', function (): void {
    $ctx = whatsAppNotificationWorkspace();
    sendAutomatically($ctx['company'], WhatsAppMessagePurpose::VehicleDocumentExpiry);
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.alert']]])]);
    $documentId = (string) Str::uuid();

    foreach (range(1, 2) as $run) {
        app(OperationalNotificationBridge::class)->fleetDocumentExpiring(
            $ctx['company'], $ctx['branch'], $documentId, 'MH12AB1234', 'Insurance', '2026-07-30', 15,
        );
    }

    $message = CommunicationDeliveryRequest::query()->sole();
    expect($message->status)->toBe('accepted')
        ->and($message->credit_micros)->toBe(0)
        ->and($message->initiated_by_user_id)->toBeNull()
        ->and($message->subject_type)->toBe('vehicle_document')
        ->and($message->rendered_body)->toBe('Hello MH12AB1234, Insurance, 30 Jul 2026, '.$ctx['company']->name.'. Thank you.')
        ->and(InAppNotification::query()->where('event_code', 'fleet.document.expiring')->exists())->toBeTrue();
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request['to'] === '919811100000');
});

test('nothing is sent automatically until the owner switches everything on', function (Closure $change): void {
    $ctx = whatsAppNotificationWorkspace();
    sendAutomatically($ctx['company'], WhatsAppMessagePurpose::VehicleDocumentExpiry);
    $change($ctx['company']);

    vehicleDocumentExpires($ctx);

    expect(CommunicationDeliveryRequest::query()->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'integration off' => [fn (Company $company) => config(['whatsapp.enabled' => false])],
    'alerts off' => [fn (Company $company) => WhatsAppCompanySetting::query()->update(['alerts_enabled' => false])],
    'preference not automatic' => [fn (Company $company) => CompanyCommunicationPreference::query()->update(['dispatch_mode' => 'manual'])],
    'no preference saved' => [fn (Company $company) => CompanyCommunicationPreference::query()->delete()],
    'no consent' => [fn (Company $company) => CommunicationConsent::query()->update(['status' => 'revoked'])],
    'no approved template' => [fn (Company $company) => DB::table('whatsapp_templates')->update(['status' => 'PAUSED'])],
]);

test('switching an automatic message off cancels one that is still waiting', function (): void {
    $ctx = whatsAppNotificationWorkspace();
    sendAutomatically($ctx['company'], WhatsAppMessagePurpose::VehicleDocumentExpiry);
    Queue::fake([ProcessCommunicationDeliveryJob::class]);
    vehicleDocumentExpires($ctx);
    $message = CommunicationDeliveryRequest::query()->sole();

    CompanyCommunicationPreference::query()->delete();
    app()->call([new ProcessCommunicationDeliveryJob($message->id), 'handle']);

    expect($message->refresh()->status)->toBe('cancelled');
    Http::assertNothingSent();
});

test('overnight reminders wait until the morning', function (): void {
    $ctx = whatsAppNotificationWorkspace();
    sendAutomatically($ctx['company'], WhatsAppMessagePurpose::VehicleDocumentExpiry);
    Queue::fake([ProcessCommunicationDeliveryJob::class]);
    $this->travelTo(CarbonImmutable::parse('2026-07-16 02:30', 'Asia/Kolkata'));

    vehicleDocumentExpires($ctx);

    Queue::assertPushed(
        ProcessCommunicationDeliveryJob::class,
        fn (ProcessCommunicationDeliveryJob $job): bool => $job->delay?->getTimestamp() === CarbonImmutable::parse('2026-07-16 09:00', 'Asia/Kolkata')->getTimestamp(),
    );
});

test('subscription, trial, payment and support events reach the company number', function (): void {
    $ctx = whatsAppNotificationWorkspace();
    foreach ([WhatsAppMessagePurpose::TrialExpiryReminder, WhatsAppMessagePurpose::PaymentConfirmation, WhatsAppMessagePurpose::SupportTicketUpdate] as $purpose) {
        sendAutomatically($ctx['company'], $purpose);
    }
    Queue::fake([ProcessCommunicationDeliveryJob::class]);
    $bridge = app(OperationalNotificationBridge::class);
    $intent = new PaymentIntent(['currency' => 'INR', 'amount' => '11800.00']);
    $intent->id = (string) Str::uuid();
    $ticket = new SupportTicket;
    $ticket->forceFill(['id' => (string) Str::uuid(), 'company_id' => $ctx['company']->id, 'ticket_number' => 'TKT-7']);

    $bridge->trialExpiring($ctx['company'], 3, '2026-07-18T00:00:00+05:30');
    $bridge->subscriptionPaymentConfirmed($ctx['company'], $intent, 'UTR-55');
    app(SupportNotificationDispatcher::class)->resolved($ticket, $ctx['owner']);

    $name = $ctx['company']->name;
    expect(CommunicationDeliveryRequest::query()->pluck('rendered_body', 'event_code')->all())->toEqualCanonicalizing([
        'admin.subscription.trial_expiring' => 'Hello '.$name.', 3, 18 Jul 2026. Thank you.',
        'admin.subscription.payment_confirmed' => 'Hello '.$name.', UTR-55, INR 11,800.00. Thank you.',
        'support.ticket.updated' => 'Hello TKT-7, resolved, '.$name.'. Thank you.',
    ]);
});

test('a delivery confirmation goes to the billing customer who agreed to it', function (): void {
    $ctx = whatsAppNotificationWorkspace();
    sendAutomatically($ctx['company'], WhatsAppMessagePurpose::DeliveryConfirmation);
    Queue::fake([ProcessCommunicationDeliveryJob::class]);

    ftlTestDeliveredOwnFleetLr($ctx);
    expect(CommunicationDeliveryRequest::query()->count())->toBe(0);

    grantWhatsAppConsent($ctx['company'], 'party', $ctx['customer']->id);
    $lr = ftlTestDeliveredOwnFleetLr($ctx);

    $message = CommunicationDeliveryRequest::query()->sole();
    expect($message->event_code)->toBe('ownfleet.delivery.completed')
        ->and($message->branch_id)->toBe($ctx['branch']->id)
        ->and($message->rendered_body)->toBe('Hello '.$ctx['customer']->name.', '.$lr->lr_number.', '.$ctx['company']->name.'. Thank you.');
});

test('the daily command reminds about licences, E-Way Bills, PODs and payments only once', function (): void {
    $ctx = whatsAppNotificationWorkspace();
    foreach ([
        WhatsAppMessagePurpose::DriverDocumentExpiry,
        WhatsAppMessagePurpose::EwayBillExpiry,
        WhatsAppMessagePurpose::PendingPodReminder,
        WhatsAppMessagePurpose::OutstandingPaymentReminder,
    ] as $purpose) {
        sendAutomatically($ctx['company'], $purpose);
    }
    grantWhatsAppConsent($ctx['company'], 'party', $ctx['customer']->id);
    Queue::fake([ProcessCommunicationDeliveryJob::class]);
    (new TdsReferenceRulesSeeder)->run();

    $role = PartyRole::query()->where('party_id', $ctx['primaryDriver']->id)->where('role', 'driver')->firstOrFail();
    $role->update(['role_attributes' => [...($role->role_attributes ?? []), 'license_expiry' => '2026-07-25']]);

    $waiting = brokerCreateBrokerLr($ctx);
    foreach (['2026-07-16' => 'EWB-SOON', '2026-07-20' => 'EWB-LATER'] as $validUntil => $number) {
        LrEwayBill::query()->create([
            'company_id' => $ctx['company']->id, 'lorry_receipt_id' => $waiting->id, 'ewb_number' => $number, 'ewb_date' => '2026-07-10', 'valid_until' => $validUntil,
        ]);
    }

    $delivered = ftlTestDeliveredOwnFleetLr($ctx);
    $invoice = ftlTestCreate($ctx, [$delivered->id]);
    BrokerInvoice::query()->whereKey($invoice->id)->update(['due_date' => '2026-07-14']);
    foreach ([['2026-07-11 10:00', 'POD-DUE'], ['2026-07-14 10:00', 'POD-EARLY'], ['2026-06-01 10:00', 'POD-OLD']] as [$deliveredAt, $number]) {
        $waiting->replicate()->forceFill([
            'id' => (string) Str::uuid(), 'lr_number' => $number, 'status' => 'delivered', 'delivered_at' => CarbonImmutable::parse($deliveredAt, 'Asia/Kolkata')->utc(),
        ])->save();
    }

    $this->artisan('whatsapp:dispatch-reminders')->assertSuccessful();
    $this->artisan('whatsapp:dispatch-reminders')->assertSuccessful();

    $messages = CommunicationDeliveryRequest::query()->get()->mapWithKeys(fn ($row): array => [$row->event_code => $row->payload['subject']]);
    expect(CommunicationDeliveryRequest::query()->count())->toBe(4)
        ->and($messages->all())->toEqualCanonicalizing([
            'driver.licence.expiring' => 'Licence of '.$ctx['primaryDriver']->name,
            'bilty.eway_bill.expiring' => 'E-Way Bill EWB-SOON',
            'bilty.pod.pending' => 'POD of Bilty POD-DUE',
            'invoice.payment.outstanding' => 'Payment for Invoice '.$invoice->invoice_number,
        ]);
});

test('the owner saves WhatsApp settings and old blocking preferences are removed', function (): void {
    configureWhatsApp();
    $this->seed(CommunicationFoundationSeeder::class);
    $ctx = tripWorkspace();
    $outsider = User::factory()->customer()->create();
    CompanyCommunicationPreference::query()->create([
        'company_id' => $ctx['company']->id, 'branch_id' => $ctx['branch']->id, 'branch_scope_key' => $ctx['branch']->id,
        'event_code' => 'broker.invoice.issued', 'channel' => 'whatsapp', 'enabled' => false, 'dispatch_mode' => 'manual',
    ]);
    mapWhatsAppTemplate(WhatsAppMessagePurpose::WelcomeMessage);
    Queue::fake([ProcessCommunicationDeliveryJob::class]);

    $this->put(
        route('owner.whatsapp.update', $ctx['company']),
        whatsAppSettingsInput($ctx, ['authorized_user_ids' => [$ctx['member']->id, $outsider->id]]),
    )->assertSessionHasNoErrors()->assertSessionHas('success');

    $setting = WhatsAppCompanySetting::query()->sole();
    $preferences = CompanyCommunicationPreference::query()->where('channel', 'whatsapp')->get();
    expect($setting->alert_phone)->toBe('+919811122233')
        ->and($setting->authorized_user_ids)->toBe([$ctx['member']->id])
        ->and($setting->authorized_by_user_id)->toBe($ctx['owner']->id)
        ->and($preferences->pluck('event_code')->sort()->values()->all())->toBe(['fleet.document.expired', 'fleet.document.expiring', 'invoice.payment.outstanding'])
        ->and($preferences->every(fn ($row): bool => $row->enabled && $row->dispatch_mode === 'auto'))->toBeTrue()
        ->and(CommunicationConsent::query()->where('subject_type', 'company')->sole()->status)->toBe('granted')
        ->and(CommunicationDeliveryRequest::query()->sole()->event_code)->toBe('admin.whatsapp.welcome')
        ->and(AuditEntry::query()->where('subject_type', WhatsAppCompanySetting::class)->count())->toBe(1);
});

test('settings need a valid number, its consent and the owner authorization', function (array $input, string $field): void {
    configureWhatsApp();
    $ctx = tripWorkspace();

    $this->put(route('owner.whatsapp.update', $ctx['company']), whatsAppSettingsInput($ctx, $input))
        ->assertSessionHasErrors($field);

    expect(WhatsAppCompanySetting::query()->exists())->toBeFalse();
})->with([
    'invalid number' => [['alert_phone' => '12345'], 'alert_phone'],
    'no number' => [['alert_phone' => null], 'alert_phone'],
    'no consent' => [['alert_consent' => false], 'alert_consent'],
    'not authorized by owner' => [['customer_messages_confirmed' => false], 'customer_messages_confirmed'],
]);

test('changing the alert number needs fresh consent', function (): void {
    configureWhatsApp();
    $this->seed(CommunicationFoundationSeeder::class);
    $ctx = tripWorkspace();
    enableWhatsAppForCompany($ctx['company'])->update(['alert_phone' => '+919811100000']);
    grantWhatsAppConsent($ctx['company'], 'company', $ctx['company']->id);

    $this->put(route('owner.whatsapp.update', $ctx['company']), whatsAppSettingsInput($ctx, ['alert_consent' => false]))
        ->assertSessionHasErrors('alert_consent');
    $this->put(route('owner.whatsapp.update', $ctx['company']), whatsAppSettingsInput($ctx, ['alert_consent' => false, 'alerts_enabled' => false]))
        ->assertSessionHasNoErrors();

    expect(CommunicationConsent::query()->where('subject_type', 'company')->sole()->status)->toBe('revoked');
});

test('the owner sees only their own company history and others cannot open the page', function (): void {
    $ctx = whatsAppNotificationWorkspace();
    $other = tripWorkspace();
    foreach ([$ctx, $other] as $workspace) {
        CommunicationDeliveryRequest::query()->create([
            'company_id' => $workspace['company']->id, 'event_code' => 'fleet.document.expiring', 'channel' => 'whatsapp', 'provider_key' => 'meta_whatsapp',
            'status' => 'delivered', 'payload' => ['to_whatsapp' => '+919811122233', 'subject' => 'For '.$workspace['company']->id], 'recipient_snapshot' => [],
        ]);
    }
    whatsAppSettingsInput($ctx);

    $this->get(route('owner.whatsapp.show', $ctx['company']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/whatsapp/show')
            ->has('history.data', 1)
            ->where('history.data.0.reference', 'For '.$ctx['company']->id)
            ->where('history.data.0.recipient_phone', '+91••••••2233')
            ->where('usage.delivered', 1));

    whatsAppSettingsInput(['owner' => $ctx['member'], 'member' => $ctx['member']]);
    $this->get(route('owner.whatsapp.show', $ctx['company']))->assertForbidden();

    config(['whatsapp.enabled' => false]);
    whatsAppSettingsInput($ctx);
    $this->get(route('owner.whatsapp.show', $ctx['company']))->assertNotFound();
});
