<?php

declare(strict_types=1);

namespace App\Domains\Consignment\QuickBilty;

use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\User;
use App\Support\Database\CaseInsensitiveLike;
use Illuminate\Database\Eloquent\Builder;

/**
 * Tenant-scoped Quick Bilty search across entitled workflow contexts.
 */
final class QuickBiltySearchService
{
    public function __construct(
        private readonly CompanyCapabilityResolver $capabilities = new CompanyCapabilityResolver,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
    ) {}

    /**
     * @return list<string>
     */
    public function entitledContexts(User $actor, Company $company, Branch $branch): array
    {
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::LR_VIEW, $company, $branch)) {
            return [];
        }

        $contexts = [];
        if ($this->capabilities->allowsRead($company, CompanyCapabilities::BROKER_LR)) {
            $contexts[] = LrWorkflowContext::Broker->value;
        }
        if ($this->capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_LR)) {
            $contexts[] = LrWorkflowContext::OwnFleet->value;
        }
        if ($this->capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_LR)) {
            $contexts[] = LrWorkflowContext::Partload->value;
        }

        return $contexts;
    }

    public function canAccess(User $actor, Company $company, Branch $branch): bool
    {
        return $this->entitledContexts($actor, $company, $branch) !== [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function search(
        User $actor,
        Company $company,
        Branch $branch,
        string $query,
        int $limit = 25,
    ): array {
        $contexts = $this->entitledContexts($actor, $company, $branch);
        if ($contexts === []) {
            return [];
        }

        $q = trim($query);
        if ($q === '' || mb_strlen($q) > 100) {
            return [];
        }

        $limit = max(1, min($limit, 50));
        $includeRelated = mb_strlen($q) >= 2;
        $canSearchInvoices = $includeRelated && (
            $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_VIEW, $company, $branch)
            || $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_INVOICE_VIEW, $company, $branch)
        );
        $canSearchChallans = $includeRelated && $this->authorizer->allowsCustomer(
            $actor,
            PermissionCodes::PARTLOAD_CHALLAN_VIEW,
            $company,
            $branch,
        );

        $with = ['vehicle', 'consignor', 'consignee', 'billingCustomer'];
        if ($includeRelated) {
            $with[] = 'trip.vehicle';
            $with[] = 'linkedTrip.vehicle';
            $with[] = 'lorryHire.vehicle';
            $with[] = 'partloadChallanLines.challan.vehicle';
            $with[] = 'partloadChallanLines.challan.mainChallan.vehicle';
        }
        if ($canSearchInvoices) {
            $with[] = 'brokerInvoiceLines.brokerInvoice';
        }

        $items = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->whereIn('workflow_context', $contexts)
            ->where(function (Builder $inner) use (
                $q,
                $company,
                $includeRelated,
                $canSearchInvoices,
                $canSearchChallans,
            ): void {
                CaseInsensitiveLike::whereContains($inner, 'lr_number', $q);

                if (! $includeRelated) {
                    return;
                }

                $vehicleMatch = function (Builder $vehicle) use ($company, $q): void {
                    $vehicle->where('company_id', $company->id)->whereNull('deleted_at');
                    CaseInsensitiveLike::whereContains($vehicle, 'registration_number', $q);
                };

                $inner->orWhereHas('vehicle', $vehicleMatch);
                $inner->orWhereHas('trip', function (Builder $trip) use ($vehicleMatch): void {
                    $trip->whereNull('deleted_at')->whereHas('vehicle', $vehicleMatch);
                });
                $inner->orWhereHas('linkedTrip', function (Builder $trip) use ($vehicleMatch): void {
                    $trip->whereNull('deleted_at')->whereHas('vehicle', $vehicleMatch);
                });
                $inner->orWhereHas('lorryHire', function (Builder $hire) use ($vehicleMatch): void {
                    $hire->whereNull('deleted_at')->whereHas('vehicle', $vehicleMatch);
                });
                $inner->orWhereHas('partloadChallanLines', function (Builder $line) use ($company, $vehicleMatch): void {
                    $line->whereNull('deleted_at')
                        ->whereHas('challan', function (Builder $challan) use ($company, $vehicleMatch): void {
                            $challan->where('company_id', $company->id)
                                ->whereNull('deleted_at')
                                ->where(function (Builder $match) use ($vehicleMatch): void {
                                    $match->whereHas('vehicle', $vehicleMatch)
                                        ->orWhereHas('mainChallan', function (Builder $main) use ($vehicleMatch): void {
                                            $main->whereNull('deleted_at')->whereHas('vehicle', $vehicleMatch);
                                        });
                                });
                        });
                });

                foreach (['consignor', 'consignee', 'billingCustomer'] as $relation) {
                    $inner->orWhereHas($relation, function (Builder $party) use ($company, $q): void {
                        $party->where('company_id', $company->id)->whereNull('deleted_at');
                        CaseInsensitiveLike::whereContains($party, 'name', $q);
                    });
                }

                if ($canSearchInvoices) {
                    $inner->orWhereHas('brokerInvoiceLines', function (Builder $line) use ($company, $q): void {
                        $line->whereNull('deleted_at')
                            ->whereHas('brokerInvoice', function (Builder $invoice) use ($company, $q): void {
                                $invoice->where('company_id', $company->id)->whereNull('deleted_at');
                                CaseInsensitiveLike::whereAnyContains(
                                    $invoice,
                                    ['invoice_number', 'manual_invoice_number'],
                                    $q,
                                );
                            });
                    });
                }

                if ($canSearchChallans) {
                    $inner->orWhereHas('partloadChallanLines', function (Builder $line) use ($company, $q): void {
                        $line->whereNull('deleted_at')
                            ->whereHas('challan', function (Builder $challan) use ($company, $q): void {
                                $challan->where('company_id', $company->id)
                                    ->whereNull('deleted_at')
                                    ->where(function (Builder $match) use ($company, $q): void {
                                        CaseInsensitiveLike::whereContains($match, 'challan_number', $q);
                                        $match->orWhereHas('mainChallan', function (Builder $main) use ($company, $q): void {
                                            $main->where('company_id', $company->id)->whereNull('deleted_at');
                                            CaseInsensitiveLike::whereContains($main, 'main_challan_number', $q);
                                        });
                                    });
                            });
                    });
                }
            })
            ->with($with)
            ->orderByDesc('lr_date')
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();

        $exact = $this->findExact($company, $branch, $contexts, $q);
        if ($exact instanceof LorryReceipt && ! $items->contains(fn (LorryReceipt $lr): bool => $lr->id === $exact->id)) {
            $exact->loadMissing($with);
            $items = $items->prepend($exact)->take($limit);
        }

        $normalized = mb_strtolower($q);
        $sorted = $items->sortByDesc(function (LorryReceipt $lr) use ($normalized): int {
            $number = mb_strtolower((string) $lr->lr_number);

            return $number === $normalized ? 2 : (str_contains($number, $normalized) ? 1 : 0);
        })->values();

        return array_values($sorted->map(
            fn (LorryReceipt $lr): array => $this->mapHit($lr, $company, $branch, $q, $canSearchInvoices, $canSearchChallans),
        )->all());
    }

    /**
     * OwnFleet Quick Search: open an exact number, or the only remaining hit.
     *
     * @param  list<array<string, mixed>>  $results
     * @return array<string, mixed>|null
     */
    public function autoOpenHit(array $results, string $query): ?array
    {
        $q = trim($query);
        if ($q === '' || $results === []) {
            return null;
        }

        foreach ($results as $hit) {
            if (mb_strtolower((string) ($hit['lr_number'] ?? '')) === mb_strtolower($q)) {
                return $hit;
            }
        }

        return count($results) === 1 ? $results[0] : null;
    }

    /**
     * @param  list<string>  $contexts
     */
    private function findExact(Company $company, Branch $branch, array $contexts, string $query): ?LorryReceipt
    {
        return LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->whereIn('workflow_context', $contexts)
            ->whereRaw('LOWER(lr_number) = ?', [mb_strtolower($query)])
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    public function mapHit(
        LorryReceipt $lr,
        Company $company,
        Branch $branch,
        string $query = '',
        bool $includeInvoiceHint = false,
        bool $includeChallanHint = false,
    ): array {
        $context = $lr->workflow_context;
        $status = $lr->status;

        return [
            'id' => (string) $lr->id,
            'lr_number' => (string) $lr->lr_number,
            'lr_date' => $lr->lr_date?->toDateString(),
            'workflow_context' => $context->value,
            'business_model' => $this->businessModelLabel($context),
            'status_label' => $context === LrWorkflowContext::Partload
                ? $status->partloadLabel()
                : $status->label(),
            'match_hint' => $this->matchHint($lr, $query, $includeInvoiceHint, $includeChallanHint),
            'company' => [
                'name' => (string) $company->name,
            ],
            'branch' => [
                'name' => (string) $branch->name,
            ],
            'overview_url' => route('branch.quick-bilty-search.show', [$lr], absolute: false),
        ];
    }

    private function matchHint(
        LorryReceipt $lr,
        string $query,
        bool $includeInvoiceHint,
        bool $includeChallanHint,
    ): ?string {
        $q = mb_strtolower(trim($query));
        if ($q === '' || str_contains(mb_strtolower((string) $lr->lr_number), $q)) {
            return null;
        }

        foreach ($this->relatedVehicleNumbers($lr) as $vehicleNumber) {
            if (str_contains(mb_strtolower($vehicleNumber), $q)) {
                return 'Vehicle '.$vehicleNumber;
            }
        }

        foreach ([$lr->billingCustomer, $lr->consignor, $lr->consignee] as $party) {
            $name = (string) ($party !== null ? $party->name : '');
            if ($name !== '' && str_contains(mb_strtolower($name), $q)) {
                return $name;
            }
        }

        if ($includeInvoiceHint && $lr->relationLoaded('brokerInvoiceLines')) {
            foreach ($lr->brokerInvoiceLines as $line) {
                if ($line->deleted_at !== null) {
                    continue;
                }
                $invoice = $line->brokerInvoice;
                if ($invoice === null || $invoice->deleted_at !== null) {
                    continue;
                }
                foreach ([(string) $invoice->invoice_number, (string) ($invoice->manual_invoice_number ?? '')] as $number) {
                    if ($number !== '' && str_contains(mb_strtolower($number), $q)) {
                        return 'Invoice '.$number;
                    }
                }
            }
        }

        if ($includeChallanHint && $lr->relationLoaded('partloadChallanLines')) {
            foreach ($lr->partloadChallanLines as $line) {
                if ($line->deleted_at !== null) {
                    continue;
                }
                $challan = $line->challan;
                if ($challan === null || $challan->deleted_at !== null) {
                    continue;
                }
                $challanNumber = (string) $challan->challan_number;
                if ($challanNumber !== '' && str_contains(mb_strtolower($challanNumber), $q)) {
                    return 'Challan '.$challanNumber;
                }
                $main = $challan->mainChallan;
                $mainNumber = (string) ($main !== null ? $main->main_challan_number : '');
                if ($main !== null && $main->deleted_at === null && $mainNumber !== '' && str_contains(mb_strtolower($mainNumber), $q)) {
                    return 'Main challan '.$mainNumber;
                }
            }
        }

        return 'Related record';
    }

    /**
     * @return list<string>
     */
    private function relatedVehicleNumbers(LorryReceipt $lr): array
    {
        $numbers = [];
        $push = function (?string $registration) use (&$numbers): void {
            $value = trim((string) $registration);
            if ($value !== '' && ! in_array($value, $numbers, true)) {
                $numbers[] = $value;
            }
        };

        $push($lr->vehicle?->deleted_at === null ? $lr->vehicle?->registration_number : null);
        $push($lr->trip?->deleted_at === null ? $lr->trip?->vehicle?->registration_number : null);
        $push($lr->linkedTrip?->deleted_at === null ? $lr->linkedTrip?->vehicle?->registration_number : null);
        $push($lr->lorryHire?->deleted_at === null ? $lr->lorryHire?->vehicle?->registration_number : null);

        if ($lr->relationLoaded('partloadChallanLines')) {
            foreach ($lr->partloadChallanLines as $line) {
                $challan = $line->challan;
                $push($challan?->vehicle?->registration_number);
                $push($challan?->mainChallan?->vehicle?->registration_number);
            }
        }

        return $numbers;
    }

    private function businessModelLabel(LrWorkflowContext $context): string
    {
        return match ($context) {
            LrWorkflowContext::Broker => 'Broker',
            LrWorkflowContext::OwnFleet => 'OwnFleet',
            LrWorkflowContext::Partload => 'Partload',
        };
    }
}
