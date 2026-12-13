<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Print\Exceptions\DocumentPrintException;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Authoritative branch document PDF download endpoint using the unified print pipeline.
 */
final class DocumentPdfController extends Controller
{
    use AuthorizesBranchPanel;

    public function __invoke(
        Request $request,
        string $subjectType,
        string $subjectId,
        Company $company,
        Branch $branch,
        CompanyAccessService $access,
        DocumentPrintAttachmentService $attachments,
    ): Response {
        $actor = $this->activateBranchPanel($request, $company, $branch, $access);

        $previewKey = trim($request->string('preview_template')->toString());
        if ($previewKey === '') {
            $previewKey = trim($request->string('template')->toString());
        }

        $withFreight = $request->has('with_freight')
            ? $request->boolean('with_freight')
            : null;

        try {
            $rendered = $attachments->renderForDownload(
                company: $company,
                branch: $branch,
                subjectType: $subjectType,
                subjectId: $subjectId,
                actor: $actor,
                previewTemplateKey: $previewKey !== '' ? $previewKey : null,
                withFreight: $withFreight,
            );
        } catch (DocumentPrintException $exception) {
            $status = match ($exception->reasonCode) {
                'unauthorized_tenant',
                'unauthorized_branch',
                'unauthorized_permission',
                'entitlement_denied',
                'freight_restricted' => 403,
                'unapproved_invoice',
                'unsupported_document_type' => 422,
                default => 404,
            };

            abort($status, $exception->getMessage());
        }

        $disposition = $request->boolean('download') ? 'attachment' : 'inline';

        return response($rendered['bytes'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.$rendered['filename'].'"',
            'X-Print-Template-Key' => $rendered['template_key'],
            'X-Print-Paper-Size' => $rendered['paper_size'],
            'X-Print-Orientation' => $rendered['orientation'],
        ]);
    }
}
