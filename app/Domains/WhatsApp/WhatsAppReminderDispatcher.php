<?php

declare(strict_types=1);

namespace App\Domains\WhatsApp;

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Master\Party\PartyService;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\LrEwayBill;
use App\Models\Party;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Daily WhatsApp reminders that no other scheduled job covers. Each record is
 * reminded once: the date windows keep old records from being messaged when a
 * company first switches a reminder on, and dedupe keys cover repeated runs.
 */
final class WhatsAppReminderDispatcher
{
    private const LICENCE_DAYS_BEFORE = 15;

    private const EWAY_BILL_DAYS_BEFORE = 1;

    private const POD_DAYS_AFTER_DELIVERY = 3;

    private const CATCH_UP_DAYS = 7;

    public function __construct(
        private readonly WhatsAppNotificationService $notifications,
        private readonly PartyService $parties,
    ) {}

    public function dispatchForCompany(Company $company): void
    {
        $today = CompanyBusinessClock::now($company)->startOfDay();

        if ($this->notifications->isAutomatic($company, null, 'driver.licence.expiring')) {
            $this->driverLicences($company);
        }
        if ($this->notifications->isAutomatic($company, null, 'bilty.eway_bill.expiring')) {
            $this->ewayBills($company, $today);
        }
        if ($this->notifications->isAutomatic($company, null, 'bilty.pod.pending')) {
            $this->pendingPods($company, $today);
        }
        if ($this->notifications->isAutomatic($company, null, 'invoice.payment.outstanding')) {
            $this->outstandingPayments($company, $today);
        }
    }

    private function driverLicences(Company $company): void
    {
        $expiries = $this->parties->driverLicencesExpiringWithin($company, self::LICENCE_DAYS_BEFORE);

        Party::query()
            ->where('company_id', $company->id)
            ->whereKey(array_keys($expiries))
            ->each(function (Party $driver) use ($company, $expiries): void {
                $expiry = $expiries[$driver->id];
                $this->notifications->alertCompany(
                    $company,
                    null,
                    'driver.licence.expiring',
                    'Licence of '.$driver->name,
                    [
                        'driver_name' => $driver->name,
                        'document_type' => 'Driving licence',
                        'expiry_date' => $expiry->format('d M Y'),
                    ],
                    'driver.licence.expiring:'.$driver->id.':'.$expiry->toDateString(),
                    'party',
                    $driver->id,
                );
            });
    }

    private function ewayBills(Company $company, CarbonImmutable $today): void
    {
        LrEwayBill::query()
            ->with('lorryReceipt.branch')
            ->where('company_id', $company->id)
            ->whereDate('valid_until', '>=', $today)
            ->whereDate('valid_until', '<=', $today->addDays(self::EWAY_BILL_DAYS_BEFORE))
            ->whereHas('lorryReceipt', fn (Builder $query) => $query->whereNotIn('status', [
                LrStatus::Delivered->value,
                LrStatus::Invoiced->value,
                LrStatus::Cancelled->value,
            ]))
            ->each(function (LrEwayBill $bill) use ($company): void {
                $lorryReceipt = $bill->lorryReceipt;
                if ($lorryReceipt === null || $bill->valid_until === null) {
                    return;
                }
                $this->notifications->alertCompany(
                    $company,
                    $lorryReceipt->branch,
                    'bilty.eway_bill.expiring',
                    'E-Way Bill '.$bill->ewb_number,
                    [
                        'eway_bill_number' => $bill->ewb_number,
                        'lr_number' => $lorryReceipt->lr_number,
                        'expiry_date' => $bill->valid_until->format('d M Y'),
                    ],
                    'bilty.eway_bill.expiring:'.$bill->id.':'.$bill->valid_until->toDateString(),
                    'lorry_receipt',
                    $lorryReceipt->id,
                );
            });
    }

    private function pendingPods(Company $company, CarbonImmutable $today): void
    {
        $deliveredBefore = $today->subDays(self::POD_DAYS_AFTER_DELIVERY)->addDay();

        LorryReceipt::query()
            ->with('branch')
            ->where('company_id', $company->id)
            ->where('workflow_context', LrWorkflowContext::Broker->value)
            ->awaitingPod()
            ->where('delivered_at', '<', $deliveredBefore->utc())
            ->where('delivered_at', '>=', $deliveredBefore->subDays(self::CATCH_UP_DAYS)->utc())
            ->each(function (LorryReceipt $lorryReceipt) use ($company): void {
                $this->notifications->alertCompany(
                    $company,
                    $lorryReceipt->branch,
                    'bilty.pod.pending',
                    'POD of Bilty '.$lorryReceipt->lr_number,
                    [
                        'lr_number' => $lorryReceipt->lr_number,
                        'delivered_on' => $lorryReceipt->delivered_at?->setTimezone(CompanyBusinessClock::timezone($company))->format('d M Y'),
                    ],
                    'bilty.pod.pending:'.$lorryReceipt->id,
                    'lorry_receipt',
                    $lorryReceipt->id,
                );
            });
    }

    /**
     * One reminder per invoice, on the first run after its due date.
     */
    private function outstandingPayments(Company $company, CarbonImmutable $today): void
    {
        $oldest = $today->subDays(self::CATCH_UP_DAYS);
        $credit = BrokerInvoice::DEFAULT_CREDIT_DAYS;

        BrokerInvoice::query()
            ->with(['billingCustomer', 'branch'])
            ->where('company_id', $company->id)
            ->whereIn('status', [BrokerInvoiceStatus::Issued->value, BrokerInvoiceStatus::Paid->value])
            ->where('balance_due', '>', 0)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $due) => $due
                    ->whereDate('due_date', '<', $today)
                    ->whereDate('due_date', '>=', $oldest))
                ->orWhere(fn (Builder $fallback) => $fallback
                    ->whereNull('due_date')
                    ->whereDate('invoice_date', '<', $today->subDays($credit))
                    ->whereDate('invoice_date', '>=', $oldest->subDays($credit))))
            ->each(function (BrokerInvoice $invoice) use ($company): void {
                if ($invoice->branch === null) {
                    return;
                }
                $this->notifications->notifyParty(
                    $company,
                    $invoice->branch,
                    'invoice.payment.outstanding',
                    $invoice->billingCustomer,
                    'Payment for Invoice '.$invoice->invoice_number,
                    [
                        'invoice_number' => $invoice->invoice_number,
                        'amount' => 'INR '.number_format((float) $invoice->balance_due, 2),
                        'due_date' => $invoice->effectiveDueDate()?->format('d M Y'),
                    ],
                    'invoice.payment.outstanding:'.$invoice->id,
                    'broker_invoice',
                    $invoice->id,
                );
            });
    }
}
