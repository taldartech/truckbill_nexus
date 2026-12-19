<?php

declare(strict_types=1);

namespace App\Domains\Print;

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Company\Enums\TaxLiability;
use App\Domains\Tax\EffectiveGstConfigurationResolver;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\LorryReceipt;

/**
 * Resolves GST Payable By ticks for the cloned OwnFleet Trip Bilty template.
 * Party matching uses record IDs. GST calculations are not modified.
 */
final class OwnFleetBiltyGstPayableBy
{
    public function __construct(
        private readonly EffectiveGstConfigurationResolver $gst,
    ) {}

    /**
     * @return array{
     *     applicable: bool,
     *     tax_liability: string|null,
     *     ticked: string|null,
     *     extra_party_name: string|null,
     *     display: string,
     *     options: list<array{key: string, label: string, ticked: bool}>
     * }
     */
    public function resolve(LorryReceipt $lr, Company $company, Branch $branch): array
    {
        $effective = $this->gst->resolve($company, $branch);
        $liability = $this->historicalTaxLiability(
            $this->billedInvoiceSnapshot($lr),
            $effective->gstRateSnapshot,
            $effective->taxLiability,
        );
        $registered = $effective->registrationType !== null
            && $effective->registrationType !== GstRegistrationType::Unregistered;
        $applicable = $registered && $liability !== null;

        $ticked = null;
        $extraPartyName = null;

        if ($applicable && $liability === TaxLiability::Fcm->value) {
            $ticked = 'transport_agency';
        } elseif ($applicable && $liability === TaxLiability::Rcm->value) {
            $billingId = filled($lr->billing_customer_party_id) ? (string) $lr->billing_customer_party_id : null;
            if ($this->sameParty($billingId, $lr->consignor_party_id)) {
                $ticked = 'consignor';
            } elseif ($this->sameParty($billingId, $lr->consignee_party_id)) {
                $ticked = 'consignee';
            } elseif ($billingId !== null) {
                $extraPartyName = filled($lr->billingCustomer?->name)
                    ? (string) $lr->billingCustomer->name
                    : null;
                if ($extraPartyName !== null) {
                    $ticked = 'billing_customer';
                }
            }
        }

        $options = [
            ['key' => 'consignee', 'label' => 'Consignee', 'ticked' => $ticked === 'consignee'],
            ['key' => 'consignor', 'label' => 'Consignor', 'ticked' => $ticked === 'consignor'],
            ['key' => 'transport_agency', 'label' => 'Transport Agency', 'ticked' => $ticked === 'transport_agency'],
        ];

        if ($ticked === 'billing_customer' && $extraPartyName !== null) {
            $options[] = [
                'key' => 'billing_customer',
                'label' => $extraPartyName,
                'ticked' => true,
            ];
        }

        return [
            'applicable' => $applicable,
            'tax_liability' => $applicable ? $liability : null,
            'ticked' => $ticked,
            'extra_party_name' => $extraPartyName,
            'display' => $this->display($options),
            'options' => $options,
        ];
    }

    /**
     * Sample preview data for Print Configuration.
     *
     * @return array{
     *     applicable: bool,
     *     tax_liability: string|null,
     *     ticked: string|null,
     *     extra_party_name: string|null,
     *     display: string,
     *     options: list<array{key: string, label: string, ticked: bool}>
     * }
     */
    public function sample(): array
    {
        $options = [
            ['key' => 'consignee', 'label' => 'Consignee', 'ticked' => false],
            ['key' => 'consignor', 'label' => 'Consignor', 'ticked' => false],
            ['key' => 'transport_agency', 'label' => 'Transport Agency', 'ticked' => true],
        ];

        return [
            'applicable' => true,
            'tax_liability' => TaxLiability::Fcm->value,
            'ticked' => 'transport_agency',
            'extra_party_name' => null,
            'display' => $this->display($options),
            'options' => $options,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function billedInvoiceSnapshot(LorryReceipt $lr): ?array
    {
        $invoice = BrokerInvoice::query()
            ->where('company_id', $lr->company_id)
            ->where('status', '!=', BrokerInvoiceStatus::Cancelled)
            ->where(function ($query) use ($lr): void {
                $query->where('lorry_receipt_id', $lr->id)
                    ->orWhereHas('lines', fn ($lines) => $lines->where('lorry_receipt_id', $lr->id));
            })
            ->orderByDesc('invoice_date')
            ->orderByDesc('created_at')
            ->first();

        return is_array($invoice?->gst_rate_snapshot) ? $invoice->gst_rate_snapshot : null;
    }

    /**
     * @param  array<string, mixed>|null  $invoiceSnapshot
     * @param  array<string, mixed>|null  $gstSnapshot
     */
    private function historicalTaxLiability(?array $invoiceSnapshot, ?array $gstSnapshot, ?TaxLiability $live): ?string
    {
        foreach ([$invoiceSnapshot, $gstSnapshot] as $snapshot) {
            $fromSnapshot = strtolower(trim((string) ($snapshot['tax_liability'] ?? '')));
            if (in_array($fromSnapshot, [TaxLiability::Fcm->value, TaxLiability::Rcm->value], true)) {
                return $fromSnapshot;
            }
        }

        return $live?->value;
    }

    private function sameParty(?string $left, mixed $right): bool
    {
        return $left !== null && filled($right) && $left === (string) $right;
    }

    /**
     * @param  list<array{key: string, label: string, ticked: bool}>  $options
     */
    private function display(array $options): string
    {
        return collect($options)
            ->map(fn (array $option): string => $option['label'].' '.($option['ticked'] ? '☑' : '☐'))
            ->implode('   ');
    }
}
