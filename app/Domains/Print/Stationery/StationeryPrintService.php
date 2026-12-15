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
        $cal = $this->calibrationArray($calibration);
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
            $this->calibrationArray($calibration),
            $includeCalibrationMarks,
        );

        return [
            'pdf' => $result['pdf'],
            'warnings' => $result['warnings'],
            'filename' => 'stationery-test-print.pdf',
        ];
    }

    public function ensureProvisionalTirupati(User $owner, Company $company): PrintStationeryLayout
    {
        $existing = PrintStationeryLayout::query()
            ->where('company_id', $company->id)
            ->where('document_type', PrintDocumentType::PartloadBilty->value)
            ->where('name', 'Tirupati Road Lines — Partload Bilty')
            ->whereNull('deleted_at')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return $this->layouts->create($owner, $company, [
            'name' => 'Tirupati Road Lines — Partload Bilty',
            'document_type' => PrintDocumentType::PartloadBilty->value,
            'paper_size' => 'custom',
            'paper_width_mm' => 210,
            'paper_height_mm' => 148,
            'layout_json' => $this->layouts->tirupatiProvisionalLayoutJson(),
            'is_active' => true,
        ]);
    }

    /**
     * @return array{offset_x_mm: float, offset_y_mm: float, scale_x: float, scale_y: float}|null
     */
    private function calibrationArray(?PrintCalibrationProfile $calibration): ?array
    {
        if ($calibration === null) {
            return null;
        }

        return [
            'offset_x_mm' => (float) $calibration->offset_x_mm,
            'offset_y_mm' => (float) $calibration->offset_y_mm,
            'scale_x' => (float) $calibration->scale_x,
            'scale_y' => (float) $calibration->scale_y,
        ];
    }

    private function safeFilename(string $value): string
    {
        $clean = preg_replace('/[^A-Za-z0-9._-]+/', '-', $value) ?? 'document';

        return trim($clean, '-') ?: 'document';
    }
}
