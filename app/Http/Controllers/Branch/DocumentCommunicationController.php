<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch;

use App\Domains\Communications\CommunicationConsentException;
use App\Domains\Communications\CommunicationCreditException;
use App\Domains\Communications\CommunicationDispatchService;
use App\Domains\Communications\CommunicationProviderUnavailableException;
use App\Domains\Communications\CommunicationRecoveryService;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Print\DocumentPrintDataProvider;
use App\Domains\Print\Exceptions\DocumentPrintException;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\CommunicationConsent;
use App\Models\CommunicationDeliveryRequest;
use App\Models\CommunicationTemplate;
use App\Models\Company;
use App\Models\User;
use App\Support\Presentation\FreightAmountPresentation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class DocumentCommunicationController extends Controller
{
    use AuthorizesBranchPanel;

    private const CONFIDENTIAL_SUBJECTS = [
        'accounting_voucher',
        'driver_settlement',
        'trip',
    ];

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly CompanyCapabilityResolver $capabilities,
        private readonly PermissionAuthorizer $authorizer,
        private readonly CommunicationRecoveryService $recovery = new CommunicationRecoveryService,
    ) {}

    public function share(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);

        $validated = $request->validate([
            'event_code' => ['required', 'string', 'max:96'],
            'channel' => ['required', Rule::enum(CommunicationChannel::class)],
            'template_id' => ['nullable', 'uuid', 'exists:communication_templates,id'],
            'language' => ['nullable', 'string', Rule::in(['en', 'hi'])],
            'subject_type' => ['required', 'string', 'max:64'],
            'subject_id' => ['required', 'string', 'max:36'],
            'consent_subject_type' => ['nullable', 'string', 'max:64'],
            'consent_subject_id' => ['nullable', 'string', 'max:36'],
            'recipient_role' => ['nullable', 'string', 'max:64'],
            'recipient_name' => ['nullable', 'string', 'max:191'],
            'to_email' => ['nullable', 'email'],
            'to_mobile' => ['nullable', 'string', 'max:32'],
            'message_preview' => ['required', 'string', 'max:2000'],
            'document_label' => ['required', 'string', 'max:191'],
            'dedupe_key' => ['required', 'string', 'max:191'],
            'template_variables' => ['nullable', 'array'],
        ]);

        if (in_array($validated['subject_type'], self::CONFIDENTIAL_SUBJECTS, true)) {
            throw ValidationException::withMessages([
                'subject_type' => 'Confidential internal accounting and driver settlement documents cannot be externally shared via communication channels.',
            ]);
        }

        $this->assertSubjectAuthorized($actor, $company, $branch, $validated['subject_type'], forMutation: true);
        $this->assertSubjectInTenantScope($company, $branch, $validated['subject_type'], $validated['subject_id']);

        if (filled($validated['consent_subject_type'] ?? null) && filled($validated['consent_subject_id'] ?? null)) {
            $consentType = (string) $validated['consent_subject_type'];
            $consentId = (string) $validated['consent_subject_id'];
            if ($consentType !== $validated['subject_type'] || $consentId !== $validated['subject_id']) {
                $this->assertSubjectAuthorized($actor, $company, $branch, $consentType, forMutation: false, allowParty: true);
                $this->assertSubjectInTenantScope($company, $branch, $consentType, $consentId);
            }
        }

        $channel = CommunicationChannel::from($validated['channel']);
        if ($channel === CommunicationChannel::Email && ! filled($validated['to_email'] ?? null)) {
            throw ValidationException::withMessages(['to_email' => 'Recipient email address is required for email sharing.']);
        }
        if (in_array($channel, [CommunicationChannel::Sms, CommunicationChannel::WhatsApp], true)
            && ! filled($validated['to_mobile'] ?? null)) {
            throw ValidationException::withMessages(['to_mobile' => 'Recipient mobile number is required for SMS or WhatsApp sharing.']);
        }

        $maySeeFreight = (int) $actor->id === (int) $company->owner_user_id
            || app(FreightAmountPresentation::class)->viewerMaySeeFreight($actor, $company, $branch);

        $templateVariables = [];
        foreach (($validated['template_variables'] ?? []) as $key => $val) {
            if (is_string($key) && is_scalar($val)) {
                $templateVariables[$key] = $val;
            }
        }
        $templateVariables = array_merge([
            'company_name' => $company->name,
            'branch_name' => $branch->name,
            'document_label' => $validated['document_label'],
            'message_preview' => $validated['message_preview'],
            'recipient_name' => $validated['recipient_name'] ?? 'Customer',
        ], $templateVariables);

        $payload = array_filter([
            'to_email' => $validated['to_email'] ?? null,
            'to_mobile' => $validated['to_mobile'] ?? null,
            'subject' => $validated['document_label'],
            'body' => $validated['message_preview'],
            'language' => $validated['language'] ?? 'en',
            'template_variables' => $templateVariables,
        ], static fn (mixed $value): bool => $value !== null);

        $attachmentMeta = app(DocumentPrintAttachmentService::class)->resolveMetadata(
            $company,
            $branch,
            $validated['subject_type'],
            $validated['subject_id'],
            $validated['document_label'],
        );
        if ($attachmentMeta !== null) {
            try {
                app(DocumentPrintDataProvider::class)->build(
                    company: $company,
                    branch: $branch,
                    subjectType: $validated['subject_type'],
                    subjectId: $validated['subject_id'],
                    actor: $actor,
                    forceHideFreight: ! $maySeeFreight,
                );
            } catch (DocumentPrintException $exception) {
                throw ValidationException::withMessages(['subject_id' => $exception->getMessage()]);
            }

            $payload['attachment_branch_id'] = $attachmentMeta['branch_id'];
            $payload['attachment_subject_type'] = $attachmentMeta['subject_type'];
            $payload['attachment_subject_id'] = $attachmentMeta['subject_id'];
            $payload['attachment_filename'] = $attachmentMeta['filename'];
            $payload['attachment_template_key'] = $attachmentMeta['template_key'];
            $payload['attachment_template_name'] = $attachmentMeta['template_name'];
            $payload['attachment_resolution'] = $attachmentMeta['resolution'];
            $payload['attachment_actor_user_id'] = $actor->id;
            $payload['attachment_hide_freight'] = ! $maySeeFreight;
        }

        $templateId = $validated['template_id'] ?? null;
        if (is_string($templateId) && $templateId !== '') {
            $template = CommunicationTemplate::query()->whereKey($templateId)->firstOrFail();
            $payload['template_name'] = $template->name;
        }

        $consentSubjectType = filled($validated['consent_subject_type'] ?? null)
            ? (string) $validated['consent_subject_type']
            : $validated['subject_type'];
        $consentSubjectId = filled($validated['consent_subject_id'] ?? null)
            ? (string) $validated['consent_subject_id']
            : $validated['subject_id'];

        try {
            app(CommunicationDispatchService::class)->queue(
                $company,
                $validated['event_code'],
                $channel,
                $payload,
                [
                    'subject_type' => $consentSubjectType,
                    'subject_id' => $consentSubjectId,
                    'consent_subject_type' => $consentSubjectType,
                    'consent_subject_id' => $consentSubjectId,
                    'document_subject_type' => $validated['subject_type'],
                    'document_subject_id' => $validated['subject_id'],
                    'recipient_role' => $validated['recipient_role'] ?? 'customer',
                    'recipient_name' => $validated['recipient_name'] ?? null,
                    'recipient_contact' => $channel === CommunicationChannel::Email
                        ? ($validated['to_email'] ?? null)
                        : ($validated['to_mobile'] ?? null),
                    'sent_by' => $actor->id,
                ],
                templateId: $validated['template_id'] ?? null,
                dedupeKey: $validated['dedupe_key'],
                creditMicros: $channel->isChargeable() ? 1 : 0,
                actor: $actor,
                branch: $branch,
            );
        } catch (
            CommunicationConsentException
            |CommunicationCreditException
            |CommunicationProviderUnavailableException $exception
        ) {
            throw ValidationException::withMessages(['channel' => $exception->getMessage()]);
        }

        return back()->with('success', 'Communication queued for delivery.');
    }

    public function recordConsent(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);

        $validated = $request->validate([
            'subject_type' => ['required', 'string', 'max:64'],
            'subject_id' => ['required', 'string', 'max:36'],
            'channel' => ['required', 'string', Rule::in(['email', 'sms', 'whatsapp'])],
        ]);

        if (in_array($validated['subject_type'], self::CONFIDENTIAL_SUBJECTS, true)) {
            throw ValidationException::withMessages([
                'subject_type' => 'Confidential internal records cannot receive external communication consent.',
            ]);
        }

        $this->assertSubjectAuthorized($actor, $company, $branch, $validated['subject_type'], forMutation: true, allowParty: true);
        $this->assertSubjectInTenantScope($company, $branch, $validated['subject_type'], $validated['subject_id']);

        CommunicationConsent::query()->updateOrCreate(
            [
                'company_id' => $company->id,
                'subject_type' => $validated['subject_type'],
                'subject_id' => $validated['subject_id'],
                'channel' => $validated['channel'],
            ],
            [
                'status' => 'granted',
                'consented_at' => now(),
                'revoked_at' => null,
            ],
        );

        return back()->with('success', 'Recipient communication consent recorded.');
    }

    public function retry(Request $request, Company $company, Branch $branch, CommunicationDeliveryRequest $deliveryRequest): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);

        if ($deliveryRequest->company_id !== $company->id) {
            abort(404);
        }
        if ($deliveryRequest->branch_id !== null && $deliveryRequest->branch_id !== $branch->id) {
            abort(404);
        }

        if (filled($deliveryRequest->subject_type)) {
            $this->assertSubjectAuthorized($actor, $company, $branch, (string) $deliveryRequest->subject_type, forMutation: true);
        }

        $isManager = (int) $actor->id === (int) $company->owner_user_id
            || $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_MANAGE_SETTINGS, $company, $branch);
        if (! $isManager) {
            abort(403, 'You are not authorized to retry communication deliveries.');
        }

        try {
            $this->recovery->manualReconcile(
                $deliveryRequest,
                CommunicationDeliveryStatus::Queued,
                $actor,
                'Branch operator retry requested',
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['delivery_request' => $exception->getMessage()]);
        }

        return back()->with('success', 'Delivery re-queued cleanly.');
    }

    private function assertSubjectAuthorized(
        User $actor,
        Company $company,
        Branch $branch,
        string $subjectType,
        bool $forMutation = true,
        bool $allowParty = false,
    ): void {
        $policy = match ($subjectType) {
            'enquiry' => [CompanyCapabilities::ENQUIRIES, PermissionCodes::ENQUIRY_VIEW],
            'lorry_receipt' => [CompanyCapabilities::LR_UNIFIED, PermissionCodes::LR_VIEW],
            'partload_bilty' => [CompanyCapabilities::PARTLOAD_LR, PermissionCodes::LR_VIEW],
            'lorry_hire', 'memo_pod' => [CompanyCapabilities::BROKER_LORRY_HIRE, PermissionCodes::BROKER_LORRY_HIRE_VIEW],
            'transporter_voucher' => [CompanyCapabilities::BROKER_VOUCHERS, PermissionCodes::BROKER_VOUCHER_VIEW],
            'broker_invoice' => [CompanyCapabilities::BROKER_INVOICES, PermissionCodes::INVOICE_VIEW],
            'trip_invoice' => [CompanyCapabilities::OWNFLEET_INVOICES, PermissionCodes::INVOICE_VIEW],
            'partload_challan' => [CompanyCapabilities::PARTLOAD_CHALLANS, PermissionCodes::PARTLOAD_CHALLAN_VIEW],
            'partload_main_challan' => [CompanyCapabilities::PARTLOAD_MAIN_CHALLANS, PermissionCodes::PARTLOAD_CHALLAN_VIEW],
            'partload_delivery_receipt' => [CompanyCapabilities::PARTLOAD_DELIVERY_RECEIPTS, PermissionCodes::PARTLOAD_DR_VIEW],
            'partload_invoice' => [CompanyCapabilities::PARTLOAD_INVOICES, PermissionCodes::INVOICE_VIEW],
            'party' => $allowParty ? [CompanyCapabilities::MASTERS_PARTIES, PermissionCodes::PLATFORM_VIEW] : null,
            default => null,
        };

        if ($policy === null) {
            abort(403, 'Unsupported communication document subject.');
        }

        [$capability, $permission] = $policy;
        $capAllowed = $forMutation
            ? $this->capabilities->allowsMutate($company, $capability)
            : $this->capabilities->allowsRead($company, $capability);

        if (! $capAllowed) {
            abort(403, 'Your subscription does not include this module capability.');
        }

        if ((int) $actor->id !== (int) $company->owner_user_id
            && ! $this->authorizer->allowsCustomer($actor, $permission, $company, $branch)) {
            abort(403, 'You are not authorized to share this document.');
        }
    }

    private function assertSubjectInTenantScope(Company $company, Branch $branch, string $subjectType, string $subjectId): void
    {
        $table = match ($subjectType) {
            'party' => 'parties',
            'enquiry' => 'enquiries',
            'lorry_receipt', 'partload_bilty' => 'lorry_receipts',
            'lorry_hire' => 'lorry_hires',
            'memo_pod' => 'broker_deliveries',
            'transporter_voucher' => 'transporter_vouchers',
            'broker_invoice' => 'broker_invoices',
            'trip_invoice' => 'trip_invoices',
            'partload_challan' => 'partload_challans',
            'partload_main_challan' => 'partload_main_challans',
            'partload_delivery_receipt' => 'partload_delivery_receipts',
            'partload_invoice' => 'partload_invoices',
            default => null,
        };

        if ($table === null) {
            abort(404);
        }

        $query = DB::table($table)
            ->where('company_id', $company->id)
            ->where('id', $subjectId)
            ->whereNull('deleted_at');

        if ($table !== 'parties') {
            $query->where('branch_id', $branch->id);
        }

        if (! $query->exists()) {
            abort(404);
        }
    }
}
