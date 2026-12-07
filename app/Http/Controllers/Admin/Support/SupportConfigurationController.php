<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Support;

use App\Domains\Support\SupportTicketAccess;
use App\Http\Controllers\Controller;
use App\Models\Support\SupportSetting;
use App\Models\Support\SupportSlaRule;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SupportConfigurationController extends Controller
{
    public function __construct(
        private readonly SupportTicketAccess $access,
    ) {}

    public function show(Request $request): Response
    {
        $actor = $this->assertInternal($request);
        $this->access->assertInternalCanConfigure($actor);

        $settings = SupportSetting::query()->with('defaultSlaRule')->first();
        $slaRules = SupportSlaRule::query()->orderBy('priority')->orderBy('name')->get();

        return Inertia::render('admin/support/configuration', [
            'settings' => [
                'sla_enabled' => $settings !== null ? (bool) $settings->sla_enabled : false,
                'default_sla_rule_id' => $settings?->default_sla_rule_id,
                'next_ticket_sequence' => $settings !== null ? (int) $settings->next_ticket_sequence : 1,
            ],
            'sla_rules' => $slaRules->map(fn (SupportSlaRule $rule): array => [
                'id' => $rule->id,
                'name' => $rule->name,
                'priority' => $rule->priority->value,
                'first_response_minutes' => $rule->first_response_minutes,
                'resolution_minutes' => $rule->resolution_minutes,
                'is_active' => $rule->is_active,
            ])->values()->all(),
            'update_url' => route('admin.support.configuration.update'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $actor = $this->assertInternal($request);
        $this->access->assertInternalCanConfigure($actor);

        $validated = $request->validate([
            'default_sla_rule_id' => ['nullable', 'uuid', 'exists:support_sla_rules,id'],
        ]);

        $settings = SupportSetting::query()->first();
        if ($settings === null) {
            $settings = new SupportSetting;
        }

        $settings->forceFill([
            'sla_enabled' => $request->boolean('sla_enabled'),
            'default_sla_rule_id' => $validated['default_sla_rule_id'] ?? null,
        ])->save();

        return back()->with('success', 'Support configuration saved.');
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
