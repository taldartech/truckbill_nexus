<?php

declare(strict_types=1);

namespace App\Domains\Print;

use App\Domains\Print\Enums\PrintDocumentType;
use InvalidArgumentException;

/**
 * Reads the committed system print template registry from config.
 */
final class PrintTemplateRegistry
{
    /**
     * @return list<array{
     *     type: string,
     *     label: string,
     *     description: string,
     *     default: string,
     *     is_report: bool,
     *     branch_overridable: bool,
     *     supports_copy_config: bool,
     *     supports_freight_visibility: bool,
     *     copy_types: list<array{
     *         key: string,
     *         label: string,
     *         mandatory: bool,
     *         default_enabled: bool,
     *         default_show_freight: bool
     *     }>,
     *     templates: list<array{
     *         key: string,
     *         name: string,
     *         description: string,
     *         inertia_page: string,
     *         layout_variant: string|null,
     *         paper_size: string,
     *         orientation: string,
     *         supported_paper_sizes: list<string>,
     *         supported_orientations: list<string>,
     *         preview_tone: string
     *     }>
     * }>
     */
    public function documents(bool $excludeReports = false): array
    {
        /** @var array<string, array<string, mixed>> $configured */
        $configured = (array) config('print_templates.documents', []);

        $documents = [];
        foreach ($configured as $type => $row) {
            $isReport = (bool) ($row['is_report'] ?? false);
            if ($excludeReports && $isReport) {
                continue;
            }

            $documents[] = [
                'type' => (string) $type,
                'label' => (string) ($row['label'] ?? $type),
                'description' => (string) ($row['description'] ?? ''),
                'default' => (string) ($row['default'] ?? 'standard'),
                'is_report' => $isReport,
                'branch_overridable' => (bool) ($row['branch_overridable'] ?? true),
                'supports_copy_config' => (bool) ($row['supports_copy_config'] ?? false),
                'supports_freight_visibility' => (bool) ($row['supports_freight_visibility'] ?? false),
                'copy_types' => $this->normalizeCopyTypes($row['copy_types'] ?? []),
                'templates' => $this->normalizeTemplates($row['templates'] ?? []),
            ];
        }

        return $documents;
    }

    /**
     * @return array{
     *     type: string,
     *     label: string,
     *     description: string,
     *     default: string,
     *     is_report: bool,
     *     branch_overridable: bool,
     *     supports_copy_config: bool,
     *     supports_freight_visibility: bool,
     *     copy_types: list<array{
     *         key: string,
     *         label: string,
     *         mandatory: bool,
     *         default_enabled: bool,
     *         default_show_freight: bool
     *     }>,
     *     templates: list<array{
     *         key: string,
     *         name: string,
     *         description: string,
     *         inertia_page: string,
     *         layout_variant: string|null,
     *         paper_size: string,
     *         orientation: string,
     *         supported_paper_sizes: list<string>,
     *         supported_orientations: list<string>,
     *         preview_tone: string
     *     }>
     * }
     */
    public function document(string $documentType): array
    {
        foreach ($this->documents() as $document) {
            if ($document['type'] === $documentType) {
                return $document;
            }
        }

        throw new InvalidArgumentException('Unknown print document type.');
    }

    public function normalizeType(string|PrintDocumentType $type): string
    {
        if ($type instanceof PrintDocumentType) {
            return $type->value;
        }

        PrintDocumentType::from($type);

        return $type;
    }

    /**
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
     * }|null
     */
    public function templateDefinition(string $documentType, string $templateKey): ?array
    {
        $document = $this->document($documentType);

        foreach ($document['templates'] as $template) {
            if ($template['key'] === $templateKey) {
                return $template;
            }
        }

        return null;
    }

    /**
     * @return list<array{
     *     key: string,
     *     label: string,
     *     mandatory: bool,
     *     default_enabled: bool,
     *     default_show_freight: bool
     * }>
     */
    private function normalizeCopyTypes(mixed $raw): array
    {
        if (! is_array($raw) || $raw === []) {
            return [
                [
                    'key' => 'original',
                    'label' => 'Original Copy',
                    'mandatory' => true,
                    'default_enabled' => true,
                    'default_show_freight' => true,
                ],
            ];
        }

        $copies = [];
        foreach ($raw as $row) {
            if (! is_array($row) || ! isset($row['key'])) {
                continue;
            }

            $mandatory = (bool) ($row['mandatory'] ?? false);
            $copies[] = [
                'key' => (string) $row['key'],
                'label' => (string) ($row['label'] ?? $row['key']),
                'mandatory' => $mandatory,
                'default_enabled' => $mandatory ? true : (bool) ($row['default_enabled'] ?? true),
                'default_show_freight' => (bool) ($row['default_show_freight'] ?? true),
            ];
        }

        return $copies;
    }

    /**
     * @return list<array{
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
     * }>
     */
    private function normalizeTemplates(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $templates = [];
        foreach ($raw as $row) {
            if (! is_array($row) || ! isset($row['key'])) {
                continue;
            }

            $paper = strtoupper((string) ($row['paper_size'] ?? 'A4'));
            $paper = in_array($paper, ['A4', 'A5'], true) ? $paper : 'A4';

            $orientation = strtolower((string) ($row['orientation'] ?? 'portrait'));
            $orientation = in_array($orientation, ['portrait', 'landscape'], true) ? $orientation : 'portrait';

            $supportedPapers = array_values(array_unique(array_filter(
                array_map(fn ($p) => strtoupper((string) $p), (array) ($row['supported_paper_sizes'] ?? [$paper])),
                fn ($p) => in_array($p, ['A4', 'A5'], true),
            )));
            if (! in_array($paper, $supportedPapers, true)) {
                array_unshift($supportedPapers, $paper);
            }

            $supportedOrientations = array_values(array_unique(array_filter(
                array_map(fn ($o) => strtolower((string) $o), (array) ($row['supported_orientations'] ?? [$orientation])),
                fn ($o) => in_array($o, ['portrait', 'landscape'], true),
            )));
            if (! in_array($orientation, $supportedOrientations, true)) {
                array_unshift($supportedOrientations, $orientation);
            }

            $templates[] = [
                'key' => (string) $row['key'],
                'name' => (string) ($row['name'] ?? $row['key']),
                'description' => (string) ($row['description'] ?? ''),
                'inertia_page' => (string) ($row['inertia_page'] ?? ''),
                'layout_variant' => isset($row['layout_variant']) ? (string) $row['layout_variant'] : null,
                'paper_size' => $paper,
                'orientation' => $orientation,
                'supported_paper_sizes' => $supportedPapers,
                'supported_orientations' => $supportedOrientations,
                'preview_tone' => (string) ($row['preview_tone'] ?? 'slate'),
            ];
        }

        return $templates;
    }
}
