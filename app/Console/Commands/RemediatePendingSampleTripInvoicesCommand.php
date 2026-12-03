<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Tax\CustomerTaxInvoicePresentation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\TripInvoice;
use Illuminate\Console\Command;

/**
 * Safely upgrades legacy trip invoices stuck in pending_sample when GST snapshots qualify.
 */
final class RemediatePendingSampleTripInvoicesCommand extends Command
{
    protected $signature = 'trip-invoices:remediate-pending-sample
        {--dry-run : Report candidates without persisting changes}
        {--company= : Limit to one company UUID}';

    protected $description = 'Upgrade pending_sample OwnFleet trip invoices when immutable tax snapshots are production-ready';

    public function handle(CustomerTaxInvoicePresentation $presentation): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $companyId = $this->option('company');

        $query = TripInvoice::query()
            ->where('workflow_state', 'pending_sample')
            ->whereNull('deleted_at');

        if (is_string($companyId) && $companyId !== '') {
            $query->where('company_id', $companyId);
        }

        $upgraded = 0;
        $skipped = 0;

        $query->orderBy('invoice_date')->chunkById(50, function ($invoices) use ($presentation, $dryRun, &$upgraded, &$skipped): void {
            foreach ($invoices as $invoice) {
                /** @var TripInvoice $invoice */
                $company = Company::query()->whereKey($invoice->company_id)->first();
                $branch = Branch::query()->whereKey($invoice->branch_id)->first();
                if ($company === null || $branch === null) {
                    $skipped++;

                    continue;
                }

                $banner = $presentation->printBanner(
                    $company,
                    $branch,
                    isPreview: false,
                    documentStatus: $invoice->status->value,
                    gstRateSnapshot: is_array($invoice->gst_rate_snapshot) ? $invoice->gst_rate_snapshot : null,
                    workflowState: $invoice->workflow_state,
                );

                if ($banner !== null) {
                    $skipped++;
                    $this->line("Skip {$invoice->invoice_number} ({$invoice->id}): {$banner}");

                    continue;
                }

                if ($dryRun) {
                    $this->info("[dry-run] Would upgrade {$invoice->invoice_number} ({$invoice->id})");
                    $upgraded++;

                    continue;
                }

                $invoice->forceFill(['workflow_state' => 'issued'])->save();
                $this->info("Upgraded {$invoice->invoice_number} ({$invoice->id})");
                $upgraded++;
            }
        });

        $this->info(($dryRun ? 'Candidates' : 'Upgraded').": {$upgraded}; skipped: {$skipped}");

        return self::SUCCESS;
    }
}
