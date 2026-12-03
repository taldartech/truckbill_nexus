<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Controller;
use App\Models\CommunicationEvent;
use App\Models\CommunicationTemplate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class CommunicationTemplateController extends Controller
{
    public function __construct(
        private readonly InternalAuthorization $internalAuth,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->internalAuth->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_SETTINGS_MANAGE,
        ]);

        $canManage = $this->internalAuth->allows($actor, PermissionCodes::INTERNAL_SETTINGS_MANAGE);

        $templates = CommunicationTemplate::query()
            ->orderBy('event_code')
            ->orderBy('channel')
            ->get();

        return Inertia::render('admin/communication-templates/index', [
            'canManage' => $canManage,
            'events' => CommunicationEvent::query()->orderBy('code')->get(['code', 'name', 'category', 'is_active']),
            'templates' => $templates->map(fn (CommunicationTemplate $row): array => [
                'id' => $row->id,
                'event_code' => $row->event_code,
                'channel' => $row->channel,
                'name' => $row->name,
                'language' => $row->language,
                'subject' => $row->subject,
                'body' => $row->body,
                'variables' => $row->variables ?? [],
                'approval_status' => $row->approval_status,
                'version' => $row->version,
                'is_active' => $row->is_active,
                'update_url' => $canManage ? route('admin.communication-templates.update', $row) : null,
            ])->values(),
            'channels' => ['in_app', 'email', 'sms', 'whatsapp'],
            'urls' => [
                'store' => $canManage ? route('admin.communication-templates.store') : null,
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SETTINGS_MANAGE);

        $validated = $request->validate([
            'event_code' => ['required', 'string', 'max:96', 'exists:communication_events,code'],
            'channel' => ['required', 'string', Rule::in(['in_app', 'email', 'sms', 'whatsapp'])],
            'name' => ['required', 'string', 'max:191'],
            'subject' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:20000'],
            'variables' => ['nullable', 'array'],
            'variables.*' => ['string', 'max:64'],
            'provider_template_ref' => ['nullable', 'string', 'max:191'],
        ]);

        CommunicationTemplate::query()->create([
            ...$validated,
            'language' => 'en',
            'variables' => $validated['variables'] ?? [],
            'approval_status' => 'approved',
            'version' => 1,
            'is_active' => true,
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
            'subject' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:20000'],
            'variables' => ['nullable', 'array'],
            'variables.*' => ['string', 'max:64'],
            'provider_template_ref' => ['nullable', 'string', 'max:191'],
            'is_active' => ['required', 'boolean'],
        ]);

        $communicationTemplate->update([
            'name' => $validated['name'],
            'subject' => $validated['subject'],
            'body' => $validated['body'],
            'variables' => $validated['variables'] ?? [],
            'provider_template_ref' => $validated['provider_template_ref'] ?? null,
            'is_active' => $validated['is_active'],
            'version' => $communicationTemplate->version + 1,
        ]);

        return redirect()
            ->route('admin.communication-templates.index')
            ->with('success', 'Communication template updated.');
    }
}
