<?php

declare(strict_types=1);

namespace App\Domains\Print;

use App\Domains\Print\Enums\PrintDocumentType;
use App\Models\Branch;
use App\Models\Company;
use App\Models\PrintTemplateConfiguration;

/**
 * Resolution hierarchy: company configuration -> system default.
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
     *     supported_paper_sizes: list<string>,
     *     supported_orientations: list<string>,
     *     supports_copy_config: bool,
     *     supports_freight_visibility: bool,
     *     any_copy_allows_freight: bool,
     *     copies: list<array{
     *         key: string,
     *         label: string,
     *         mandatory: bool,
     *         enabled: bool,
     *         show_freight: bool
     *     }>,
     *     enabled_copies: list<array{
     *         key: string,
     *         label: string,
     *         mandatory: bool,
     *         enabled: bool,
     *         show_freight: bool
     *     }>,
     *     copy_count: int,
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

        $configRow = PrintTemplateConfiguration::query()
            ->where('company_id', $company->id)
            ->where('document_type', $type)
            ->first();

        if ($configRow === null && in_array($type, [
            PrintDocumentType::BrokerBilty->value,
            PrintDocumentType::OwnfleetBilty->value,
            PrintDocumentType::PartloadBilty->value,
        ], true)) {
            $configRow = PrintTemplateConfiguration::query()
                ->where('company_id', $company->id)
                ->where('document_type', PrintDocumentType::Bilty->value)
                ->first();
        }

        $templateKey = $configRow?->template_key ?? $fallbackKey;
        $resolution = $configRow !== null ? 'company_default' : 'system_default';

        if (! $this->entitlement->templateVisible($company, $type, $templateKey)) {
            $templateKey = $this->firstEntitledTemplateKey($company, $document, $fallbackKey);
            $resolution = 'system_default';
        }

        $definition = $this->resolveTemplateDefinition($type, $document, $templateKey);
        $templateKey = $definition['key'];

        $paperSize = $definition['paper_size'];
        if ($configRow !== null && is_string($configRow->paper_size)) {
            $candidatePaper = strtoupper($configRow->paper_size);
            if (in_array($candidatePaper, $definition['supported_paper_sizes'], true)) {
                $paperSize = $candidatePaper;
            }
        }

        $orientation = $definition['orientation'];
        if ($configRow !== null && is_string($configRow->orientation)) {
            $candidateOrientation = strtolower($configRow->orientation);
            if (in_array($candidateOrientation, $definition['supported_orientations'], true)) {
                $orientation = $candidateOrientation;
            }
        }

        $copies = $document['supports_copy_config']
            ? $this->mergeCopies($document['copy_types'], $configRow?->copies)
            : $this->mergeCopies($document['copy_types'], null);
        $enabledCopies = array_values(array_filter($copies, fn (array $copy): bool => $copy['enabled']));
        $supportsCopyConfig = (bool) $document['supports_copy_config'];
        $supportsFreight = (bool) $document['supports_freight_visibility'];

        $anyCopyAllowsFreight = $supportsFreight && collect($enabledCopies)->contains(
            fn (array $copy): bool => (bool) $copy['show_freight'],
        );

        return [
            'document_type' => $type,
            'template_key' => $templateKey,
            'template_name' => $definition['name'],
            'inertia_page' => $definition['inertia_page'],
            'layout_variant' => $definition['layout_variant'],
            'paper_size' => $paperSize,
            'orientation' => $orientation,
            'supported_paper_sizes' => $definition['supported_paper_sizes'],
            'supported_orientations' => $definition['supported_orientations'],
            'supports_copy_config' => $supportsCopyConfig,
            'supports_freight_visibility' => $supportsFreight,
            'any_copy_allows_freight' => $anyCopyAllowsFreight,
            'options' => [
                'show_invocation' => (bool) ($configRow?->options['show_invocation'] ?? true),
                'show_logo_watermark' => (bool) ($configRow?->options['show_logo_watermark'] ?? true),
                'show_company_logo' => (bool) ($configRow?->options['show_company_logo'] ?? true),
            ],
            'copies' => $copies,
            'enabled_copies' => $enabledCopies,
            'copy_count' => count($enabledCopies),
            'resolution' => $resolution,
        ];
    }

    /**
     * @param  array<int, array{key: string, enabled?: bool, show_freight?: bool}>|null  $previewCopies
     * @return array<string, mixed>
     */
    public function resolveWithPreview(
        Company $company,
        ?Branch $branch,
        string|PrintDocumentType $documentType,
        ?string $previewKey = null,
        ?string $systemDefaultKey = null,
        ?string $previewPaperSize = null,
        ?string $previewOrientation = null,
        ?array $previewCopies = null,
    ): array {
        $resolved = $this->resolve($company, $branch, $documentType, $systemDefaultKey);
        $type = $resolved['document_type'];
        $document = $this->registry->document($type);

        $cleanPreview = $previewKey !== null ? trim($previewKey) : '';
        if ($cleanPreview !== '') {
            $definition = $this->registry->templateDefinition($type, $cleanPreview);
            if ($definition !== null && $this->entitlement->templateVisible($company, $type, $cleanPreview)) {
                $resolved['template_key'] = $definition['key'];
                $resolved['template_name'] = $definition['name'];
                $resolved['inertia_page'] = $definition['inertia_page'];
                $resolved['layout_variant'] = $definition['layout_variant'];
                $resolved['supported_paper_sizes'] = $definition['supported_paper_sizes'];
                $resolved['supported_orientations'] = $definition['supported_orientations'];
                $resolved['paper_size'] = in_array($resolved['paper_size'], $definition['supported_paper_sizes'], true)
                    ? $resolved['paper_size']
                    : $definition['paper_size'];
                $resolved['orientation'] = in_array($resolved['orientation'], $definition['supported_orientations'], true)
                    ? $resolved['orientation']
                    : $definition['orientation'];
                $resolved['resolution'] = 'preview_override';
            }
        }

        if ($previewPaperSize !== null && in_array(strtoupper($previewPaperSize), $resolved['supported_paper_sizes'], true)) {
            $resolved['paper_size'] = strtoupper($previewPaperSize);
        }

        if ($previewOrientation !== null && in_array(strtolower($previewOrientation), $resolved['supported_orientations'], true)) {
            $resolved['orientation'] = strtolower($previewOrientation);
        }

        if ($previewCopies !== null) {
            $copies = $this->mergeCopies($document['copy_types'], $previewCopies);
            $enabledCopies = array_values(array_filter($copies, fn (array $copy): bool => $copy['enabled']));
            $resolved['copies'] = $copies;
            $resolved['enabled_copies'] = $enabledCopies;
            $resolved['copy_count'] = count($enabledCopies);
            $resolved['any_copy_allows_freight'] = $resolved['supports_freight_visibility'] && collect($enabledCopies)->contains(
                fn (array $copy): bool => (bool) $copy['show_freight'],
            );
        }

        return $resolved;
    }

    /**
     * @param  list<array{key: string, label: string, mandatory: bool, default_enabled: bool, default_show_freight: bool}>  $predefinedCopies
     * @param  array<int, mixed>|null  $savedCopies
     * @return list<array{key: string, label: string, mandatory: bool, enabled: bool, show_freight: bool}>
     */
    private function mergeCopies(array $predefinedCopies, ?array $savedCopies): array
    {
        $savedByKey = [];
        if (is_array($savedCopies)) {
            foreach ($savedCopies as $row) {
                if (is_array($row) && isset($row['key'])) {
                    $savedByKey[(string) $row['key']] = $row;
                }
            }
        }

        $merged = [];
        foreach ($predefinedCopies as $def) {
            $saved = $savedByKey[$def['key']] ?? null;
            $enabled = $def['mandatory']
                ? true
                : ($saved !== null && array_key_exists('enabled', $saved) ? (bool) $saved['enabled'] : $def['default_enabled']);
            $showFreight = $saved !== null && array_key_exists('show_freight', $saved)
                ? (bool) $saved['show_freight']
                : $def['default_show_freight'];

            $merged[] = [
                'key' => $def['key'],
                'label' => $def['label'],
                'mandatory' => $def['mandatory'],
                'enabled' => $enabled,
                'show_freight' => $showFreight,
            ];
        }

        $hasAnyEnabled = collect($merged)->contains(fn (array $c): bool => $c['enabled']);
        if (! $hasAnyEnabled && $merged !== []) {
            $merged[0]['enabled'] = true;
        }

        return $merged;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array{
     *     key: string,
     *     name: string,
     *     description: string,
     *     inertia_page: string,
     *     layout_variant: string|null,
     *     paper_size: string,
     *     orientation: string,
     *     supported_paper_sizes: list<string>,
     *     supported_orientations: list<string>,
     *     preview_tone: string
     * }
     */
    private function resolveTemplateDefinition(string $type, array $document, string $templateKey): array
    {
        $definition = $this->registry->templateDefinition($type, $templateKey)
            ?? $this->registry->templateDefinition($type, $document['default']);

        if ($definition !== null) {
            return $definition;
        }

        return $document['templates'][0] ?? [
            'key' => 'standard',
            'name' => 'Standard',
            'description' => '',
            'inertia_page' => '',
            'layout_variant' => null,
            'paper_size' => 'A4',
            'orientation' => 'portrait',
            'supported_paper_sizes' => ['A4'],
            'supported_orientations' => ['portrait'],
            'preview_tone' => 'slate',
        ];
    }

    /**
     * @param  array<string, mixed>  $document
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
