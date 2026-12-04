<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Communications\CommunicationEventCatalog;
use App\Domains\Communications\CommunicationTemplateRenderer;
use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Controller;
use App\Models\CommunicationEvent;
use App\Models\CommunicationTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class CommunicationTemplateController extends Controller
{
    public function __construct(
        private readonly InternalAuthorization $internalAuth,
        private readonly CommunicationTemplateRenderer $renderer = new CommunicationTemplateRenderer,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->internalAuth->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_SETTINGS_MANAGE,
            PermissionCodes::INTERNAL_SETTINGS_VIEW,
        ]);

        $canManage = $this->internalAuth->allows($actor, PermissionCodes::INTERNAL_SETTINGS_MANAGE);

        $templates = CommunicationTemplate::query()
            ->orderBy('event_code')
            ->orderBy('channel')
            ->orderBy('language')
            ->get();

        $events = CommunicationEvent::query()
            ->orderBy('code')
            ->get(['code', 'name', 'category', 'is_active'])
            ->map(fn (CommunicationEvent $row): array => [
                'code' => $row->code,
                'name' => $row->name,
                'category' => $row->category,
                'is_active' => $row->is_active,
                'approved_variables' => CommunicationEventCatalog::approvedVariablesFor($row->code),
            ])
            ->values();

        return Inertia::render('admin/communication-templates/index', [
            'canManage' => $canManage,
            'events' => $events,
            'templates' => $templates->map(fn (CommunicationTemplate $row): array => [
                'id' => $row->id,
                'event_code' => $row->event_code,
                'channel' => $row->channel,
                'name' => $row->name,
                'language' => $row->language,
                'subject' => $row->subject,
                'body' => $row->body,
                'variables' => $row->variables ?? CommunicationEventCatalog::approvedVariablesFor($row->event_code),
                'provider_template_ref' => $row->provider_template_ref,
                'approval_status' => $row->approval_status,
                'version' => $row->version,
                'is_active' => $row->is_active,
                'update_url' => $canManage ? route('admin.communication-templates.update', $row) : null,
            ])->values(),
            'channels' => ['in_app', 'email', 'sms', 'whatsapp'],
            'languages' => [
                ['code' => 'en', 'label' => 'English'],
                ['code' => 'hi', 'label' => 'Hindi'],
            ],
            'approvalStatuses' => ['draft', 'pending_provider', 'approved', 'rejected'],
            'urls' => [
                'store' => $canManage ? route('admin.communication-templates.store') : null,
                'preview' => route('admin.communication-templates.preview'),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SETTINGS_MANAGE);

        $validated = $request->validate([
            'event_code' => ['required', 'string', 'max:96', 'exists:communication_events,code'],
            'channel' => ['required', 'string', Rule::in(['in_app', 'email', 'sms', 'whatsapp'])],
            'language' => ['nullable', 'string', Rule::in(['en', 'hi'])],
            'name' => ['required', 'string', 'max:191'],
            'subject' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:20000'],
            'variables' => ['nullable', 'array'],
            'variables.*' => ['string', 'max:64'],
            'provider_template_ref' => ['nullable', 'string', 'max:191'],
            'approval_status' => ['nullable', 'string', Rule::in(['draft', 'pending_provider', 'approved', 'rejected'])],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $variables = $validated['variables'] ?? CommunicationEventCatalog::approvedVariablesFor($validated['event_code']);
        $syntaxErrors = $this->renderer->validateTemplateSyntax(
            $validated['event_code'],
            $validated['subject'] ?? null,
            $validated['body'],
            $variables,
        );
        if ($syntaxErrors !== []) {
            throw ValidationException::withMessages(['body' => implode(' ', $syntaxErrors)]);
        }

        CommunicationTemplate::query()->create([
            'event_code' => $validated['event_code'],
            'channel' => $validated['channel'],
            'language' => $validated['language'] ?? 'en',
            'name' => $validated['name'],
            'subject' => $validated['subject'] ?? null,
            'body' => $validated['body'],
            'variables' => $variables,
            'provider_template_ref' => $validated['provider_template_ref'] ?? null,
            'approval_status' => $validated['approval_status'] ?? 'approved',
            'version' => 1,
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        return redirect()
            ->route('admin.communication-templates.index')
            ->with('success', 'Communication template created.');
    }

    public function update(Request $request, CommunicationTemplate $communicationTemplate): RedirectResponse
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SETTINGS_MANAGE);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'language' => ['nullable', 'string', Rule::in(['en', 'hi'])],
            'subject' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:20000'],
            'variables' => ['nullable', 'array'],
            'variables.*' => ['string', 'max:64'],
            'provider_template_ref' => ['nullable', 'string', 'max:191'],
            'approval_status' => ['nullable', 'string', Rule::in(['draft', 'pending_provider', 'approved', 'rejected'])],
            'is_active' => ['required', 'boolean'],
        ]);

        $variables = $validated['variables'] ?? $communicationTemplate->variables ?? CommunicationEventCatalog::approvedVariablesFor($communicationTemplate->event_code);
        $syntaxErrors = $this->renderer->validateTemplateSyntax(
            $communicationTemplate->event_code,
            $validated['subject'] ?? null,
            $validated['body'],
            $variables,
        );
        if ($syntaxErrors !== []) {
            throw ValidationException::withMessages(['body' => implode(' ', $syntaxErrors)]);
        }

        $communicationTemplate->update([
            'name' => $validated['name'],
            'language' => $validated['language'] ?? $communicationTemplate->language ?? 'en',
            'subject' => $validated['subject'],
            'body' => $validated['body'],
            'variables' => $variables,
            'provider_template_ref' => $validated['provider_template_ref'] ?? null,
            'approval_status' => $validated['approval_status'] ?? $communicationTemplate->approval_status ?? 'approved',
            'is_active' => (bool) $validated['is_active'],
            'version' => $communicationTemplate->version + 1,
        ]);

        return redirect()
            ->route('admin.communication-templates.index')
            ->with('success', 'Communication template updated.');
    }

    public function preview(Request $request): JsonResponse
    {
        $this->internalAuth->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_SETTINGS_MANAGE,
            PermissionCodes::INTERNAL_SETTINGS_VIEW,
        ]);

        $validated = $request->validate([
            'event_code' => ['required', 'string', 'max:96'],
            'subject' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:20000'],
            'variables' => ['nullable', 'array'],
            'variables.*' => ['string', 'max:64'],
            'sample_variables' => ['nullable', 'array'],
        ]);

        $syntaxErrors = $this->renderer->validateTemplateSyntax(
            $validated['event_code'],
            $validated['subject'] ?? null,
            $validated['body'],
            $validated['variables'] ?? [],
        );
        if ($syntaxErrors !== []) {
            throw ValidationException::withMessages(['body' => implode(' ', $syntaxErrors)]);
        }

        $sampleVars = [];
        foreach (($validated['sample_variables'] ?? []) as $key => $val) {
            if (is_string($key) && is_scalar($val)) {
                $sampleVars[$key] = $val;
            }
        }

        return response()->json($this->renderer->preview(
            eventCode: $validated['event_code'],
            subject: $validated['subject'] ?? null,
            body: $validated['body'],
            declaredVariables: $validated['variables'] ?? [],
            sampleVariables: $sampleVars,
        ));
    }
}
