<?php

declare(strict_types=1);

namespace App\Http\Controllers\Owner;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\OwnerGlobalPanelService;
use App\Domains\Print\CompanyInvoiceTermsService;
use App\Domains\Print\DocumentSamplePreviewService;
use App\Domains\Print\InvoicePrintTerms;
use App\Domains\Print\PrintTemplateConfigurationService;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Owner\Concerns\AuthorizesOwnerPanel;
use App\Http\Requests\Owner\UpdateInvoicePrintTermsRequest;
use App\Models\Branch;
use App\Models\Company;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class OwnerPrintTemplatesController extends Controller
{
    use AuthorizesOwnerPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly OwnerGlobalPanelService $panel,
        private readonly PrintTemplateConfigurationService $templates,
        private readonly DocumentSamplePreviewService $previewService,
        private readonly CompanyInvoiceTermsService $invoiceTerms,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->authorizeOwnerIdentity($request);
        $this->panel->assertOwnsAtLeastOneCompany($user);

        $companyId = $request->query('company');
        $companyId = is_string($companyId) && $companyId !== '' ? $companyId : null;

        $selectedCompany = null;
        if ($companyId !== null) {
            $selectedCompany = Company::query()
                ->where('owner_user_id', $user->id)
                ->whereKey($companyId)
                ->whereNull('deleted_at')
                ->first();

            if ($selectedCompany === null) {
                abort(404);
            }

            $this->authorizeOwnerPanel($request, $selectedCompany, $this->access);
        }

        $companyOptions = $this->panel->ownedCompanyFilterOptions($user);
        $branch = $selectedCompany !== null
            ? $this->branchForCompany($selectedCompany, $request->query('branch'))
            : null;

        $documents = $selectedCompany !== null
            ? $this->templates->presentCompanyConfiguration($selectedCompany, $branch)
            : $this->templates->presentAllCompaniesConfiguration($user);

        return Inertia::render('owner/print-templates/index', [
            'mode' => $selectedCompany !== null ? 'single' : 'all',
            'company' => $selectedCompany !== null ? $this->companyPayload($selectedCompany) : null,
            'branch' => $branch === null ? null : ['id' => $branch->id, 'name' => $branch->name],
            'branchOptions' => $selectedCompany !== null ? $this->branchOptions($selectedCompany) : [],
            'companyOptions' => $companyOptions,
            'documents' => $documents,
            'invoiceTerms' => $selectedCompany !== null ? $this->invoiceTerms->present($selectedCompany) : null,
            'links' => [
                'index' => route('owner.print-configuration.index'),
                'store' => route('owner.print-configuration.store'),
                'reset' => route('owner.print-configuration.reset'),
                'save_all' => route('owner.print-configuration.save-all'),
                'set_all_default' => route('owner.print-configuration.set-all-default'),
                'preview' => route('owner.print-configuration.preview'),
                'invoice_terms' => route('owner.print-configuration.invoice-terms'),
                'companies' => route('owner.companies.index'),
            ],
            'canManage' => $selectedCompany === null || $selectedCompany->isActive(),
        ]);
    }

    public function show(Request $request, Company $company): Response
    {
        ['user' => $user] = $this->authorizeOwnerPanel($request, $company, $this->access);
        $branch = $this->branchForCompany($company, $request->query('branch'));

        return Inertia::render('owner/print-templates/index', [
            'mode' => 'single',
            'company' => $this->companyPayload($company),
            'branch' => $branch === null ? null : ['id' => $branch->id, 'name' => $branch->name],
            'branchOptions' => $this->branchOptions($company),
            'companyOptions' => $this->panel->ownedCompanyFilterOptions($user),
            'documents' => $this->templates->presentCompanyConfiguration($company, $branch),
            'invoiceTerms' => $this->invoiceTerms->present($company),
            'links' => [
                'index' => route('owner.print-configuration.index', ['company' => $company->id]),
                'store' => route('owner.companies.print-templates.store', ['company' => $company]),
                'reset' => route('owner.companies.print-templates.reset', ['company' => $company]),
                'save_all' => route('owner.print-configuration.save-all'),
                'set_all_default' => route('owner.print-configuration.set-all-default'),
                'preview' => route('owner.print-configuration.preview'),
                'invoice_terms' => route('owner.print-configuration.invoice-terms'),
                'companies' => route('owner.companies.index'),
            ],
            'canManage' => $company->isActive(),
        ]);
    }

    public function storeGlobal(Request $request): RedirectResponse
    {
        $user = $this->authorizeOwnerIdentity($request);
        $this->panel->assertOwnsAtLeastOneCompany($user);

        $validated = $this->validateSavePayload($request, requireScopeField: true);

        $companyId = $validated['company'] ?? null;
        if (is_string($companyId) && $companyId !== '') {
            $company = Company::query()
                ->where('owner_user_id', $user->id)
                ->whereKey($companyId)
                ->whereNull('deleted_at')
                ->first();

            if ($company === null) {
                throw ValidationException::withMessages(['company' => 'Invalid company selection.']);
            }

            $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);

            $branch = $this->branchForCompany($company, $validated['branch_id'] ?? null);

            try {
                $this->templates->save(
                    owner: $user,
                    company: $company,
                    branch: $branch,
                    documentType: $validated['document_type'],
                    templateKey: $validated['template_key'],
                    paperSize: $validated['paper_size'] ?? null,
                    orientation: $validated['orientation'] ?? null,
                    copies: $validated['copies'] ?? null,
                    options: $validated['options'] ?? null,
                );
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(['template_key' => $e->getMessage()]);
            }

            return redirect()
                ->route('owner.print-configuration.index', array_filter([
                    'company' => $company->id,
                    'branch' => $branch?->id,
                ]))
                ->with('success', $branch === null
                    ? "Print configuration saved for {$company->name}."
                    : "Branch print override saved for {$branch->name}.");
        }

        try {
            if (filled($validated['branch_id'] ?? null)) {
                throw ValidationException::withMessages([
                    'branch_id' => 'Branch overrides are saved for one company at a time.',
                ]);
            }

            $result = $this->templates->saveForAllCompanies(
                owner: $user,
                documentType: $validated['document_type'],
                templateKey: $validated['template_key'],
                paperSize: $validated['paper_size'] ?? null,
                orientation: $validated['orientation'] ?? null,
                copies: $validated['copies'] ?? null,
                options: $validated['options'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['template_key' => $e->getMessage()]);
        }

        $msg = "Print configuration updated for {$result['updated_count']} applicable "
            .($result['updated_count'] === 1 ? 'company' : 'companies').'.';
        if ($result['skipped_count'] > 0) {
            $msg .= " ({$result['skipped_count']} skipped as document is not applicable.)";
        }

        return redirect()
            ->route('owner.print-configuration.index')
            ->with('success', $msg);
    }

    public function store(Request $request, Company $company): RedirectResponse
    {
        ['user' => $user] = $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);

        $validated = $this->validateSavePayload($request, requireScopeField: false);
        $branch = $this->branchForCompany($company, $validated['branch_id'] ?? null);

        try {
            $this->templates->save(
                owner: $user,
                company: $company,
                branch: $branch,
                documentType: $validated['document_type'],
                templateKey: $validated['template_key'],
                paperSize: $validated['paper_size'] ?? null,
                orientation: $validated['orientation'] ?? null,
                copies: $validated['copies'] ?? null,
                options: $validated['options'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['template_key' => $e->getMessage()]);
        }

        return redirect()
            ->route('owner.companies.print-templates', array_filter([
                'company' => $company,
                'branch' => $branch?->id,
            ]))
            ->with('success', $branch === null
                ? 'Print configuration saved.'
                : 'Branch print override saved.');
    }

    public function setAllDefault(Request $request): RedirectResponse
    {
        $user = $this->authorizeOwnerIdentity($request);
        $this->panel->assertOwnsAtLeastOneCompany($user);

        $validated = $request->validate([
            'company' => ['nullable', 'uuid'],
        ]);

        $companyId = $validated['company'] ?? null;
        if (is_string($companyId) && $companyId !== '') {
            $company = Company::query()
                ->where('owner_user_id', $user->id)
                ->whereKey($companyId)
                ->whereNull('deleted_at')
                ->first();

            if ($company === null) {
                throw ValidationException::withMessages(['company' => 'Invalid company selection.']);
            }

            $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);
            $this->templates->setAllDefaultsForCompany($user, $company);

            return redirect()
                ->route('owner.print-configuration.index', ['company' => $company->id])
                ->with('success', "All document print configurations set to System Default for {$company->name}.");
        }

        $count = $this->templates->setAllDefaultsForAllCompanies($user);

        return redirect()
            ->route('owner.print-configuration.index')
            ->with('success', "All document print configurations set to System Default for {$count} "
                .($count === 1 ? 'company' : 'companies').'.');
    }

    public function saveAll(Request $request): RedirectResponse
    {
        $user = $this->authorizeOwnerIdentity($request);
        $this->panel->assertOwnsAtLeastOneCompany($user);

        $validated = $request->validate([
            'company' => ['nullable', 'uuid'],
            'branch_id' => ['nullable', 'uuid'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.document_type' => ['required', 'string', 'max:64'],
            'items.*.template_key' => ['required', 'string', 'max:64'],
            'items.*.paper_size' => ['nullable', 'string', 'max:16'],
            'items.*.orientation' => ['nullable', 'string', 'max:16'],
            'items.*.copies' => ['nullable', 'array', 'min:1'],
            'items.*.copies.*.key' => ['required_with:items.*.copies', 'string', 'max:64'],
            'items.*.copies.*.enabled' => ['required_with:items.*.copies', 'boolean'],
            'items.*.copies.*.show_freight' => ['nullable', 'boolean'],
            'items.*.options' => ['nullable', 'array'],
            'items.*.options.show_invocation' => ['nullable', 'boolean'],
            'items.*.options.show_logo_watermark' => ['nullable', 'boolean'],
            'items.*.options.show_company_logo' => ['nullable', 'boolean'],
        ]);

        $companyId = $validated['company'] ?? null;
        if (is_string($companyId) && $companyId !== '') {
            $company = Company::query()
                ->where('owner_user_id', $user->id)
                ->whereKey($companyId)
                ->whereNull('deleted_at')
                ->first();

            if ($company === null) {
                throw ValidationException::withMessages(['company' => 'Invalid company selection.']);
            }

            $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);
            $branch = $this->branchForCompany($company, $validated['branch_id'] ?? null);

            try {
                $savedCount = $this->templates->saveAllForCompany($user, $company, $validated['items'], $branch);
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(['template_key' => $e->getMessage()]);
            }

            return redirect()
                ->route('owner.print-configuration.index', array_filter([
                    'company' => $company->id,
                    'branch' => $branch?->id,
                ]))
                ->with('success', "Saved {$savedCount} document configurations for {$company->name}.");
        }

        try {
            $result = $this->templates->saveAllForAllCompanies($user, $validated['items']);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['template_key' => $e->getMessage()]);
        }

        return redirect()
            ->route('owner.print-configuration.index')
            ->with('success', "Saved {$result['documents_count']} document configurations across {$result['updated_companies_count']} applicable "
                .($result['updated_companies_count'] === 1 ? 'company' : 'companies').'.');
    }

    public function preview(Request $request): HttpResponse
    {
        $user = $this->authorizeOwnerIdentity($request);
        $this->panel->assertOwnsAtLeastOneCompany($user);

        $validated = $request->validate([
            'company' => ['nullable', 'uuid'],
            'document_type' => ['required', 'string', 'max:64'],
            'template_key' => ['required', 'string', 'max:64'],
            'paper_size' => ['required', 'string', 'max:16'],
            'orientation' => ['required', 'string', 'max:16'],
            'copy_key' => ['nullable', 'string', 'max:64'],
            'with_freight' => ['nullable', 'boolean'],
            'show_company_logo' => ['nullable', 'boolean'],
            'show_logo_watermark' => ['nullable', 'boolean'],
            'invoice_terms_enabled' => ['nullable', 'boolean'],
            'invoice_terms' => ['nullable', 'string', 'max:'.InvoicePrintTerms::MAX_LENGTH],
            'invoice_print_phone' => ['nullable', 'string', 'max:'.InvoicePrintTerms::PHONE_MAX_LENGTH],
            'invoice_print_email' => ['nullable', 'string', 'max:'.InvoicePrintTerms::EMAIL_MAX_LENGTH],
            'copies' => ['nullable'],
        ]);

        $company = null;
        if (! empty($validated['company'])) {
            $company = Company::query()
                ->where('owner_user_id', $user->id)
                ->whereKey($validated['company'])
                ->whereNull('deleted_at')
                ->first();

            if ($company === null) {
                abort(404);
            }
        } else {
            $company = Company::query()
                ->where('owner_user_id', $user->id)
                ->whereNull('deleted_at')
                ->whereNull('deactivated_at')
                ->orderBy('name')
                ->first();
        }

        $copies = $this->normalizedPreviewCopies($validated['copies'] ?? null);

        try {
            $html = $this->previewService->renderSampleHtml(
                company: $company,
                documentType: $validated['document_type'],
                templateKey: $validated['template_key'],
                paperSize: $validated['paper_size'],
                orientation: $validated['orientation'],
                copies: $copies,
                copyKey: $validated['copy_key'] ?? null,
                withFreight: array_key_exists('with_freight', $validated)
                    ? (bool) $validated['with_freight']
                    : null,
                showCompanyLogo: array_key_exists('show_company_logo', $validated)
                    ? (bool) $validated['show_company_logo']
                    : null,
                showLogoWatermark: array_key_exists('show_logo_watermark', $validated)
                    ? (bool) $validated['show_logo_watermark']
                    : null,
                invoiceTermsEnabled: array_key_exists('invoice_terms_enabled', $validated)
                    ? (bool) $validated['invoice_terms_enabled']
                    : null,
                invoiceTerms: array_key_exists('invoice_terms', $validated)
                    ? (is_string($validated['invoice_terms']) ? $validated['invoice_terms'] : null)
                    : null,
                invoicePrintPhone: array_key_exists('invoice_print_phone', $validated)
                    ? (is_string($validated['invoice_print_phone']) ? $validated['invoice_print_phone'] : null)
                    : null,
                invoicePrintEmail: array_key_exists('invoice_print_email', $validated)
                    ? (is_string($validated['invoice_print_email']) ? $validated['invoice_print_email'] : null)
                    : null,
            );

            if ($html !== null) {
                return response($html, 200, [
                    'Content-Type' => 'text/html; charset=UTF-8',
                ]);
            }

            $rendered = $this->previewService->renderSamplePdf(
                company: $company,
                documentType: $validated['document_type'],
                templateKey: $validated['template_key'],
                paperSize: $validated['paper_size'],
                orientation: $validated['orientation'],
                copies: $copies,
                copyKey: $validated['copy_key'] ?? null,
                withFreight: array_key_exists('with_freight', $validated)
                    ? (bool) $validated['with_freight']
                    : null,
                showCompanyLogo: array_key_exists('show_company_logo', $validated)
                    ? (bool) $validated['show_company_logo']
                    : null,
                showLogoWatermark: array_key_exists('show_logo_watermark', $validated)
                    ? (bool) $validated['show_logo_watermark']
                    : null,
                invoiceTermsEnabled: array_key_exists('invoice_terms_enabled', $validated)
                    ? (bool) $validated['invoice_terms_enabled']
                    : null,
                invoiceTerms: array_key_exists('invoice_terms', $validated)
                    ? (is_string($validated['invoice_terms']) ? $validated['invoice_terms'] : null)
                    : null,
                invoicePrintPhone: array_key_exists('invoice_print_phone', $validated)
                    ? (is_string($validated['invoice_print_phone']) ? $validated['invoice_print_phone'] : null)
                    : null,
                invoicePrintEmail: array_key_exists('invoice_print_email', $validated)
                    ? (is_string($validated['invoice_print_email']) ? $validated['invoice_print_email'] : null)
                    : null,
            );
        } catch (InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        return response($rendered['bytes'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$rendered['filename'].'"',
            'X-Print-Template-Key' => $rendered['template_key'],
            'X-Print-Paper-Size' => $rendered['paper_size'],
            'X-Print-Orientation' => $rendered['orientation'],
        ]);
    }

    public function saveInvoiceTerms(UpdateInvoicePrintTermsRequest $request): RedirectResponse
    {
        $user = $this->authorizeOwnerIdentity($request);
        $this->panel->assertOwnsAtLeastOneCompany($user);

        $validated = $request->validated();
        $companyId = $validated['company'] ?? $request->query('company');
        $company = is_string($companyId) && $companyId !== ''
            ? Company::query()
                ->where('owner_user_id', $user->id)
                ->whereKey($companyId)
                ->whereNull('deleted_at')
                ->first()
            : null;

        if ($company === null) {
            abort(404);
        }

        $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);
        $this->invoiceTerms->save(
            $company,
            (bool) $validated['invoice_terms_enabled'],
            $validated['invoice_terms'] ?? null,
            $validated['invoice_print_phone'] ?? null,
            $validated['invoice_print_email'] ?? null,
        );

        return redirect()
            ->route('owner.print-configuration.index', ['company' => $company->id])
            ->with('success', 'Invoice Terms & Conditions saved.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateSavePayload(Request $request, bool $requireScopeField): array
    {
        $rules = [
            'document_type' => ['required', 'string', 'max:64'],
            'template_key' => ['required', 'string', 'max:64'],
            'paper_size' => ['nullable', 'string', 'max:16'],
            'orientation' => ['nullable', 'string', 'max:16'],
            'copies' => ['nullable', 'array', 'min:1'],
            'copies.*.key' => ['required_with:copies', 'string', 'max:64'],
            'copies.*.enabled' => ['required_with:copies', 'boolean'],
            'copies.*.show_freight' => ['nullable', 'boolean'],
            'options' => ['nullable', 'array'],
            'options.show_invocation' => ['nullable', 'boolean'],
            'options.show_logo_watermark' => ['nullable', 'boolean'],
            'options.show_company_logo' => ['nullable', 'boolean'],
        ];

        $rules['branch_id'] = ['nullable', 'uuid'];

        if ($requireScopeField) {
            $rules['company'] = ['nullable', 'uuid'];
        }

        return $request->validate($rules);
    }

    public function resetForCompany(Request $request, Company $company): RedirectResponse
    {
        return $this->resetScoped($request, $company);
    }

    public function reset(Request $request): RedirectResponse
    {
        return $this->resetScoped($request, null);
    }

    private function resetScoped(Request $request, ?Company $company): RedirectResponse
    {
        $user = $this->authorizeOwnerIdentity($request);
        $routeCompany = $request->route('company');
        if ($company === null && $routeCompany instanceof Company) {
            $company = $routeCompany;
        } elseif ($company === null && is_string($routeCompany) && $routeCompany !== '') {
            $company = Company::query()->whereKey($routeCompany)->whereNull('deleted_at')->first();
        }

        if (! $company instanceof Company) {
            $companyId = $request->input('company');
            $company = is_string($companyId)
                ? Company::query()->where('owner_user_id', $user->id)->whereKey($companyId)->whereNull('deleted_at')->first()
                : null;
        }

        if (! $company instanceof Company) {
            throw ValidationException::withMessages(['company' => 'Invalid company selection.']);
        }

        $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);

        $validated = $request->validate([
            'document_type' => ['required', 'string', 'max:64'],
            'branch_id' => ['nullable', 'uuid'],
        ]);
        $branch = $this->branchForCompany($company, $validated['branch_id'] ?? null);
        $this->templates->reset($user, $company, $branch, $validated['document_type']);

        $redirectParams = array_filter([
            'company' => $company->id,
            'branch' => $branch?->id,
        ]);

        return redirect()
            ->route('owner.print-configuration.index', $redirectParams)
            ->with('success', $branch === null
                ? 'Print configuration reset to the system default.'
                : 'Branch override removed. This document now inherits the company configuration.');
    }

    private function branchForCompany(Company $company, mixed $branchId): ?Branch
    {
        if (! is_string($branchId) || $branchId === '') {
            return null;
        }

        $branch = Branch::query()
            ->whereKey($branchId)
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->first();

        if ($branch === null) {
            throw ValidationException::withMessages(['branch_id' => 'Invalid branch.']);
        }

        return $branch;
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    private function branchOptions(Company $company): array
    {
        return array_values(Branch::query()
            ->where('company_id', $company->id)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Branch $row): array => [
                'id' => $row->id,
                'name' => $row->name,
            ])
            ->all());
    }

    /**
     * @return list<array{key: string, enabled: bool, show_freight?: bool}>|null
     */
    private function normalizedPreviewCopies(mixed $copies): ?array
    {
        if (is_string($copies)) {
            $decoded = json_decode($copies, true);
            $copies = is_array($decoded) ? $decoded : null;
        }

        if (! is_array($copies)) {
            return null;
        }

        $normalized = [];
        foreach ($copies as $row) {
            if (! is_array($row)) {
                continue;
            }

            $key = $row['key'] ?? null;
            if (! is_string($key) || $key === '') {
                continue;
            }

            $copy = [
                'key' => $key,
                'enabled' => (bool) ($row['enabled'] ?? false),
            ];
            if (array_key_exists('show_freight', $row)) {
                $copy['show_freight'] = (bool) $row['show_freight'];
            }
            $normalized[] = $copy;
        }

        return $normalized;
    }
}
