<?php

declare(strict_types=1);

namespace App\Domains\Print;

use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;

/**
 * OwnFleet print adapter. Delegates to the shared Bilty GST Payable By resolver.
 */
final class OwnFleetBiltyGstPayableBy
{
    public function __construct(
        private readonly BiltyGstPayableBy $resolver,
    ) {}

    /**
     * @return array{
     *     applicable: bool,
     *     tax_liability: string|null,
     *     ticked: string|null,
     *     extra_party_name: string|null,
     *     display: string,
     *     options: list<array{key: string, label: string, ticked: bool}>
     * }
     */
    public function resolve(LorryReceipt $lr, Company $company, Branch $branch): array
    {
        return $this->resolver->resolve($lr, $company, $branch);
    }

    /**
     * @return array{
     *     applicable: bool,
     *     tax_liability: string|null,
     *     ticked: string|null,
     *     extra_party_name: string|null,
     *     display: string,
     *     options: list<array{key: string, label: string, ticked: bool}>
     * }
     */
    public function sample(): array
    {
        return $this->resolver->sample();
    }
}
