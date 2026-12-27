<?php

declare(strict_types=1);

namespace App\Domains\Company;

use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Dashboard view filters. Owner company/branch filters never change session panel context.
 */
final readonly class DashboardFilter
{
    public const PRODUCT_ALL = 'all';

    public function __construct(
        public DashboardPeriod $period,
        public string $product,
        public ?string $companyId,
        public ?string $branchId,
    ) {}

    public static function fromRequest(Request $request, ?Company $company = null, bool $ownerPanel = false): self
    {
        $product = $request->string('product')->toString() ?: self::PRODUCT_ALL;
        if (! in_array($product, [self::PRODUCT_ALL, 'broker', 'ownfleet', 'partload'], true)) {
            $product = self::PRODUCT_ALL;
        }

        $companyId = null;
        $branchId = null;
        if ($ownerPanel) {
            $companyId = $request->string('filter_company')->toString() ?: null;
            $branchId = $request->string('filter_branch')->toString() ?: null;
        }

        return new self(
            DashboardPeriod::fromRequest($request, $company),
            $product,
            $companyId,
            $branchId,
        );
    }

    /**
     * @param  list<string>  $entitled
     * @return list<string>
     */
    public function workflowContexts(array $entitled): array
    {
        $wanted = match ($this->product) {
            'broker' => LrWorkflowContext::Broker->value,
            'ownfleet' => LrWorkflowContext::OwnFleet->value,
            'partload' => LrWorkflowContext::Partload->value,
            default => null,
        };

        if ($wanted === null) {
            return $entitled;
        }

        return in_array($wanted, $entitled, true) ? [$wanted] : [];
    }

    public function assertOwnerScope(User $owner): void
    {
        if ($this->companyId !== null) {
            $owns = Company::query()
                ->whereKey($this->companyId)
                ->where('owner_user_id', $owner->id)
                ->whereNull('deleted_at')
                ->exists();
            if (! $owns) {
                abort(403, 'Company filter is not authorized.');
            }
        }

        if ($this->branchId === null) {
            return;
        }

        $branch = Branch::query()
            ->whereKey($this->branchId)
            ->whereNull('deleted_at')
            ->first();
        if (! $branch instanceof Branch) {
            abort(403, 'Branch filter is not authorized.');
        }

        $ownsBranch = Company::query()
            ->whereKey($branch->company_id)
            ->where('owner_user_id', $owner->id)
            ->whereNull('deleted_at')
            ->exists();
        if (! $ownsBranch) {
            abort(403, 'Branch filter is not authorized.');
        }

        if ($this->companyId !== null && $branch->company_id !== $this->companyId) {
            abort(403, 'Branch filter is not authorized.');
        }
    }

    /**
     * @return array{period: array{key: string, label: string, from: string, to: string}, product: string, company_id: string|null, branch_id: string|null}
     */
    public function toArray(): array
    {
        return [
            'period' => $this->period->toArray(),
            'product' => $this->product,
            'company_id' => $this->companyId,
            'branch_id' => $this->branchId,
        ];
    }
}
