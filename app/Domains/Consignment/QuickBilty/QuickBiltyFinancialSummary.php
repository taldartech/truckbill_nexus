<?php

declare(strict_types=1);

namespace App\Domains\Consignment\QuickBilty;

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\LorryHire\LorryHireCalculationService;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceCalculator;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\User;
use App\Support\Presentation\FreightAmountPresentation;
use Illuminate\Support\Collection;

/**
 * Permission-aware financial strip using existing calculation services only.
 */
final class QuickBiltyFinancialSummary
{
    public function __construct(
        private readonly FtlInvoiceCalculator $ftlCalculator = new FtlInvoiceCalculator,
        private readonly LorryHireCalculationService $hireCalculator = new LorryHireCalculationService,
        private readonly FreightAmountPresentation $freightPresentation = new FreightAmountPresentation,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
    ) {}

    /**
     * @return array{
     *     may_see_freight: bool,
     *     metrics: list<array{key: string, label: string, amount: string|null, tone: string, note: string|null, shared: bool}>,
     *     notes: list<string>
     * }
     */
    public function summarize(
        User $actor,
        Company $company,
        Branch $branch,
        LorryReceipt $lr,
    ): array {
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $context = $lr->workflow_context instanceof LrWorkflowContext
            ? $lr->workflow_context
            : LrWorkflowContext::from((string) $lr->workflow_context);

        $lineAmounts = $this->ftlCalculator->lineAmounts([$lr]);
        $line = $lineAmounts[(string) $lr->id] ?? [
            'freight_amount' => (string) ($lr->freight_total ?? '0.00'),
            'charges_amount' => (string) ($lr->additional_charges_total ?? '0.00'),
            'shortage_damage_amount' => '0.00',
            'line_total' => (string) ($lr->freight_total ?? '0.00'),
        ];

        $metrics = [];
        $notes = [];

        $metrics[] = $this->metric(
            'customer_freight',
            'Customer freight',
            $this->freightPresentation->presentAmount($line['freight_amount'], $maySeeFreight),
            'info',
        );
        $metrics[] = $this->metric(
            'additional_charges',
            'Additional charges',
            $this->freightPresentation->presentAmount($line['charges_amount'], $maySeeFreight),
            'info',
        );

        if (bccomp((string) $line['shortage_damage_amount'], '0', 2) === 1) {
            $metrics[] = $this->metric(
                'deductions',
                'Shortage / damage',
                $this->freightPresentation->presentAmount($line['shortage_damage_amount'], $maySeeFreight),
                'negative',
            );
        }

        $metrics[] = $this->metric(
            'billable',
            'Billable amount',
            $this->freightPresentation->presentAmount($line['line_total'], $maySeeFreight),
            'emphasis',
        );

        $invoices = $this->activeInvoices($lr);
        $invoiceCount = $invoices->count();
        $sharedInvoices = $invoices->filter(function (BrokerInvoice $invoice): bool {
            if (! $invoice->relationLoaded('lines')) {
                return false;
            }

            return $invoice->lines
                ->whereNull('deleted_at')
                ->pluck('lorry_receipt_id')
                ->unique()
                ->count() > 1;
        });

        $biltyLineTotal = (string) $line['line_total'];
        $invoicedAttributed = '0.00';
        $receivedAttributed = '0.00';
        $invoiceBalanceShared = '0.00';
        $hasShared = $sharedInvoices->isNotEmpty();

        foreach ($invoices as $invoice) {
            $invoiceTotal = (string) ($invoice->invoice_total ?? '0.00');
            $received = (string) ($invoice->amount_received ?? '0.00');
            $balance = (string) ($invoice->balance_due ?? '0.00');
            $isShared = $sharedInvoices->contains(fn (BrokerInvoice $row): bool => $row->id === $invoice->id);

            if ($isShared) {
                // Attribute only the bilty line total toward invoiced; keep payment as shared invoice-level.
                $invoicedAttributed = bcadd($invoicedAttributed, $biltyLineTotal, 2);
                $invoiceBalanceShared = bcadd($invoiceBalanceShared, $balance, 2);
                $notes[] = sprintf(
                    'Invoice %s covers multiple bilties — payment/outstanding shown as shared invoice totals.',
                    (string) $invoice->invoice_number,
                );
            } else {
                $invoicedAttributed = bcadd($invoicedAttributed, $invoiceTotal, 2);
                $receivedAttributed = bcadd($receivedAttributed, $received, 2);
            }
        }

        $unbilled = bcsub($biltyLineTotal, $invoicedAttributed, 2);
        if (bccomp($unbilled, '0', 2) === -1) {
            $unbilled = '0.00';
        }

        $metrics[] = $this->metric(
            'invoiced',
            'Invoiced (bilty)',
            $this->freightPresentation->presentAmount($invoicedAttributed, $maySeeFreight),
            'info',
            $invoiceCount > 1 ? $invoiceCount.' invoice(s)' : null,
        );
        $metrics[] = $this->metric(
            'unbilled',
            'Unbilled',
            $this->freightPresentation->presentAmount($unbilled, $maySeeFreight),
            bccomp($unbilled, '0', 2) === 1 ? 'warning' : 'positive',
        );

        if (! $hasShared) {
            $metrics[] = $this->metric(
                'received',
                'Received',
                $this->freightPresentation->presentAmount($receivedAttributed, $maySeeFreight),
                'positive',
            );
            $customerOutstanding = bcsub($invoicedAttributed, $receivedAttributed, 2);
            if (bccomp($customerOutstanding, '0', 2) === -1) {
                $customerOutstanding = '0.00';
            }
            $metrics[] = $this->metric(
                'customer_outstanding',
                'Customer outstanding',
                $this->freightPresentation->presentAmount($customerOutstanding, $maySeeFreight),
                bccomp($customerOutstanding, '0', 2) === 1 ? 'warning' : 'positive',
            );
        } else {
            $metrics[] = $this->metric(
                'shared_invoice_balance',
                'Shared invoice balance due',
                $this->freightPresentation->presentAmount($invoiceBalanceShared, $maySeeFreight),
                'warning',
                'Invoice-level (not bilty-allocated)',
                shared: true,
            );
        }

        if ($context === LrWorkflowContext::Broker && $lr->lorryHire !== null) {
            $canViewHire = $this->authorizer->allowsCustomer(
                $actor,
                PermissionCodes::BROKER_LORRY_HIRE_VIEW,
                $company,
                $branch,
            );
            if ($canViewHire) {
                $hireSummary = $this->hireCalculator->summarize($lr->lorryHire);
                $metrics[] = $this->metric(
                    'transporter_freight',
                    'Transporter freight / hire',
                    $this->freightPresentation->presentAmount($hireSummary['freight_total'], $maySeeFreight),
                    'info',
                );
                $metrics[] = $this->metric(
                    'transporter_payable',
                    'Transporter payable',
                    $this->freightPresentation->presentAmount($hireSummary['remaining_payable'], $maySeeFreight),
                    bccomp((string) $hireSummary['remaining_payable'], '0', 2) === 1 ? 'warning' : 'positive',
                );
                $metrics[] = $this->metric(
                    'transporter_paid',
                    'Transporter paid / reserved',
                    $this->freightPresentation->presentAmount($hireSummary['active_voucher_amount'], $maySeeFreight),
                    'positive',
                );
            }
        }

        if ($context === LrWorkflowContext::OwnFleet) {
            $trip = $lr->linkedTrip ?? $lr->trip;
            $expenseTotal = '0.00';
            if ($trip !== null && $trip->relationLoaded('expenses')) {
                foreach ($trip->expenses as $expense) {
                    $expenseTotal = bcadd($expenseTotal, (string) ($expense->amount ?? '0'), 2);
                }
            }

            $metrics[] = $this->metric(
                'trip_expenses',
                'Trip expenses',
                $this->freightPresentation->presentAmount($expenseTotal, $maySeeFreight),
                'negative',
            );

            $profit = bcsub($biltyLineTotal, $expenseTotal, 2);
            $metrics[] = $this->metric(
                'operational_profit',
                'Operational estimate (freight − expenses)',
                $this->freightPresentation->presentAmount($profit, $maySeeFreight),
                bccomp($profit, '0', 2) === -1 ? 'negative' : 'positive',
                'Not accounting P&L',
            );
        }

        if ($context === LrWorkflowContext::Partload) {
            $term = $lr->freight_payment_term instanceof PartloadFreightPaymentTerm
                ? $lr->freight_payment_term
                : PartloadFreightPaymentTerm::tryFrom((string) ($lr->freight_payment_term ?? ''));
            if ($term !== null) {
                $notes[] = 'Partload payment term: '.$term->label();
            }
            if ($term === PartloadFreightPaymentTerm::Paid) {
                $notes[] = 'Paid at booking — customer invoice not applicable.';
            } elseif ($term === PartloadFreightPaymentTerm::ToPay) {
                $notes[] = 'To Pay — settlement via delivery receipt, not TBB invoice.';
            } elseif ($term === PartloadFreightPaymentTerm::Foc) {
                $notes[] = 'FOC — zero freight collection.';
            }
            if ($lr->less_advance_received !== null && bccomp((string) $lr->less_advance_received, '0', 2) === 1) {
                $metrics[] = $this->metric(
                    'advance_received',
                    'Advance received',
                    $this->freightPresentation->presentAmount((string) $lr->less_advance_received, $maySeeFreight),
                    'positive',
                    'Bilty-level advance (not invoice payment)',
                );
            }
        }

        return [
            'may_see_freight' => $maySeeFreight,
            'metrics' => array_values(array_filter(
                $metrics,
                static fn (array $metric): bool => $metric['amount'] !== null || ! $maySeeFreight,
            )),
            'notes' => array_values(array_unique($notes)),
        ];
    }

    /**
     * @return Collection<int, BrokerInvoice>
     */
    private function activeInvoices(LorryReceipt $lr)
    {
        if (! $lr->relationLoaded('brokerInvoiceLines')) {
            return collect();
        }

        return $lr->brokerInvoiceLines
            ->filter(static fn ($line): bool => $line->deleted_at === null)
            ->map(static fn ($line) => $line->brokerInvoice)
            ->filter(static function ($invoice): bool {
                if (! $invoice instanceof BrokerInvoice || $invoice->deleted_at !== null) {
                    return false;
                }
                $status = $invoice->status instanceof BrokerInvoiceStatus
                    ? $invoice->status
                    : BrokerInvoiceStatus::tryFrom((string) $invoice->status);

                return $status !== BrokerInvoiceStatus::Cancelled;
            })
            ->unique('id')
            ->values();
    }

    /**
     * @return array{key: string, label: string, amount: string|null, tone: string, note: string|null, shared: bool}
     */
    private function metric(
        string $key,
        string $label,
        ?string $amount,
        string $tone,
        ?string $note = null,
        bool $shared = false,
    ): array {
        return [
            'key' => $key,
            'label' => $label,
            'amount' => $amount,
            'tone' => $tone,
            'note' => $note,
            'shared' => $shared,
        ];
    }
}
