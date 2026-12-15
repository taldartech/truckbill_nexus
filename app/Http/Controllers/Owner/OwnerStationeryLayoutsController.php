<?php

declare(strict_types=1);

namespace App\Http\Controllers\Owner;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\OwnerGlobalPanelService;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\Stationery\StationeryFieldRegistry;
use App\Domains\Print\Stationery\StationeryLayoutService;
use App\Domains\Print\Stationery\StationeryPartloadBiltyValueMapper;
use App\Domains\Print\Stationery\StationeryPrintService;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Owner\Concerns\AuthorizesOwnerPanel;
use App\Models\Branch;
use App\Models\Company;
use App\Models\PrintCalibrationProfile;
use App\Models\PrintStationeryLayout;
use App\Support\Files\PrivateFileService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

final class OwnerStationeryLayoutsController extends Controller
{
    use AuthorizesOwnerPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly OwnerGlobalPanelService $panel,
        private readonly StationeryLayoutService $layouts,
        private readonly StationeryPrintService $prints,
        private readonly StationeryFieldRegistry $fields,
        private readonly PrivateFileService $files,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->authorizeOwnerIdentity($request);
        $this->panel->assertOwnsAtLeastOneCompany($user);

        $company = $this->resolveOwnedCompany($request, (string) $user->id);
        if ($company === null) {
            return Inertia::render('owner/stationery-layouts/index', [
                'company' => null,
                'companyOptions' => $this->panel->ownedCompanyFilterOptions($user),
                'layouts' => [],
                'calibrations' => [],
                'links' => $this->links(null),
                'canManage' => false,
            ]);
        }

        $this->authorizeOwnerPanel($request, $company, $this->access);

        return Inertia::render('owner/stationery-layouts/index', [
            'company' => $this->companyPayload($company),
            'companyOptions' => $this->panel->ownedCompanyFilterOptions($user),
            'layouts' => $this->layouts->listForCompany($company)->map(fn (PrintStationeryLayout $layout): array => $this->presentLayout($layout))->values()->all(),
            'calibrations' => PrintCalibrationProfile::query()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->orderBy('name')
                ->get()
                ->map(fn (PrintCalibrationProfile $profile): array => $this->presentCalibration($profile))
                ->values()
                ->all(),
            'links' => $this->links($company),
            'canManage' => $company->isActive(),
        ]);
    }

    public function create(Request $request, Company $company): Response
    {
        ['user' => $user] = $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);

        return Inertia::render('owner/stationery-layouts/designer', [
            'mode' => 'create',
            'company' => $this->companyPayload($company),
            'layout' => null,
            'fieldCatalog' => $this->fields->fieldsFor(PrintDocumentType::PartloadBilty->value),
            'sampleValues' => app(StationeryPartloadBiltyValueMapper::class)->sample(),
            'branchOptions' => $this->branchOptions($company),
            'links' => $this->links($company),
            'canManage' => $company->isActive(),
            'provisionalTirupatiLayout' => $this->layouts->tirupatiProvisionalLayoutJson(),
        ]);
    }

    public function edit(Request $request, Company $company, PrintStationeryLayout $layout): Response
    {
        $this->authorizeOwnerPanel($request, $company, $this->access);
        $this->assertLayoutCompany($company, $layout);

        return Inertia::render('owner/stationery-layouts/designer', [
            'mode' => 'edit',
            'company' => $this->companyPayload($company),
            'layout' => $this->presentLayout($layout, detailed: true),
            'fieldCatalog' => $this->fields->fieldsFor($layout->document_type),
            'sampleValues' => app(StationeryPartloadBiltyValueMapper::class)->sample(),
            'branchOptions' => $this->branchOptions($company),
            'links' => $this->links($company, $layout),
            'canManage' => $company->isActive(),
            'provisionalTirupatiLayout' => null,
        ]);
    }

    public function store(Request $request, Company $company): RedirectResponse
    {
        ['user' => $user] = $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);
        $validated = $this->validatedLayoutPayload($request);

        try {
            $layout = $this->layouts->create($user, $company, $validated);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['layout' => $e->getMessage()]);
        }

        return redirect()
            ->route('owner.stationery-layouts.edit', [$company, $layout])
            ->with('success', 'Stationery layout created.');
    }

    public function update(Request $request, Company $company, PrintStationeryLayout $layout): RedirectResponse
    {
        ['user' => $user] = $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);
        $this->assertLayoutCompany($company, $layout);
        $validated = $this->validatedLayoutPayload($request, forUpdate: true);

        try {
            $this->layouts->update($user, $layout, $validated);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['layout' => $e->getMessage()]);
        }

        return redirect()
            ->route('owner.stationery-layouts.edit', [$company, $layout])
            ->with('success', 'Stationery layout saved.');
    }

    public function duplicate(Request $request, Company $company, PrintStationeryLayout $layout): RedirectResponse
    {
        ['user' => $user] = $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);
        $this->assertLayoutCompany($company, $layout);
        $copy = $this->layouts->duplicate($user, $layout, $request->string('name')->toString() ?: null);

        return redirect()
            ->route('owner.stationery-layouts.edit', [$company, $copy])
            ->with('success', 'Stationery layout duplicated.');
    }

    public function archive(Request $request, Company $company, PrintStationeryLayout $layout): RedirectResponse
    {
        ['user' => $user] = $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);
        $this->assertLayoutCompany($company, $layout);
        $remark = trim($request->string('delete_remark')->toString());
        $this->layouts->archive($user, $layout, $remark);

        return redirect()
            ->route('owner.stationery-layouts.index', ['company' => $company->id])
            ->with('success', 'Stationery layout archived.');
    }

    public function assignDefault(Request $request, Company $company, PrintStationeryLayout $layout): RedirectResponse
    {
        ['user' => $user] = $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);
        $this->assertLayoutCompany($company, $layout);
        $branchId = $request->input('branch_id');
        $branch = null;
        if (is_string($branchId) && $branchId !== '') {
            $branch = Branch::query()->where('company_id', $company->id)->whereKey($branchId)->first();
            if ($branch === null) {
                throw ValidationException::withMessages(['branch_id' => 'Invalid branch.']);
            }
        }
        $this->layouts->assignDefault($user, $company, $layout, $branch);

        return back()->with('success', 'Default stationery layout assigned.');
    }

    public function seedTirupati(Request $request, Company $company): RedirectResponse
    {
        ['user' => $user] = $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);
        $layout = $this->prints->ensureProvisionalTirupati($user, $company);

        return redirect()
            ->route('owner.stationery-layouts.edit', [$company, $layout])
            ->with('success', 'Provisional Tirupati Road Lines template ready. Measure stationery and calibrate before production.');
    }

    public function export(Request $request, Company $company, PrintStationeryLayout $layout): HttpResponse
    {
        $this->authorizeOwnerPanel($request, $company, $this->access);
        $this->assertLayoutCompany($company, $layout);
        $payload = $this->layouts->export($layout);

        return response(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => 'attachment; filename="stationery-layout-'.$layout->id.'.json"',
        ]);
    }

    public function import(Request $request, Company $company): RedirectResponse
    {
        ['user' => $user] = $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);
        $validated = $request->validate([
            'export' => ['required', 'array'],
        ]);

        $layout = $this->layouts->import($user, $company, $validated['export']);

        return redirect()
            ->route('owner.stationery-layouts.edit', [$company, $layout])
            ->with('success', 'Stationery layout imported.');
    }

    public function uploadBackground(Request $request, Company $company, PrintStationeryLayout $layout): RedirectResponse
    {
        ['user' => $user] = $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);
        $this->assertLayoutCompany($company, $layout);
        $request->validate([
            'background' => ['required', 'file', 'max:10240', 'mimes:jpg,jpeg,png,webp,pdf'],
        ]);

        $stored = $this->files->store($request->file('background'));
        $this->layouts->update($user, $layout, [
            'reference_background_file_id' => $stored->id,
            'layout_json' => $layout->layout_json,
        ]);

        return back()->with('success', 'Reference background uploaded (design/preview only).');
    }

    public function testPrint(Request $request, Company $company, PrintStationeryLayout $layout): HttpResponse
    {
        $this->authorizeOwnerPanel($request, $company, $this->access);
        $this->assertLayoutCompany($company, $layout);

        $calibration = null;
        $calibrationId = $request->query('calibration');
        if (is_string($calibrationId) && $calibrationId !== '') {
            $calibration = PrintCalibrationProfile::query()
                ->where('company_id', $company->id)
                ->whereKey($calibrationId)
                ->first();
        }

        $result = $this->prints->renderTestPrint(
            $layout,
            $calibration,
            includeCalibrationMarks: $request->boolean('marks', true),
        );

        return response($result['pdf'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$result['filename'].'"',
            'X-Stationery-Warnings' => implode('|', $result['warnings']),
        ]);
    }

    public function storeCalibration(Request $request, Company $company): RedirectResponse
    {
        ['user' => $user] = $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);
        $validated = $request->validate([
            'id' => ['nullable', 'uuid'],
            'name' => ['required', 'string', 'max:120'],
            'printer_label' => ['nullable', 'string', 'max:160'],
            'offset_x_mm' => ['nullable', 'numeric', 'between:-50,50'],
            'offset_y_mm' => ['nullable', 'numeric', 'between:-50,50'],
            'scale_x' => ['nullable', 'numeric', 'between:0.5,1.5'],
            'scale_y' => ['nullable', 'numeric', 'between:0.5,1.5'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $existing = null;
        if (! empty($validated['id'])) {
            $existing = PrintCalibrationProfile::query()
                ->where('company_id', $company->id)
                ->whereKey($validated['id'])
                ->first();
        }

        $this->layouts->saveCalibration($user, $company, $validated, $existing);

        return back()->with('success', 'Calibration profile saved.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedLayoutPayload(Request $request, bool $forUpdate = false): array
    {
        return $request->validate([
            'name' => [$forUpdate ? 'sometimes' : 'required', 'string', 'max:160'],
            'document_type' => [$forUpdate ? 'sometimes' : 'required', Rule::in([PrintDocumentType::PartloadBilty->value])],
            'paper_size' => ['nullable', 'string', 'max:32'],
            'paper_width_mm' => ['nullable', 'numeric', 'min:50', 'max:600'],
            'paper_height_mm' => ['nullable', 'numeric', 'min:50', 'max:600'],
            'is_active' => ['nullable', 'boolean'],
            'reference_background_file_id' => ['nullable', 'uuid'],
            'layout_json' => ['required', 'array'],
            'layout_json.schema_version' => ['required', 'integer', 'in:1'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentLayout(PrintStationeryLayout $layout, bool $detailed = false): array
    {
        $payload = [
            'id' => $layout->id,
            'name' => $layout->name,
            'document_type' => $layout->document_type,
            'printing_mode' => $layout->printing_mode,
            'paper_size' => $layout->paper_size,
            'paper_width_mm' => (float) $layout->paper_width_mm,
            'paper_height_mm' => (float) $layout->paper_height_mm,
            'orientation' => $layout->orientation,
            'copies_per_sheet' => $layout->copies_per_sheet,
            'is_active' => $layout->is_active,
            'provisional' => (bool) (($layout->layout_json['provisional'] ?? false)),
            'reference_background_file_id' => $layout->reference_background_file_id,
            'updated_at' => $layout->updated_at?->toIso8601String(),
        ];

        if ($detailed) {
            $payload['layout_json'] = $layout->layout_json;
            $payload['reference_opacity'] = (float) $layout->reference_opacity;
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentCalibration(PrintCalibrationProfile $profile): array
    {
        return [
            'id' => $profile->id,
            'name' => $profile->name,
            'printer_label' => $profile->printer_label,
            'offset_x_mm' => (float) $profile->offset_x_mm,
            'offset_y_mm' => (float) $profile->offset_y_mm,
            'scale_x' => (float) $profile->scale_x,
            'scale_y' => (float) $profile->scale_y,
            'is_active' => $profile->is_active,
        ];
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    private function branchOptions(Company $company): array
    {
        return Branch::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Branch $branch): array => ['id' => $branch->id, 'name' => $branch->name])
            ->values()
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private function links(?Company $company, ?PrintStationeryLayout $layout = null): array
    {
        return [
            'index' => route('owner.stationery-layouts.index', array_filter(['company' => $company?->id])),
            'create' => $company ? route('owner.stationery-layouts.create', $company) : '',
            'store' => $company ? route('owner.stationery-layouts.store', $company) : '',
            'seed_tirupati' => $company ? route('owner.stationery-layouts.seed-tirupati', $company) : '',
            'import' => $company ? route('owner.stationery-layouts.import', $company) : '',
            'calibration_store' => $company ? route('owner.stationery-layouts.calibration.store', $company) : '',
            'update' => $company && $layout ? route('owner.stationery-layouts.update', [$company, $layout]) : '',
            'duplicate' => $company && $layout ? route('owner.stationery-layouts.duplicate', [$company, $layout]) : '',
            'archive' => $company && $layout ? route('owner.stationery-layouts.archive', [$company, $layout]) : '',
            'assign_default' => $company && $layout ? route('owner.stationery-layouts.assign-default', [$company, $layout]) : '',
            'export' => $company && $layout ? route('owner.stationery-layouts.export', [$company, $layout]) : '',
            'upload_background' => $company && $layout ? route('owner.stationery-layouts.upload-background', [$company, $layout]) : '',
            'test_print' => $company && $layout ? route('owner.stationery-layouts.test-print', [$company, $layout]) : '',
            'print_configuration' => route('owner.print-configuration.index', array_filter(['company' => $company?->id])),
        ];
    }

    private function resolveOwnedCompany(Request $request, int|string $ownerId): ?Company
    {
        $companyId = $request->query('company');
        if (! is_string($companyId) || $companyId === '') {
            return Company::query()
                ->where('owner_user_id', $ownerId)
                ->whereNull('deleted_at')
                ->orderBy('name')
                ->first();
        }

        return Company::query()
            ->where('owner_user_id', $ownerId)
            ->whereKey($companyId)
            ->whereNull('deleted_at')
            ->first();
    }

    private function assertLayoutCompany(Company $company, PrintStationeryLayout $layout): void
    {
        if ($layout->company_id !== $company->id || $layout->trashed()) {
            abort(404);
        }
    }
}
