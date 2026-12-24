<?php

namespace App\Http\Controllers\Admin\Crm;

use App\Domains\Crm\CrmLeadWorkspacePresenter;
use App\Domains\Crm\Enums\InterestedProduct;
use App\Domains\Crm\Enums\LeadSource;
use App\Domains\Crm\Enums\LeadStatus;
use App\Domains\Crm\Exceptions\CrmDomainException;
use App\Domains\Crm\InterestedProductModules;
use App\Domains\Crm\LeadService;
use App\Domains\Crm\Onboarding\LeadOnboardingService;
use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionLifecycleStatus;
use App\Domains\Subscription\Lifecycle\LeadTrialEntitlementSyncService;
use App\Domains\Subscription\Lifecycle\LifecyclePolicyService;
use App\Domains\Support\SupportCrmSummaryService;
use App\Domains\Ulip\Access\UlipFeatureAvailability;
use App\Domains\Ulip\Enums\UlipEnvironment;
use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Company;
use App\Models\CompanySubscriptionTrial;
use App\Models\Crm\Lead;
use App\Models\Crm\LeadActivity;
use App\Models\Crm\LeadFollowUp;
use App\Models\InternalRoleAssignment;
use App\Models\State;
use App\Models\User;
use App\Rules\IndianMobileNumber;
use App\Support\Database\CaseInsensitiveLike;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class LeadController extends Controller
{
    public function __construct(
        private readonly LeadService $leads = new LeadService,
        private readonly LeadOnboardingService $onboarding = new LeadOnboardingService,
        private readonly InternalAuthorization $internalAuth = new InternalAuthorization,
        private readonly CrmLeadWorkspacePresenter $workspace = new CrmLeadWorkspacePresenter,
        private readonly SupportCrmSummaryService $supportSummary = new SupportCrmSummaryService,
        private readonly LeadTrialEntitlementSyncService $trialSync = new LeadTrialEntitlementSyncService,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->authorizeAnyCrm($request);

        $search = trim((string) ($request->query('q') ?? $request->query('search', '')));
        $rawStatus = $request->query('status', 'all');
        $product = trim((string) $request->query('product', ''));
        $assignedTo = trim((string) $request->query('assigned_to', ''));
        $followUp = trim((string) $request->query('follow_up', ''));
        $subscriptionStatus = trim((string) $request->query('subscription_status', 'all'));
        $requestedSort = trim((string) $request->query('sort', 'created_at'));
        $requestedDirection = strtolower(trim((string) $request->query('direction', 'desc')));

        $allowedSorts = ['name', 'contact_name', 'created_at', 'last_action_at', 'next_follow_up_at'];
        $sort = in_array($requestedSort, $allowedSorts, true) ? $requestedSort : 'created_at';
        $direction = $requestedDirection === 'asc' ? 'asc' : 'desc';

        $query = Lead::query()
            ->with([
                'assignee:id,name,email',
                'convertedCompany:id,name,gstin',
            ])
            ->withMax('activities as last_action_at', 'created_at')
            ->withMin(['followUps as next_open_follow_up_at' => fn ($q) => $q->whereNull('completed_at')], 'due_at');

        if (! $this->canViewAllLeads($actor)) {
            $query->where('assigned_to_user_id', $actor->id);
        }

        if ($search !== '') {
            $query->where(function ($builder) use ($search): void {
                CaseInsensitiveLike::whereAnyContains($builder, ['contact_name', 'email', 'company_name', 'city', 'state'], $search);
                $builder->orWhereHas('convertedCompany', function ($companyQuery) use ($search): void {
                    CaseInsensitiveLike::whereAnyContains($companyQuery, ['name', 'gstin'], $search);
                });
            });
        }

        if ($subscriptionStatus === 'none') {
            $query->whereNull('converted_company_id');
        } elseif ($subscriptionStatus !== '' && $subscriptionStatus !== 'all') {
            $matchingCompanyIds = $this->workspace->companyIdsMatchingSubscriptionFilter($subscriptionStatus);
            $query->whereIn('converted_company_id', $matchingCompanyIds);
        }

        $normalizedStatusFilter = 'all';
        if (is_array($rawStatus)) {
            $validStatuses = array_values(array_filter(
                array_map(static fn (mixed $v): ?string => LeadStatus::tryFrom(trim((string) $v))?->value, $rawStatus),
            ));
            if ($validStatuses !== []) {
                $query->whereIn('status', $validStatuses);
                $normalizedStatusFilter = implode(',', $validStatuses);
            }
        } else {
            $status = trim((string) $rawStatus);
            if ($status === 'active') {
                $query->whereIn('status', [
                    LeadStatus::New->value,
                    LeadStatus::Contacted->value,
                    LeadStatus::Qualified->value,
                    LeadStatus::OnboardingInviteSent->value,
                    LeadStatus::Onboarded->value,
                    LeadStatus::Trial->value,
                ]);
                $normalizedStatusFilter = 'active';
            } elseif ($status !== '' && $status !== 'all') {
                $statusEnum = LeadStatus::tryFrom($status);
                if ($statusEnum !== null) {
                    $query->where('status', $statusEnum->value);
                    $normalizedStatusFilter = $statusEnum->value;
                }
            }
        }

        if ($product !== '' && $product !== 'all') {
            $productEnum = InterestedProduct::tryFrom($product);
            if ($productEnum !== null) {
                if (in_array($productEnum->value, InterestedProductModules::SELECTABLE, true)) {
                    $query->where(function ($builder) use ($productEnum): void {
                        $builder->where('interested_product', $productEnum->value)
                            ->orWhereJsonContains('interested_products', $productEnum->value);
                    });
                } else {
                    $query->where('interested_product', $productEnum->value);
                }
            }
        }

        if ($this->canViewAllLeads($actor) && $assignedTo !== '' && $assignedTo !== 'all') {
            if ($assignedTo === 'unassigned') {
                $query->whereNull('assigned_to_user_id');
            } elseif (ctype_digit($assignedTo)) {
                $query->where('assigned_to_user_id', (int) $assignedTo);
            }
        }

        $now = Carbon::now();
        $todayStart = $now->copy()->startOfDay();
        $todayEnd = $now->copy()->endOfDay();

        if (in_array($followUp, ['overdue', 'due_today', 'upcoming'], true)) {
            $query->whereHas('followUps', function ($q) use ($followUp, $todayStart, $todayEnd): void {
                $q->whereNull('completed_at');
                if ($followUp === 'overdue') {
                    $q->where('due_at', '<', $todayStart);
                } elseif ($followUp === 'due_today') {
                    $q->whereBetween('due_at', [$todayStart, $todayEnd]);
                } else {
                    $q->where('due_at', '>', $todayEnd);
                }
            });
        }

        match ($sort) {
            'name', 'contact_name' => $query->orderBy('contact_name', $direction),
            'last_action_at' => $query->orderBy(
                LeadActivity::query()->selectRaw('max(created_at)')->whereColumn('lead_id', 'crm_leads.id'),
                $direction,
            ),
            'next_follow_up_at' => $query->orderBy(
                LeadFollowUp::query()->selectRaw('min(due_at)')->whereColumn('lead_id', 'crm_leads.id')->whereNull('completed_at'),
                $direction,
            ),
            default => $query->orderBy('created_at', $direction),
        };

        $leads = $query->paginate(25)->withQueryString();

        $convertedCompanies = $leads->getCollection()
            ->map(fn (Lead $lead): ?Company => $lead->convertedCompany)
            ->filter()
            ->unique('id')
            ->values();
        $subscriptionSummaries = $this->workspace->indexSubscriptionSummariesByCompanyId($convertedCompanies);

        return Inertia::render('admin/crm/leads/index', [
            'filters' => [
                'q' => $search,
                'status' => $normalizedStatusFilter,
                'product' => $product,
                'assigned_to' => $assignedTo,
                'follow_up' => $followUp,
                'subscription_status' => $subscriptionStatus === '' ? 'all' : $subscriptionStatus,
                'sort' => $sort,
                'direction' => $direction,
            ],
            'statuses' => array_map(fn (LeadStatus $s): string => $s->value, LeadStatus::cases()),
            'subscription_statuses' => array_map(
                fn (SubscriptionLifecycleStatus $status): string => $status->value,
                SubscriptionLifecycleStatus::cases(),
            ),
            'leads' => [
                'data' => $leads->getCollection()->map(function (Lead $lead) use ($todayStart, $todayEnd, $subscriptionSummaries): array {
                    $lastActionAt = $lead->getAttribute('last_action_at');
                    $nextFollowUpAt = $lead->getAttribute('next_open_follow_up_at');
                    $followUpStatus = null;
                    if ($nextFollowUpAt !== null) {
                        $due = Carbon::parse((string) $nextFollowUpAt);
                        if ($due->lt($todayStart)) {
                            $followUpStatus = 'overdue';
                        } elseif ($due->lte($todayEnd)) {
                            $followUpStatus = 'due_today';
                        } else {
                            $followUpStatus = 'upcoming';
                        }
                    }

                    $companyId = $lead->converted_company_id;
                    $subscription = $companyId !== null
                        ? ($subscriptionSummaries[$companyId] ?? null)
                        : null;

                    return [
                        'id' => $lead->id,
                        'contact_name' => $lead->contact_name,
                        'email' => $lead->email,
                        'mobile' => $lead->mobile,
                        'company_name' => $lead->company_name,
                        'associated_company_name' => $lead->convertedCompany?->name,
                        'associated_company_gstin' => $lead->convertedCompany?->gstin,
                        'city' => $lead->city,
                        'state' => $lead->state,
                        'status' => $lead->status->value,
                        'source' => $lead->source->value,
                        'interested_product' => $lead->interested_product->value,
                        'interested_products' => $lead->interestedProductCodes(),
                        'interested_product_labels' => InterestedProductModules::labels($lead->interestedProductCodes()),
                        'assignee' => $lead->assignee === null
                            ? null
                            : ($lead->assignee->name !== '' ? $lead->assignee->name : $lead->assignee->email),
                        'subscription_plan' => $subscription['subscription_plan'] ?? null,
                        'subscription_status' => $subscription['subscription_status'] ?? ($companyId === null ? 'none' : null),
                        'renewal_date' => $subscription['renewal_date'] ?? null,
                        'display_date_label' => $subscription['display_date_label'] ?? null,
                        'display_date' => $subscription['display_date'] ?? null,
                        'last_action_ago' => $lastActionAt !== null ? Carbon::parse((string) $lastActionAt)->diffForHumans() : null,
                        'follow_up_status' => $followUpStatus,
                        'show_url' => route('admin.crm.leads.show', $lead),
                    ];
                })->values()->all(),
                'meta' => [
                    'current_page' => $leads->currentPage(),
                    'last_page' => $leads->lastPage(),
                    'total' => $leads->total(),
                    'per_page' => $leads->perPage(),
                    'from' => $leads->firstItem(),
                    'to' => $leads->lastItem(),
                ],
            ],
            'urls' => [
                'index' => route('admin.crm.leads.index'),
                'create' => route('admin.crm.leads.create'),
                'dashboard' => route('admin.crm.dashboard'),
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        $actor = $this->authorizeCreateLead($request);

        return Inertia::render('admin/crm/leads/create', [
            'sources' => array_map(fn (LeadSource $s): string => $s->value, LeadSource::cases()),
            'products' => $this->selectableProductsPayload(),
            'assignable_users' => $this->isAdmin($actor)
                ? $this->leads->assignableInternalUsers()->map(fn (User $user): array => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                ])->values()->all()
                : [],
            'can_assign' => $this->isAdmin($actor),
            'store_url' => route('admin.crm.leads.store'),
            'index_url' => route('admin.crm.leads.index'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = $this->authorizeCreateLead($request);

        if ($request->filled('assigned_to_user_id') && ! $this->isAdmin($actor)) {
            abort(403, 'You are not authorized to assign leads.');
        }

        $validated = $request->validate($this->leadFormRules());

        if (! $this->isAdmin($actor) && empty($validated['assigned_to_user_id'])) {
            $validated['assigned_to_user_id'] = $actor->id;
        }

        try {
            $lead = $this->leads->create($actor, $validated);
        } catch (CrmDomainException $e) {
            $message = $e->getMessage();
            $field = str_contains($message, 'CIN') ? 'cin' : 'email';
            throw ValidationException::withMessages([$field => $message]);
        }

        return redirect()
            ->route('admin.crm.leads.show', $lead)
            ->with('success', 'Lead created.');
    }

    public function edit(Request $request, Lead $lead): Response
    {
        $actor = $this->authorizeMutateLead($request, $lead);

        $matched = $this->matchGeography($lead->state, $lead->city);

        $trialSummary = $this->trialEntitlementSummary($lead);
        $activeTrial = $this->trialSync->activeTrialForLead($lead);
        $removalWarningsByEmpty = [];
        if ($activeTrial !== null) {
            foreach (InterestedProductModules::SELECTABLE as $code) {
                $without = array_values(array_diff($lead->interestedProductCodes(), [$code]));
                $warnings = $this->leads->trialProductRemovalWarnings($lead, $without);
                if ($warnings !== []) {
                    $removalWarningsByEmpty[$code] = $warnings;
                }
            }
        }

        return Inertia::render('admin/crm/leads/edit', [
            'lead' => [
                'id' => $lead->id,
                'contact_name' => $lead->contact_name,
                'email' => $lead->email,
                'mobile' => $lead->mobile,
                'company_name' => $lead->company_name,
                'cin' => $lead->cin,
                'state' => $lead->state,
                'city' => $lead->city,
                'state_id' => $matched['state_id'],
                'city_id' => $matched['city_id'],
                'source' => $lead->source->value,
                'interested_product' => $lead->interested_product->value,
                'interested_products' => $lead->interestedProductCodes(),
                'remarks' => $lead->remarks,
                'assigned_to_user_id' => $lead->assigned_to_user_id,
            ],
            'sources' => array_map(fn (LeadSource $s): string => $s->value, LeadSource::cases()),
            'products' => $this->selectableProductsPayload(),
            'assignable_users' => $this->isAdmin($actor)
                ? $this->leads->assignableInternalUsers()->map(fn (User $user): array => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                ])->values()->all()
                : [],
            'can_assign' => $this->isAdmin($actor),
            'active_trial' => $activeTrial !== null,
            'trial' => $trialSummary,
            'product_removal_warnings' => $removalWarningsByEmpty,
            'update_url' => route('admin.crm.leads.update', $lead),
            'show_url' => route('admin.crm.leads.show', $lead),
            'index_url' => route('admin.crm.leads.index'),
        ]);
    }

    public function update(Request $request, Lead $lead): RedirectResponse
    {
        $actor = $this->authorizeMutateLead($request, $lead);

        if (
            $request->exists('assigned_to_user_id')
            && (int) $request->input('assigned_to_user_id') !== (int) $lead->assigned_to_user_id
            && ! $this->isAdmin($actor)
        ) {
            abort(403, 'You are not authorized to reassign leads.');
        }

        $validated = $request->validate($this->leadFormRules(forUpdate: true));

        $warnings = [];
        if (array_key_exists('interested_products', $validated)) {
            $rawProducts = $validated['interested_products'] ?? [];
            $productList = [];
            if (is_array($rawProducts)) {
                foreach ($rawProducts as $rawProduct) {
                    if (is_string($rawProduct) || $rawProduct instanceof InterestedProduct) {
                        $productList[] = $rawProduct;
                    }
                }
            }
            $warnings = $this->leads->trialProductRemovalWarnings(
                $lead,
                InterestedProductModules::normalize($productList),
            );
        }

        try {
            $this->leads->update($actor, $lead, $validated);
        } catch (CrmDomainException $e) {
            $message = $e->getMessage();
            $field = match (true) {
                str_contains($message, 'reason') => 'trial_product_change_reason',
                str_contains($message, 'interested product') => 'interested_products',
                str_contains($message, 'Remark') => 'remarks',
                str_contains($message, 'CIN') => 'cin',
                default => 'email',
            };
            throw ValidationException::withMessages([$field => $message]);
        }

        $flash = ['success' => 'Lead updated.'];
        if ($warnings !== []) {
            $flash['warning'] = implode(' ', $warnings);
        }

        return redirect()
            ->route('admin.crm.leads.show', $lead)
            ->with($flash);
    }

    public function show(Request $request, Lead $lead): Response
    {
        $actor = $this->authorizeAnyCrm($request);
        $this->assertCanView($actor, $lead);

        $lead->load([
            'assignee:id,name,email',
            'followUps' => fn ($q) => $q->with('assignee:id,name,email')->orderByDesc('due_at'),
            'convertedCompany:id,name,gstin,pan,owner_user_id',
            'convertedCompany.owner:id,name,email',
            'convertedUser:id,name,email',
        ]);
        $lead->setRelation(
            'activities',
            $lead->activities()->with('actor:id,name,email')->newestFirst()->limit(50)->get(),
        );

        $statusTransitions = array_values(array_filter(
            $lead->status->allowedTransitions(),
            fn (LeadStatus $status): bool => $status !== LeadStatus::Converted,
        ));

        $canMutate = $this->canMutate($actor, $lead);
        $canSendOnboarding = $this->canInvite($actor, $lead);
        $canInvite = $canSendOnboarding && $lead->status->canReceiveOnboardingInvite() && filled($lead->email);
        $canRecordDirectPayment = $this->internalAuth->allowsAny($actor, [
            PermissionCodes::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_RECORD,
            PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE,
        ]);

        $ownerWorkspace = $this->workspace->ownerAndCompaniesPayload($lead, $canRecordDirectPayment);
        $companyIds = array_map(
            static fn (array $row): string => (string) $row['id'],
            $ownerWorkspace['companies'],
        );
        $billingSummary = $this->workspace->paymentAndInvoiceSummary($companyIds, $lead);
        $primaryCompanyId = $lead->converted_company_id ?? ($companyIds[0] ?? null);
        $supportSummary = $this->supportSummary->forCompanies($companyIds);
        if ($primaryCompanyId !== null) {
            $supportSummary['create_url'] = route('admin.support.tickets.create', [
                'customer_company' => $primaryCompanyId,
                'crm_lead' => $lead->id,
            ]);
        }

        return Inertia::render('admin/crm/leads/show', [
            'lead' => [
                'id' => $lead->id,
                'contact_name' => $lead->contact_name,
                'email' => $lead->email,
                'mobile' => $lead->mobile,
                'company_name' => $lead->company_name,
                'cin' => $lead->cin,
                'state' => $lead->state,
                'city' => $lead->city,
                'status' => $lead->status->value,
                'source' => $lead->source->value,
                'source_channel' => $lead->source_channel,
                'interested_product' => $lead->interested_product->value,
                'interested_products' => $lead->interestedProductCodes(),
                'interested_product_labels' => InterestedProductModules::labels($lead->interestedProductCodes()),
                'remarks' => $lead->remarks,
                'utm_source' => $lead->utm_source,
                'utm_medium' => $lead->utm_medium,
                'utm_campaign' => $lead->utm_campaign,
                'landing_url' => $lead->landing_url,
                'referrer' => $lead->referrer,
                'assignee' => $lead->assignee === null ? null : [
                    'id' => $lead->assignee->id,
                    'name' => $lead->assignee->name,
                    'email' => $lead->assignee->email,
                ],
                'allowed_transitions' => array_map(
                    fn (LeadStatus $s): string => $s->value,
                    $statusTransitions,
                ),
                'converted_company' => $lead->convertedCompany === null ? null : [
                    'id' => $lead->convertedCompany->id,
                    'name' => $lead->convertedCompany->name,
                ],
                'can_invite' => $canInvite,
                'can_update' => $canMutate,
                'can_delete' => $this->isAdmin($actor),
                'edit_url' => $canMutate ? route('admin.crm.leads.edit', $lead) : null,
            ],
            'follow_ups' => $lead->followUps->map(fn (LeadFollowUp $followUp): array => [
                'id' => $followUp->id,
                'due_at' => $followUp->due_at->timezone('Asia/Kolkata')->format('d-m-Y H:i'),
                'notes' => $followUp->notes,
                'completed_at' => $followUp->completed_at?->timezone('Asia/Kolkata')->format('d-m-Y H:i'),
                'completion_notes' => $followUp->completion_notes,
                'assignee' => $followUp->assignee?->email,
                'is_overdue' => $followUp->completed_at === null && $followUp->due_at->isPast(),
                'complete_url' => $followUp->completed_at === null && $canMutate
                    ? route('admin.crm.leads.follow-ups.complete', [$lead, $followUp])
                    : null,
            ])->values()->all(),
            'activities' => $lead->activities->map(fn (LeadActivity $activity): array => [
                'id' => $activity->id,
                'activity_type' => $activity->activity_type,
                'body' => $activity->body,
                'is_note' => $activity->activity_type === 'note',
                'actor' => $activity->actor !== null
                    ? ($activity->actor->name !== '' ? $activity->actor->name : $activity->actor->email)
                    : null,
                'created_at' => $activity->created_at?->timezone('Asia/Kolkata')->format('d-m-Y H:i'),
            ])->values()->all(),
            'assignable_users' => $this->isAdmin($actor)
                ? $this->leads->assignableInternalUsers()->map(fn (User $user): array => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                ])->values()->all()
                : [],
            'can_update' => $canMutate,
            'can_assign' => $this->isAdmin($actor) && ! $lead->status->isTerminal(),
            'can_delete' => $this->isAdmin($actor),
            'can_invite' => $canInvite,
            'onboarding' => $this->onboardingSummary($lead, $canSendOnboarding),
            'owner_workspace' => $ownerWorkspace,
            'billing_summary' => $billingSummary,
            'support_summary' => $supportSummary,
            'can_record_direct_payment' => $canRecordDirectPayment && $primaryCompanyId !== null,
            'ulip_verify' => app(UlipFeatureAvailability::class)->featureAvailable(UlipFeatureAvailability::FEATURE_MCA)
                ? [
                    'can_verify' => $canMutate && $this->internalAuth->allows($actor, PermissionCodes::INTERNAL_ULIP_MCA_EXECUTE),
                    'production_blocked' => UlipEnvironment::fromApp() === UlipEnvironment::Production
                        && ! (bool) config('ulip.mca_crm_purpose_enabled', false),
                    'last_result' => $request->session()->get('lead_ulip_verify_'.$lead->id),
                    'verify_url' => route('admin.crm.leads.ulip.verify', $lead),
                    'apply_url' => route('admin.crm.leads.ulip.apply', $lead),
                ]
                : null,
            'urls' => [
                'index' => route('admin.crm.leads.index'),
                'transition' => route('admin.crm.leads.transition', $lead),
                'assign' => route('admin.crm.leads.assign', $lead),
                'follow_up' => route('admin.crm.leads.follow-ups.store', $lead),
                'note' => route('admin.crm.leads.notes.store', $lead),
                'invite' => route('admin.crm.leads.invite', $lead),
                'invite_resend' => route('admin.crm.leads.invite.resend', $lead),
                'invite_revoke' => route('admin.crm.leads.invite.revoke', $lead),
                'destroy' => route('admin.crm.leads.destroy', $lead),
                'direct_payment' => $canRecordDirectPayment && $primaryCompanyId !== null
                    ? route('admin.direct-payments.create', [
                        'customer_company' => $primaryCompanyId,
                        'crm_lead' => $lead->id,
                    ])
                    : null,
                'invoice' => $canRecordDirectPayment
                    ? route('admin.subscription-invoices.create', array_filter([
                        'customer_company' => $primaryCompanyId,
                        'crm_lead' => $lead->id,
                    ]))
                    : null,
            ],
        ]);
    }

    public function transition(Request $request, Lead $lead): RedirectResponse
    {
        $actor = $this->authorizeMutateLead($request, $lead);

        $validated = $request->validate([
            'status' => ['required', Rule::enum(LeadStatus::class)],
            'remark' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->leads->transition(
                $actor,
                $lead,
                LeadStatus::from($validated['status']),
                (string) ($validated['remark'] ?? ''),
            );
        } catch (CrmDomainException $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.crm.leads.show', $lead)
            ->with('success', 'Lead status updated.');
    }

    public function assign(Request $request, Lead $lead): RedirectResponse
    {
        $actor = $this->assertInternal($request);
        if (! $this->isAdmin($actor)) {
            abort(403, 'You are not authorized to assign leads.');
        }

        $validated = $request->validate([
            'assigned_to_user_id' => ['required', 'integer', 'exists:users,id'],
            'remark' => ['required', 'string', 'max:1000'],
        ]);

        $assignee = User::query()->whereKey($validated['assigned_to_user_id'])->firstOrFail();

        try {
            $this->leads->assign($actor, $lead, $assignee, $validated['remark']);
        } catch (CrmDomainException $e) {
            throw ValidationException::withMessages(['assigned_to_user_id' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.crm.leads.show', $lead)
            ->with('success', 'Lead assigned.');
    }

    public function storeFollowUp(Request $request, Lead $lead): RedirectResponse
    {
        $actor = $this->authorizeMutateLead($request, $lead);

        $validated = $request->validate([
            'due_at' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'assigned_to_user_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        try {
            $this->leads->scheduleFollowUp($actor, $lead, $validated);
        } catch (CrmDomainException $e) {
            throw ValidationException::withMessages(['due_at' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.crm.leads.show', $lead)
            ->with('success', 'Follow-up scheduled.');
    }

    public function completeFollowUp(Request $request, Lead $lead, LeadFollowUp $followUp): RedirectResponse
    {
        $actor = $this->authorizeMutateLead($request, $lead);

        if ($followUp->lead_id !== $lead->id) {
            abort(404);
        }

        $validated = $request->validate([
            'remark' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $this->leads->completeFollowUp($actor, $followUp, (string) ($validated['remark'] ?? ''));
        } catch (CrmDomainException $e) {
            throw ValidationException::withMessages(['remark' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.crm.leads.show', $lead)
            ->with('success', 'Follow-up completed.');
    }

    public function storeNote(Request $request, Lead $lead): RedirectResponse
    {
        $actor = $this->authorizeMutateLead($request, $lead);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
        ]);

        try {
            $this->leads->addNote($actor, $lead, $validated['body']);
        } catch (CrmDomainException $e) {
            throw ValidationException::withMessages(['body' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.crm.leads.show', $lead)
            ->with('success', 'Note added.');
    }

    public function invite(Request $request, Lead $lead): RedirectResponse
    {
        $actor = $this->authorizeInviteLead($request, $lead);

        try {
            $result = $this->onboarding->sendInvite($actor, $lead);
        } catch (CrmDomainException $e) {
            throw ValidationException::withMessages(['invite' => $e->getMessage()]);
        }

        $message = 'Onboarding invitation '.$result['invitation']->delivery_status.'.';
        if (in_array(config('mail.default'), ['array', 'log'], true)) {
            $message .= ' Test link: '.$result['accept_url'];
        }

        return redirect()
            ->route('admin.crm.leads.show', $lead)
            ->with('success', $message)
            ->with('onboarding_accept_url', $result['accept_url']);
    }

    public function resendInvite(Request $request, Lead $lead): RedirectResponse
    {
        $actor = $this->authorizeInviteLead($request, $lead);

        try {
            $result = $this->onboarding->resendInvite($actor, $lead);
        } catch (CrmDomainException $e) {
            throw ValidationException::withMessages(['invite' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.crm.leads.show', $lead)
            ->with('success', 'Onboarding invitation resent.')
            ->with('onboarding_accept_url', $result['accept_url']);
    }

    public function revokeInvite(Request $request, Lead $lead): RedirectResponse
    {
        $actor = $this->authorizeInviteLead($request, $lead);

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:500'],
        ]);

        try {
            $this->onboarding->revokeInvite($actor, $lead, $validated['remark']);
        } catch (CrmDomainException $e) {
            throw ValidationException::withMessages(['remark' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.crm.leads.show', $lead)
            ->with('success', 'Onboarding invitation revoked.');
    }

    public function destroy(Request $request, Lead $lead): RedirectResponse
    {
        $actor = $this->assertInternal($request);
        if (! $this->isAdmin($actor)) {
            abort(403, 'You are not authorized to delete leads.');
        }

        $validated = $request->validate([
            'remark' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $this->leads->softDelete($actor, $lead, (string) ($validated['remark'] ?? 'Lead deleted'));
        } catch (CrmDomainException $e) {
            throw ValidationException::withMessages(['remark' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.crm.leads.index')
            ->with('success', 'Lead deleted.');
    }

    /**
     * @return array<string, mixed>
     */
    private function onboardingSummary(Lead $lead, bool $canSendOnboarding): array
    {
        $invitation = $this->onboarding->latestInvitation($lead);
        $trialDays = app(LifecyclePolicyService::class)->trialDays();
        $leadProducts = $lead->interestedProductCodes();
        $trialSummary = $this->trialEntitlementSummary($lead);

        if ($invitation === null) {
            return [
                'status' => 'not_invited',
                'recipient' => $lead->email,
                'interested_products' => $leadProducts,
                'interested_product_labels' => InterestedProductModules::labels($leadProducts),
                'trial_days' => $trialDays,
                'trial' => $trialSummary,
                'can_send' => $canSendOnboarding
                    && $lead->status->canReceiveOnboardingInvite()
                    && filled($lead->email)
                    && $lead->hasSelectableInterestedProducts(),
                'can_resend' => false,
                'can_revoke' => false,
                'accept_url' => null,
            ];
        }

        $inviteProducts = $invitation->approvedProductCodes();

        return [
            'status' => $invitation->statusLabel(),
            'recipient' => $invitation->email,
            'sent_at' => $invitation->sent_at?->timezone('Asia/Kolkata')->format('d-m-Y H:i'),
            'expires_at' => $invitation->expires_at->timezone('Asia/Kolkata')->format('d-m-Y H:i'),
            'completed_at' => $invitation->used_at?->timezone('Asia/Kolkata')->format('d-m-Y H:i'),
            'delivery_status' => $invitation->delivery_status,
            'completed_user_id' => $invitation->completed_user_id,
            'interested_products' => $inviteProducts !== [] ? $inviteProducts : $leadProducts,
            'interested_product_labels' => InterestedProductModules::labels(
                $inviteProducts !== [] ? $inviteProducts : $leadProducts
            ),
            'invitation_products' => $inviteProducts,
            'invitation_product_labels' => InterestedProductModules::labels($inviteProducts),
            'trial_days' => $trialDays,
            'trial' => $trialSummary,
            'can_send' => $canSendOnboarding
                && ! $invitation->isActive()
                && $lead->status->canReceiveOnboardingInvite()
                && filled($lead->email)
                && $lead->hasSelectableInterestedProducts(),
            'can_resend' => $canSendOnboarding && ($invitation->isActive() || $invitation->statusLabel() === 'expired'),
            'can_revoke' => $canSendOnboarding && $invitation->isActive(),
            'accept_url' => null,
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function selectableProductsPayload(): array
    {
        return array_map(
            static fn (string $code): array => [
                'value' => $code,
                'label' => InterestedProductModules::labels([$code])[0] ?? $code,
            ],
            InterestedProductModules::SELECTABLE,
        );
    }

    /**
     * @return array{
     *     products: list<string>,
     *     product_labels: list<string>,
     *     starts_at: string|null,
     *     ends_at: string|null,
     *     remaining_days: int|null,
     *     status: string|null
     * }|null
     */
    private function trialEntitlementSummary(Lead $lead): ?array
    {
        $active = $this->trialSync->activeTrialForLead($lead);
        $trial = $active;

        if ($trial === null) {
            $companyId = $lead->converted_company_id;
            if ($companyId === null && $lead->converted_user_id !== null) {
                $companyId = Company::query()
                    ->where('owner_user_id', $lead->converted_user_id)
                    ->orderBy('created_at')
                    ->value('id');
            }

            if ($companyId === null) {
                return null;
            }

            $trial = CompanySubscriptionTrial::query()->where('company_id', $companyId)->first();
        }

        if ($trial === null) {
            return null;
        }

        $company = Company::query()->find($trial->company_id);
        $codes = $company instanceof Company && $trial->ends_at->isFuture()
            ? $this->trialSync->resolveActiveTrialModuleCodes($company)
            : (is_array($trial->trialed_modules)
                ? InterestedProductModules::normalize($trial->trialed_modules)
                : []);

        $remaining = null;
        if ($trial->ends_at->isFuture()) {
            $remaining = (int) now()->startOfDay()->diffInDays($trial->ends_at->copy()->startOfDay());
        }

        return [
            'products' => $codes,
            'product_labels' => InterestedProductModules::labels($codes),
            'starts_at' => $trial->starts_at->timezone('Asia/Kolkata')->format('d-m-Y H:i'),
            'ends_at' => $trial->ends_at->timezone('Asia/Kolkata')->format('d-m-Y H:i'),
            'remaining_days' => $remaining,
            'status' => $trial->ends_at->isFuture() ? 'active' : 'expired',
        ];
    }

    private function assertInternal(Request $request): User
    {
        $actor = $request->user();
        if (! $actor instanceof User || ! $actor->isInternal() || ! $actor->isActive()) {
            abort(403, 'Internal CRM access required.');
        }

        return $actor;
    }

    private function authorizeAnyCrm(Request $request): User
    {
        $actor = $this->assertInternal($request);
        if (! $this->isAdmin($actor) && ! $this->internalAuth->allowsAny($actor, [
            PermissionCodes::INTERNAL_CRM_VIEW,
            PermissionCodes::INTERNAL_CRM_CREATE,
            PermissionCodes::INTERNAL_CRM_EDIT,
            PermissionCodes::INTERNAL_CRM_MANAGE,
        ])) {
            abort(403, 'CRM permission required.');
        }

        return $actor;
    }

    private function authorizeCreateLead(Request $request): User
    {
        $actor = $this->assertInternal($request);
        if (! $this->isAdmin($actor) && ! $this->internalAuth->allows($actor, PermissionCodes::INTERNAL_CRM_CREATE)) {
            abort(403, 'CRM lead creation permission required.');
        }

        return $actor;
    }

    private function authorizeMutateLead(Request $request, Lead $lead): User
    {
        $actor = $this->assertInternal($request);
        if (! $this->canMutate($actor, $lead)) {
            abort(403, 'You are not authorized to modify this lead.');
        }

        return $actor;
    }

    private function authorizeInviteLead(Request $request, Lead $lead): User
    {
        $actor = $this->assertInternal($request);
        if (! $this->canInvite($actor, $lead)) {
            abort(403, 'You are not authorized to manage onboarding invitations for this lead.');
        }

        return $actor;
    }

    private function canInvite(User $actor, Lead $lead): bool
    {
        if (! $this->canMutate($actor, $lead)) {
            return false;
        }

        return $this->isAdmin($actor)
            || $this->internalAuth->allows($actor, PermissionCodes::INTERNAL_ONBOARDING_MANAGE);
    }

    private function isAdmin(User $actor): bool
    {
        if ($actor->isSuperAdmin() || $this->internalAuth->allows($actor, PermissionCodes::INTERNAL_CRM_MANAGE)) {
            return true;
        }

        return InternalRoleAssignment::query()
            ->where('user_id', $actor->id)
            ->whereNull('deactivated_at')
            ->whereHas('role', fn ($q) => $q->where('slug', 'internal.admin'))
            ->exists();
    }

    private function isReadOnlySupport(User $actor): bool
    {
        $isSupport = InternalRoleAssignment::query()
            ->where('user_id', $actor->id)
            ->whereNull('deactivated_at')
            ->whereHas('role', fn ($q) => $q->where('slug', 'internal.support_executive'))
            ->exists();

        if (! $isSupport) {
            return false;
        }

        return ! $this->internalAuth->allowsAny($actor, [
            PermissionCodes::INTERNAL_CRM_CREATE,
            PermissionCodes::INTERNAL_CRM_EDIT,
            PermissionCodes::INTERNAL_CRM_MANAGE,
        ]);
    }

    private function canViewAllLeads(User $actor): bool
    {
        if ($this->isAdmin($actor)) {
            return true;
        }

        return $this->isReadOnlySupport($actor) && $this->internalAuth->allows($actor, PermissionCodes::INTERNAL_CRM_VIEW);
    }

    private function assertCanView(User $actor, Lead $lead): void
    {
        if ($this->canViewAllLeads($actor)) {
            return;
        }

        if ((int) $lead->assigned_to_user_id !== (int) $actor->id) {
            abort(403, 'You may only view leads assigned to you.');
        }
    }

    private function canMutate(User $actor, Lead $lead): bool
    {
        if ($this->isAdmin($actor)) {
            return true;
        }

        if ($this->isReadOnlySupport($actor)) {
            return false;
        }

        if (! $this->internalAuth->allowsAny($actor, [PermissionCodes::INTERNAL_CRM_EDIT, PermissionCodes::INTERNAL_CRM_CREATE])) {
            return false;
        }

        return (int) $lead->assigned_to_user_id === (int) $actor->id;
    }

    /**
     * @return array<string, mixed>
     */
    private function leadFormRules(bool $forUpdate = false): array
    {
        if ($forUpdate) {
            return [
                'contact_name' => ['sometimes', 'required', 'string', 'max:255'],
                'email' => ['sometimes', 'nullable', 'email', 'max:255'],
                'mobile' => ['sometimes', 'nullable', 'string', new IndianMobileNumber],
                'company_name' => ['sometimes', 'nullable', 'string', 'max:255'],
                'cin' => ['sometimes', 'nullable', 'string', 'max:21'],
                'state' => ['sometimes', 'nullable', 'string', 'max:100'],
                'city' => ['sometimes', 'nullable', 'string', 'max:100'],
                'state_id' => ['sometimes', 'nullable', 'uuid'],
                'city_id' => ['sometimes', 'nullable', 'uuid'],
                'source' => ['sometimes', 'required', Rule::enum(LeadSource::class)],
                'interested_products' => ['sometimes', 'nullable', 'array'],
                'interested_products.*' => ['string', Rule::in(InterestedProductModules::SELECTABLE)],
                'interested_product' => ['sometimes', 'nullable', Rule::enum(InterestedProduct::class)],
                'status' => ['sometimes', 'required', Rule::enum(LeadStatus::class)],
                'remark' => ['sometimes', 'nullable', 'string', 'max:1000'],
                'remarks' => ['sometimes', 'nullable', 'string', 'max:2000'],
                'trial_product_change_reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
                'assigned_to_user_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
                'duplicate_override' => ['prohibited'],
                'duplicate_override_remark' => ['prohibited'],
            ];
        }

        return [
            'contact_name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'mobile' => ['nullable', 'string', new IndianMobileNumber],
            'company_name' => ['nullable', 'string', 'max:255'],
            'cin' => ['nullable', 'string', 'max:21'],
            'state' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'state_id' => ['nullable', 'uuid'],
            'city_id' => ['nullable', 'uuid'],
            'source' => ['required', Rule::enum(LeadSource::class)],
            'interested_products' => ['nullable', 'array'],
            'interested_products.*' => ['string', Rule::in(InterestedProductModules::SELECTABLE)],
            'interested_product' => ['nullable', Rule::enum(InterestedProduct::class)],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'assigned_to_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'duplicate_override' => ['sometimes', 'boolean'],
            'duplicate_override_remark' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * Exact-name hydrate against geographic masters for edit UX only.
     * Lead storage remains text; unmatched custom values keep empty IDs.
     *
     * @return array{state_id: string|null, city_id: string|null}
     */
    private function matchGeography(?string $stateName, ?string $cityName): array
    {
        $stateId = null;
        $cityId = null;

        if (filled($stateName)) {
            $state = State::query()
                ->whereRaw('lower(name) = ?', [mb_strtolower(trim($stateName))])
                ->where('is_active', true)
                ->first();
            $stateId = $state?->id;
        }

        if (filled($cityName) && $stateId !== null) {
            $city = City::query()
                ->where('state_id', $stateId)
                ->whereRaw('lower(name) = ?', [mb_strtolower(trim($cityName))])
                ->where('is_active', true)
                ->first();
            $cityId = $city?->id;
        }

        return [
            'state_id' => $stateId,
            'city_id' => $cityId,
        ];
    }
}
