<?php

namespace App\Http\Controllers\Admin\Crm;

use App\Domains\Crm\CrmSupportTicketPresenter;
use App\Domains\Crm\CrmSupportTicketStatusMapper;
use App\Domains\Crm\Enums\SupportTicketPriority;
use App\Domains\Crm\Enums\SupportTicketStatus;
use App\Domains\Crm\Exceptions\CrmDomainException;
use App\Domains\Crm\LeadService;
use App\Domains\Crm\SupportTicketService;
use App\Domains\Identity\Enums\IdentityType;
use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Support\Enums\SupportTicketSource;
use App\Domains\Support\Exceptions\SupportDomainException;
use App\Domains\Support\SupportTicketAccess;
use App\Http\Controllers\Controller;
use App\Models\Support\SupportTicket;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SupportTicketController extends Controller
{
    public function __construct(
        private readonly SupportTicketService $tickets = new SupportTicketService,
        private readonly LeadService $leads = new LeadService,
        private readonly CrmSupportTicketPresenter $presenter = new CrmSupportTicketPresenter,
        private readonly SupportTicketAccess $supportAccess = new SupportTicketAccess,
        private readonly InternalAuthorization $internalAuth = new InternalAuthorization,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->assertInternal($request);
        $this->assertCanViewSupportTickets($actor);

        $status = trim((string) $request->query('status', 'all'));
        $query = SupportTicket::query()
            ->where('source', SupportTicketSource::CrmCompat->value)
            ->with(['assignee:id,name,email', 'category:id,slug,name'])
            ->orderByDesc('created_at');

        if ($status !== '' && $status !== 'all') {
            $platformStatus = (new CrmSupportTicketStatusMapper)->toPlatform(
                SupportTicketStatus::from($status),
            );
            $query->where('status', $platformStatus->value);
        }

        $tickets = $query->paginate(25)->withQueryString();

        return Inertia::render('admin/crm/tickets/index', [
            'filters' => ['status' => $status === '' ? 'all' : $status],
            'statuses' => array_map(fn (SupportTicketStatus $s): string => $s->value, SupportTicketStatus::cases()),
            'tickets' => [
                'data' => $tickets->getCollection()->map(fn (SupportTicket $ticket): array => $this->presenter->listRow($ticket))->values()->all(),
                'meta' => [
                    'current_page' => $tickets->currentPage(),
                    'last_page' => $tickets->lastPage(),
                    'total' => $tickets->total(),
                ],
            ],
            'urls' => [
                'index' => route('admin.crm.tickets.index'),
                'create' => route('admin.crm.tickets.create'),
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        $actor = $this->assertInternal($request);
        $this->assertCanMutateSupportTickets($actor);

        return Inertia::render('admin/crm/tickets/create', [
            'priorities' => array_map(fn (SupportTicketPriority $p): string => $p->value, SupportTicketPriority::cases()),
            'assignable_users' => $this->leads->assignableInternalUsers()->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ])->values()->all(),
            'store_url' => route('admin.crm.tickets.store'),
            'index_url' => route('admin.crm.tickets.index'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = $this->assertInternal($request);
        $this->assertCanMutateSupportTickets($actor);

        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:5000'],
            'category' => ['required', 'string', 'max:64'],
            'priority' => ['required', Rule::enum(SupportTicketPriority::class)],
            'due_at' => ['nullable', 'date'],
            'assigned_to_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'related_company_id' => ['nullable', 'uuid', 'exists:companies,id'],
            'crm_lead_id' => ['nullable', 'uuid', 'exists:crm_leads,id'],
        ]);

        try {
            $ticket = $this->tickets->create($actor, $validated);
        } catch (CrmDomainException $e) {
            throw ValidationException::withMessages(['subject' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.crm.tickets.show', $ticket)
            ->with('success', 'Support ticket created.');
    }

    public function show(Request $request, SupportTicket $ticket): Response
    {
        $actor = $this->assertInternal($request);
        $this->assertCanViewSupportTicket($actor, $ticket);

        $ticket->load(['assignee:id,name,email']);

        return Inertia::render('admin/crm/tickets/show', [
            'ticket' => $this->presenter->detail($ticket),
            'assignable_users' => $this->leads->assignableInternalUsers()->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ])->values()->all(),
            'activities' => $this->presenter->activities($ticket),
            'urls' => [
                'index' => route('admin.crm.tickets.index'),
                'dashboard' => route('admin.crm.dashboard'),
                'transition' => route('admin.crm.tickets.transition', $ticket),
                'assign' => route('admin.crm.tickets.assign', $ticket),
            ],
        ]);
    }

    public function transition(Request $request, SupportTicket $ticket): RedirectResponse
    {
        $actor = $this->assertInternal($request);
        $this->assertCanMutateSupportTicket($actor, $ticket);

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
        } catch (CrmDomainException $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.crm.tickets.show', $ticket)
            ->with('success', 'Ticket status updated.');
    }

    public function assign(Request $request, SupportTicket $ticket): RedirectResponse
    {
        $actor = $this->assertInternal($request);
        $this->assertCanMutateSupportTicket($actor, $ticket);

        $validated = $request->validate([
            'assigned_to_user_id' => ['required', 'integer', 'exists:users,id'],
            'remark' => ['required', 'string', 'max:1000'],
        ]);

        $assignee = User::query()
            ->whereKey($validated['assigned_to_user_id'])
            ->where('identity_type', IdentityType::Internal->value)
            ->firstOrFail();

        try {
            $this->tickets->assign($actor, $ticket, $assignee, $validated['remark']);
        } catch (CrmDomainException $e) {
            throw ValidationException::withMessages(['assigned_to_user_id' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.crm.tickets.show', $ticket)
            ->with('success', 'Ticket assigned.');
    }

    private function assertInternal(Request $request): User
    {
        $actor = $request->user();
        if (! $actor instanceof User || ! $actor->isInternal() || ! $actor->isActive()) {
            abort(403, 'Internal CRM access required.');
        }

        return $actor;
    }

    private function assertCanViewSupportTickets(User $actor): void
    {
        if ($actor->isSuperAdmin()) {
            return;
        }

        if ($this->internalAuth->allowsAny($actor, [
            PermissionCodes::INTERNAL_CRM_VIEW,
            PermissionCodes::INTERNAL_CRM_CREATE,
            PermissionCodes::INTERNAL_CRM_EDIT,
            PermissionCodes::INTERNAL_CRM_MANAGE,
        ])) {
            return;
        }

        abort(403, 'CRM permission required.');
    }

    private function assertCanMutateSupportTickets(User $actor): void
    {
        if ($actor->isSuperAdmin()) {
            return;
        }

        if ($this->internalAuth->allowsAny($actor, [
            PermissionCodes::INTERNAL_CRM_CREATE,
            PermissionCodes::INTERNAL_CRM_EDIT,
            PermissionCodes::INTERNAL_CRM_MANAGE,
        ])) {
            return;
        }

        abort(403, 'CRM ticket mutation permission required.');
    }

    private function assertCanViewSupportTicket(User $actor, SupportTicket $ticket): void
    {
        $this->assertCanViewSupportTickets($actor);
        $this->assertCrmCompatSource($ticket);

        if ($ticket->company_id !== null && $ticket->company !== null) {
            try {
                $this->supportAccess->assertInternalCanView($actor);
            } catch (SupportDomainException) {
                // CRM routes remain available without full platform Support visibility.
            }
        }
    }

    private function assertCanMutateSupportTicket(User $actor, SupportTicket $ticket): void
    {
        $this->assertCanMutateSupportTickets($actor);
        $this->assertCanViewSupportTicket($actor, $ticket);
    }

    /**
     * CRM bookmark routes must not open Branch/Owner/Internal platform tickets.
     */
    private function assertCrmCompatSource(SupportTicket $ticket): void
    {
        if ($ticket->source !== SupportTicketSource::CrmCompat) {
            abort(404);
        }
    }
}
