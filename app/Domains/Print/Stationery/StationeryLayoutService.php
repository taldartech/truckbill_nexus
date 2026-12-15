<?php

declare(strict_types=1);

namespace App\Domains\Print\Stationery;

use App\Domains\Print\Enums\PrintDocumentType;
use App\Models\Branch;
use App\Models\Company;
use App\Models\PrintCalibrationProfile;
use App\Models\PrintStationeryLayout;
use App\Models\PrintStationeryLayoutAssignment;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class StationeryLayoutService
{
    public function __construct(
        private readonly StationeryLayoutValidator $validator = new StationeryLayoutValidator,
        private readonly StationeryFieldRegistry $registry = new StationeryFieldRegistry,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /**
     * @return Collection<int, PrintStationeryLayout>
     */
    public function listForCompany(Company $company, ?string $documentType = null): Collection
    {
        return PrintStationeryLayout::query()
            ->where('company_id', $company->id)
            ->when($documentType !== null, fn ($q) => $q->where('document_type', $documentType))
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function create(User $owner, Company $company, array $payload): PrintStationeryLayout
    {
        $this->assertOwner($owner, $company);
        $documentType = (string) ($payload['document_type'] ?? PrintDocumentType::PartloadBilty->value);
        $this->registry->fieldsFor($documentType);

        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Template name is required.']);
        }

        $layoutJson = is_array($payload['layout_json'] ?? null)
            ? $payload['layout_json']
            : $this->emptyLayout((float) ($payload['paper_width_mm'] ?? 210), (float) ($payload['paper_height_mm'] ?? 148));

        $normalized = $this->validator->validate($documentType, $layoutJson);
        $paper = $normalized['paper'];

        return $this->auditedTransaction->run(function () use ($owner, $company, $payload, $documentType, $name, $normalized, $paper): PrintStationeryLayout {
            $layout = PrintStationeryLayout::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'document_type' => $documentType,
                'name' => $name,
                'printing_mode' => 'data_only',
                'paper_size' => (string) ($payload['paper_size'] ?? $paper['size']),
                'paper_width_mm' => $paper['width_mm'],
                'paper_height_mm' => $paper['height_mm'],
                'orientation' => $paper['orientation'],
                'copies_per_sheet' => max(1, count($normalized['copies'])),
                'layout_json' => $normalized,
                'schema_version' => 1,
                'reference_background_file_id' => $payload['reference_background_file_id'] ?? null,
                'reference_opacity' => $normalized['reference']['opacity'],
                'is_active' => (bool) ($payload['is_active'] ?? true),
                'created_by_user_id' => $owner->id,
                'updated_by_user_id' => $owner->id,
            ]);

            $this->audit->write(
                AuditAction::Created,
                PrintStationeryLayout::class,
                $layout->id,
                remark: 'Stationery layout created',
                before: null,
                after: ['name' => $layout->name, 'document_type' => $layout->document_type],
            );

            return $layout;
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function update(User $owner, PrintStationeryLayout $layout, array $payload): PrintStationeryLayout
    {
        $company = $layout->company;
        $this->assertOwner($owner, $company);

        $name = array_key_exists('name', $payload) ? trim((string) $payload['name']) : $layout->name;
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Template name is required.']);
        }

        $layoutJson = is_array($payload['layout_json'] ?? null)
            ? $this->validator->validate($layout->document_type, $payload['layout_json'])
            : $layout->layout_json;

        $paper = $layoutJson['paper'];

        return $this->auditedTransaction->run(function () use ($owner, $layout, $payload, $name, $layoutJson, $paper): PrintStationeryLayout {
            $before = $layout->only(['name', 'is_active', 'paper_width_mm', 'paper_height_mm']);
            $layout->fill([
                'name' => $name,
                'paper_size' => (string) ($payload['paper_size'] ?? $layout->paper_size ?? $paper['size']),
                'paper_width_mm' => $paper['width_mm'],
                'paper_height_mm' => $paper['height_mm'],
                'orientation' => $paper['orientation'],
                'copies_per_sheet' => max(1, count($layoutJson['copies'] ?? [])),
                'layout_json' => $layoutJson,
                'reference_background_file_id' => array_key_exists('reference_background_file_id', $payload)
                    ? $payload['reference_background_file_id']
                    : $layout->reference_background_file_id,
                'reference_opacity' => $layoutJson['reference']['opacity'] ?? $layout->reference_opacity,
                'is_active' => array_key_exists('is_active', $payload) ? (bool) $payload['is_active'] : $layout->is_active,
                'updated_by_user_id' => $owner->id,
            ]);
            $layout->save();

            $this->audit->write(
                AuditAction::Updated,
                PrintStationeryLayout::class,
                $layout->id,
                remark: 'Stationery layout updated',
                before: $before,
                after: $layout->only(['name', 'is_active', 'paper_width_mm', 'paper_height_mm']),
            );

            return $layout->fresh() ?? $layout;
        });
    }

    public function duplicate(User $owner, PrintStationeryLayout $layout, ?string $name = null): PrintStationeryLayout
    {
        return $this->create($owner, $layout->company, [
            'document_type' => $layout->document_type,
            'name' => $name ?: ($layout->name.' (Copy)'),
            'paper_size' => $layout->paper_size,
            'paper_width_mm' => (float) $layout->paper_width_mm,
            'paper_height_mm' => (float) $layout->paper_height_mm,
            'layout_json' => $layout->layout_json,
            'reference_background_file_id' => $layout->reference_background_file_id,
            'is_active' => true,
        ]);
    }

    public function archive(User $owner, PrintStationeryLayout $layout, string $remark): void
    {
        $this->assertOwner($owner, $layout->company);
        $remark = trim($remark);
        if ($remark === '') {
            throw ValidationException::withMessages(['delete_remark' => 'A remark is required to archive a layout.']);
        }

        $this->auditedTransaction->run(function () use ($owner, $layout, $remark): void {
            $layout->forceFill([
                'is_active' => false,
                'delete_remark' => $remark,
                'updated_by_user_id' => $owner->id,
            ])->save();
            $layout->delete();
            PrintStationeryLayoutAssignment::query()
                ->where('print_stationery_layout_id', $layout->id)
                ->delete();

            $this->audit->write(
                AuditAction::Deleted,
                PrintStationeryLayout::class,
                $layout->id,
                remark: $remark,
                before: ['name' => $layout->name],
                after: null,
            );
        });
    }

    public function assignDefault(
        User $owner,
        Company $company,
        PrintStationeryLayout $layout,
        ?Branch $branch = null,
    ): PrintStationeryLayoutAssignment {
        $this->assertOwner($owner, $company);
        if ($layout->company_id !== $company->id || ! $layout->is_active || $layout->trashed()) {
            throw ValidationException::withMessages([
                'layout' => 'Only active layouts belonging to this company can be assigned.',
            ]);
        }
        if ($branch !== null && $branch->company_id !== $company->id) {
            throw new InvalidArgumentException('Branch does not belong to company.');
        }

        return $this->auditedTransaction->run(function () use ($company, $layout, $branch): PrintStationeryLayoutAssignment {
            PrintStationeryLayoutAssignment::query()
                ->where('company_id', $company->id)
                ->where('document_type', $layout->document_type)
                ->when(
                    $branch === null,
                    fn ($q) => $q->whereNull('branch_id'),
                    fn ($q) => $q->where('branch_id', $branch->id),
                )
                ->delete();

            return PrintStationeryLayoutAssignment::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'branch_id' => $branch?->id,
                'document_type' => $layout->document_type,
                'print_stationery_layout_id' => $layout->id,
                'is_default' => true,
            ]);
        });
    }

    public function resolveDefault(Company $company, string $documentType, ?Branch $branch = null): ?PrintStationeryLayout
    {
        if ($branch !== null) {
            $branchAssignment = PrintStationeryLayoutAssignment::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->where('document_type', $documentType)
                ->where('is_default', true)
                ->first();
            if ($branchAssignment !== null) {
                return PrintStationeryLayout::query()
                    ->whereKey($branchAssignment->print_stationery_layout_id)
                    ->where('is_active', true)
                    ->whereNull('deleted_at')
                    ->first();
            }
        }

        $companyAssignment = PrintStationeryLayoutAssignment::query()
            ->where('company_id', $company->id)
            ->whereNull('branch_id')
            ->where('document_type', $documentType)
            ->where('is_default', true)
            ->first();

        if ($companyAssignment === null) {
            return null;
        }

        return PrintStationeryLayout::query()
            ->whereKey($companyAssignment->print_stationery_layout_id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    public function export(PrintStationeryLayout $layout): array
    {
        return [
            'schema_version' => 1,
            'export_version' => 1,
            'document_type' => $layout->document_type,
            'name' => $layout->name,
            'printing_mode' => $layout->printing_mode,
            'paper_size' => $layout->paper_size,
            'paper_width_mm' => (float) $layout->paper_width_mm,
            'paper_height_mm' => (float) $layout->paper_height_mm,
            'orientation' => $layout->orientation,
            'layout_json' => $layout->layout_json,
            // Background binary is not embedded — operators re-upload after import.
            'reference_background_included' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $export
     */
    public function import(User $owner, Company $company, array $export): PrintStationeryLayout
    {
        if ((int) ($export['export_version'] ?? 0) !== 1) {
            throw ValidationException::withMessages(['export' => 'Unsupported stationery export version.']);
        }

        return $this->create($owner, $company, [
            'document_type' => (string) ($export['document_type'] ?? PrintDocumentType::PartloadBilty->value),
            'name' => trim((string) ($export['name'] ?? 'Imported layout')),
            'paper_size' => $export['paper_size'] ?? 'custom',
            'paper_width_mm' => (float) ($export['paper_width_mm'] ?? 210),
            'paper_height_mm' => (float) ($export['paper_height_mm'] ?? 148),
            'layout_json' => is_array($export['layout_json'] ?? null) ? $export['layout_json'] : null,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function saveCalibration(User $owner, Company $company, array $payload, ?PrintCalibrationProfile $existing = null): PrintCalibrationProfile
    {
        $this->assertOwner($owner, $company);
        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Calibration profile name is required.']);
        }

        $attrs = [
            'company_id' => $company->id,
            'name' => $name,
            'printer_label' => filled($payload['printer_label'] ?? null) ? trim((string) $payload['printer_label']) : null,
            'offset_x_mm' => round((float) ($payload['offset_x_mm'] ?? 0), 3),
            'offset_y_mm' => round((float) ($payload['offset_y_mm'] ?? 0), 3),
            'scale_x' => round(max(0.5, min(1.5, (float) ($payload['scale_x'] ?? 1))), 5),
            'scale_y' => round(max(0.5, min(1.5, (float) ($payload['scale_y'] ?? 1))), 5),
            'is_active' => (bool) ($payload['is_active'] ?? true),
            'created_by_user_id' => $owner->id,
        ];

        if ($existing !== null) {
            if ($existing->company_id !== $company->id) {
                throw new InvalidArgumentException('Calibration profile does not belong to company.');
            }
            $existing->fill($attrs)->save();

            return $existing->fresh() ?? $existing;
        }

        return PrintCalibrationProfile::query()->create(array_merge($attrs, [
            'id' => (string) Str::uuid(),
        ]));
    }

    /**
     * Provisional Tirupati Road Lines dual-copy landscape A5 sheet (visual estimate only).
     *
     * @return array<string, mixed>
     */
    public function tirupatiProvisionalLayoutJson(): array
    {
        // Landscape sheet ≈ A4 portrait half-height stack of two A5-landscape-like copies.
        $width = 210.0;
        $height = 148.0;
        $half = 74.0;

        $copyFields = static function (string $copyKey, float $yShift = 0.0): array {
            $fields = [
                ['field_key' => 'gr_number', 'x_mm' => 155, 'y_mm' => 10, 'width_mm' => 45, 'height_mm' => 5, 'font_size_pt' => 11, 'font_weight' => 'bold'],
                ['field_key' => 'bilty_date', 'x_mm' => 155, 'y_mm' => 16, 'width_mm' => 45, 'height_mm' => 5, 'font_size_pt' => 9],
                ['field_key' => 'from_station', 'x_mm' => 155, 'y_mm' => 22, 'width_mm' => 45, 'height_mm' => 5, 'font_size_pt' => 9],
                ['field_key' => 'to_station', 'x_mm' => 155, 'y_mm' => 28, 'width_mm' => 45, 'height_mm' => 5, 'font_size_pt' => 9],
                ['field_key' => 'consignor_name', 'x_mm' => 18, 'y_mm' => 22, 'width_mm' => 70, 'height_mm' => 5, 'font_size_pt' => 9],
                ['field_key' => 'consignor_gstin', 'x_mm' => 18, 'y_mm' => 28, 'width_mm' => 70, 'height_mm' => 4, 'font_size_pt' => 8],
                ['field_key' => 'consignee_name', 'x_mm' => 92, 'y_mm' => 22, 'width_mm' => 55, 'height_mm' => 5, 'font_size_pt' => 9],
                ['field_key' => 'consignee_gstin', 'x_mm' => 92, 'y_mm' => 28, 'width_mm' => 55, 'height_mm' => 4, 'font_size_pt' => 8],
                ['field_key' => 'private_marka', 'x_mm' => 18, 'y_mm' => 58, 'width_mm' => 30, 'height_mm' => 4, 'font_size_pt' => 8],
                ['field_key' => 'gst_payable_by', 'x_mm' => 55, 'y_mm' => 58, 'width_mm' => 50, 'height_mm' => 4, 'font_size_pt' => 8],
                ['field_key' => 'total_amount', 'x_mm' => 165, 'y_mm' => 58, 'width_mm' => 35, 'height_mm' => 5, 'font_size_pt' => 10, 'font_weight' => 'bold', 'align' => 'right'],
            ];

            $out = [];
            foreach ($fields as $i => $field) {
                $out[] = array_merge($field, [
                    'id' => $copyKey.'_'.$i,
                    'copy_key' => $copyKey,
                    'y_mm' => $field['y_mm'] + $yShift,
                    'align' => $field['align'] ?? 'left',
                    'valign' => 'middle',
                    'wrap' => false,
                    'overflow' => 'warn',
                    'visible' => true,
                ]);
            }

            return $out;
        };

        return [
            'schema_version' => 1,
            'paper' => [
                'size' => 'custom',
                'width_mm' => $width,
                'height_mm' => $height,
                'orientation' => 'landscape',
            ],
            'copies' => [
                [
                    'key' => 'consignee',
                    'name' => 'Consignee Copy',
                    'offset_x_mm' => 0,
                    'offset_y_mm' => 0,
                    'width_mm' => $width,
                    'height_mm' => $half,
                ],
                [
                    'key' => 'driver',
                    'name' => 'Driver Copy',
                    'offset_x_mm' => 0,
                    'offset_y_mm' => $half,
                    'width_mm' => $width,
                    'height_mm' => $half,
                ],
            ],
            'fields' => array_merge($copyFields('consignee'), $copyFields('driver')),
            'regions' => [
                [
                    'id' => 'goods_consignee',
                    'type' => 'goods_rows',
                    'copy_key' => 'consignee',
                    'x_mm' => 18,
                    'y_mm' => 36,
                    'row_height_mm' => 4.5,
                    'max_rows' => 4,
                    'font_size_pt' => 8,
                    'columns' => [
                        ['field_key' => 'packages', 'x_mm' => 18, 'width_mm' => 12, 'align' => 'center'],
                        ['field_key' => 'goods_description', 'x_mm' => 32, 'width_mm' => 70, 'align' => 'left', 'wrap' => true],
                        ['field_key' => 'charged_weight_kg', 'x_mm' => 105, 'width_mm' => 18, 'align' => 'right'],
                        ['field_key' => 'freight_rate', 'x_mm' => 125, 'width_mm' => 16, 'align' => 'right'],
                        ['field_key' => 'line_freight', 'x_mm' => 165, 'width_mm' => 30, 'align' => 'right'],
                    ],
                ],
                [
                    'id' => 'goods_driver',
                    'type' => 'goods_rows',
                    'copy_key' => 'driver',
                    'x_mm' => 18,
                    'y_mm' => 36,
                    'row_height_mm' => 4.5,
                    'max_rows' => 4,
                    'font_size_pt' => 8,
                    'columns' => [
                        ['field_key' => 'packages', 'x_mm' => 18, 'width_mm' => 12, 'align' => 'center'],
                        ['field_key' => 'goods_description', 'x_mm' => 32, 'width_mm' => 70, 'align' => 'left', 'wrap' => true],
                        ['field_key' => 'charged_weight_kg', 'x_mm' => 105, 'width_mm' => 18, 'align' => 'right'],
                        ['field_key' => 'freight_rate', 'x_mm' => 125, 'width_mm' => 16, 'align' => 'right'],
                        ['field_key' => 'line_freight', 'x_mm' => 165, 'width_mm' => 30, 'align' => 'right'],
                    ],
                ],
            ],
            'reference' => [
                'opacity' => 0.35,
                'rotation_deg' => 0,
                'crop' => null,
            ],
            'provisional' => true,
            'provisional_note' => 'Coordinates estimated from stationery photograph. Measure physical sheet and test-print before production use.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyLayout(float $widthMm, float $heightMm): array
    {
        return [
            'schema_version' => 1,
            'paper' => [
                'size' => 'custom',
                'width_mm' => $widthMm,
                'height_mm' => $heightMm,
                'orientation' => $widthMm >= $heightMm ? 'landscape' : 'portrait',
            ],
            'copies' => [[
                'key' => 'copy_1',
                'name' => 'Copy 1',
                'offset_x_mm' => 0,
                'offset_y_mm' => 0,
                'width_mm' => $widthMm,
                'height_mm' => $heightMm,
            ]],
            'fields' => [],
            'regions' => [],
            'reference' => ['opacity' => 0.35, 'rotation_deg' => 0, 'crop' => null],
        ];
    }

    private function assertOwner(User $owner, Company $company): void
    {
        if ($company->owner_user_id !== $owner->id) {
            throw new InvalidArgumentException('Only the company owner may manage stationery layouts.');
        }
    }
}
