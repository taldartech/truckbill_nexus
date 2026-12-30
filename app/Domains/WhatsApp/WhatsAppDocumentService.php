<?php

declare(strict_types=1);

namespace App\Domains\WhatsApp;

use App\Domains\Communications\CommunicationConsentException;
use App\Domains\Communications\CommunicationConsentService;
use App\Domains\Communications\CommunicationDispatchService;
use App\Domains\Communications\CommunicationProviderUnavailableException;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Print\DocumentPrintDataProvider;
use App\Domains\Print\Exceptions\DocumentPrintException;
use App\Domains\WhatsApp\Enums\WhatsAppMessagePurpose;
use App\Models\Branch;
use App\Models\BrokerDelivery;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoicePayment;
use App\Models\CommunicationDeliveryRequest;
use App\Models\Company;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use App\Models\PartloadDeliveryReceipt;
use App\Models\PartloadMainChallan;
use App\Models\Party;
use App\Models\TransporterVoucher;
use App\Models\User;
use App\Models\WhatsAppTemplateMapping;
use App\Support\Presentation\FreightAmountPresentation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Sends an existing print document to one of the parties named on it. The PDF is the
 * company's configured print template and recipients always come from the document.
 */
final class WhatsAppDocumentService
{
    private const DOCUMENTS = [
        'lorry_receipt' => ['label' => 'Bilty', 'purpose' => WhatsAppMessagePurpose::BiltyDocument],
        'partload_bilty' => ['label' => 'Bilty', 'purpose' => WhatsAppMessagePurpose::BiltyDocument],
        'lorry_hire' => ['label' => 'Lorry Hire', 'purpose' => WhatsAppMessagePurpose::LorryHireDocument],
        'partload_challan' => ['label' => 'Challan', 'purpose' => WhatsAppMessagePurpose::ChallanDocument],
        'partload_main_challan' => ['label' => 'Main Challan', 'purpose' => WhatsAppMessagePurpose::ChallanDocument],
        'partload_delivery_receipt' => ['label' => 'Delivery Receipt', 'purpose' => WhatsAppMessagePurpose::DeliveryDocument],
        'memo_pod' => ['label' => 'Memo/POD', 'purpose' => WhatsAppMessagePurpose::DeliveryDocument],
        'broker_invoice' => ['label' => 'Invoice', 'purpose' => WhatsAppMessagePurpose::TransportInvoice],
        'broker_invoice_payment' => ['label' => 'Payment Receipt', 'purpose' => WhatsAppMessagePurpose::PaymentReceipt],
        'transporter_voucher' => ['label' => 'Payment Voucher', 'purpose' => WhatsAppMessagePurpose::PaymentVoucher],
    ];

    private const UNRESOLVED_STATUSES = [
        CommunicationDeliveryStatus::Pending,
        CommunicationDeliveryStatus::Queued,
        CommunicationDeliveryStatus::Processing,
        CommunicationDeliveryStatus::ReconciliationRequired,
    ];

    public function __construct(
        private readonly WhatsAppFeatureAvailability $availability,
        private readonly WhatsAppDeliveryGate $gate,
        private readonly WhatsAppTemplateService $templates,
        private readonly WhatsAppOptOutService $optOuts,
        private readonly CommunicationConsentService $consent,
        private readonly CommunicationDispatchService $dispatch,
        private readonly DocumentPrintDataProvider $documents,
        private readonly DocumentPrintAttachmentService $attachments,
        private readonly FreightAmountPresentation $freight,
    ) {}

    /**
     * File name the recipient sees, for example "Invoice INV-26-27-1.pdf".
     */
    public static function attachmentName(string $documentLabel): string
    {
        return str_replace(['/', '\\', '"'], '-', $documentLabel).'.pdf';
    }

    /**
     * @return list<string>
     */
    public function sendableSubjectTypes(User $actor, Company $company, Branch $branch): array
    {
        $purposes = $this->gate->sendableDocuments($company, $branch, $actor);

        return array_keys(array_filter(
            self::DOCUMENTS,
            static fn (array $document): bool => in_array($document['purpose'], $purposes, true),
        ));
    }

    /**
     * Everything the confirmation dialog shows before the user sends.
     *
     * @return array<string, mixed>
     */
    public function prepare(User $actor, Company $company, Branch $branch, string $subjectType, string $subjectId, string $language): array
    {
        $purpose = $this->purposeFor($subjectType);
        $blocked = $this->gate->sendingBlockReason($company, $branch, $purpose, $actor, $language);
        if ($blocked !== null) {
            throw ValidationException::withMessages(['document' => $blocked['message']]);
        }

        $label = $this->authorizedLabel($actor, $company, $branch, $subjectType, $subjectId);
        $template = $this->templates->resolve($purpose, $language);
        $recipients = [];

        foreach ($this->recipients($company, $branch, $subjectType, $subjectId) as $recipient) {
            $party = $recipient['party'];
            $phone = WhatsAppPhoneNumber::normalize($party->contact_number);

            $recipients[] = [
                'party_id' => $party->id,
                'name' => $party->name,
                'role' => $recipient['role'],
                'phone' => $phone !== null ? WhatsAppPhoneNumber::display($phone) : null,
                'has_consent' => $this->hasConsent($company, $party, $purpose),
                'problem' => match (true) {
                    $phone === null => 'Add a valid mobile number to this party first. Numbers outside India need a country code starting with +.',
                    $this->optOuts->isOptedOut($phone) => 'This recipient has asked not to receive WhatsApp messages.',
                    default => null,
                },
                'last_sent_at' => $phone !== null
                    ? $this->previousMessages($company, $subjectType, $subjectId, $phone)
                        ->whereNotIn('status', [CommunicationDeliveryStatus::Failed, CommunicationDeliveryStatus::Cancelled])
                        ->latest()
                        ->first()?->created_at?->toIso8601String()
                    : null,
                'preview' => $template !== null
                    ? $this->templates->preview($purpose, $template, [
                        'recipient_name' => $party->name,
                        'document_label' => $label,
                        'company_name' => $company->name,
                    ])
                    : '',
            ];
        }

        return [
            'document_label' => $label,
            'attachment_name' => self::attachmentName($label),
            'recipients' => $recipients,
            'language' => $template !== null ? $template->language : $language,
            'languages' => $this->languages($purpose),
            'can_hide_freight' => $purpose === WhatsAppMessagePurpose::BiltyDocument && $this->maySeeFreight($actor, $company, $branch),
            'pdf_url' => route('branch.documents.pdf', [$subjectType, $subjectId], absolute: false),
        ];
    }

    /**
     * @param  array{party_id: string, language: string, hide_freight: bool, consent_confirmed: bool, dedupe_key: string}  $input
     */
    public function send(User $actor, Company $company, Branch $branch, string $subjectType, string $subjectId, array $input): CommunicationDeliveryRequest
    {
        $purpose = $this->purposeFor($subjectType);
        $label = $this->authorizedLabel($actor, $company, $branch, $subjectType, $subjectId);

        $party = null;
        foreach ($this->recipients($company, $branch, $subjectType, $subjectId) as $recipient) {
            if ($recipient['party']->id === $input['party_id']) {
                $party = $recipient['party'];
            }
        }
        if ($party === null) {
            throw ValidationException::withMessages(['party_id' => 'Choose a recipient named on this document.']);
        }

        $eventCode = $purpose->eventCodes()[0];
        $blocked = $this->gate->blockReason($company, $branch, $eventCode, $party->contact_number, $actor, $input['language']);
        $phone = WhatsAppPhoneNumber::normalize($party->contact_number);
        if ($blocked !== null || $phone === null) {
            throw ValidationException::withMessages(['party_id' => $blocked['message'] ?? 'This party does not have a valid mobile number.']);
        }

        $lock = Cache::lock('whatsapp-document:'.$subjectType.':'.$subjectId.':'.WhatsAppPhoneNumber::hash($phone), 15);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['party_id' => 'This document is already being sent to this number.']);
        }

        try {
            $this->ensureNotUnresolved($company, $subjectType, $subjectId, $phone, $input['dedupe_key']);

            if (! $this->hasConsent($company, $party, $purpose)) {
                if (! $input['consent_confirmed']) {
                    throw ValidationException::withMessages([
                        'consent_confirmed' => 'Confirm that the recipient agreed to receive WhatsApp messages from your company.',
                    ]);
                }
                $this->consent->grant(
                    $company,
                    CommunicationChannel::WhatsApp,
                    'party',
                    $party->id,
                    'WhatsApp consent confirmed while sending '.$label,
                );
            }

            return $this->dispatch->queue(
                $company,
                $eventCode,
                CommunicationChannel::WhatsApp,
                [
                    'to_whatsapp' => $party->contact_number,
                    'subject' => $label,
                    'language' => $input['language'],
                    ...$this->attachment($actor, $company, $branch, $subjectType, $subjectId, $label, $purpose, $input['hide_freight']),
                ],
                [
                    'consent_subject_type' => 'party',
                    'consent_subject_id' => $party->id,
                    'recipient_name' => $party->name,
                    'sent_by' => $actor->id,
                ],
                dedupeKey: $input['dedupe_key'],
                creditMicros: 0,
                actor: $actor,
                branch: $branch,
            );
        } catch (CommunicationConsentException|CommunicationProviderUnavailableException $exception) {
            throw ValidationException::withMessages(['party_id' => $exception->getMessage()]);
        } finally {
            $lock->release();
        }
    }

    /**
     * Consent state for the party page, or null when this person cannot manage it.
     *
     * @return array{granted: bool, opted_out: bool, url: string}|null
     */
    public function partyConsent(User $actor, Company $company, Branch $branch, Party $party): ?array
    {
        if (! $this->availability->customerMessagesEnabled() || ! $this->gate->isAuthorizedSender($company, $branch, $actor)) {
            return null;
        }

        $phone = WhatsAppPhoneNumber::normalize($party->contact_number);

        return [
            'granted' => $this->hasConsent($company, $party, WhatsAppMessagePurpose::BiltyDocument),
            'opted_out' => $phone !== null && $this->optOuts->isOptedOut($phone),
            'url' => route('branch.whatsapp.consent.store', $party, absolute: false),
        ];
    }

    private function purposeFor(string $subjectType): WhatsAppMessagePurpose
    {
        return self::DOCUMENTS[$subjectType]['purpose'] ?? abort(404);
    }

    /**
     * Building the print data applies the same tenant, module and permission checks as downloading the PDF.
     */
    private function authorizedLabel(User $actor, Company $company, Branch $branch, string $subjectType, string $subjectId): string
    {
        try {
            $document = $this->documents->build($company, $branch, $subjectType, $subjectId, $actor);
        } catch (DocumentPrintException $exception) {
            match ($exception->reasonCode) {
                'unauthorized_tenant',
                'unauthorized_branch',
                'unauthorized_permission',
                'entitlement_denied',
                'freight_restricted' => abort(403, $exception->getMessage()),
                'subject_not_found' => abort(404),
                default => throw ValidationException::withMessages(['document' => $exception->getMessage()]),
            };
        }

        return self::DOCUMENTS[$subjectType]['label'].' '.$document['document_number'];
    }

    /**
     * People this document may be sent to. A Lorry Hire or Payment Voucher shows what the
     * transporter is paid, so it is never offered to the customer.
     *
     * @return list<array{role: string, party: Party}>
     */
    private function recipients(Company $company, Branch $branch, string $subjectType, string $subjectId): array
    {
        $candidates = match ($subjectType) {
            'lorry_receipt', 'partload_bilty' => $this->partiesOn(LorryReceipt::class, $company, $branch, $subjectId, [
                'Billing customer' => 'billingCustomer', 'Consignor' => 'consignor', 'Consignee' => 'consignee', 'Driver' => 'driver',
            ]),
            'lorry_hire' => $this->partiesOn(LorryHire::class, $company, $branch, $subjectId, ['Transporter' => 'transporter']),
            'partload_challan' => $this->partiesOn(PartloadChallan::class, $company, $branch, $subjectId, [
                'Driver' => 'driver', 'To account party' => 'toAccountParty',
            ]),
            'partload_main_challan' => $this->partiesOn(PartloadMainChallan::class, $company, $branch, $subjectId, [
                'Driver' => 'driver', 'To account party' => 'toAccountParty',
            ]),
            'partload_delivery_receipt' => $this->partiesOn(PartloadDeliveryReceipt::class, $company, $branch, $subjectId, [
                'Consignee' => 'consignee', 'Due from party' => 'dueFromParty',
            ]),
            'memo_pod' => $this->partiesOn(LorryReceipt::class, $company, $branch, $this->memoLorryReceiptId($company, $branch, $subjectId), [
                'Billing customer' => 'billingCustomer',
            ]),
            'broker_invoice' => $this->partiesOn(BrokerInvoice::class, $company, $branch, $subjectId, ['Billing customer' => 'billingCustomer']),
            'broker_invoice_payment' => $this->partiesOn(
                BrokerInvoice::class,
                $company,
                $branch,
                (string) BrokerInvoicePayment::query()->where('company_id', $company->id)->whereKey($subjectId)->value('broker_invoice_id'),
                ['Billing customer' => 'billingCustomer'],
            ),
            'transporter_voucher' => $this->partiesOn(TransporterVoucher::class, $company, $branch, $subjectId, [
                'Transporter' => 'transporter', 'Transporter on Lorry Hire' => 'lorryHire.transporter',
            ]),
            default => [],
        };

        $recipients = [];
        foreach ($candidates as $role => $party) {
            if (! $party instanceof Party || $party->company_id !== $company->id) {
                continue;
            }
            $recipients[$party->id] = [
                'role' => isset($recipients[$party->id]) ? $recipients[$party->id]['role'].', '.$role : $role,
                'party' => $party,
            ];
        }

        return array_values($recipients);
    }

    /**
     * @param  class-string<Model>  $model
     * @param  array<string, string>  $relations  Role label => relation path
     * @return array<string, mixed>
     */
    private function partiesOn(string $model, Company $company, Branch $branch, string $id, array $relations): array
    {
        $record = $model::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->with(array_values($relations))
            ->whereKey($id)
            ->first();

        return array_map(static fn (string $path): mixed => data_get($record, $path), $relations);
    }

    /**
     * A Memo/POD can be opened by its Lorry Hire, delivery or Bilty.
     */
    private function memoLorryReceiptId(Company $company, Branch $branch, string $subjectId): string
    {
        foreach ([LorryHire::class, BrokerDelivery::class] as $model) {
            $lorryReceiptId = $model::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereKey($subjectId)
                ->value('lorry_receipt_id');
            if ($lorryReceiptId !== null) {
                return (string) $lorryReceiptId;
            }
        }

        return $subjectId;
    }

    /**
     * @return array<string, mixed>
     */
    private function attachment(
        User $actor,
        Company $company,
        Branch $branch,
        string $subjectType,
        string $subjectId,
        string $label,
        WhatsAppMessagePurpose $purpose,
        bool $hideFreight,
    ): array {
        $metadata = $this->attachments->resolveMetadata($company, $branch, $subjectType, $subjectId, $label);

        return [
            'attachment_branch_id' => $branch->id,
            'attachment_subject_type' => $subjectType,
            'attachment_subject_id' => $subjectId,
            'attachment_filename' => $metadata['filename'] ?? null,
            'attachment_actor_user_id' => $actor->id,
            'attachment_hide_freight' => ! $this->maySeeFreight($actor, $company, $branch)
                || ($hideFreight && $purpose === WhatsAppMessagePurpose::BiltyDocument),
        ];
    }

    private function ensureNotUnresolved(Company $company, string $subjectType, string $subjectId, string $phone, string $dedupeKey): void
    {
        $unresolved = $this->previousMessages($company, $subjectType, $subjectId, $phone)
            ->whereIn('status', self::UNRESOLVED_STATUSES)
            ->where('dedupe_key', '!=', $dedupeKey)
            ->latest()
            ->first();
        if ($unresolved === null) {
            return;
        }

        throw ValidationException::withMessages([
            'party_id' => $unresolved->status === CommunicationDeliveryStatus::ReconciliationRequired->value
                ? 'WhatsApp did not confirm the last attempt, so this document may already have been delivered. Check with the recipient or ask TruckBill support to resolve it.'
                : 'This document is already on its way to this number.',
        ]);
    }

    /**
     * @return Builder<CommunicationDeliveryRequest>
     */
    private function previousMessages(Company $company, string $subjectType, string $subjectId, string $phone): Builder
    {
        return CommunicationDeliveryRequest::query()
            ->where('company_id', $company->id)
            ->where('channel', CommunicationChannel::WhatsApp)
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->where('recipient_hash', WhatsAppPhoneNumber::hash($phone));
    }

    /**
     * @return list<string>
     */
    private function languages(WhatsAppMessagePurpose $purpose): array
    {
        return array_values(WhatsAppTemplateMapping::query()
            ->with('template')
            ->where('purpose', $purpose)
            ->where('is_active', true)
            ->orderBy('language')
            ->get()
            ->filter(fn (WhatsAppTemplateMapping $mapping): bool => $this->templates->problemFor($purpose, $mapping->template) === null)
            ->map(fn (WhatsAppTemplateMapping $mapping): string => $mapping->language)
            ->all());
    }

    private function hasConsent(Company $company, Party $party, WhatsAppMessagePurpose $purpose): bool
    {
        return $this->consent->allowsExternalDelivery(
            $company,
            CommunicationChannel::WhatsApp,
            'party',
            $party->id,
            $purpose->eventCodes()[0],
        );
    }

    private function maySeeFreight(User $actor, Company $company, Branch $branch): bool
    {
        return (int) $actor->id === (int) $company->owner_user_id
            || $this->freight->viewerMaySeeFreight($actor, $company, $branch);
    }
}
