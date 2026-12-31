<?php

declare(strict_types=1);

namespace App\Domains\Support;

use App\Domains\Crm\CrmSupportTicketCategoryMapper;
use App\Domains\Crm\CrmSupportTicketPresenter;
use App\Domains\Crm\CrmSupportTicketStatusMapper;
use App\Domains\Crm\Enums\SupportTicketStatus as CrmSupportTicketStatus;
use App\Domains\Crm\LeadAccess;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Support\Enums\SupportMessageVisibility;
use App\Domains\Support\Enums\SupportTicketPriority;
use App\Domains\Support\Enums\SupportTicketSource;
use App\Domains\Support\Enums\SupportTicketStatus;
use App\Domains\Support\Exceptions\SupportDomainException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Crm\Lead;
use App\Models\Support\SupportCategory;
use App\Models\Support\SupportTicket;
use App\Models\Support\SupportTicketAssignmentEvent;
use App\Models\Support\SupportTicketMessage;
use App\Models\Support\SupportTicketResolutionEvent;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class SupportTicketService
{
    public function __construct(
        private readonly SupportTicketNumberingService $numbering = new SupportTicketNumberingService,
        private readonly SupportTicketAccess $access = new SupportTicketAccess,
        private readonly SupportSlaService $sla = new SupportSlaService,
        private readonly SupportAttachmentService $attachments = new SupportAttachmentService,
        private readonly SupportNotificationDispatcher $notifications = new SupportNotificationDispatcher,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $auditWriter = new AuditWriter,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly LeadAccess $leadAccess = new LeadAccess,
    ) {}

    /**
     * @param  array{
     *     category_id: string,
     *     subject: string,
     *     description: string,
     *     priority?: string|SupportTicketPriority,
     *     idempotency_key?: string|null
     * }  $attributes
     * @param  list<UploadedFile>  $uploads
     */
    public function createCustomerTicket(
        User $actor,
        Company $company,
        ?Branch $branch,
        SupportTicketSource $source,
        array $attributes,
        array $uploads = [],
    ): SupportTicket {
        $this->access->assertCustomerCanCreate($actor, $company, $branch);

        if ($branch !== null && $branch->company_id !== $company->id) {
            throw new SupportDomainException('Branch does not belong to company.');
        }

        $priority = $this->normalizePriority($attributes['priority'] ?? SupportTicketPriority::Normal);
        $category = SupportCategory::query()->whereKey($attributes['category_id'])->where('is_active', true)->first();
        if ($category === null) {
            throw new SupportDomainException('Support category is invalid or inactive.');
        }

        return $this->withCompanyTenant($company, $branch, function () use ($actor, $company, $branch, $source, $attributes, $priority, $category, $uploads): SupportTicket {
            return $this->auditedTransaction->run(function () use ($actor, $company, $branch, $source, $attributes, $priority, $category, $uploads): SupportTicket {
                $idempotencyKey = isset($attributes['idempotency_key']) ? trim((string) $attributes['idempotency_key']) : null;
                if ($idempotencyKey !== null && $idempotencyKey !== '') {
                    $existingMessage = SupportTicketMessage::query()
                        ->where('idempotency_key', $idempotencyKey)
                        ->whereHas('ticket', fn (Builder $q) => $q->where('company_id', $company->id))
                        ->with('ticket')
                        ->first();
                    if ($existingMessage !== null) {
                        return $existingMessage->ticket;
                    }
                }

                $sla = $this->sla->dueDatesFor($priority);
                $ticketNumber = $this->numbering->allocateNext();

                $ticket = SupportTicket::query()->create([
                    'ticket_number' => $ticketNumber,
                    'company_id' => $company->id,
                    'branch_id' => $branch?->id,
                    'category_id' => $category->id,
                    'subject' => trim((string) $attributes['subject']),
                    'description' => trim((string) $attributes['description']),
                    'status' => SupportTicketStatus::Open,
                    'priority' => $priority,
                    'source' => $source,
                    'requester_user_id' => $actor->id,
                    'assigned_to_user_id' => null,
                    'created_by_user_id' => $actor->id,
                    'sla_rule_id' => $sla['sla_rule_id'],
                    'first_response_due_at' => $sla['first_response_due_at'],
                    'resolution_due_at' => $sla['resolution_due_at'],
                ]);

                try {
                    $message = SupportTicketMessage::query()->create([
                        'ticket_id' => $ticket->id,
                        'author_user_id' => $actor->id,
                        'body' => $ticket->description,
                        'visibility' => SupportMessageVisibility::Customer,
                        'idempotency_key' => $idempotencyKey,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    if ($idempotencyKey !== null) {
                        $existingMessage = SupportTicketMessage::query()
                            ->where('idempotency_key', $idempotencyKey)
                            ->where('ticket_id', $ticket->id)
                            ->with('ticket')
                            ->first();
                        if ($existingMessage !== null) {
                            return $existingMessage->ticket;
                        }
                    }

                    throw new SupportDomainException('Duplicate support ticket request.');
                }

                $this->attachments->attachToMessage($ticket, $message, $actor, $uploads);

                $now = now();
                $ticket->forceFill(array_merge(
                    $this->activityUpdatesForCustomerReply($now),
                    ['last_customer_reply_at' => $now],
                ))->save();

                $this->auditWriter->write(
                    AuditAction::Created,
                    SupportTicket::class,
                    $ticket->id,
                    remark: 'Platform support ticket created',
                    before: null,
                    after: ['id' => $ticket->id, 'ticket_number' => $ticket->ticket_number],
                );

                $fresh = $ticket->refresh();
                $this->deferAfterCommit(fn () => $this->notifications->ticketCreated($fresh, $actor));

                return $fresh;
            });
        });
    }

    /**
     * Internal Team creates a ticket on behalf of a customer (source attribution remains Internal).
     *
     * @param  array{
     *     category_id: string,
     *     subject: string,
     *     description: string,
     *     priority?: string|SupportTicketPriority,
     *     requester_user_id?: int|null
     * }  $attributes
     * @param  list<UploadedFile>  $uploads
     */
    public function createInternalTicket(
        User $actor,
        Company $company,
        ?Branch $branch,
        array $attributes,
        array $uploads = [],
    ): SupportTicket {
        $this->access->assertInternalCanManage($actor);

        if ($branch !== null && $branch->company_id !== $company->id) {
            throw new SupportDomainException('Branch does not belong to company.');
        }

        $priority = $this->normalizePriority($attributes['priority'] ?? SupportTicketPriority::Normal);
        $category = SupportCategory::query()->whereKey($attributes['category_id'])->where('is_active', true)->first();
        if ($category === null) {
            throw new SupportDomainException('Support category is invalid or inactive.');
        }

        $requesterId = isset($attributes['requester_user_id']) ? (int) $attributes['requester_user_id'] : (int) $company->owner_user_id;
        $requester = User::query()->whereKey($requesterId)->first();
        if ($requester === null || ! $requester->isActive()) {
            throw new SupportDomainException('Requester must be an active customer user.');
        }

        return $this->withCompanyTenant($company, $branch, function () use ($actor, $company, $branch, $attributes, $priority, $category, $requester, $uploads): SupportTicket {
            return $this->auditedTransaction->run(function () use ($actor, $company, $branch, $attributes, $priority, $category, $requester, $uploads): SupportTicket {
                $sla = $this->sla->dueDatesFor($priority);
                $ticket = SupportTicket::query()->create([
                    'ticket_number' => $this->numbering->allocateNext(),
                    'company_id' => $company->id,
                    'branch_id' => $branch?->id,
                    'category_id' => $category->id,
                    'subject' => trim((string) $attributes['subject']),
                    'description' => trim((string) $attributes['description']),
                    'status' => SupportTicketStatus::Open,
                    'priority' => $priority,
                    'source' => SupportTicketSource::Internal,
                    'requester_user_id' => $requester->id,
                    'assigned_to_user_id' => null,
                    'created_by_user_id' => $actor->id,
                    'sla_rule_id' => $sla['sla_rule_id'],
                    'first_response_due_at' => $sla['first_response_due_at'],
                    'resolution_due_at' => $sla['resolution_due_at'],
                ]);

                $message = SupportTicketMessage::query()->create([
                    'ticket_id' => $ticket->id,
                    'author_user_id' => $actor->id,
                    'body' => $ticket->description,
                    'visibility' => SupportMessageVisibility::Customer,
                    'idempotency_key' => null,
                ]);

                $this->attachments->attachToMessage($ticket, $message, $actor, $uploads);

                $this->auditWriter->write(
                    AuditAction::Created,
                    SupportTicket::class,
                    $ticket->id,
                    remark: 'Platform support ticket created by Internal Team on behalf of customer',
                    before: null,
                    after: [
                        'id' => $ticket->id,
                        'ticket_number' => $ticket->ticket_number,
                        'source' => SupportTicketSource::Internal->value,
                        'created_by_user_id' => $actor->id,
                        'requester_user_id' => $requester->id,
                    ],
                );

                $now = now();
                $ticket->forceFill($this->activityUpdatesForSupportCustomerReply($now))->save();

                $fresh = $ticket->refresh();
                $this->deferAfterCommit(fn () => $this->notifications->ticketCreated($fresh, $actor));

                return $fresh;
            });
        });
    }

    /**
     * @param  list<UploadedFile>  $uploads
     */
    public function replyCustomer(
        User $actor,
        Company $company,
        ?Branch $branch,
        SupportTicket $ticket,
        string $body,
        ?string $idempotencyKey = null,
        array $uploads = [],
    ): SupportTicketMessage {
        $this->access->assertCustomerCanReply($actor, $company, $branch, $ticket);
        $body = trim($body);
        if ($body === '') {
            throw new SupportDomainException('Reply body is required.');
        }

        return $this->withCompanyTenant($company, $branch, function () use ($actor, $ticket, $body, $idempotencyKey, $uploads): SupportTicketMessage {
            return $this->auditedTransaction->run(function () use ($actor, $ticket, $body, $idempotencyKey, $uploads): SupportTicketMessage {
                $locked = $this->lockTicket($ticket);
                $normalizedKey = $this->normalizeIdempotencyKey($idempotencyKey);

                $existing = $this->findIdempotentMessage($locked->id, $normalizedKey, $actor->id);
                if ($existing !== null) {
                    return $existing;
                }

                try {
                    $message = SupportTicketMessage::query()->create([
                        'ticket_id' => $locked->id,
                        'author_user_id' => $actor->id,
                        'body' => $body,
                        'visibility' => SupportMessageVisibility::Customer,
                        'idempotency_key' => $normalizedKey,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    $existing = $this->findIdempotentMessage($locked->id, $normalizedKey, $actor->id);
                    if ($existing !== null) {
                        return $existing;
                    }

                    throw new SupportDomainException('Duplicate support ticket reply.');
                }

                $this->attachments->attachToMessage($locked, $message, $actor, $uploads);

                $now = now();
                $statusUpdates = $this->activityUpdatesForCustomerReply($now);
                if ($locked->status === SupportTicketStatus::WaitingForCustomer) {
                    $statusUpdates['status'] = SupportTicketStatus::InProgress;
                }
                $statusUpdates = array_merge($statusUpdates, $this->sla->resumeUpdatesForTicket($locked, $now));
                $locked->forceFill($statusUpdates)->save();

                $freshTicket = $locked->refresh();
                $this->deferAfterCommit(fn () => $this->notifications->customerReply($freshTicket, $actor));

                return $message;
            });
        });
    }

    /**
     * @param  list<UploadedFile>  $uploads
     */
    public function addInternalNote(User $actor, SupportTicket $ticket, string $body, ?string $idempotencyKey = null, array $uploads = []): SupportTicketMessage
    {
        $this->access->assertInternalCanManage($actor);
        $body = trim($body);
        if ($body === '') {
            throw new SupportDomainException('Internal note body is required.');
        }

        return $this->withPlatformTenant(function () use ($actor, $ticket, $body, $idempotencyKey, $uploads): SupportTicketMessage {
            return $this->auditedTransaction->run(function () use ($actor, $ticket, $body, $idempotencyKey, $uploads): SupportTicketMessage {
                $locked = $this->lockTicket($ticket);
                $normalizedKey = $this->normalizeIdempotencyKey($idempotencyKey);

                $existing = $this->findIdempotentMessage($locked->id, $normalizedKey, $actor->id);
                if ($existing !== null) {
                    return $existing;
                }

                try {
                    $message = SupportTicketMessage::query()->create([
                        'ticket_id' => $locked->id,
                        'author_user_id' => $actor->id,
                        'body' => $body,
                        'visibility' => SupportMessageVisibility::Internal,
                        'idempotency_key' => $normalizedKey,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    $existing = $this->findIdempotentMessage($locked->id, $normalizedKey, $actor->id);
                    if ($existing !== null) {
                        return $existing;
                    }

                    throw new SupportDomainException('Duplicate internal support note.');
                }

                $this->attachments->attachToMessage($locked, $message, $actor, $uploads);

                $locked->forceFill([
                    'internal_last_activity_at' => now(),
                ])->save();

                return $message;
            });
        });
    }

    /**
     * @param  list<UploadedFile>  $uploads
     */
    public function replyInternal(
        User $actor,
        SupportTicket $ticket,
        string $body,
        bool $customerVisible = true,
        ?string $idempotencyKey = null,
        array $uploads = [],
    ): SupportTicketMessage {
        if (! $this->canReplyInternal($actor)) {
            throw new SupportDomainException('Internal support reply is not permitted.');
        }

        $body = trim($body);
        if ($body === '') {
            throw new SupportDomainException('Reply body is required.');
        }

        return $this->withPlatformTenant(function () use ($actor, $ticket, $body, $customerVisible, $idempotencyKey, $uploads): SupportTicketMessage {
            return $this->auditedTransaction->run(function () use ($actor, $ticket, $body, $customerVisible, $idempotencyKey, $uploads): SupportTicketMessage {
                $locked = $this->lockTicket($ticket);
                $normalizedKey = $this->normalizeIdempotencyKey($idempotencyKey);

                $existing = $this->findIdempotentMessage($locked->id, $normalizedKey, $actor->id);
                if ($existing !== null) {
                    return $existing;
                }

                $visibility = $customerVisible
                    ? SupportMessageVisibility::Customer
                    : SupportMessageVisibility::Internal;

                try {
                    $message = SupportTicketMessage::query()->create([
                        'ticket_id' => $locked->id,
                        'author_user_id' => $actor->id,
                        'body' => $body,
                        'visibility' => $visibility,
                        'idempotency_key' => $normalizedKey,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    $existing = $this->findIdempotentMessage($locked->id, $normalizedKey, $actor->id);
                    if ($existing !== null) {
                        return $existing;
                    }

                    throw new SupportDomainException('Duplicate internal support reply.');
                }

                $this->attachments->attachToMessage($locked, $message, $actor, $uploads);

                $now = now();
                $updates = [];
                if ($customerVisible) {
                    $updates = array_merge($updates, $this->activityUpdatesForSupportCustomerReply($now));
                    if ($locked->first_responded_at === null) {
                        $updates['first_responded_at'] = $now;
                    }
                } else {
                    $updates['internal_last_activity_at'] = $now;
                }

                if ($locked->status === SupportTicketStatus::Open) {
                    $updates['status'] = SupportTicketStatus::InProgress;
                } elseif ($customerVisible && $locked->status === SupportTicketStatus::WaitingForCustomer) {
                    $updates['status'] = SupportTicketStatus::InProgress;
                    $updates = array_merge($updates, $this->sla->resumeUpdatesForTicket($locked, $now));
                }

                if ($updates !== []) {
                    $locked->forceFill($updates)->save();
                }

                if ($customerVisible) {
                    $freshTicket = $locked->refresh();
                    $this->deferAfterCommit(fn () => $this->notifications->supportReply($freshTicket, $actor));
                }

                return $message;
            });
        });
    }

    public function markCustomerRead(SupportTicket $ticket): void
    {
        SupportTicket::query()
            ->whereKey($ticket->id)
            ->whereNotNull('customer_unread_since')
            ->update(['customer_unread_since' => null]);
    }

    public function markInternalRead(SupportTicket $ticket): void
    {
        SupportTicket::query()
            ->whereKey($ticket->id)
            ->whereNotNull('internal_unread_since')
            ->update(['internal_unread_since' => null]);
    }

    public function assign(User $actor, SupportTicket $ticket, ?User $assignee, string $remark = ''): SupportTicket
    {
        $this->access->assertInternalCanAssign($actor);

        return $this->applyAssign($actor, $ticket, $assignee, $remark);
    }

    public function transition(
        User $actor,
        SupportTicket $ticket,
        SupportTicketStatus $to,
        string $remark = '',
    ): SupportTicket {
        $this->access->assertInternalCanManage($actor);

        return $this->applyTransition($actor, $ticket, $to, $remark);
    }

    public function resolve(User $actor, SupportTicket $ticket, string $remark = ''): SupportTicket
    {
        return $this->transition($actor, $ticket, SupportTicketStatus::Resolved, $remark);
    }

    public function close(User $actor, SupportTicket $ticket, string $remark = ''): SupportTicket
    {
        return $this->transition($actor, $ticket, SupportTicketStatus::Closed, $remark);
    }

    public function reopen(User $actor, SupportTicket $ticket, string $remark): SupportTicket
    {
        return $this->transition($actor, $ticket, SupportTicketStatus::Reopened, $remark);
    }

    /**
     * CRM compatibility write path — does not grant unrestricted platform Support permissions.
     *
     * @param  array{
     *     subject: string,
     *     description: string,
     *     category: string,
     *     priority?: string|\App\Domains\Crm\Enums\SupportTicketPriority,
     *     assigned_to_user_id?: int|null,
     *     related_company_id?: string|null,
     *     crm_lead_id?: string|null,
     *     due_at?: string|null
     * }  $attributes
     */
    public function createFromCrmCompat(User $actor, array $attributes): SupportTicket
    {
        if (! $actor->isInternal() || ! $actor->isActive()) {
            throw new SupportDomainException('Only active Internal users may manage support tickets.');
        }

        $presenter = new CrmSupportTicketPresenter;
        $priority = $presenter->mapPriorityToPlatform($attributes['priority'] ?? 'medium');
        $categoryId = (new CrmSupportTicketCategoryMapper)->resolveCategoryId((string) $attributes['category']);
        $companyId = isset($attributes['related_company_id']) ? (string) $attributes['related_company_id'] : null;
        $leadId = isset($attributes['crm_lead_id']) ? (string) $attributes['crm_lead_id'] : null;

        if ($companyId === '') {
            $companyId = null;
        }
        if ($leadId === '') {
            $leadId = null;
        }

        if ($companyId === null && $leadId === null) {
            // General CRM tickets without tenant context remain on platform support without fabricated companies.
        }

        $company = $companyId !== null ? Company::query()->whereKey($companyId)->first() : null;
        if ($companyId !== null && $company === null) {
            throw new SupportDomainException('Related company is invalid.');
        }

        $lead = $leadId !== null ? Lead::query()->whereKey($leadId)->first() : null;
        if ($leadId !== null && ($lead === null || ! $this->leadAccess->canView($actor, $lead))) {
            throw new SupportDomainException('CRM lead is invalid.');
        }

        $requesterId = ($company !== null ? $company->owner_user_id : null) ?? $actor->id;

        return $this->withPlatformTenant(function () use ($actor, $attributes, $priority, $categoryId, $company, $lead, $requesterId): SupportTicket {
            return $this->auditedTransaction->run(function () use ($actor, $attributes, $priority, $categoryId, $company, $lead, $requesterId): SupportTicket {
                $sla = $this->sla->dueDatesFor($priority);
                $resolutionDue = isset($attributes['due_at']) ? Carbon::parse((string) $attributes['due_at']) : $sla['resolution_due_at'];

                $ticket = SupportTicket::query()->create([
                    'ticket_number' => $this->numbering->allocateNext(),
                    'company_id' => $company?->id,
                    'branch_id' => null,
                    'crm_lead_id' => $lead?->id,
                    'category_id' => $categoryId,
                    'subject' => trim((string) $attributes['subject']),
                    'description' => trim((string) $attributes['description']),
                    'status' => SupportTicketStatus::Open,
                    'priority' => $priority,
                    'source' => SupportTicketSource::CrmCompat,
                    'requester_user_id' => (int) $requesterId,
                    'assigned_to_user_id' => $attributes['assigned_to_user_id'] ?? null,
                    'created_by_user_id' => $actor->id,
                    'sla_rule_id' => $sla['sla_rule_id'],
                    'first_response_due_at' => $sla['first_response_due_at'],
                    'resolution_due_at' => $resolutionDue,
                ]);

                SupportTicketMessage::query()->create([
                    'ticket_id' => $ticket->id,
                    'author_user_id' => $actor->id,
                    'body' => $ticket->description,
                    'visibility' => SupportMessageVisibility::Customer,
                    'idempotency_key' => null,
                ]);

                if ($ticket->assigned_to_user_id !== null) {
                    SupportTicketAssignmentEvent::query()->create([
                        'ticket_id' => $ticket->id,
                        'from_user_id' => null,
                        'to_user_id' => $ticket->assigned_to_user_id,
                        'assigned_by_user_id' => $actor->id,
                        'remark' => 'Initial assignment from CRM ticket create',
                    ]);
                }

                $this->auditWriter->write(
                    AuditAction::Created,
                    SupportTicket::class,
                    $ticket->id,
                    remark: 'Platform support ticket created via CRM compatibility route',
                    before: null,
                    after: ['id' => $ticket->id, 'ticket_number' => $ticket->ticket_number, 'source' => SupportTicketSource::CrmCompat->value],
                );

                return $ticket->refresh();
            });
        });
    }

    public function transitionFromCrmCompat(
        User $actor,
        SupportTicket $ticket,
        CrmSupportTicketStatus $to,
        string $remark = '',
    ): SupportTicket {
        if (! $actor->isInternal() || ! $actor->isActive()) {
            throw new SupportDomainException('Only active Internal users may manage support tickets.');
        }

        $this->assertCrmCompatTicket($ticket);

        $mapper = new CrmSupportTicketStatusMapper;
        $fromCrm = $mapper->toCrm($ticket->status);

        if ($fromCrm === $to) {
            return $ticket;
        }

        if (! in_array($to, $fromCrm->allowedTransitions(), true)) {
            throw new SupportDomainException("Ticket status cannot move from {$fromCrm->value} to {$to->value}.");
        }

        if ($fromCrm === CrmSupportTicketStatus::Resolved && $to === CrmSupportTicketStatus::InProgress && trim($remark) === '') {
            throw new SupportDomainException('A reason is required to reopen a resolved ticket.');
        }

        if ($to === CrmSupportTicketStatus::Closed && trim($remark) === '') {
            throw new SupportDomainException('A remark is required to close a ticket.');
        }

        if ($fromCrm === CrmSupportTicketStatus::Resolved && $to === CrmSupportTicketStatus::InProgress) {
            $this->applyTransition($actor, $ticket, SupportTicketStatus::Reopened, $remark);

            return $this->applyTransition($actor, $ticket->fresh(), SupportTicketStatus::InProgress);
        }

        return $this->applyTransition($actor, $ticket, $mapper->toPlatform($to), $remark);
    }

    public function assignFromCrmCompat(User $actor, SupportTicket $ticket, User $assignee, string $remark): SupportTicket
    {
        if (! $actor->isInternal() || ! $actor->isActive()) {
            throw new SupportDomainException('Only active Internal users may manage support tickets.');
        }

        $this->assertCrmCompatTicket($ticket);

        if (! $assignee->isInternal() || ! $assignee->isActive()) {
            throw new SupportDomainException('Assignee must be an active Internal user.');
        }

        if (trim($remark) === '') {
            throw new SupportDomainException('A remark is required for ticket assignment.');
        }

        $crmStatus = (new CrmSupportTicketStatusMapper)->toCrm($ticket->status);
        if ($crmStatus === CrmSupportTicketStatus::Closed) {
            throw new SupportDomainException('Closed tickets cannot be reassigned.');
        }

        return $this->applyAssign($actor, $ticket, $assignee, $remark);
    }

    private function applyAssign(User $actor, SupportTicket $ticket, ?User $assignee, string $remark = ''): SupportTicket
    {
        return $this->withPlatformTenant(function () use ($actor, $ticket, $assignee, $remark): SupportTicket {
            return $this->auditedTransaction->run(function () use ($actor, $ticket, $assignee, $remark): SupportTicket {
                $locked = $this->lockTicket($ticket);

                if ($locked->status === SupportTicketStatus::Closed) {
                    throw new SupportDomainException('Closed tickets cannot be reassigned.');
                }

                $from = $locked->assigned_to_user_id;

                $updates = ['assigned_to_user_id' => $assignee?->id];
                if ($locked->status === SupportTicketStatus::Open) {
                    $updates['status'] = SupportTicketStatus::InProgress;
                }

                $locked->forceFill($updates)->save();

                SupportTicketAssignmentEvent::query()->create([
                    'ticket_id' => $locked->id,
                    'from_user_id' => $from,
                    'to_user_id' => $assignee?->id,
                    'assigned_by_user_id' => $actor->id,
                    'remark' => trim($remark) !== '' ? trim($remark) : null,
                ]);

                $fresh = $locked->refresh();
                $this->deferAfterCommit(fn () => $this->notifications->assigned($fresh, $actor, $assignee));

                return $fresh;
            });
        });
    }

    private function applyTransition(
        User $actor,
        SupportTicket $ticket,
        SupportTicketStatus $to,
        string $remark = '',
    ): SupportTicket {
        return $this->withPlatformTenant(function () use ($actor, $ticket, $to, $remark): SupportTicket {
            return $this->auditedTransaction->run(function () use ($actor, $ticket, $to, $remark): SupportTicket {
                $locked = $this->lockTicket($ticket);
                $from = $locked->status;

                if ($from === $to) {
                    return $locked;
                }

                if (! in_array($to, $from->allowedTransitions(), true)) {
                    throw new SupportDomainException("Ticket status cannot move from {$from->value} to {$to->value}.");
                }

                if ($to === SupportTicketStatus::Reopened && trim($remark) === '') {
                    throw new SupportDomainException('A reason is required to reopen a ticket.');
                }

                if ($to === SupportTicketStatus::Resolved) {
                    $this->assertMeaningfulResolutionSummary($remark);
                }

                $resolutionSummary = trim($remark);
                $now = now();
                $updates = ['status' => $to];

                if ($to === SupportTicketStatus::Resolved) {
                    $updates['resolved_at'] = $now;
                    $updates['resolved_by_user_id'] = $actor->id;
                    $updates['resolution_summary'] = $resolutionSummary;
                }

                if ($to === SupportTicketStatus::Closed) {
                    $updates['closed_at'] = $now;
                }

                if ($to === SupportTicketStatus::Reopened) {
                    $updates['resolved_at'] = null;
                    $updates['closed_at'] = null;
                    $updates['resolved_by_user_id'] = null;
                    $updates['resolution_summary'] = null;

                    $latestResolution = SupportTicketResolutionEvent::query()
                        ->where('ticket_id', $locked->id)
                        ->whereNull('reopened_at')
                        ->orderByDesc('resolved_at')
                        ->first();

                    if ($latestResolution !== null) {
                        $latestResolution->forceFill([
                            'reopened_at' => $now,
                            'reopened_by_user_id' => $actor->id,
                        ])->save();
                    }
                }

                if ($from === SupportTicketStatus::WaitingForCustomer && $to !== SupportTicketStatus::WaitingForCustomer) {
                    $updates = array_merge($updates, $this->sla->resumeUpdatesForTicket($locked, $now));
                }

                $updates = array_merge($updates, $this->sla->pauseUpdatesForTransition($locked, $to, $now));

                $locked->forceFill($updates)->save();

                match ($to->value) {
                    SupportTicketStatus::Resolved->value => (function () use ($locked, $actor, $resolutionSummary, $now): void {
                        SupportTicketResolutionEvent::query()->create([
                            'ticket_id' => $locked->id,
                            'summary' => $resolutionSummary,
                            'resolved_by_user_id' => $actor->id,
                            'resolved_at' => $now,
                        ]);

                        SupportTicketMessage::query()->create([
                            'ticket_id' => $locked->id,
                            'author_user_id' => $actor->id,
                            'body' => $resolutionSummary,
                            'visibility' => SupportMessageVisibility::Customer,
                            'idempotency_key' => null,
                        ]);

                        $locked->forceFill($this->activityUpdatesForSupportCustomerReply($now))->save();
                        $this->deferAfterCommit(fn () => $this->notifications->resolved($locked->refresh(), $actor));
                    })(),
                    SupportTicketStatus::Reopened->value => (function () use ($locked, $actor, $resolutionSummary, $now): void {
                        SupportTicketMessage::query()->create([
                            'ticket_id' => $locked->id,
                            'author_user_id' => $actor->id,
                            'body' => 'Reopened: '.$resolutionSummary,
                            'visibility' => SupportMessageVisibility::Internal,
                            'idempotency_key' => null,
                        ]);
                        $locked->forceFill(['internal_last_activity_at' => $now])->save();
                        $this->deferAfterCommit(fn () => $this->notifications->reopened($locked->refresh(), $actor));
                    })(),
                    SupportTicketStatus::Closed->value => (function () use ($locked, $actor, $resolutionSummary, $now): void {
                        if ($resolutionSummary !== '') {
                            SupportTicketMessage::query()->create([
                                'ticket_id' => $locked->id,
                                'author_user_id' => $actor->id,
                                'body' => $resolutionSummary,
                                'visibility' => SupportMessageVisibility::Internal,
                                'idempotency_key' => null,
                            ]);
                            $locked->forceFill(['internal_last_activity_at' => $now])->save();
                        }
                        $this->deferAfterCommit(fn () => $this->notifications->closed($locked->refresh(), $actor));
                    })(),
                    default => null,
                };

                $this->auditWriter->write(
                    AuditAction::Updated,
                    SupportTicket::class,
                    $locked->id,
                    remark: 'Support ticket status changed',
                    before: ['status' => $from->value],
                    after: ['status' => $to->value],
                );

                return $locked->refresh();
            });
        });
    }

    public function escalate(User $actor, SupportTicket $ticket, string $remark = ''): SupportTicket
    {
        $this->access->assertInternalCanManage($actor);

        return $this->withPlatformTenant(function () use ($actor, $ticket, $remark): SupportTicket {
            return $this->auditedTransaction->run(function () use ($actor, $ticket, $remark): SupportTicket {
                $locked = $this->lockTicket($ticket);

                if ($locked->status === SupportTicketStatus::Closed) {
                    throw new SupportDomainException('Closed tickets cannot be escalated.');
                }

                $locked->forceFill([
                    'escalated_at' => now(),
                    'priority' => SupportTicketPriority::Urgent,
                ])->save();

                if (trim($remark) !== '') {
                    SupportTicketMessage::query()->create([
                        'ticket_id' => $locked->id,
                        'author_user_id' => $actor->id,
                        'body' => 'Escalated: '.trim($remark),
                        'visibility' => SupportMessageVisibility::Internal,
                        'idempotency_key' => null,
                    ]);
                    $locked->forceFill(['internal_last_activity_at' => now()])->save();
                }

                return $locked->refresh();
            });
        });
    }

    private function canReplyInternal(User $actor): bool
    {
        return $actor->isSuperAdmin()
            || $this->authorizer->allowsInternal($actor, PermissionCodes::INTERNAL_SUPPORT_REPLY);
    }

    private function normalizePriority(string|SupportTicketPriority $priority): SupportTicketPriority
    {
        if ($priority instanceof SupportTicketPriority) {
            return $priority;
        }

        return SupportTicketPriority::from((string) $priority);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withCompanyTenant(Company $company, ?Branch $branch, callable $callback): mixed
    {
        $previous = TenantContextHolder::get();
        TenantContextHolder::set(new TenantContext(
            companyId: $company->id,
            branchId: $branch?->id,
        ));

        try {
            return $callback();
        } finally {
            if ($previous === null) {
                TenantContextHolder::clear();
            } else {
                TenantContextHolder::set($previous);
            }
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withPlatformTenant(callable $callback): mixed
    {
        $previous = TenantContextHolder::get();
        TenantContextHolder::set(new TenantContext(isInternal: true));

        try {
            return $callback();
        } finally {
            if ($previous === null) {
                TenantContextHolder::clear();
            } else {
                TenantContextHolder::set($previous);
            }
        }
    }

    private function lockTicket(SupportTicket $ticket): SupportTicket
    {
        return SupportTicket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();
    }

    private function normalizeIdempotencyKey(?string $idempotencyKey): ?string
    {
        if ($idempotencyKey === null) {
            return null;
        }

        $trimmed = trim($idempotencyKey);

        return $trimmed === '' ? null : $trimmed;
    }

    private function findIdempotentMessage(string $ticketId, ?string $idempotencyKey, int $authorUserId): ?SupportTicketMessage
    {
        if ($idempotencyKey === null) {
            return null;
        }

        return SupportTicketMessage::query()
            ->where('ticket_id', $ticketId)
            ->where('idempotency_key', $idempotencyKey)
            ->where('author_user_id', $authorUserId)
            ->first();
    }

    private function assertCrmCompatTicket(SupportTicket $ticket): void
    {
        if ($ticket->source !== SupportTicketSource::CrmCompat) {
            throw new SupportDomainException('Only CRM compatibility tickets may be managed through CRM routes.');
        }
    }

    private function assertMeaningfulResolutionSummary(string $remark): void
    {
        $summary = trim($remark);
        if ($summary === '') {
            throw new SupportDomainException('A resolution summary is required when resolving a ticket.');
        }

        if (mb_strlen($summary) < 3) {
            throw new SupportDomainException('Resolution summary must be at least 3 characters.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function activityUpdatesForCustomerReply(\DateTimeInterface $at): array
    {
        return [
            'last_activity_at' => $at,
            'last_customer_reply_at' => $at,
            'internal_unread_since' => $at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function activityUpdatesForSupportCustomerReply(\DateTimeInterface $at): array
    {
        return [
            'last_activity_at' => $at,
            'last_support_reply_at' => $at,
            'customer_unread_since' => $at,
        ];
    }

    private function deferAfterCommit(callable $callback): void
    {
        DB::afterCommit($callback);
    }
}
