<?php

declare(strict_types=1);

namespace App\Http\Controllers\Owner;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Support\Enums\SupportTicketPriority;
use App\Domains\Support\Enums\SupportTicketSource;
use App\Domains\Support\Exceptions\SupportDomainException;
use App\Domains\Support\SupportAttachmentService;
use App\Domains\Support\SupportCategoryService;
use App\Domains\Support\SupportTicketAccess;
use App\Domains\Support\SupportTicketService;
use App\Http\Controllers\Concerns\ValidatesSupportAttachments;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Owner\Concerns\AuthorizesOwnerPanel;
use App\Models\Company;
use App\Models\Support\SupportCategory;
use App\Models\Support\SupportTicket;
use App\Models\Support\SupportTicketMessage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SupportTicketController extends Controller
{
    use AuthorizesOwnerPanel;
    use ValidatesSupportAttachments;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly SupportTicketService $tickets,
        private readonly SupportCategoryService $categories,
        private readonly SupportTicketAccess $ticketAccess,
        private readonly SupportAttachmentService $attachments,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->authorizeOwnerIdentity($request);
        $ownedCompanyIds = Company::query()
            ->where('owner_user_id', $user->id)
            ->whereNull('deleted_at')
            ->pluck('id');

        $tickets = SupportTicket::query()
            ->with(['company:id,name', 'category:id,name'])
            ->whereIn('company_id', $ownedCompanyIds)
            ->orderByDesc('created_at')
            ->paginate(25)
            ->withQueryString();

        return Inertia::render('owner/support/tickets/index', [
            'tickets' => [
                'data' => $tickets->getCollection()->map(fn (SupportTicket $ticket): array => [
                    'id' => $ticket->id,
                    'ticket_number' => $ticket->ticket_number,
                    'subject' => $ticket->subject,
                    'status' => $ticket->status->value,
                    'priority' => $ticket->priority->value,
                    'company_name' => $ticket->company?->name,
                    'category' => $ticket->category?->name,
                    'created_at' => $ticket->created_at?->toIso8601String(),
                    'show_url' => route('owner.support.tickets.show', $ticket),
                ])->values()->all(),
                'meta' => [
                    'current_page' => $tickets->currentPage(),
                    'last_page' => $tickets->lastPage(),
                    'total' => $tickets->total(),
                ],
            ],
            'links' => [
                'create' => route('owner.support.tickets.create'),
                'index' => route('owner.support.tickets.index'),
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        $user = $this->authorizeOwnerIdentity($request);
        $companies = Company::query()
            ->where('owner_user_id', $user->id)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name']);

        return Inertia::render('owner/support/tickets/create', [
            'companies' => $companies->map(fn (Company $company): array => [
                'id' => $company->id,
                'name' => $company->name,
            ])->values()->all(),
            'categories' => collect($this->categories->activeCategories())->map(fn (SupportCategory $c): array => [
                'id' => $c->id,
                'name' => $c->name,
            ])->values()->all(),
            'priorities' => array_map(fn (SupportTicketPriority $p): string => $p->value, SupportTicketPriority::cases()),
            'attachment_limits' => [
                'max_files' => SupportAttachmentService::MAX_ATTACHMENTS_PER_MESSAGE,
                'max_bytes' => (int) config('files.max_bytes'),
            ],
            'store_url' => route('owner.support.tickets.store'),
            'index_url' => route('owner.support.tickets.index'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->authorizeOwnerIdentity($request);

        $validated = $request->validate(array_merge([
            // Never accept company_id — RejectClientTenantIdentifiers (TB-SEC-002).
            'customer_company' => ['required', 'uuid', 'exists:companies,id'],
            'category_id' => ['required', 'uuid', 'exists:support_categories,id'],
            'subject' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:10000'],
            'priority' => ['nullable', Rule::enum(SupportTicketPriority::class)],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
        ], $this->supportAttachmentRules()));

        /** @var Company $company */
        $company = Company::query()->findOrFail($validated['customer_company']);
        if ((int) $company->owner_user_id !== (int) $user->id) {
            abort(403, 'Owner Panel access denied.');
        }

        $this->authorizeOwnerPanel($request, $company, $this->access);

        $headBranch = $company->branches()->whereNull('deactivated_at')->orderBy('created_at')->first();
        if ($headBranch === null
            || ! $this->authorizer->allowsCustomer($user, PermissionCodes::SUPPORT_CREATE, $company, $headBranch)
        ) {
            abort(403, 'Support ticket creation is not permitted.');
        }

        try {
            $ticket = $this->tickets->createCustomerTicket(
                $user,
                $company,
                $headBranch,
                SupportTicketSource::Owner,
                $validated,
                $this->attachments->normalizeUploads($request->file('attachments')),
            );
        } catch (SupportDomainException $e) {
            throw ValidationException::withMessages(['ticket' => $e->getMessage()]);
        }

        return redirect()
            ->route('owner.support.tickets.show', $ticket)
            ->with('success', 'Support ticket '.$ticket->ticket_number.' created.');
    }

    public function show(Request $request, SupportTicket $ticket): Response
    {
        $user = $this->authorizeOwnerIdentity($request);
        $company = $ticket->company;
        if ($company === null || (int) $company->owner_user_id !== (int) $user->id) {
            abort(404);
        }

        $this->authorizeOwnerPanel($request, $company, $this->access);

        try {
            $this->ticketAccess->assertCustomerCanView($user, $company, null, $ticket);
        } catch (SupportDomainException $e) {
            abort(403, $e->getMessage());
        }

        $this->tickets->markCustomerRead($ticket);

        $messages = $this->ticketAccess
            ->customerVisibleMessagesQuery($ticket, false)
            ->with(['author:id,name,email', 'attachments.storedFile'])
            ->get();

        return Inertia::render('owner/support/tickets/show', [
            'ticket' => [
                'id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'subject' => $ticket->subject,
                'status' => $ticket->status->value,
                'priority' => $ticket->priority->value,
                'category' => $ticket->category?->name,
                'company_name' => $company->name,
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
                        'owner.support.attachments.download',
                    ),
                ];
            })->values()->all(),
            'can_reply' => ($head = $company->branches()->whereNull('deactivated_at')->orderBy('created_at')->first()) !== null
                && $this->authorizer->allowsCustomer($user, PermissionCodes::SUPPORT_REPLY, $company, $head),
            'attachment_limits' => [
                'max_files' => SupportAttachmentService::MAX_ATTACHMENTS_PER_MESSAGE,
                'max_bytes' => (int) config('files.max_bytes'),
            ],
            'urls' => [
                'index' => route('owner.support.tickets.index'),
                'reply' => route('owner.support.tickets.reply', $ticket),
            ],
        ]);
    }

    public function reply(Request $request, SupportTicket $ticket): RedirectResponse
    {
        $user = $this->authorizeOwnerIdentity($request);
        $company = $ticket->company;
        if ($company === null || (int) $company->owner_user_id !== (int) $user->id) {
            abort(404);
        }

        $this->authorizeOwnerPanel($request, $company, $this->access);

        $validated = $request->validate(array_merge([
            'body' => ['required', 'string', 'max:10000'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
        ], $this->supportAttachmentRules()));

        try {
            $this->tickets->replyCustomer(
                $user,
                $company,
                null,
                $ticket,
                $validated['body'],
                $validated['idempotency_key'] ?? null,
                $this->attachments->normalizeUploads($request->file('attachments')),
            );
        } catch (SupportDomainException $e) {
            throw ValidationException::withMessages([
                $this->supportExceptionField($e->getMessage()) => $e->getMessage(),
            ]);
        }

        return back()->with('success', 'Reply sent to TruckBill Support.');
    }

    private function supportExceptionField(string $message): string
    {
        $normalized = strtolower($message);

        return str_contains($normalized, 'attachment') || str_contains($normalized, 'file')
            ? 'attachments'
            : 'body';
    }
}
