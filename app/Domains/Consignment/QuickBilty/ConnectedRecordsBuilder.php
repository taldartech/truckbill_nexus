<?php

declare(strict_types=1);

namespace App\Domains\Consignment\QuickBilty;

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceAccess;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\User;
use App\Support\Presentation\FreightAmountPresentation;

/**
 * Permission-filtered invoices and receipts for a bilty overview.
 */
final class ConnectedRecordsBuilder
{
    public function __construct(
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly FreightAmountPresentation $freightPresentation = new FreightAmountPresentation,
        private readonly FtlInvoiceAccess $invoiceAccess = new FtlInvoiceAccess(new CompanyCapabilityResolver),
    ) {}

    /**
     * @return list<array{key: string, title: string, records: list<array<string, mixed>>}>
     */
    public function build(
        User $actor,
        Company $company,
        Branch $branch,
        LorryReceipt $lr,
    ): array {
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $canViewInvoice = $this->allows($actor, $company, $branch, PermissionCodes::INVOICE_VIEW)
            || $this->allows($actor, $company, $branch, PermissionCodes::BROKER_INVOICE_VIEW);
        if (! $canViewInvoice || ! $this->biltyUsesCustomerInvoice($lr)) {
            return [];
        }

        $invoiceRecords = [];
        if ($lr->relationLoaded('brokerInvoiceLines')) {
            $invoiceRecords = $lr->brokerInvoiceLines
                ->filter(static fn ($line): bool => $line->deleted_at === null && $line->brokerInvoice !== null)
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
                ->map(function (BrokerInvoice $invoice) use ($maySeeFreight, $actor, $company, $branch, $lr): array {
                    $payments = [];
                    if ($invoice->relationLoaded('payments')
                        && $this->allows($actor, $company, $branch, PermissionCodes::PAYMENT_VIEW)) {
                        $payments = $invoice->payments
                            ->whereNull('deleted_at')
                            ->values()
                            ->map(function ($payment) use ($maySeeFreight, $invoice): array {
                                $mode = filled($payment->payment_mode)
                                    ? str_replace('_', ' ', ucfirst((string) $payment->payment_mode))
                                    : null;
                                $amount = $this->freightPresentation->presentAmount(
                                    $payment->amount_received,
                                    $maySeeFreight,
                                );

                                return [
                                    'label' => (string) ($payment->receipt_number ?? 'Receipt'),
                                    'date' => $payment->payment_date?->toDateString(),
                                    'mode' => $mode,
                                    'amount' => $amount,
                                    'show_url' => route(
                                        'branch.broker.invoices.payments.print',
                                        [$invoice, $payment],
                                        absolute: false,
                                    ),
                                ];
                            })
                            ->all();
                    }

                    $invoiceNumber = (string) ($invoice->manual_invoice_number ?: $invoice->invoice_number ?: 'Invoice');
                    $total = $this->freightPresentation->presentAmount($invoice->invoice_total, $maySeeFreight);
                    $paid = $this->freightPresentation->presentAmount($invoice->amount_received, $maySeeFreight);
                    $balance = $this->freightPresentation->presentAmount($invoice->balance_due, $maySeeFreight);

                    return [
                        'label' => $invoiceNumber,
                        'date' => $invoice->invoice_date?->toDateString(),
                        'status' => (string) ($invoice->payment_status?->value ?? $invoice->payment_status),
                        'total' => $total,
                        'paid' => $paid,
                        'balance' => $balance,
                        'show_url' => route('branch.broker.invoices.show', [$invoice], absolute: false),
                        'print_url' => $this->invoicePrintUrl($actor, $company, $branch, $invoice, $lr),
                        'children' => $payments,
                    ];
                })
                ->values()
                ->all();
        }

        return [[
            'key' => 'invoices',
            'title' => 'Invoices & receipts',
            'records' => $invoiceRecords,
            'empty_text' => 'No invoices or receipts recorded for this bilty.',
        ]];
    }

    private function biltyUsesCustomerInvoice(LorryReceipt $lr): bool
    {
        $context = $lr->workflow_context instanceof LrWorkflowContext
            ? $lr->workflow_context
            : LrWorkflowContext::tryFrom((string) $lr->workflow_context);

        if ($context !== LrWorkflowContext::Partload) {
            return true;
        }

        $term = $lr->freight_payment_term instanceof PartloadFreightPaymentTerm
            ? $lr->freight_payment_term
            : PartloadFreightPaymentTerm::tryFrom((string) ($lr->freight_payment_term ?? ''));

        return $term === PartloadFreightPaymentTerm::ToBeBilled;
    }

    private function invoicePrintUrl(
        User $actor,
        Company $company,
        Branch $branch,
        BrokerInvoice $invoice,
        LorryReceipt $lr,
    ): ?string {
        if (! $this->mayPrintInvoice($actor, $company, $branch, $invoice, $lr)) {
            return null;
        }

        return route('branch.broker.invoices.print', [$invoice], absolute: false);
    }

    private function mayPrintInvoice(
        User $actor,
        Company $company,
        Branch $branch,
        BrokerInvoice $invoice,
        LorryReceipt $lr,
    ): bool {
        $required = [];
        if ($invoice->relationLoaded('lines')) {
            foreach ($invoice->lines as $line) {
                $receipt = $line->lorryReceipt;
                if (! $receipt instanceof LorryReceipt) {
                    continue;
                }
                $context = $receipt->workflow_context instanceof LrWorkflowContext
                    ? $receipt->workflow_context
                    : LrWorkflowContext::tryFrom((string) $receipt->workflow_context);
                if ($context !== null) {
                    $required[$context->value] = $context;
                }
            }
        }

        if ($required === []) {
            $context = $lr->workflow_context instanceof LrWorkflowContext
                ? $lr->workflow_context
                : LrWorkflowContext::tryFrom((string) $lr->workflow_context);
            if ($context === null) {
                return false;
            }
            $required[$context->value] = $context;
        }

        $allowed = $this->invoiceAccess->printableContexts($actor, $company, $branch);
        foreach ($required as $context) {
            if (! in_array($context, $allowed, true)) {
                return false;
            }
        }

        return true;
    }

    private function allows(User $actor, Company $company, Branch $branch, string $code): bool
    {
        return $this->authorizer->allowsCustomer($actor, $code, $company, $branch);
    }
}
