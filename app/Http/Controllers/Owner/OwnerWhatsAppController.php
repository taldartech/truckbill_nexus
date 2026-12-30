<?php

declare(strict_types=1);

namespace App\Http\Controllers\Owner;

use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Company\CompanyAccessService;
use App\Domains\WhatsApp\Enums\WhatsAppMessagePurpose;
use App\Domains\WhatsApp\WhatsAppCompanySettingsService;
use App\Domains\WhatsApp\WhatsAppFeatureAvailability;
use App\Domains\WhatsApp\WhatsAppHistoryPresenter;
use App\Domains\WhatsApp\WhatsAppTemplateService;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Owner\Concerns\AuthorizesOwnerPanel;
use App\Models\CommunicationDeliveryRequest;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\WhatsAppCompanySetting;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class OwnerWhatsAppController extends Controller
{
    use AuthorizesOwnerPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly WhatsAppFeatureAvailability $availability,
        private readonly WhatsAppCompanySettingsService $settings,
        private readonly WhatsAppTemplateService $templates,
        private readonly WhatsAppHistoryPresenter $history,
    ) {}

    public function show(Request $request, Company $company): Response
    {
        $scope = $this->authorizeOwnerPanel($request, $company, $this->access)['scope'];
        $setting = WhatsAppCompanySetting::forCompany($company);
        $ready = $this->templates->readyPurposes();
        $automatic = $this->settings->automaticPurposes($company);

        return Inertia::render('owner/whatsapp/show', [
            'company' => $this->companyPayload($company),
            'canEdit' => $scope === CompanyAccessService::OWNER_PANEL_FULL,
            'customerMessagesAvailable' => $this->availability->customerMessagesEnabled(),
            'settings' => [
                'alerts_enabled' => $setting->alerts_enabled,
                'alert_phone' => $setting->alert_phone,
                'alert_consent' => $setting->alert_phone !== null && $this->settings->alertConsentGiven($company),
                'customer_messages_enabled' => $setting->customer_messages_enabled,
                'enabled_purposes' => $setting->enabled_purposes ?? [],
                'automatic_purposes' => array_column($automatic, 'value'),
                'authorized_user_ids' => $setting->authorized_user_ids ?? [],
            ],
            'suggestedPhone' => $company->mobile,
            'messages' => array_map(static fn (WhatsAppMessagePurpose $purpose): array => [
                'value' => $purpose->value,
                'label' => $purpose->label(),
                'for_customers' => $purpose->isForCompanyContacts(),
                'can_be_automatic' => $purpose->supportsAutomaticSending(),
                'template_ready' => in_array($purpose, $ready, true),
            ], $this->settings->configurablePurposes()),
            'members' => $this->members($company),
            'usage' => $this->usageThisMonth($company),
            'history' => CommunicationDeliveryRequest::query()
                ->where('company_id', $company->id)
                ->where('channel', CommunicationChannel::WhatsApp->value)
                ->with(['branch:id,name', 'initiatedBy:id,name', 'attempts'])
                ->latest()
                ->paginate(20)
                ->through(fn (CommunicationDeliveryRequest $message): array => $this->history->present($message)),
        ]);
    }

    public function update(Request $request, Company $company): RedirectResponse
    {
        $owner = $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true)['user'];
        $validated = $request->validate([
            'alerts_enabled' => ['required', 'boolean'],
            'alert_phone' => ['nullable', 'string', 'max:20'],
            'alert_consent' => ['required', 'boolean'],
            'customer_messages_enabled' => ['required', 'boolean'],
            'customer_messages_confirmed' => ['required', 'boolean'],
            'enabled_purposes' => ['present', 'array'],
            'enabled_purposes.*' => ['string', Rule::enum(WhatsAppMessagePurpose::class)],
            'automatic_purposes' => ['present', 'array'],
            'automatic_purposes.*' => ['string', Rule::enum(WhatsAppMessagePurpose::class)],
            'authorized_user_ids' => ['present', 'array'],
            'authorized_user_ids.*' => ['integer'],
        ]);

        $this->settings->save($company, $owner, [
            'alerts_enabled' => $request->boolean('alerts_enabled'),
            'alert_phone' => $validated['alert_phone'] ?? null,
            'alert_consent' => $request->boolean('alert_consent'),
            'customer_messages_enabled' => $request->boolean('customer_messages_enabled'),
            'customer_messages_confirmed' => $request->boolean('customer_messages_confirmed'),
            'enabled_purposes' => array_values(array_unique($validated['enabled_purposes'])),
            'automatic_purposes' => array_values(array_unique($validated['automatic_purposes'])),
            'authorized_user_ids' => array_values(array_map(intval(...), $validated['authorized_user_ids'])),
        ]);

        return back()->with('success', 'WhatsApp settings saved.');
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    private function members(Company $company): array
    {
        if (! $this->availability->customerMessagesEnabled()) {
            return [];
        }

        return array_values($this->settings->eligibleMembers($company)
            ->with('user:id,name')
            ->get()
            ->filter(static fn (CompanyMembership $membership): bool => $membership->user !== null)
            ->map(static fn (CompanyMembership $membership): array => [
                'id' => (int) $membership->user->id,
                'name' => $membership->user->name,
            ])
            ->sortBy('name')
            ->all());
    }

    /**
     * @return array{month: string, requested: int, delivered: int, failed: int}
     */
    private function usageThisMonth(Company $company): array
    {
        $monthStart = CompanyBusinessClock::now($company)->startOfMonth();
        $counts = CommunicationDeliveryRequest::query()
            ->where('company_id', $company->id)
            ->where('channel', CommunicationChannel::WhatsApp->value)
            ->where('created_at', '>=', $monthStart->utc())
            ->groupBy('status')
            ->selectRaw('status, COUNT(*) as total')
            ->pluck('total', 'status');

        return [
            'month' => $monthStart->format('F Y'),
            'requested' => (int) $counts->sum(),
            'delivered' => (int) $counts->only(['delivered', 'read'])->sum(),
            'failed' => (int) $counts->get('failed', 0),
        ];
    }
}
