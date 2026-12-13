<?php

declare(strict_types=1);

namespace App\Domains\Print;

use App\Domains\Print\Enums\PrintDocumentType;
use App\Models\Branch;
use App\Models\Company;
use App\Models\PrintTemplateConfiguration;
use Illuminate\Support\Collection;

/**
 * Resolution hierarchy: branch override -> company configuration -> system default.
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
     *     copies_source: string,
     *     options: array{show_invocation: bool, show_logo_watermark: bool, show_company_logo: bool},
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

        $applyBranch = $branch !== null && $document['branch_overridable'];
        $rows = PrintTemplateConfiguration::query()
            ->where('company_id', $company->id)
            ->whereIn('document_type', $this->configurationLookupTypes($type))
            ->where(function ($query) use ($branch, $applyBranch): void {
                $query->whereNull('branch_id');
                if ($applyBranch) {
                    $query->orWhere('branch_id', $branch->id);
                }
            })
            ->get();

        $branchRow = $applyBranch
            ? $this->preferredRow($rows, $type, $branch->id)
            : null;
        $companyRow = $this->preferredRow($rows, $type, null);
        $resolution = $branchRow !== null
            ? 'branch_override'
            : ($companyRow !== null ? 'company_default' : 'system_default');
        $templateKey = $branchRow->template_key ?? $companyRow->template_key ?? $fallbackKey;

        $definition = $this->registry->templateDefinition($type, $templateKey);
        $definitionType = $type;
        if ($definition === null && $this->isWorkflowBilty($type)) {
            $legacyDefinition = $this->registry->templateDefinition(PrintDocumentType::Bilty->value, $templateKey);
            if ($legacyDefinition !== null) {
                $definition = $legacyDefinition;
                $definitionType = PrintDocumentType::Bilty->value;
            }
        }

        if ($definition === null || ! $this->entitlement->templateVisible($company, $definitionType, $templateKey)) {
            $templateKey = $this->firstEntitledTemplateKey($company, $document, $fallbackKey);
            $resolution = 'system_default';
            $branchRow = null;
            $companyRow = null;
            $definition = $this->resolveTemplateDefinition($type, $document, $templateKey);
        }

        $templateKey = $definition['key'];
        $paperSource = $this->firstRowWithString($branchRow, $companyRow, 'paper_size');
        $orientationSource = $this->firstRowWithString($branchRow, $companyRow, 'orientation');
        $optionsSource = $this->firstRowWithArray($branchRow, $companyRow, 'options');

        $paperSize = $definition['paper_size'];
        if ($paperSource !== null) {
            $candidatePaper = strtoupper((string) $paperSource->paper_size);
            if (in_array($candidatePaper, $definition['supported_paper_sizes'], true)) {
                $paperSize = $candidatePaper;
            }
        }

        $orientation = $definition['orientation'];
        if ($orientationSource !== null) {
            $candidateOrientation = strtolower((string) $orientationSource->orientation);
            if (in_array($candidateOrientation, $definition['supported_orientations'], true)) {
                $orientation = $candidateOrientation;
            }
        }

        $copiesPayload = null;
        $copiesSource = 'system_default';
        if ($branchRow !== null && is_array($branchRow->copies)) {
            $copiesPayload = $branchRow->copies;
            $copiesSource = 'branch_configuration';
        } elseif ($companyRow !== null && is_array($companyRow->copies)) {
            $copiesPayload = $companyRow->copies;
            $copiesSource = 'company_configuration';
        }

        $copies = $document['supports_copy_config']
            ? $this->mergeCopies($document['copy_types'], $copiesPayload)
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
            'options' => $this->resolvedOptions($optionsSource),
            'copies' => $copies,
            'enabled_copies' => $enabledCopies,
            'copy_count' => count($enabledCopies),
            'copies_source' => $copiesSource,
            'resolution' => $resolution,
        ];
    }

    /**
     * @param  array<int, array{key: string, enabled?: bool, show_freight?: bool}>|null  $previewCopies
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
     *     copies_source: string,
     *     options: array{show_invocation: bool, show_logo_watermark: bool, show_company_logo: bool},
     *     resolution: string
     * }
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
    /**
     * @return list<string>
     */
    private function configurationLookupTypes(string $type): array
    {
        if (! $this->isWorkflowBilty($type)) {
            return [$type];
        }

        return [$type, PrintDocumentType::Bilty->value];
    }

    private function isWorkflowBilty(string $type): bool
    {
        return in_array($type, [
            PrintDocumentType::BrokerBilty->value,
            PrintDocumentType::OwnfleetBilty->value,
            PrintDocumentType::PartloadBilty->value,
        ], true);
    }

    /**
     * Prefer the requested document type, then a legacy generic bilty row at the same scope.
     *
     * @param  Collection<int, PrintTemplateConfiguration>  $rows
     */
    private function preferredRow(Collection $rows, string $type, ?string $branchId): ?PrintTemplateConfiguration
    {
        $scoped = $rows->filter(function (PrintTemplateConfiguration $row) use ($branchId): bool {
            return $branchId === null
                ? $row->branch_id === null
                : $row->branch_id === $branchId;
        });

        $specific = $scoped->firstWhere('document_type', $type);
        if ($specific instanceof PrintTemplateConfiguration) {
            return $specific;
        }

        if (! $this->isWorkflowBilty($type)) {
            return null;
        }

        $legacy = $scoped->firstWhere('document_type', PrintDocumentType::Bilty->value);

        return $legacy instanceof PrintTemplateConfiguration ? $legacy : null;
    }

    /**
     * @return array{show_invocation: bool, show_logo_watermark: bool, show_company_logo: bool}
     */
    private function resolvedOptions(?PrintTemplateConfiguration $source): array
    {
        $stored = $source?->options;

        return [
            'show_invocation' => (bool) ($stored['show_invocation'] ?? true),
            'show_logo_watermark' => (bool) ($stored['show_logo_watermark'] ?? true),
            'show_company_logo' => (bool) ($stored['show_company_logo'] ?? true),
        ];
    }

    private function firstRowWithString(?PrintTemplateConfiguration $branchRow, ?PrintTemplateConfiguration $companyRow, string $attribute): ?PrintTemplateConfiguration
    {
        if ($branchRow !== null && is_string($branchRow->getAttribute($attribute)) && $branchRow->getAttribute($attribute) !== '') {
            return $branchRow;
        }

        if ($companyRow !== null && is_string($companyRow->getAttribute($attribute)) && $companyRow->getAttribute($attribute) !== '') {
            return $companyRow;
        }

        return null;
    }

    private function firstRowWithArray(?PrintTemplateConfiguration $branchRow, ?PrintTemplateConfiguration $companyRow, string $attribute): ?PrintTemplateConfiguration
    {
        if ($branchRow !== null && is_array($branchRow->getAttribute($attribute))) {
            return $branchRow;
        }

        if ($companyRow !== null && is_array($companyRow->getAttribute($attribute))) {
            return $companyRow;
        }

        return null;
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
