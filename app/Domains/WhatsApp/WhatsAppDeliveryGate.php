<?php

declare(strict_types=1);

namespace App\Domains\WhatsApp;

use App\Domains\Communications\CommunicationRecipientResolver;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\WhatsApp\Enums\WhatsAppMessagePurpose;
use App\Models\Branch;
use App\Models\CommunicationDeliveryRequest;
use App\Models\Company;
use App\Models\User;
use App\Models\WhatsAppCompanySetting;
use App\Support\Presentation\FreightAmountPresentation;

/**
 * Decides whether a WhatsApp message may be sent. The same rules run when a
 * message is queued and again immediately before it goes to Meta.
 *
 * Recipient consent is checked by CommunicationConsentService.
 */
final class WhatsAppDeliveryGate
{
    public function __construct(
        private readonly WhatsAppFeatureAvailability $availability,
        private readonly WhatsAppTemplateService $templates,
        private readonly WhatsAppOptOutService $optOuts,
        private readonly CommunicationRecipientResolver $recipients,
        private readonly PermissionAuthorizer $authorizer,
        private readonly FreightAmountPresentation $freight,
    ) {}

    /**
     * @param  User|null  $sender  The person who pressed Send, or null for an automatic message.
     * @return array{code: string, message: string}|null
     */
    public function blockReason(
        Company $company,
        ?Branch $branch,
        string $eventCode,
        ?string $recipient,
        ?User $sender,
        ?string $language = null,
    ): ?array {
        $purpose = WhatsAppMessagePurpose::forEvent($eventCode);
        if ($purpose === null) {
            return $this->reason('unsupported_message', 'This message is not available on WhatsApp.');
        }

        return $this->sendingBlockReason($company, $branch, $purpose, $sender, $language)
            ?? $this->recipientBlockReason($recipient);
    }

    /**
     * Whether this person can send this kind of message at all, before a recipient is chosen.
     *
     * @return array{code: string, message: string}|null
     */
    public function sendingBlockReason(
        Company $company,
        ?Branch $branch,
        WhatsAppMessagePurpose $purpose,
        ?User $sender,
        ?string $language = null,
    ): ?array {
        return $this->companyBlockReason($company, $purpose)
            ?? $this->senderBlockReason($company, $branch, $purpose, $sender)
            ?? ($this->templates->resolve($purpose, $language ?? WhatsAppTemplateService::DEFAULT_LANGUAGE) === null
                ? $this->reason('template_unavailable', 'No approved WhatsApp template is set up for '.$purpose->label().'.')
                : null);
    }

    /**
     * Repeat every check for a queued message, including the exact template chosen for it.
     *
     * @return array{code: string, message: string}|null
     */
    public function dispatchBlockReason(CommunicationDeliveryRequest $request): ?array
    {
        $company = $request->company;
        $purpose = WhatsAppMessagePurpose::forEvent($request->event_code);
        if ($company === null || $purpose === null) {
            return $this->reason('unsupported_message', 'This message is not available on WhatsApp.');
        }

        $payload = $request->payload ?? [];
        $sender = $request->initiatedBy;
        if (! ($payload['whatsapp_automatic'] ?? false) && $sender === null) {
            return $this->reason('sender_unavailable', 'The user who sent this message no longer exists.');
        }

        $problem = $this->companyBlockReason($company, $purpose)
            ?? $this->senderBlockReason($company, $request->branch, $purpose, $sender)
            ?? $this->recipientBlockReason($payload['to_whatsapp'] ?? null);
        if ($problem !== null) {
            return $problem;
        }

        if ($payload['whatsapp_automatic'] ?? false) {
            $policy = $this->recipients->resolvePolicy($company, $request->branch, $request->event_code, CommunicationChannel::WhatsApp);
            if (! $policy['enabled'] || $policy['dispatch_mode'] !== 'auto') {
                return $this->reason('preference_disabled', 'Automatic sending was switched off before dispatch.');
            }
        }

        $template = $request->whatsAppTemplate;
        $templateProblem = $template === null
            ? 'The WhatsApp template no longer exists.'
            : $this->templates->problemFor($purpose, $template);

        return $templateProblem !== null ? $this->reason('template_unavailable', $templateProblem) : null;
    }

    /**
     * Documents this person may send for the company, used to show or hide the Send option.
     *
     * @return list<WhatsAppMessagePurpose>
     */
    public function sendableDocuments(Company $company, Branch $branch, User $sender): array
    {
        if (! $this->availability->moduleEnabled() || ! $this->availability->customerMessagesEnabled()) {
            return [];
        }

        $settings = WhatsAppCompanySetting::forCompany($company);

        return array_values(array_filter(
            WhatsAppMessagePurpose::cases(),
            fn (WhatsAppMessagePurpose $purpose): bool => $purpose->requiresDocument()
                && $purpose->isForCompanyContacts()
                && $this->companyBlockReason($company, $purpose, $settings) === null
                && $this->senderBlockReason($company, $branch, $purpose, $sender, $settings) === null,
        ));
    }

    /**
     * @return array{code: string, message: string}|null
     */
    public function companyBlockReason(Company $company, WhatsAppMessagePurpose $purpose, ?WhatsAppCompanySetting $settings = null): ?array
    {
        if (! $this->availability->moduleEnabled()) {
            return $this->reason('whatsapp_disabled', 'WhatsApp is switched off.');
        }

        $settings ??= WhatsAppCompanySetting::forCompany($company);

        if (! $purpose->isForCompanyContacts()) {
            return $settings->alerts_enabled
                ? null
                : $this->reason('company_disabled', 'WhatsApp alerts are switched off for this company.');
        }

        if (! $this->availability->customerMessagesEnabled()) {
            return $this->reason('customer_messages_disabled', 'Sending to customers over WhatsApp is not available yet.');
        }
        if (! $settings->customer_messages_enabled) {
            return $this->reason('company_disabled', 'The company owner has not switched on WhatsApp.');
        }
        if (! $settings->allowsPurpose($purpose)) {
            return $this->reason('purpose_disabled', $purpose->label().' is not switched on for WhatsApp.');
        }

        return null;
    }

    /**
     * @return array{code: string, message: string}|null
     */
    public function senderBlockReason(
        Company $company,
        ?Branch $branch,
        WhatsAppMessagePurpose $purpose,
        ?User $sender,
        ?WhatsAppCompanySetting $settings = null,
    ): ?array {
        if ($sender === null || ! $purpose->isForCompanyContacts()) {
            return null;
        }

        if (! $sender->isActive()) {
            return $this->reason('sender_not_authorized', 'The sending user is no longer active.');
        }
        if ((int) $sender->id === (int) $company->owner_user_id) {
            return null;
        }
        if (! $this->isAuthorizedSender($company, $branch, $sender, $settings)) {
            return $this->reason('sender_not_authorized', 'You are not authorized to send WhatsApp messages for this company.');
        }

        if ($purpose->showsCommercialAmounts() && ! $this->freight->viewerMaySeeFreight($sender, $company, $branch)) {
            return $this->reason('financial_document_restricted', 'Your role cannot send documents that show financial amounts.');
        }

        return null;
    }

    /**
     * Whether the owner has authorized this person to message the company's contacts.
     */
    public function isAuthorizedSender(Company $company, ?Branch $branch, User $sender, ?WhatsAppCompanySetting $settings = null): bool
    {
        if ((int) $sender->id === (int) $company->owner_user_id) {
            return true;
        }

        return $branch !== null
            && ($settings ?? WhatsAppCompanySetting::forCompany($company))->authorizesUser($sender)
            && $this->authorizer->allowsCustomer($sender, PermissionCodes::WHATSAPP_SEND, $company, $branch);
    }

    /**
     * @return array{code: string, message: string}|null
     */
    private function recipientBlockReason(?string $recipient): ?array
    {
        $phone = WhatsAppPhoneNumber::normalize($recipient);
        if ($phone === null) {
            return $this->reason('invalid_recipient', 'The recipient does not have a valid mobile number. Numbers outside India need a country code starting with +.');
        }

        return $this->optOuts->isOptedOut($phone)
            ? $this->reason('recipient_opted_out', 'This recipient has asked not to receive WhatsApp messages.')
            : null;
    }

    /**
     * @return array{code: string, message: string}
     */
    private function reason(string $code, string $message): array
    {
        return ['code' => $code, 'message' => $message];
    }
}
