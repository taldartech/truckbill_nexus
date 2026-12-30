<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\WhatsApp\Enums\WhatsAppMessagePurpose;
use App\Domains\WhatsApp\Exceptions\WhatsAppApiException;
use App\Domains\WhatsApp\WhatsAppFeatureAvailability;
use App\Domains\WhatsApp\WhatsAppHistoryPresenter;
use App\Domains\WhatsApp\WhatsAppService;
use App\Domains\WhatsApp\WhatsAppTemplateService;
use App\Http\Controllers\Controller;
use App\Models\CommunicationDeliveryRequest;
use App\Models\WhatsAppTemplate;
use App\Models\WhatsAppTemplateMapping;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditWriter;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

final class WhatsAppController extends Controller
{
    private const CONNECTION_CACHE_KEY = 'whatsapp.connection-test';

    private const USAGE_TOTALS = "COUNT(*) as total,
        SUM(CASE WHEN communication_delivery_requests.status IN ('accepted', 'sent', 'delivered', 'read') THEN 1 ELSE 0 END) as sent,
        SUM(CASE WHEN communication_delivery_requests.status IN ('delivered', 'read') THEN 1 ELSE 0 END) as delivered,
        SUM(CASE WHEN communication_delivery_requests.status = 'failed' THEN 1 ELSE 0 END) as failed,
        SUM(CASE WHEN communication_delivery_requests.is_billable = true THEN 1 ELSE 0 END) as billable";

    public function __construct(
        private readonly InternalAuthorization $internalAuth,
        private readonly WhatsAppFeatureAvailability $availability,
        private readonly WhatsAppService $whatsApp,
        private readonly WhatsAppTemplateService $templates,
        private readonly WhatsAppHistoryPresenter $history,
        private readonly AuditWriter $audit,
    ) {}

    public function settings(Request $request): Response
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_WHATSAPP_MANAGE);

        return Inertia::render('admin/whatsapp/settings', [
            'connection' => Cache::get(self::CONNECTION_CACHE_KEY),
            'configuration' => [
                ['label' => 'Access token', 'ready' => filled(config('whatsapp.access_token'))],
                ['label' => 'WhatsApp Business Account ID', 'ready' => filled(config('whatsapp.business_account_id'))],
                ['label' => 'Phone number ID', 'ready' => filled(config('whatsapp.phone_number_id'))],
                ['label' => 'App secret', 'ready' => filled(config('whatsapp.app_secret'))],
                ['label' => 'Webhook verify token', 'ready' => filled(config('whatsapp.webhook_verify_token'))],
            ],
            'graphVersion' => (string) config('whatsapp.graph_version'),
            'webhookUrl' => route('webhooks.whatsapp.receive'),
            'customerMessagesEnabled' => $this->availability->customerMessagesEnabled(),
        ]);
    }

    public function testConnection(Request $request): RedirectResponse
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_WHATSAPP_MANAGE);

        try {
            $number = $this->whatsApp->testConnection();
        } catch (WhatsAppApiException $exception) {
            Cache::forever(self::CONNECTION_CACHE_KEY, [
                'connected' => false,
                'message' => $exception->getMessage(),
                'checked_at' => now()->toIso8601String(),
            ]);

            return back()->with('error', $exception->getMessage());
        }

        Cache::forever(self::CONNECTION_CACHE_KEY, [
            'connected' => true,
            ...$number,
            'checked_at' => now()->toIso8601String(),
        ]);

        return back()->with('success', 'Connected to WhatsApp.');
    }

    public function templates(Request $request): Response
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_WHATSAPP_MANAGE);

        $templates = WhatsAppTemplate::query()
            ->where('business_account_id', (string) config('whatsapp.business_account_id'))
            ->where('status', '!=', 'DELETED')
            ->orderBy('name')
            ->orderBy('language')
            ->get();
        $mappings = WhatsAppTemplateMapping::query()->with('template')->orderBy('language')->get();

        return Inertia::render('admin/whatsapp/templates', [
            'templates' => $templates->map(fn (WhatsAppTemplate $template): array => [
                'id' => $template->id,
                'name' => $template->name,
                'language' => $template->language,
                'category' => $template->category,
                'status' => $template->status,
                'has_document' => $template->requiresDocument(),
                'body' => $template->body_text,
                'rejection_reason' => $template->rejection_reason,
            ])->values(),
            'lastSyncedAt' => $templates->max('synced_at')?->toIso8601String(),
            'purposes' => array_map(fn (WhatsAppMessagePurpose $purpose): array => [
                'value' => $purpose->value,
                'label' => $purpose->label(),
                'for_company_contacts' => $purpose->isForCompanyContacts(),
                'requires_document' => $purpose->requiresDocument(),
                'variables' => $purpose->variables(),
                'eligible_template_ids' => $templates
                    ->filter(fn (WhatsAppTemplate $template): bool => $this->templates->problemFor($purpose, $template) === null)
                    ->pluck('id')
                    ->values(),
                'mappings' => $mappings
                    ->filter(static fn (WhatsAppTemplateMapping $mapping): bool => $mapping->purpose === $purpose)
                    ->map(fn (WhatsAppTemplateMapping $mapping): array => [
                        'id' => $mapping->id,
                        'language' => $mapping->language,
                        'template_name' => $mapping->template->name,
                        'problem' => $this->templates->problemFor($purpose, $mapping->template),
                    ])
                    ->values(),
            ], WhatsAppMessagePurpose::cases()),
        ]);
    }

    public function syncTemplates(Request $request): RedirectResponse
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_WHATSAPP_MANAGE);

        try {
            $count = $this->templates->synchronize();
        } catch (WhatsAppApiException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', $count.' templates synchronized from Meta.');
    }

    public function saveMapping(Request $request): RedirectResponse
    {
        $actor = $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_WHATSAPP_MANAGE);
        $validated = $request->validate([
            'purpose' => ['required', Rule::enum(WhatsAppMessagePurpose::class)],
            'template_id' => ['required', 'uuid', Rule::exists('whatsapp_templates', 'id')],
        ]);

        $purpose = WhatsAppMessagePurpose::from($validated['purpose']);
        $template = WhatsAppTemplate::query()->whereKey($validated['template_id'])->firstOrFail();

        try {
            $mapping = $this->templates->assign($purpose, $template, $actor);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['template_id' => $exception->getMessage()]);
        }

        $this->auditMapping(
            $mapping->wasRecentlyCreated ? AuditAction::Created : AuditAction::Updated,
            $mapping,
            ['purpose' => $purpose->value, 'language' => $template->language, 'template' => $template->name],
        );

        return back()->with('success', $purpose->label().' now uses '.$template->name.'.');
    }

    public function removeMapping(Request $request, WhatsAppTemplateMapping $mapping): RedirectResponse
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_WHATSAPP_MANAGE);

        $mapping->delete();
        $this->auditMapping(AuditAction::Deleted, $mapping, null);

        return back()->with('success', $mapping->purpose->label().' template removed.');
    }

    public function history(Request $request): Response
    {
        $this->internalAuth->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_WHATSAPP_HISTORY,
            PermissionCodes::INTERNAL_WHATSAPP_MANAGE,
        ]);
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(CommunicationDeliveryStatus::class)],
            'company' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $messages = $this->messagesBetween($filters['from'] ?? null, $filters['to'] ?? null)
            ->with(['company:id,name', 'branch:id,name', 'initiatedBy:id,name', 'attempts'])
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['company'] ?? null, fn (Builder $query, string $name) => $query->whereHas(
                'company',
                fn (Builder $company) => CaseInsensitiveLike::whereContains($company, 'name', $name),
            ))
            ->latest()
            ->paginate(25)
            ->withQueryString();

        return Inertia::render('admin/whatsapp/history', [
            'filters' => (object) array_filter($filters),
            'statuses' => $this->history->statusOptions(),
            'messages' => $messages->through(fn (CommunicationDeliveryRequest $message): array => [
                ...$this->history->present($message),
                'company_name' => $message->company?->name,
            ]),
        ]);
    }

    public function usage(Request $request): Response
    {
        $this->internalAuth->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_WHATSAPP_USAGE,
            PermissionCodes::INTERNAL_WHATSAPP_MANAGE,
        ]);
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $from = $validated['from'] ?? now()->startOfMonth()->toDateString();
        $to = $validated['to'] ?? now()->toDateString();

        return Inertia::render('admin/whatsapp/usage', [
            'filters' => ['from' => $from, 'to' => $to],
            'byCompany' => $this->messagesBetween($from, $to)
                ->join('companies', 'companies.id', '=', 'communication_delivery_requests.company_id')
                ->groupBy('companies.id', 'companies.name', 'message_category')
                ->orderBy('companies.name')
                ->toBase()
                ->selectRaw('companies.name as label, message_category as category, '.self::USAGE_TOTALS)
                ->get(),
            'byDate' => $this->messagesBetween($from, $to)
                ->groupByRaw('DATE(communication_delivery_requests.created_at)')
                ->orderByRaw('DATE(communication_delivery_requests.created_at) DESC')
                ->toBase()
                ->selectRaw('DATE(communication_delivery_requests.created_at) as label, '.self::USAGE_TOTALS)
                ->get(),
        ]);
    }

    /**
     * @return Builder<CommunicationDeliveryRequest>
     */
    private function messagesBetween(?string $from, ?string $to): Builder
    {
        return CommunicationDeliveryRequest::query()
            ->where('channel', CommunicationChannel::WhatsApp->value)
            ->when($from, fn (Builder $query, string $date) => $query->where(
                'communication_delivery_requests.created_at',
                '>=',
                CarbonImmutable::parse($date)->startOfDay(),
            ))
            ->when($to, fn (Builder $query, string $date) => $query->where(
                'communication_delivery_requests.created_at',
                '<',
                CarbonImmutable::parse($date)->addDay()->startOfDay(),
            ));
    }

    /**
     * @param  array<string, string>|null  $after
     */
    private function auditMapping(AuditAction $action, WhatsAppTemplateMapping $mapping, ?array $after): void
    {
        $previousContext = TenantContextHolder::get();
        TenantContextHolder::set(new TenantContext(isInternal: true));

        try {
            $this->audit->write(
                $action,
                WhatsAppTemplateMapping::class,
                $mapping->id,
                remark: 'WhatsApp template mapping: '.$mapping->purpose->label(),
                before: null,
                after: $after,
            );
        } finally {
            if ($previousContext !== null) {
                TenantContextHolder::set($previousContext);
            } else {
                TenantContextHolder::clear();
            }
        }
    }
}
