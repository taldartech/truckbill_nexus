<?php

declare(strict_types=1);

namespace App\Domains\Print;

use App\Models\Branch;
use App\Models\Company;
use App\Models\PrintTemplateConfiguration;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class PrintTemplateConfigurationService
{
    public function __construct(
        private readonly PrintTemplateRegistry $registry,
        private readonly PrintTemplateEntitlement $entitlement,
    ) {}

    /**
     * @param  list<array{key: string, enabled: bool, show_freight?: bool}>|null  $copies
     * @param  array{show_invocation?: bool, show_logo_watermark?: bool, show_company_logo?: bool}|null  $options
     */
    public function save(
        User $owner,
        Company $company,
        ?Branch $branch,
        string $documentType,
        string $templateKey,
        ?string $paperSize = null,
        ?string $orientation = null,
        ?array $copies = null,
        ?array $options = null,
    ): PrintTemplateConfiguration {
        $this->assertOwner($owner, $company);
        $this->assertBranchBelongs($company, $branch);

        $document = $this->registry->document($documentType);
        if ($branch !== null && ! $document['branch_overridable']) {
            throw new InvalidArgumentException('This document type cannot be overridden per branch.');
        }

        $template = $this->registry->templateDefinition($documentType, $templateKey);
        if ($template === null) {
            throw new InvalidArgumentException('Unknown template selection.');
        }

        if (! $this->entitlement->templateVisible($company, $documentType, $templateKey)) {
            throw new InvalidArgumentException('This template is not available for the company subscription.');
        }

        $resolvedPaper = $paperSize !== null ? strtoupper(trim($paperSize)) : $template['paper_size'];
        if (! in_array($resolvedPaper, $template['supported_paper_sizes'], true)) {
            throw new InvalidArgumentException("Paper size [{$resolvedPaper}] is not supported by the selected template.");
        }

        $resolvedOrientation = $orientation !== null ? strtolower(trim($orientation)) : $template['orientation'];
        if (! in_array($resolvedOrientation, $template['supported_orientations'], true)) {
            throw new InvalidArgumentException("Orientation [{$resolvedOrientation}] is not supported by the selected template.");
        }

        $normalizedCopies = $document['supports_copy_config'] && $copies !== null
            ? $this->validateAndNormalizeCopies($document, $copies)
            : null;

        return PrintTemplateConfiguration::query()->updateOrCreate(
            [
                'company_id' => $company->id,
                'branch_id' => $branch?->id,
                'document_type' => $documentType,
            ],
            [
                'template_key' => $templateKey,
                'paper_size' => $resolvedPaper,
                'orientation' => $resolvedOrientation,
                'copies' => $normalizedCopies,
                'options' => $options !== null ? [
                    'show_invocation' => (bool) ($options['show_invocation'] ?? true),
                    'show_logo_watermark' => (bool) ($options['show_logo_watermark'] ?? true),
                    'show_company_logo' => (bool) ($options['show_company_logo'] ?? true),
                ] : null,
            ],
        );
    }

    public function reset(
        User $owner,
        Company $company,
        ?Branch $branch,
        string $documentType,
    ): void {
        $this->assertOwner($owner, $company);
        $this->assertBranchBelongs($company, $branch);
        $this->registry->document($documentType);

        PrintTemplateConfiguration::query()
            ->where('company_id', $company->id)
            ->where('document_type', $documentType)
            ->when(
                $branch === null,
                fn ($query) => $query->whereNull('branch_id'),
                fn ($query) => $query->where('branch_id', $branch->id),
            )
            ->delete();
    }

    /**
     * Completely overwrite the document configuration across all applicable owned active companies.
     *
     * @param  list<array{key: string, enabled: bool, show_freight?: bool}>|null  $copies
     * @param  array{show_invocation?: bool, show_logo_watermark?: bool, show_company_logo?: bool}|null  $options
     * @return array{updated_count: int, skipped_count: int, updated_companies: list<string>}
     */
    public function saveForAllCompanies(
        User $owner,
        string $documentType,
        string $templateKey,
        ?string $paperSize = null,
        ?string $orientation = null,
        ?array $copies = null,
        ?array $options = null,
    ): array {
        $companies = Company::query()
            ->where('owner_user_id', $owner->id)
            ->whereNull('deleted_at')
            ->whereNull('deactivated_at')
            ->orderBy('name')
            ->get();

        $applicable = [];
        $skippedCount = 0;

        foreach ($companies as $company) {
            if (! $this->entitlement->documentVisible($company, $documentType)) {
                $skippedCount++;

                continue;
            }

            if (! $this->entitlement->templateVisible($company, $documentType, $templateKey)) {
                throw new InvalidArgumentException(
                    "Template [{$templateKey}] is not compatible with all applicable companies ({$company->name}).",
                );
            }

            $applicable[] = $company;
        }

        if ($applicable === []) {
            throw new InvalidArgumentException('No active companies support this document type.');
        }

        $updatedNames = [];
        DB::transaction(function () use (
            $owner,
            $applicable,
            $documentType,
            $templateKey,
            $paperSize,
            $orientation,
            $copies,
            $options,
            &$updatedNames,
        ): void {
            foreach ($applicable as $company) {
                $this->save(
                    owner: $owner,
                    company: $company,
                    branch: null,
                    documentType: $documentType,
                    templateKey: $templateKey,
                    paperSize: $paperSize,
                    orientation: $orientation,
                    copies: $copies,
                    options: $options,
                );
                $updatedNames[] = $company->name;
            }
        });

        return [
            'updated_count' => count($updatedNames),
            'skipped_count' => $skippedCount,
            'updated_companies' => $updatedNames,
        ];
    }

    /**
     * Reset all non-report document configurations to System Default for a single company.
     */
    public function setAllDefaultsForCompany(User $owner, Company $company): void
    {
        $this->assertOwner($owner, $company);

        $documentTypes = array_column($this->registry->documents(), 'type');

        PrintTemplateConfiguration::query()
            ->where('company_id', $company->id)
            ->whereIn('document_type', $documentTypes)
            ->delete();
    }

    /**
     * Reset all non-report document configurations to System Default across all owned active companies.
     */
    public function setAllDefaultsForAllCompanies(User $owner): int
    {
        $companyIds = Company::query()
            ->where('owner_user_id', $owner->id)
            ->whereNull('deleted_at')
            ->whereNull('deactivated_at')
            ->pluck('id');

        if ($companyIds->isEmpty()) {
            return 0;
        }

        $documentTypes = array_column($this->registry->documents(), 'type');

        DB::transaction(function () use ($companyIds, $documentTypes): void {
            PrintTemplateConfiguration::query()
                ->whereIn('company_id', $companyIds)
                ->whereIn('document_type', $documentTypes)
                ->delete();
        });

        return $companyIds->count();
    }

    /**
     * Save multiple document configurations atomically for a single company.
     *
     * @param  list<array{
     *     document_type: string,
     *     template_key: string,
     *     paper_size?: string|null,
     *     orientation?: string|null,
     *     copies?: list<array{key: string, enabled: bool, show_freight?: bool}>|null,
     *     options?: array{show_invocation?: bool, show_logo_watermark?: bool, show_company_logo?: bool}|null
     * }>  $items
     */
    public function saveAllForCompany(User $owner, Company $company, array $items, ?Branch $branch = null): int
    {
        $this->assertOwner($owner, $company);
        $this->assertBranchBelongs($company, $branch);

        $saved = 0;
        DB::transaction(function () use ($owner, $company, $branch, $items, &$saved): void {
            foreach ($items as $item) {
                $document = $this->registry->document($item['document_type']);
                if ($branch !== null && ! $document['branch_overridable']) {
                    continue;
                }

                $this->save(
                    owner: $owner,
                    company: $company,
                    branch: $branch,
                    documentType: $item['document_type'],
                    templateKey: $item['template_key'],
                    paperSize: $item['paper_size'] ?? null,
                    orientation: $item['orientation'] ?? null,
                    copies: $item['copies'] ?? null,
                    options: $item['options'] ?? null,
                );
                $saved++;
            }
        });

        return $saved;
    }

    /**
     * Save multiple document configurations atomically across all applicable owned active companies.
     *
     * @param  list<array{
     *     document_type: string,
     *     template_key: string,
     *     paper_size?: string|null,
     *     orientation?: string|null,
     *     copies?: list<array{key: string, enabled: bool, show_freight?: bool}>|null,
     *     options?: array{show_invocation?: bool, show_logo_watermark?: bool, show_company_logo?: bool}|null
     * }>  $items
     * @return array{documents_count: int, updated_companies_count: int}
     */
    public function saveAllForAllCompanies(User $owner, array $items): array
    {
        $updatedCompanies = [];

        DB::transaction(function () use ($owner, $items, &$updatedCompanies): void {
            foreach ($items as $item) {
                $result = $this->saveForAllCompanies(
                    owner: $owner,
                    documentType: $item['document_type'],
                    templateKey: $item['template_key'],
                    paperSize: $item['paper_size'] ?? null,
                    orientation: $item['orientation'] ?? null,
                    copies: $item['copies'] ?? null,
                    options: $item['options'] ?? null,
                );
                foreach ($result['updated_companies'] as $name) {
                    $updatedCompanies[$name] = true;
                }
            }
        });

        return [
            'documents_count' => count($items),
            'updated_companies_count' => count($updatedCompanies),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function presentCompanyConfiguration(Company $company, ?Branch $branch = null): array
    {
        $resolver = app(PrintTemplateResolver::class);
        $rows = [];

        foreach ($this->registry->documents() as $document) {
            if (! $this->entitlement->documentVisible($company, $document['type'])) {
                continue;
            }

            $templates = array_values(array_filter(
                $document['templates'],
                fn (array $template): bool => $this->entitlement->templateVisible(
                    $company,
                    $document['type'],
                    $template['key'],
                ),
            ));

            if ($templates === []) {
                continue;
            }

            $resolved = $resolver->resolve($company, $branch, $document['type']);

            $rows[] = [
                'document_type' => $document['type'],
                'label' => $document['label'],
                'description' => $document['description'],
                'branch_overridable' => $document['branch_overridable'],
                'default_template' => $document['default'],
                'supports_copy_config' => $document['supports_copy_config'],
                'supports_freight_visibility' => $document['supports_freight_visibility'],
                'copy_types' => $document['copy_types'],
                'templates' => $templates,
                'resolved' => $resolved,
                'applicable_company_count' => 1,
                'applicable_company_names' => [$company->name],
            ];
        }

        return $rows;
    }

    /**
     * Present documents across all owned active companies, showing only common compatible templates.
     *
     * @return list<array<string, mixed>>
     */
    public function presentAllCompaniesConfiguration(User $owner): array
    {
        $companies = Company::query()
            ->where('owner_user_id', $owner->id)
            ->whereNull('deleted_at')
            ->whereNull('deactivated_at')
            ->orderBy('name')
            ->get();

        if ($companies->isEmpty()) {
            return [];
        }

        $resolver = app(PrintTemplateResolver::class);
        $rows = [];

        foreach ($this->registry->documents() as $document) {
            $applicableCompanies = $companies->filter(
                fn (Company $company): bool => $this->entitlement->documentVisible($company, $document['type']),
            )->values();

            if ($applicableCompanies->isEmpty()) {
                continue;
            }

            // Only templates compatible with EVERY applicable company in bulk mode.
            $compatibleTemplates = array_values(array_filter(
                $document['templates'],
                function (array $template) use ($applicableCompanies, $document): bool {
                    foreach ($applicableCompanies as $company) {
                        if (! $this->entitlement->templateVisible($company, $document['type'], $template['key'])) {
                            return false;
                        }
                    }

                    return true;
                },
            ));

            if ($compatibleTemplates === []) {
                continue;
            }

            $resolvedByCompany = [];
            foreach ($applicableCompanies as $company) {
                $resolvedByCompany[] = [
                    'company' => $company->name,
                    'resolved' => $resolver->resolve($company, null, $document['type']),
                ];
            }

            $firstResolved = $resolvedByCompany[0]['resolved'];
            $isMixed = false;
            foreach ($resolvedByCompany as $entry) {
                $r = $entry['resolved'];
                if (
                    $r['template_key'] !== $firstResolved['template_key']
                    || $r['paper_size'] !== $firstResolved['paper_size']
                    || $r['orientation'] !== $firstResolved['orientation']
                    || $r['copies'] !== $firstResolved['copies']
                ) {
                    $isMixed = true;
                    break;
                }
            }

            if ($isMixed) {
                $defaultTemplate = collect($compatibleTemplates)->firstWhere('key', $document['default'])
                    ?? $compatibleTemplates[0];
                $defaultCopies = array_map(
                    fn (array $copy): array => [
                        'key' => $copy['key'],
                        'label' => $copy['label'],
                        'mandatory' => $copy['mandatory'],
                        'enabled' => $copy['mandatory'] || $copy['default_enabled'],
                        'show_freight' => $copy['default_show_freight'],
                    ],
                    $document['copy_types'],
                );
                $enabledDefaultCopies = array_values(array_filter(
                    $defaultCopies,
                    fn (array $copy): bool => $copy['enabled'],
                ));

                $resolved = $firstResolved;
                $resolved['template_key'] = $defaultTemplate['key'];
                $resolved['template_name'] = $defaultTemplate['name'];
                $resolved['paper_size'] = $defaultTemplate['paper_size'];
                $resolved['orientation'] = $defaultTemplate['orientation'];
                $resolved['supported_paper_sizes'] = $defaultTemplate['supported_paper_sizes'];
                $resolved['supported_orientations'] = $defaultTemplate['supported_orientations'];
                $resolved['copies'] = $defaultCopies;
                $resolved['enabled_copies'] = $enabledDefaultCopies;
                $resolved['copy_count'] = count($enabledDefaultCopies);
                $resolved['any_copy_allows_freight'] = (bool) $document['supports_freight_visibility']
                    && collect($enabledDefaultCopies)->contains(fn (array $copy): bool => (bool) $copy['show_freight']);
                $resolved['resolution'] = 'mixed';
            } else {
                $resolved = $firstResolved;
            }

            $compatibleKeys = array_column($compatibleTemplates, 'key');
            if (! in_array($resolved['template_key'], $compatibleKeys, true)) {
                $fallback = $compatibleTemplates[0];
                $resolved['template_key'] = $fallback['key'];
                $resolved['template_name'] = $fallback['name'];
                $resolved['paper_size'] = $fallback['paper_size'];
                $resolved['orientation'] = $fallback['orientation'];
                $resolved['supported_paper_sizes'] = $fallback['supported_paper_sizes'];
                $resolved['supported_orientations'] = $fallback['supported_orientations'];
                $resolved['resolution'] = $isMixed ? 'mixed' : 'system_default';
            }

            $companySummaries = array_map(
                fn (array $entry): array => [
                    'company' => $entry['company'],
                    'template_name' => $entry['resolved']['template_name'],
                    'paper_size' => $entry['resolved']['paper_size'],
                    'orientation' => $entry['resolved']['orientation'],
                ],
                $resolvedByCompany,
            );

            $rows[] = [
                'document_type' => $document['type'],
                'label' => $document['label'],
                'description' => $document['description'],
                'branch_overridable' => $document['branch_overridable'],
                'default_template' => $document['default'],
                'supports_copy_config' => $document['supports_copy_config'],
                'supports_freight_visibility' => $document['supports_freight_visibility'],
                'copy_types' => $document['copy_types'],
                'templates' => $compatibleTemplates,
                'resolved' => $resolved,
                'is_mixed' => $isMixed,
                'company_summaries' => $companySummaries,
                'applicable_company_count' => $applicableCompanies->count(),
                'applicable_company_names' => $applicableCompanies->pluck('name')->values()->all(),
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  list<array{key: string, enabled: bool, show_freight?: bool}>|null  $copies
     * @return list<array{key: string, enabled: bool, show_freight: bool}>
     */
    private function validateAndNormalizeCopies(array $document, ?array $copies): array
    {
        /** @var list<array{key: string, label: string, mandatory: bool, default_enabled: bool, default_show_freight: bool}> $predefined */
        $predefined = $document['copy_types'];
        $allowedKeys = array_column($predefined, 'key');

        if ($copies === null) {
            return array_map(
                fn (array $def): array => [
                    'key' => $def['key'],
                    'enabled' => $def['mandatory'] || $def['default_enabled'],
                    'show_freight' => $document['supports_freight_visibility'] ? $def['default_show_freight'] : false,
                ],
                $predefined,
            );
        }

        $submittedByKey = [];
        foreach ($copies as $row) {
            $key = $row['key'];
            if (! in_array($key, $allowedKeys, true)) {
                throw new InvalidArgumentException("Custom or unknown copy type [{$key}] is not allowed.");
            }
            $submittedByKey[$key] = $row;
        }

        $normalized = [];
        $enabledCount = 0;

        foreach ($predefined as $def) {
            $submitted = $submittedByKey[$def['key']] ?? null;
            $enabled = $submitted !== null ? $submitted['enabled'] : false;

            if ($def['mandatory'] && ! $enabled) {
                throw new InvalidArgumentException("Mandatory copy [{$def['label']}] cannot be deselected.");
            }

            if ($enabled) {
                $enabledCount++;
            }

            $showFreight = $document['supports_freight_visibility']
                ? ($submitted !== null && array_key_exists('show_freight', $submitted)
                    ? (bool) $submitted['show_freight']
                    : $def['default_show_freight'])
                : false;

            $normalized[] = [
                'key' => $def['key'],
                'enabled' => $enabled,
                'show_freight' => $showFreight,
            ];
        }

        if ($enabledCount < 1) {
            throw new InvalidArgumentException('At least one applicable copy must be selected.');
        }

        return $normalized;
    }

    private function assertOwner(User $owner, Company $company): void
    {
        if ((int) $company->owner_user_id !== (int) $owner->id) {
            abort(403, 'You do not own this company.');
        }
    }

    private function assertBranchBelongs(Company $company, ?Branch $branch): void
    {
        if ($branch === null) {
            return;
        }

        if ((string) $branch->company_id !== (string) $company->id) {
            abort(404);
        }
    }
}
