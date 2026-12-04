<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch;

use App\Domains\Communications\CommunicationConsentException;
use App\Domains\Communications\CommunicationCreditException;
use App\Domains\Communications\CommunicationDispatchService;
use App\Domains\Communications\CommunicationProviderUnavailableException;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\CommunicationConsent;
use App\Models\CommunicationTemplate;
use App\Models\Company;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class DocumentCommunicationController extends Controller
{
    use AuthorizesBranchPanel;

    public function share(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, app(CompanyAccessService::class));

        $validated = $request->validate([
            'event_code' => ['required', 'string', 'max:96'],
            'channel' => ['required', Rule::enum(CommunicationChannel::class)],
            'template_id' => ['nullable', 'uuid', 'exists:communication_templates,id'],
            'subject_type' => ['required', 'string', 'max:64'],
            'subject_id' => ['required', 'string', 'max:36'],
            'to_email' => ['nullable', 'email'],
            'to_mobile' => ['nullable', 'string', 'max:32'],
            'message_preview' => ['required', 'string', 'max:2000'],
            'document_label' => ['required', 'string', 'max:191'],
            'dedupe_key' => ['required', 'string', 'max:191'],
        ]);

        $channel = CommunicationChannel::from($validated['channel']);

        $payload = array_filter([
            'to_email' => $validated['to_email'] ?? null,
            'to_mobile' => $validated['to_mobile'] ?? null,
            'subject' => $validated['document_label'],
            'body' => $validated['message_preview'],
        ]);

        $attachmentMeta = app(DocumentPrintAttachmentService::class)->resolveMetadata(
            $company,
            $branch,
            $validated['subject_type'],
            $validated['subject_id'],
            $validated['document_label'],
        );
        if ($attachmentMeta !== null) {
            $payload['attachment_branch_id'] = $attachmentMeta['branch_id'];
            $payload['attachment_subject_type'] = $attachmentMeta['subject_type'];
            $payload['attachment_subject_id'] = $attachmentMeta['subject_id'];
            $payload['attachment_filename'] = $attachmentMeta['filename'];
            $payload['attachment_template_key'] = $attachmentMeta['template_key'];
            $payload['attachment_template_name'] = $attachmentMeta['template_name'];
            $payload['attachment_resolution'] = $attachmentMeta['resolution'];
        }

        $templateId = $validated['template_id'] ?? null;
        if (is_string($templateId)) {
            $template = CommunicationTemplate::query()->whereKey($templateId)->firstOrFail();
            $payload['template_name'] = $template->name;
        }

        try {
            app(CommunicationDispatchService::class)->queue(
                $company,
                $validated['event_code'],
                $channel,
                $payload,
                [
                    'subject_type' => $validated['subject_type'],
                    'subject_id' => $validated['subject_id'],
                    'sent_by' => $actor->id,
                ],
                templateId: $validated['template_id'] ?? null,
                dedupeKey: $validated['dedupe_key'],
                creditMicros: $channel->isChargeable() ? 1 : 0,
                actor: $actor,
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
        $this->activateBranchPanel($request, $company, $branch, app(CompanyAccessService::class));

        $validated = $request->validate([
            'subject_type' => ['required', 'string', 'max:64'],
            'subject_id' => ['required', 'string', 'max:36'],
            'channel' => ['required', 'string', Rule::in(['email', 'sms', 'whatsapp'])],
        ]);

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

        return back()->with('success', 'Consent recorded.');
    }
}
