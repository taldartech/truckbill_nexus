<?php

namespace App\Domains\Partload\Reports;

use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Exceptions\PartloadAuthorizationException;
use App\Domains\Partload\Exceptions\PartloadDomainException;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\User;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;

/**
 * Pending Loading register — Partload Bilties awaiting Challan consolidation.
 */
final class PartloadPendingLoadingService
{
    public function __construct(
        private readonly PartloadChallanService $challans = new PartloadChallanService,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly ?CompanyCapabilityResolver $capabilities = null,
        private readonly FreightAmountPresentation $freightPresentation = new FreightAmountPresentation,
    ) {}

    /**
     * @return array{
     *     rows: list<array<string, mixed>>,
     *     totals: array{count: int, packages: numeric-string, weight_kg: numeric-string, freight_total: ?numeric-string},
     * }
     */
    public function snapshot(
        Company $company,
        Branch $branch,
        User $actor,
        ?string $fromStationId = null,
        ?string $toStationId = null,
    ): array {
        $this->assertEntitled($company);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_VIEW);
        $this->ensureTenantMatches($company, $branch);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        return $this->withTenant($company, $branch, function () use ($company, $branch, $fromStationId, $toStationId, $maySeeFreight): array {
            $bilties = $this->challans->eligibleBilties($company, $branch, $fromStationId, $toStationId);

            $rows = array_values($bilties->map(fn (LorryReceipt $lr): array => $this->row($lr, $maySeeFreight))->all());

            $packages = '0';
            $weightKg = '0.000';
            $freight = '0.00';

            foreach ($bilties as $lr) {
                $quantities = $this->challans->effectiveLoadingQuantities($lr);
                $rowPackages = $this->quantity($quantities['packages'], 0);
                $rowWeight = $this->quantity($quantities['weight_kg'], 3);
                $packages = bcadd($packages, $rowPackages, 0);
                $weightKg = bcadd($weightKg, $rowWeight, 3);
                if ($maySeeFreight) {
                    $freight = bcadd($freight, $this->money($lr->freight_total), 2);
                }
            }

            return [
                'rows' => $rows,
                'totals' => [
                    'count' => count($rows),
                    'packages' => $packages,
                    'weight_kg' => $weightKg,
                    'freight_total' => $maySeeFreight ? $freight : null,
                ],
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function row(LorryReceipt $lr, bool $maySeeFreight): array
    {
        $quantities = $this->challans->effectiveLoadingQuantities($lr);
        $packages = $this->quantity($quantities['packages'], 0);
        $weightKg = $this->quantity($quantities['weight_kg'], 3);

        return [
            'id' => $lr->id,
            'lr_number' => $lr->lr_number,
            'lr_date' => $lr->lr_date?->toDateString(),
            'billing_customer_name' => $lr->billingCustomer?->name,
            'consignor_name' => $lr->consignor?->name,
            'consignee_name' => $lr->consignee?->name,
            'from_station_id' => $lr->from_station_id,
            'from_station_name' => $lr->fromStation?->name,
            'to_station_id' => $lr->to_station_id,
            'to_station_name' => $lr->toStation?->name,
            'packages' => $packages,
            'weight_kg' => $weightKg,
            'weight_mt' => bcdiv($weightKg, '1000', 3),
            'freight_total' => $this->freightPresentation->presentAmount($lr->freight_total ?? '0', $maySeeFreight),
            'freight_payment_term' => $lr->freight_payment_term?->value,
            'freight_payment_term_label' => $lr->freight_payment_term?->label(),
            'is_transshipment' => $quantities['is_transshipment'],
        ];
    }

    private function assertEntitled(Company $company): void
    {
        $capabilities = $this->capabilities ?? app(CompanyCapabilityResolver::class);
        if (! $capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_PENDING_LOADING)) {
            throw new PartloadAuthorizationException('Partload module is not entitled for this company.');
        }
    }

    private function assertPermission(User $actor, Company $company, Branch $branch, string $code): void
    {
        if ((int) $actor->id === (int) $company->owner_user_id) {
            return;
        }

        if (! $this->authorizer->allowsCustomer($actor, $code, $company, $branch)) {
            throw new PartloadAuthorizationException('You are not authorized for this Partload action.');
        }
    }

    private function ensureTenantMatches(Company $company, Branch $branch): void
    {
        if ($branch->company_id !== $company->id) {
            throw new PartloadDomainException('Branch does not belong to company.');
        }
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function withTenant(Company $company, Branch $branch, callable $callback): mixed
    {
        $previous = TenantContextHolder::get();
        TenantContextHolder::inject(new TenantContext(
            companyId: $company->id,
            branchId: $branch->id,
            ownerId: (string) $company->owner_user_id,
            isInternal: false,
            isOwnerScope: false,
        ));

        try {
            return $callback();
        } finally {
            if ($previous === null) {
                TenantContextHolder::clear();
            } else {
                TenantContextHolder::inject($previous);
            }
        }
    }

    /**
     * @return numeric-string
     */
    private function money(mixed $value): string
    {
        return number_format((float) ($value ?? 0), 2, '.', '');
    }

    /**
     * @return numeric-string
     */
    private function quantity(mixed $value, int $scale): string
    {
        return number_format((float) ($value ?? 0), $scale, '.', '');
    }
}
