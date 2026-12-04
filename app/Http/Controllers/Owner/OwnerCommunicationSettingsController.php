<?php

declare(strict_types=1);

namespace App\Http\Controllers\Owner;

use App\Domains\Communications\CommunicationProviderRegistry;
use App\Domains\Communications\CommunicationRecoveryService;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Domains\Company\CompanyAccessService;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Owner\Concerns\AuthorizesOwnerPanel;
use App\Models\Branch;
use App\Models\CommunicationCreditLedgerEntry;
use App\Models\CommunicationDeliveryRequest;
use App\Models\CommunicationEvent;
use App\Models\CommunicationTemplate;
use App\Models\Company;
use App\Models\CompanyCommunicationPreference;
use App\Models\NotificationPreference;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

final class OwnerCommunicationSettingsController extends Controller
{
    use AuthorizesOwnerPanel;

    private const ALLOWED_RECIPIENT_ROLES = [
        'owner',
        'admin',
        'operator',
        'customer',
        'consignor',
        'consignee',
        'transporter',
        'truck_owner',
        'driver',
    ];

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly CommunicationProviderRegistry $providers = new CommunicationProviderRegistry,
        private readonly CommunicationRecoveryService $recovery = new CommunicationRecoveryService,
    ) {}

    public function index(Request $request, ?Company $company = null): Response
    {
        $company = $this->resolveExplicitCompany($request, $company);
        $user = $this->authorizeOwnerPanel($request, $company, $this->access)['user'];

        $branches = Branch::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name', 'deactivated_at']);

        $requestedBranchId = trim((string) $request->query('branch_scope', ''));
        $selectedBranch = null;
        if ($requestedBranchId !== '') {
            $selectedBranch = $branches->firstWhere('id', $requestedBranchId);
            if ($selectedBranch === null) {
                abort(404);
            }
        }

        $events = CommunicationEvent::query()->where('is_active', true)->orderBy('category')->orderBy('code')->get();
        $templates = CommunicationTemplate::query()
            ->where('is_active', true)
            ->where('approval_status', 'approved')
            ->orderBy('event_code')
            ->orderBy('language')
            ->get();

        $companyScope = CompanyCommunicationPreference::scopeKeyFor(null);
        $branchScope = $selectedBranch !== null ? CompanyCommunicationPreference::scopeKeyFor($selectedBranch->id) : null;

        $policyRows = CompanyCommunicationPreference::query()
            ->where('company_id', $company->id)
            ->whereIn('branch_scope_key', array_values(array_filter([$companyScope, $branchScope])))
            ->get();

        $companyPolicies = [];
        $branchPolicies = [];
        foreach ($policyRows as $row) {
            $key = $row->event_code.'|'.$row->channel;
            if ($row->branch_scope_key === $companyScope) {
                $companyPolicies[$key] = $row;
            } elseif ($branchScope !== null && $row->branch_scope_key === $branchScope) {
                $branchPolicies[$key] = $row;
            }
        }

        $legacyUserPrefs = NotificationPreference::query()
            ->where('company_id', $company->id)
            ->where('user_id', $user->id)
            ->get()
            ->groupBy('event_code');

        $policies = [];
        foreach ($events as $event) {
            foreach (['in_app', 'email', 'sms', 'whatsapp'] as $channel) {
                $key = $event->code.'|'.$channel;
                $override = $branchPolicies[$key] ?? null;
                $base = $companyPolicies[$key] ?? null;
                $effective = $override ?? $base;

                $legacyMatch = $legacyUserPrefs->get($event->code)?->firstWhere('channel', $channel);
                $defaultEnabled = $legacyMatch !== null ? (bool) $legacyMatch->enabled : true;

                $policies[] = [
                    'event_code' => $event->code,
                    'channel' => $channel,
                    'enabled' => $effective !== null ? $effective->enabled : $defaultEnabled,
                    'dispatch_mode' => $effective !== null ? $effective->dispatch_mode : ($channel === 'in_app' ? 'auto' : 'manual'),
                    'recipient_roles' => $effective !== null && is_array($effective->recipient_roles) ? $effective->recipient_roles : [],
                    'is_branch_override' => $override !== null,
                ];
            }
        }

        $availableMicros = CommunicationCreditLedgerEntry::query()
            ->where('company_id', $company->id)
            ->selectRaw('channel, SUM(amount_micros) as total')
            ->groupBy('channel')
            ->pluck('total', 'channel');

        $creditLedger = CommunicationCreditLedgerEntry::query()
            ->where('company_id', $company->id)
            ->orderByDesc('created_at')
            ->limit(25)
            ->get();

        $deliveries = CommunicationDeliveryRequest::query()
            ->where('company_id', $company->id)
            ->with(['attempts' => fn ($q) => $q->orderByDesc('attempt_number')])
            ->orderByDesc('created_at')
            ->limit(30)
            ->get();

        $channelAvailability = [
            'email' => $this->providers->channelAvailability(CommunicationChannel::Email),
            'sms' => $this->providers->channelAvailability(CommunicationChannel::Sms),
            'whatsapp' => $this->providers->channelAvailability(CommunicationChannel::WhatsApp),
        ];

        return Inertia::render('owner/communication-settings/index', [
            'company' => [
                'id' => $company->id,
                'name' => $company->name,
            ],
            'branches' => $branches->map(fn (Branch $b): array => [
                'id' => $b->id,
                'name' => $b->name,
                'is_active' => $b->deactivated_at === null,
            ])->values(),
            'selected_branch_id' => $selectedBranch?->id,
            'events' => $events->map(fn (CommunicationEvent $row): array => [
                'code' => $row->code,
                'name' => $row->name,
                'category' => $row->category,
                'mandatory' => $row->mandatory,
            ])->values(),
            'templates' => $templates->map(fn (CommunicationTemplate $row): array => [
                'id' => $row->id,
                'event_code' => $row->event_code,
                'channel' => $row->channel,
                'language' => $row->language,
                'name' => $row->name,
                'version' => $row->version,
            ])->values(),
            'preferences' => $legacyUserPrefs->map(fn ($group, $eventCode): array => [
                'event_code' => $eventCode,
                'channels' => $group->map(fn (NotificationPreference $pref): array => [
                    'channel' => $pref->channel,
                    'enabled' => $pref->enabled,
                ])->values(),
            ])->values(),
            'policies' => $policies,
            'channel_availability' => $channelAvailability,
            'credit_balances' => collect(['email', 'sms', 'whatsapp'])->map(fn (string $channel): array => [
                'channel' => $channel,
                'available_micros' => (int) ($availableMicros->get($channel, 0)),
            ])->values(),
            'credit_ledger' => $creditLedger->map(fn (CommunicationCreditLedgerEntry $entry): array => [
                'id' => $entry->id,
                'channel' => $entry->channel,
                'entry_type' => $entry->entry_type,
                'amount_micros' => (int) $entry->amount_micros,
                'reference_type' => $entry->reference_type,
                'reference_id' => $entry->reference_id,
                'created_at' => $entry->created_at?->toIso8601String(),
            ])->values(),
            'recent_deliveries' => $deliveries->map(function (CommunicationDeliveryRequest $row) use ($company): array {
                $snapshot = is_array($row->recipient_snapshot) ? $row->recipient_snapshot : [];
                $payload = is_array($row->payload) ? $row->payload : [];
                $recipient = $payload['to_email'] ?? $payload['to_mobile'] ?? $payload['to_whatsapp'] ?? ($snapshot['recipient_contact'] ?? 'In-app / Party');
                $latestAttempt = $row->attempts->first();
                $canRetry = in_array($row->status, [
                    CommunicationDeliveryStatus::Failed->value,
                    CommunicationDeliveryStatus::ReconciliationRequired->value,
                ], true) && ! $row->attempts->contains(fn ($att): bool => in_array($att->status, [
                    CommunicationDeliveryStatus::Accepted->value,
                    CommunicationDeliveryStatus::Sent->value,
                    CommunicationDeliveryStatus::Delivered->value,
                    CommunicationDeliveryStatus::Read->value,
                ], true));

                return [
                    'id' => $row->id,
                    'branch_id' => $row->branch_id,
                    'event_code' => $row->event_code,
                    'channel' => $row->channel,
                    'status' => $row->status,
                    'status_label' => CommunicationDeliveryStatus::tryFrom($row->status)?->label() ?? ucfirst($row->status),
                    'recipient' => (string) $recipient,
                    'provider_reference' => $latestAttempt !== null ? $latestAttempt->provider_reference : null,
                    'attempt_count' => (int) $row->attempt_count,
                    'credit_micros' => (int) $row->credit_micros,
                    'credit_state' => $row->credit_state,
                    'last_error_message' => $row->last_error_message,
                    'created_at' => $row->created_at?->toIso8601String(),
                    'can_retry' => $canRetry,
                    'retry_url' => $canRetry ? route('owner.communication-settings.deliveries.retry', [
                        'company' => $company->id,
                        'deliveryRequest' => $row->id,
                    ]) : null,
                ];
            })->values(),
            'channels' => ['email', 'sms', 'whatsapp', 'in_app'],
            'recipient_role_options' => self::ALLOWED_RECIPIENT_ROLES,
            'urls' => [
                'index' => route('owner.communication-settings.index', ['company' => $company->id]),
                'save_preferences' => route('owner.communication-settings.preferences', ['company' => $company->id]),
            ],
        ]);
    }

    public function savePreferences(Request $request, ?Company $company = null): RedirectResponse
    {
        $company = $this->resolveExplicitCompany($request, $company);
        $user = $this->authorizeOwnerPanel($request, $company, $this->access)['user'];

        $validated = $request->validate([
            'branch_scope' => ['nullable', 'uuid'],
            'preferences' => ['required', 'array'],
            'preferences.*.event_code' => ['required', 'string', 'max:96'],
            'preferences.*.channel' => ['required', 'string', Rule::in(['email', 'sms', 'whatsapp', 'in_app'])],
            'preferences.*.enabled' => ['required', 'boolean'],
            'preferences.*.dispatch_mode' => ['nullable', 'string', Rule::in(['auto', 'manual'])],
            'preferences.*.recipient_roles' => ['nullable', 'array'],
            'preferences.*.recipient_roles.*' => ['string', Rule::in(self::ALLOWED_RECIPIENT_ROLES)],
        ]);

        $branchId = $validated['branch_scope'] ?? null;
        if ($branchId !== null) {
            $branchExists = Branch::query()
                ->where('company_id', $company->id)
                ->whereKey($branchId)
                ->whereNull('deleted_at')
                ->exists();
            if (! $branchExists) {
                throw ValidationException::withMessages(['branch_scope' => 'Selected branch does not belong to this company.']);
            }
        }

        $branchScopeKey = CompanyCommunicationPreference::scopeKeyFor($branchId);

        foreach ($validated['preferences'] as $preference) {
            $channel = (string) $preference['channel'];
            $dispatchMode = $preference['dispatch_mode'] ?? ($channel === 'in_app' ? 'auto' : 'manual');

            CompanyCommunicationPreference::query()->updateOrCreate(
                [
                    'company_id' => $company->id,
                    'branch_scope_key' => $branchScopeKey,
                    'event_code' => $preference['event_code'],
                    'channel' => $channel,
                ],
                [
                    'branch_id' => $branchId,
                    'enabled' => (bool) $preference['enabled'],
                    'dispatch_mode' => $dispatchMode,
                    'recipient_roles' => array_values(array_unique(array_map('strval', $preference['recipient_roles'] ?? []))),
                    'updated_by_user_id' => $user->id,
                ],
            );

            if ($branchId === null) {
                NotificationPreference::query()->updateOrCreate(
                    [
                        'user_id' => $user->id,
                        'company_id' => $company->id,
                        'event_code' => $preference['event_code'],
                        'channel' => $channel,
                    ],
                    ['enabled' => (bool) $preference['enabled']],
                );
            }
        }

        return redirect()
            ->route('owner.communication-settings.index', array_filter([
                'company' => $company->id,
                'branch_scope' => $branchId,
            ]))
            ->with('success', 'Communication preferences saved.');
    }

    public function retryDelivery(Request $request, Company $company, CommunicationDeliveryRequest $deliveryRequest): RedirectResponse
    {
        $user = $this->authorizeOwnerPanel($request, $company, $this->access)['user'];

        if ($deliveryRequest->company_id !== $company->id) {
            abort(404);
        }

        try {
            $this->recovery->manualReconcile(
                $deliveryRequest,
                CommunicationDeliveryStatus::Queued,
                $user,
                'Owner Panel retry requested',
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'delivery_request' => $exception->getMessage(),
            ]);
        }

        return redirect()
            ->route('owner.communication-settings.index', ['company' => $company->id])
            ->with('success', 'Delivery re-queued for dispatch.');
    }

    private function resolveExplicitCompany(Request $request, ?Company $routeModel = null): Company
    {
        if ($routeModel instanceof Company) {
            return $routeModel;
        }

        $company = $request->route('company');
        if ($company instanceof Company) {
            return $company;
        }

        $companyId = is_string($company) && $company !== ''
            ? $company
            : (string) $request->query('company', '');

        if ($companyId === '' || ! Str::isUuid($companyId)) {
            abort(404);
        }

        $model = Company::query()->find($companyId);
        if ($model === null) {
            abort(404);
        }

        return $model;
    }
}
