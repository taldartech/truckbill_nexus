<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/FtlInvoiceHelpers.php';
require_once __DIR__.'/../../Support/PartloadHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Communications\DocumentCommunicationSummaryService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\WhatsApp\Enums\WhatsAppMessagePurpose;
use App\Domains\WhatsApp\WhatsAppPhoneNumber;
use App\Jobs\ProcessCommunicationDeliveryJob;
use App\Models\CommunicationConsent;
use App\Models\CommunicationDeliveryRequest;
use App\Models\CustomerWebSession;
use App\Models\Role;
use App\Models\User;
use App\Models\WhatsAppOptOut;
use App\Support\Audit\AuditEntry;
use Database\Seeders\CommunicationFoundationSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * A delivered broker Bilty with its Lorry Hire, Memo and customer invoice.
 *
 * @return array<string, mixed>
 */
function whatsAppDocumentWorkspace(): array
{
    configureWhatsApp();
    (new TdsReferenceRulesSeeder)->run();
    test()->seed(CommunicationFoundationSeeder::class);
    $ctx = ftlTestWorkspace();
    brokerGrantInvoicePermissions();
    brokerGrantLorryHirePermissions();
    tripGrantMany('customer.admin', [PermissionCodes::WHATSAPP_SEND, PermissionCodes::INVOICE_VIEW]);

    $lr = brokerCreateBrokerLr($ctx);
    brokerSetBillingCustomer($lr, $ctx, $ctx['customer']);
    $ctx['hire'] = app(LorryHireService::class)->createFromLorryReceipt($lr->fresh(), $ctx['member'], brokerHirePayloadFromLr($lr->fresh()));
    $ctx['lr'] = brokerDeliverLr($lr->fresh(), $ctx, 'MEMO-WA-1');
    $ctx['invoice'] = ftlTestCreate($ctx, [$ctx['lr']->id]);

    enableWhatsAppForCompany($ctx['company'], [$ctx['member']]);
    foreach (WhatsAppMessagePurpose::cases() as $purpose) {
        mapWhatsAppTemplate($purpose);
    }

    return $ctx;
}

/**
 * @param  array<string, mixed>  $ctx
 */
function whatsAppHttpAs(User $user, array $ctx): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

/**
 * @param  array<string, mixed>  $ctx
 */
function whatsAppNoFreightUser(array $ctx): User
{
    $user = User::factory()->customer()->create();
    $workspace = app(CompanyWorkspaceService::class);
    $membership = $workspace->addMembership($ctx['company'], $user, 'Join');
    app(RoleAssignmentService::class)->assignCustomerBranchRole(
        $ctx['owner'],
        $membership,
        $ctx['branch'],
        $workspace->assignBranch($membership, $ctx['branch'], 'Assign'),
        Role::query()->where('slug', 'customer.viewer_no_freight')->where('domain', PermissionDomain::Customer->value)->firstOrFail(),
        'Grant',
    );
    foreach ([PermissionCodes::WHATSAPP_SEND, PermissionCodes::LR_VIEW, PermissionCodes::INVOICE_VIEW, PermissionCodes::BROKER_INVOICE_VIEW] as $code) {
        tripGrant('customer.viewer_no_freight', $code);
    }
    enableWhatsAppForCompany($ctx['company'], [$ctx['member'], $user]);

    return $user;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function sendWhatsAppDocument(string $subjectType, string $subjectId, string $partyId, array $overrides = []): TestResponse
{
    return test()->post(route('branch.whatsapp.documents.send', [$subjectType, $subjectId]), [
        'party_id' => $partyId,
        'language' => 'en',
        'hide_freight' => false,
        'consent_confirmed' => true,
        'dedupe_key' => (string) Str::uuid(),
        ...$overrides,
    ]);
}

test('the dialog shows the recipients, message and existing PDF of an invoice', function (): void {
    $ctx = whatsAppDocumentWorkspace();
    whatsAppHttpAs($ctx['member'], $ctx);

    $this->getJson(route('branch.whatsapp.documents.prepare', ['broker_invoice', $ctx['invoice']->id]))
        ->assertOk()
        ->assertJsonPath('document_label', 'Invoice '.$ctx['invoice']->invoice_number)
        ->assertJsonPath('pdf_url', route('branch.documents.pdf', ['broker_invoice', $ctx['invoice']->id], absolute: false))
        ->assertJsonCount(1, 'recipients')
        ->assertJsonPath('recipients.0.party_id', $ctx['customer']->id)
        ->assertJsonPath('recipients.0.has_consent', false)
        ->assertJsonPath('recipients.0.problem', null)
        ->assertJsonPath('recipients.0.preview', 'Hello '.$ctx['customer']->name.', Invoice '.$ctx['invoice']->invoice_number.', '.$ctx['company']->name.'. Thank you.')
        ->assertJsonPath('can_hide_freight', false);
});

test('a confirmed document is uploaded to Meta as the configured PDF and recorded', function (): void {
    $ctx = whatsAppDocumentWorkspace();
    whatsAppHttpAs($ctx['member'], $ctx);
    Http::fake([
        'graph.facebook.com/v27.0/phone-test/media' => Http::response(['id' => 'media-1']),
        'graph.facebook.com/v27.0/phone-test/messages' => Http::response(['messages' => [['id' => 'wamid.doc']]]),
    ]);

    sendWhatsAppDocument('broker_invoice', $ctx['invoice']->id, $ctx['customer']->id)
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    $message = CommunicationDeliveryRequest::query()->sole();
    $consent = CommunicationConsent::query()->where('subject_id', $ctx['customer']->id)->sole();
    expect($message->status)->toBe('accepted')
        ->and($message->subject_type)->toBe('broker_invoice')
        ->and($message->branch_id)->toBe($ctx['branch']->id)
        ->and($message->initiated_by_user_id)->toBe($ctx['member']->id)
        ->and($message->credit_micros)->toBe(0)
        ->and($consent->status)->toBe('granted')
        ->and(AuditEntry::query()->where('subject_type', CommunicationConsent::class)->where('subject_id', $consent->id)->count())->toBe(1);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/media')
        && str_contains($request->body(), '%PDF'));
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/messages')
        && $request['template']['name'] === 'transport_invoice'
        && $request['template']['components'][0]['parameters'][0]['document'] === ['id' => 'media-1', 'filename' => 'Invoice '.$ctx['invoice']->invoice_number.'.pdf']);
});

test('a document is not sent without consent or to someone who is not named on it', function (): void {
    $ctx = whatsAppDocumentWorkspace();
    whatsAppHttpAs($ctx['owner'], $ctx);

    sendWhatsAppDocument('broker_invoice', $ctx['invoice']->id, $ctx['customer']->id, ['consent_confirmed' => false])
        ->assertSessionHasErrors('consent_confirmed');
    whatsAppHttpAs($ctx['owner'], $ctx);
    sendWhatsAppDocument('broker_invoice', $ctx['invoice']->id, $ctx['hire']->transporter_party_id)
        ->assertSessionHasErrors('party_id');

    expect(CommunicationDeliveryRequest::query()->count())->toBe(0);
});

test('a recipient who opted out stays blocked even when consent is confirmed again', function (): void {
    $ctx = whatsAppDocumentWorkspace();
    $phone = WhatsAppPhoneNumber::normalize($ctx['customer']->contact_number);
    WhatsAppOptOut::query()->create(['phone_hash' => WhatsAppPhoneNumber::hash($phone), 'masked_phone' => '+91', 'source' => 'inbound', 'opted_out_at' => now()]);
    whatsAppHttpAs($ctx['owner'], $ctx);

    sendWhatsAppDocument('broker_invoice', $ctx['invoice']->id, $ctx['customer']->id)->assertSessionHasErrors('party_id');

    expect(CommunicationDeliveryRequest::query()->count())->toBe(0)
        ->and(CommunicationConsent::query()->where('subject_id', $ctx['customer']->id)->exists())->toBeFalse();
});

test('a document already on its way or with an uncertain result is not sent twice', function (string $status, string $message): void {
    $ctx = whatsAppDocumentWorkspace();
    Queue::fake([ProcessCommunicationDeliveryJob::class]);
    whatsAppHttpAs($ctx['owner'], $ctx);
    $key = (string) Str::uuid();
    sendWhatsAppDocument('broker_invoice', $ctx['invoice']->id, $ctx['customer']->id, ['dedupe_key' => $key])->assertSessionHasNoErrors();

    // Pressing Send twice in the same dialog is harmless.
    whatsAppHttpAs($ctx['owner'], $ctx);
    sendWhatsAppDocument('broker_invoice', $ctx['invoice']->id, $ctx['customer']->id, ['dedupe_key' => $key])->assertSessionHasNoErrors();

    CommunicationDeliveryRequest::query()->sole()->update(['status' => $status]);
    whatsAppHttpAs($ctx['owner'], $ctx);
    $response = sendWhatsAppDocument('broker_invoice', $ctx['invoice']->id, $ctx['customer']->id);

    $response->assertSessionHasErrors('party_id');
    expect(session('errors')->first('party_id'))->toContain($message)
        ->and(CommunicationDeliveryRequest::query()->count())->toBe(1);
})->with([
    'queued' => ['queued', 'already on its way'],
    'uncertain' => ['reconciliation_required', 'may already have been delivered'],
]);

test('only parties who should see a broker document are offered', function (): void {
    $ctx = whatsAppDocumentWorkspace();
    $roles = function (string $type, string $id) use ($ctx): array {
        whatsAppHttpAs($ctx['owner'], $ctx);

        return $this->getJson(route('branch.whatsapp.documents.prepare', [$type, $id]))->assertOk()->json('recipients.*.role');
    };

    expect($roles('lorry_receipt', $ctx['lr']->id))->toBe(['Billing customer', 'Consignor', 'Consignee'])
        ->and($roles('lorry_hire', $ctx['hire']->id))->toBe(['Transporter'])
        ->and($roles('memo_pod', $ctx['hire']->id))->toBe(['Billing customer']);
});

test('partload documents offer the parties named on them', function (): void {
    configureWhatsApp();
    $ctx = partloadWorkspace();
    enableWhatsAppForCompany($ctx['company']);
    mapWhatsAppTemplate(WhatsAppMessagePurpose::BiltyDocument);
    mapWhatsAppTemplate(WhatsAppMessagePurpose::ChallanDocument);
    $bilty = partloadCreateBilty($ctx);
    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$bilty->id],
    ]);

    whatsAppHttpAs($ctx['owner'], $ctx);
    $this->getJson(route('branch.whatsapp.documents.prepare', ['partload_bilty', $bilty->id]))
        ->assertOk()
        ->assertJsonPath('recipients.*.role', ['Billing customer, Consignor, Consignee']);
    whatsAppHttpAs($ctx['owner'], $ctx);
    $this->getJson(route('branch.whatsapp.documents.prepare', ['partload_challan', $challan->id]))
        ->assertOk()
        ->assertJsonPath('document_label', 'Challan '.$challan->challan_number)
        ->assertJsonPath('recipients.0.role', 'Driver');
});

test('a no-freight user can send a Bilty without amounts but never a financial document', function (): void {
    $ctx = whatsAppDocumentWorkspace();
    $user = whatsAppNoFreightUser($ctx);
    Queue::fake([ProcessCommunicationDeliveryJob::class]);

    whatsAppHttpAs($user, $ctx);
    sendWhatsAppDocument('broker_invoice', $ctx['invoice']->id, $ctx['customer']->id)->assertSessionHasErrors('party_id');
    whatsAppHttpAs($user, $ctx);
    sendWhatsAppDocument('lorry_receipt', $ctx['lr']->id, $ctx['customer']->id)->assertSessionHasNoErrors();

    $message = CommunicationDeliveryRequest::query()->sole();
    expect($message->subject_type)->toBe('lorry_receipt')
        ->and($message->payload['attachment_hide_freight'])->toBeTrue()
        ->and(app(DocumentPrintAttachmentService::class)->buildPdfForDelivery($ctx['company']->id, $message->payload)['bytes'])->toStartWith('%PDF');
});

test('the Send option is shown only for documents the user may send', function (): void {
    $ctx = whatsAppDocumentWorkspace();
    $user = whatsAppNoFreightUser($ctx);
    $offered = function (User $user) use ($ctx): array {
        whatsAppHttpAs($user, $ctx);

        return $this->get(route('branch.lorry-receipts.show', $ctx['lr']))->assertOk()->inertiaProps('workspace.whatsapp_documents');
    };

    expect($offered($ctx['member']))->toContain('lorry_receipt', 'broker_invoice', 'lorry_hire')
        ->and($offered($user))->toContain('lorry_receipt')->not->toContain('broker_invoice', 'lorry_hire', 'transporter_voucher');

    enableWhatsAppForCompany($ctx['company']);
    expect($offered($ctx['member']))->toBe([]);

    config(['whatsapp.enabled' => false]);
    expect($offered($ctx['owner']))->toBe([]);
});

test('documents of another company or branch cannot be reached', function (): void {
    $ctx = whatsAppDocumentWorkspace();
    $other = tripWorkspace();
    enableWhatsAppForCompany($other['company']);
    whatsAppHttpAs($other['owner'], $other);

    $this->getJson(route('branch.whatsapp.documents.prepare', ['lorry_receipt', $ctx['lr']->id]))->assertNotFound();
    whatsAppHttpAs($other['owner'], $other);
    $this->post(route('branch.whatsapp.consent.store', $ctx['customer']))->assertNotFound();

    $secondBranch = app(CompanyWorkspaceService::class)->createBranch($ctx['company'], 'Second');
    whatsAppHttpAs($ctx['owner'], [...$ctx, 'branch' => $secondBranch]);
    sendWhatsAppDocument('lorry_receipt', $ctx['lr']->id, $ctx['customer']->id)->assertNotFound();
    expect(CommunicationDeliveryRequest::query()->count())->toBe(0);
});

test('WhatsApp document routes disappear and the general share dialog refuses WhatsApp', function (): void {
    $ctx = whatsAppDocumentWorkspace();
    whatsAppHttpAs($ctx['owner'], $ctx);
    $this->post(route('branch.communications.share'), [
        'event_code' => 'document.manual_share', 'channel' => 'whatsapp', 'subject_type' => 'broker_invoice', 'subject_id' => $ctx['invoice']->id,
        'to_mobile' => '9876543210', 'message_preview' => 'Hi', 'document_label' => 'Invoice', 'dedupe_key' => 'x',
    ])->assertSessionHasErrors('channel');

    config(['whatsapp.enabled' => false]);
    whatsAppHttpAs($ctx['owner'], $ctx);
    sendWhatsAppDocument('broker_invoice', $ctx['invoice']->id, $ctx['customer']->id)->assertNotFound();
    expect(CommunicationDeliveryRequest::query()->count())->toBe(0);
});

test('WhatsApp history on a document needs the history permission', function (): void {
    $ctx = whatsAppDocumentWorkspace();
    Queue::fake([ProcessCommunicationDeliveryJob::class]);
    whatsAppHttpAs($ctx['member'], $ctx);
    sendWhatsAppDocument('broker_invoice', $ctx['invoice']->id, $ctx['customer']->id)->assertSessionHasNoErrors();
    $channels = fn (): array => array_column(app(DocumentCommunicationSummaryService::class)->forSubject(
        $ctx['member'], $ctx['company'], $ctx['branch'], 'broker_invoice', $ctx['invoice']->id, 'Invoice',
    )['history'], 'channel');

    tripGrant('customer.admin', PermissionCodes::WHATSAPP_HISTORY);
    expect($channels())->toBe(['whatsapp']);

    rbacRevokeRolePermission('customer.admin', PermissionCodes::WHATSAPP_HISTORY);
    expect($channels())->toBe([]);
});

test('withdrawing consent on the party cancels a message that is still waiting', function (): void {
    $ctx = whatsAppDocumentWorkspace();
    Queue::fake([ProcessCommunicationDeliveryJob::class]);
    whatsAppHttpAs($ctx['member'], $ctx);
    sendWhatsAppDocument('broker_invoice', $ctx['invoice']->id, $ctx['customer']->id)->assertSessionHasNoErrors();

    whatsAppHttpAs($ctx['viewer'], $ctx);
    $this->delete(route('branch.whatsapp.consent.destroy', $ctx['customer']))->assertForbidden();
    whatsAppHttpAs($ctx['member'], $ctx);
    $this->delete(route('branch.whatsapp.consent.destroy', $ctx['customer']))->assertSessionHas('success');

    $message = CommunicationDeliveryRequest::query()->sole();
    app()->call([new ProcessCommunicationDeliveryJob($message->id), 'handle']);

    expect($message->refresh()->status)->toBe('cancelled');
    Http::assertNothingSent();
});
