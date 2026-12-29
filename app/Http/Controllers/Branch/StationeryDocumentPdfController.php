<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Print\Stationery\StationeryPrintService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\PrintCalibrationProfile;
use App\Models\PrintStationeryLayout;
use App\Support\Presentation\FreightAmountPresentation;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;

/**
 * Data-only stationery PDF for Partload Bilty (pre-printed forms).
 */
final class StationeryDocumentPdfController extends Controller
{
    use AuthorizesBranchPanel;

    public function __invoke(
        Request $request,
        string $subjectType,
        string $subjectId,
        Company $company,
        Branch $branch,
        CompanyAccessService $access,
        StationeryPrintService $prints,
        PermissionAuthorizer $authorizer,
        FreightAmountPresentation $freightPresentation,
    ): Response {
        $actor = $this->activateBranchPanel($request, $company, $branch, $access);
        if (! $authorizer->allowsCustomer($actor, PermissionCodes::LR_VIEW, $company, $branch)) {
            abort(403, 'Not authorized to view Partload Bilty.');
        }

        if ($subjectType !== 'partload_bilty') {
            abort(422, 'Stationery data-only PDF is currently certified for Partload Bilty only.');
        }

        $lr = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereKey($subjectId)
            ->first();

        if ($lr === null) {
            abort(404, 'Partload Bilty not found.');
        }

        $layout = null;
        $layoutId = $request->query('layout');
        if (is_string($layoutId) && $layoutId !== '') {
            $layout = PrintStationeryLayout::query()
                ->where('company_id', $company->id)
                ->whereKey($layoutId)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->first();
            if ($layout === null) {
                abort(404, 'Stationery layout not found.');
            }
        }

        $calibration = null;
        $calibrationId = $request->query('calibration');
        if (is_string($calibrationId) && $calibrationId !== '') {
            $calibration = PrintCalibrationProfile::query()
                ->where('company_id', $company->id)
                ->whereKey($calibrationId)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->first();
        }

        try {
            $rendered = $prints->renderPartloadBilty(
                company: $company,
                branch: $branch,
                lorryReceipt: $lr,
                layout: $layout,
                calibration: $calibration,
                includeFreight: $freightPresentation->viewerMaySeeFreight($actor, $company, $branch)
                    && ! $request->boolean('hide_freight'),
                includeCalibrationMarks: false,
            );
        } catch (InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        $disposition = $request->boolean('download') ? 'attachment' : 'inline';

        return response($rendered['pdf'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.$rendered['filename'].'"',
            'X-Stationery-Layout-Id' => $rendered['layout']->id,
            'X-Stationery-Warnings' => implode('|', $rendered['warnings']),
        ]);
    }
}
