<?php

declare(strict_types=1);

namespace App\Domains\Print;

use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Company;

final class PrintTemplateEntitlement
{
    public function __construct(
        private readonly CompanyCapabilityResolver $capabilities,
    ) {}

    public function documentVisible(Company $company, string $documentType): bool
    {
        /** @var array<string, list<string>> $documents */
        $documents = (array) config('print_template_entitlements.documents', []);

        if (! isset($documents[$documentType])) {
            return true;
        }

        return $this->companyMatchesAnyRequirement($company, $documents[$documentType]);
    }

    public function templateVisible(Company $company, string $documentType, string $templateKey): bool
    {
        if (! $this->documentVisible($company, $documentType)) {
            return false;
        }

        /** @var array<string, array<string, list<string>>> $overrides */
        $overrides = (array) config('print_template_entitlements.templates', []);
        $requirements = $overrides[$documentType][$templateKey] ?? null;

        if ($requirements === null) {
            return true;
        }

        return $this->companyMatchesAnyRequirement($company, $requirements);
    }

    /**
     * @param  list<string>  $requirements
     */
    private function companyMatchesAnyRequirement(Company $company, array $requirements): bool
    {
        if ($requirements === []) {
            return true;
        }

        $resolved = $this->capabilities->resolve($company);
        $active = array_flip($resolved['active_modules']);

        foreach ($requirements as $requirement) {
            if ($requirement === 'accounting') {
                if ($this->capabilities->allowsRead($company, CompanyCapabilities::ACCOUNTING)) {
                    return true;
                }

                continue;
            }

            if (isset($active[$requirement])) {
                return true;
            }
        }

        return false;
    }
}
