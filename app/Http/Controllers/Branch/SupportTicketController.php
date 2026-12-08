<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\Exceptions\CompanyAccessException;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Support\Enums\SupportTicketPriority;
use App\Domains\Support\Enums\SupportTicketSource;
use App\Domains\Support\Exceptions\SupportDomainException;
use App\Domains\Support\SupportAttachmentService;
use App\Domains\Support\SupportCategoryService;
use App\Domains\Support\SupportTicketAccess;
use App\Domains\Support\SupportTicketService;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Concerns\ValidatesSupportAttachments;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Support\SupportCategory;
use App\Models\Support\SupportTicket;
use App\Models\Support\SupportTicketMessage;
use App\Models\User;
use App\Support\Workspace\WorkspaceSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SupportTicketController extends Controller
{
    use AuthorizesBranchPanel;
    use ValidatesSupportAttachments;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly SupportTicketService $tickets,
        private readonly SupportCategoryService $categories,
        private readonly SupportTicketAccess $ticketAccess,
        private readonly SupportAttachmentService $attachments,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $user = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertSupportView($user, $company, $branch);

        $tickets = SupportTicket::query()
            ->with(['category:id,name'])
            ->where('company_id', $company->id)
            ->where(function ($query) use ($branch, $user): void {
                $query->where('branch_id', $branch->id)
                    ->orWhere('requester_user_id', $user->id);
            })
            ->orderByDesc('created_at')
            ->paginate(25)
            ->withQueryString();

        return Inertia::render('branch/support/tickets/index', [
            'tickets' => [
                'data' => $tickets->getCollection()->map(fn (SupportTicket $ticket): array => [
                    'id' => $ticket->id,
                    'ticket_number' => $ticket->ticket_number,
                    'subject' => $ticket->subject,
                    'status' => $ticket->status->value,
                    'priority' => $ticket->priority->value,
                    'category' => $ticket->category?->name,
                    'created_at' => $ticket->created_at?->toIso8601String(),
                    'show_url' => route('branch.support.tickets.show', $ticket),
                ])->values()->all(),
                'meta' => [
                    'current_page' => $tickets->currentPage(),
                    'last_page' => $tickets->lastPage(),
                    'total' => $tickets->total(),
                ],
            ],
            'links' => [
                'create' => route('branch.support.tickets.create'),
            ],
        ]);
    }

    public function create(Request $request, Company $company, Branch $branch): Response
    {
        $user = $this->activateSupportMutations($request, $company, $branch);
        $this->assertSupportCreate($user, $company, $branch);

        return Inertia::render('branch/support/tickets/create', [
            'categories' => collect($this->categories->activeCategories())->map(fn (SupportCategory $c): array => [
                'id' => $c->id,
                'name' => $c->name,
            ])->values()->all(),
            'priorities' => array_map(fn (SupportTicketPriority $p): string => $p->value, SupportTicketPriority::cases()),
            'attachment_limits' => [
                'max_files' => SupportAttachmentService::MAX_ATTACHMENTS_PER_MESSAGE,
                'max_bytes' => (int) config('files.max_bytes'),
            ],
            'store_url' => route('branch.support.tickets.store'),
            'index_url' => route('branch.support.tickets.index'),
        ]);
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $user = $this->activateSupportMutations($request, $company, $branch);
        $this->assertSupportCreate($user, $company, $branch);

        $validated = $request->validate(array_merge([
            'category_id' => ['required', 'uuid', 'exists:support_categories,id'],
            'subject' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:10000'],
            'priority' => ['nullable', Rule::enum(SupportTicketPriority::class)],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
        ], $this->supportAttachmentRules()));

        try {
            $ticket = $this->tickets->createCustomerTicket(
                $user,
                $company,
                $branch,
                SupportTicketSource::Branch,
                $validated,
                $this->attachments->normalizeUploads($request->file('attachments')),
            );
        } catch (SupportDomainException $e) {
            throw ValidationException::withMessages(['ticket' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.support.tickets.show', $ticket)
            ->with('success', 'Support ticket '.$ticket->ticket_number.' created.');
    }

    public function show(Request $request, SupportTicket $ticket, Company $company, Branch $branch): Response
    {
        $user = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertSupportView($user, $company, $branch);

        if ($ticket->company_id !== $company->id) {
            abort(404);
        }

        try {
            $this->ticketAccess->assertCustomerCanView($user, $company, $branch, $ticket);
        } catch (SupportDomainException $e) {
            abort(403, $e->getMessage());
        }

        $this->tickets->markCustomerRead($ticket);

        $messages = $this->ticketAccess
            ->customerVisibleMessagesQuery($ticket, false)
            ->with(['author:id,name,email', 'attachments.storedFile'])
            ->get();

        return Inertia::render('branch/support/tickets/show', [
            'ticket' => [
                'id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'subject' => $ticket->subject,
                'status' => $ticket->status->value,
                'priority' => $ticket->priority->value,
                'category' => $ticket->category?->name,
                'created_at' => $ticket->created_at?->toIso8601String(),
            ],
            'messages' => $messages->map(function (SupportTicketMessage $message): array {
                return [
                    'id' => $message->id,
                    'body' => $message->body,
                    'author' => $message->author !== null ? $message->author->name : 'User',
                    'created_at' => $message->created_at?->toIso8601String(),
                    'attachments' => $this->attachments->presentForMessage(
                        $message,
                        false,
                        'branch.support.attachments.download',
                    ),
                ];
            })->values()->all(),
            'can_reply' => $this->authorizer->allowsCustomer($user, PermissionCodes::SUPPORT_REPLY, $company, $branch),
            'attachment_limits' => [
                'max_files' => SupportAttachmentService::MAX_ATTACHMENTS_PER_MESSAGE,
                'max_bytes' => (int) config('files.max_bytes'),
            ],
            'urls' => [
                'index' => route('branch.support.tickets.index'),
                'reply' => route('branch.support.tickets.reply', $ticket),
            ],
        ]);
    }

    public function reply(Request $request, SupportTicket $ticket, Company $company, Branch $branch): RedirectResponse
    {
        $user = $this->activateSupportMutations($request, $company, $branch);

        if ($ticket->company_id !== $company->id) {
            abort(404);
        }

        $validated = $request->validate(array_merge([
            'body' => ['required', 'string', 'max:10000'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
        ], $this->supportAttachmentRules()));

        try {
            $this->tickets->replyCustomer(
                $user,
                $company,
                $branch,
                $ticket,
                $validated['body'],
                $validated['idempotency_key'] ?? null,
                $this->attachments->normalizeUploads($request->file('attachments')),
            );
        } catch (SupportDomainException $e) {
            $normalized = strtolower($e->getMessage());
            $field = str_contains($normalized, 'attachment') || str_contains($normalized, 'file')
                ? 'attachments'
                : 'body';
            throw ValidationException::withMessages([$field => $e->getMessage()]);
        }

        return back()->with('success', 'Reply sent to TruckBill Support.');
    }

    /**
     * Support mutations remain available during restricted/expired subscription (Rules §15 recovery).
     */
    private function activateSupportMutations(Request $request, Company $company, Branch $branch): User
    {
        if ($branch->company_id !== $company->id) {
            abort(404);
        }

        /** @var User $user */
        $user = $request->user();

        try {
            $this->access->activateContext($user, $company, $branch);
        } catch (CompanyAccessException) {
            abort(403, 'Branch Panel access denied.');
        }

        if (! WorkspaceSession::matchesSubmittedVersion($request)) {
            abort(409, 'Workspace context changed in another tab. Reload and try again.');
        }

        WorkspaceSession::sync($request, $company->id, $branch->id);

        return $user;
    }

    private function assertSupportView(User $user, Company $company, Branch $branch): void
    {
        if (! $this->authorizer->allowsCustomer($user, PermissionCodes::SUPPORT_VIEW, $company, $branch)) {
            abort(403, 'Support access is not permitted.');
        }
    }

    private function assertSupportCreate(User $user, Company $company, Branch $branch): void
    {
        $this->assertSupportView($user, $company, $branch);

        if (! $this->authorizer->allowsCustomer($user, PermissionCodes::SUPPORT_CREATE, $company, $branch)) {
            abort(403, 'Support ticket creation is not permitted.');
        }
    }
}
