<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch\Accounting;

use App\Domains\Accounting\Enums\AccountingVoucherType;
use App\Domains\Accounting\Tally\TallyExportService;
use App\Domains\Accounting\Tally\TallyPrimeTemplates;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Branch\Accounting\Concerns\AuthorizesAccountingPanel;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\TallyExportBatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class TallyExportController extends Controller
{
    use AuthorizesAccountingPanel;
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly TallyExportService $tallyExport,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeAccounting($actor, $company, $branch, $this->authorizer, PermissionCodes::BRANCH_ACCOUNTING_TALLY_EXPORT);

        $settings = $this->tallyExport->settingsFor($company);
        $batches = TallyExportBatch::query()
            ->where('company_id', $company->id)
            ->orderByDesc('created_at')
            ->limit(25)
            ->get()
            ->map(fn (TallyExportBatch $batch): array => [
                'id' => $batch->id,
                'export_reference' => $batch->export_reference,
                'from_date' => $batch->from_date?->toDateString(),
                'to_date' => $batch->to_date?->toDateString(),
                'export_mode' => $batch->export_mode,
                'voucher_count' => count($batch->voucher_identities),
                'exported_at' => $batch->created_at?->toIso8601String(),
                'import_confirmed_at' => $batch->import_confirmed_at?->toIso8601String(),
                'download_url' => route('branch.accounting.tally.batches.download', $batch, absolute: false),
            ])
            ->values()
            ->all();

        return Inertia::render('accounting/tally-export/index', [
            'settings' => [
                'target_tally_version' => $settings->target_tally_version,
                'tally_company_name' => $settings->tally_company_name,
                'include_opening_balances' => $settings->include_opening_balances,
            ],
            'minimum_tally_version' => TallyPrimeTemplates::MINIMUM_TALLYPRIME_VERSION,
            'voucher_type_options' => collect(AccountingVoucherType::cases())
                ->reject(fn (AccountingVoucherType $type): bool => $type === AccountingVoucherType::Opening)
                ->map(fn (AccountingVoucherType $type): array => [
                    'value' => $type->value,
                    'label' => $type->label(),
                ])->values()->all(),
            'export_modes' => TallyExportService::MODES,
            'transaction_scopes' => TallyExportService::TRANSACTION_SCOPES,
            'history' => $batches,
            'urls' => [
                'preview' => route('branch.accounting.tally.preview', absolute: false),
                'generate' => route('branch.accounting.tally.export', absolute: false),
                'workspace' => route('branch.accounting.workspace', absolute: false),
            ],
        ]);
    }

    public function preview(Request $request, Company $company, Branch $branch): JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeAccounting($actor, $company, $branch, $this->authorizer, PermissionCodes::BRANCH_ACCOUNTING_TALLY_EXPORT);

        $validated = $this->validateFilters($request);

        return response()->json($this->tallyExport->buildPreview($company, $branch, $validated));
    }

    public function export(Request $request, Company $company, Branch $branch): HttpResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeAccounting($actor, $company, $branch, $this->authorizer, PermissionCodes::BRANCH_ACCOUNTING_TALLY_EXPORT);

        $validated = $this->validateFilters($request);
        $validated['target'] = $validated['target'] ?? 'package';
        $record = filter_var($request->input('record', '1'), FILTER_VALIDATE_BOOL);

        $result = $this->tallyExport->generateDownload($company, $branch, $actor, $validated, $record);

        return response($result['binary'], 200, [
            'Content-Type' => $result['mime'],
            'Content-Disposition' => 'attachment; filename="'.$result['filename'].'"',
        ]);
    }

    public function generate(Request $request, Company $company, Branch $branch): HttpResponse
    {
        $request->merge(['target' => 'package']);

        return $this->export($request, $company, $branch);
    }

    public function downloadBatch(Request $request, Company $company, Branch $branch, TallyExportBatch $tallyExportBatch): HttpResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeAccounting($actor, $company, $branch, $this->authorizer, PermissionCodes::BRANCH_ACCOUNTING_TALLY_EXPORT);

        if ($tallyExportBatch->company_id !== $company->id) {
            abort(404);
        }

        $binary = $this->tallyExport->batchBinary($tallyExportBatch);
        if ($binary === null) {
            abort(404, 'Export file is no longer available.');
        }

        $filename = $tallyExportBatch->export_reference.'.zip';

        return response($binary, 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function confirmImport(Request $request, Company $company, Branch $branch, TallyExportBatch $tallyExportBatch): JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeAccounting($actor, $company, $branch, $this->authorizer, PermissionCodes::BRANCH_ACCOUNTING_TALLY_EXPORT);

        if ($tallyExportBatch->company_id !== $company->id) {
            abort(404);
        }

        $tallyExportBatch->import_confirmed_at = Carbon::now();
        $tallyExportBatch->import_confirmed_by_user_id = (int) $actor->id;
        $identities = $tallyExportBatch->voucher_identities;
        foreach ($identities as $index => $identity) {
            if (is_array($identity)) {
                $identities[$index]['imported_at'] = now()->toIso8601String();
            }
        }
        $tallyExportBatch->voucher_identities = $identities;
        $tallyExportBatch->save();

        return response()->json(['status' => 'ok']);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateFilters(Request $request): array
    {
        return $request->validate([
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
            'financial_year_id' => ['nullable', 'uuid'],
            'scope' => ['nullable', Rule::in(['branch', 'company'])],
            'branch_scope' => ['nullable', Rule::in(['branch', 'company'])],
            'export_mode' => ['nullable', Rule::in(TallyExportService::MODES)],
            'transaction_scope' => ['nullable', Rule::in(TallyExportService::TRANSACTION_SCOPES)],
            'voucher_type' => ['nullable', Rule::enum(AccountingVoucherType::class)],
            'voucher_types' => ['nullable', 'array'],
            'voucher_types.*' => [Rule::enum(AccountingVoucherType::class)],
            'ledger_id' => ['nullable', 'uuid'],
            'target' => ['nullable', Rule::in(TallyExportService::TARGETS)],
            'include_opening_balances' => ['nullable', 'boolean'],
        ]);
    }
}
