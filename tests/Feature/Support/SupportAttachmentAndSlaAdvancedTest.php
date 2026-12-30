<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/PlatformSupportTicketHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

use App\Domains\Auth\WebSessionService;
use App\Domains\Support\Enums\SupportSlaEventType;
use App\Domains\Support\Enums\SupportTicketPriority;
use App\Domains\Support\Enums\SupportTicketSource;
use App\Domains\Support\Enums\SupportTicketStatus;
use App\Domains\Support\SupportAttachmentService;
use App\Domains\Support\SupportSlaBreachService;
use App\Domains\Support\SupportTicketService;
use App\Models\CustomerWebSession;
use App\Models\Support\SupportSetting;
use App\Models\Support\SupportSlaRule;
use App\Models\Support\SupportTicket;
use App\Models\Support\SupportTicketAttachment;
use App\Models\Support\SupportTicketSlaEvent;
use App\Support\Outbox\OutboxMessage;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    TenantContextHolder::clear();
    platformSupportTestBootstrap();
    $this->withoutMiddleware(ValidateCsrfToken::class);
    Cache::flush();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

function supportAdvancedEnableSla(int $firstMinutes = 60, int $resolutionMinutes = 240): SupportSlaRule
{
    $rule = SupportSlaRule::query()->create([
        'name' => 'Advanced SLA',
        'priority' => SupportTicketPriority::Normal->value,
        'first_response_minutes' => $firstMinutes,
        'resolution_minutes' => $resolutionMinutes,
        'is_active' => true,
    ]);

    SupportSetting::query()->firstOrFail()->forceFill(['sla_enabled' => true])->save();

    return $rule;
}

function supportAdvancedCreateTicket(array $ctx, array $uploads = []): SupportTicket
{
    test()->actingAs($ctx['owner']);

    return app(SupportTicketService::class)->createCustomerTicket(
        $ctx['owner'],
        $ctx['company'],
        $ctx['branch'],
        SupportTicketSource::Branch,
        [
            'category_id' => platformSupportCategory()->id,
            'subject' => 'Attachment and SLA ticket',
            'description' => 'Please review the attached evidence.',
            'priority' => SupportTicketPriority::Normal->value,
        ],
        $uploads,
    );
}

test('customer ticket create stores authorized attachments and serves downloads', function (): void {
    $ctx = platformSupportIsolatedCompany();
    $file = UploadedFile::fake()->create('invoice.pdf', 120, 'application/pdf');

    $ticket = supportAdvancedCreateTicket($ctx, [$file]);
    $attachment = SupportTicketAttachment::query()->where('ticket_id', $ticket->id)->firstOrFail();
    expect($attachment->original_name)->toBe('invoice.pdf')
        ->and($attachment->storedFile?->isDownloadable())->toBeTrue();

    $stream = app(SupportAttachmentService::class)->downloadForCustomer(
        $ctx['owner'],
        $ctx['company'],
        $ctx['branch'],
        $attachment,
    );
    expect($stream->getStatusCode())->toBe(200);

    $manager = platformSupportInternalManager();
    $this->actingAs($manager)
        ->get(route('admin.support.attachments.download', $attachment))
        ->assertOk();
});

test('owner http create accepts multipart attachments', function (): void {
    $ctx = platformSupportIsolatedCompany();
    $this->actingAs($ctx['owner']);

    $file = UploadedFile::fake()->create('proof.pdf', 64, 'application/pdf');

    $this->post(route('owner.support.tickets.store'), [
        'customer_company' => $ctx['company']->id,
        'category_id' => platformSupportCategory()->id,
        'subject' => 'Owner http attachment ticket',
        'description' => 'Includes proof PDF via HTTP.',
        'priority' => 'normal',
        'attachments' => [$file],
    ])->assertRedirect();

    $ticket = SupportTicket::query()->where('subject', 'Owner http attachment ticket')->firstOrFail();
    expect(SupportTicketAttachment::query()->where('ticket_id', $ticket->id)->count())->toBe(1);

    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $ctx['owner']->id)->delete();
    $this->actingAs($ctx['owner']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    $this->get(route('owner.support.tickets.show', $ticket))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('messages.0.attachments', 1));
});

test('customer cannot download private internal-note attachments', function (): void {
    $ctx = platformSupportIsolatedCompany();
    $manager = platformSupportInternalManager();
    $ticket = supportAdvancedCreateTicket($ctx);

    $noteFile = UploadedFile::fake()->image('internal-note.png', 40, 40);
    $this->actingAs($manager);
    $message = app(SupportTicketService::class)->addInternalNote(
        $manager,
        $ticket,
        'Private triage with screenshot',
        null,
        [$noteFile],
    );

    $attachment = SupportTicketAttachment::query()
        ->where('message_id', $message->id)
        ->firstOrFail();

    $this->actingAs($ctx['owner']);
    $this->get(route('owner.support.attachments.download', $attachment))
        ->assertNotFound();

    rbacHttpAs($ctx['owner'], ['company' => $ctx['company'], 'branch' => $ctx['branch']]);
    $this->get(route('branch.support.tickets.show', $ticket))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('messages')
            ->where('messages', fn ($messages): bool => collect($messages)
                ->pluck('body')
                ->doesntContain('Private triage with screenshot')));
});

test('internal can download customer-visible and private note attachments', function (): void {
    $ctx = platformSupportIsolatedCompany();
    $manager = platformSupportInternalManager();
    $customerFile = UploadedFile::fake()->create('customer.pdf', 80, 'application/pdf');
    $ticket = supportAdvancedCreateTicket($ctx, [$customerFile]);
    $customerAttachment = SupportTicketAttachment::query()->where('ticket_id', $ticket->id)->firstOrFail();

    $this->actingAs($manager);
    $note = app(SupportTicketService::class)->addInternalNote(
        $manager,
        $ticket,
        'Internal with file',
        null,
        [UploadedFile::fake()->image('note.jpg', 20, 20)],
    );
    $internalAttachment = SupportTicketAttachment::query()->where('message_id', $note->id)->firstOrFail();

    $this->get(route('admin.support.attachments.download', $customerAttachment))->assertOk();
    $this->get(route('admin.support.attachments.download', $internalAttachment))->assertOk();
});

test('attachment validation rejects oversized uploads', function (): void {
    $ctx = platformSupportIsolatedCompany();
    $this->actingAs($ctx['owner']);

    $tooLarge = UploadedFile::fake()->create('huge.pdf', 3000, 'application/pdf');

    $this->post(route('owner.support.tickets.store'), [
        'customer_company' => $ctx['company']->id,
        'category_id' => platformSupportCategory()->id,
        'subject' => 'Too large',
        'description' => 'Should fail validation',
        'priority' => 'normal',
        'attachments' => [$tooLarge],
    ])->assertSessionHasErrors('attachments.0');
});

test('short waiting-for-customer pause stores integer waiting seconds', function (): void {
    supportAdvancedEnableSla(30, 120);
    $ctx = platformSupportIsolatedCompany();
    $manager = platformSupportInternalManager();
    $ticket = supportAdvancedCreateTicket($ctx);

    Carbon::setTestNow($ticket->created_at?->copy()->addMinutes(5) ?? now());
    app(SupportTicketService::class)->transition(
        $manager,
        $ticket,
        SupportTicketStatus::WaitingForCustomer,
    );

    // Sub-second pause windows previously produced fractional seconds (Carbon 3)
    // that PostgreSQL rejected for the integer sla_waiting_seconds column.
    Carbon::setTestNow(now()->addMilliseconds(2218));
    app(SupportTicketService::class)->transition(
        $manager,
        $ticket->fresh(),
        SupportTicketStatus::Resolved,
        'Documented workaround for the customer',
    );

    $resolved = $ticket->fresh();
    expect($resolved->status)->toBe(SupportTicketStatus::Resolved)
        ->and($resolved->sla_paused_at)->toBeNull()
        ->and($resolved->sla_waiting_seconds)->toBeInt()
        ->and($resolved->sla_waiting_seconds)->toBeGreaterThanOrEqual(2)
        ->and($resolved->sla_waiting_seconds)->toBeLessThanOrEqual(3);
});

test('waiting for customer pauses sla and resume extends deadlines once', function (): void {
    supportAdvancedEnableSla(30, 120);
    $ctx = platformSupportIsolatedCompany();
    $manager = platformSupportInternalManager();
    $ticket = supportAdvancedCreateTicket($ctx);

    $originalResolution = $ticket->resolution_due_at?->copy();
    expect($originalResolution)->not->toBeNull();

    Carbon::setTestNow($ticket->created_at?->copy()->addMinutes(10) ?? now());

    app(SupportTicketService::class)->transition(
        $manager,
        $ticket,
        SupportTicketStatus::WaitingForCustomer,
    );

    $paused = $ticket->fresh();
    expect($paused->status)->toBe(SupportTicketStatus::WaitingForCustomer)
        ->and($paused->sla_paused_at)->not->toBeNull();

    SupportTicketSlaEvent::query()
        ->where('ticket_id', $paused->id)
        ->where('event_type', SupportSlaEventType::Paused)
        ->firstOrFail();

    Carbon::setTestNow(now()->addMinutes(20));

    app(SupportTicketService::class)->replyCustomer(
        $ctx['owner'],
        $ctx['company'],
        $ctx['branch'],
        $paused,
        'Customer replied with details',
    );

    $resumed = $ticket->fresh();
    expect($resumed->status)->toBe(SupportTicketStatus::InProgress)
        ->and($resumed->sla_paused_at)->toBeNull()
        ->and($resumed->sla_waiting_seconds)->toBeGreaterThanOrEqual(20 * 60 - 1)
        ->and($resumed->resolution_due_at?->greaterThan($originalResolution))->toBeTrue();

    $extensions = SupportTicketSlaEvent::query()
        ->where('ticket_id', $resumed->id)
        ->where('event_type', SupportSlaEventType::DeadlineExtended)
        ->count();
    expect($extensions)->toBe(1);

    $dueAfterFirst = $resumed->resolution_due_at?->copy();
    Carbon::setTestNow(now()->addMinutes(5));
    app(SupportTicketService::class)->transition(
        $manager,
        $resumed,
        SupportTicketStatus::WaitingForCustomer,
    );
    Carbon::setTestNow(now()->addMinutes(15));
    app(SupportTicketService::class)->replyCustomer(
        $ctx['owner'],
        $ctx['company'],
        $ctx['branch'],
        $ticket->fresh(),
        'Second customer reply',
    );

    $again = $ticket->fresh();
    expect(SupportTicketSlaEvent::query()
        ->where('ticket_id', $again->id)
        ->where('event_type', SupportSlaEventType::DeadlineExtended)
        ->count())->toBe(2)
        ->and($again->resolution_due_at?->greaterThan($dueAfterFirst))->toBeTrue();

    Carbon::setTestNow();
});

test('sla breach scheduler notifies approaching overdue and escalates idempotently', function (): void {
    supportAdvancedEnableSla(30, 60);
    $ctx = platformSupportIsolatedCompany();
    $ticket = supportAdvancedCreateTicket($ctx);

    $ticket->forceFill([
        'first_response_due_at' => now()->addMinutes(30),
        'resolution_due_at' => now()->addMinutes(60),
        'assigned_to_user_id' => platformSupportInternalManager()->id,
    ])->save();

    Carbon::setTestNow(now()->addMinutes(1));
    $approachingNow = now()->addMinutes(25);
    Carbon::setTestNow($approachingNow);

    $first = app(SupportSlaBreachService::class)->run($approachingNow);
    expect($first['approaching'])->toBe(1)
        ->and($first['skipped'])->toBeFalse();

    $second = app(SupportSlaBreachService::class)->run($approachingNow);
    expect($second['approaching'])->toBe(0);

    expect(OutboxMessage::query()->where('event_type', 'support.ticket.sla_approaching')->count())->toBe(1);

    Carbon::setTestNow($ticket->fresh()->first_response_due_at->copy()->addMinute());
    $overdue = app(SupportSlaBreachService::class)->run(now());
    expect($overdue['first_response_overdue'])->toBe(1)
        ->and($overdue['escalated'])->toBe(1);

    $repeat = app(SupportSlaBreachService::class)->run(now());
    expect($repeat['first_response_overdue'])->toBe(0)
        ->and($repeat['escalated'])->toBe(0);

    expect($ticket->fresh()->escalated_at)->not->toBeNull()
        ->and(OutboxMessage::query()->where('event_type', 'support.ticket.sla_first_response_overdue')->count())->toBe(1)
        ->and(OutboxMessage::query()->where('event_type', 'support.ticket.sla_escalated')->count())->toBe(1);

    Carbon::setTestNow();
});

test('sla breach scheduler excludes resolved tickets and respects overlap lock', function (): void {
    supportAdvancedEnableSla(10, 20);
    $ctx = platformSupportIsolatedCompany();
    $manager = platformSupportInternalManager();
    $ticket = supportAdvancedCreateTicket($ctx);

    $ticket->forceFill([
        'first_response_due_at' => now()->subMinutes(5),
        'resolution_due_at' => now()->subMinutes(1),
    ])->save();

    app(SupportTicketService::class)->transition(
        $manager,
        $ticket,
        SupportTicketStatus::InProgress,
    );
    app(SupportTicketService::class)->resolve($manager, $ticket->fresh(), 'Resolved before breach scan');

    $result = app(SupportSlaBreachService::class)->run(now());
    expect($result['first_response_overdue'])->toBe(0)
        ->and($result['resolution_overdue'])->toBe(0);

    $lock = Cache::lock('support:sla-breach-check', 30);
    expect($lock->get())->toBeTrue();
    $skipped = app(SupportSlaBreachService::class)->run(now());
    expect($skipped['skipped'])->toBeTrue();
    $lock->release();
});

test('support:check-sla artisan command runs successfully', function (): void {
    $this->artisan('support:check-sla')
        ->assertSuccessful();
});
