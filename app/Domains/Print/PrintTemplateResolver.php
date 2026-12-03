<?php

declare(strict_types=1);

namespace App\Domains\Print;

use App\Domains\Print\Enums\PrintDocumentType;
use App\Models\Branch;
use App\Models\Company;
use App\Models\PrintTemplateConfiguration;

/**
 * Resolution hierarchy: branch override → company default → system default.
 */
final class PrintTemplateResolver
{
    public function __construct(
        private readonly PrintTemplateRegistry $registry,
        private readonly PrintTemplateEntitlement $entitlement,
    ) {}

    /**
     * @return array{
     *     document_type: string,
     *     template_key: string,
     *     template_name: string,
     *     inertia_page: string,
     *     layout_variant: string|null,
     *     resolution: string
     * }
     */
    public function resolve(
        Company $company,
        ?Branch $branch,
        string|PrintDocumentType $documentType,
        ?string $systemDefaultKey = null,
    ): array {
        $type = $this->registry->normalizeType($documentType);
        $document = $this->registry->document($type);
        $fallbackKey = $systemDefaultKey ?? $document['default'];

        $templateKey = $this->resolveTemplateKey($company, $branch, $type, $fallbackKey);
        if (! $this->entitlement->templateVisible($company, $type, $templateKey)) {
            $templateKey = $this->firstEntitledTemplateKey($company, $document, $fallbackKey);
        }

        $definition = $this->registry->templateDefinition($type, $templateKey)
            ?? $this->registry->templateDefinition($type, $document['default']);

        if ($definition === null) {
            $definition = $document['templates'][0] ?? [
                'key' => 'standard',
                'name' => 'Standard',
                'description' => '',
                'inertia_page' => '',
                'layout_variant' => null,
                'preview_tone' => 'slate',
            ];
            $templateKey = $definition['key'];
        }

        return [
            'document_type' => $type,
            'template_key' => $templateKey,
            'template_name' => $definition['name'],
            'inertia_page' => $definition['inertia_page'],
            'layout_variant' => $definition['layout_variant'],
            'resolution' => $this->resolutionSource($company, $branch, $type, $templateKey),
        ];
    }

    private function resolveTemplateKey(
        Company $company,
        ?Branch $branch,
        string $documentType,
        string $systemDefault,
    ): string {
        if ($branch !== null) {
            $branchRow = PrintTemplateConfiguration::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->where('document_type', $documentType)
                ->first();

            if ($branchRow !== null) {
                return $branchRow->template_key;
            }
        }

        $companyRow = PrintTemplateConfiguration::query()
            ->where('company_id', $company->id)
            ->whereNull('branch_id')
            ->where('document_type', $documentType)
            ->first();

        if ($companyRow !== null) {
            return $companyRow->template_key;
        }

        return $systemDefault;
    }

    private function resolutionSource(
        Company $company,
        ?Branch $branch,
        string $documentType,
        string $templateKey,
    ): string {
        if ($branch !== null) {
            $exists = PrintTemplateConfiguration::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->where('document_type', $documentType)
                ->where('template_key', $templateKey)
                ->exists();

            if ($exists) {
                return 'branch_override';
            }
        }

        $companyExists = PrintTemplateConfiguration::query()
            ->where('company_id', $company->id)
            ->whereNull('branch_id')
            ->where('document_type', $documentType)
            ->where('template_key', $templateKey)
            ->exists();

        return $companyExists ? 'company_default' : 'system_default';
    }

    /**
     * @param  array{
     *     type: string,
     *     label: string,
     *     description: string,
     *     default: string,
     *     branch_overridable: bool,
     *     templates: list<array{key: string, name: string, description: string, inertia_page: string, layout_variant: string|null, preview_tone: string}>
     * }  $document
     */
    private function firstEntitledTemplateKey(Company $company, array $document, string $fallbackKey): string
    {
        if ($this->entitlement->templateVisible($company, $document['type'], $fallbackKey)) {
            return $fallbackKey;
        }

        foreach ($document['templates'] as $template) {
            if ($this->entitlement->templateVisible($company, $document['type'], $template['key'])) {
                return $template['key'];
            }
        }

        return $document['default'];
    }
}
