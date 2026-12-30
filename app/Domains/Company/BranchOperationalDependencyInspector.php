<?php

namespace App\Domains\Company;

use App\Domains\Broker\Enums\BrokerDeliveryStatus;
use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Enums\LorryHireStatus;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Company\Exceptions\CompanyDomainException;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Domains\Partload\Enums\PartloadInwardLineStatus;
use App\Domains\Partload\Enums\PartloadMainChallanStatus;
use App\Models\Branch;
use App\Models\BrokerDelivery;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use App\Models\PartloadInwardLine;
use App\Models\PartloadMainChallan;
use App\Models\TransporterVoucher;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Unresolved operational work that still requires branch access to complete.
 *
 * Historical completed, cancelled, invoiced, delivered, and paid records do not block
 * deactivation. Soft-deleted rows are excluded by Eloquent SoftDeletes.
 */
final class BranchOperationalDependencyInspector
{
    private const RECORD_LIMIT_PER_TYPE = 8;

    public function __construct(
        private readonly CompanyAccessService $access = new CompanyAccessService,
    ) {}

    /**
     * @return array{
     *     blocked: bool,
     *     counts: array<string, int>,
     *     records: list<array{type: string, id: string, label: string, status: string, view_path: string|null}>,
     *     message: string|null
     * }
     */
    public function inspectBranch(Branch $branch, ?User $actor = null): array
    {
        $counts = [
            'active_trips' => $this->activeTrips($branch)->count(),
            'pending_bilties' => $this->openLorryReceipts($branch)->count(),
            'unresolved_lorry_hires' => $this->openLorryHires($branch)->count(),
            'pending_partload_challans' => $this->openPartloadChallans($branch)->count(),
            'pending_main_challans' => $this->openMainChallans($branch)->count(),
            'pending_deliveries' => $this->openDeliveries($branch)->count(),
            'pending_inward_lines' => $this->pendingInwardLines($branch)->count(),
            'pending_vouchers' => $this->openVouchers($branch)->count(),
            'draft_invoices' => $this->draftInvoices($branch)->count(),
        ];

        $blocked = array_sum($counts) > 0;
        $canView = $actor !== null && $this->canRevealBranchRecords($actor, $branch);

        return [
            'blocked' => $blocked,
            'counts' => $counts,
            'records' => $blocked ? $this->sampleRecords($branch, $canView) : [],
            'message' => $blocked ? $this->branchBlockMessage($counts) : null,
        ];
    }

    /**
     * @return array{
     *     blocked: bool,
     *     counts: array<string, int>,
     *     records: list<array{type: string, id: string, label: string, status: string, view_path: string|null}>,
     *     message: string|null,
     *     branches: list<array{id: string, name: string, status: string, message: string|null}>
     * }
     */
    public function inspectCompany(Company $company, ?User $actor = null): array
    {
        $branches = Branch::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get();

        $counts = [
            'active_trips' => 0,
            'pending_bilties' => 0,
            'unresolved_lorry_hires' => 0,
            'pending_partload_challans' => 0,
            'pending_main_challans' => 0,
            'pending_deliveries' => 0,
            'pending_inward_lines' => 0,
            'pending_vouchers' => 0,
            'draft_invoices' => 0,
        ];
        $records = [];
        $branchSummaries = [];

        foreach ($branches as $branch) {
            $inspection = $this->inspectBranch($branch, $actor);
            foreach ($inspection['counts'] as $key => $count) {
                $counts[$key] += $count;
            }
            if ($inspection['blocked']) {
                $branchSummaries[] = [
                    'id' => $branch->id,
                    'name' => $branch->name,
                    'status' => $branch->isActive() ? 'Active' : 'Deactivated',
                    'message' => $inspection['message'],
                ];
                foreach ($inspection['records'] as $record) {
                    $records[] = $record;
                }
            }
        }

        $blocked = array_sum($counts) > 0;

        return [
            'blocked' => $blocked,
            'counts' => $counts,
            'records' => array_slice($records, 0, 24),
            'message' => $blocked ? $this->companyBlockMessage($counts) : null,
            'branches' => $branchSummaries,
        ];
    }

    public function assertBranchCanBeDeactivated(Branch $branch): void
    {
        $inspection = $this->inspectBranch($branch);
        if ($inspection['blocked'] && $inspection['message'] !== null) {
            throw new CompanyDomainException($inspection['message']);
        }
    }

    public function assertCompanyCanBeDeactivated(Company $company): void
    {
        $inspection = $this->inspectCompany($company);
        if ($inspection['blocked'] && $inspection['message'] !== null) {
            throw new CompanyDomainException($inspection['message']);
        }
    }

    public function lockAndAssertAcceptsNewOperations(Branch $branch): Branch
    {
        $company = Company::query()
            ->whereKey($branch->company_id)
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->firstOrFail();

        if (! $company->isActive()) {
            throw new CompanyDomainException(
                'This company is deactivated. New transactions cannot be created.'
            );
        }

        $locked = Branch::query()
            ->whereKey($branch->id)
            ->where('company_id', $branch->company_id)
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->firstOrFail();

        if (! $locked->isActive()) {
            throw new CompanyDomainException(
                'This branch is deactivated. New transactions cannot be created. Complete or cancel existing work, or reactivate the branch.'
            );
        }

        return $locked;
    }

    /**
     * @param  array<string, int>  $counts
     */
    public function branchBlockMessage(array $counts): string
    {
        return 'This branch cannot be deactivated because it has '.$this->countPhrase($counts)
            .'. Please complete or cancel these transactions before deactivating the branch.';
    }

    /**
     * @param  array<string, int>  $counts
     */
    public function companyBlockMessage(array $counts): string
    {
        return 'This company cannot be deactivated because it has '.$this->countPhrase($counts)
            .'. Please complete or cancel these transactions before deactivating the company.';
    }

    /**
     * @return Builder<Trip>
     */
    private function activeTrips(Branch $branch): Builder
    {
        return Trip::query()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->whereIn('status', [TripStatus::Pending->value, TripStatus::InProgress->value]);
    }

    /**
     * @return Builder<LorryReceipt>
     */
    private function openLorryReceipts(Branch $branch): Builder
    {
        return LorryReceipt::query()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->whereIn('status', [LrStatus::Pending->value, LrStatus::InProgress->value]);
    }

    /**
     * @return Builder<LorryHire>
     */
    private function openLorryHires(Branch $branch): Builder
    {
        return LorryHire::query()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->whereIn('status', [LorryHireStatus::Pending->value, LorryHireStatus::Active->value]);
    }

    /**
     * @return Builder<PartloadChallan>
     */
    private function openPartloadChallans(Branch $branch): Builder
    {
        return PartloadChallan::query()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->whereIn('status', PartloadChallanStatus::openLoadingValues());
    }

    /**
     * @return Builder<PartloadMainChallan>
     */
    private function openMainChallans(Branch $branch): Builder
    {
        return PartloadMainChallan::query()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->where('status', PartloadMainChallanStatus::Created->value);
    }

    /**
     * @return Builder<BrokerDelivery>
     */
    private function openDeliveries(Branch $branch): Builder
    {
        return BrokerDelivery::query()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->whereIn('status', [BrokerDeliveryStatus::Pending->value, BrokerDeliveryStatus::MemoAssigned->value]);
    }

    /**
     * @return Builder<PartloadInwardLine>
     */
    private function pendingInwardLines(Branch $branch): Builder
    {
        return PartloadInwardLine::query()
            ->where('company_id', $branch->company_id)
            ->where('status', PartloadInwardLineStatus::Pending->value)
            ->whereHas('inwardRegister', function (Builder $register) use ($branch): void {
                $register->where('company_id', $branch->company_id)
                    ->where('branch_id', $branch->id)
                    ->whereNull('deleted_at');
            });
    }

    /**
     * @return Builder<TransporterVoucher>
     */
    private function openVouchers(Branch $branch): Builder
    {
        return TransporterVoucher::query()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->whereIn('status', [VoucherStatus::Pending->value, VoucherStatus::InProgress->value]);
    }

    /**
     * @return Builder<BrokerInvoice>
     */
    private function draftInvoices(Branch $branch): Builder
    {
        return BrokerInvoice::query()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->where('status', BrokerInvoiceStatus::Draft->value);
    }

    /**
     * @return list<array{type: string, id: string, label: string, status: string, view_path: string|null}>
     */
    private function sampleRecords(Branch $branch, bool $canView): array
    {
        $records = [];

        /** @var Collection<int, Trip> $trips */
        $trips = $this->activeTrips($branch)
            ->with(['lorryReceipt:id,lr_number', 'vehicle:id,registration_number'])
            ->orderBy('created_at')
            ->limit(self::RECORD_LIMIT_PER_TYPE)
            ->get(['id', 'lorry_receipt_id', 'vehicle_id', 'status']);

        foreach ($trips as $trip) {
            $bilty = $trip->lorryReceipt?->lr_number;
            $vehicle = $trip->vehicle?->registration_number;
            $records[] = [
                'type' => 'trip',
                'id' => $trip->id,
                'label' => trim('Trip'.($bilty ? ' · Bilty '.$bilty : '').($vehicle ? ' · '.$vehicle : '')),
                'status' => $trip->status->label(),
                'view_path' => $canView ? route('branch.trips.show', $trip, false) : null,
            ];
        }

        /** @var Collection<int, LorryReceipt> $bilties */
        $bilties = $this->openLorryReceipts($branch)
            ->orderBy('created_at')
            ->limit(self::RECORD_LIMIT_PER_TYPE)
            ->get(['id', 'lr_number', 'status']);

        foreach ($bilties as $bilty) {
            $records[] = [
                'type' => 'bilty',
                'id' => $bilty->id,
                'label' => 'Bilty No. '.$bilty->lr_number,
                'status' => $bilty->status->label(),
                'view_path' => $canView ? route('branch.lorry-receipts.show', $bilty, false) : null,
            ];
        }

        /** @var Collection<int, LorryHire> $hires */
        $hires = $this->openLorryHires($branch)
            ->orderBy('created_at')
            ->limit(self::RECORD_LIMIT_PER_TYPE)
            ->get(['id', 'hire_number', 'status']);

        foreach ($hires as $hire) {
            $records[] = [
                'type' => 'lorry_hire',
                'id' => $hire->id,
                'label' => 'Lorry Hire '.$hire->hire_number,
                'status' => ucfirst($hire->status->value),
                'view_path' => $canView ? route('branch.broker.lorry-hires.show', $hire, false) : null,
            ];
        }

        /** @var Collection<int, PartloadChallan> $challans */
        $challans = $this->openPartloadChallans($branch)
            ->orderBy('created_at')
            ->limit(self::RECORD_LIMIT_PER_TYPE)
            ->get(['id', 'challan_number', 'status']);

        foreach ($challans as $challan) {
            $records[] = [
                'type' => 'partload_challan',
                'id' => $challan->id,
                'label' => 'Partload Challan '.$challan->challan_number,
                'status' => $challan->status->label(),
                'view_path' => $canView ? route('branch.partload.challans.show', $challan, false) : null,
            ];
        }

        /** @var Collection<int, PartloadMainChallan> $mainChallans */
        $mainChallans = $this->openMainChallans($branch)
            ->orderBy('created_at')
            ->limit(self::RECORD_LIMIT_PER_TYPE)
            ->get(['id', 'main_challan_number', 'status']);

        foreach ($mainChallans as $mainChallan) {
            $records[] = [
                'type' => 'main_challan',
                'id' => $mainChallan->id,
                'label' => 'Main Challan '.$mainChallan->main_challan_number,
                'status' => $mainChallan->status->label(),
                'view_path' => $canView ? route('branch.partload.main-challans.show', $mainChallan, false) : null,
            ];
        }

        /** @var Collection<int, BrokerDelivery> $deliveries */
        $deliveries = $this->openDeliveries($branch)
            ->orderBy('created_at')
            ->limit(self::RECORD_LIMIT_PER_TYPE)
            ->get(['id', 'lorry_receipt_id', 'memo_number', 'status']);

        foreach ($deliveries as $delivery) {
            $records[] = [
                'type' => 'delivery',
                'id' => $delivery->id,
                'label' => 'Delivery'.($delivery->memo_number ? ' · Memo '.$delivery->memo_number : ''),
                'status' => ucfirst(str_replace('_', ' ', $delivery->status->value)),
                'view_path' => $canView && $delivery->lorry_receipt_id
                    ? route('branch.lorry-receipts.show', $delivery->lorry_receipt_id, false)
                    : ($canView ? route('branch.broker.deliveries.index', absolute: false) : null),
            ];
        }

        /** @var Collection<int, PartloadInwardLine> $inwardLines */
        $inwardLines = $this->pendingInwardLines($branch)
            ->orderBy('created_at')
            ->limit(self::RECORD_LIMIT_PER_TYPE)
            ->get(['id', 'partload_inward_register_id', 'gr_number', 'status']);

        foreach ($inwardLines as $line) {
            $records[] = [
                'type' => 'inward_line',
                'id' => $line->id,
                'label' => 'Inward GR '.($line->gr_number ?: $line->id),
                'status' => $line->status->label(),
                'view_path' => $canView
                    ? route('branch.partload.inwards.show', $line->partload_inward_register_id, false)
                    : null,
            ];
        }

        /** @var Collection<int, TransporterVoucher> $vouchers */
        $vouchers = $this->openVouchers($branch)
            ->orderBy('created_at')
            ->limit(self::RECORD_LIMIT_PER_TYPE)
            ->get(['id', 'status']);

        foreach ($vouchers as $voucher) {
            $records[] = [
                'type' => 'voucher',
                'id' => $voucher->id,
                'label' => 'Transporter Voucher',
                'status' => $voucher->status->label(),
                'view_path' => $canView ? route('branch.broker.vouchers.show', $voucher, false) : null,
            ];
        }

        /** @var Collection<int, BrokerInvoice> $invoices */
        $invoices = $this->draftInvoices($branch)
            ->orderBy('created_at')
            ->limit(self::RECORD_LIMIT_PER_TYPE)
            ->get(['id', 'invoice_number', 'manual_invoice_number', 'status']);

        foreach ($invoices as $invoice) {
            $number = $invoice->invoice_number ?: $invoice->manual_invoice_number;
            $records[] = [
                'type' => 'invoice',
                'id' => $invoice->id,
                'label' => 'Draft Invoice'.($number ? ' '.$number : ''),
                'status' => ucfirst($invoice->status->value),
                'view_path' => $canView ? route('branch.broker.invoices.show', $invoice, false) : null,
            ];
        }

        return $records;
    }

    private function canRevealBranchRecords(User $actor, Branch $branch): bool
    {
        $company = Company::query()->find($branch->company_id);
        if ($company === null) {
            return false;
        }

        return $this->access->canAccessBranch($actor, $company, $branch);
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function countPhrase(array $counts): string
    {
        $labels = [
            'active_trips' => ['active trip', 'active trips'],
            'pending_bilties' => ['pending bilty', 'pending bilties'],
            'unresolved_lorry_hires' => ['unresolved lorry hire', 'unresolved lorry hires'],
            'pending_partload_challans' => ['pending Partload challan', 'pending Partload challans'],
            'pending_main_challans' => ['pending Main Challan', 'pending Main Challans'],
            'pending_deliveries' => ['pending delivery', 'pending deliveries'],
            'pending_inward_lines' => ['pending forwarding/inward line', 'pending forwarding/inward lines'],
            'pending_vouchers' => ['unpaid transporter voucher', 'unpaid transporter vouchers'],
            'draft_invoices' => ['draft invoice', 'draft invoices'],
        ];

        $parts = [];
        foreach ($labels as $key => [$singular, $plural]) {
            $count = $counts[$key] ?? 0;
            if ($count < 1) {
                continue;
            }
            $parts[] = $count.' '.($count === 1 ? $singular : $plural);
        }

        if ($parts === []) {
            return 'unresolved operational transactions';
        }

        if (count($parts) === 1) {
            return $parts[0];
        }

        $last = array_pop($parts);

        return implode(', ', $parts).' and '.$last;
    }
}
