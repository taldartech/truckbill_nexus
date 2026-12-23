<?php

namespace App\Http\Controllers\Owner;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Numbering\DocumentNumberCatalog;
use App\Domains\Numbering\DocumentNumberConfigurationService;
use App\Domains\Numbering\Enums\DocumentNumberResetFrequency;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\Numbering\Exceptions\DocumentNumberValidationException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Owner\Concerns\AuthorizesOwnerPanel;
use App\Http\Requests\Owner\UpdateDocumentNumberConfigurationRequest;
use App\Models\Branch;
use App\Models\Company;
use App\Models\DocumentNumberConfigurationChange;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class OwnerDocumentNumberConfigurationController extends Controller
{
    use AuthorizesOwnerPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly DocumentNumberConfigurationService $configurations,
    ) {}

    public function show(Request $request, Company $company): Response
    {
        ['user' => $user, 'scope' => $scope] = $this->authorizeOwnerPanel($request, $company, $this->access);
        unset($user);

        $documentType = DocumentNumberType::tryFrom((string) $request->query('document_type', DocumentNumberType::LorryReceipt->value))
            ?? DocumentNumberType::LorryReceipt;
        if (! DocumentNumberCatalog::isConfigurable($documentType)) {
            $documentType = DocumentNumberType::LorryReceipt;
        }

        $branchId = filled($request->query('branch_id')) ? (string) $request->query('branch_id') : null;
        $branches = Branch::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->orderByDesc('is_head_office')
            ->orderBy('name')
            ->get(['id', 'name', 'is_head_office']);

        if ($branchId !== null && ! $branches->contains('id', $branchId)) {
            $branchId = null;
        }

        $format = $this->configurations->resolvedFormat($company->id, $documentType, $branchId);
        $saved = $this->configurations->findConfiguration($company->id, $documentType, $branchId);
        $previewBranchId = $branchId ?? $branches->first()?->id;
        $nextNumber = $this->configurations->currentNextValue(
            $company,
            $documentType,
            $format['numbering_scope'],
            $format['numbering_scope'] === DocumentNumberScopeType::Branch ? $previewBranchId : null,
            $format['reset_frequency'],
        );

        $history = DocumentNumberConfigurationChange::query()
            ->where('company_id', $company->id)
            ->where('document_type', $documentType->value)
            ->orderByDesc('changed_at')
            ->limit(20)
            ->get()
            ->map(fn (DocumentNumberConfigurationChange $change): array => [
                'id' => $change->id,
                'remark' => $change->remark,
                'changed_at' => $change->changed_at?->toIso8601String(),
                'previous_next_value' => $change->previous_next_value,
                'new_next_value' => $change->new_next_value,
                'branch_id' => $change->branch_id,
            ])
            ->values()
            ->all();

        return Inertia::render('owner/document-number-configuration', [
            'company' => ['id' => $company->id, 'name' => $company->name],
            'documentTypes' => array_map(
                fn (array $entry): array => [
                    'value' => $entry['type']->value,
                    'label' => $entry['label'],
                    'supports_branch_scope' => $entry['supports_branch_scope'],
                ],
                DocumentNumberCatalog::configurableTypes(),
            ),
            'branches' => $branches->map(fn (Branch $branch): array => [
                'id' => $branch->id,
                'name' => $branch->name,
            ])->values()->all(),
            'selected' => [
                'document_type' => $documentType->value,
                'branch_id' => $branchId,
                'configured' => $saved !== null,
                'using_company_default' => $branchId !== null && ($saved === null || $saved->branch_id === null),
                'numbering_scope' => $format['numbering_scope']->value,
                'prefix' => $format['configured'] ? ($format['prefix'] ?? '') : ($format['default_prefix'] ?? ''),
                'suffix' => $format['suffix'] ?? '',
                'starting_number' => $format['starting_number'],
                'number_of_digits' => $format['configured'] ? $format['number_of_digits'] : $format['default_digits'],
                'next_number' => $nextNumber,
                'reset_frequency' => $format['reset_frequency']->value,
                'include_financial_year' => $format['include_financial_year'],
                'include_branch_code' => $format['include_branch_code'],
                'supports_branch_scope' => $format['supports_branch_scope'],
                'preview' => $this->configurations->preview($company, $documentType, $previewBranchId),
            ],
            'history' => $history,
            'canEdit' => $scope === CompanyAccessService::OWNER_PANEL_FULL,
            'urls' => [
                'show' => route('owner.companies.document-number-configuration', ['company' => $company], absolute: false),
                'update' => route('owner.companies.document-number-configuration.update', ['company' => $company], absolute: false),
                'settings' => route('owner.companies.settings', ['company' => $company], absolute: false),
            ],
            'resetFrequencies' => [
                ['value' => DocumentNumberResetFrequency::Never->value, 'label' => 'Never'],
                ['value' => DocumentNumberResetFrequency::FinancialYear->value, 'label' => 'Financial Year'],
            ],
        ]);
    }

    public function update(UpdateDocumentNumberConfigurationRequest $request, Company $company): RedirectResponse
    {
        ['user' => $user] = $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);

        $validated = $request->validated();
        $type = DocumentNumberType::from($validated['document_type']);

        try {
            $this->configurations->save($company, $user, $type, [
                'numbering_scope' => $validated['numbering_scope'],
                'prefix' => $validated['prefix'] ?? null,
                'suffix' => $validated['suffix'] ?? null,
                'starting_number' => (int) $validated['starting_number'],
                'number_of_digits' => (int) $validated['number_of_digits'],
                'next_number' => (int) $validated['next_number'],
                'reset_frequency' => $validated['reset_frequency'],
                'include_financial_year' => (bool) $validated['include_financial_year'],
                'include_branch_code' => (bool) $validated['include_branch_code'],
                'remark' => $validated['remark'],
                'branch_id' => $validated['branch_id'] ?? null,
            ]);
        } catch (DocumentNumberValidationException $e) {
            throw ValidationException::withMessages([
                'remark' => $e->getMessage(),
            ]);
        }

        return redirect()
            ->route('owner.companies.document-number-configuration', [
                'company' => $company,
                'document_type' => $type->value,
                'branch_id' => $validated['branch_id'] ?? null,
            ])
            ->with('success', 'Document number configuration saved.');
    }
}
