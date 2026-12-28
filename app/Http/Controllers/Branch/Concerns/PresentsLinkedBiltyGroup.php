<?php

namespace App\Http\Controllers\Branch\Concerns;

use App\Domains\Broker\Enums\BrokerAdjustmentType;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\LorryHire\LorryHireCalculationService;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Models\LinkedBiltyGroup;
use App\Models\LinkedBiltyGroupMember;
use App\Models\LinkedBiltyGroupPayment;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\LrGoodsRow;
use App\Models\Party;
use App\Models\TransporterVoucher;
use App\Support\Money\DecimalMoney;
use App\Support\Presentation\FreightAmountPresentation;

/**
 * Linked Bilty group payloads for the group view, Linked edit form and Combined Payment dialog.
 */
trait PresentsLinkedBiltyGroup
{
    /**
     * @return list<array{member: LinkedBiltyGroupMember, receipt: LorryReceipt, hire: LorryHire|null, summary: array<string, numeric-string>|null}>
     */
    protected function linkedMemberRows(LinkedBiltyGroup $group): array
    {
        $hires = app(LorryHireService::class);
        $calculations = app(LorryHireCalculationService::class);

        $rows = [];
        foreach ($group->members as $member) {
            $receipt = $member->lorryReceipt;
            if ($receipt === null) {
                continue;
            }
            $hire = $hires->hireForLorryReceipt($receipt);
            $rows[] = [
                'member' => $member,
                'receipt' => $receipt,
                'hire' => $hire,
                'summary' => $hire === null ? null : $calculations->summarize($hire),
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array{member: LinkedBiltyGroupMember, receipt: LorryReceipt, hire: LorryHire|null, summary: array<string, numeric-string>|null}>  $rows
     * @return array<string, mixed>
     */
    protected function linkedMemberPayloads(array $rows, bool $maySeeFreight, FreightAmountPresentation $presentation): array
    {
        $amount = fn (mixed $value): ?string => $presentation->presentAmount($value, $maySeeFreight);
        $totals = [
            'freight' => '0.00', 'net_payable' => '0.00', 'paid' => '0.00', 'reserved' => '0.00', 'balance' => '0.00',
            'remaining' => '0.00', 'shortage' => '0.00', 'damage' => '0.00',
        ];
        $weights = ['actual' => '0.000', 'charged' => '0.000', 'units' => 0];

        $members = [];
        foreach ($rows as $row) {
            $receipt = $row['receipt'];
            $hire = $row['hire'];
            $summary = $row['summary'];
            $memberWeights = $this->biltyWeights($receipt);
            $weights['actual'] = bcadd($weights['actual'], $memberWeights['actual'], 3);
            $weights['charged'] = bcadd($weights['charged'], $memberWeights['charged'], 3);
            $weights['units'] += $memberWeights['units'];
            $totals['freight'] = bcadd($totals['freight'], $this->decimalString($receipt->freight_total, 2), 2);

            $balance = null;
            if ($summary !== null) {
                $balance = $summary['outstanding_amount'];
                $totals['net_payable'] = bcadd($totals['net_payable'], $summary['net_payable'], 2);
                $totals['paid'] = bcadd($totals['paid'], $summary['paid_voucher_amount'], 2);
                $totals['reserved'] = bcadd($totals['reserved'], $summary['active_voucher_amount'], 2);
                $totals['balance'] = bcadd($totals['balance'], $balance, 2);
                $totals['remaining'] = bcadd($totals['remaining'], $summary['remaining_payable'], 2);
            }
            foreach ($hire->adjustments ?? [] as $adjustment) {
                $key = match ($adjustment->type) {
                    BrokerAdjustmentType::Shortage => 'shortage',
                    BrokerAdjustmentType::Damage => 'damage',
                    default => null,
                };
                if ($key !== null) {
                    $totals[$key] = bcadd($totals[$key], $this->decimalString($adjustment->amount, 2), 2);
                }
            }

            $members[] = [
                'member_id' => $row['member']->id,
                'lorry_receipt' => [
                    'id' => $receipt->id,
                    'lr_number' => $receipt->lr_number,
                    'lr_date' => $receipt->lr_date?->format('d-m-Y'),
                    'status' => $receipt->status->value,
                    'status_label' => $receipt->status->label(),
                    'billing_customer_name' => $receipt->billingCustomer?->name,
                    'consignor_name' => $receipt->consignor?->name,
                    'consignee_name' => $receipt->consignee?->name,
                    'from_text' => $receipt->from_text,
                    'to_text' => $receipt->to_text,
                    'external_gr_number' => $receipt->external_gr_number,
                    'client_invoice_number' => $receipt->client_invoice_number,
                    'client_reference_number' => $receipt->client_reference_number,
                    'lc_number' => $receipt->lc_number,
                    'lc_date' => $receipt->lc_date?->toDateString(),
                    'seal_number' => $receipt->seal_number,
                    'actual_weight_kg' => $memberWeights['actual'],
                    'charged_weight_kg' => $memberWeights['charged'],
                    'units' => $memberWeights['units'],
                    'freight_total' => $amount($receipt->freight_total),
                    'show_url' => route('branch.lorry-receipts.show', [$receipt], absolute: false),
                ],
                'lorry_hire' => $hire === null || $summary === null ? null : [
                    'id' => $hire->id,
                    'hire_number' => $hire->hire_number,
                    'status' => $hire->status->value,
                    'net_payable' => $amount($summary['net_payable']),
                    'paid' => $amount($summary['paid_voucher_amount']),
                    'reserved' => $amount($summary['active_voucher_amount']),
                    'balance' => $amount($balance),
                    'show_url' => route('branch.broker.lorry-hires.show', [$hire], absolute: false),
                ],
                'create_hire_url' => $hire === null && $receipt->status->value !== 'cancelled'
                    ? route('branch.broker.lorry-hires.create-from-lr', [$receipt], absolute: false)
                    : null,
            ];
        }

        return [
            'combined_amount' => $amount($totals['remaining']),
            'shortage_amount' => $amount($totals['shortage']),
            'damage_amount' => $amount($totals['damage']),
            'members' => $members,
            'totals' => [
                'count' => count($rows),
                'actual_weight_kg' => $weights['actual'],
                'charged_weight_kg' => $weights['charged'],
                'units' => $weights['units'],
                'freight' => $amount($totals['freight']),
                'net_payable' => $amount($totals['net_payable']),
                'paid' => $amount($totals['paid']),
                'reserved' => $amount($totals['reserved']),
                'balance' => $amount($totals['balance']),
            ],
        ];
    }

    /**
     * Combined Payments of the group with every linked voucher; earlier combined vouchers without a payment
     * record are listed as their own rows so historical groups stay readable.
     *
     * @return list<array<string, mixed>>
     */
    protected function combinedPaymentPayloads(LinkedBiltyGroup $group, bool $maySeeFreight, FreightAmountPresentation $presentation, bool $canChangeStatus): array
    {
        $amount = fn (mixed $value): ?string => $presentation->presentAmount($value, $maySeeFreight);

        $vouchers = TransporterVoucher::query()
            ->where('company_id', $group->company_id)
            ->where('linked_bilty_group_id', $group->id)
            ->whereNull('deleted_at')
            ->with(['lorryHire.lorryReceipt', 'bankCashAccount'])
            ->orderBy('voucher_number')
            ->get();

        $voucherPayload = fn (TransporterVoucher $voucher): array => [
            'id' => $voucher->id,
            'voucher_number' => $voucher->voucher_number,
            'hire_number' => $voucher->lorryHire?->hire_number,
            'lr_number' => $voucher->lorryHire?->lorryReceipt?->lr_number,
            'amount' => $amount($voucher->amount),
            'status' => $voucher->status->value,
            'status_label' => $voucher->status->label(),
            'show_url' => route('branch.broker.vouchers.show', [$voucher], absolute: false),
        ];

        $payments = LinkedBiltyGroupPayment::query()
            ->where('company_id', $group->company_id)
            ->where('linked_bilty_group_id', $group->id)
            ->with(['bankCashAccount', 'createdBy'])
            ->orderByDesc('payment_date')
            ->orderByDesc('created_at')
            ->get();

        $rows = [];
        foreach ($payments as $payment) {
            $paymentVouchers = $vouchers->where('linked_bilty_group_payment_id', $payment->id)->values();
            $statuses = $paymentVouchers->map(fn (TransporterVoucher $voucher): VoucherStatus => $voucher->status);
            $status = $statuses->contains(VoucherStatus::Pending)
                ? VoucherStatus::Pending
                : ($statuses->contains(VoucherStatus::InProgress) ? VoucherStatus::InProgress : VoucherStatus::Paid);
            $nextStatus = match ($status) {
                VoucherStatus::Pending => VoucherStatus::InProgress,
                VoucherStatus::InProgress => VoucherStatus::Paid,
                VoucherStatus::Paid => null,
            };

            $rows[] = [
                'id' => $payment->id,
                'payment_date' => $payment->payment_date->format('d-m-Y'),
                'payment_type' => $payment->payment_type->label(),
                'payment_mode' => $payment->payment_mode->label(),
                'payment_mode_value' => $payment->payment_mode->value,
                'bank_cash_account_id' => $payment->bank_cash_account_id,
                'account' => $payment->pump_reference !== null
                    ? 'Pump: '.$payment->pump_reference
                    : $payment->bankCashAccount?->name,
                'amount' => $amount($payment->amount),
                'offset_amount' => $amount($payment->offset_amount),
                'remark' => $payment->remark,
                'created_by' => $payment->createdBy?->name,
                'status' => $status->value,
                'status_label' => $status->label(),
                'next_status' => $nextStatus?->value,
                'next_status_label' => $nextStatus?->label(),
                'status_url' => $canChangeStatus && $nextStatus !== null
                    ? route('branch.broker.linked-bilties.payments.status', [$group, $payment], absolute: false)
                    : null,
                'lines' => array_map(fn (array $line): array => [
                    'lr_number' => $line['lr_number'],
                    'hire_number' => $line['hire_number'],
                    'balance' => $amount($line['balance']),
                    'allocation' => $amount($line['allocation']),
                    'cash' => $amount($line['cash']),
                    'offset' => $amount($line['offset']),
                ], $payment->allocation_lines),
                'vouchers' => $paymentVouchers->map($voucherPayload)->all(),
            ];
        }

        $legacyVouchers = $vouchers->whereNull('linked_bilty_group_payment_id')->values();
        if ($legacyVouchers->isNotEmpty()) {
            $rows[] = [
                'id' => 'earlier-'.$group->id,
                'payment_date' => null,
                'payment_type' => 'Earlier combined vouchers',
                'payment_mode' => null,
                'account' => null,
                'amount' => $amount(DecimalMoney::sum($legacyVouchers->pluck('amount'), 2)),
                'offset_amount' => $amount('0.00'),
                'remark' => null,
                'created_by' => null,
                'status' => null,
                'status_label' => null,
                'next_status' => null,
                'next_status_label' => null,
                'status_url' => null,
                'lines' => [],
                'vouchers' => $legacyVouchers->map($voucherPayload)->all(),
            ];
        }

        return $rows;
    }

    /**
     * Linked edit form values: shared transport details plus each member's consignment details.
     *
     * @return array<string, mixed>
     */
    protected function linkedFormValues(LinkedBiltyGroup $group, bool $maySeeFreight, FreightAmountPresentation $presentation): array
    {
        $first = $group->members->first()?->lorryReceipt;

        $vehicle = $group->vehicle;

        return [
            'lr_date' => $first?->lr_date?->toDateString() ?? $group->group_date?->toDateString(),
            'vehicle_id' => $group->vehicle_id,
            'vehicle' => $vehicle === null ? null : [
                'id' => $vehicle->id,
                'registration_number' => $vehicle->registration_number,
                'ownership' => $vehicle->ownership->value,
                'owner_party_id' => $vehicle->owner_party_id,
                'owner_name' => $vehicle->ownerParty?->name,
            ],
            'payee_party' => $group->payee === null ? null : [
                'id' => $group->payee->id,
                'name' => $group->payee->name,
                'contact_number' => $group->payee->contact_number,
            ],
            'intended_payee_type' => $first?->intended_payee_type,
            'intended_payee_party_id' => $first?->intended_payee_party_id,
            'reference_by_party_id' => $first?->reference_by_party_id,
            'reference_by' => $first?->reference_by,
            'driver_name' => $group->driver_name,
            'remarks' => $group->remarks,
            'lrs' => $group->members->map(function (LinkedBiltyGroupMember $member) use ($maySeeFreight, $presentation): array {
                $receipt = $member->lorryReceipt;

                return [
                    'lorry_receipt_id' => $receipt?->id,
                    'lr_number' => $receipt?->lr_number,
                    'billing_customer_party_id' => $receipt?->billing_customer_party_id,
                    'consignor_party_id' => $receipt?->consignor_party_id,
                    'consignee_party_id' => $receipt?->consignee_party_id,
                    'from_station_id' => $receipt?->from_station_id,
                    'to_station_id' => $receipt?->to_station_id,
                    'from_text' => $receipt?->from_text,
                    'to_text' => $receipt?->to_text,
                    'external_gr_number' => $receipt?->external_gr_number,
                    'client_invoice_number' => $receipt?->client_invoice_number,
                    'client_reference_number' => $receipt?->client_reference_number,
                    'lc_number' => $receipt?->lc_number,
                    'lc_date' => $receipt?->lc_date?->toDateString(),
                    'seal_number' => $receipt?->seal_number,
                    'gst_payable_by_selection' => $receipt?->gst_payable_by_selection,
                    'gst_payable_by_party_id' => $receipt?->gst_payable_by_party_id,
                    'gst_payable_by_party_name' => $receipt?->gst_payable_by_party_name,
                    'goods' => ($receipt === null ? collect() : $receipt->goodsRows)->map(fn (LrGoodsRow $row): array => [
                        'id' => $row->id,
                        'goods_type_id' => $row->goods_type_id,
                        'package_type_id' => $row->package_type_id,
                        'goods_description' => $row->goods_description,
                        'hsn_code' => $row->hsn_code,
                        'package_count' => $row->package_count,
                        'actual_weight' => $row->actual_weight,
                        'charged_weight' => $row->charged_weight,
                        'freight_rate_type' => $row->freight_rate_type->value,
                        'rate_semantics' => $row->rate_semantics->value,
                        'freight_rate' => $presentation->presentAmount($row->freight_rate, $maySeeFreight),
                        'goods_value' => $row->goods_value,
                    ])->values()->all(),
                ];
            })->values()->all(),
        ];
    }

    /**
     * @return array<string, string|null>
     */
    protected function payeePayload(?Party $payee): array
    {
        $accountNumber = (string) $payee?->bank_account_number;

        return [
            'id' => $payee?->id,
            'name' => $payee?->name,
            'mobile' => $payee?->contact_number,
            'short_name' => $payee?->short_name,
            'beneficiary_id' => $payee?->bank_beneficiary_id,
            'bank_name' => $payee?->bank_name,
            'bank_account_holder_name' => $payee?->bank_account_holder_name,
            'bank_account_masked' => $accountNumber === '' ? null : '•••• '.substr($accountNumber, -4),
            'bank_ifsc' => $payee?->bank_ifsc,
        ];
    }

    /**
     * @return array{actual: numeric-string, charged: numeric-string, units: int}
     */
    private function biltyWeights(LorryReceipt $receipt): array
    {
        $actual = '0.000';
        $charged = '0.000';
        $units = 0;
        foreach ($receipt->goodsRows as $row) {
            $actual = bcadd($actual, $this->decimalString($row->actual_weight, 3), 3);
            $charged = bcadd($charged, $this->decimalString($row->charged_weight, 3), 3);
            $units += (int) $row->package_count;
        }

        return ['actual' => $actual, 'charged' => $charged, 'units' => $units];
    }

    /**
     * @return numeric-string
     */
    private function decimalString(mixed $value, int $scale): string
    {
        return DecimalMoney::normalize($value, $scale);
    }
}
