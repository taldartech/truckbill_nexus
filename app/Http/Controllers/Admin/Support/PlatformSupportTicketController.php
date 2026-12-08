<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Support;

use App\Domains\Crm\LeadService;
use App\Domains\Identity\Enums\IdentityType;
use App\Domains\Support\Enums\SupportTicketPriority;
use App\Domains\Support\Enums\SupportTicketStatus;
use App\Domains\Support\Exceptions\SupportDomainException;
use App\Domains\Support\SupportAttachmentService;
use App\Domains\Support\SupportCategoryService;
use App\Domains\Support\SupportTicketAccess;
use App\Domains\Support\SupportTicketService;
use App\Http\Controllers\Concerns\ValidatesSupportAttachments;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Support\SupportTicket;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PlatformSupportTicketController extends Controller
{
    use ValidatesSupportAttachments;

    public function __construct(
        private readonly SupportTicketService $tickets,
        private readonly SupportTicketAccess $access,
        private readonly SupportAttachmentService $attachments = new SupportAttachmentService,
        private readonly SupportCategoryService $categories = new SupportCategoryService,
        private readonly LeadService $leads = new LeadService,
    ) {}

    public function create(Request $request): Response
    {
        $actor = $this->assertInternal($request);
        $this->access->assertInternalCanManage($actor);

        $companyId = trim((string) $request->query('customer_company', ''));
        $crmLeadId = trim((string) $request->query('crm_lead', ''));

        return Inertia::render('admin/support/tickets/create', [
            'categories' => array_map(
                static fn ($category): array => [
                    'id' => $category->id,
                    'name' => $category->name,
                ],
                $this->categories->activeCategories(),
            ),
            'priorities' => array_map(fn (SupportTicketPriority $p): string => $p->value, SupportTicketPriority::cases()),
            'attachment_limits' => [
                'max_files' => SupportAttachmentService::MAX_ATTACHMENTS_PER_MESSAGE,
                'max_bytes' => (int) config('files.max_bytes'),
            ],
            'prefill' => [
                'customer_company' => $companyId !== '' ? $companyId : null,
                'crm_lead_id' => $crmLeadId !== '' ? $crmLeadId : null,
            ],
            'urls' => [
                'index' => route('admin.support.tickets.index'),
                'store' => route('admin.support.tickets.store'),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = $this->assertInternal($request);
        $this->access->assertInternalCanManage($actor);

        $validated = $request->validate(array_merge([
            // Never accept company_id/branch_id — RejectClientTenantIdentifiers (TB-SEC-002).
            'customer_company' => ['required', 'uuid', 'exists:companies,id'],
            'customer_branch' => ['nullable', 'uuid', 'exists:branches,id'],
            'category_id' => ['required', 'uuid', 'exists:support_categories,id'],
            'subject' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:10000'],
            'priority' => ['nullable', Rule::enum(SupportTicketPriority::class)],
            'requester_user_id' => ['nullable', 'integer', 'exists:users,id'],
        ], $this->supportAttachmentRules()));

        $company = Company::query()->whereKey($validated['customer_company'])->firstOrFail();
        $branch = null;
        if (! empty($validated['customer_branch'])) {
            $branch = Branch::query()->whereKey($validated['customer_branch'])->firstOrFail();
        }

        try {
            $ticket = $this->tickets->createInternalTicket(
                $actor,
                $company,
                $branch,
                $validated,
                $this->attachments->normalizeUploads($request->file('attachments')),
            );
        } catch (SupportDomainException $e) {
            throw ValidationException::withMessages(['subject' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.support.tickets.show', $ticket)
            ->with('success', 'Support ticket '.$ticket->ticket_number.' created on behalf of the customer.');
    }

    public function index(Request $request): Response
    {
        $actor = $this->assertInternal($request);
        $this->access->assertInternalCanView($actor);

        $status = trim((string) $request->query('status', 'all'));
        $query = SupportTicket::query()
            ->with(['company:id,name', 'assignee:id,name,email', 'category:id,name'])
            ->orderByDesc('created_at');

        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        $tickets = $query->paginate(25)->withQueryString();

        return Inertia::render('admin/support/tickets/index', [
            'filters' => ['status' => $status === '' ? 'all' : $status],
            'statuses' => array_map(fn (SupportTicketStatus $s): string => $s->value, SupportTicketStatus::cases()),
            'tickets' => [
                'data' => $tickets->getCollection()->map(fn (SupportTicket $ticket): array => [
                    'id' => $ticket->id,
                    'ticket_number' => $ticket->ticket_number,
                    'subject' => $ticket->subject,
                    'status' => $ticket->status->value,
                    'priority' => $ticket->priority->value,
                    'company_name' => $ticket->company?->name,
                    'category' => $ticket->category?->name,
                    'assignee' => $ticket->assignee?->email,
                    'show_url' => route('admin.support.tickets.show', $ticket),
                ])->values()->all(),
                'meta' => [
                    'current_page' => $tickets->currentPage(),
                    'last_page' => $tickets->lastPage(),
                    'total' => $tickets->total(),
                ],
            ],
            'urls' => [
                'index' => route('admin.support.tickets.index'),
                'assigned' => route('admin.support.tickets.assigned'),
            ],
        ]);
    }

    public function assigned(Request $request): Response
    {
        $actor = $this->assertInternal($request);
        $this->access->assertInternalCanView($actor);

        $tickets = SupportTicket::query()
            ->with(['company:id,name', 'category:id,name'])
            ->where('assigned_to_user_id', $actor->id)
            ->whereNotIn('status', [SupportTicketStatus::Closed->value])
            ->orderByDesc('updated_at')
            ->paginate(25)
            ->withQueryString();

        return Inertia::render('admin/support/tickets/assigned', [
            'tickets' => [
                'data' => $tickets->getCollection()->map(fn (SupportTicket $ticket): array => [
                    'id' => $ticket->id,
                    'ticket_number' => $ticket->ticket_number,
                    'subject' => $ticket->subject,
                    'status' => $ticket->status->value,
                    'priority' => $ticket->priority->value,
                    'company_name' => $ticket->company?->name,
                    'show_url' => route('admin.support.tickets.show', $ticket),
                ])->values()->all(),
                'meta' => [
                    'current_page' => $tickets->currentPage(),
                    'last_page' => $tickets->lastPage(),
                    'total' => $tickets->total(),
                ],
            ],
            'urls' => [
                'index' => route('admin.support.tickets.index'),
            ],
        ]);
    }

    public function show(Request $request, SupportTicket $ticket): Response
    {
        $actor = $this->assertInternal($request);
        $this->access->assertInternalCanView($actor);

        $this->tickets->markInternalRead($ticket);

        $ticket->load(['company:id,name', 'branch:id,name', 'assignee:id,name,email', 'category:id,name']);

        $messages = $ticket->messages()
            ->with(['author:id,name,email', 'attachments.storedFile'])
            ->orderBy('created_at')
            ->get();

        return Inertia::render('admin/support/tickets/show', [
            'ticket' => [
                'id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'subject' => $ticket->subject,
                'description' => $ticket->description,
                'status' => $ticket->status->value,
                'priority' => $ticket->priority->value,
                'source' => $ticket->source->value,
                'company_name' => $ticket->company?->name,
                'branch_name' => $ticket->branch?->name,
                'category' => $ticket->category?->name,
                'assignee' => $ticket->assignee?->email,
                'allowed_transitions' => array_map(
                    fn (SupportTicketStatus $status): string => $status->value,
                    $ticket->status->allowedTransitions(),
                ),
            ],
            'messages' => $messages->map(fn ($message): array => [
                'id' => $message->id,
                'body' => $message->body,
                'visibility' => $message->visibility->value,
                'author' => $message->author !== null ? $message->author->name : 'User',
                'created_at' => $message->created_at?->toIso8601String(),
                'attachments' => $this->attachments->presentForMessage(
                    $message,
                    true,
                    'admin.support.attachments.download',
                ),
            ])->values()->all(),
            'assignable_users' => $this->leads->assignableInternalUsers()->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ])->values()->all(),
            'attachment_limits' => [
                'max_files' => SupportAttachmentService::MAX_ATTACHMENTS_PER_MESSAGE,
                'max_bytes' => (int) config('files.max_bytes'),
            ],
            'urls' => [
                'index' => route('admin.support.tickets.index'),
                'assign' => route('admin.support.tickets.assign', $ticket),
                'reply' => route('admin.support.tickets.reply', $ticket),
                'internal_note' => route('admin.support.tickets.internal-note', $ticket),
                'transition' => route('admin.support.tickets.transition', $ticket),
                'escalate' => route('admin.support.tickets.escalate', $ticket),
            ],
        ]);
    }

    public function assign(Request $request, SupportTicket $ticket): RedirectResponse
    {
        $actor = $this->assertInternal($request);

        $validated = $request->validate([
            'assigned_to_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'remark' => ['nullable', 'string', 'max:1000'],
        ]);

        $assignee = null;
        if (! empty($validated['assigned_to_user_id'])) {
            $assignee = User::query()
                ->whereKey($validated['assigned_to_user_id'])
                ->where('identity_type', IdentityType::Internal->value)
                ->firstOrFail();
        }

        try {
            $this->tickets->assign($actor, $ticket, $assignee, (string) ($validated['remark'] ?? ''));
        } catch (SupportDomainException $e) {
            throw ValidationException::withMessages(['assigned_to_user_id' => $e->getMessage()]);
        }

        return back()->with('success', 'Ticket assignment updated.');
    }

    public function reply(Request $request, SupportTicket $ticket): RedirectResponse
    {
        $actor = $this->assertInternal($request);

        $validated = $request->validate(array_merge([
            'body' => ['required', 'string', 'max:10000'],
            'customer_visible' => ['sometimes', 'boolean'],
        ], $this->supportAttachmentRules()));

        try {
            $this->tickets->replyInternal(
                $actor,
                $ticket,
                $validated['body'],
                (bool) ($validated['customer_visible'] ?? true),
                null,
                $this->attachments->normalizeUploads($request->file('attachments')),
            );
        } catch (SupportDomainException $e) {
            throw ValidationException::withMessages(['attachments' => $e->getMessage()]);
        }

        return back()->with('success', 'Reply posted.');
    }

    public function internalNote(Request $request, SupportTicket $ticket): RedirectResponse
    {
        $actor = $this->assertInternal($request);

        $validated = $request->validate(array_merge([
            'body' => ['required', 'string', 'max:10000'],
        ], $this->supportAttachmentRules()));

        try {
            $this->tickets->addInternalNote(
                $actor,
                $ticket,
                $validated['body'],
                null,
                $this->attachments->normalizeUploads($request->file('attachments')),
            );
        } catch (SupportDomainException $e) {
            throw ValidationException::withMessages(['attachments' => $e->getMessage()]);
        }

        return back()->with('success', 'Internal note added.');
    }

    public function transition(Request $request, SupportTicket $ticket): RedirectResponse
    {
        $actor = $this->assertInternal($request);

        $validated = $request->validate([
            'status' => ['required', Rule::enum(SupportTicketStatus::class)],
            'remark' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->tickets->transition(
                $actor,
                $ticket,
                SupportTicketStatus::from($validated['status']),
                (string) ($validated['remark'] ?? ''),
            );
        } catch (SupportDomainException $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }

        return back()->with('success', 'Ticket status updated.');
    }

    public function escalate(Request $request, SupportTicket $ticket): RedirectResponse
    {
        $actor = $this->assertInternal($request);

        $validated = $request->validate([
            'remark' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->tickets->escalate($actor, $ticket, (string) ($validated['remark'] ?? ''));
        } catch (SupportDomainException $e) {
            throw ValidationException::withMessages(['remark' => $e->getMessage()]);
        }

        return back()->with('success', 'Ticket escalated.');
    }

    private function assertInternal(Request $request): User
    {
        $actor = $request->user();
        if (! $actor instanceof User || ! $actor->isInternal() || ! $actor->isActive()) {
            abort(403, 'Internal support access required.');
        }

        return $actor;
    }
}
