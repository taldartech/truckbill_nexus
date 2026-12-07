<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';
require_once __DIR__.'/../../Support/PlatformSupportTicketHelpers.php';

use App\Domains\Support\Enums\SupportMessageVisibility;
use App\Domains\Support\Enums\SupportTicketSource;
use App\Domains\Support\Enums\SupportTicketStatus;
use App\Domains\Support\Exceptions\SupportDomainException;
use App\Domains\Support\SupportTicketService;
use App\Models\Support\SupportTicketMessage;
use App\Models\Support\SupportTicketResolutionEvent;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Support\Facades\DB;

uses()->group('concurrency');

beforeEach(function (): void {
    TenantContextHolder::clear();
    platformSupportTestBootstrap();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('concurrent transitions reject stale illegal status moves under row lock', function (): void {
    $ctx = platformSupportIsolatedCompany();
    $manager = platformSupportInternalManager();
    $service = app(SupportTicketService::class);

    $ticket = $service->createCustomerTicket(
        $ctx['owner'],
        $ctx['company'],
        $ctx['branch'],
        SupportTicketSource::Branch,
        [
            'category_id' => platformSupportCategory()->id,
            'subject' => 'Concurrency transition ticket',
            'description' => 'Initial body',
            'priority' => 'normal',
        ],
    );

    DB::transaction(function () use ($service, $manager, $ticket): void {
        $service->transition($manager, $ticket, SupportTicketStatus::InProgress);

        expect(fn () => $service->transition($manager, $ticket, SupportTicketStatus::Open))
            ->toThrow(SupportDomainException::class);
    });

    expect($ticket->fresh()->status)->toBe(SupportTicketStatus::InProgress);
});

test('duplicate customer reply with the same idempotency key returns one message', function (): void {
    $ctx = platformSupportIsolatedCompany();
    $service = app(SupportTicketService::class);

    $ticket = $service->createCustomerTicket(
        $ctx['owner'],
        $ctx['company'],
        $ctx['branch'],
        SupportTicketSource::Branch,
        [
            'category_id' => platformSupportCategory()->id,
            'subject' => 'Idempotent customer reply',
            'description' => 'Body',
            'priority' => 'normal',
        ],
    );

    $key = 'customer-reply-'.uniqid('', true);
    $first = $service->replyCustomer($ctx['owner'], $ctx['company'], $ctx['branch'], $ticket, 'Follow-up', $key);
    $second = $service->replyCustomer($ctx['owner'], $ctx['company'], $ctx['branch'], $ticket->fresh(), 'Follow-up', $key);

    expect($second->id)->toBe($first->id)
        ->and(SupportTicketMessage::query()->where('ticket_id', $ticket->id)->where('idempotency_key', $key)->count())->toBe(1);
});

test('duplicate internal reply with the same idempotency key returns one message', function (): void {
    $ctx = platformSupportIsolatedCompany();
    $manager = platformSupportInternalManager();
    $service = app(SupportTicketService::class);

    $ticket = $service->createCustomerTicket(
        $ctx['owner'],
        $ctx['company'],
        $ctx['branch'],
        SupportTicketSource::Branch,
        [
            'category_id' => platformSupportCategory()->id,
            'subject' => 'Idempotent internal reply',
            'description' => 'Body',
            'priority' => 'normal',
        ],
    );

    $key = 'internal-reply-'.uniqid('', true);
    $first = $service->replyInternal($manager, $ticket, 'We are investigating', true, $key);
    $second = $service->replyInternal($manager, $ticket->fresh(), 'We are investigating', true, $key);

    expect($second->id)->toBe($first->id)
        ->and(SupportTicketMessage::query()->where('ticket_id', $ticket->id)->where('idempotency_key', $key)->count())->toBe(1);
});

test('resolving requires a meaningful summary and preserves history after reopen', function (): void {
    $ctx = platformSupportIsolatedCompany();
    $manager = platformSupportInternalManager();
    $service = app(SupportTicketService::class);

    $ticket = $service->createCustomerTicket(
        $ctx['owner'],
        $ctx['company'],
        $ctx['branch'],
        SupportTicketSource::Branch,
        [
            'category_id' => platformSupportCategory()->id,
            'subject' => 'Resolution history ticket',
            'description' => 'Body',
            'priority' => 'normal',
        ],
    );

    expect(fn () => $service->resolve($manager, $ticket, ''))
        ->toThrow(SupportDomainException::class, 'resolution summary');

    expect(fn () => $service->resolve($manager, $ticket, 'ab'))
        ->toThrow(SupportDomainException::class, 'at least 3 characters');

    $resolved = $service->resolve($manager, $ticket->fresh(), 'Reset cache and retest login');
    expect($resolved->resolution_summary)->toBe('Reset cache and retest login')
        ->and($resolved->resolved_by_user_id)->toBe($manager->id)
        ->and($resolved->resolved_at)->not->toBeNull();

    expect(
        SupportTicketMessage::query()
            ->where('ticket_id', $ticket->id)
            ->where('visibility', SupportMessageVisibility::Customer)
            ->where('body', 'Reset cache and retest login')
            ->exists(),
    )->toBeTrue();

    $eventId = SupportTicketResolutionEvent::query()->where('ticket_id', $ticket->id)->value('id');
    expect($eventId)->not->toBeNull();

    $reopened = $service->reopen($manager, $resolved->fresh(), 'Customer still blocked');
    expect($reopened->status)->toBe(SupportTicketStatus::Reopened)
        ->and($reopened->resolution_summary)->toBeNull()
        ->and(SupportTicketResolutionEvent::query()->whereKey($eventId)->value('reopened_at'))->not->toBeNull()
        ->and(SupportTicketResolutionEvent::query()->where('ticket_id', $ticket->id)->count())->toBe(1);
});

test('reply activity timestamps and per-side unread markers update correctly', function (): void {
    $ctx = platformSupportIsolatedCompany();
    $manager = platformSupportInternalManager();
    $service = app(SupportTicketService::class);

    $ticket = $service->createCustomerTicket(
        $ctx['owner'],
        $ctx['company'],
        $ctx['branch'],
        SupportTicketSource::Branch,
        [
            'category_id' => platformSupportCategory()->id,
            'subject' => 'Activity timestamps',
            'description' => 'Body',
            'priority' => 'normal',
        ],
    );

    expect($ticket->fresh()->last_activity_at)->not->toBeNull();

    $afterCustomer = $service->replyCustomer(
        $ctx['owner'],
        $ctx['company'],
        $ctx['branch'],
        $ticket->fresh(),
        'Any update?',
        'activity-customer-key',
    );

    $ticket = $ticket->fresh();
    expect($ticket->last_customer_reply_at)->not->toBeNull()
        ->and($ticket->internal_unread_since)->not->toBeNull()
        ->and($ticket->customer_unread_since)->toBeNull();

    $service->replyInternal($manager, $ticket, 'Yes — patch rolling out', true, 'activity-support-key');

    $ticket = $ticket->fresh();
    expect($ticket->last_support_reply_at)->not->toBeNull()
        ->and($ticket->customer_unread_since)->not->toBeNull()
        ->and($ticket->internal_unread_since)->not->toBeNull();

    $service->markCustomerRead($ticket);
    $service->markInternalRead($ticket->fresh());

    expect($ticket->fresh()->customer_unread_since)->toBeNull()
        ->and($ticket->fresh()->internal_unread_since)->toBeNull();

    expect($afterCustomer->id)->not->toBeNull();
});
