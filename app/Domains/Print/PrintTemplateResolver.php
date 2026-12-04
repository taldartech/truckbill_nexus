<?php

declare(strict_types=1);

namespace App\Domains\Print;

use App\Domains\Print\Enums\PrintDocumentType;
use App\Models\Branch;
use App\Models\Company;
use App\Models\PrintTemplateConfiguration;

/**
 * Resolution hierarchy: branch override -> company default -> system default.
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
     *     paper_size: string,
     *     orientation: string,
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

        $rows = PrintTemplateConfiguration::query()
            ->where('company_id', $company->id)
            ->where('document_type', $type)
            ->where(function ($query) use ($branch): void {
                $query->whereNull('branch_id');
                if ($branch !== null) {
                    $query->orWhere('branch_id', $branch->id);
                }
            })
            ->get(['branch_id', 'template_key']);

        $branchRow = $branch !== null
            ? $rows->firstWhere('branch_id', $branch->id)
            : null;
        $companyRow = $rows->firstWhere('branch_id', null);

        $templateKey = $branchRow->template_key ?? $companyRow->template_key ?? $fallbackKey;
        $resolution = $branchRow !== null
            ? 'branch_override'
            : ($companyRow !== null ? 'company_default' : 'system_default');

        if (! $this->entitlement->templateVisible($company, $type, $templateKey)) {
            $templateKey = $this->firstEntitledTemplateKey($company, $document, $fallbackKey);
            $resolution = 'system_default';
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
                'paper_size' => 'A4',
                'orientation' => 'portrait',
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
            'paper_size' => $definition['paper_size'],
            'orientation' => $definition['orientation'],
            'resolution' => $resolution,
        ];
    }

    /**
     * @return array{
     *     document_type: string,
     *     template_key: string,
     *     template_name: string,
     *     inertia_page: string,
     *     layout_variant: string|null,
     *     paper_size: string,
     *     orientation: string,
     *     resolution: string
     * }
     */
    public function resolveWithPreview(
        Company $company,
        ?Branch $branch,
        string|PrintDocumentType $documentType,
        ?string $previewKey = null,
        ?string $systemDefaultKey = null,
    ): array {
        $type = $this->registry->normalizeType($documentType);
        $cleanPreview = $previewKey !== null ? trim($previewKey) : '';
        if ($cleanPreview !== '') {
            $definition = $this->registry->templateDefinition($type, $cleanPreview);
            if ($definition !== null && $this->entitlement->templateVisible($company, $type, $cleanPreview)) {
                return [
                    'document_type' => $type,
                    'template_key' => $definition['key'],
                    'template_name' => $definition['name'],
                    'inertia_page' => $definition['inertia_page'],
                    'layout_variant' => $definition['layout_variant'],
                    'paper_size' => $definition['paper_size'],
                    'orientation' => $definition['orientation'],
                    'resolution' => 'preview_override',
                ];
            }
        }

        return $this->resolve($company, $branch, $type, $systemDefaultKey);
    }

    /**
     * @param  array{
     *     type: string,
     *     label: string,
     *     description: string,
     *     default: string,
     *     branch_overridable: bool,
     *     templates: list<array{
     *         key: string,
     *         name: string,
     *         description: string,
     *         inertia_page: string,
     *         layout_variant: string|null,
     *         paper_size: string,
     *         orientation: string,
     *         preview_tone: string
     *     }>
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
