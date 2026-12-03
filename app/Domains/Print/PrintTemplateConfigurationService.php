<?php

declare(strict_types=1);

namespace App\Domains\Print;

use App\Models\Branch;
use App\Models\Company;
use App\Models\PrintTemplateConfiguration;
use App\Models\User;
use InvalidArgumentException;

final class PrintTemplateConfigurationService
{
    public function __construct(
        private readonly PrintTemplateRegistry $registry,
        private readonly PrintTemplateEntitlement $entitlement,
    ) {}

    public function save(
        User $owner,
        Company $company,
        ?Branch $branch,
        string $documentType,
        string $templateKey,
    ): PrintTemplateConfiguration {
        $this->assertOwner($owner, $company);
        $this->assertBranchBelongs($company, $branch);

        $document = $this->registry->document($documentType);
        if ($branch !== null && ! $document['branch_overridable']) {
            throw new InvalidArgumentException('This document type cannot be overridden per branch.');
        }

        if ($this->registry->templateDefinition($documentType, $templateKey) === null) {
            throw new InvalidArgumentException('Unknown template selection.');
        }

        if (! $this->entitlement->templateVisible($company, $documentType, $templateKey)) {
            throw new InvalidArgumentException('This template is not available for the company subscription.');
        }

        return PrintTemplateConfiguration::query()->updateOrCreate(
            [
                'company_id' => $company->id,
                'branch_id' => $branch?->id,
                'document_type' => $documentType,
            ],
            [
                'template_key' => $templateKey,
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

        PrintTemplateConfiguration::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch?->id)
            ->where('document_type', $documentType)
            ->delete();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function presentCompanyConfiguration(Company $company, ?Branch $branch): array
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
                'templates' => $templates,
                'resolved' => $resolved,
            ];
        }

        return $rows;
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
