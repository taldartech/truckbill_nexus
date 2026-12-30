<?php

declare(strict_types=1);

namespace App\Domains\WhatsApp;

use App\Domains\Communications\CommunicationConsentException;
use App\Domains\Communications\CommunicationConsentService;
use App\Domains\Communications\CommunicationDispatchService;
use App\Domains\Communications\CommunicationProviderUnavailableException;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\WhatsApp\Enums\WhatsAppMessagePurpose;
use App\Models\Company;
use App\Models\CompanyCommunicationPreference;
use App\Models\CompanyMembership;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Models\WhatsAppCompanySetting;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditWriter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * The owner's WhatsApp choices for one company.
 */
final class WhatsAppCompanySettingsService
{
    public function __construct(
        private readonly WhatsAppFeatureAvailability $availability,
        private readonly CommunicationConsentService $consent,
        private readonly CommunicationDispatchService $dispatch,
        private readonly AuditWriter $audit,
    ) {}

    /**
     * Messages the owner can switch on, limited to those the platform offers.
     *
     * @return list<WhatsAppMessagePurpose>
     */
    public function configurablePurposes(): array
    {
        return array_values(array_filter(
            WhatsAppMessagePurpose::cases(),
            fn (WhatsAppMessagePurpose $purpose): bool => $purpose->isForCompanyContacts()
                ? $this->availability->customerMessagesEnabled()
                : $purpose->supportsAutomaticSending(),
        ));
    }

    /**
     * @return list<WhatsAppMessagePurpose>
     */
    public function automaticPurposes(Company $company): array
    {
        $eventCodes = CompanyCommunicationPreference::query()
            ->where('company_id', $company->id)
            ->where('channel', CommunicationChannel::WhatsApp->value)
            ->where('branch_scope_key', CompanyCommunicationPreference::scopeKeyFor(null))
            ->where('enabled', true)
            ->where('dispatch_mode', 'auto')
            ->pluck('event_code')
            ->all();

        return array_values(array_filter(
            WhatsAppMessagePurpose::cases(),
            static fn (WhatsAppMessagePurpose $purpose): bool => in_array($purpose->eventCodes()[0], $eventCodes, true),
        ));
    }

    /**
     * Active team members the owner may authorize to message customers.
     *
     * @return Builder<CompanyMembership>
     */
    public function eligibleMembers(Company $company): Builder
    {
        return CompanyMembership::query()
            ->where('company_id', $company->id)
            ->whereNull('deactivated_at')
            ->where('user_id', '!=', $company->owner_user_id);
    }

    public function alertConsentGiven(Company $company): bool
    {
        return $this->consent->allowsExternalDelivery(
            $company,
            CommunicationChannel::WhatsApp,
            'company',
            $company->id,
            WhatsAppMessagePurpose::WelcomeMessage->eventCodes()[0],
        );
    }

    /**
     * @param  array{
     *     alerts_enabled: bool,
     *     alert_phone: string|null,
     *     alert_consent: bool,
     *     customer_messages_enabled: bool,
     *     customer_messages_confirmed: bool,
     *     enabled_purposes: list<string>,
     *     automatic_purposes: list<string>,
     *     authorized_user_ids: list<int>
     * }  $input
     */
    public function save(Company $company, User $owner, array $input): WhatsAppCompanySetting
    {
        $setting = WhatsAppCompanySetting::forCompany($company);
        $phone = WhatsAppPhoneNumber::normalize($input['alert_phone']);
        $storedPhone = $phone !== null ? '+'.$phone : null;
        $phoneChanged = $storedPhone !== $setting->alert_phone;
        $needsConsent = $input['alerts_enabled'] && ($phoneChanged || ! $this->alertConsentGiven($company));

        if (filled($input['alert_phone']) && $phone === null) {
            throw ValidationException::withMessages(['alert_phone' => 'Enter a valid mobile number. Numbers outside India need a country code starting with +.']);
        }
        if ($input['alerts_enabled'] && $phone === null) {
            throw ValidationException::withMessages(['alert_phone' => 'Enter the number that should receive the alerts.']);
        }
        if ($needsConsent && ! $input['alert_consent']) {
            throw ValidationException::withMessages(['alert_consent' => 'Confirm that this number agrees to receive WhatsApp messages from TruckBill.']);
        }

        $customerMessages = $this->availability->customerMessagesEnabled()
            ? $input['customer_messages_enabled']
            : $setting->customer_messages_enabled;
        $newlyAuthorized = $customerMessages && ! $setting->customer_messages_enabled;
        if ($newlyAuthorized && ! $input['customer_messages_confirmed']) {
            throw ValidationException::withMessages(['customer_messages_confirmed' => 'Confirm that TruckBill may send these messages for your company.']);
        }

        DB::transaction(function () use ($company, $owner, $input, $setting, $storedPhone, $phoneChanged, $needsConsent, $customerMessages, $newlyAuthorized): void {
            $before = $setting->exists ? $this->auditValues($setting) : null;
            $setting->fill([
                'alerts_enabled' => $input['alerts_enabled'],
                'alert_phone' => $storedPhone,
                'customer_messages_enabled' => $customerMessages,
                ...($this->availability->customerMessagesEnabled() ? [
                    'enabled_purposes' => $input['enabled_purposes'],
                    'authorized_user_ids' => $this->eligibleMembers($company)
                        ->whereIn('user_id', $input['authorized_user_ids'])
                        ->pluck('user_id')
                        ->map(static fn (mixed $id): int => (int) $id)
                        ->values()
                        ->all(),
                ] : []),
                ...($newlyAuthorized ? ['authorized_by_user_id' => $owner->id, 'authorized_at' => now()] : []),
            ])->save();

            $this->replaceAutomaticPreferences($company, $owner, $input['automatic_purposes']);

            if ($needsConsent) {
                $this->consent->grant($company, CommunicationChannel::WhatsApp, 'company', $company->id, 'Owner agreed to receive WhatsApp alerts');
            } elseif ($phoneChanged && $this->alertConsentGiven($company)) {
                $this->consent->withdraw($company, CommunicationChannel::WhatsApp, 'company', $company->id, 'WhatsApp alert number changed');
            }

            $this->audit->write(
                $before === null ? AuditAction::Created : AuditAction::Updated,
                WhatsAppCompanySetting::class,
                $setting->id,
                remark: 'WhatsApp settings saved',
                before: $before,
                after: [...$this->auditValues($setting), 'automatic_purposes' => $input['automatic_purposes']],
            );
        });

        if ($needsConsent) {
            $this->sendWelcome($company, $owner, $setting);
        }

        return $setting;
    }

    /**
     * Older WhatsApp preferences are removed too. They could silently block a
     * message and no screen shows them any more.
     *
     * @param  list<string>  $automaticPurposes
     */
    private function replaceAutomaticPreferences(Company $company, User $owner, array $automaticPurposes): void
    {
        CompanyCommunicationPreference::query()
            ->where('company_id', $company->id)
            ->where('channel', CommunicationChannel::WhatsApp->value)
            ->delete();
        NotificationPreference::query()
            ->where('company_id', $company->id)
            ->where('channel', CommunicationChannel::WhatsApp->value)
            ->delete();

        foreach ($this->configurablePurposes() as $purpose) {
            if (! $purpose->supportsAutomaticSending() || ! in_array($purpose->value, $automaticPurposes, true)) {
                continue;
            }
            foreach ($purpose->eventCodes() as $eventCode) {
                CompanyCommunicationPreference::query()->create([
                    'company_id' => $company->id,
                    'branch_scope_key' => CompanyCommunicationPreference::scopeKeyFor(null),
                    'event_code' => $eventCode,
                    'channel' => CommunicationChannel::WhatsApp->value,
                    'enabled' => true,
                    'dispatch_mode' => 'auto',
                    'recipient_roles' => [],
                    'updated_by_user_id' => $owner->id,
                ]);
            }
        }
    }

    /**
     * Confirms the number works. Skipped when no welcome template is approved.
     */
    private function sendWelcome(Company $company, User $owner, WhatsAppCompanySetting $setting): void
    {
        try {
            $this->dispatch->queue(
                $company,
                WhatsAppMessagePurpose::WelcomeMessage->eventCodes()[0],
                CommunicationChannel::WhatsApp,
                ['to_whatsapp' => $setting->alert_phone, 'subject' => 'Welcome'],
                [
                    'consent_subject_type' => 'company',
                    'consent_subject_id' => $company->id,
                    'recipient_name' => $owner->name,
                ],
                dedupeKey: 'admin.whatsapp.welcome:'.$company->id.':'.WhatsAppPhoneNumber::hash((string) $setting->alert_phone),
                creditMicros: 0,
                actor: $owner,
            );
        } catch (CommunicationConsentException|CommunicationProviderUnavailableException $exception) {
            Log::info('whatsapp.welcome_skipped', ['company_id' => $company->id, 'reason' => $exception->getMessage()]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function auditValues(WhatsAppCompanySetting $setting): array
    {
        return [
            'alerts_enabled' => $setting->alerts_enabled,
            'alert_phone' => $setting->alert_phone !== null ? WhatsAppPhoneNumber::mask($setting->alert_phone) : null,
            'customer_messages_enabled' => $setting->customer_messages_enabled,
            'enabled_purposes' => $setting->enabled_purposes ?? [],
            'authorized_user_ids' => $setting->authorized_user_ids ?? [],
        ];
    }
}
