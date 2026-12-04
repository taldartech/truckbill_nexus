<?php

declare(strict_types=1);

namespace App\Domains\Print;

use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\Exceptions\DocumentPrintException;
use App\Domains\Print\Pdf\UnifiedPdfRenderer;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;

/**
 * Unified authoritative document attachment & PDF generation facade shared across
 * Browser PDF downloads, Email attachments, and WhatsApp attachments.
 */
final class DocumentPrintAttachmentService
{
    private PrintTemplateResolver $resolver;

    private DocumentPrintDataProvider $dataProvider;

    private UnifiedPdfRenderer $renderer;

    public function __construct(
        ?PrintTemplateResolver $resolver = null,
        ?DocumentPrintDataProvider $dataProvider = null,
        ?UnifiedPdfRenderer $renderer = null,
    ) {
        $this->resolver = $resolver ?? new PrintTemplateResolver(
            new PrintTemplateRegistry,
            new PrintTemplateEntitlement(new CompanyCapabilityResolver),
        );
        $this->dataProvider = $dataProvider ?? new DocumentPrintDataProvider($this->resolver);
        $this->renderer = $renderer ?? new UnifiedPdfRenderer;
    }

    /**
     * @return array{
     *     branch_id: string,
     *     subject_type: string,
     *     subject_id: string,
     *     document_type: string,
     *     template_key: string,
     *     template_name: string,
     *     layout_variant: string|null,
     *     paper_size: string,
     *     orientation: string,
     *     resolution: string,
     *     filename: string
     * }|null
     */
    public function resolveMetadata(
        Company $company,
        Branch $branch,
        string $subjectType,
        string $subjectId,
        ?string $fallbackLabel = null,
    ): ?array {
        $slug = preg_replace('/[^a-zA-Z0-9_-]+/', '-', strtolower($fallbackLabel ?: $subjectType.'-'.$subjectId));
        $slug = trim((string) $slug, '-') ?: 'document';

        if ($subjectType === 'subscription_invoice') {
            return [
                'branch_id' => $branch->id,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'document_type' => 'subscription_invoice',
                'template_key' => 'subscription_tax_invoice',
                'template_name' => 'Tax Invoice',
                'layout_variant' => 'legacy_modern',
                'paper_size' => 'A4',
                'orientation' => 'portrait',
                'resolution' => 'approved_snapshot',
                'filename' => "{$slug}-subscription_tax_invoice.pdf",
            ];
        }

        $docType = $this->documentTypeForSubject($subjectType);
        if ($docType === null) {
            return null;
        }

        $resolved = $this->resolver->resolve($company, $branch, $docType);

        return [
            'branch_id' => $branch->id,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'document_type' => $resolved['document_type'],
            'template_key' => $resolved['template_key'],
            'template_name' => $resolved['template_name'],
            'layout_variant' => $resolved['layout_variant'],
            'paper_size' => $resolved['paper_size'],
            'orientation' => $resolved['orientation'],
            'resolution' => $resolved['resolution'],
            'filename' => "{$slug}-{$resolved['template_key']}.pdf",
        ];
    }

    /**
     * Render a PDF attachment for a queued communication delivery.
     * Throws DocumentPrintException when an attachment was requested but the subject
     * cannot be resolved or authorized — never fabricates blank fallback PDFs.
     *
     * @param  array<string, mixed>  $payload
     * @return array{filename: string, bytes: string, template_key: string, resolution: string, paper_size: string, orientation: string}|null
     */
    public function buildPdfForDelivery(string $companyId, array $payload): ?array
    {
        $subjectType = (string) ($payload['attachment_subject_type'] ?? '');
        $subjectId = (string) ($payload['attachment_subject_id'] ?? '');
        $branchId = (string) ($payload['attachment_branch_id'] ?? '');
        if ($subjectType === '' || $subjectId === '') {
            return null;
        }

        $company = Company::query()->find($companyId);
        if ($company === null) {
            throw new DocumentPrintException('unauthorized_tenant', 'Company workspace does not exist for attachment rendering.');
        }

        $branch = null;
        if ($subjectType !== 'subscription_invoice') {
            if ($branchId === '') {
                throw new DocumentPrintException('unauthorized_branch', 'Branch identifier is required for operational PDF attachments.');
            }

            $branch = Branch::query()->where('company_id', $company->id)->find($branchId);
            if ($branch === null) {
                throw new DocumentPrintException('unauthorized_branch', 'Branch does not belong to the sending company.');
            }
        }

        $actor = null;
        if (filled($payload['attachment_actor_user_id'] ?? null)) {
            $actor = User::query()->find((int) $payload['attachment_actor_user_id']);
        }

        $previewKey = isset($payload['attachment_preview_template']) && is_string($payload['attachment_preview_template'])
            ? $payload['attachment_preview_template']
            : null;
        $hideFreight = (bool) ($payload['attachment_hide_freight'] ?? false);

        $document = $this->dataProvider->build(
            company: $company,
            branch: $branch,
            subjectType: $subjectType,
            subjectId: $subjectId,
            actor: $actor,
            previewTemplateKey: $previewKey,
            forceHideFreight: $hideFreight,
        );

        $bytes = $this->renderer->render($document);
        $fallbackSlug = preg_replace('/[^a-zA-Z0-9_-]+/', '-', strtolower((string) ($payload['subject'] ?? $subjectType.'-'.$subjectId)));
        $fallbackSlug = trim((string) $fallbackSlug, '-') ?: 'document';
        $defaultFilename = "{$fallbackSlug}-{$document['template_key']}.pdf";

        return [
            'filename' => (string) ($payload['attachment_filename'] ?? $defaultFilename),
            'bytes' => $bytes,
            'template_key' => (string) $document['template_key'],
            'resolution' => (string) $document['resolution'],
            'paper_size' => (string) $document['paper_size'],
            'orientation' => (string) $document['orientation'],
        ];
    }

    /**
     * Render a PDF for authenticated browser download using the exact same authoritative pipeline.
     *
     * @return array{filename: string, bytes: string, template_key: string, resolution: string, paper_size: string, orientation: string}
     */
    public function renderForDownload(
        Company $company,
        ?Branch $branch,
        string $subjectType,
        string $subjectId,
        User $actor,
        ?string $previewTemplateKey = null,
        bool $allowInternalUnapprovedSubscription = false,
    ): array {
        $document = $this->dataProvider->build(
            company: $company,
            branch: $branch,
            subjectType: $subjectType,
            subjectId: $subjectId,
            actor: $actor,
            previewTemplateKey: $previewTemplateKey,
            allowInternalUnapprovedSubscription: $allowInternalUnapprovedSubscription,
        );

        $bytes = $this->renderer->render($document);
        $docNum = preg_replace('/[^a-zA-Z0-9_-]+/', '-', strtolower((string) ($document['document_number'] ?: $subjectId)));
        $docNum = trim((string) $docNum, '-') ?: 'document';

        return [
            'filename' => "{$docNum}-{$document['template_key']}.pdf",
            'bytes' => $bytes,
            'template_key' => (string) $document['template_key'],
            'resolution' => (string) $document['resolution'],
            'paper_size' => (string) $document['paper_size'],
            'orientation' => (string) $document['orientation'],
        ];
    }

    public function documentTypeForSubject(string $subjectType): ?PrintDocumentType
    {
        return $this->dataProvider->documentTypeForSubject($subjectType);
    }
}
