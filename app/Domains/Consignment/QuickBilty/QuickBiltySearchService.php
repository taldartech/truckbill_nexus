<?php

declare(strict_types=1);

namespace App\Domains\Consignment\QuickBilty;

use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Tenant-scoped Quick Bilty search across entitled workflow contexts.
 */
final class QuickBiltySearchService
{
    public function __construct(
        private readonly LorryReceiptService $lorryReceipts = new LorryReceiptService,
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
        if ($q === '') {
            return [];
        }

        $paginator = $this->lorryReceipts->search(
            company: $company,
            branch: $branch,
            query: null,
            lrNumber: $q,
            workflowContexts: $contexts,
            perPage: max(1, min($limit, 50)),
            sortBy: 'lr_date',
            sortDir: 'desc',
        );

        /** @var Collection<int, LorryReceipt> $items */
        $items = collect($paginator->items());

        $exact = $this->findExact($company, $branch, $contexts, $q);
        if ($exact instanceof LorryReceipt && ! $items->contains(fn (LorryReceipt $lr): bool => $lr->id === $exact->id)) {
            $items = $items->prepend($exact);
        }

        $normalized = mb_strtolower($q);
        $sorted = $items->sortByDesc(function (LorryReceipt $lr) use ($normalized): int {
            $number = mb_strtolower((string) $lr->lr_number);

            return $number === $normalized ? 2 : (str_contains($number, $normalized) ? 1 : 0);
        })->values();

        return $sorted->map(fn (LorryReceipt $lr): array => $this->mapHit($lr, $company, $branch))->all();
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
    public function mapHit(LorryReceipt $lr, Company $company, Branch $branch): array
    {
        $context = $lr->workflow_context instanceof LrWorkflowContext
            ? $lr->workflow_context
            : LrWorkflowContext::from((string) $lr->workflow_context);
        $status = $lr->status instanceof LrStatus
            ? $lr->status
            : LrStatus::from((string) $lr->status);

        return [
            'id' => (string) $lr->id,
            'lr_number' => (string) $lr->lr_number,
            'lr_date' => $lr->lr_date?->toDateString(),
            'workflow_context' => $context->value,
            'business_model' => $this->businessModelLabel($context),
            'status_label' => $context === LrWorkflowContext::Partload
                ? $status->partloadLabel()
                : $status->label(),
            'company' => [
                'name' => (string) $company->name,
            ],
            'branch' => [
                'name' => (string) $branch->name,
            ],
            'overview_url' => route('branch.quick-bilty-search.show', [$lr], absolute: false),
        ];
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
