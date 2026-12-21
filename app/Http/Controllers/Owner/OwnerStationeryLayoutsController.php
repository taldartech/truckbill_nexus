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
use App\Models\PrintStationeryLayoutAssignment;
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
        $filters = [
            'q' => trim($request->string('q')->toString()),
            'branch_id' => trim($request->string('branch_id')->toString()),
            'document_type' => trim($request->string('document_type')->toString()),
            'status' => trim($request->string('status')->toString()),
        ];

        if ($company === null) {
            return Inertia::render('owner/stationery-layouts/index', [
                'company' => null,
                'companyOptions' => $this->panel->ownedCompanyFilterOptions($user),
                'branchOptions' => [],
                'layouts' => [],
                'calibrations' => [],
                'filters' => $filters,
                'sampleLayoutJson' => null,
                'links' => $this->links(null),
                'canManage' => false,
            ]);
        }

        $this->authorizeOwnerPanel($request, $company, $this->access);

        $assignments = PrintStationeryLayoutAssignment::query()
            ->where('company_id', $company->id)
            ->where('is_default', true)
            ->with('branch:id,name')
            ->get()
            ->groupBy('print_stationery_layout_id');

        $layouts = $this->layouts->listForCompany(
            $company,
            $filters['document_type'] !== '' ? $filters['document_type'] : null,
        )->filter(function (PrintStationeryLayout $layout) use ($filters, $assignments): bool {
            if ($filters['q'] !== '' && ! str_contains(mb_strtolower($layout->name), mb_strtolower($filters['q']))) {
                return false;
            }
            if ($filters['status'] === 'active' && ! $layout->is_active) {
                return false;
            }
            if ($filters['status'] === 'inactive' && $layout->is_active) {
                return false;
            }
            if ($filters['branch_id'] !== '') {
                $layoutAssignments = $assignments->get($layout->id);
                if ($layoutAssignments === null) {
                    return false;
                }
                $matches = $layoutAssignments->contains(
                    fn (PrintStationeryLayoutAssignment $row): bool => $row->branch_id === $filters['branch_id'],
                );
                if (! $matches) {
                    return false;
                }
            }

            return true;
        })->values();

        return Inertia::render('owner/stationery-layouts/index', [
            'company' => $this->companyPayload($company),
            'companyOptions' => $this->panel->ownedCompanyFilterOptions($user),
            'branchOptions' => $this->branchOptions($company),
            'layouts' => $layouts->map(function (PrintStationeryLayout $layout) use ($company, $assignments): array {
                $layoutAssignments = $assignments->get($layout->id);
                $branchNames = $layoutAssignments
                    ? $layoutAssignments->map(
                        fn (PrintStationeryLayoutAssignment $row): string => $row->branch !== null
                            ? $row->branch->name
                            : 'Company default',
                    )->values()->all()
                    : [];
                $isDefault = $layoutAssignments !== null && $layoutAssignments->isNotEmpty();

                return [
                    ...$this->presentLayout($layout),
                    'applicable_branches' => $branchNames === [] ? ['—'] : $branchNames,
                    'is_default' => $isDefault,
                    'urls' => [
                        'edit' => route('owner.stationery-layouts.edit', [$company, $layout], absolute: false),
                        'duplicate' => route('owner.stationery-layouts.duplicate', [$company, $layout], absolute: false),
                        'archive' => route('owner.stationery-layouts.archive', [$company, $layout], absolute: false),
                        'assign_default' => route('owner.stationery-layouts.assign-default', [$company, $layout], absolute: false),
                        'export' => route('owner.stationery-layouts.export', [$company, $layout], absolute: false),
                        'test_print' => route('owner.stationery-layouts.test-print', [$company, $layout], absolute: false),
                        'update' => route('owner.stationery-layouts.update', [$company, $layout], absolute: false),
                    ],
                ];
            })->all(),
            'calibrations' => PrintCalibrationProfile::query()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->orderBy('name')
                ->get()
                ->map(fn (PrintCalibrationProfile $profile): array => $this->presentCalibration($profile))
                ->values()
                ->all(),
            'filters' => $filters,
            'sampleLayoutJson' => $this->layouts->samplePartloadBiltyLayoutJson(),
            'links' => $this->links($company),
            'canManage' => $company->isActive(),
        ]);
    }

    public function create(Request $request, Company $company): Response
    {
        $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);

        return Inertia::render('owner/stationery-layouts/designer', [
            'mode' => 'create',
            'company' => $this->companyPayload($company),
            'layout' => null,
            'fieldCatalog' => $this->fields->fieldsFor(PrintDocumentType::PartloadBilty->value),
            'sampleValues' => app(StationeryPartloadBiltyValueMapper::class)->sample(),
            'branchOptions' => $this->branchOptions($company),
            'links' => $this->links($company),
            'canManage' => $company->isActive(),
            'sampleLayoutJson' => $this->layouts->samplePartloadBiltyLayoutJson(),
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
            'sampleLayoutJson' => null,
        ]);
    }

    public function store(Request $request, Company $company): RedirectResponse
    {
        ['user' => $user] = $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);
        $validated = $this->validatedLayoutPayload($request);

        if (! isset($validated['layout_json']) || ! is_array($validated['layout_json'])) {
            $width = (float) ($validated['paper_width_mm'] ?? 210);
            $height = (float) ($validated['paper_height_mm'] ?? 297);
            $copies = max(1, min(4, (int) ($request->input('copies_per_sheet') ?? 1)));
            $useSample = $request->boolean('use_sample');
            $validated['layout_json'] = $useSample
                ? $this->layouts->samplePartloadBiltyLayoutJson()
                : $this->blankLayoutJson($width, $height, $copies, (string) ($validated['paper_size'] ?? 'custom'));
        }

        try {
            $layout = $this->layouts->create($user, $company, $validated);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['layout' => $e->getMessage()]);
        }

        $branchId = $request->input('branch_id');
        if (is_string($branchId) && $branchId !== '') {
            $branch = Branch::query()->where('company_id', $company->id)->whereKey($branchId)->first();
            if ($branch !== null) {
                $this->layouts->assignDefault($user, $company, $layout, $branch);
            }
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
        $this->layouts->archive($user, $layout, $remark !== '' ? $remark : 'Archived from stationery register');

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

    public function export(Request $request, Company $company, PrintStationeryLayout $layout): HttpResponse
    {
        $this->authorizeOwnerPanel($request, $company, $this->access);
        $this->assertLayoutCompany($company, $layout);
        $payload = $this->layouts->export($layout);

        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            abort(500, 'Unable to encode stationery layout export.');
        }

        return response($json, 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => 'attachment; filename="stationery-layout-'.$layout->id.'.json"',
        ]);
    }

    public function import(Request $request, Company $company): RedirectResponse
    {
        ['user' => $user] = $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);

        if ($request->hasFile('import_file')) {
            $request->validate([
                'import_file' => ['required', 'file', 'max:2048', 'mimes:json,txt'],
            ]);
            $raw = file_get_contents($request->file('import_file')->getRealPath() ?: '');
            $export = json_decode($raw !== false ? $raw : '', true);
            if (! is_array($export)) {
                throw ValidationException::withMessages(['import_file' => 'Invalid layout JSON file.']);
            }
        } else {
            $validated = $request->validate([
                'export' => ['required', 'array'],
            ]);
            $export = $validated['export'];
        }

        $layout = $this->layouts->import($user, $company, $export);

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

    public function clearBackground(Request $request, Company $company, PrintStationeryLayout $layout): RedirectResponse
    {
        ['user' => $user] = $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);
        $this->assertLayoutCompany($company, $layout);
        $this->layouts->update($user, $layout, [
            'reference_background_file_id' => null,
            'layout_json' => $layout->layout_json,
        ]);

        return back()->with('success', 'Reference background removed.');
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

    public function destroyCalibration(Request $request, Company $company, PrintCalibrationProfile $calibration): RedirectResponse
    {
        $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);
        if ($calibration->company_id !== $company->id) {
            abort(404);
        }
        $calibration->delete();

        return back()->with('success', 'Calibration profile deleted.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedLayoutPayload(Request $request, bool $forUpdate = false): array
    {
        // Do not add nested layout_json.* rules here: Laravel's validated() would
        // strip every other key (fields, copies, print_offset, …). Domain
        // StationeryLayoutValidator owns full layout_json shape checks.
        $validated = $request->validate([
            'name' => [$forUpdate ? 'sometimes' : 'required', 'string', 'max:160'],
            'document_type' => [$forUpdate ? 'sometimes' : 'required', Rule::in([PrintDocumentType::PartloadBilty->value])],
            'paper_size' => ['nullable', 'string', 'max:32'],
            'paper_width_mm' => ['nullable', 'numeric', 'min:50', 'max:600'],
            'paper_height_mm' => ['nullable', 'numeric', 'min:50', 'max:600'],
            'is_active' => ['nullable', 'boolean'],
            'reference_background_file_id' => ['nullable', 'uuid'],
            'layout_json' => [$forUpdate ? 'sometimes' : 'nullable', 'array'],
            'use_sample' => ['nullable', 'boolean'],
            'copies_per_sheet' => ['nullable', 'integer', 'min:1', 'max:4'],
            'branch_id' => ['nullable', 'uuid'],
        ]);

        if (array_key_exists('layout_json', $validated) && is_array($validated['layout_json'])) {
            $layoutJson = $request->input('layout_json');
            if (! is_array($layoutJson)) {
                throw ValidationException::withMessages([
                    'layout_json' => 'Layout JSON must be an object.',
                ]);
            }
            if ((int) ($layoutJson['schema_version'] ?? 0) !== 1) {
                throw ValidationException::withMessages([
                    'layout_json.schema_version' => 'Unsupported layout schema version.',
                ]);
            }
            $validated['layout_json'] = $layoutJson;
        }

        return $validated;
    }

    /**
     * @return array<string, mixed>
     */
    private function blankLayoutJson(float $widthMm, float $heightMm, int $copies, string $paperSize): array
    {
        $copyHeight = $heightMm / $copies;
        $copyRows = [];
        for ($i = 0; $i < $copies; $i++) {
            $copyRows[] = [
                'key' => 'copy_'.($i + 1),
                'name' => 'Copy '.($i + 1),
                'offset_x_mm' => 0,
                'offset_y_mm' => round($i * $copyHeight, 3),
                'width_mm' => $widthMm,
                'height_mm' => round($copyHeight, 3),
            ];
        }

        return [
            'schema_version' => 1,
            'paper' => [
                'size' => $paperSize !== '' ? $paperSize : 'custom',
                'width_mm' => $widthMm,
                'height_mm' => $heightMm,
                'orientation' => $widthMm >= $heightMm ? 'landscape' : 'portrait',
            ],
            'copies' => $copyRows,
            'fields' => [],
            'regions' => [],
            'reference' => ['opacity' => 0.35, 'rotation_deg' => 0, 'crop' => null],
        ];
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
            'document_type_label' => match ($layout->document_type) {
                PrintDocumentType::PartloadBilty->value => 'Partload Bilty',
                default => $layout->document_type,
            },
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
        $options = [];
        $branches = Branch::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name']);

        foreach ($branches as $branch) {
            $options[] = ['id' => $branch->id, 'name' => $branch->name];
        }

        return $options;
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
            'import' => $company ? route('owner.stationery-layouts.import', $company) : '',
            'calibration_store' => $company ? route('owner.stationery-layouts.calibration.store', $company) : '',
            'calibration_destroy' => $company ? route('owner.stationery-layouts.calibration.destroy', [$company, 'CALIBRATION_ID']) : '',
            'update' => $company && $layout ? route('owner.stationery-layouts.update', [$company, $layout]) : '',
            'duplicate' => $company && $layout ? route('owner.stationery-layouts.duplicate', [$company, $layout]) : '',
            'archive' => $company && $layout ? route('owner.stationery-layouts.archive', [$company, $layout]) : '',
            'assign_default' => $company && $layout ? route('owner.stationery-layouts.assign-default', [$company, $layout]) : '',
            'export' => $company && $layout ? route('owner.stationery-layouts.export', [$company, $layout]) : '',
            'upload_background' => $company && $layout ? route('owner.stationery-layouts.upload-background', [$company, $layout]) : '',
            'clear_background' => $company && $layout ? route('owner.stationery-layouts.clear-background', [$company, $layout]) : '',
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
