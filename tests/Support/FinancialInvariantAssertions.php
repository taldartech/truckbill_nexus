<?php

use App\Domains\Accounting\Enums\AccountingPostingStatus;
use App\Domains\Broker\Enums\BookBalanceEntryType;
use App\Domains\Broker\Enums\BrokerAdjustmentType;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\LorryHire\LorryHireCalculationService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Models\AccountingPostingLink;
use App\Models\BrokerInvoice;
use App\Models\LorryHire;
use App\Models\TransporterVoucher;
use PHPUnit\Framework\Assert;

if (! function_exists('financialOwnFleetInvoiceReady')) {
    /**
     * @param  array<string, mixed>  $ctx
     */
    function financialOwnFleetInvoiceReady(array $ctx): BrokerInvoice
    {
        tripEnsureCompanyGstSnapshot($ctx['company']);
        $customer = tripCreateBillingCustomer($ctx, 'AAAHP9999A');
        $trip = tripCreatePendingTrip($ctx);
        $lr = $trip->lorryReceipt()->firstOrFail();
        tripAssignBillingCustomer($lr, $customer, $ctx);
        tripCompleteTrip($ctx, $trip->fresh());
        $lr->forceFill([
            'status' => LrStatus::Delivered,
            'delivered_at' => now(),
        ])->save();
        $trip->forceFill(['status' => TripStatus::Completed])->save();
        $ftl = app(FtlInvoiceService::class);
        $number = $ftl->suggestedInvoiceNumber($ctx['company']);

        return $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
            'billing_customer_party_id' => $customer->id,
            'lorry_receipt_ids' => [$lr->fresh()->id],
            'invoice_number' => $number,
            'suggested_invoice_number' => $number,
            'invoice_date' => tripCompanyToday($ctx),
            'credit_days' => 30,
        ]);
    }
}

if (! function_exists('assertBcEqual')) {
    function assertBcEqual(string $expected, string $actual, string $label = 'amount'): void
    {
        Assert::assertSame(
            bcmul($expected, '1', 2),
            bcmul($actual, '1', 2),
            $label.' expected '.$expected.' but got '.$actual,
        );
    }
}

if (! function_exists('brokerInvoiceSettledTotal')) {
    function brokerInvoiceSettledTotal(BrokerInvoice $invoice): string
    {
        $invoice->loadMissing('payments');
        $total = '0.00';

        foreach ($invoice->payments as $payment) {
            $settlement = bcadd(
                (string) $payment->amount_received,
                bcadd((string) $payment->tds_amount, (string) $payment->deduction_amount, 2),
                2,
            );
            $total = bcadd($total, $settlement, 2);
        }

        return $total;
    }
}

if (! function_exists('assertOwnFleetInvoiceSettlementInvariant')) {
    function assertOwnFleetInvoiceSettlementInvariant(BrokerInvoice $invoice): void
    {
        assertBrokerInvoiceSettlementInvariant($invoice);
    }
}

if (! function_exists('assertBrokerInvoiceSettlementInvariant')) {
    function assertBrokerInvoiceSettlementInvariant(BrokerInvoice $invoice): void
    {
        $invoice->refresh();
        $settled = brokerInvoiceSettledTotal($invoice);
        $reconciled = bcadd($settled, (string) $invoice->balance_due, 2);
        assertBcEqual((string) $invoice->invoice_total, $reconciled, 'Broker invoice_total = payments settled + balance');
    }
}

if (! function_exists('assertLorryHirePayableInvariant')) {
    function assertLorryHirePayableInvariant(LorryHire $hire): void
    {
        $hire->refresh();
        $hire->load([
            'vouchers',
            'adjustments',
            'bookBalanceEntries',
            'customAmounts',
        ]);

        // Compute net payable independently from persisted hire columns, adjustments, and custom amounts.
        $freightTotal = bcmul((string) $hire->freight_total, '1', 2);
        $tdsAmount = bcmul((string) $hire->tds_amount, '1', 2);

        $customAmountsTotal = '0.00';
        foreach ($hire->customAmounts as $customAmount) {
            $customAmountsTotal = bcadd($customAmountsTotal, bcmul((string) $customAmount->amount, '1', 2), 2);
        }

        $positiveAdjustments = '0.00';
        $negativeAdjustments = '0.00';
        foreach ($hire->adjustments as $adjustment) {
            if ($adjustment->type === BrokerAdjustmentType::UnloadingWeight) {
                continue;
            }
            $amount = bcmul((string) $adjustment->amount, '1', 2);
            if (in_array($adjustment->type, [BrokerAdjustmentType::Detention, BrokerAdjustmentType::Deviation], true)) {
                $positiveAdjustments = bcadd($positiveAdjustments, $amount, 2);
            } else {
                $negativeAdjustments = bcadd($negativeAdjustments, $amount, 2);
            }
        }

        $expectedNetPayable = bcsub(
            bcsub(bcadd(bcadd($freightTotal, $positiveAdjustments, 2), $customAmountsTotal, 2), $negativeAdjustments, 2),
            $tdsAmount,
            2,
        );

        // Compute voucher totals independently by lifecycle status and mode from persisted Voucher records.
        $paidFromVouchers = '0.00';
        $inProgressFromVouchers = '0.00';
        $pendingFromVouchers = '0.00';
        $activeFromVouchers = '0.00';
        $adjustInAdvanceVouchersTotal = '0.00';

        foreach ($hire->vouchers as $voucher) {
            $amount = bcmul((string) $voucher->amount, '1', 2);
            if (! in_array($voucher->status, [VoucherStatus::Pending, VoucherStatus::InProgress, VoucherStatus::Paid], true)) {
                continue;
            }

            $activeFromVouchers = bcadd($activeFromVouchers, $amount, 2);

            if ($voucher->status === VoucherStatus::Paid) {
                $paidFromVouchers = bcadd($paidFromVouchers, $amount, 2);
            } elseif ($voucher->status === VoucherStatus::InProgress) {
                $inProgressFromVouchers = bcadd($inProgressFromVouchers, $amount, 2);
            } else {
                $pendingFromVouchers = bcadd($pendingFromVouchers, $amount, 2);
            }

            if ($voucher->payment_mode === VoucherPaymentMode::AdjustInAdvance) {
                $adjustInAdvanceVouchersTotal = bcadd($adjustInAdvanceVouchersTotal, $amount, 2);
            }
        }

        // Compute Book Balance adjustments independently (AdjustInAdvanceVoucher pairs with active AdjustInAdvance vouchers,
        // and cancelled AdjustInAdvance reservations pair with transporter_voucher_cancelled ReversalCompensation).
        $bookDelta = '0.00';
        $adjustInAdvanceBookNet = '0.00';
        foreach ($hire->bookBalanceEntries as $entry) {
            $amount = bcmul((string) $entry->amount, '1', 2);
            if ($entry->entry_type === BookBalanceEntryType::AdjustInAdvanceVoucher) {
                $adjustInAdvanceBookNet = bcadd($adjustInAdvanceBookNet, $amount, 2);

                continue;
            }
            if ($entry->entry_type === BookBalanceEntryType::ReversalCompensation
                && $entry->source_type === 'transporter_voucher_cancelled') {
                $adjustInAdvanceBookNet = bcadd($adjustInAdvanceBookNet, $amount, 2);
            }
            $bookDelta = bcadd($bookDelta, $amount, 2);
        }

        assertBcEqual(
            bcmul($adjustInAdvanceVouchersTotal, '-1', 2),
            $adjustInAdvanceBookNet,
            'Adjust in Advance book entries net of cancellations offset active AdjustInAdvance vouchers',
        );

        // Immediate deduction invariant: every active voucher (Pending, In Progress, Paid) reduces operational outstanding.
        $expectedOutstanding = bcadd(bcsub($expectedNetPayable, $activeFromVouchers, 2), $bookDelta, 2);

        assertBcEqual($paidFromVouchers, (string) $hire->paid_amount, 'Lorry hire paid_amount equals actual paid voucher total');
        assertBcEqual($expectedOutstanding, (string) $hire->outstanding_amount, 'Lorry hire outstanding_amount matches immediate voucher deduction invariant');

        $unpaidReserved = bcadd($pendingFromVouchers, $inProgressFromVouchers, 2);
        assertBcEqual(
            $activeFromVouchers,
            bcadd((string) $hire->paid_amount, $unpaidReserved, 2),
            'Total active vouchers equal actual paid plus unpaid reserved vouchers',
        );

        $reconciled = bcadd($activeFromVouchers, (string) $hire->outstanding_amount, 2);
        assertBcEqual($expectedNetPayable, bcsub($reconciled, $bookDelta, 2), 'Lorry hire net_payable = active vouchers + outstanding - book delta');

        // Confirm domain calculation summary aligns with independent aggregates.
        $summary = app(LorryHireCalculationService::class)->summarize($hire);
        assertBcEqual($expectedNetPayable, $summary['net_payable'], 'Lorry hire net_payable matches calculation');
        assertBcEqual($paidFromVouchers, $summary['paid_voucher_amount'], 'Summary paid_voucher_amount matches persisted paid vouchers');
        assertBcEqual($inProgressFromVouchers, $summary['in_progress_voucher_amount'], 'Summary in_progress_voucher_amount matches persisted in-progress vouchers');
        assertBcEqual($pendingFromVouchers, $summary['pending_voucher_amount'], 'Summary pending_voucher_amount matches persisted pending vouchers');
        assertBcEqual($activeFromVouchers, $summary['active_voucher_amount'], 'Summary active_voucher_amount matches persisted active vouchers');
        assertBcEqual($expectedOutstanding, $summary['outstanding_amount'], 'Lorry hire outstanding matches calculation');

        // Actual Cash/Bank GL voucher postings occur strictly when vouchers transition to Paid (and accounting is posted for the hire).
        $hirePosted = AccountingPostingLink::query()
            ->where('company_id', $hire->company_id)
            ->where('source_type', LorryHire::class)
            ->where('source_id', $hire->id)
            ->where('posting_purpose', 'hire_recognized')
            ->where('status', AccountingPostingStatus::Posted->value)
            ->exists();

        foreach ($hire->vouchers as $voucher) {
            $postedLinks = AccountingPostingLink::query()
                ->where('company_id', $hire->company_id)
                ->where('source_type', TransporterVoucher::class)
                ->where('source_id', $voucher->id)
                ->where('posting_purpose', 'transporter_voucher_paid')
                ->where('status', AccountingPostingStatus::Posted->value)
                ->with('voucher.lines')
                ->get();

            if (! $hirePosted || $voucher->status !== VoucherStatus::Paid) {
                Assert::assertCount(
                    0,
                    $postedLinks,
                    'Unpaid vouchers and non-accounting hires must have zero GL voucher postings',
                );

                continue;
            }

            if (in_array($voucher->payment_mode, [VoucherPaymentMode::Cash, VoucherPaymentMode::Bank], true)) {
                Assert::assertCount(1, $postedLinks, 'Paid Cash/Bank voucher must post exactly one GL voucher');
                $accountingVoucher = $postedLinks->first()?->voucher;
                Assert::assertNotNull($accountingVoucher, 'Paid Cash/Bank posting link must reference an AccountingVoucher');

                $debits = '0.00';
                $credits = '0.00';
                foreach ($accountingVoucher->lines as $line) {
                    $debits = bcadd($debits, bcmul((string) $line->debit_amount, '1', 2), 2);
                    $credits = bcadd($credits, bcmul((string) $line->credit_amount, '1', 2), 2);
                }

                assertBcEqual(bcmul((string) $voucher->amount, '1', 2), $debits, 'Paid Cash/Bank accounting debit equals voucher amount');
                assertBcEqual($debits, $credits, 'Paid Cash/Bank accounting voucher must balance');
            }
        }
    }
}
