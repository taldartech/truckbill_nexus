<?php

declare(strict_types=1);

use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Communications\CommunicationCreditService;
use App\Domains\Communications\CommunicationDispatchService;
use App\Domains\Communications\CommunicationEventCatalog;
use App\Domains\Communications\CommunicationEventDispatcher;
use App\Domains\Communications\CommunicationRecipientResolver;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationCreditEntryType;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Domains\Communications\OperationalNotificationBridge;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Enquiry\EnquiryQuotationService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Models\Branch;
use App\Models\CommunicationConsent;
use App\Models\CommunicationDeliveryRequest;
use App\Models\CommunicationEvent;
use App\Models\CommunicationTemplate;
use App\Models\Company;
use App\Models\CompanyCommunicationPreference;
use App\Models\CompanySubscriptionTrial;
use App\Models\Enquiry;
use App\Models\InAppNotification;
use App\Models\LorryReceipt;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\Role;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\CommunicationFoundationSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    (new CommunicationFoundationSeeder)->run();
    brokerGrantVoucherPermissions();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

function phase9InternalAdmin(): User
{
    return User::factory()->internal()->create([
        'is_super_admin' => true,
        'password' => Hash::make('secret'),
        'email_verified_at' => now(),
    ]);
}

function phase9GrantConsent(Company $company, string $subjectType, string $subjectId, string $channel): void
{
    CommunicationConsent::query()->create([
        'company_id' => $company->id,
        'subject_type' => $subjectType,
        'subject_id' => $subjectId,
        'channel' => $channel,
        'status' => 'granted',
        'consented_at' => now(),
    ]);
}

test('communication foundation seeder provisions complete phase 9 operational catalog and bilingual templates', function (): void {
    $catalogCodes = collect(CommunicationEventCatalog::definitions())->pluck('code');
    expect($catalogCodes)->toContain(
        'enquiry.created',
        'enquiry.quotation_generated',
        'enquiry.converted',
        'bilty.created',
        'bilty.updated',
        'broker.lorry_hire.created',
        'broker.voucher.created',
        'broker.voucher.status_changed',
        'broker.voucher.payment_realized',
        'broker.delivery.completed',
        'broker.memo.assigned',
        'broker.invoice.issued',
        'broker.invoice.payment_received',
        'broker.invoice.fully_paid',
        'ownfleet.bilty.created',
        'ownfleet.driver.assigned',
        'ownfleet.trip.started',
        'ownfleet.trip.delayed',
        'ownfleet.trip.completed',
        'ownfleet.driver.settlement',
        'ownfleet.invoice.issued',
        'partload.bilty.created',
        'partload.challan.created',
        'partload.challan.dispatched',
        'partload.inward.recorded',
        'partload.delivery.completed',
        'partload.invoice.issued',
        'admin.user.invited',
        'admin.membership.changed',
        'admin.subscription.activated',
        'admin.subscription.renewed',
        'admin.subscription.trial_expiring',
        'admin.subscription.payment_failed',
        'admin.subscription.grace_started',
        'admin.subscription.restricted',
        'admin.communication.credit_low',
    );

    expect(CommunicationEvent::query()->whereIn('code', $catalogCodes)->count())
        ->toBe($catalogCodes->count());

    expect(CommunicationTemplate::query()->where('language', 'hi')->where('is_active', true)->exists())
        ->toBeTrue();
});

test('operational notifications emit after commit, respect rollback, mask freight for no-freight users, and dedupe identically', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);

    // Assign a Viewer–No Freight user via real RBAC branch role assignment (has voucher view, NOT freight view)
    $viewerUser = User::factory()->customer()->create(['email_verified_at' => now()]);
    $workspace = app(CompanyWorkspaceService::class);
    $rbac = app(RoleAssignmentService::class);
    $viewerMembership = $workspace->addMembership($ctx['company'], $viewerUser, 'Viewer no freight');
    $viewerAssignment = $workspace->assignBranch($viewerMembership, $ctx['branch'], 'Assign branch');
    $noFreightRole = Role::query()->where('domain', 'customer')->where('slug', 'customer.viewer_no_freight')->firstOrFail();
    $rbac->assignCustomerBranchRole($ctx['owner'], $viewerMembership, $ctx['branch'], $viewerAssignment, $noFreightRole, 'No-freight viewer');
    tripGrant('customer.viewer_no_freight', PermissionCodes::BROKER_VOUCHER_VIEW);

    // Rollback must NOT emit notifications (biltyUpdated inside aborted transaction)
    $beforeBiltyUpdatedCount = InAppNotification::query()
        ->where('company_id', $ctx['company']->id)
        ->where('event_code', 'bilty.updated')
        ->count();

    try {
        DB::transaction(function () use ($hire, $ctx): void {
            app(OperationalNotificationBridge::class)->biltyUpdated(
                $ctx['company'],
                $ctx['branch'],
                $hire->lorryReceipt()->firstOrFail(),
                $ctx['member'],
            );
            throw new RuntimeException('Simulated domain failure');
        });
    } catch (RuntimeException) {
        // expected
    }

    expect(InAppNotification::query()
        ->where('company_id', $ctx['company']->id)
        ->where('event_code', 'bilty.updated')
        ->count())->toBe($beforeBiltyUpdatedCount);

    // Committed voucher creation emits notification & masks freight for no-freight user
    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '1250.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
    ]);

    $ownerNotification = InAppNotification::query()
        ->where('company_id', $ctx['company']->id)
        ->where('event_code', 'broker.voucher.created')
        ->where('recipient_user_id', $ctx['owner']->id)
        ->first();
    expect($ownerNotification)->not->toBeNull()
        ->and($ownerNotification->body)->toContain('1250.00');

    $viewerNotification = InAppNotification::query()
        ->where('company_id', $ctx['company']->id)
        ->where('event_code', 'broker.voucher.created')
        ->where('recipient_user_id', $viewerUser->id)
        ->first();
    expect($viewerNotification)->not->toBeNull();
    expect($viewerNotification->body)
        ->toContain('created.')
        ->not->toContain('1250.00')
        ->not->toContain('₹');

    // Duplicate event dispatch with same dedupe_key is idempotent
    $dispatcher = app(CommunicationEventDispatcher::class);
    $dispatcher->dispatchInAppAfterCommit(
        recipients: [$ctx['owner']],
        eventCode: 'broker.voucher.created',
        category: 'broker',
        title: 'Voucher '.$voucher->voucher_number,
        body: 'Duplicate call check',
        company: $ctx['company'],
        dedupeKey: 'dedupe-voucher-'.$voucher->id,
    );
    $dispatcher->dispatchInAppAfterCommit(
        recipients: [$ctx['owner']],
        eventCode: 'broker.voucher.created',
        category: 'broker',
        title: 'Voucher '.$voucher->voucher_number,
        body: 'Duplicate call check',
        company: $ctx['company'],
        dedupeKey: 'dedupe-voucher-'.$voucher->id,
    );

    expect(InAppNotification::query()
        ->where('company_id', $ctx['company']->id)
        ->where('dedupe_key', 'dedupe-voucher-'.$voucher->id.':'.$ctx['owner']->id)
        ->count())->toBe(1);
});

test('admin template management validates syntax/tokens, increments version, previews safely, and preserves historical snapshots', function (): void {
    Queue::fake();
    $admin = phase9InternalAdmin();
    $this->actingAs($admin);

    // Executable/XSS payload is rejected
    $this->post(route('admin.communication-templates.store'), [
        'event_code' => 'bilty.created',
        'channel' => 'email',
        'language' => 'en',
        'name' => 'Unsafe template',
        'subject' => 'Bilty {{lr_number}}',
        'body' => 'Hello <?php system("id"); ?> {{lr_number}}',
    ])->assertSessionHasErrors('body');

    // Unapproved token is rejected
    $this->post(route('admin.communication-templates.store'), [
        'event_code' => 'bilty.created',
        'channel' => 'email',
        'language' => 'en',
        'name' => 'Unknown token template',
        'subject' => 'Bilty {{lr_number}}',
        'body' => 'Hello {{secret_internal_token}}',
    ])->assertSessionHasErrors('body');

    // Valid template creates version 1
    $this->post(route('admin.communication-templates.store'), [
        'event_code' => 'bilty.created',
        'channel' => 'email',
        'language' => 'hi',
        'name' => 'Bilty Hindi v1',
        'subject' => 'बिल्टी {{lr_number}} तैयार',
        'body' => '{{company_name}} से बिल्टी {{lr_number}} ({{route}}) ग्राहक {{customer_name}}।',
        'approval_status' => 'approved',
        'is_active' => true,
    ])->assertRedirect(route('admin.communication-templates.index'));

    $template = CommunicationTemplate::query()->where('name', 'Bilty Hindi v1')->firstOrFail();
    expect($template->version)->toBe(1);

    // Safe live preview renders cleanly
    $this->postJson(route('admin.communication-templates.preview'), [
        'event_code' => 'bilty.created',
        'subject' => $template->subject,
        'body' => $template->body,
        'variables' => $template->variables,
        'sample_variables' => [
            'company_name' => 'Apex Logistics',
            'lr_number' => 'LR-9001',
            'route' => 'Mumbai -> Pune',
            'customer_name' => 'Acme Ltd',
        ],
    ])->assertOk()
        ->assertJsonPath('subject', 'बिल्टी LR-9001 तैयार')
        ->assertJsonPath('body', 'Apex Logistics से बिल्टी LR-9001 (Mumbai -> Pune) ग्राहक Acme Ltd।');

    // Queue delivery using v1 snapshot
    $company = Company::factory()->create(['name' => 'Snapshot Transport']);
    CompanySubscriptionTrial::query()->create([
        'company_id' => $company->id,
        'owner_user_id' => $company->owner_user_id,
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addDays(13),
        'modules_json' => ['broker'],
    ]);
    phase9GrantConsent($company, 'party', 'party-snap-1', 'email');
    $delivery = app(CommunicationDispatchService::class)->queue(
        company: $company,
        eventCode: 'bilty.created',
        channel: CommunicationChannel::Email,
        payload: [
            'to_email' => 'buyer@example.test',
            'template_variables' => [
                'company_name' => 'Snapshot Transport',
                'lr_number' => 'LR-100',
                'route' => 'Delhi -> Jaipur',
                'customer_name' => 'Buyer Co',
            ],
        ],
        recipientSnapshot: ['subject_type' => 'party', 'subject_id' => 'party-snap-1', 'email' => 'buyer@example.test'],
        templateId: $template->id,
        dedupeKey: 'snap-test-1',
        creditMicros: 0,
    );

    // Now Admin updates template -> version increments to 2
    $this->put(route('admin.communication-templates.update', $template), [
        'name' => 'Bilty Hindi v2',
        'language' => 'hi',
        'subject' => 'नया विषय {{lr_number}}',
        'body' => 'अद्यतन संदेश {{lr_number}}',
        'approval_status' => 'approved',
        'is_active' => true,
    ])->assertRedirect(route('admin.communication-templates.index'));

    $template->refresh();
    $delivery->refresh();
    expect($template->version)->toBe(2)
        ->and($delivery->template_version)->toBe(1)
        ->and($delivery->rendered_subject)->toBe('बिल्टी LR-100 तैयार')
        ->and($delivery->rendered_body)->toContain('Snapshot Transport से बिल्टी LR-100');
});

test('owner branch communication policies and low credit alert operate cleanly across branches', function (): void {
    $ctx = brokerWorkspace();
    $secondBranch = Branch::factory()->create([
        'company_id' => $ctx['company']->id,
        'name' => 'Pune Branch',
    ]);

    loginOwnerPanelCustomer($ctx['owner']);
    $this->withoutMiddleware([EnsureEmailIsVerified::class, EnforceWebSessionPolicy::class]);

    // Save Company default: email bilty.created = auto for customer & consignee
    $this->post(route('owner.communication-settings.preferences', ['company' => $ctx['company']]), [
        'branch_scope' => null,
        'preferences' => [
            [
                'event_code' => 'bilty.created',
                'channel' => 'email',
                'enabled' => true,
                'dispatch_mode' => 'auto',
                'recipient_roles' => ['customer', 'consignee'],
            ],
        ],
    ])->assertRedirect();

    // Save Branch override for secondBranch: email bilty.created = disabled/manual
    $this->post(route('owner.communication-settings.preferences', ['company' => $ctx['company']]), [
        'branch_scope' => $secondBranch->id,
        'preferences' => [
            [
                'event_code' => 'bilty.created',
                'channel' => 'email',
                'enabled' => false,
                'dispatch_mode' => 'manual',
                'recipient_roles' => ['owner'],
            ],
        ],
    ])->assertRedirect();

    $resolver = app(CommunicationRecipientResolver::class);
    $primaryPolicy = $resolver->resolvePolicy($ctx['company'], $ctx['branch'], 'bilty.created', CommunicationChannel::Email);
    $secondPolicy = $resolver->resolvePolicy($ctx['company'], $secondBranch, 'bilty.created', CommunicationChannel::Email);

    expect($primaryPolicy['enabled'])->toBeTrue()
        ->and($primaryPolicy['dispatch_mode'])->toBe('auto')
        ->and($primaryPolicy['recipient_roles'])->toBe(['customer', 'consignee'])
        ->and($secondPolicy['enabled'])->toBeFalse()
        ->and($secondPolicy['dispatch_mode'])->toBe('manual')
        ->and($secondPolicy['recipient_roles'])->toBe(['owner']);

    expect(CompanyCommunicationPreference::query()->where('company_id', $ctx['company']->id)->count())->toBe(2);

    // Low-credit threshold triggers admin.communication.credit_low for Owner
    $credits = app(CommunicationCreditService::class);
    $credits->record($ctx['company'], CommunicationChannel::Sms, CommunicationCreditEntryType::Included, 6);
    $credits->reserve($ctx['company'], CommunicationChannel::Sms, 3, 'communication_delivery_request', (string) Str::uuid(), $ctx['owner']);
    $credits->markReservationConsumed($ctx['company'], CommunicationChannel::Sms, 'communication_delivery_request', (string) Str::uuid(), $ctx['owner']);

    expect(InAppNotification::query()
        ->where('company_id', $ctx['company']->id)
        ->where('event_code', 'admin.communication.credit_low')
        ->where('recipient_user_id', $ctx['owner']->id)
        ->exists())->toBeTrue();
});

test('document show props, confidential blocking, manual sharing, history, retry, and admin reconciliation enforce tenant isolation', function (): void {
    Queue::fake();
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    /** @var LorryReceipt $lr */
    $lr = $hire->lorryReceipt()->with('billingCustomer')->firstOrFail();

    /** @var Party $billingParty */
    $billingParty = $lr->billingCustomer()->firstOrFail();
    $billingParty->update([
        'email' => 'billing@client.test',
        'contact_number' => '9876500111',
    ]);

    phase9GrantConsent($ctx['company'], 'party', $billingParty->id, 'email');

    // Grant owner session & visit Lorry Receipt show page
    $this->withoutMiddleware([EnsureEmailIsVerified::class, EnforceWebSessionPolicy::class]);
    $this->actingAs($ctx['owner']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $showResp = $this->get(route('branch.lorry-receipts.show', $lr));
    $showResp->assertOk();
    $pageProps = $showResp->viewData('page')['props'] ?? [];
    expect($pageProps['communication']['can_share'] ?? null)->toBeTrue()
        ->and($pageProps['communication']['document_label'] ?? null)->toBe('Bilty '.$lr->lr_number)
        ->and(collect($pageProps['communication']['eligible_recipients'] ?? [])->pluck('email'))->toContain('billing@client.test');

    // Confidential documents cannot be externally shared
    $this->post(route('branch.communications.share'), [
        'event_code' => 'document.manual_share',
        'channel' => 'email',
        'subject_type' => 'accounting_voucher',
        'subject_id' => (string) Str::uuid(),
        'to_email' => 'someone@example.test',
        'message_preview' => 'Secret ledger',
        'document_label' => 'Accounting Voucher AV-1',
        'dedupe_key' => 'conf-block-1',
    ])->assertSessionHasErrors('subject_type');

    $this->post(route('branch.communications.share'), [
        'event_code' => 'document.manual_share',
        'channel' => 'email',
        'subject_type' => 'driver_settlement',
        'subject_id' => (string) Str::uuid(),
        'to_email' => 'someone@example.test',
        'message_preview' => 'Secret driver settlement',
        'document_label' => 'Driver Settlement DS-1',
        'dedupe_key' => 'conf-block-2',
    ])->assertSessionHasErrors('subject_type');

    // Sharing without prepaid email credits is cleanly rejected
    $this->post(route('branch.communications.share'), [
        'event_code' => 'bilty.created',
        'channel' => 'email',
        'language' => 'en',
        'subject_type' => 'lorry_receipt',
        'subject_id' => $lr->id,
        'consent_subject_type' => 'party',
        'consent_subject_id' => $billingParty->id,
        'recipient_role' => 'customer',
        'recipient_name' => $billingParty->name,
        'to_email' => 'billing@client.test',
        'message_preview' => 'Attached Bilty copy.',
        'document_label' => 'Bilty '.$lr->lr_number,
        'dedupe_key' => 'share-lr-no-credits-'.$lr->id,
    ])->assertSessionHasErrors('channel');

    // Grant prepaid email credits, then valid Bilty sharing queues delivery & appears in per-document history
    app(CommunicationCreditService::class)->record(
        $ctx['company'],
        CommunicationChannel::Email,
        CommunicationCreditEntryType::Included,
        100,
    );

    $this->post(route('branch.communications.share'), [
        'event_code' => 'bilty.created',
        'channel' => 'email',
        'language' => 'en',
        'subject_type' => 'lorry_receipt',
        'subject_id' => $lr->id,
        'consent_subject_type' => 'party',
        'consent_subject_id' => $billingParty->id,
        'recipient_role' => 'customer',
        'recipient_name' => $billingParty->name,
        'to_email' => 'billing@client.test',
        'message_preview' => 'Attached Bilty copy.',
        'document_label' => 'Bilty '.$lr->lr_number,
        'dedupe_key' => 'share-lr-'.$lr->id,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $delivery = CommunicationDeliveryRequest::query()
        ->where('company_id', $ctx['company']->id)
        ->where('subject_type', 'lorry_receipt')
        ->where('subject_id', $lr->id)
        ->firstOrFail();

    // Mark delivery failed and verify retry eligibility + cross-tenant isolation
    $delivery->update([
        'status' => CommunicationDeliveryStatus::Failed->value,
        'last_error_message' => 'SMTP temporary failure',
    ]);

    $otherOwner = User::factory()->customer()->create(['email_verified_at' => now()]);
    $otherCompany = Company::factory()->create(['owner_user_id' => $otherOwner->id]);

    $this->actingAs($otherOwner);
    $this->post(route('owner.communication-settings.deliveries.retry', [
        'company' => $ctx['company'],
        'deliveryRequest' => $delivery,
    ]))->assertForbidden();

    // Legitimate Owner retries failed delivery -> queued again
    $this->actingAs($ctx['owner']);
    $this->post(route('owner.communication-settings.deliveries.retry', [
        'company' => $ctx['company'],
        'deliveryRequest' => $delivery,
    ]))->assertRedirect();

    $delivery->refresh();
    expect($delivery->status)->toBe(CommunicationDeliveryStatus::Queued->value);

    // Internal Admin can view delivery usage dashboard and reconcile ambiguous entries
    $delivery->update([
        'status' => CommunicationDeliveryStatus::ReconciliationRequired->value,
        'last_error_message' => 'Timeout awaiting provider response',
    ]);

    $admin = phase9InternalAdmin();
    $this->actingAs($admin);
    $this->get(route('admin.communication-deliveries.index'))->assertOk();
    $this->post(route('admin.communication-deliveries.reconcile', $delivery), [
        'resolution' => 'delivered',
        'remark' => 'Verified delivered in provider dashboard',
    ])->assertRedirect(route('admin.communication-deliveries.index'));

    $delivery->refresh();
    expect($delivery->status)->toBe(CommunicationDeliveryStatus::Delivered->value);
});

test('enquiry show page exposes communication summary with party and external contacts', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $this->actingAs($ctx['owner']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $enquiry = Enquiry::factory()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'enquiry_number' => 'ENQ-9001',
        'external_customer_name' => 'Walk-in Shipper',
        'external_customer_email' => 'walkin@shipper.test',
        'external_customer_phone' => '9876511223',
        'created_by_user_id' => $ctx['owner']->id,
    ]);

    $response = $this->get(route('branch.enquiries.show', $enquiry));
    $response->assertOk();
    $props = $response->viewData('page')['props'] ?? [];
    expect($props['communication']['can_share'] ?? null)->toBeTrue()
        ->and(collect($props['communication']['eligible_recipients'] ?? [])->pluck('email'))
        ->toContain('walkin@shipper.test');
});

test('lorry hire show page exposes communication summary with hire number and transporter recipient', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);

    $this->actingAs($ctx['owner']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $response = $this->get(route('branch.broker.lorry-hires.show', $hire));
    $response->assertOk();
    $props = $response->viewData('page')['props'] ?? [];
    expect($props['communication']['document_label'] ?? null)->toBe('Lorry Hire '.$hire->hire_number)
        ->and($props['communication']['can_share'] ?? null)->toBeTrue();
});

test('creating an enquiry quotation dispatches operational notification using branch context without throwing', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $enquiry = Enquiry::factory()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'enquiry_number' => 'ENQ-9002',
        'created_by_user_id' => $ctx['owner']->id,
    ]);

    $transporter = Party::factory()->create([
        'company_id' => $ctx['company']->id,
        'name' => 'Quotation Transporter',
    ]);
    PartyRole::query()->create([
        'company_id' => $ctx['company']->id,
        'party_id' => $transporter->id,
        'role' => PartyRoleType::Transporter->value,
    ]);

    $quotation = app(EnquiryQuotationService::class)->create(
        $ctx['company'],
        $ctx['branch'],
        $enquiry,
        $ctx['owner'],
        [
            'transporter_party_id' => $transporter->id,
            'quoted_freight' => 14500,
        ],
    );

    expect($quotation->id)->not->toBeEmpty()
        ->and(InAppNotification::query()
            ->where('company_id', $ctx['company']->id)
            ->where('event_code', 'enquiry.quotation_generated')
            ->exists())->toBeTrue();
});
