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
     * Next operational action for the Partload bilty show toolbar.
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
        if ($lr->status === LrStatus::Cancelled) {
            return null;
        }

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
            $invoice === null
            && $lr->freight_payment_term === PartloadFreightPaymentTerm::ToBeBilled
            && $lr->delivered_at !== null
            && $lr->billing_customer_party_id !== null
            && $this->capabilities->allowsMutate($company, CompanyCapabilities::PARTLOAD_INVOICES)
            && $this->customerAllows($actor, $company, $branch, PermissionCodes::INVOICE_CREATE)
        ) {
            return [
                'kind' => 'create_invoice',
                'label' => 'Create Invoice',
                'url' => route('branch.ftl-invoices.create', [
                    'billing_customer_party_id' => $lr->billing_customer_party_id,
                ], absolute: false),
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

        if (
            $challan !== null
            && in_array($challan->status, [PartloadChallanStatus::Dispatched, PartloadChallanStatus::Received], true)
            && ! $hasInward
            && $this->capabilities->allowsMutate($company, CompanyCapabilities::PARTLOAD_INWARDS)
            && $this->customerAllows($actor, $company, $branch, PermissionCodes::PARTLOAD_INWARD_CREATE)
        ) {
            return [
                'kind' => 'create_inward',
                'label' => 'Receive Inward',
                'url' => route('branch.partload.inwards.create', absolute: false),
            ];
        }

        if ($challan !== null && $challan->status === PartloadChallanStatus::Draft) {
            $mainOperation = $this->mainChallanOperationForDraftChallan($challan, $actor, $company, $branch);
            if ($mainOperation !== null) {
                return $mainOperation;
            }
        }

        if (
            $challan !== null
            && $challan->status === PartloadChallanStatus::Draft
            && $this->capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_CHALLANS)
            && $this->customerAllows($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_VIEW)
        ) {
            return [
                'kind' => 'dispatch_challan',
                'label' => 'Open Challan / Dispatch',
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

        if (
            $challan->status === PartloadChallanStatus::Dispatched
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

        if ($challan->status === PartloadChallanStatus::Draft) {
            $mainOperation = $this->mainChallanOperationForDraftChallan($challan, $actor, $company, $branch);
            if ($mainOperation !== null) {
                return $mainOperation;
            }

            if (
                blank($challan->partload_main_challan_id)
                && $this->capabilities->allowsMutate($company, CompanyCapabilities::PARTLOAD_MAIN_CHALLANS)
                && $this->customerAllows($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_CREATE)
            ) {
                return [
                    'kind' => 'create_main_challan',
                    'label' => 'Create Main Challan',
                    'url' => route('branch.partload.main-challans.create', [
                        'partload_challan_id' => $challan->id,
                    ], absolute: false),
                ];
            }
        }

        return null;
    }

    /**
     * @return array{kind: string, label: string, url: string}|null
     */
    private function mainChallanOperationForDraftChallan(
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

        if ($main->status === PartloadMainChallanStatus::Draft) {
            return [
                'kind' => 'open_main_challan',
                'label' => 'Open Main Challan / Dispatch',
                'url' => route('branch.partload.main-challans.show', [$main], absolute: false),
            ];
        }

        return [
            'kind' => 'view_main_challan',
            'label' => 'View Main Challan',
            'url' => route('branch.partload.main-challans.show', [$main], absolute: false),
        ];
    }

    private function customerAllows(User $actor, Company $company, Branch $branch, string $code): bool
    {
        if ((int) $actor->id === (int) $company->owner_user_id) {
            return true;
        }

        return $this->authorizer->allowsCustomer($actor, $code, $company, $branch);
    }
}
