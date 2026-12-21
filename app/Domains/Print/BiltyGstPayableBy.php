<?php

declare(strict_types=1);

namespace App\Domains\Print;

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Company\Enums\TaxLiability;
use App\Domains\Consignment\Enums\GstPayableBySelection;
use App\Domains\Tax\EffectiveGstConfigurationResolver;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\Party;

/**
 * Resolves GST Payable By ticks for Bilty view and print.
 * Manual selections override the declaration only; GST calculations stay unchanged.
 */
final class BiltyGstPayableBy
{
    public function __construct(
        private readonly EffectiveGstConfigurationResolver $gst,
    ) {}

    /**
     * @return array{
     *     applicable: bool,
     *     tax_liability: string|null,
     *     selection: string,
     *     ticked: string|null,
     *     extra_party_name: string|null,
     *     display: string,
     *     print_display: string,
     *     options: list<array{key: string, label: string, ticked: bool}>
     * }
     */
    public function resolve(LorryReceipt $lr, Company $company, Branch $branch): array
    {
        $effective = $this->gst->resolve($company, $branch);
        $liability = $this->storedOrHistoricalLiability($lr, $effective->gstRateSnapshot, $effective->taxLiability);
        $registered = $effective->registrationType !== null
            && $effective->registrationType !== GstRegistrationType::Unregistered;
        $applicable = $registered && $liability !== null;

        $selection = GstPayableBySelection::tryFrom((string) ($lr->gst_payable_by_selection ?? ''))
            ?? GstPayableBySelection::Automatic;
        $hasManualSelection = filled($lr->gst_payable_by_selection)
            && $selection !== GstPayableBySelection::Automatic;

        $ticked = null;
        $extraPartyName = null;

        if ($applicable) {
            if ($selection === GstPayableBySelection::Automatic) {
                [$ticked, $extraPartyName] = $this->automaticTick($lr, $liability);
            } else {
                [$ticked, $extraPartyName] = $this->manualTick($lr, $selection);
            }
        } elseif ($hasManualSelection) {
            [$ticked, $extraPartyName] = $this->manualTick($lr, $selection);
        }

        $displayApplicable = $applicable || $ticked !== null;
        $options = $this->options($ticked, $extraPartyName, $selection);

        return [
            'applicable' => $displayApplicable,
            'tax_liability' => $applicable ? $liability : null,
            'selection' => $selection->value,
            'ticked' => $ticked,
            'extra_party_name' => $extraPartyName,
            'display' => $this->display($options),
            'print_display' => $this->display($options, printSafe: true),
            'options' => $options,
        ];
    }

    public function isApplicable(Company $company, Branch $branch): bool
    {
        $effective = $this->gst->resolve($company, $branch);
        $registered = $effective->registrationType !== null
            && $effective->registrationType !== GstRegistrationType::Unregistered;
        $liability = $effective->taxLiability?->value;
        $rate = (float) ($effective->gstRateSnapshot['rate_percent'] ?? 0);

        return $registered && $liability !== null && $rate > 0;
    }

    /**
     * Snapshot persisted on create/update.
     *
     * @return array{
     *     gst_payable_by_selection: string|null,
     *     gst_payable_by_party_id: string|null,
     *     gst_payable_by_party_name: string|null,
     *     gst_payable_by_tax_liability: string|null
     * }
     */
    public function snapshotForSave(
        Company $company,
        Branch $branch,
        ?string $selectionValue,
        ?string $otherPartyId,
        ?string $consignorPartyId,
        ?string $consigneePartyId,
        ?string $billingCustomerPartyId,
    ): array {
        $empty = [
            'gst_payable_by_selection' => null,
            'gst_payable_by_party_id' => null,
            'gst_payable_by_party_name' => null,
            'gst_payable_by_tax_liability' => null,
        ];

        $selection = GstPayableBySelection::tryFrom(strtolower(trim((string) $selectionValue)))
            ?? GstPayableBySelection::Automatic;
        $applicable = $this->isApplicable($company, $branch);

        if (! $applicable && $selection === GstPayableBySelection::Automatic) {
            return $empty;
        }

        $effective = $this->gst->resolve($company, $branch);
        $liability = $applicable ? $effective->taxLiability?->value : null;

        [$partyId, $partyName] = $this->resolvedParty(
            $company,
            $selection,
            $otherPartyId,
            $consignorPartyId,
            $consigneePartyId,
            $billingCustomerPartyId,
            $liability,
        );

        return [
            'gst_payable_by_selection' => $selection->value,
            'gst_payable_by_party_id' => $partyId,
            'gst_payable_by_party_name' => $partyName,
            'gst_payable_by_tax_liability' => $liability,
        ];
    }

    /**
     * @return array{
     *     applicable: bool,
     *     tax_liability: string|null,
     *     selection: string,
     *     ticked: string|null,
     *     extra_party_name: string|null,
     *     display: string,
     *     print_display: string,
     *     options: list<array{key: string, label: string, ticked: bool}>
     * }
     */
    public function sample(): array
    {
        $options = $this->options('transport_agency', null, GstPayableBySelection::Automatic);

        return [
            'applicable' => true,
            'tax_liability' => TaxLiability::Fcm->value,
            'selection' => GstPayableBySelection::Automatic->value,
            'ticked' => 'transport_agency',
            'extra_party_name' => null,
            'display' => $this->display($options),
            'print_display' => $this->display($options, printSafe: true),
            'options' => $options,
        ];
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function automaticTick(LorryReceipt $lr, ?string $liability): array
    {
        if ($liability === TaxLiability::Fcm->value) {
            return ['transport_agency', null];
        }

        if ($liability !== TaxLiability::Rcm->value) {
            return [null, null];
        }

        $billingId = filled($lr->billing_customer_party_id) ? (string) $lr->billing_customer_party_id : null;
        if ($this->sameParty($billingId, $lr->consignor_party_id)) {
            return ['consignor', null];
        }
        if ($this->sameParty($billingId, $lr->consignee_party_id)) {
            return ['consignee', null];
        }
        if ($billingId === null) {
            return [null, null];
        }

        $name = filled($lr->gst_payable_by_party_name)
            ? (string) $lr->gst_payable_by_party_name
            : (filled($lr->billingCustomer?->name) ? (string) $lr->billingCustomer->name : null);

        return $name !== null ? ['billing_customer', $name] : [null, null];
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function manualTick(LorryReceipt $lr, GstPayableBySelection $selection): array
    {
        $ticked = $selection->value;
        $extraPartyName = null;

        if ($selection === GstPayableBySelection::Other) {
            $extraPartyName = filled($lr->gst_payable_by_party_name)
                ? (string) $lr->gst_payable_by_party_name
                : (filled($lr->gstPayableByParty?->name) ? (string) $lr->gstPayableByParty->name : null);
            if ($extraPartyName === null) {
                $ticked = null;
            }
        }

        return [$ticked, $extraPartyName];
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function resolvedParty(
        Company $company,
        GstPayableBySelection $selection,
        ?string $otherPartyId,
        ?string $consignorPartyId,
        ?string $consigneePartyId,
        ?string $billingCustomerPartyId,
        ?string $liability,
    ): array {
        return match ($selection) {
            GstPayableBySelection::Consignor => $this->partySnapshot($company, $consignorPartyId),
            GstPayableBySelection::Consignee => $this->partySnapshot($company, $consigneePartyId),
            GstPayableBySelection::Other => $this->partySnapshot($company, $otherPartyId),
            GstPayableBySelection::TransportAgency => [null, 'Transport Agency'],
            GstPayableBySelection::Automatic => $this->automaticPartySnapshot(
                $company,
                $liability,
                $consignorPartyId,
                $consigneePartyId,
                $billingCustomerPartyId,
            ),
        };
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function automaticPartySnapshot(
        Company $company,
        ?string $liability,
        ?string $consignorPartyId,
        ?string $consigneePartyId,
        ?string $billingCustomerPartyId,
    ): array {
        if ($liability === TaxLiability::Fcm->value) {
            return [null, 'Transport Agency'];
        }

        if ($this->sameParty($billingCustomerPartyId, $consignorPartyId)) {
            return $this->partySnapshot($company, $consignorPartyId);
        }
        if ($this->sameParty($billingCustomerPartyId, $consigneePartyId)) {
            return $this->partySnapshot($company, $consigneePartyId);
        }

        return $this->partySnapshot($company, $billingCustomerPartyId);
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function partySnapshot(Company $company, ?string $partyId): array
    {
        if ($partyId === null || $partyId === '') {
            return [null, null];
        }

        $party = Party::query()
            ->where('company_id', $company->id)
            ->whereKey($partyId)
            ->whereNull('deleted_at')
            ->first();

        if ($party === null) {
            return [null, null];
        }

        return [(string) $party->id, (string) $party->name];
    }

    /**
     * @param  array<string, mixed>|null  $gstSnapshot
     */
    private function storedOrHistoricalLiability(LorryReceipt $lr, ?array $gstSnapshot, ?TaxLiability $live): ?string
    {
        $stored = strtolower(trim((string) ($lr->gst_payable_by_tax_liability ?? '')));
        if (in_array($stored, [TaxLiability::Fcm->value, TaxLiability::Rcm->value], true)) {
            return $stored;
        }

        $invoiceSnapshot = $this->billedInvoiceSnapshot($lr);
        foreach ([$invoiceSnapshot, $gstSnapshot] as $snapshot) {
            $fromSnapshot = strtolower(trim((string) ($snapshot['tax_liability'] ?? '')));
            if (in_array($fromSnapshot, [TaxLiability::Fcm->value, TaxLiability::Rcm->value], true)) {
                return $fromSnapshot;
            }
        }

        return $live?->value;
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
     * @return list<array{key: string, label: string, ticked: bool}>
     */
    private function options(?string $ticked, ?string $extraPartyName, GstPayableBySelection $selection): array
    {
        $options = [
            ['key' => 'consignee', 'label' => 'Consignee', 'ticked' => $ticked === 'consignee'],
            ['key' => 'consignor', 'label' => 'Consignor', 'ticked' => $ticked === 'consignor'],
            ['key' => 'transport_agency', 'label' => 'Transport Agency', 'ticked' => $ticked === 'transport_agency'],
        ];

        if ($selection === GstPayableBySelection::Other || $ticked === 'other') {
            $options[] = [
                'key' => 'other',
                'label' => filled($extraPartyName) ? (string) $extraPartyName : 'Other',
                'ticked' => $ticked === 'other',
            ];
        } elseif (filled($extraPartyName)) {
            $options[] = [
                'key' => 'billing_customer',
                'label' => (string) $extraPartyName,
                'ticked' => $ticked === 'billing_customer',
            ];
        }

        return $options;
    }

    private function sameParty(?string $left, mixed $right): bool
    {
        return $left !== null && filled($right) && $left === (string) $right;
    }

    /**
     * @param  list<array{key: string, label: string, ticked: bool}>  $options
     */
    private function display(array $options, bool $printSafe = false): string
    {
        $ticked = $printSafe ? '■' : '☑';
        $unticked = $printSafe ? '□' : '☐';

        return collect($options)
            ->map(fn (array $option): string => $option['label'].' '.($option['ticked'] ? $ticked : $unticked))
            ->implode('   ');
    }
}
