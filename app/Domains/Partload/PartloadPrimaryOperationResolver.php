<?php

declare(strict_types=1);

namespace App\Domains\Partload;

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Enums\PartloadMainChallanStatus;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use App\Models\PartloadMainChallan;
use App\Models\User;

class PartloadPrimaryOperationResolver
{
    public function __construct(
        private readonly PermissionAuthorizer $authorizer,
        private readonly CompanyCapabilityResolver $capabilities,
    ) {}

    /**
     * Preferred next operational action for the Partload bilty show toolbar.
     *
     * @return array{kind: string, label: string, url: string}|null
     */
    public function forBilty(
        LorryReceipt $lr,
        User $actor,
        Company $company,
        Branch $branch,
        ?PartloadChallan $challan,
        bool $hasInward,
        bool $hasDeliveryReceipt,
        ?BrokerInvoice $invoice,
    ): ?array {
        $operations = $this->forBiltyOperations(
            $lr,
            $actor,
            $company,
            $branch,
            $challan,
            $hasInward,
            $hasDeliveryReceipt,
            $invoice,
        );

        return $operations[0] ?? null;
    }

    /**
     * All valid next steps for the bilty toolbar (PL-WF-013).
     *
     * Ops lifecycle CTAs come first; TBB invoice and Loading Report remain available
     * as parallel menu-driven alternatives when eligible.
     *
     * @return list<array{kind: string, label: string, url: string}>
     */
    public function forBiltyOperations(
        LorryReceipt $lr,
        User $actor,
        Company $company,
        Branch $branch,
        ?PartloadChallan $challan,
        bool $hasInward,
        bool $hasDeliveryReceipt,
        ?BrokerInvoice $invoice,
    ): array {
        if ($lr->status === LrStatus::Cancelled) {
            return [];
        }

        $operations = [];
        $primary = $this->resolveBiltyPrimary(
            $lr,
            $actor,
            $company,
            $branch,
            $challan,
            $hasInward,
            $hasDeliveryReceipt,
            $invoice,
        );

        if ($primary !== null) {
            $operations[] = $primary;
        }

        if (
            $challan === null
            && $lr->status === LrStatus::Pending
            && ($primary === null || $primary['kind'] === 'create_challan')
        ) {
            $loadingReport = $this->loadingReportOperation($lr, $actor, $company, $branch);
            if ($loadingReport !== null) {
                $operations[] = $loadingReport;
            }
        }

        $invoiceOperation = $this->createInvoiceOperation($lr, $actor, $company, $branch, $invoice);
        if (
            $invoiceOperation !== null
            && ($primary === null || $primary['kind'] !== 'create_invoice')
            && ($primary === null || $primary['kind'] !== 'receive_payment')
        ) {
            $operations[] = $invoiceOperation;
        }

        return $this->uniqueByKind($operations);
    }

    /**
     * Next operational action for the Partload challan show toolbar.
     *
     * @return array{kind: string, label: string, url: string}|null
     */
    public function forChallan(
        PartloadChallan $challan,
        User $actor,
        Company $company,
        Branch $branch,
    ): ?array {
        if ($challan->status === PartloadChallanStatus::Cancelled) {
            return null;
        }

        $hasInward = $challan->inwardRegister !== null;

        if (filled($challan->partload_main_challan_id)) {
            return $this->mainChallanOperationForChallan($challan, $actor, $company, $branch);
        }

        if (
            $challan->status === PartloadChallanStatus::InProgress
            && ! $hasInward
            && $this->capabilities->allowsMutate($company, CompanyCapabilities::PARTLOAD_INWARDS)
            && $this->customerAllows($actor, $company, $branch, PermissionCodes::PARTLOAD_INWARD_CREATE)
        ) {
            return [
                'kind' => 'create_inward',
                'label' => 'Receive Inward',
                'url' => route('branch.partload.inwards.create', ['challan_id' => $challan->id], absolute: false),
            ];
        }

        return null;
    }

    /**
     * @return array{kind: string, label: string, url: string}|null
     */
    private function resolveBiltyPrimary(
        LorryReceipt $lr,
        User $actor,
        Company $company,
        Branch $branch,
        ?PartloadChallan $challan,
        bool $hasInward,
        bool $hasDeliveryReceipt,
        ?BrokerInvoice $invoice,
    ): ?array {
        if (
            $invoice !== null
            && $invoice->status !== BrokerInvoiceStatus::Cancelled
            && in_array($invoice->payment_status, [
                BrokerInvoicePaymentStatus::Unpaid,
                BrokerInvoicePaymentStatus::Partial,
            ], true)
            && $this->capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_INVOICES)
            && $this->customerAllows($actor, $company, $branch, PermissionCodes::INVOICE_VIEW)
        ) {
            return [
                'kind' => 'receive_payment',
                'label' => 'Receive Payment',
                'url' => route('branch.broker.invoices.show', [$invoice], absolute: false).'#payments',
            ];
        }

        if (
            ! $hasDeliveryReceipt
            && $hasInward
            && $this->capabilities->allowsMutate($company, CompanyCapabilities::PARTLOAD_DELIVERY_RECEIPTS)
            && $this->customerAllows($actor, $company, $branch, PermissionCodes::PARTLOAD_DR_CREATE)
        ) {
            return [
                'kind' => 'create_delivery_receipt',
                'label' => 'Create Delivery Receipt',
                'url' => route('branch.partload.delivery-receipts.create', [
                    'lorry_receipt_id' => $lr->id,
                ], absolute: false),
            ];
        }

        if ($challan !== null && filled($challan->partload_main_challan_id)) {
            $mainOperation = $this->mainChallanOperationForChallan($challan, $actor, $company, $branch);
            if ($mainOperation !== null) {
                return $mainOperation;
            }
        }

        if (
            $challan !== null
            && $challan->status === PartloadChallanStatus::InProgress
            && ! $hasInward
            && $this->capabilities->allowsMutate($company, CompanyCapabilities::PARTLOAD_INWARDS)
            && $this->customerAllows($actor, $company, $branch, PermissionCodes::PARTLOAD_INWARD_CREATE)
        ) {
            return [
                'kind' => 'create_inward',
                'label' => 'Receive Inward',
                'url' => route('branch.partload.inwards.create', [
                    'challan_id' => $challan->id,
                ], absolute: false),
            ];
        }

        if (
            $challan !== null
            && $challan->status === PartloadChallanStatus::Created
            && $this->capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_CHALLANS)
            && $this->customerAllows($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_VIEW)
        ) {
            return [
                'kind' => 'view_challan',
                'label' => 'Open Challan',
                'url' => route('branch.partload.challans.show', [$challan], absolute: false),
            ];
        }

        if (
            $challan === null
            && $lr->status === LrStatus::Pending
            && $this->capabilities->allowsMutate($company, CompanyCapabilities::PARTLOAD_CHALLANS)
            && $this->customerAllows($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_CREATE)
        ) {
            return [
                'kind' => 'create_challan',
                'label' => 'Create Challan',
                'url' => route('branch.partload.challans.create', array_filter([
                    'from_station_id' => $lr->from_station_id,
                    'to_station_id' => $lr->to_station_id,
                ]), absolute: false),
            ];
        }

        // Legacy: TBB may be invoiced without a Delivered status write; prefer ops CTAs above when pending.
        $invoiceOperation = $this->createInvoiceOperation($lr, $actor, $company, $branch, $invoice);
        if ($invoiceOperation !== null) {
            return $invoiceOperation;
        }

        if (
            $challan !== null
            && $this->capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_CHALLANS)
            && $this->customerAllows($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_VIEW)
        ) {
            return [
                'kind' => 'view_challan',
                'label' => 'View Challan',
                'url' => route('branch.partload.challans.show', [$challan], absolute: false),
            ];
        }

        return null;
    }

    /**
     * @return array{kind: string, label: string, url: string}|null
     */
    private function loadingReportOperation(
        LorryReceipt $lr,
        User $actor,
        Company $company,
        Branch $branch,
    ): ?array {
        if (
            ! $this->capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_CHALLANS)
            || ! $this->customerAllows($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_VIEW)
        ) {
            return null;
        }

        return [
            'kind' => 'loading_report',
            'label' => 'Loading Report',
            'url' => route('branch.partload.loading-reports.create', array_filter([
                'from_station_id' => $lr->from_station_id,
                'to_station_id' => $lr->to_station_id,
            ]), absolute: false),
        ];
    }

    /**
     * @return array{kind: string, label: string, url: string}|null
     */
    private function createInvoiceOperation(
        LorryReceipt $lr,
        User $actor,
        Company $company,
        Branch $branch,
        ?BrokerInvoice $invoice,
    ): ?array {
        if ($invoice !== null) {
            return null;
        }

        $invoicePartyId = $lr->billing_customer_party_id ?? $lr->consignor_party_id;
        if (
            $lr->freight_payment_term !== PartloadFreightPaymentTerm::ToBeBilled
            || $invoicePartyId === null
            || ! $this->capabilities->allowsMutate($company, CompanyCapabilities::PARTLOAD_INVOICES)
            || ! $this->customerAllows($actor, $company, $branch, PermissionCodes::INVOICE_CREATE)
        ) {
            return null;
        }

        return [
            'kind' => 'create_invoice',
            'label' => 'Create Invoice',
            'url' => route('branch.ftl-invoices.create', [
                'billing_customer_party_id' => $invoicePartyId,
            ], absolute: false),
        ];
    }

    /**
     * @return array{kind: string, label: string, url: string}|null
     */
    private function mainChallanOperationForChallan(
        PartloadChallan $challan,
        User $actor,
        Company $company,
        Branch $branch,
    ): ?array {
        if (blank($challan->partload_main_challan_id)) {
            return null;
        }

        $main = $challan->mainChallan;
        if (! $main instanceof PartloadMainChallan || $main->status === PartloadMainChallanStatus::Cancelled) {
            return null;
        }

        if (
            ! $this->capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_MAIN_CHALLANS)
            || ! $this->customerAllows($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_VIEW)
        ) {
            return null;
        }

        if ($main->status === PartloadMainChallanStatus::Created) {
            return [
                'kind' => 'open_main_challan',
                'label' => 'Open Main Challan',
                'url' => route('branch.partload.main-challans.show', [$main], absolute: false),
            ];
        }

        return [
            'kind' => 'view_main_challan',
            'label' => 'View Main Challan',
            'url' => route('branch.partload.main-challans.show', [$main], absolute: false),
        ];
    }

    /**
     * @param  list<array{kind: string, label: string, url: string}>  $operations
     * @return list<array{kind: string, label: string, url: string}>
     */
    private function uniqueByKind(array $operations): array
    {
        $seen = [];
        $unique = [];

        foreach ($operations as $operation) {
            if (isset($seen[$operation['kind']])) {
                continue;
            }

            $seen[$operation['kind']] = true;
            $unique[] = $operation;
        }

        return $unique;
    }

    private function customerAllows(User $actor, Company $company, Branch $branch, string $code): bool
    {
        if ((int) $actor->id === (int) $company->owner_user_id) {
            return true;
        }

        return $this->authorizer->allowsCustomer($actor, $code, $company, $branch);
    }
}
