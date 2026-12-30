<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Broker\Delivery\BrokerDeliveryService;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptOperationalStatusService;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Enquiry\EnquiryService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\OwnFleet\Driver\DriverAdvanceService;
use App\Domains\OwnFleet\GeneralExpense\GeneralExpenseService;
use App\Domains\OwnFleet\Trip\OwnFleetBiltyTripOrchestrator;
use App\Domains\OwnFleet\Trip\TripExpenseService;
use App\Domains\OwnFleet\Trip\TripMovementService;
use App\Domains\OwnFleet\Trip\TripService;
use App\Domains\OwnFleetAssets\Batteries\BatteryService;
use App\Domains\OwnFleetAssets\Documents\VehicleDocumentService;
use App\Domains\OwnFleetAssets\Documents\VehicleDocumentTypeService;
use App\Domains\OwnFleetAssets\Enums\BatteryStatus;
use App\Domains\OwnFleetAssets\Enums\SparePartClassification;
use App\Domains\OwnFleetAssets\Enums\TyreStatus;
use App\Domains\OwnFleetAssets\Inventory\FleetStoreService;
use App\Domains\OwnFleetAssets\Inventory\InventoryPurchaseService;
use App\Domains\OwnFleetAssets\Inventory\SparePartService;
use App\Domains\OwnFleetAssets\Inventory\StockLedgerService;
use App\Domains\OwnFleetAssets\Maintenance\MaintenanceMasterService;
use App\Domains\OwnFleetAssets\Maintenance\VehicleMaintenanceService;
use App\Domains\OwnFleetAssets\Tyres\TyreService;
use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Delivery\PartloadDeliveryReceiptService;
use App\Domains\Partload\Enums\PartloadDeliveryPaymentMode;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Enums\PartloadInwardDisposition;
use App\Domains\Partload\Inward\PartloadInwardService;
use App\Domains\Partload\MainChallan\PartloadMainChallanService;
use App\Models\BankCashAccount;
use App\Models\Battery;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\DriverAdvanceEntry;
use App\Models\Enquiry;
use App\Models\FleetStore;
use App\Models\GeneralExpense;
use App\Models\InventoryPurchase;
use App\Models\LorryReceipt;
use App\Models\OwnerCatalogueItem;
use App\Models\PartloadChallan;
use App\Models\PartloadDeliveryReceipt;
use App\Models\PartloadInwardLine;
use App\Models\PartloadInwardRegister;
use App\Models\PartloadMainChallan;
use App\Models\Party;
use App\Models\PaymentMode;
use App\Models\SparePart;
use App\Models\Station;
use App\Models\StockMovement;
use App\Models\TransporterVoucher;
use App\Models\Trip;
use App\Models\TripExpense;
use App\Models\Tyre;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\VehicleMaintenanceRecord;
use App\Support\Money\DecimalMoney;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Operational fixtures for WorkflowDemoCompanySeeder.
 *
 * Invoked only from that seeder. Uses domain services so accounting, outstanding,
 * and dashboards derive from real postings.
 */
class WorkflowDemoOperationsSeeder extends Seeder
{
    public function run(): void
    {
        throw new RuntimeException('Run WorkflowDemoCompanySeeder; operational fixtures are created by that command.');
    }

    public function seedCompany(User $owner, Company $company, Branch $branch, string $module): void
    {
        match ($module) {
            'broker' => $this->seedBroker($owner, $company, $branch),
            'partload' => $this->seedPartload($owner, $company, $branch),
            'ownfleet' => $this->seedOwnFleet($owner, $company, $branch),
            default => throw new RuntimeException('Unknown workflow demo module '.$module.'.'),
        };
    }

    private function seedBroker(User $owner, Company $company, Branch $branch): void
    {
        $ctx = $this->context($owner, $company, $branch, 'broker');
        $prefix = $this->prefix($company);
        $enquiries = app(EnquiryService::class);
        $lorryReceipts = app(LorryReceiptService::class);
        $hires = app(LorryHireService::class);
        $vouchers = app(TransporterVoucherService::class);
        $deliveries = app(BrokerDeliveryService::class);
        $invoices = app(FtlInvoiceService::class);
        $payments = app(BrokerInvoiceService::class);

        foreach ([80, 45, 12, 3, 0] as $index => $daysAgo) {
            $marker = $prefix.':enquiry:'.($index + 1);
            if (Enquiry::query()->where('company_id', $company->id)->where('instructions', $marker)->exists()) {
                continue;
            }

            $from = $ctx['stations'][$index % 4];
            $to = $ctx['stations'][($index + 1) % 4];
            $enquiries->createManual($company, $branch, $owner, [
                'customer_party_id' => $ctx['customers'][$index]->id,
                'enquiry_date' => $this->date($daysAgo),
                'from_state_id' => (string) $from->state_id,
                'from_city_id' => (string) $from->city_id,
                'to_state_id' => (string) $to->state_id,
                'to_city_id' => (string) $to->city_id,
                'vehicle_type_id' => $ctx['truck']->id,
                'vehicle_quantity' => 1,
                'expected_loading_date' => $this->date(max(0, $daysAgo - 2)),
                'instructions' => $marker,
                'goods_type_id' => $ctx['goods']->id,
                'weight_mt' => (string) (8 + $index),
            ]);
        }

        $receipts = [];
        for ($i = 1; $i <= 12; $i++) {
            $marker = $prefix.':broker-lr:'.$i;
            $existing = LorryReceipt::query()
                ->where('company_id', $company->id)
                ->where('external_gr_number', $marker)
                ->whereNull('deleted_at')
                ->first();
            if ($existing !== null) {
                $receipts[$i] = $existing;

                continue;
            }

            $vehicle = $ctx['vehicles'][($i - 1) % count($ctx['vehicles'])];
            $receipts[$i] = $lorryReceipts->create($company, $branch, $owner, [
                'workflow_context' => LrWorkflowContext::Broker->value,
                'vehicle_id' => $vehicle->id,
                'driver_party_id' => $vehicle->primary_driver_party_id,
                'billing_customer_party_id' => $ctx['customers'][($i - 1) % 10]->id,
                'intended_payee_type' => 'owner',
                'intended_payee_party_id' => $vehicle->owner_party_id,
                'number_mode' => 'auto',
                'lr_date' => $this->date($this->spreadDays($i, 12)),
                'from_text' => $ctx['stations'][($i - 1) % 4]->name,
                'to_text' => $ctx['stations'][$i % 4]->name,
                'external_gr_number' => $marker,
                'consignor_party_id' => $ctx['consignor']->id,
                'consignee_party_id' => $ctx['consignee']->id,
                'goods' => [[
                    'goods_type_id' => $ctx['goods']->id,
                    'package_type_id' => $ctx['package']->id,
                    'goods_description' => 'Broker demo cargo '.$i,
                    'package_count' => 10 + $i,
                    'actual_weight' => 800 + ($i * 20),
                    'charged_weight' => 800 + ($i * 20),
                    'freight_rate_type' => FreightRateType::FixedAmount->value,
                    'freight_rate' => 12000 + ($i * 250),
                ]],
            ]);
        }

        $hireIds = [];
        for ($i = 3; $i <= 12; $i++) {
            $lr = $receipts[$i]->fresh(['goodsRows', 'lorryHire']) ?? $receipts[$i];
            $hire = $lr->lorryHire()->whereNull('deleted_at')->first();
            if ($hire === null) {
                $lines = [];
                foreach ($lr->goodsRows as $row) {
                    $lines[] = [
                        'lr_goods_row_id' => (string) $row->id,
                        'rate_type' => FreightRateType::FixedAmount->value,
                        'rate' => '7800.00',
                        'is_fixed_amount' => true,
                    ];
                }
                $hire = $hires->createFromLorryReceipt($lr, $owner, [
                    'transporter_party_id' => $lr->intended_payee_party_id,
                    'goods_lines' => $lines,
                ]);
            }
            $hireIds[$i] = $hire;
        }

        /** @var list<array{0: int, 1: VoucherPaymentType, 2: VoucherPaymentMode, 3: string, 4: bool, 5: int}> $voucherPlan */
        $voucherPlan = [
            [3, VoucherPaymentType::Advance, VoucherPaymentMode::Cash, '1500.00', true, 18],
            [4, VoucherPaymentType::Advance, VoucherPaymentMode::Bank, '1800.00', true, 14],
            [5, VoucherPaymentType::Partial, VoucherPaymentMode::Cash, '2000.00', true, 10],
            [6, VoucherPaymentType::Advance, VoucherPaymentMode::Bank, '1600.00', false, 7],
            [7, VoucherPaymentType::Partial, VoucherPaymentMode::Cash, '1200.00', true, 4],
            [8, VoucherPaymentType::Advance, VoucherPaymentMode::Bank, '1400.00', false, 2],
            [9, VoucherPaymentType::Final, VoucherPaymentMode::Cash, '2500.00', true, 1],
            [10, VoucherPaymentType::Partial, VoucherPaymentMode::Bank, '1100.00', false, 0],
        ];

        foreach ($voucherPlan as [$hireIndex, $type, $mode, $amount, $payNow, $daysAgo]) {
            $remark = $prefix.':voucher:'.$hireIndex;
            if (TransporterVoucher::query()->where('company_id', $company->id)->where('remark', $remark)->exists()) {
                continue;
            }

            $account = $mode === VoucherPaymentMode::Cash ? $ctx['cash'] : $ctx['bank'];
            $voucher = $vouchers->createForLorryHire($hireIds[$hireIndex]->fresh() ?? $hireIds[$hireIndex], $owner, [
                'amount' => $amount,
                'payment_type' => $type->value,
                'payment_mode' => $mode->value,
                'bank_cash_account_id' => $account->id,
                'voucher_date' => $this->date($daysAgo),
                'remark' => $remark,
            ]);
            if ($payNow) {
                if ($voucher->status === VoucherStatus::Pending) {
                    $voucher = $vouchers->transitionStatus($voucher, $owner, VoucherStatus::InProgress);
                }
                $vouchers->transitionStatus($voucher, $owner, VoucherStatus::Paid, [
                    'bank_cash_account_id' => $account->id,
                ]);
            }
        }

        foreach ([5, 6, 7, 8, 9, 11] as $offset => $lrIndex) {
            $lr = ($receipts[$lrIndex]->fresh(['delivery']) ?? $receipts[$lrIndex]);
            if ($lr->delivery === null) {
                $deliveries->assignMemoPod($company, $branch, $owner, [
                    'lorry_receipt_ids' => [$lr->id],
                    'memo_number' => 'WF-BR-MEMO-'.$lrIndex,
                    'memo_date' => $this->date(max(0, $this->spreadDays($lrIndex, 12) - 1)),
                ]);
            }
            $lr = $lr->fresh() ?? $lr;
            if ($lr->delivered_at === null) {
                $deliveries->recordDelivery($lr, $owner, [
                    'delivery_date' => $this->date(max(0, $this->spreadDays($lrIndex, 12) - 1)),
                ]);
            }
        }

        $invoicePlan = [
            [5, 40, 12, '0.00'],
            [6, 18, null, '4000.00'],
            [7, 8, null, 'full'],
            [8, 2, 0, '0.00'],
        ];
        foreach ($invoicePlan as [$lrIndex, $daysAgo, $dueOffset, $receiptAmount]) {
            $remark = $prefix.':invoice:'.$lrIndex;
            $invoice = BrokerInvoice::query()
                ->where('company_id', $company->id)
                ->where('remark', $remark)
                ->whereNull('deleted_at')
                ->first();
            $lr = $receipts[$lrIndex]->fresh() ?? $receipts[$lrIndex];
            if ($invoice === null) {
                $invoiceDate = $this->date($daysAgo);
                $suggested = $invoices->suggestedInvoiceNumber($company, $branch->id, $invoiceDate);
                $invoice = $invoices->create($owner, $company, $branch, [
                    'billing_customer_party_id' => $lr->billing_customer_party_id,
                    'lorry_receipt_ids' => [$lr->id],
                    'invoice_date' => $invoiceDate,
                    'due_date' => $dueOffset === null ? $this->date(max(0, $daysAgo - 7)) : $this->date($dueOffset),
                    'invoice_number' => $suggested,
                    'suggested_invoice_number' => $suggested,
                    'remark' => $remark,
                ]);
            }

            if ($receiptAmount === '0.00' || $invoice->payments()->exists()) {
                continue;
            }

            $amount = $receiptAmount === 'full'
                ? $this->moneyAmount($invoice->fresh()?->balance_due)
                : $this->moneyAmount($receiptAmount);
            if (bccomp($amount, '0.00', 2) === 1) {
                $payments->recordPayment($invoice->fresh() ?? $invoice, $owner, [
                    'amount_received' => $amount,
                    'tds_amount' => '0',
                    'payment_date' => $this->date(max(0, $daysAgo - 2)),
                    'payment_mode' => 'bank',
                    'bank_cash_account_id' => $ctx['bank']->id,
                    'remark' => $prefix.':receipt:'.$lrIndex,
                ]);
            }
        }
    }

    private function seedPartload(User $owner, Company $company, Branch $branch): void
    {
        $ctx = $this->context($owner, $company, $branch, 'partload');
        $prefix = $this->prefix($company);
        $lorryReceipts = app(LorryReceiptService::class);
        $challans = app(PartloadChallanService::class);
        $mains = app(PartloadMainChallanService::class);
        $inwards = app(PartloadInwardService::class);
        $deliveryReceipts = app(PartloadDeliveryReceiptService::class);
        $invoices = app(FtlInvoiceService::class);
        $payments = app(BrokerInvoiceService::class);

        $terms = [
            PartloadFreightPaymentTerm::ToPay,
            PartloadFreightPaymentTerm::Paid,
            PartloadFreightPaymentTerm::ToBeBilled,
        ];
        $receipts = [];
        for ($i = 1; $i <= 20; $i++) {
            $marker = $prefix.':partload-lr:'.$i;
            $existing = LorryReceipt::query()
                ->where('company_id', $company->id)
                ->where('external_gr_number', $marker)
                ->whereNull('deleted_at')
                ->first();
            if ($existing !== null) {
                $receipts[$i] = $existing;

                continue;
            }

            $payload = [
                'workflow_context' => LrWorkflowContext::Partload->value,
                'lr_date' => $this->date($this->spreadDays($i, 20)),
                'from_station_id' => $ctx['from']->id,
                'to_station_id' => $ctx['to']->id,
                'billing_customer_party_id' => $ctx['customers'][($i - 1) % 10]->id,
                'consignor_party_id' => $ctx['consignor']->id,
                'consignee_party_id' => $ctx['consignee']->id,
                'external_gr_number' => $marker,
                'freight_payment_term' => $terms[($i - 1) % 3]->value,
                'goods' => [[
                    'goods_type_id' => $ctx['goods']->id,
                    'package_type_id' => $ctx['package']->id,
                    'goods_description' => 'Partload demo parcels '.$i,
                    'package_count' => 6 + ($i % 5),
                    'actual_weight' => 350 + ($i * 15),
                    'charged_weight' => 350 + ($i * 15),
                    'freight_rate_type' => FreightRateType::FixedAmount->value,
                    'freight_rate' => 1400 + ($i * 40),
                    'freight_amount' => 1400 + ($i * 40),
                ]],
            ];
            if ($i === 1 || $i === 2) {
                $payload['additional_charges'] = [['description' => 'Cartage', 'amount' => 120]];
                $payload['cartage_type'] = $i === 1 ? 'Cash' : 'Due';
                if ($i === 2) {
                    $payload['cartage_account_id'] = $ctx['cash']->id;
                }
            }
            $receipts[$i] = $lorryReceipts->create($company, $branch, $owner, $payload);
        }

        $challanGroups = [
            1 => [7, 8, 9],
            2 => [10, 11, 12],
            3 => [13, 14],
            4 => [15, 16, 17],
            5 => [18, 19, 20],
        ];
        $createdChallans = [];
        foreach ($challanGroups as $challanNo => $lrIndexes) {
            $remark = $prefix.':challan:'.$challanNo;
            $challan = PartloadChallan::query()
                ->where('company_id', $company->id)
                ->where('remark', $remark)
                ->whereNull('deleted_at')
                ->first();
            if ($challan === null) {
                $vehicle = $ctx['vehicles'][($challanNo - 1) % count($ctx['vehicles'])];
                $challan = $challans->create($company, $branch, $owner, [
                    'challan_date' => $this->date(max(1, 16 - $challanNo)),
                    'from_station_id' => $ctx['from']->id,
                    'to_station_id' => $ctx['to']->id,
                    'vehicle_id' => $vehicle->id,
                    'driver_party_id' => $ctx['drivers'][($challanNo - 1) % count($ctx['drivers'])]->id,
                    'lorry_receipt_ids' => array_map(fn (int $index): string => $receipts[$index]->id, $lrIndexes),
                    'truck_freight' => 800 + ($challanNo * 50),
                    'remark' => $remark,
                ]);
            }
            $createdChallans[$challanNo] = $challan;
        }

        foreach ([1 => [2, 3], 2 => [4, 5]] as $mainNo => $challanNos) {
            $remark = $prefix.':main:'.$mainNo;
            if (PartloadMainChallan::query()->where('company_id', $company->id)->where('remark', $remark)->whereNull('deleted_at')->exists()) {
                continue;
            }
            $vehicle = $ctx['vehicles'][$mainNo % count($ctx['vehicles'])];
            $mains->create($company, $branch, $owner, [
                'main_challan_date' => $this->date(8 - $mainNo),
                'from_station_id' => $ctx['from']->id,
                'to_station_id' => $ctx['to']->id,
                'vehicle_id' => $vehicle->id,
                'driver_party_id' => $ctx['drivers'][$mainNo % count($ctx['drivers'])]->id,
                'partload_challan_ids' => array_map(fn (int $no): string => $createdChallans[$no]->id, $challanNos),
                'truck_freight' => 1500,
                'remark' => $remark,
            ]);
        }

        $inwardLines = [];
        for ($register = 1; $register <= 3; $register++) {
            $remark = $prefix.':inward:'.$register;
            $inward = PartloadInwardRegister::query()
                ->where('company_id', $company->id)
                ->where('remark', $remark)
                ->whereNull('deleted_at')
                ->first();
            if ($inward === null) {
                $lines = [];
                $lineTo = $register === 3 ? $ctx['mid'] : $ctx['to'];
                for ($line = 1; $line <= 4; $line++) {
                    $seq = (($register - 1) * 4) + $line;
                    $lines[] = [
                        'gr_number' => 'WF-EXT-GR-'.$seq,
                        'gr_date' => $this->date(10 - $register),
                        'from_station_id' => $ctx['from']->id,
                        'to_station_id' => $lineTo->id,
                        'consignor_party_id' => $ctx['consignor']->id,
                        'consignee_party_id' => $ctx['consignee']->id,
                        'goods_type_id' => $ctx['goods']->id,
                        'packages' => 8,
                        'weight_kg' => 420 + ($seq * 10),
                        'basis_of_booking' => $seq % 2 === 0 ? 'Paid' : 'To Pay',
                        'freight' => 1600 + ($seq * 20),
                        'agent_party_id' => $ctx['transporters'][($seq - 1) % count($ctx['transporters'])]->id,
                    ];
                }
                $vehicle = $ctx['vehicles'][$register % count($ctx['vehicles'])];
                $inward = $inwards->createExternal($company, $branch, $owner, [
                    'challan_number' => 'WF-EXT-IN-'.$register,
                    'challan_date' => $this->date(11 - $register),
                    'from_station_id' => $ctx['from']->id,
                    'to_station_id' => $ctx['to']->id,
                    'vehicle_id' => $vehicle->id,
                    'driver_party_id' => $ctx['drivers'][$register % count($ctx['drivers'])]->id,
                    'inward_date' => $this->date(9 - $register),
                    'remark' => $remark,
                    'lines' => $lines,
                ]);
            }
            foreach ($inward->lines()->orderBy('gr_number')->get() as $line) {
                $inwardLines[] = $line;
            }
        }

        $drModes = [
            PartloadDeliveryPaymentMode::Cash,
            PartloadDeliveryPaymentMode::Bank,
            PartloadDeliveryPaymentMode::Due,
            PartloadDeliveryPaymentMode::Cash,
            PartloadDeliveryPaymentMode::Due,
        ];
        $deliveryLines = array_values(array_filter(
            $inwardLines,
            fn (PartloadInwardLine $line): bool => $line->disposition === PartloadInwardDisposition::Delivery,
        ));
        foreach (array_slice($deliveryLines, 0, 5) as $index => $line) {
            $remark = $prefix.':dr:'.($index + 1);
            if (PartloadDeliveryReceipt::query()->where('company_id', $company->id)->where('remark', $remark)->whereNull('deleted_at')->exists()) {
                continue;
            }
            $mode = $drModes[$index];
            $payload = [
                'partload_inward_line_id' => $line->id,
                'dr_date' => $this->date(max(0, 6 - $index)),
                'payment_mode' => $mode->value,
                'freight' => $line->basis_of_booking === 'Paid' ? '0.00' : (string) $line->freight,
                'handling_charge' => 80,
                'gst_amount' => 0,
                'remark' => $remark,
            ];
            if ($mode === PartloadDeliveryPaymentMode::Due) {
                $payload['payment_due_from_party_id'] = $ctx['customers'][$index % 10]->id;
            } else {
                $payload['bank_cash_account_id'] = $mode === PartloadDeliveryPaymentMode::Cash ? $ctx['cash']->id : $ctx['bank']->id;
            }
            $deliveryReceipts->create($company, $branch, $owner, $payload);
        }

        $tbbIndexes = [9, 12, 15, 18];
        foreach ($tbbIndexes as $offset => $lrIndex) {
            $remark = $prefix.':invoice:'.$lrIndex;
            $invoice = BrokerInvoice::query()
                ->where('company_id', $company->id)
                ->where('remark', $remark)
                ->whereNull('deleted_at')
                ->first();
            $lr = $receipts[$lrIndex]->fresh() ?? $receipts[$lrIndex];
            if ($invoice === null) {
                $invoiceDate = $this->date([35, 12, 4, 0][$offset]);
                $suggested = $invoices->suggestedInvoiceNumber($company, $branch->id, $invoiceDate);
                $invoice = $invoices->create($owner, $company, $branch, [
                    'billing_customer_party_id' => $lr->consignor_party_id,
                    'lorry_receipt_ids' => [$lr->id],
                    'invoice_date' => $invoiceDate,
                    'due_date' => $offset === 0 ? $this->date(8) : $this->date(0),
                    'invoice_number' => $suggested,
                    'suggested_invoice_number' => $suggested,
                    'remark' => $remark,
                ]);
            }
            if ($offset === 0 || $invoice->payments()->exists()) {
                continue;
            }
            $due = $this->moneyAmount($invoice->fresh()?->balance_due);
            $amount = $offset === 1 ? '500.00' : $due;
            if (bccomp($amount, '0.00', 2) === 1 && bccomp($amount, $due, 2) !== 1) {
                $payments->recordPayment($invoice->fresh() ?? $invoice, $owner, [
                    'amount_received' => $amount,
                    'tds_amount' => '0',
                    'payment_date' => $this->date(max(0, [35, 12, 4, 0][$offset] - 1)),
                    'payment_mode' => 'cash',
                    'bank_cash_account_id' => $ctx['cash']->id,
                    'remark' => $prefix.':receipt:'.$lrIndex,
                ]);
            }
        }
    }

    private function seedOwnFleet(User $owner, Company $company, Branch $branch): void
    {
        $ctx = $this->context($owner, $company, $branch, 'ownfleet');
        $prefix = $this->prefix($company);
        $this->seedOwnFleetMasters($owner, $company, $branch, $ctx, $prefix);
        $this->seedOwnFleetTrips($owner, $company, $branch, $ctx, $prefix);
        $this->seedOwnFleetFinance($owner, $company, $branch, $ctx, $prefix);
        $this->seedOwnFleetAssets($owner, $company, $branch, $ctx, $prefix);
    }

    /**
     * @param  array<string, mixed>  $ctx
     */
    private function seedOwnFleetMasters(User $owner, Company $company, Branch $branch, array $ctx, string $prefix): void
    {
        $stores = app(FleetStoreService::class);
        $parts = app(SparePartService::class);
        $ledger = app(StockLedgerService::class);

        $store = FleetStore::query()->where('company_id', $company->id)->where('store_code', 'WF-STR-MAIN')->first();
        if ($store === null) {
            $store = $stores->create($owner, $company, $branch, [
                'store_code' => 'WF-STR-MAIN',
                'name' => 'OwnFleet Demo Workshop Store',
                'branch_id' => $branch->id,
                'location' => 'Pune Demo Yard',
                'responsible_user_id' => $owner->id,
            ]);
        }

        $partDefs = [
            ['WF-OIL-15W40', '15W-40 Engine Oil', SparePartClassification::Consumable, 'litre', true, '27101980', '18'],
            ['WF-FLT-OIL', 'Oil Filter', SparePartClassification::Consumable, 'piece', false, '84212300', '18'],
            ['WF-TYR-1000R20', '10.00R20 Radial Tyre', SparePartClassification::Tyre, 'piece', false, '40112010', '28'],
            ['WF-BAT-150AH', '12V 150Ah Battery', SparePartClassification::Battery, 'piece', false, '85071000', '28'],
        ];
        foreach ($partDefs as [$code, $name, $class, $uom, $fractional, $hsn, $gst]) {
            if (SparePart::query()->where('company_id', $company->id)->where('part_code', $code)->exists()) {
                continue;
            }
            $parts->create($owner, $company, $branch, [
                'part_code' => $code,
                'name' => $name,
                'category_name' => $class === SparePartClassification::Tyre ? 'Tyres' : ($class === SparePartClassification::Battery ? 'Batteries' : 'Spares'),
                'part_classification' => $class->value,
                'manufacturer' => 'Demo Parts',
                'unit_of_measurement' => $uom,
                'allows_fractional_qty' => $fractional,
                'hsn_code' => $hsn,
                'gst_rate_percent' => $gst,
                'reorder_level' => '4',
                'minimum_stock' => '2',
            ]);
        }

        $oil = SparePart::query()->where('company_id', $company->id)->where('part_code', 'WF-OIL-15W40')->firstOrFail();
        if (! StockMovement::query()->where('company_id', $company->id)->where('remarks', $prefix.':opening-oil')->exists()) {
            $ledger->recordOpeningStock($owner, $company, $branch, $store, $oil, '80', '280.00', $this->date(60), 'WF-OPEN-OIL', $prefix.':opening-oil');
        }

        app(MaintenanceMasterService::class)->ensureDefaultsSeeded($company, $owner);
        app(VehicleDocumentTypeService::class)->ensureDefaults($company);
    }

    /**
     * @param  array<string, mixed>  $ctx
     */
    private function seedOwnFleetTrips(User $owner, Company $company, Branch $branch, array $ctx, string $prefix): void
    {
        $orchestrator = app(OwnFleetBiltyTripOrchestrator::class);
        $trips = app(TripService::class);
        $movements = app(TripMovementService::class);
        $statuses = app(LorryReceiptOperationalStatusService::class);
        $expenses = app(TripExpenseService::class);

        /** @var list<array{0: int, 1: string, 2: int, 3: int, 4: string, 5: bool}> $plan */
        $plan = [
            [1, 'one_way', 0, 78, 'completed', false],
            [2, 'one_way', 1, 62, 'completed', true],
            [3, 'one_way', 4, 48, 'completed', false],
            [4, 'round_trip', 0, 36, 'completed', false],
            [5, 'multi_point', 1, 28, 'completed', true],
            [6, 'one_way', 4, 20, 'completed', false],
            [7, 'one_way', 0, 12, 'completed', false],
            [8, 'one_way', 1, 8, 'completed', true],
            [9, 'one_way', 4, 5, 'completed', false],
            [10, 'one_way', 0, 2, 'completed', false],
            [11, 'one_way', 2, 1, 'pending', false],
            [12, 'round_trip', 3, 0, 'ongoing', false],
        ];

        $completedTrips = [];
        foreach ($plan as [$number, $type, $vehicleIndex, $daysAgo, $state, $lossMaking]) {
            $marker = $prefix.':trip:'.$number;
            $lr = LorryReceipt::query()
                ->where('company_id', $company->id)
                ->where('external_gr_number', $marker)
                ->whereNull('deleted_at')
                ->first();
            $vehicle = $ctx['vehicles'][$vehicleIndex];
            if ($lr === null) {
                if (in_array($state, ['pending', 'ongoing'], true) && $this->vehicleHasActiveTrip($company, $vehicle)) {
                    continue;
                }
                $created = $orchestrator->create($company, $branch, $owner, $this->ownFleetPayload(
                    $ctx,
                    $vehicle,
                    $marker,
                    $type,
                    $daysAgo,
                    $lossMaking,
                ));
                $lr = $created['lorry_receipt'];
            }

            $trip = $trips->tripForLorryReceipt($lr);
            if ($trip === null) {
                continue;
            }

            if ($type === 'one_way' && $trip->pickups()->whereNull('deleted_at')->doesntExist()) {
                $pickup = $movements->addPickup($trip, $owner, [
                    'station_id' => $ctx['from']->id,
                    'weight' => '6000.000',
                    'pickup_date' => $this->date($daysAgo),
                    'goods_description' => 'OwnFleet demo pickup '.$number,
                ]);
                $drop = $movements->addDrop($trip, $owner, ['station_id' => $ctx['to']->id]);
                $movements->upsertAllocation($trip, $owner, [
                    'trip_pickup_id' => $pickup->id,
                    'trip_drop_id' => $drop->id,
                    'allocation_weight' => '6000.000',
                    'freight' => $lossMaking ? '9000.00' : '22000.00',
                ]);
            }

            $startOdo = (string) (12000 + ($number * 400));
            $endOdo = (string) (12400 + ($number * 400));
            $lr = $lr->fresh() ?? $lr;
            if ($state !== 'pending' && $lr->status === LrStatus::Pending) {
                $statuses->changeStatus($lr, $owner, [
                    'status' => LrStatus::InProgress->value,
                    'starting_odometer' => $startOdo,
                    'departure_at' => $this->date($daysAgo).'T08:00',
                ]);
                $lr = $lr->fresh() ?? $lr;
            }
            if ($state === 'completed' && $lr->status === LrStatus::InProgress) {
                $statuses->changeStatus($lr, $owner, [
                    'status' => LrStatus::Delivered->value,
                    'ending_odometer' => $endOdo,
                    'actual_arrival_at' => $this->date(max(0, $daysAgo - 1)).'T18:30',
                    'pod_number' => $number <= 6 ? 'WF-OF-POD-'.$number : null,
                ]);
            }

            if ($state === 'completed') {
                $completedTrips[] = [$trip->fresh() ?? $trip, $daysAgo, $lossMaking, $number];
            } elseif ($state === 'ongoing') {
                $completedTrips[] = [$trip->fresh() ?? $trip, $daysAgo, false, $number];
            }
        }

        $fuelCategory = $ctx['fuel_category'];
        $tollCategory = $ctx['toll_category'];
        $expenseCount = TripExpense::query()->where('company_id', $company->id)->where('remarks', 'like', $prefix.':expense:%')->count();
        if ($expenseCount < 20) {
            $slot = 0;
            foreach ($completedTrips as [$trip, $daysAgo, $lossMaking, $number]) {
                foreach ([0, 1] as $leg) {
                    $slot++;
                    if ($slot > 20) {
                        break 2;
                    }
                    $remark = $prefix.':expense:'.$slot;
                    if (TripExpense::query()->where('company_id', $company->id)->where('remarks', $remark)->exists()) {
                        continue;
                    }
                    $expenseDate = $this->date($daysAgo);
                    if ($slot <= 10) {
                        $litres = $lossMaking ? '180.000' : '90.000';
                        $expenses->add($trip, $owner, [
                            'expense_category_id' => $fuelCategory->id,
                            'expense_date' => $expenseDate,
                            'is_diesel' => true,
                            'diesel_litres' => $litres,
                            'diesel_rate_per_litre' => '95.0000',
                            'diesel_odometer' => (string) (12050 + ($number * 400)),
                            'payment_mode_id' => $ctx['cash_mode']->id,
                            'paid_from_bank_cash_account_id' => $ctx['cash']->id,
                            'vendor_party_id' => $ctx['fuel_vendors'][($slot - 1) % count($ctx['fuel_vendors'])]->id,
                            'remarks' => $remark,
                        ]);
                    } else {
                        $expenses->add($trip, $owner, [
                            'expense_category_id' => $tollCategory->id,
                            'expense_date' => $expenseDate,
                            'amount' => $lossMaking ? '4200.00' : '850.00',
                            'payment_mode_id' => $ctx['cash_mode']->id,
                            'paid_from_bank_cash_account_id' => $ctx['cash']->id,
                            'remarks' => $remark,
                        ]);
                    }
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $ctx
     */
    private function seedOwnFleetFinance(User $owner, Company $company, Branch $branch, array $ctx, string $prefix): void
    {
        $advances = app(DriverAdvanceService::class);
        $invoices = app(FtlInvoiceService::class);
        $payments = app(BrokerInvoiceService::class);
        $general = app(GeneralExpenseService::class);

        $trips = Trip::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->orderBy('created_at')
            ->limit(5)
            ->get();
        foreach ($trips as $index => $trip) {
            $remark = $prefix.':advance:'.($index + 1);
            if (DriverAdvanceEntry::query()->where('company_id', $company->id)->where('remark', $remark)->exists()) {
                continue;
            }
            $advances->record($company, $branch, $owner, [
                'entry_type' => 'advance',
                'driver_party_id' => $trip->driver_party_id ?? $ctx['drivers'][0]->id,
                'trip_id' => $trip->id,
                'amount' => '2500.00',
                'payment_mode' => 'cash',
                'bank_cash_account_id' => $ctx['cash']->id,
                'entry_date' => $this->date(10 - $index),
                'remark' => $remark,
            ]);
        }

        $invoiceMarkers = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('workflow_context', LrWorkflowContext::OwnFleet->value)
            ->whereNotNull('delivered_at')
            ->whereNull('deleted_at')
            ->orderBy('lr_date')
            ->limit(4)
            ->get();
        foreach ($invoiceMarkers as $index => $lr) {
            $remark = $prefix.':invoice:'.($index + 1);
            $invoice = BrokerInvoice::query()->where('company_id', $company->id)->where('remark', $remark)->whereNull('deleted_at')->first();
            if ($invoice === null) {
                $invoiceDate = $this->date([40, 14, 6, 1][$index]);
                $suggested = $invoices->suggestedInvoiceNumber($company, $branch->id, $invoiceDate);
                $invoice = $invoices->create($owner, $company, $branch, [
                    'billing_customer_party_id' => $lr->billing_customer_party_id,
                    'lorry_receipt_ids' => [$lr->id],
                    'invoice_date' => $invoiceDate,
                    'due_date' => $index === 0 ? $this->date(12) : $this->date(0),
                    'invoice_number' => $suggested,
                    'suggested_invoice_number' => $suggested,
                    'remark' => $remark,
                ]);
            }
            if ($index === 0 || $invoice->payments()->exists()) {
                continue;
            }
            $due = $this->moneyAmount($invoice->fresh()?->balance_due);
            $amount = $index === 1 ? '1500.00' : $due;
            $receiptDays = [40, 10, 3, 0][$index] ?? 0;
            if (bccomp($amount, '0.00', 2) === 1 && bccomp($amount, $due, 2) !== 1) {
                $payments->recordPayment($invoice->fresh() ?? $invoice, $owner, [
                    'amount_received' => $amount,
                    'tds_amount' => '0',
                    'payment_date' => $this->date($receiptDays),
                    'payment_mode' => 'bank',
                    'bank_cash_account_id' => $ctx['bank']->id,
                    'remark' => $prefix.':receipt:'.($index + 1),
                ]);
            }
        }

        for ($i = 1; $i <= 5; $i++) {
            $remark = $prefix.':general:'.$i;
            if (GeneralExpense::query()->where('company_id', $company->id)->where('remarks', $remark)->exists()) {
                continue;
            }
            $general->add($owner, $company, $branch, [
                'expense_date' => $this->date([70, 33, 9, 2, 0][$i - 1]),
                'amount' => (string) (3500 + ($i * 400)),
                'payment_mode_id' => $ctx['cash_mode']->id,
                'paid_from_bank_cash_account_id' => $ctx['cash']->id,
                'paid_to' => 'Demo Office Vendor '.$i,
                'remarks' => $remark,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $ctx
     */
    private function seedOwnFleetAssets(User $owner, Company $company, Branch $branch, array $ctx, string $prefix): void
    {
        $store = FleetStore::query()->where('company_id', $company->id)->where('store_code', 'WF-STR-MAIN')->firstOrFail();
        $tyrePart = SparePart::query()->where('company_id', $company->id)->where('part_code', 'WF-TYR-1000R20')->firstOrFail();
        $batteryPart = SparePart::query()->where('company_id', $company->id)->where('part_code', 'WF-BAT-150AH')->firstOrFail();
        $filter = SparePart::query()->where('company_id', $company->id)->where('part_code', 'WF-FLT-OIL')->firstOrFail();
        $tyres = app(TyreService::class);
        $batteries = app(BatteryService::class);
        $purchases = app(InventoryPurchaseService::class);
        $maintenance = app(VehicleMaintenanceService::class);
        $docs = app(VehicleDocumentService::class);
        $types = app(VehicleDocumentTypeService::class)->listForCompany($owner, $company, $branch);

        for ($i = 1; $i <= 4; $i++) {
            $serial = 'WF-TYRE-'.$i;
            if (Tyre::query()->where('company_id', $company->id)->where('serial_number', $serial)->exists()) {
                continue;
            }
            $tyres->registerTyre($owner, $company, $branch, [
                'serial_number' => $serial,
                'spare_part_id' => $tyrePart->id,
                'store_id' => $store->id,
                'record_store_receipt' => true,
                'brand' => 'MRF',
                'model' => 'Steel Muscle',
                'size' => '10.00R20',
                'tyre_type' => 'Radial',
                'purchase_date' => $this->date(20 - $i),
                'purchase_cost' => '22500.00',
                'expected_life_km' => '80000',
                'initial_tread_depth_mm' => '16.5',
            ]);
        }

        for ($i = 1; $i <= 2; $i++) {
            $serial = 'WF-BAT-'.$i;
            if (Battery::query()->where('company_id', $company->id)->where('serial_number', $serial)->exists()) {
                continue;
            }
            $batteries->registerBattery($owner, $company, $branch, [
                'serial_number' => $serial,
                'spare_part_id' => $batteryPart->id,
                'store_id' => $store->id,
                'record_store_receipt' => true,
                'brand' => 'Exide',
                'model' => 'Xpress 1500',
                'battery_type' => 'Lead-Acid',
                'voltage' => '12V',
                'capacity_ah' => '150Ah',
                'purchase_date' => $this->date(15 - $i),
                'purchase_cost' => '14500.00',
                'warranty_start_date' => $this->date(15 - $i),
                'warranty_expiry_date' => $this->date(-700),
                'expected_life_months' => 30,
            ]);
        }

        $fitments = 0;
        $positions = app(TyreService::class)->positionsForVehicle($ctx['vehicles'][4]);
        foreach (Tyre::query()->where('company_id', $company->id)->where('serial_number', 'like', 'WF-TYRE-%')->orderBy('serial_number')->limit(3)->get() as $index => $tyre) {
            if ($tyre->fresh()?->status === TyreStatus::Installed) {
                $fitments++;

                continue;
            }
            $position = $positions[$index]['position_key'] ?? null;
            if ($position === null) {
                break;
            }
            $tyres->install($owner, $company, $branch, $tyre, $ctx['vehicles'][4], $position, [
                'installed_at' => $this->date(4),
                'odometer_km' => '18000',
                'condition' => 'New',
                'tread_depth_mm' => '16.5',
                'remarks' => $prefix.':tyre-fit:'.$tyre->serial_number,
            ]);
            $fitments++;
        }
        $battery = Battery::query()->where('company_id', $company->id)->where('serial_number', 'WF-BAT-1')->first();
        if ($battery !== null && $fitments < 5 && $battery->status !== BatteryStatus::Installed) {
            $batteries->install($owner, $company, $branch, $battery, $ctx['vehicles'][4], 'BAT-1', [
                'installed_at' => $this->date(4),
                'odometer_km' => '18000',
                'condition' => 'New',
                'remarks' => $prefix.':battery-fit',
            ]);
        }

        for ($i = 1; $i <= 5; $i++) {
            $invoiceNo = 'WF-SPARE-'.$i;
            if (InventoryPurchase::query()->where('company_id', $company->id)->where('supplier_invoice_number', $invoiceNo)->exists()) {
                continue;
            }
            $purchases->createPurchase($owner, $company, $branch, [
                'store_id' => $store->id,
                'supplier_party_id' => $ctx['vendors'][($i - 1) % count($ctx['vendors'])]->id,
                'supplier_invoice_number' => $invoiceNo,
                'supplier_invoice_date' => $this->date(25 - $i),
                'receipt_date' => $this->date(25 - $i),
                'gst_type' => 'intra_state',
                'payment_status' => $i === 5 ? 'credit' : 'paid',
                'bank_cash_account_id' => $i === 5 ? null : $ctx['bank']->id,
                'remarks' => $prefix.':spare:'.$i,
                'items' => [[
                    'spare_part_id' => $filter->id,
                    'quantity' => (string) (2 + $i),
                    'unit_rate' => '475.00',
                    'gst_rate_percent' => '18',
                ]],
            ]);
        }

        $category = app(MaintenanceMasterService::class)->categories($company, true)->first();
        for ($i = 1; $i <= 5; $i++) {
            $description = $prefix.':maint:'.$i;
            if (VehicleMaintenanceRecord::query()->where('company_id', $company->id)->where('work_description', $description)->exists()) {
                continue;
            }
            $maintenance->recordMaintenance($owner, $company, $branch, [
                'vehicle_id' => $ctx['vehicles'][($i - 1) % 5]->id,
                'workflow_mode' => 'quick',
                'complete_immediately' => $i <= 3,
                'maintenance_category_id' => $category?->id,
                'maintenance_date' => $this->date(18 - $i),
                'odometer_km' => (string) (20000 + ($i * 100)),
                'work_description' => $description,
                'labour_charges' => '1200.00',
                'other_charges' => '200.00',
            ]);
        }

        $insurance = $types->firstWhere('code', 'insurance');
        $fitness = $types->firstWhere('code', 'fitness_certificate');
        foreach ($ctx['vehicles'] as $index => $vehicle) {
            if ($insurance === null) {
                break;
            }
            $number = 'WF-INS-'.($index + 1);
            if (VehicleDocument::query()->where('company_id', $company->id)->where('document_number', $number)->exists()) {
                continue;
            }
            $docs->register($owner, $company, $branch, [
                'vehicle_id' => $vehicle->id,
                'vehicle_document_type_id' => $insurance->id,
                'document_number' => $number,
                'issuing_authority' => 'Demo Insurer',
                'issue_date' => $this->date(300),
                'effective_date' => $this->date(300),
                'expiry_date' => $index === 0 ? $this->date(-12) : $this->date(40 + $index),
                'document_amount' => '28500.00',
                'payment_status' => 'na',
                'remarks' => $prefix.':doc:'.$number,
            ]);
        }
        if ($fitness !== null) {
            $number = 'WF-FIT-OVERDUE';
            if (! VehicleDocument::query()->where('company_id', $company->id)->where('document_number', $number)->exists()) {
                $docs->register($owner, $company, $branch, [
                    'vehicle_id' => $ctx['vehicles'][1]->id,
                    'vehicle_document_type_id' => $fitness->id,
                    'document_number' => $number,
                    'issuing_authority' => 'RTO Pune',
                    'issue_date' => $this->date(400),
                    'expiry_date' => $this->date(18),
                    'remarks' => $prefix.':doc:overdue',
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @return array<string, mixed>
     */
    private function ownFleetPayload(array $ctx, Vehicle $vehicle, string $marker, string $type, int $daysAgo, bool $lossMaking): array
    {
        $date = $this->date($daysAgo);
        $base = [
            'workflow_context' => LrWorkflowContext::OwnFleet->value,
            'vehicle_id' => $vehicle->id,
            'driver_party_id' => $vehicle->primary_driver_party_id,
            'billing_customer_party_id' => $ctx['customers'][0]->id,
            'number_mode' => 'auto',
            'lr_date' => $date,
            'from_station_id' => $ctx['from']->id,
            'to_station_id' => $ctx['to']->id,
            'consignor_party_id' => $ctx['consignor']->id,
            'consignee_party_id' => $ctx['consignee']->id,
            'external_gr_number' => $marker,
            'trip_type' => $type,
            'start_at' => $date.'T08:00',
            'expected_end_at' => $this->date(max(0, $daysAgo - 1)).'T19:00',
            'goods' => [[
                'goods_type_id' => $ctx['goods']->id,
                'package_type_id' => $ctx['package']->id,
                'goods_description' => 'OwnFleet demo cargo '.$marker,
                'package_count' => 12,
                'actual_weight' => '6000.000',
                'charged_weight' => '6000.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => $lossMaking ? '9000.00' : '22000.00',
                'goods_value' => '280000.00',
            ]],
        ];

        if ($type === 'round_trip') {
            $base['route_legs'] = [
                [
                    'from_station_id' => $ctx['from']->id,
                    'to_station_id' => $ctx['mid']->id,
                    'consignor_party_id' => $ctx['consignor']->id,
                    'consignee_party_id' => $ctx['consignee']->id,
                    'pickup_date' => $date,
                    'billing_customer_party_id' => $ctx['customers'][0]->id,
                    'is_return_leg' => false,
                    'is_empty_leg' => false,
                    'goods_type_id' => $ctx['goods']->id,
                    'package_type_id' => $ctx['package']->id,
                    'goods_description' => 'Round trip outward cargo',
                    'package_count' => 10,
                    'actual_weight' => '5000.000',
                    'charged_weight' => '5000.000',
                    'freight_rate_type' => FreightRateType::FixedAmount->value,
                    'freight_rate' => '14000.00',
                    'goods_value' => '180000.00',
                    'distance_km' => '120.0',
                ],
                [
                    'from_station_id' => $ctx['mid']->id,
                    'to_station_id' => $ctx['to']->id,
                    'consignor_party_id' => $ctx['consignee']->id,
                    'consignee_party_id' => $ctx['consignor']->id,
                    'pickup_date' => $date,
                    'is_return_leg' => false,
                    'is_empty_leg' => true,
                    'distance_km' => '40.0',
                ],
                [
                    'from_station_id' => $ctx['to']->id,
                    'to_station_id' => $ctx['from']->id,
                    'consignor_party_id' => $ctx['consignee']->id,
                    'consignee_party_id' => $ctx['consignor']->id,
                    'pickup_date' => $this->date(max(0, $daysAgo - 1)),
                    'billing_customer_party_id' => $ctx['customers'][1]->id,
                    'is_return_leg' => true,
                    'is_empty_leg' => false,
                    'goods_type_id' => $ctx['goods']->id,
                    'package_type_id' => $ctx['package']->id,
                    'goods_description' => 'Round trip return cargo',
                    'package_count' => 7,
                    'actual_weight' => '3500.000',
                    'charged_weight' => '3500.000',
                    'freight_rate_type' => FreightRateType::FixedAmount->value,
                    'freight_rate' => '11000.00',
                    'goods_value' => '120000.00',
                    'distance_km' => '160.0',
                ],
            ];
        }

        if ($type === 'multi_point') {
            $base['multi_point_mode'] = 'builder';
            $base['multi_point_pickups'] = [
                [
                    'pickup_code' => 'P001',
                    'station_id' => $ctx['from']->id,
                    'consignor_party_id' => $ctx['consignor']->id,
                    'goods_type_id' => $ctx['goods']->id,
                    'goods_description' => 'Multi-point bags',
                    'weight' => '4000.000',
                    'pickup_date' => $date,
                ],
                [
                    'pickup_code' => 'P002',
                    'station_id' => $ctx['mid']->id,
                    'consignor_party_id' => $ctx['consignor']->id,
                    'goods_type_id' => $ctx['goods']->id,
                    'goods_description' => 'Multi-point drums',
                    'weight' => '2000.000',
                    'pickup_date' => $date,
                ],
            ];
            $base['multi_point_drops'] = [
                [
                    'drop_code' => 'D001',
                    'station_id' => $ctx['to']->id,
                    'consignee_party_id' => $ctx['consignee']->id,
                    'allocations' => [
                        [
                            'pickup_index' => 0,
                            'goods_type_id' => $ctx['goods']->id,
                            'package_type_id' => $ctx['package']->id,
                            'goods_description' => 'Bags to destination',
                            'package_count' => 20,
                            'actual_weight' => '2500.000',
                            'charged_weight' => '2500.000',
                            'freight_rate_type' => FreightRateType::FixedAmount->value,
                            'freight_rate' => $lossMaking ? '4000.00' : '9000.00',
                            'distance' => '220.0',
                            'goods_value' => '90000.00',
                        ],
                        [
                            'pickup_index' => 1,
                            'goods_type_id' => $ctx['goods']->id,
                            'package_type_id' => $ctx['package']->id,
                            'goods_description' => 'Drums to destination',
                            'package_count' => 8,
                            'actual_weight' => '2000.000',
                            'charged_weight' => '2000.000',
                            'freight_rate_type' => FreightRateType::FixedAmount->value,
                            'freight_rate' => $lossMaking ? '2500.00' : '7000.00',
                            'distance' => '140.0',
                            'goods_value' => '70000.00',
                        ],
                    ],
                ],
                [
                    'drop_code' => 'D002',
                    'station_id' => $ctx['mid']->id,
                    'consignee_party_id' => $ctx['consignee']->id,
                    'allocations' => [
                        [
                            'pickup_index' => 0,
                            'goods_type_id' => $ctx['goods']->id,
                            'package_type_id' => $ctx['package']->id,
                            'goods_description' => 'Partial bags drop',
                            'package_count' => 10,
                            'actual_weight' => '1500.000',
                            'charged_weight' => '1500.000',
                            'freight_rate_type' => FreightRateType::FixedAmount->value,
                            'freight_rate' => '3500.00',
                            'distance' => '80.0',
                            'goods_value' => '40000.00',
                        ],
                    ],
                ],
            ];
        }

        return $base;
    }

    /**
     * @return array<string, mixed>
     */
    private function context(User $owner, Company $company, Branch $branch, string $module): array
    {
        $stations = Station::query()
            ->where('owner_user_id', $owner->id)
            ->whereIn('name', ['Mumbai Yard', 'Pune Hub', 'Ahmedabad Depot', 'Surat Yard', 'Nagpur Depot'])
            ->get()
            ->keyBy('name');

        $customers = [];
        for ($i = 1; $i <= 10; $i++) {
            $customers[] = $this->partyByName($company, $company->name.' Customer '.$i);
        }

        $drivers = [];
        $driverCount = $module === 'broker' ? 4 : 8;
        for ($i = 1; $i <= $driverCount; $i++) {
            $drivers[] = $this->partyByName($company, $company->name.' Driver '.$i);
        }

        $vehicles = Vehicle::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->orderBy('registration_number')
            ->get()
            ->values();

        $transporters = [];
        $fuelVendors = [];
        $vendors = [];
        for ($i = 1; $i <= 5; $i++) {
            $vendors[] = $this->partyByName($company, $company->name.' Vendor '.$i);
            if ($module !== 'ownfleet') {
                $transporters[] = $this->partyByName($company, $company->name.' Transporter '.$i);
            }
        }
        if ($module === 'ownfleet') {
            for ($i = 1; $i <= 3; $i++) {
                $fuelVendors[] = $this->partyByName($company, $company->name.' Fuel Vendor '.$i);
            }
        }

        $fromName = $module === 'ownfleet' ? 'Pune Hub' : ($module === 'partload' ? 'Ahmedabad Depot' : 'Mumbai Yard');
        $toName = $module === 'ownfleet' ? 'Mumbai Yard' : ($module === 'partload' ? 'Surat Yard' : 'Pune Hub');

        return [
            'stations' => [
                $stations['Mumbai Yard'],
                $stations['Pune Hub'],
                $stations['Ahmedabad Depot'],
                $stations['Surat Yard'],
            ],
            'from' => $stations[$fromName],
            'to' => $stations[$toName],
            'mid' => $stations['Nagpur Depot'],
            'customers' => $customers,
            'consignor' => $this->partyByName($company, $company->name.' Consignor'),
            'consignee' => $this->partyByName($company, $company->name.' Consignee'),
            'drivers' => $drivers,
            'vehicles' => $vehicles->all(),
            'transporters' => $transporters,
            'fuel_vendors' => $fuelVendors,
            'vendors' => $vendors,
            'goods' => $this->catalogue($owner, OwnerCatalogueType::GoodsType, 'General Cargo'),
            'package' => $this->catalogue($owner, OwnerCatalogueType::PackageType, 'Bag'),
            'truck' => $this->catalogue($owner, OwnerCatalogueType::TruckType, 'Tata 407'),
            'fuel_category' => OwnerCatalogueItem::query()
                ->where('owner_user_id', $owner->id)
                ->where('catalogue_type', OwnerCatalogueType::ExpenseCategory->value)
                ->where('system_key', 'fuel')
                ->firstOrFail(),
            'toll_category' => OwnerCatalogueItem::query()
                ->where('owner_user_id', $owner->id)
                ->where('catalogue_type', OwnerCatalogueType::ExpenseCategory->value)
                ->where('name', 'Toll / FASTag')
                ->firstOrFail(),
            'bank' => BankCashAccount::query()->where('company_id', $company->id)->where('name', 'Demo Operating Account')->firstOrFail(),
            'cash' => BankCashAccount::query()->where('company_id', $company->id)->where('name', 'Demo Cash Account')->firstOrFail(),
            'cash_mode' => PaymentMode::query()->where('code', 'cash')->where('is_active', true)->firstOrFail(),
            'branch' => $branch,
        ];
    }

    private function partyByName(Company $company, string $name): Party
    {
        return Party::query()
            ->where('company_id', $company->id)
            ->where('name', $name)
            ->whereNull('deleted_at')
            ->firstOrFail();
    }

    private function catalogue(User $owner, OwnerCatalogueType $type, string $name): OwnerCatalogueItem
    {
        return OwnerCatalogueItem::query()
            ->where('owner_user_id', $owner->id)
            ->where('catalogue_type', $type->value)
            ->where('name', $name)
            ->firstOrFail();
    }

    private function prefix(Company $company): string
    {
        return 'workflow-demo:'.$company->id;
    }

    private function date(int $daysAgo): string
    {
        return CarbonImmutable::now('Asia/Kolkata')->subDays($daysAgo)->toDateString();
    }

    /**
     * @return numeric-string
     */
    private function moneyAmount(mixed $value): string
    {
        return DecimalMoney::normalize($value, 2);
    }

    private function spreadDays(int $index, int $total): int
    {
        $slots = [0, 1, 3, 6, 9, 14, 21, 28, 35, 45, 60, 75, 85];

        return $slots[($index - 1) % count($slots)] % 90;
    }

    private function vehicleHasActiveTrip(Company $company, Vehicle $vehicle): bool
    {
        return Trip::query()
            ->where('company_id', $company->id)
            ->where('vehicle_id', $vehicle->id)
            ->whereIn('status', ['pending', 'in_progress'])
            ->whereNull('deleted_at')
            ->exists();
    }
}
