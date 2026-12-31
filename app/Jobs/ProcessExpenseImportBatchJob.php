<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseImportBatchStatus;
use App\Domains\OwnFleet\ExpenseImport\ExpenseImportCommitService;
use App\Models\Company;
use App\Models\ExpenseImportBatch;
use App\Models\User;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class ProcessExpenseImportBatchJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public int $uniqueFor = 360;

    /**
     * @param  list<string>  $confirmedDuplicateIds
     */
    public function __construct(
        private readonly string $batchId,
        private readonly int $actorId,
        private readonly array $confirmedDuplicateIds,
    ) {}

    public function uniqueId(): string
    {
        return $this->batchId;
    }

    public function handle(ExpenseImportCommitService $commit): void
    {
        $batch = ExpenseImportBatch::query()->find($this->batchId);
        $actor = User::query()->find($this->actorId);
        if ($batch === null || $actor === null) {
            return;
        }

        $company = Company::query()->findOrFail($batch->company_id);
        TenantContextHolder::set(new TenantContext(
            companyId: $company->id,
            branchId: $batch->branch_id,
            ownerId: (string) $company->owner_user_id,
        ));

        try {
            $commit->process($batch, $actor, $this->confirmedDuplicateIds);
        } catch (Throwable $e) {
            $batch->forceFill(['status' => ExpenseImportBatchStatus::Failed])->save();
            throw $e;
        } finally {
            TenantContextHolder::clear();
        }
    }

    public function failed(?Throwable $exception): void
    {
        ExpenseImportBatch::query()
            ->whereKey($this->batchId)
            ->where('status', ExpenseImportBatchStatus::Processing)
            ->update(['status' => ExpenseImportBatchStatus::Failed]);
    }
}
