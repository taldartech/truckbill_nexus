<?php

declare(strict_types=1);

namespace App\Domains\Print\Stationery;

use Illuminate\Validation\ValidationException;

final class StationeryLayoutValidator
{
    public function __construct(
        private readonly StationeryFieldRegistry $registry = new StationeryFieldRegistry,
    ) {}

    /**
     * @param  array<string, mixed>  $layout
     * @return array<string, mixed>
     */
    public function validate(string $documentType, array $layout): array
    {
        $schemaVersion = (int) ($layout['schema_version'] ?? 0);
        if ($schemaVersion !== 1) {
            throw ValidationException::withMessages([
                'layout_json' => 'Unsupported stationery layout schema_version. Expected 1.',
            ]);
        }

        $paper = $layout['paper'] ?? null;
        if (! is_array($paper)) {
            throw ValidationException::withMessages(['layout_json.paper' => 'Paper configuration is required.']);
        }

        $width = (float) ($paper['width_mm'] ?? 0);
        $height = (float) ($paper['height_mm'] ?? 0);
        if ($width < 50 || $width > 600 || $height < 50 || $height > 600) {
            throw ValidationException::withMessages([
                'layout_json.paper' => 'Paper width/height must be between 50mm and 600mm.',
            ]);
        }

        $orientation = strtolower((string) ($paper['orientation'] ?? 'portrait'));
        if (! in_array($orientation, ['portrait', 'landscape'], true)) {
            throw ValidationException::withMessages([
                'layout_json.paper.orientation' => 'Orientation must be portrait or landscape.',
            ]);
        }

        $copies = $layout['copies'] ?? [];
        if (! is_array($copies) || $copies === []) {
            throw ValidationException::withMessages([
                'layout_json.copies' => 'At least one copy layout is required.',
            ]);
        }

        $copyKeys = [];
        $normalizedCopies = [];
        foreach ($copies as $index => $copy) {
            if (! is_array($copy)) {
                throw ValidationException::withMessages([
                    "layout_json.copies.{$index}" => 'Copy must be an object.',
                ]);
            }
            $key = trim((string) ($copy['key'] ?? ''));
            if ($key === '' || isset($copyKeys[$key])) {
                throw ValidationException::withMessages([
                    "layout_json.copies.{$index}.key" => 'Each copy needs a unique key.',
                ]);
            }
            $copyKeys[$key] = true;
            $normalizedCopies[] = [
                'key' => $key,
                'name' => trim((string) ($copy['name'] ?? $key)),
                'offset_x_mm' => round((float) ($copy['offset_x_mm'] ?? 0), 3),
                'offset_y_mm' => round((float) ($copy['offset_y_mm'] ?? 0), 3),
                'width_mm' => round((float) ($copy['width_mm'] ?? $width), 3),
                'height_mm' => round((float) ($copy['height_mm'] ?? $height), 3),
            ];
        }

        $allowed = array_fill_keys($this->registry->allowedKeys($documentType), true);
        $fields = $layout['fields'] ?? [];
        if (! is_array($fields)) {
            throw ValidationException::withMessages(['layout_json.fields' => 'Fields must be an array.']);
        }

        $normalizedFields = [];
        foreach ($fields as $index => $field) {
            if (! is_array($field)) {
                throw ValidationException::withMessages([
                    "layout_json.fields.{$index}" => 'Field must be an object.',
                ]);
            }
            $fieldKey = trim((string) ($field['field_key'] ?? ''));
            if ($fieldKey === '' || ! isset($allowed[$fieldKey])) {
                throw ValidationException::withMessages([
                    "layout_json.fields.{$index}.field_key" => "Field [{$fieldKey}] is not allowed for this document type.",
                ]);
            }
            $copyKey = trim((string) ($field['copy_key'] ?? ''));
            if ($copyKey === '' || ! isset($copyKeys[$copyKey])) {
                throw ValidationException::withMessages([
                    "layout_json.fields.{$index}.copy_key" => 'Field copy_key must reference a defined copy.',
                ]);
            }

            $normalizedFields[] = [
                'id' => trim((string) ($field['id'] ?? ('f'.$index))),
                'field_key' => $fieldKey,
                'copy_key' => $copyKey,
                'x_mm' => round((float) ($field['x_mm'] ?? 0), 3),
                'y_mm' => round((float) ($field['y_mm'] ?? 0), 3),
                'width_mm' => round(max(1.0, (float) ($field['width_mm'] ?? 20)), 3),
                'height_mm' => round(max(1.0, (float) ($field['height_mm'] ?? 5)), 3),
                'font_family' => 'FreeSans',
                'font_size_pt' => max(6.0, min(24.0, (float) ($field['font_size_pt'] ?? 9))),
                'font_weight' => (($field['font_weight'] ?? 'normal') === 'bold') ? 'bold' : 'normal',
                'align' => in_array(($field['align'] ?? 'left'), ['left', 'center', 'right'], true)
                    ? (string) $field['align']
                    : 'left',
                'valign' => in_array(($field['valign'] ?? 'top'), ['top', 'middle', 'bottom'], true)
                    ? (string) $field['valign']
                    : 'top',
                'wrap' => (bool) ($field['wrap'] ?? false),
                'overflow' => in_array(($field['overflow'] ?? 'warn'), ['wrap', 'shrink', 'warn'], true)
                    ? (string) $field['overflow']
                    : 'warn',
                'visible' => (bool) ($field['visible'] ?? true),
                'date_format' => is_string($field['date_format'] ?? null) ? $field['date_format'] : 'd/m/Y',
                'number_format' => is_string($field['number_format'] ?? null) ? $field['number_format'] : null,
            ];
        }

        $regions = $layout['regions'] ?? [];
        if (! is_array($regions)) {
            throw ValidationException::withMessages(['layout_json.regions' => 'Regions must be an array.']);
        }

        $normalizedRegions = [];
        foreach ($regions as $index => $region) {
            if (! is_array($region)) {
                continue;
            }
            $type = (string) ($region['type'] ?? '');
            if (! in_array($type, ['goods_rows', 'charges_rows'], true)) {
                throw ValidationException::withMessages([
                    "layout_json.regions.{$index}.type" => 'Region type must be goods_rows or charges_rows.',
                ]);
            }
            $copyKey = trim((string) ($region['copy_key'] ?? ''));
            if ($copyKey === '' || ! isset($copyKeys[$copyKey])) {
                throw ValidationException::withMessages([
                    "layout_json.regions.{$index}.copy_key" => 'Region copy_key must reference a defined copy.',
                ]);
            }
            $columns = $region['columns'] ?? [];
            if (! is_array($columns) || $columns === []) {
                throw ValidationException::withMessages([
                    "layout_json.regions.{$index}.columns" => 'Region requires at least one column.',
                ]);
            }
            $normalizedColumns = [];
            foreach ($columns as $colIndex => $column) {
                if (! is_array($column)) {
                    continue;
                }
                $fieldKey = trim((string) ($column['field_key'] ?? ''));
                if ($fieldKey === '' || ! isset($allowed[$fieldKey])) {
                    throw ValidationException::withMessages([
                        "layout_json.regions.{$index}.columns.{$colIndex}.field_key" => "Column field [{$fieldKey}] is not allowed.",
                    ]);
                }
                $normalizedColumns[] = [
                    'field_key' => $fieldKey,
                    'x_mm' => round((float) ($column['x_mm'] ?? 0), 3),
                    'width_mm' => round(max(1.0, (float) ($column['width_mm'] ?? 20)), 3),
                    'align' => in_array(($column['align'] ?? 'left'), ['left', 'center', 'right'], true)
                        ? (string) $column['align']
                        : 'left',
                    'wrap' => (bool) ($column['wrap'] ?? false),
                ];
            }
            $normalizedRegions[] = [
                'id' => trim((string) ($region['id'] ?? ('r'.$index))),
                'type' => $type,
                'copy_key' => $copyKey,
                'x_mm' => round((float) ($region['x_mm'] ?? 0), 3),
                'y_mm' => round((float) ($region['y_mm'] ?? 0), 3),
                'row_height_mm' => round(max(3.0, (float) ($region['row_height_mm'] ?? 5)), 3),
                'max_rows' => max(1, min(40, (int) ($region['max_rows'] ?? 8))),
                'font_size_pt' => max(6.0, min(18.0, (float) ($region['font_size_pt'] ?? 8))),
                'hide_zero_charges' => (bool) ($region['hide_zero_charges'] ?? true),
                'columns' => $normalizedColumns,
            ];
        }

        $reference = is_array($layout['reference'] ?? null) ? $layout['reference'] : [];

        $normalized = [
            'schema_version' => 1,
            'paper' => [
                'size' => (string) ($paper['size'] ?? 'custom'),
                'width_mm' => round($width, 3),
                'height_mm' => round($height, 3),
                'orientation' => $orientation,
            ],
            'copies' => $normalizedCopies,
            'fields' => $normalizedFields,
            'regions' => $normalizedRegions,
            'reference' => [
                'opacity' => max(0.05, min(1.0, (float) ($reference['opacity'] ?? 0.35))),
                'rotation_deg' => (float) ($reference['rotation_deg'] ?? 0),
                'crop' => is_array($reference['crop'] ?? null) ? $reference['crop'] : null,
            ],
        ];

        if (($layout['provisional'] ?? false) === true) {
            $normalized['provisional'] = true;
            $normalized['provisional_note'] = is_string($layout['provisional_note'] ?? null)
                ? $layout['provisional_note']
                : 'Coordinates are provisional until measured and test-printed on physical stationery.';
        }

        $printOffset = is_array($layout['print_offset'] ?? null) ? $layout['print_offset'] : [];
        $normalized['print_offset'] = [
            'offset_x_mm' => round(max(-50.0, min(50.0, (float) ($printOffset['offset_x_mm'] ?? 0))), 3),
            'offset_y_mm' => round(max(-50.0, min(50.0, (float) ($printOffset['offset_y_mm'] ?? 0))), 3),
        ];

        return $normalized;
    }
}
