<?php

declare(strict_types=1);

namespace App\Domains\WhatsApp;

use App\Domains\Communications\CommunicationConsentException;
use App\Domains\Communications\CommunicationDispatchService;
use App\Domains\Communications\CommunicationProviderUnavailableException;
use App\Domains\Communications\CommunicationRecipientResolver;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\WhatsApp\Enums\WhatsAppMessagePurpose;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Party;
use App\Models\WhatsAppCompanySetting;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Automatic WhatsApp messages. Nothing is sent unless the owner switched the
 * message to automatic, and a problem here never affects the business operation.
 */
final class WhatsAppNotificationService
{
    /** Overnight scheduled reminders wait until this hour in the company's timezone. */
    private const FIRST_SENDING_HOUR = 9;

    public function __construct(
        private readonly WhatsAppFeatureAvailability $availability,
        private readonly WhatsAppDeliveryGate $gate,
        private readonly CommunicationRecipientResolver $recipients,
        private readonly CommunicationDispatchService $dispatch,
    ) {}

    public function isAutomatic(Company $company, ?Branch $branch, string $eventCode): bool
    {
        $purpose = WhatsAppMessagePurpose::forEvent($eventCode);
        if (! $this->availability->moduleEnabled() || $purpose === null || ! $purpose->supportsAutomaticSending()) {
            return false;
        }

        $policy = $this->recipients->resolvePolicy($company, $branch, $eventCode, CommunicationChannel::WhatsApp);

        return $policy['enabled']
            && $policy['dispatch_mode'] === 'auto'
            && $this->gate->companyBlockReason($company, $purpose) === null;
    }

    /**
     * Alert the transport company itself on the number its owner saved.
     *
     * @param  array<string, scalar|null>  $variables
     */
    public function alertCompany(
        Company $company,
        ?Branch $branch,
        string $eventCode,
        string $reference,
        array $variables,
        string $dedupeKey,
        string $subjectType,
        string $subjectId,
    ): void {
        $this->guarded($company, $eventCode, function () use ($company, $branch, $eventCode, $reference, $variables, $dedupeKey, $subjectType, $subjectId): void {
            if (! $this->isAutomatic($company, $branch, $eventCode)) {
                return;
            }

            $this->queue(
                $company,
                $branch,
                $eventCode,
                WhatsAppCompanySetting::forCompany($company)->alert_phone,
                $company->name,
                ['company', $company->id],
                $reference,
                $variables,
                $dedupeKey,
                $subjectType,
                $subjectId,
            );
        });
    }

    /**
     * Send an automatic message to one of the company's own contacts.
     *
     * @param  array<string, scalar|null>  $variables
     */
    public function notifyParty(
        Company $company,
        Branch $branch,
        string $eventCode,
        ?Party $party,
        string $reference,
        array $variables,
        string $dedupeKey,
        string $subjectType,
        string $subjectId,
    ): void {
        $this->guarded($company, $eventCode, function () use ($company, $branch, $eventCode, $party, $reference, $variables, $dedupeKey, $subjectType, $subjectId): void {
            if ($party === null || $party->company_id !== $company->id || ! $this->isAutomatic($company, $branch, $eventCode)) {
                return;
            }

            $this->queue(
                $company,
                $branch,
                $eventCode,
                $party->contact_number,
                $party->name,
                ['party', $party->id],
                $reference,
                $variables,
                $dedupeKey,
                $subjectType,
                $subjectId,
            );
        });
    }

    /**
     * @param  array{string, string}  $consentSubject
     * @param  array<string, scalar|null>  $variables
     */
    private function queue(
        Company $company,
        ?Branch $branch,
        string $eventCode,
        ?string $phone,
        string $recipientName,
        array $consentSubject,
        string $reference,
        array $variables,
        string $dedupeKey,
        string $subjectType,
        string $subjectId,
    ): void {
        $payload = [
            'to_whatsapp' => $phone,
            'subject' => $reference,
            'template_variables' => $variables,
            'whatsapp_automatic' => true,
        ];
        if (WhatsAppMessagePurpose::forEvent($eventCode)?->requiresDocument()) {
            $payload['attachment_subject_type'] = $subjectType;
            $payload['attachment_subject_id'] = $subjectId;
        }

        DB::afterCommit(fn () => $this->guarded($company, $eventCode, fn () => $this->dispatch->queue(
            $company,
            $eventCode,
            CommunicationChannel::WhatsApp,
            $payload,
            [
                'consent_subject_type' => $consentSubject[0],
                'consent_subject_id' => $consentSubject[1],
                'document_subject_type' => $subjectType,
                'document_subject_id' => $subjectId,
                'recipient_name' => $recipientName,
            ],
            dedupeKey: $dedupeKey.':whatsapp',
            creditMicros: 0,
            branch: $branch,
            sendAt: $this->sendAt($company),
        )));
    }

    private function sendAt(Company $company): ?\DateTimeInterface
    {
        $now = CompanyBusinessClock::now($company);

        return $now->hour < self::FIRST_SENDING_HOUR ? $now->setTime(self::FIRST_SENDING_HOUR, 0) : null;
    }

    private function guarded(Company $company, string $eventCode, callable $callback): void
    {
        try {
            $callback();
        } catch (CommunicationConsentException|CommunicationProviderUnavailableException $exception) {
            Log::info('whatsapp.automatic_message_skipped', [
                'event_code' => $eventCode,
                'company_id' => $company->id,
                'reason' => $exception->getMessage(),
            ]);
        } catch (Throwable $exception) {
            Log::warning('whatsapp.automatic_message_failed', [
                'event_code' => $eventCode,
                'company_id' => $company->id,
                'exception' => $exception::class,
                'error' => WhatsAppPhoneNumber::redact($exception->getMessage()),
            ]);
        }
    }
}
