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
     * }>
     */
    public function documents(): array
    {
        /** @var array<string, array<string, mixed>> $configured */
        $configured = (array) config('print_templates.documents', []);

        $documents = [];
        foreach ($configured as $type => $row) {
            $documents[] = [
                'type' => (string) $type,
                'label' => (string) ($row['label'] ?? $type),
                'description' => (string) ($row['description'] ?? ''),
                'default' => (string) ($row['default'] ?? 'standard'),
                'branch_overridable' => (bool) ($row['branch_overridable'] ?? true),
                'templates' => $this->normalizeTemplates($row['templates'] ?? []),
            ];
        }

        usort($documents, fn (array $a, array $b): int => strcmp($a['label'], $b['label']));

        return $documents;
    }

    /**
     * @return array{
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
     *     name: string,
     *     description: string,
     *     inertia_page: string,
     *     layout_variant: string|null,
     *     paper_size: string,
     *     orientation: string,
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
            $orientation = strtolower((string) ($row['orientation'] ?? 'portrait'));

            $templates[] = [
                'key' => (string) $row['key'],
                'name' => (string) ($row['name'] ?? $row['key']),
                'description' => (string) ($row['description'] ?? ''),
                'inertia_page' => (string) ($row['inertia_page'] ?? ''),
                'layout_variant' => isset($row['layout_variant']) ? (string) $row['layout_variant'] : null,
                'paper_size' => in_array($paper, ['A4', 'A5'], true) ? $paper : 'A4',
                'orientation' => in_array($orientation, ['portrait', 'landscape'], true) ? $orientation : 'portrait',
                'preview_tone' => (string) ($row['preview_tone'] ?? 'slate'),
            ];
        }

        return $templates;
    }
}
