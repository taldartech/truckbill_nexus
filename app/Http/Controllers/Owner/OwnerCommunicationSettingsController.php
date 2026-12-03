<?php

declare(strict_types=1);

namespace App\Http\Controllers\Owner;

use App\Domains\Company\CompanyAccessService;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Owner\Concerns\AuthorizesOwnerPanel;
use App\Models\CommunicationCreditLedgerEntry;
use App\Models\CommunicationDeliveryRequest;
use App\Models\CommunicationEvent;
use App\Models\CommunicationTemplate;
use App\Models\Company;
use App\Models\NotificationPreference;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class OwnerCommunicationSettingsController extends Controller
{
    use AuthorizesOwnerPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
    ) {}

    public function index(Request $request, ?Company $company = null): Response
    {
        $company = $this->resolveExplicitCompany($request, $company);
        $this->authorizeOwnerPanel($request, $company, $this->access);

        $events = CommunicationEvent::query()->where('is_active', true)->orderBy('code')->get();
        $templates = CommunicationTemplate::query()->where('is_active', true)->orderBy('event_code')->get();

        $preferences = NotificationPreference::query()
            ->where('company_id', $company->id)
            ->where('user_id', $request->user()->id)
            ->get()
            ->groupBy('event_code');

        $availableMicros = CommunicationCreditLedgerEntry::query()
            ->where('company_id', $company->id)
            ->selectRaw('channel, SUM(amount_micros) as total')
            ->groupBy('channel')
            ->pluck('total', 'channel');

        $recentDeliveries = CommunicationDeliveryRequest::query()
            ->where('company_id', $company->id)
            ->orderByDesc('created_at')
            ->limit(12)
            ->get();

        return Inertia::render('owner/communication-settings/index', [
            'company' => [
                'id' => $company->id,
                'name' => $company->name,
            ],
            'events' => $events->map(fn ($row): array => [
                'code' => $row->code,
                'name' => $row->name,
                'category' => $row->category,
                'mandatory' => $row->mandatory,
            ])->values(),
            'templates' => $templates->map(fn (CommunicationTemplate $row): array => [
                'id' => $row->id,
                'event_code' => $row->event_code,
                'channel' => $row->channel,
                'name' => $row->name,
            ])->values(),
            'preferences' => $preferences->map(fn ($group, $eventCode): array => [
                'event_code' => $eventCode,
                'channels' => $group->map(fn (NotificationPreference $pref): array => [
                    'channel' => $pref->channel,
                    'enabled' => $pref->enabled,
                ])->values(),
            ])->values(),
            'credit_balances' => $availableMicros->map(fn ($total, $channel): array => [
                'channel' => $channel,
                'available_micros' => (int) $total,
            ])->values(),
            'recent_deliveries' => $recentDeliveries->map(fn (CommunicationDeliveryRequest $row): array => [
                'id' => $row->id,
                'event_code' => $row->event_code,
                'channel' => $row->channel,
                'status' => $row->status,
                'created_at' => $row->created_at?->toIso8601String(),
            ])->values(),
            'channels' => ['email', 'sms', 'whatsapp', 'in_app'],
            'urls' => [
                'save_preferences' => route('owner.communication-settings.preferences', ['company' => $company->id]),
            ],
        ]);
    }

    public function savePreferences(Request $request, ?Company $company = null): RedirectResponse
    {
        $company = $this->resolveExplicitCompany($request, $company);
        $user = $this->authorizeOwnerPanel($request, $company, $this->access)['user'];

        $validated = $request->validate([
            'preferences' => ['required', 'array'],
            'preferences.*.event_code' => ['required', 'string', 'max:96'],
            'preferences.*.channel' => ['required', 'string', Rule::in(['email', 'sms', 'whatsapp', 'in_app'])],
            'preferences.*.enabled' => ['required', 'boolean'],
        ]);

        foreach ($validated['preferences'] as $preference) {
            NotificationPreference::query()->updateOrCreate(
                [
                    'user_id' => $user->id,
                    'company_id' => $company->id,
                    'event_code' => $preference['event_code'],
                    'channel' => $preference['channel'],
                ],
                ['enabled' => $preference['enabled']],
            );
        }

        return redirect()
            ->route('owner.communication-settings.index', ['company' => $company->id])
            ->with('success', 'Notification preferences saved.');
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
