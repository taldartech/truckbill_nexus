<?php

declare(strict_types=1);

namespace App\Domains\Print\Stationery;

use App\Domains\Print\Enums\PrintDocumentType;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\PrintCalibrationProfile;
use App\Models\PrintStationeryLayout;
use App\Models\User;
use InvalidArgumentException;

final class StationeryPrintService
{
    public function __construct(
        private readonly StationeryLayoutService $layouts = new StationeryLayoutService,
        private readonly StationeryPartloadBiltyValueMapper $mapper = new StationeryPartloadBiltyValueMapper,
        private readonly StationeryDataOnlyPdfRenderer $renderer = new StationeryDataOnlyPdfRenderer,
    ) {}

    /**
     * @return array{pdf: string, warnings: list<string>, layout: PrintStationeryLayout, filename: string}
     */
    public function renderPartloadBilty(
        Company $company,
        Branch $branch,
        LorryReceipt $lorryReceipt,
        ?PrintStationeryLayout $layout = null,
        ?PrintCalibrationProfile $calibration = null,
        bool $includeFreight = true,
        bool $includeCalibrationMarks = false,
    ): array {
        if ($lorryReceipt->company_id !== $company->id || $lorryReceipt->branch_id !== $branch->id) {
            throw new InvalidArgumentException('Bilty does not belong to the requested company/branch.');
        }

        $resolved = $layout ?? $this->layouts->resolveDefault(
            $company,
            PrintDocumentType::PartloadBilty->value,
            $branch,
        );

        if ($resolved === null || ! $resolved->is_active || $resolved->trashed()) {
            throw new InvalidArgumentException('No active stationery layout is configured for Partload Bilty.');
        }

        if ($resolved->company_id !== $company->id) {
            throw new InvalidArgumentException('Stationery layout does not belong to this company.');
        }

        $mapped = $this->mapper->map($lorryReceipt, $includeFreight);
        $cal = $this->mergedCalibration($resolved->layout_json, $calibration);
        $result = $this->renderer->render(
            $resolved->layout_json,
            $mapped['values'],
            $mapped['goods_rows'],
            $mapped['charge_rows'],
            $cal,
            $includeCalibrationMarks,
        );

        return [
            'pdf' => $result['pdf'],
            'warnings' => $result['warnings'],
            'layout' => $resolved,
            'filename' => $this->safeFilename($lorryReceipt->lr_number).'-stationery.pdf',
        ];
    }

    /**
     * @param  array{values: array<string, mixed>, goods_rows: list<array<string, mixed>>, charge_rows: list<array{particular: string, amount: float|int|string}>}|null  $sampleOverride
     * @return array{pdf: string, warnings: list<string>, filename: string}
     */
    public function renderTestPrint(
        PrintStationeryLayout $layout,
        ?PrintCalibrationProfile $calibration = null,
        bool $includeCalibrationMarks = true,
        ?array $sampleOverride = null,
    ): array {
        $sample = $sampleOverride ?? $this->mapper->sample();
        $result = $this->renderer->render(
            $layout->layout_json,
            $sample['values'],
            $sample['goods_rows'],
            $sample['charge_rows'],
            $this->mergedCalibration($layout->layout_json, $calibration),
            $includeCalibrationMarks,
        );

        return [
            'pdf' => $result['pdf'],
            'warnings' => $result['warnings'],
            'filename' => 'stationery-test-print.pdf',
        ];
    }

    public function ensureSampleLayout(User $owner, Company $company): PrintStationeryLayout
    {
        $existing = PrintStationeryLayout::query()
            ->where('company_id', $company->id)
            ->where('document_type', PrintDocumentType::PartloadBilty->value)
            ->where('name', 'Sample — Partload Bilty')
            ->whereNull('deleted_at')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return $this->layouts->create($owner, $company, [
            'name' => 'Sample — Partload Bilty',
            'document_type' => PrintDocumentType::PartloadBilty->value,
            'paper_size' => 'custom',
            'paper_width_mm' => 210,
            'paper_height_mm' => 148,
            'layout_json' => $this->layouts->samplePartloadBiltyLayoutJson(),
            'is_active' => true,
        ]);
    }

    /**
     * Merge simple layout print_offset with an optional named calibration profile.
     *
     * @param  array<string, mixed>  $layoutJson
     * @return array{offset_x_mm: float, offset_y_mm: float, scale_x: float, scale_y: float}
     */
    private function mergedCalibration(array $layoutJson, ?PrintCalibrationProfile $calibration): array
    {
        $printOffset = is_array($layoutJson['print_offset'] ?? null) ? $layoutJson['print_offset'] : [];
        $offsetX = (float) ($printOffset['offset_x_mm'] ?? 0);
        $offsetY = (float) ($printOffset['offset_y_mm'] ?? 0);
        $scaleX = 1.0;
        $scaleY = 1.0;

        if ($calibration !== null) {
            $offsetX += (float) $calibration->offset_x_mm;
            $offsetY += (float) $calibration->offset_y_mm;
            $scaleX = (float) $calibration->scale_x;
            $scaleY = (float) $calibration->scale_y;
        }

        return [
            'offset_x_mm' => $offsetX,
            'offset_y_mm' => $offsetY,
            'scale_x' => $scaleX,
            'scale_y' => $scaleY,
        ];
    }

    private function safeFilename(string $value): string
    {
        $clean = preg_replace('/[^A-Za-z0-9._-]+/', '-', $value) ?? 'document';

        return trim($clean, '-') ?: 'document';
    }
}
