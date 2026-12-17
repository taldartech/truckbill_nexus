<?php

namespace Database\Seeders\Demo;

use App\Domains\Broker\Delivery\BrokerDeliveryService;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\OwnerCatalogueItem;
use App\Models\Party;
use App\Models\Station;
use App\Models\TransporterVoucher;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

class DemoBrokerSeeder extends Seeder
{
    private const SEED = 202612163;

    public function run(): void
    {
        // Standalone fallback is a no-op; use runWithContext($context) from DemoTwoMonthDashboardSeeder.
    }

    /**
     * Seed 2 months of deterministic Broker bilties, lorry hires, advances, and voucher settlements.
     *
     * @param  array<string, mixed>  $context
     * @return array{
     *     lorry_receipts: list<LorryReceipt>,
     *     lorry_hires: list<LorryHire>,
     *     vouchers: list<TransporterVoucher>,
     *     summary: array{
     *         lorry_receipts: int,
     *         awaiting_hire: int,
     *         cancelled: int,
     *         delivered_unbilled: int,
     *         lorry_hires: int,
     *         vouchers: int
     *     }
     * }
     */
    public function runWithContext(array $context): array
    {
        mt_srand(self::SEED);

        $lorryReceipts = app(LorryReceiptService::class);
        $lorryHires = app(LorryHireService::class);
        $vouchers = app(TransporterVoucherService::class);
        $deliveries = app(BrokerDeliveryService::class);
        $capabilities = app(CompanyCapabilityResolver::class);

        $today = CarbonImmutable::today();
        $windowStart = $today->subMonthNoOverflow()->startOfMonth();
        $totalDays = max(1, $windowStart->diffInDays($today));

        $createdLrs = [];
        $createdHires = [];
        $createdVouchers = [];
        $awaitingHireCount = 0;
        $cancelledCount = 0;
        $deliveredUnbilledCount = 0;

        $companyEntries = $context['companies'] ?? [];

        foreach ($companyEntries as $companyKey => $entry) {
            $company = $entry['company'] ?? ($entry instanceof Company ? $entry : null);
            if (! $company instanceof Company) {
                continue;
            }

            if (! $capabilities->allowsRead($company, CompanyCapabilities::BROKER_LR)) {
                continue;
            }

            $entryArr = is_array($entry) ? $entry : [];

            $actor = $this->resolveActor($company, $entryArr);
            if ($actor === null) {
                continue;
            }

            $branches = $this->resolveBranches($company, $entryArr);
            $transporters = $this->resolveParties($company, $entryArr, 'transporters', 'transporter');
            $vehicles = $this->resolveVehicles($company, $entryArr);
            $stations = $this->resolveStations($company, $entryArr);
            $goodsItem = $this->resolveCatalogueItem($company, $entryArr, 'goods');
            $packageItem = $this->resolveCatalogueItem($company, $entryArr, 'package');

            if (empty($transporters) || empty($vehicles) || count($stations) < 2 || $goodsItem === null || $packageItem === null) {
                continue;
            }

            $bankAccount = $this->resolveAccount($company, $entryArr, 'bank');
            $cashAccount = $this->resolveAccount($company, $entryArr, 'cash');

            foreach ($branches as $branchIndex => $branch) {
                $customers = $this->resolveParties($company, $entryArr, 'customers', 'customer', $branch);
                if (empty($customers)) {
                    continue;
                }
                TenantContextHolder::inject(new TenantContext(
                    companyId: $company->id,
                    branchId: $branch->id,
                    ownerId: (string) $company->owner_user_id,
                ));

                try {
                // Scenarios per branch across the 2-month window:
                // 0..1: awaiting hire (pending, no LorryHire)
                // 2: cancelled
                // 3..12: 10 hired bilties covering high (2), normal (4), low (2), break_even (1), loss (1)
                //        with 6 delivered-unbilled, 4 in_progress, plus advances & voucher settlements.
                $scenarios = [
                    ['type' => 'awaiting_hire', 'margin' => null, 'day_offset' => 2],
                    ['type' => 'awaiting_hire', 'margin' => null, 'day_offset' => $totalDays - 1],
                    ['type' => 'cancelled', 'margin' => null, 'day_offset' => 5],
                    ['type' => 'delivered', 'margin' => 'high', 'day_offset' => 3, 'voucher' => 'settled'],
                    ['type' => 'delivered', 'margin' => 'high', 'day_offset' => 10, 'voucher' => 'settled'],
                    ['type' => 'delivered', 'margin' => 'normal', 'day_offset' => 14, 'voucher' => 'partial'],
                    ['type' => 'delivered', 'margin' => 'normal', 'day_offset' => 18, 'voucher' => 'settled'],
                    ['type' => 'delivered', 'margin' => 'low', 'day_offset' => 22, 'voucher' => 'advance_only'],
                    ['type' => 'delivered', 'margin' => 'break_even', 'day_offset' => 26, 'voucher' => 'settled'],
                    ['type' => 'in_progress', 'margin' => 'normal', 'day_offset' => max(1, $totalDays - 8), 'voucher' => 'advance_only'],
                    ['type' => 'in_progress', 'margin' => 'normal', 'day_offset' => max(1, $totalDays - 5), 'voucher' => 'pending_advance'],
                    ['type' => 'in_progress', 'margin' => 'low', 'day_offset' => max(1, $totalDays - 3), 'voucher' => 'advance_only'],
                    ['type' => 'in_progress', 'margin' => 'loss', 'day_offset' => max(1, $totalDays - 2), 'voucher' => 'advance_only'],
                ];

                foreach ($scenarios as $idx => $scenario) {
                    $lrDate = $windowStart->addDays(min($totalDays, (int) $scenario['day_offset']));
                    $marker = sprintf('demo-broker:%s:%s:%d', (string) $companyKey, $branch->id, $idx);

                    $existing = LorryReceipt::query()
                        ->where('company_id', $company->id)
                        ->where('branch_id', $branch->id)
                        ->where('external_gr_number', $marker)
                        ->whereNull('deleted_at')
                        ->first();

                    if ($existing !== null) {
                        $createdLrs[] = $existing;
                        continue;
                    }

                    $customer = $customers[$idx % count($customers)];
                    $consignor = $customers[($idx + 1) % count($customers)];
                    $consignee = $customers[($idx + 2) % count($customers)];
                    $transporter = $transporters[$idx % count($transporters)];
                    $vehicle = $vehicles[$idx % count($vehicles)];
                    $fromStation = $stations[$idx % count($stations)];
                    $toStation = $stations[($idx + 1) % count($stations)];

                    $customerFreight = (float) (12000 + (($idx + $branchIndex) * 1500));

                    $lr = $lorryReceipts->create($company, $branch, $actor, [
                        'workflow_context' => LrWorkflowContext::Broker->value,
                        'vehicle_id' => $vehicle->id,
                        'billing_customer_party_id' => $customer->id,
                        'intended_payee_type' => 'agency',
                        'intended_payee_party_id' => $transporter->id,
                        'number_mode' => 'auto',
                        'lr_date' => $lrDate->toDateString(),
                        'from_station_id' => $fromStation->id,
                        'to_station_id' => $toStation->id,
                        'from_text' => $fromStation->name,
                        'to_text' => $toStation->name,
                        'external_gr_number' => $marker,
                        'consignor_party_id' => $consignor->id,
                        'consignee_party_id' => $consignee->id,
                        'goods' => [
                            [
                                'goods_type_id' => $goodsItem->id,
                                'package_type_id' => $packageItem->id,
                                'goods_description' => 'Demo Broker Goods #'.($idx + 1),
                                'package_count' => 15 + $idx,
                                'actual_weight' => 800 + ($idx * 50),
                                'charged_weight' => 800 + ($idx * 50),
                                'freight_rate_type' => FreightRateType::FixedAmount->value,
                                'freight_rate' => $customerFreight,
                            ],
                        ],
                    ]);

                    $createdLrs[] = $lr;

                    if ($scenario['type'] === 'awaiting_hire') {
                        $awaitingHireCount++;
                        continue;
                    }

                    if ($scenario['type'] === 'cancelled') {
                        $lr->forceFill([
                            'status' => LrStatus::Cancelled,
                            'cancelled_at' => $lrDate->addHours(4),
                            'cancellation_remark' => 'Demo broker cancellation',
                        ])->save();
                        $cancelledCount++;
                        continue;
                    }

                    // Create LorryHire with target profit margin
                    $hireFreight = $this->hireFreightForMargin($customerFreight, (string) $scenario['margin']);
                    $goodsLines = $this->buildGoodsLines($lr, $hireFreight);

                    $hire = $lorryHires->createFromLorryReceipt($lr, $actor, [
                        'transporter_party_id' => $transporter->id,
                        'goods_lines' => $goodsLines,
                    ]);
                    $createdHires[] = $hire;

                    // Create Advances & Voucher Settlements
                    $voucherMode = $scenario['voucher'] ?? 'advance_only';
                    $advanceAmount = round($hireFreight * 0.30, 2);

                    if ($advanceAmount > 0 && ($cashAccount !== null || $bankAccount !== null)) {
                        $advAccount = ($idx % 2 === 0 && $cashAccount !== null) ? $cashAccount : ($bankAccount ?? $cashAccount);
                        $advPaymentMode = ($advAccount?->id === $cashAccount?->id)
                            ? VoucherPaymentMode::Cash
                            : VoucherPaymentMode::Bank;

                        $advanceVoucher = $vouchers->createForLorryHire($hire->fresh(), $actor, [
                            'voucher_date' => $lrDate->toDateString(),
                            'amount' => number_format($advanceAmount, 2, '.', ''),
                            'payment_type' => VoucherPaymentType::Advance->value,
                            'payment_mode' => $advPaymentMode->value,
                            'bank_cash_account_id' => $advAccount?->id,
                            'remark' => 'Demo advance for '.$marker,
                        ]);

                        if ($voucherMode !== 'pending_advance') {
                            $vouchers->transitionStatus($advanceVoucher, $actor, VoucherStatus::Paid, [
                                'bank_cash_account_id' => $advAccount?->id,
                            ]);
                        }
                        $createdVouchers[] = $advanceVoucher->fresh();
                    }

                    if ($voucherMode === 'partial' && $bankAccount !== null) {
                        $partialAmount = round($hireFreight * 0.35, 2);
                        $partialVoucher = $vouchers->createForLorryHire($hire->fresh(), $actor, [
                            'voucher_date' => $lrDate->addDays(2)->toDateString(),
                            'amount' => number_format($partialAmount, 2, '.', ''),
                            'payment_type' => VoucherPaymentType::Partial->value,
                            'payment_mode' => VoucherPaymentMode::Bank->value,
                            'bank_cash_account_id' => $bankAccount->id,
                            'remark' => 'Demo partial settlement for '.$marker,
                        ]);
                        $vouchers->transitionStatus($partialVoucher, $actor, VoucherStatus::Paid, [
                            'bank_cash_account_id' => $bankAccount->id,
                        ]);
                        $createdVouchers[] = $partialVoucher->fresh();
                    } elseif ($voucherMode === 'settled' && $bankAccount !== null) {
                        $freshHire = $hire->fresh();
                        $remaining = (float) $freshHire->outstanding_amount;
                        if ($remaining > 0) {
                            $finalVoucher = $vouchers->createForLorryHire($freshHire, $actor, [
                                'voucher_date' => $lrDate->addDays(3)->toDateString(),
                                'amount' => number_format($remaining, 2, '.', ''),
                                'payment_type' => VoucherPaymentType::Final->value,
                                'payment_mode' => VoucherPaymentMode::Bank->value,
                                'bank_cash_account_id' => $bankAccount->id,
                                'remark' => 'Demo final settlement for '.$marker,
                            ]);
                            $vouchers->transitionStatus($finalVoucher, $actor, VoucherStatus::Paid, [
                                'bank_cash_account_id' => $bankAccount->id,
                            ]);
                            $createdVouchers[] = $finalVoucher->fresh();
                        }
                    }

                    if ($scenario['type'] === 'delivered') {
                        $deliveryDate = min($today, $lrDate->addDays(2));
                        $deliveries->recordDelivery($lr->fresh(), $actor, [
                            'delivery_date' => $deliveryDate->toDateString(),
                        ]);
                        $deliveredUnbilledCount++;
                    }
                }
                } finally {
                    TenantContextHolder::clear();
                }
            }
        }

        return [
            'lorry_receipts' => $createdLrs,
            'lorry_hires' => $createdHires,
            'vouchers' => $createdVouchers,
            'summary' => [
                'lorry_receipts' => count($createdLrs),
                'awaiting_hire' => $awaitingHireCount,
                'cancelled' => $cancelledCount,
                'delivered_unbilled' => $deliveredUnbilledCount,
                'lorry_hires' => count($createdHires),
                'vouchers' => count($createdVouchers),
            ],
        ];
    }

    private function hireFreightForMargin(float $customerFreight, string $margin): float
    {
        $ratio = match ($margin) {
            'high' => 0.70,
            'normal' => 0.85,
            'low' => 0.95,
            'break_even' => 1.00,
            'loss' => 1.10,
            default => 0.85,
        };

        return round($customerFreight * $ratio, 2);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildGoodsLines(LorryReceipt $lr, float $hireFreight): array
    {
        $lr->loadMissing('goodsRows');
        $lines = [];
        $rows = $lr->goodsRows;
        $count = $rows->count();

        foreach ($rows as $index => $row) {
            $lineAmount = $index === 0 ? $hireFreight : 0.0;
            if ($count > 1 && $index < $count - 1) {
                $lineAmount = round($hireFreight / $count, 2);
            }

            $lines[] = [
                'lr_goods_row_id' => (string) $row->id,
                'rate_type' => FreightRateType::FixedAmount->value,
                'rate' => number_format($lineAmount, 2, '.', ''),
                'is_fixed_amount' => true,
            ];
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function resolveActor(Company $company, array $entry): ?User
    {
        if (isset($entry['owner']) && $entry['owner'] instanceof User) {
            return $entry['owner'];
        }
        if (isset($entry['users'][0]) && $entry['users'][0] instanceof User) {
            return $entry['users'][0];
        }

        return User::query()->find($company->owner_user_id);
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return list<Branch>
     */
    private function resolveBranches(Company $company, array $entry): array
    {
        if (! empty($entry['branches']) && is_array($entry['branches'])) {
            return array_values(array_filter($entry['branches'], fn ($b) => $b instanceof Branch));
        }

        return $company->branches()->whereNull('deactivated_at')->orderBy('created_at')->get()->all();
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return list<Party>
     */
    private function resolveParties(Company $company, array $entry, string $key, string $fallbackRole, ?Branch $branch = null): array
    {
        $list = $entry['masters'][$key] ?? $entry[$key] ?? [];
        if (! empty($list) && is_array($list)) {
            return array_values(array_filter($list, fn ($p) => $p instanceof Party));
        }

        return Party::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->when($branch !== null, fn ($q) => $q->where(fn ($sub) => $sub->where('branch_id', $branch->id)->orWhereNull('branch_id')))
            ->whereHas('roles', fn ($q) => $q->where('role', $fallbackRole))
            ->limit(5)
            ->get()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return list<Vehicle>
     */
    private function resolveVehicles(Company $company, array $entry): array
    {
        $list = $entry['masters']['hired_vehicles'] ?? $entry['masters']['vehicles'] ?? $entry['vehicles'] ?? [];
        if (! empty($list) && is_array($list)) {
            return array_values(array_filter($list, fn ($v) => $v instanceof Vehicle));
        }

        return Vehicle::query()
            ->where('company_id', $company->id)
            ->where('ownership', 'market')
            ->whereNull('deleted_at')
            ->limit(5)
            ->get()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return list<Station>
     */
    private function resolveStations(Company $company, array $entry): array
    {
        $list = $entry['masters']['stations'] ?? $entry['stations'] ?? [];
        if (! empty($list) && is_array($list)) {
            return array_values(array_filter($list, fn ($s) => $s instanceof Station));
        }

        return Station::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->limit(5)
            ->get()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function resolveCatalogueItem(Company $company, array $entry, string $type): ?OwnerCatalogueItem
    {
        $item = $entry['masters']['catalogues'][$type] ?? $entry['catalogues'][$type] ?? null;
        if ($item instanceof OwnerCatalogueItem) {
            return $item;
        }

        $catalogueType = $type === 'goods' ? 'goods_type' : 'package_type';

        return OwnerCatalogueItem::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->where('catalogue_type', $catalogueType)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function resolveAccount(Company $company, array $entry, string $kind): ?BankCashAccount
    {
        $list = $entry['masters'][$kind.'_accounts'] ?? $entry[$kind.'_accounts'] ?? [];
        if (! empty($list) && is_array($list) && $list[0] instanceof BankCashAccount) {
            return $list[0];
        }

        return BankCashAccount::query()
            ->where('company_id', $company->id)
            ->where('account_kind', $kind)
            ->first();
    }
}
