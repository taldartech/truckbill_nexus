<?php

declare(strict_types=1);

namespace App\Domains\Communications;

use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\WhatsApp\WhatsAppNotificationService;
use App\Models\Branch;
use App\Models\BrokerDelivery;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoicePayment;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\Enquiry;
use App\Models\EnquiryQuotation;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use App\Models\PartloadDeliveryReceipt;
use App\Models\PartloadInwardRegister;
use App\Models\PartloadMainChallan;
use App\Models\Party;
use App\Models\PaymentIntent;
use App\Models\SubscriptionInvoice;
use App\Models\Support\SupportTicket;
use App\Models\TransporterVoucher;
use App\Models\Trip;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Authoritative operational & administrative notification bridge across Enquiry,
 * Broker, OwnFleet, Partload, and Administration domains.
 *
 * Guarantees:
 * - Emits only after transaction commit (rolled-back transactions never notify).
 * - Notification errors never roll back committed domain mutations.
 * - Stable entity-transition dedupe keys prevent duplicate notifications.
 * - Enforces tenant isolation, Company/Branch policy, and No-Freight financial masking.
 */
final class OperationalNotificationBridge
{
    public function __construct(
        private readonly CommunicationEventDispatcher $dispatcher = new CommunicationEventDispatcher,
        private readonly CommunicationRecipientResolver $recipients = new CommunicationRecipientResolver,
        private readonly CommunicationDispatchService $dispatch = new CommunicationDispatchService,
    ) {}

    // -------------------------------------------------------------------------
    // Enquiry Events
    // -------------------------------------------------------------------------

    public function enquiryCreated(Company $company, ?Branch $branch, Enquiry $enquiry, ?User $actor = null): void
    {
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::ENQUIRY_VIEW],
            eventCode: 'enquiry.created',
            category: 'enquiry',
            title: sprintf('Enquiry %s created', $enquiry->enquiry_number),
            bodyForViewer: fn (bool $maySeeFreight): string => $branch !== null
                ? sprintf('Enquiry %s created at %s · %s.', $enquiry->enquiry_number, $company->name, $branch->name)
                : sprintf('Website Enquiry %s created for %s.', $enquiry->enquiry_number, $company->name),
            routeName: $branch !== null ? 'branch.enquiries.show' : null,
            routeParams: $branch !== null ? ['enquiry' => $enquiry->id] : [],
            dedupeKey: 'enquiry.created:'.$enquiry->id,
            sourceType: 'enquiry',
            sourceId: $enquiry->id,
        );
    }

    public function enquiryQuotationGenerated(Company $company, Branch $branch, Enquiry $enquiry, EnquiryQuotation $quotation, ?User $actor = null): void
    {
        $quoteLabel = $quotation->transporter?->name ? 'Quote — '.$quotation->transporter->name : 'Quotation';
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::ENQUIRY_VIEW],
            eventCode: 'enquiry.quotation_generated',
            category: 'enquiry',
            title: sprintf('%s recorded for %s', $quoteLabel, $enquiry->enquiry_number),
            bodyForViewer: fn (bool $maySeeFreight): string => $maySeeFreight
                ? sprintf('%s (₹%s) recorded on Enquiry %s.', $quoteLabel, (string) ($quotation->quoted_freight ?? '0.00'), $enquiry->enquiry_number)
                : sprintf('%s recorded on Enquiry %s.', $quoteLabel, $enquiry->enquiry_number),
            routeName: 'branch.enquiries.show',
            routeParams: ['enquiry' => $enquiry->id],
            dedupeKey: 'enquiry.quotation_generated:'.$quotation->id,
            sourceType: 'enquiry',
            sourceId: $enquiry->id,
        );
    }

    public function enquiryConverted(Company $company, Branch $branch, Enquiry $enquiry, string $targetLabel, ?User $actor = null): void
    {
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::ENQUIRY_VIEW, PermissionCodes::LR_VIEW],
            eventCode: 'enquiry.converted',
            category: 'enquiry',
            title: sprintf('Enquiry %s converted', $enquiry->enquiry_number),
            bodyForViewer: fn (): string => sprintf('Enquiry %s converted to %s.', $enquiry->enquiry_number, $targetLabel),
            routeName: 'branch.enquiries.show',
            routeParams: ['enquiry' => $enquiry->id],
            dedupeKey: 'enquiry.converted:'.$enquiry->id,
            sourceType: 'enquiry',
            sourceId: $enquiry->id,
        );
    }

    public function enquiryClosed(Company $company, Branch $branch, Enquiry $enquiry, string $statusValue, ?User $actor = null): void
    {
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::ENQUIRY_VIEW],
            eventCode: 'enquiry.closed',
            category: 'enquiry',
            title: sprintf('Enquiry %s %s', $enquiry->enquiry_number, $statusValue),
            bodyForViewer: fn (): string => sprintf('Enquiry %s moved to %s.', $enquiry->enquiry_number, $statusValue),
            routeName: 'branch.enquiries.show',
            routeParams: ['enquiry' => $enquiry->id],
            dedupeKey: 'enquiry.closed:'.$enquiry->id.':'.$statusValue,
            sourceType: 'enquiry',
            sourceId: $enquiry->id,
        );
    }

    // -------------------------------------------------------------------------
    // Bilty / Broker Events
    // -------------------------------------------------------------------------

    public function biltyCreated(Company $company, Branch $branch, LorryReceipt $lorryReceipt, User $actor): void
    {
        $lorryReceipt->loadMissing(['consignor', 'consignee', 'billingCustomer', 'fromStation', 'toStation']);
        $context = $lorryReceipt->workflow_context->value;
        $eventCode = match ($context) {
            'own_fleet' => 'ownfleet.bilty.created',
            'partload' => 'partload.bilty.created',
            default => 'bilty.created',
        };
        $category = match ($context) {
            'own_fleet' => 'ownfleet',
            'partload' => 'partload',
            default => 'broker',
        };
        $routeName = $context === 'partload' ? 'branch.partload.bilties.show' : 'branch.lorry-receipts.show';
        $subjectType = $context === 'partload' ? 'partload_bilty' : 'lorry_receipt';

        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::LR_VIEW],
            eventCode: $eventCode,
            category: $category,
            title: sprintf('Bilty %s created', $lorryReceipt->lr_number),
            bodyForViewer: fn (): string => sprintf(
                'Bilty %s was created at %s · %s.',
                $lorryReceipt->lr_number,
                $company->name,
                $branch->name,
            ),
            routeName: $routeName,
            routeParams: ['lorryReceipt' => $lorryReceipt->id],
            dedupeKey: 'bilty-created:'.$lorryReceipt->id,
            sourceType: $subjectType,
            sourceId: $lorryReceipt->id,
            externalCandidateContacts: $this->lorryReceiptExternalContacts($lorryReceipt),
            externalVariables: [
                'lr_number' => (string) $lorryReceipt->lr_number,
                'customer_name' => (string) ($lorryReceipt->billingCustomer !== null
                    ? $lorryReceipt->billingCustomer->name
                    : ($lorryReceipt->consignor !== null ? $lorryReceipt->consignor->name : '')),
                'route' => trim(($lorryReceipt->fromStation !== null ? $lorryReceipt->fromStation->name : (string) $lorryReceipt->from_text).' → '.($lorryReceipt->toStation !== null ? $lorryReceipt->toStation->name : (string) $lorryReceipt->to_text)),
            ],
        );
    }

    public function biltyUpdated(Company $company, Branch $branch, LorryReceipt $lorryReceipt, User $actor): void
    {
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::LR_VIEW],
            eventCode: 'bilty.updated',
            category: 'broker',
            title: sprintf('Bilty %s updated', $lorryReceipt->lr_number),
            bodyForViewer: fn (): string => sprintf('Bilty %s was updated at %s · %s.', $lorryReceipt->lr_number, $company->name, $branch->name),
            routeName: $lorryReceipt->workflow_context->value === 'partload' ? 'branch.partload.bilties.show' : 'branch.lorry-receipts.show',
            routeParams: ['lorryReceipt' => $lorryReceipt->id],
            dedupeKey: 'bilty.updated:'.$lorryReceipt->id.':'.(string) ($lorryReceipt->updated_at !== null ? $lorryReceipt->updated_at->timestamp : now()->timestamp),
            sourceType: $lorryReceipt->workflow_context->value === 'partload' ? 'partload_bilty' : 'lorry_receipt',
            sourceId: $lorryReceipt->id,
        );
    }

    public function biltyCancelled(Company $company, Branch $branch, LorryReceipt $lorryReceipt, string $remark, ?User $actor = null): void
    {
        $isPartload = $lorryReceipt->workflow_context->value === 'partload';
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::LR_VIEW],
            eventCode: $isPartload ? 'partload.cancelled' : 'bilty.cancelled',
            category: $isPartload ? 'partload' : 'broker',
            title: sprintf('Bilty %s cancelled', $lorryReceipt->lr_number),
            bodyForViewer: fn (): string => sprintf('Bilty %s cancelled. Remark: %s', $lorryReceipt->lr_number, $remark),
            routeName: $isPartload ? 'branch.partload.bilties.show' : 'branch.lorry-receipts.show',
            routeParams: ['lorryReceipt' => $lorryReceipt->id],
            dedupeKey: 'bilty.cancelled:'.$lorryReceipt->id,
            sourceType: $isPartload ? 'partload_bilty' : 'lorry_receipt',
            sourceId: $lorryReceipt->id,
        );
    }

    public function lorryHireCreated(Company $company, Branch $branch, LorryHire $hire, ?User $actor = null): void
    {
        $hire->loadMissing(['transporter', 'vehicle']);
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::BROKER_LORRY_HIRE_VIEW],
            eventCode: 'broker.lorry_hire.created',
            category: 'broker',
            title: sprintf('Lorry Hire %s created', $hire->hire_number),
            bodyForViewer: fn (bool $maySeeFreight): string => $maySeeFreight
                ? sprintf('Lorry Hire %s created (Hire Freight ₹%s).', $hire->hire_number, (string) $hire->freight_total)
                : sprintf('Lorry Hire %s created.', $hire->hire_number),
            routeName: 'branch.broker.lorry-hires.show',
            routeParams: ['lorryHire' => $hire->id],
            dedupeKey: 'broker.lorry_hire.created:'.$hire->id,
            sourceType: 'lorry_hire',
            sourceId: $hire->id,
            externalCandidateContacts: $hire->transporter !== null ? [[
                'role' => 'transporter',
                'email' => $hire->transporter->email,
                'mobile' => $hire->transporter->contact_number,
                'name' => $hire->transporter->name,
            ]] : [],
            externalVariables: [
                'hire_number' => (string) $hire->hire_number,
                'transporter_name' => $hire->transporter !== null ? (string) $hire->transporter->name : '',
                'vehicle_number' => $hire->vehicle !== null ? (string) $hire->vehicle->registration_number : '',
            ],
        );
    }

    public function lorryHireCancelled(Company $company, Branch $branch, LorryHire $hire, string $remark, ?User $actor = null): void
    {
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::BROKER_LORRY_HIRE_VIEW],
            eventCode: 'broker.lorry_hire.cancelled',
            category: 'broker',
            title: sprintf('Lorry Hire %s cancelled', $hire->hire_number),
            bodyForViewer: fn (): string => sprintf('Lorry Hire %s cancelled. %s', $hire->hire_number, $remark),
            routeName: 'branch.broker.lorry-hires.show',
            routeParams: ['lorryHire' => $hire->id],
            dedupeKey: 'broker.lorry_hire.cancelled:'.$hire->id,
            sourceType: 'lorry_hire',
            sourceId: $hire->id,
        );
    }

    public function voucherCreated(Company $company, Branch $branch, TransporterVoucher $voucher, ?User $actor = null): void
    {
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::BROKER_VOUCHER_VIEW],
            eventCode: 'broker.voucher.created',
            category: 'broker',
            title: sprintf('Voucher %s created', $voucher->voucher_number),
            bodyForViewer: fn (bool $maySeeFreight): string => $maySeeFreight
                ? sprintf('Transporter Voucher %s for ₹%s created.', $voucher->voucher_number, (string) $voucher->amount)
                : sprintf('Transporter Voucher %s created.', $voucher->voucher_number),
            routeName: 'branch.broker.vouchers.show',
            routeParams: ['voucher' => $voucher->id],
            dedupeKey: 'broker.voucher.created:'.$voucher->id,
            sourceType: 'transporter_voucher',
            sourceId: $voucher->id,
        );
    }

    public function voucherStatusChanged(Company $company, Branch $branch, TransporterVoucher $voucher, string $fromStatus, string $toStatus, ?User $actor = null): void
    {
        $isPaid = $toStatus === 'paid';
        $eventCode = $isPaid ? 'broker.voucher.payment_realized' : 'broker.voucher.status_changed';

        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::BROKER_VOUCHER_VIEW],
            eventCode: $eventCode,
            category: 'broker',
            title: $isPaid
                ? sprintf('Voucher %s payment realized', $voucher->voucher_number)
                : sprintf('Voucher %s moved to %s', $voucher->voucher_number, $toStatus),
            bodyForViewer: fn (bool $maySeeFreight): string => $maySeeFreight
                ? sprintf('Voucher %s changed %s → %s (₹%s).', $voucher->voucher_number, $fromStatus, $toStatus, (string) $voucher->amount)
                : sprintf('Voucher %s changed %s → %s.', $voucher->voucher_number, $fromStatus, $toStatus),
            routeName: 'branch.broker.vouchers.show',
            routeParams: ['voucher' => $voucher->id],
            dedupeKey: $eventCode.':'.$voucher->id.':'.$toStatus,
            sourceType: 'transporter_voucher',
            sourceId: $voucher->id,
        );
    }

    public function memoAssigned(Company $company, Branch $branch, BrokerDelivery $delivery, LorryReceipt $lr, ?User $actor = null): void
    {
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::BROKER_DELIVERY_VIEW],
            eventCode: 'broker.memo.assigned',
            category: 'broker',
            title: sprintf('Memo %s assigned to %s', $delivery->memo_number ?? '', $lr->lr_number),
            bodyForViewer: fn (): string => sprintf('Memo %s assigned on Bilty %s.', (string) $delivery->memo_number, $lr->lr_number),
            routeName: 'branch.lorry-receipts.show',
            routeParams: ['lorryReceipt' => $lr->id],
            dedupeKey: 'broker.memo.assigned:'.$delivery->id.':'.(string) $delivery->memo_number,
            sourceType: 'broker_delivery',
            sourceId: $delivery->id,
        );
    }

    public function brokerDeliveryCompleted(Company $company, Branch $branch, BrokerDelivery $delivery, LorryReceipt $lr, ?User $actor = null): void
    {
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::BROKER_DELIVERY_VIEW],
            eventCode: 'broker.delivery.completed',
            category: 'broker',
            title: sprintf('Delivery recorded for %s', $lr->lr_number),
            bodyForViewer: fn (): string => sprintf('Delivery completed for Bilty %s (Memo %s).', $lr->lr_number, (string) ($delivery->memo_number ?? '—')),
            routeName: 'branch.lorry-receipts.show',
            routeParams: ['lorryReceipt' => $lr->id],
            dedupeKey: 'broker.delivery.completed:'.$delivery->id,
            sourceType: 'broker_delivery',
            sourceId: $delivery->id,
        );
        $this->confirmDelivery($company, $branch, 'broker.delivery.completed', $lr->billingCustomer ?? $lr->consignor, (string) $lr->lr_number, 'broker_delivery', $delivery->id);
    }

    public function brokerInvoiceIssued(Company $company, Branch $branch, BrokerInvoice $invoice, ?User $actor = null): void
    {
        $invoice->loadMissing('billingCustomer');
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::INVOICE_VIEW],
            eventCode: 'broker.invoice.issued',
            category: 'broker',
            title: sprintf('Broker Invoice %s issued', $invoice->invoice_number),
            bodyForViewer: fn (bool $maySeeFreight): string => $maySeeFreight
                ? sprintf('Invoice %s issued for ₹%s.', $invoice->invoice_number, (string) $invoice->invoice_total)
                : sprintf('Invoice %s issued.', $invoice->invoice_number),
            routeName: 'branch.broker.invoices.show',
            routeParams: ['brokerInvoice' => $invoice->id],
            dedupeKey: 'broker.invoice.issued:'.$invoice->id,
            sourceType: 'broker_invoice',
            sourceId: $invoice->id,
            externalCandidateContacts: $invoice->billingCustomer !== null ? [[
                'role' => 'customer',
                'email' => $invoice->billingCustomer->email,
                'mobile' => $invoice->billingCustomer->contact_number,
                'name' => $invoice->billingCustomer->name,
            ]] : [],
            externalVariables: [
                'invoice_number' => (string) $invoice->invoice_number,
                'customer_name' => $invoice->billingCustomer !== null ? (string) $invoice->billingCustomer->name : '',
                'amount' => '₹'.number_format((float) $invoice->invoice_total, 2),
            ],
        );
    }

    public function brokerInvoicePaymentReceived(Company $company, Branch $branch, BrokerInvoice $invoice, BrokerInvoicePayment $payment, bool $fullyPaid, ?User $actor = null): void
    {
        $eventCode = $fullyPaid ? 'broker.invoice.fully_paid' : 'broker.invoice.payment_received';
        $refLabel = filled($payment->reference_number) ? (string) $payment->reference_number : substr($payment->id, 0, 8);
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::INVOICE_VIEW],
            eventCode: $eventCode,
            category: 'broker',
            title: $fullyPaid
                ? sprintf('Invoice %s fully paid', $invoice->invoice_number)
                : sprintf('Payment %s received on %s', $refLabel, $invoice->invoice_number),
            bodyForViewer: fn (bool $maySeeFreight): string => $maySeeFreight
                ? sprintf('Payment %s for ₹%s recorded on Invoice %s.', $refLabel, (string) $payment->amount_received, $invoice->invoice_number)
                : sprintf('Payment receipt recorded on Invoice %s.', $invoice->invoice_number),
            routeName: 'branch.broker.invoices.show',
            routeParams: ['brokerInvoice' => $invoice->id],
            dedupeKey: $eventCode.':'.$payment->id,
            sourceType: 'broker_invoice',
            sourceId: $invoice->id,
        );
    }

    public function brokerInvoiceCancelled(Company $company, Branch $branch, BrokerInvoice $invoice, string $reason, ?User $actor = null): void
    {
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::INVOICE_VIEW],
            eventCode: 'broker.invoice.cancelled',
            category: 'broker',
            title: sprintf('Invoice %s cancelled', $invoice->invoice_number),
            bodyForViewer: fn (): string => sprintf('Broker Invoice %s cancelled. %s', $invoice->invoice_number, $reason),
            routeName: 'branch.broker.invoices.show',
            routeParams: ['brokerInvoice' => $invoice->id],
            dedupeKey: 'broker.invoice.cancelled:'.$invoice->id,
            sourceType: 'broker_invoice',
            sourceId: $invoice->id,
        );
    }

    // -------------------------------------------------------------------------
    // OwnFleet Events
    // -------------------------------------------------------------------------

    public function ownFleetDriverAssigned(Company $company, Branch $branch, Trip $trip, ?string $driverName, ?User $actor = null): void
    {
        $tripLabel = $this->tripLabel($trip);
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::TRIP_VIEW],
            eventCode: 'ownfleet.driver.assigned',
            category: 'ownfleet',
            title: sprintf('Driver assigned on %s', $tripLabel),
            bodyForViewer: fn (): string => sprintf('Driver %s assigned to %s.', $driverName ?: 'Driver', $tripLabel),
            routeName: 'branch.trips.show',
            routeParams: ['trip' => $trip->id],
            dedupeKey: 'ownfleet.driver.assigned:'.$trip->id.':'.(string) ($trip->driver_party_id ?? 'none'),
            sourceType: 'trip',
            sourceId: $trip->id,
        );
    }

    public function ownFleetTripStarted(Company $company, Branch $branch, Trip $trip, ?User $actor = null): void
    {
        $tripLabel = $this->tripLabel($trip);
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::TRIP_VIEW],
            eventCode: 'ownfleet.trip.started',
            category: 'ownfleet',
            title: sprintf('%s dispatched', $tripLabel),
            bodyForViewer: fn (): string => sprintf('OwnFleet %s dispatched at %s · %s.', $tripLabel, $company->name, $branch->name),
            routeName: 'branch.trips.show',
            routeParams: ['trip' => $trip->id],
            dedupeKey: 'ownfleet.trip.started:'.$trip->id,
            sourceType: 'trip',
            sourceId: $trip->id,
        );
    }

    public function ownFleetTripCompleted(Company $company, Branch $branch, Trip $trip, bool $delayed, ?User $actor = null): void
    {
        $tripLabel = $this->tripLabel($trip);
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::TRIP_VIEW],
            eventCode: $delayed ? 'ownfleet.trip.delayed' : 'ownfleet.trip.completed',
            category: 'ownfleet',
            title: $delayed
                ? sprintf('%s completed (Delayed)', $tripLabel)
                : sprintf('%s completed', $tripLabel),
            bodyForViewer: fn (): string => sprintf('OwnFleet %s completed%s.', $tripLabel, $delayed ? ' beyond expected ETA' : ''),
            routeName: 'branch.trips.show',
            routeParams: ['trip' => $trip->id],
            dedupeKey: 'ownfleet.trip.completed:'.$trip->id,
            sourceType: 'trip',
            sourceId: $trip->id,
        );
        $lr = $trip->lorryReceipt()->with(['billingCustomer', 'consignor'])->first();
        if ($lr !== null) {
            $this->confirmDelivery($company, $branch, 'ownfleet.delivery.completed', $lr->billingCustomer ?? $lr->consignor, (string) $lr->lr_number, 'trip', $trip->id);
        }
    }

    public function ownFleetDriverSettlement(Company $company, Branch $branch, ?Trip $trip, string $entryId, string $entryLabel, string $amount, ?User $actor = null): void
    {
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::TRIP_VIEW],
            eventCode: 'ownfleet.driver.settlement',
            category: 'ownfleet',
            title: sprintf('Driver %s recorded', $entryLabel),
            bodyForViewer: fn (bool $maySeeFreight): string => $maySeeFreight
                ? sprintf('Driver %s entry recorded for ₹%s.', $entryLabel, $amount)
                : sprintf('Driver %s entry recorded.', $entryLabel),
            routeName: $trip !== null ? 'branch.trips.show' : 'branch.vehicle-drivers.index',
            routeParams: $trip !== null ? ['trip' => $trip->id] : [],
            dedupeKey: 'ownfleet.driver.settlement:'.$entryId,
            sourceType: 'driver_advance',
            sourceId: $entryId,
        );
    }

    public function fleetDocumentExpiring(
        Company $company,
        ?Branch $branch,
        string $documentId,
        string $vehicleNumber,
        string $documentType,
        string $expiryDate,
        int $leadDays,
        bool $expired = false,
        ?User $actor = null,
    ): void {
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::FLEET_DOCUMENT_VIEW],
            eventCode: $expired ? 'fleet.document.expired' : 'fleet.document.expiring',
            category: 'ownfleet',
            title: $expired
                ? sprintf('%s document expired on %s', $vehicleNumber, $expiryDate)
                : sprintf('%s document expiring in %d day(s)', $vehicleNumber, $leadDays),
            bodyForViewer: fn (): string => sprintf(
                '%s · %s · expiry %s.',
                $vehicleNumber,
                $documentType,
                $expiryDate,
            ),
            routeName: $branch !== null ? 'branch.fleet.documents.index' : null,
            routeParams: [],
            dedupeKey: ($expired ? 'fleet.document.expired:' : 'fleet.document.expiring:').$documentId.':'.$leadDays.':'.$expiryDate,
            sourceType: 'vehicle_document',
            sourceId: $documentId,
            whatsAppVariables: [
                'vehicle_number' => $vehicleNumber,
                'document_type' => $documentType,
                'expiry_date' => $this->displayDate($expiryDate),
            ],
        );
    }

    public function fleetServiceReminder(
        Company $company,
        Branch $branch,
        string $scheduleId,
        string $vehicleNumber,
        string $scheduleTitle,
        string $severity,
        ?string $nextDueDate,
        ?string $nextDueOdometer,
        ?User $actor = null,
    ): void {
        $eventCode = match ($severity) {
            'overdue' => 'fleet.service.overdue',
            'due' => 'fleet.service.due',
            default => 'fleet.service.upcoming',
        };

        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::FLEET_MAINTENANCE_VIEW],
            eventCode: $eventCode,
            category: 'ownfleet',
            title: sprintf('%s service %s', $vehicleNumber, $severity),
            bodyForViewer: fn (): string => sprintf(
                '%s · %s%s%s.',
                $vehicleNumber,
                $scheduleTitle,
                $nextDueDate !== null ? ' · due '.$nextDueDate : '',
                $nextDueOdometer !== null ? ' / '.$nextDueOdometer.' km' : '',
            ),
            routeName: 'branch.fleet.service-schedules.index',
            routeParams: [],
            dedupeKey: 'fleet.service.'.$severity.':'.$scheduleId.':'.($nextDueDate ?? '').':'.($nextDueOdometer ?? ''),
            sourceType: 'vehicle_service_schedule',
            sourceId: $scheduleId,
            whatsAppVariables: [
                'vehicle_number' => $vehicleNumber,
                'schedule_title' => $scheduleTitle,
                'due_on' => $nextDueDate !== null ? $this->displayDate($nextDueDate) : $nextDueOdometer.' km',
            ],
        );
    }

    public function fleetJobCardCompleted(
        Company $company,
        Branch $branch,
        string $jobCardId,
        string $jobCardNumber,
        string $vehicleNumber,
        ?User $actor = null,
    ): void {
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::FLEET_JOB_CARD_MANAGE, PermissionCodes::FLEET_MAINTENANCE_VIEW],
            eventCode: 'fleet.job_card.completed',
            category: 'ownfleet',
            title: sprintf('Job Card %s completed', $jobCardNumber),
            bodyForViewer: fn (): string => sprintf('Job Card %s completed for %s.', $jobCardNumber, $vehicleNumber),
            routeName: 'branch.fleet.job-cards.show',
            routeParams: ['jobCard' => $jobCardId],
            dedupeKey: 'fleet.job_card.completed:'.$jobCardId,
            sourceType: 'job_card',
            sourceId: $jobCardId,
        );
    }

    public function fleetStockLow(
        Company $company,
        Branch $branch,
        string $balanceId,
        string $partCode,
        string $partName,
        string $storeName,
        string $quantity,
        ?User $actor = null,
    ): void {
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::FLEET_INVENTORY_VIEW],
            eventCode: 'fleet.stock.low',
            category: 'ownfleet',
            title: sprintf('Low stock: %s', $partCode),
            bodyForViewer: fn (): string => sprintf('%s at %s is below reorder (%s on hand).', $partName, $storeName, $quantity),
            routeName: 'branch.fleet.stock-register.index',
            routeParams: [],
            dedupeKey: 'fleet.stock.low:'.$balanceId.':'.$quantity,
            sourceType: 'store_stock_balance',
            sourceId: $balanceId,
        );
    }

    public function ownFleetTripCancelled(Company $company, Branch $branch, Trip $trip, string $remark, ?User $actor = null): void
    {
        $tripLabel = $this->tripLabel($trip);
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::TRIP_VIEW],
            eventCode: 'ownfleet.trip.cancelled',
            category: 'ownfleet',
            title: sprintf('%s cancelled', $tripLabel),
            bodyForViewer: fn (): string => sprintf('%s cancelled. %s', $tripLabel, $remark),
            routeName: 'branch.trips.show',
            routeParams: ['trip' => $trip->id],
            dedupeKey: 'ownfleet.trip.cancelled:'.$trip->id,
            sourceType: 'trip',
            sourceId: $trip->id,
        );
    }

    // -------------------------------------------------------------------------
    // Partload Events
    // -------------------------------------------------------------------------

    public function partloadChallanCreated(Company $company, Branch $branch, PartloadChallan|PartloadMainChallan $challan, ?User $actor = null): void
    {
        $isMain = $challan instanceof PartloadMainChallan;
        $num = $isMain ? $challan->main_challan_number : $challan->challan_number;
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::PARTLOAD_CHALLAN_VIEW],
            eventCode: 'partload.challan.created',
            category: 'partload',
            title: sprintf('%s %s created', $isMain ? 'Main Challan' : 'Challan', $num),
            bodyForViewer: fn (): string => sprintf('%s %s created at %s · %s.', $isMain ? 'Main Challan' : 'Challan', $num, $company->name, $branch->name),
            routeName: $isMain ? 'branch.partload.main-challans.show' : 'branch.partload.challans.show',
            routeParams: $isMain ? ['partloadMainChallan' => $challan->id] : ['partloadChallan' => $challan->id],
            dedupeKey: 'partload.challan.created:'.$challan->id,
            sourceType: $isMain ? 'partload_main_challan' : 'partload_challan',
            sourceId: $challan->id,
        );
    }

    public function partloadChallanDispatched(Company $company, Branch $branch, PartloadChallan|PartloadMainChallan $challan, ?User $actor = null): void
    {
        $isMain = $challan instanceof PartloadMainChallan;
        $num = $isMain ? $challan->main_challan_number : $challan->challan_number;
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::PARTLOAD_CHALLAN_VIEW],
            eventCode: 'partload.challan.dispatched',
            category: 'partload',
            title: sprintf('%s %s dispatched', $isMain ? 'Main Challan' : 'Challan', $num),
            bodyForViewer: fn (): string => sprintf('%s %s dispatched from %s.', $isMain ? 'Main Challan' : 'Challan', $num, $branch->name),
            routeName: $isMain ? 'branch.partload.main-challans.show' : 'branch.partload.challans.show',
            routeParams: $isMain ? ['partloadMainChallan' => $challan->id] : ['partloadChallan' => $challan->id],
            dedupeKey: 'partload.challan.dispatched:'.$challan->id,
            sourceType: $isMain ? 'partload_main_challan' : 'partload_challan',
            sourceId: $challan->id,
        );
    }

    public function partloadInwardRecorded(Company $company, Branch $branch, PartloadInwardRegister $inward, ?User $actor = null): void
    {
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::PARTLOAD_INWARD_VIEW],
            eventCode: 'partload.inward.recorded',
            category: 'partload',
            title: sprintf('Inward %s recorded', $inward->inward_number),
            bodyForViewer: fn (): string => sprintf('Partload Inward %s recorded at %s.', $inward->inward_number, $branch->name),
            routeName: 'branch.partload.inwards.show',
            routeParams: ['partloadInward' => $inward->id],
            dedupeKey: 'partload.inward.recorded:'.$inward->id,
            sourceType: 'partload_inward',
            sourceId: $inward->id,
        );
    }

    public function partloadDeliveryCompleted(Company $company, Branch $branch, PartloadDeliveryReceipt $dr, ?User $actor = null): void
    {
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::PARTLOAD_DR_VIEW],
            eventCode: 'partload.delivery.completed',
            category: 'partload',
            title: sprintf('Delivery Receipt %s issued', $dr->dr_number),
            bodyForViewer: fn (bool $maySeeFreight): string => $maySeeFreight
                ? sprintf('Delivery Receipt %s issued (₹%s).', $dr->dr_number, (string) $dr->final_amount)
                : sprintf('Delivery Receipt %s issued.', $dr->dr_number),
            routeName: 'branch.partload.delivery-receipts.show',
            routeParams: ['partloadDeliveryReceipt' => $dr->id],
            dedupeKey: 'partload.delivery.completed:'.$dr->id,
            sourceType: 'partload_delivery_receipt',
            sourceId: $dr->id,
        );
        $bilty = $dr->lorryReceipt;
        $this->confirmDelivery(
            $company,
            $branch,
            'partload.delivery.completed',
            $bilty !== null ? $bilty->billingCustomer ?? $bilty->consignor : $dr->inwardLine?->consignor,
            (string) ($bilty !== null ? $bilty->lr_number : $dr->inwardLine?->gr_number),
            'partload_delivery_receipt',
            $dr->id,
        );
    }

    public function partloadCancelled(Company $company, Branch $branch, string $documentLabel, string $subjectType, string $subjectId, string $remark, ?User $actor = null): void
    {
        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::PARTLOAD_CHALLAN_VIEW, PermissionCodes::INVOICE_VIEW],
            eventCode: 'partload.cancelled',
            category: 'partload',
            title: sprintf('%s cancelled', $documentLabel),
            bodyForViewer: fn (): string => sprintf('%s cancelled. %s', $documentLabel, $remark),
            routeName: null,
            routeParams: [],
            dedupeKey: 'partload.cancelled:'.$subjectType.':'.$subjectId,
            sourceType: $subjectType,
            sourceId: $subjectId,
        );
    }

    // -------------------------------------------------------------------------
    // Platform support
    // -------------------------------------------------------------------------

    public function supportTicketCreated(
        Company $company,
        ?Branch $branch,
        SupportTicket $ticket,
        ?User $actor = null,
    ): void {
        $routeName = $ticket->source->value === 'owner'
            ? 'owner.support.tickets.show'
            : 'branch.support.tickets.show';

        $this->emitOperational(
            company: $company,
            branch: $branch,
            actor: $actor,
            requiredPermissions: [PermissionCodes::SUPPORT_VIEW],
            eventCode: 'support.ticket.created',
            category: 'support',
            title: sprintf('Support ticket %s opened', $ticket->ticket_number),
            bodyForViewer: fn (): string => $ticket->subject,
            routeName: $routeName,
            routeParams: ['ticket' => $ticket->id],
            dedupeKey: 'support.ticket.created:'.$ticket->id,
            sourceType: SupportTicket::class,
            sourceId: $ticket->id,
        );
    }

    // -------------------------------------------------------------------------
    // Administration & Security Events
    // -------------------------------------------------------------------------

    public function membershipChanged(Company $company, User $target, string $summary, ?User $actor = null): void
    {
        $this->emitOperational(
            company: $company,
            branch: null,
            actor: $actor,
            requiredPermissions: [],
            eventCode: 'admin.membership.changed',
            category: 'administration',
            title: sprintf('Access updated for %s', $target->name),
            bodyForViewer: fn (): string => $summary,
            routeName: 'owner.users.all',
            routeParams: [],
            dedupeKey: 'admin.membership.changed:'.$company->id.':'.$target->id.':'.md5($summary),
            sourceType: 'user',
            sourceId: (string) $target->id,
            extraUsers: [$target],
        );
    }

    public function subscriptionActivated(Company $company, CompanySubscription $subscription, bool $isRenewal = false, ?User $actor = null): void
    {
        $eventCode = $isRenewal ? 'admin.subscription.renewed' : 'admin.subscription.activated';
        $paidThrough = $subscription->paid_through_date ?? $subscription->common_renewal_date;
        $this->emitOperational(
            company: $company,
            branch: null,
            actor: $actor,
            requiredPermissions: [],
            eventCode: $eventCode,
            category: 'administration',
            title: $isRenewal ? sprintf('Subscription renewed for %s', $company->name) : sprintf('Subscription activated for %s', $company->name),
            bodyForViewer: fn (): string => sprintf('Subscription for %s is active until %s.', $company->name, $paidThrough?->toDateString() ?? 'N/A'),
            routeName: 'owner.companies.subscription',
            routeParams: ['company' => $company->id],
            dedupeKey: $eventCode.':'.$subscription->id.':'.(string) ($paidThrough?->getTimestamp() ?? 0),
            sourceType: 'company_subscription',
            sourceId: $subscription->id,
            whatsAppVariables: ['ends_on' => $this->displayDate($paidThrough?->toDateString())],
        );
    }

    public function subscriptionPaymentConfirmed(Company $company, PaymentIntent $intent, string $reference): void
    {
        app(WhatsAppNotificationService::class)->alertCompany(
            $company,
            null,
            'admin.subscription.payment_confirmed',
            'Subscription payment',
            ['payment_reference' => $reference, 'amount' => $this->money($intent->currency, (string) $intent->amount)],
            'admin.subscription.payment_confirmed:'.$intent->id,
            'payment_intent',
            $intent->id,
        );
    }

    public function subscriptionInvoiceIssued(Company $company, SubscriptionInvoice $invoice): void
    {
        $number = (string) ($invoice->invoice_number ?? $invoice->approved_number ?? '');
        app(WhatsAppNotificationService::class)->alertCompany(
            $company,
            null,
            'admin.subscription.invoice_issued',
            'Subscription invoice '.$number,
            ['invoice_number' => $number, 'amount' => $this->money($invoice->currency, (string) $invoice->amount)],
            'admin.subscription.invoice_issued:'.$invoice->id,
            'subscription_invoice',
            $invoice->id,
        );
    }

    public function supportTicketUpdated(Company $company, SupportTicket $ticket, string $status, string $dedupeKey): void
    {
        app(WhatsAppNotificationService::class)->alertCompany(
            $company,
            null,
            'support.ticket.updated',
            'Support ticket '.$ticket->ticket_number,
            ['ticket_number' => $ticket->ticket_number, 'ticket_status' => $status],
            'support.ticket.updated:'.$dedupeKey,
            SupportTicket::class,
            $ticket->id,
        );
    }

    public function subscriptionPaymentFailed(Company $company, PaymentIntent $intent): void
    {
        $amount = (string) $intent->amount;
        $this->emitOperational(
            company: $company,
            branch: null,
            actor: null,
            requiredPermissions: [],
            eventCode: 'admin.subscription.payment_failed',
            category: 'administration',
            title: sprintf('Payment failed for %s', $company->name),
            bodyForViewer: fn (): string => sprintf(
                'A subscription payment of %s %s for %s did not succeed.',
                $intent->currency,
                $amount,
                $company->name,
            ),
            routeName: 'owner.companies.subscription',
            routeParams: ['company' => $company->id],
            dedupeKey: 'admin.subscription.payment_failed:'.$intent->id,
            sourceType: 'payment_intent',
            sourceId: $intent->id,
        );
    }

    public function subscriptionGraceStarted(Company $company, CompanySubscription $subscription): void
    {
        $paidThrough = $subscription->paid_through_date?->toDateString() ?? 'none';
        $graceEnds = $subscription->grace_ends_on?->toDateString() ?? 'N/A';
        $this->emitOperational(
            company: $company,
            branch: null,
            actor: null,
            requiredPermissions: [],
            eventCode: 'admin.subscription.grace_started',
            category: 'administration',
            title: sprintf('Grace period started for %s', $company->name),
            bodyForViewer: fn (): string => sprintf(
                'Subscription for %s is in a view-only grace period until %s.',
                $company->name,
                $graceEnds,
            ),
            routeName: 'owner.companies.subscription',
            routeParams: ['company' => $company->id],
            dedupeKey: 'admin.subscription.grace_started:'.$subscription->id.':'.$paidThrough,
            sourceType: 'company_subscription',
            sourceId: $subscription->id,
            whatsAppVariables: [
                'subscription_status' => 'in a view-only grace period',
                'effective_on' => $this->displayDate($subscription->grace_ends_on?->toDateString()),
            ],
        );
    }

    public function subscriptionRestricted(
        Company $company,
        ?CompanySubscription $subscription,
        ?string $effectiveOn,
    ): void {
        $sourceId = $subscription instanceof CompanySubscription ? $subscription->id : $company->id;
        $effective = $effectiveOn !== null && $effectiveOn !== '' ? substr($effectiveOn, 0, 10) : 'none';
        $this->emitOperational(
            company: $company,
            branch: null,
            actor: null,
            requiredPermissions: [],
            eventCode: 'admin.subscription.restricted',
            category: 'administration',
            title: sprintf('Subscription restricted for %s', $company->name),
            bodyForViewer: fn (): string => sprintf(
                'Subscription for %s is restricted. Renew the subscription to continue creating or modifying records.',
                $company->name,
            ),
            routeName: 'owner.companies.subscription',
            routeParams: ['company' => $company->id],
            dedupeKey: 'admin.subscription.restricted:'.$sourceId.':'.$effective,
            sourceType: $subscription instanceof CompanySubscription ? 'company_subscription' : 'company',
            sourceId: $sourceId,
            whatsAppVariables: [
                'subscription_status' => 'restricted',
                'effective_on' => $this->displayDate($effective !== 'none' ? $effective : null),
            ],
        );
    }

    public function subscriptionExpired(Company $company, CompanySubscription $subscription): void
    {
        $this->emitOperational(
            company: $company,
            branch: null,
            actor: null,
            requiredPermissions: [],
            eventCode: 'admin.subscription.expired',
            category: 'administration',
            title: sprintf('Subscription ended for %s', $company->name),
            bodyForViewer: fn (): string => sprintf('Subscription for %s has ended/cancelled.', $company->name),
            routeName: 'owner.companies.subscription',
            routeParams: ['company' => $company->id],
            dedupeKey: 'admin.subscription.expired:'.$subscription->id,
            sourceType: 'company_subscription',
            sourceId: $subscription->id,
            whatsAppVariables: [
                'subscription_status' => 'ended',
                'effective_on' => $this->displayDate($subscription->paid_through_date?->toDateString()),
            ],
        );
    }

    public function trialExpiring(Company $company, int $daysLeft, string $endsAtIso): void
    {
        $eventCode = $daysLeft <= 0 ? 'admin.subscription.trial_expired' : 'admin.subscription.trial_expiring';
        $this->emitOperational(
            company: $company,
            branch: null,
            actor: null,
            requiredPermissions: [],
            eventCode: $eventCode,
            category: 'administration',
            title: $daysLeft <= 0
                ? sprintf('Trial expired for %s', $company->name)
                : sprintf('Trial expires in %d day(s) for %s', $daysLeft, $company->name),
            bodyForViewer: fn (): string => sprintf('Free trial for %s ends on %s.', $company->name, substr($endsAtIso, 0, 10)),
            routeName: 'owner.companies.subscription',
            routeParams: ['company' => $company->id],
            dedupeKey: $eventCode.':'.$company->id.':'.$daysLeft,
            sourceType: 'company',
            sourceId: $company->id,
            whatsAppVariables: [
                'days_left' => max(0, $daysLeft),
                'ends_on' => $this->displayDate(substr($endsAtIso, 0, 10)),
            ],
        );
    }

    public function creditThresholdReached(Company $company, CommunicationChannel $channel, int $remainingMicros, int $thresholdMicros): void
    {
        $this->emitOperational(
            company: $company,
            branch: null,
            actor: null,
            requiredPermissions: [],
            eventCode: 'admin.communication.credit_low',
            category: 'administration',
            title: sprintf('Low %s communication credits for %s', strtoupper($channel->value), $company->name),
            bodyForViewer: fn (): string => sprintf(
                '%s credit balance for %s is %d micros (threshold: %d).',
                strtoupper($channel->value),
                $company->name,
                $remainingMicros,
                $thresholdMicros,
            ),
            routeName: 'owner.communication-settings.index',
            routeParams: ['company' => $company->id],
            dedupeKey: 'credit_low:'.$company->id.':'.$channel->value.':'.$remainingMicros,
            sourceType: 'company',
            sourceId: $company->id,
        );
    }

    public function securityPasswordChanged(User $user): void
    {
        $this->dispatcher->dispatchInAppAfterCommit(
            recipients: [$user],
            eventCode: 'admin.security.password_changed',
            category: 'security',
            title: 'Password updated',
            body: 'Your account password was changed and active sessions were secured.',
            routeName: 'security.edit',
            dedupeKey: 'security.password_changed:'.$user->id.':'.now()->format('YmdHi'),
            sourceType: 'user',
            sourceId: (string) $user->id,
        );
    }

    public function ownershipTransferred(Company $company, ?User $previousOwner, User $newOwner, User $actor): void
    {
        $extras = array_values(array_filter([$previousOwner, $newOwner, $actor]));
        $this->emitOperational(
            company: $company,
            branch: null,
            actor: $actor,
            requiredPermissions: [],
            eventCode: 'admin.security.ownership_transferred',
            category: 'security',
            title: sprintf('Ownership transferred for %s', $company->name),
            bodyForViewer: fn (): string => sprintf(
                'Company %s ownership transferred from %s to %s.',
                $company->name,
                $previousOwner !== null ? $previousOwner->name : 'Previous Owner',
                $newOwner->name,
            ),
            routeName: 'owner.companies.index',
            routeParams: [],
            dedupeKey: 'admin.security.ownership_transferred:'.$company->id.':'.$newOwner->id,
            sourceType: 'company',
            sourceId: $company->id,
            extraUsers: $extras,
        );
    }

    // -------------------------------------------------------------------------
    // Core Pipeline
    // -------------------------------------------------------------------------

    /**
     * @param  list<string>  $requiredPermissions
     * @param  callable(bool): string  $bodyForViewer
     * @param  array<string, mixed>  $routeParams
     * @param  list<User>  $extraUsers
     * @param  list<array{role: string, email: ?string, mobile: ?string, name: string}>  $externalCandidateContacts
     * @param  array<string, scalar>  $externalVariables
     * @param  array<string, scalar|null>  $whatsAppVariables  Set for events that can also alert the company on WhatsApp
     */
    private function emitOperational(
        Company $company,
        ?Branch $branch,
        ?User $actor,
        array $requiredPermissions,
        string $eventCode,
        string $category,
        string $title,
        callable $bodyForViewer,
        ?string $routeName,
        array $routeParams,
        string $dedupeKey,
        string $sourceType,
        string $sourceId,
        array $extraUsers = [],
        array $externalCandidateContacts = [],
        array $externalVariables = [],
        array $whatsAppVariables = [],
    ): void {
        try {
            $inAppPolicy = $this->recipients->resolvePolicy($company, $branch, $eventCode, CommunicationChannel::InApp);
            if ($inAppPolicy['enabled']) {
                $targets = $this->recipients->resolveInAppRecipients(
                    company: $company,
                    branch: $branch,
                    actor: $actor,
                    requiredPermissions: $requiredPermissions,
                    includeOwner: true,
                    includeBranchStaff: $branch !== null,
                    extraUsers: $extraUsers,
                );

                // Partition recipients into freight-visible and freight-masked groups so restricted users never see freight numbers.
                $visibleUsers = [];
                $maskedUsers = [];
                foreach ($targets as $entry) {
                    if ($inAppPolicy['recipient_roles'] !== [] && ! in_array($entry['role'], $inAppPolicy['recipient_roles'], true)) {
                        continue;
                    }
                    if ($entry['show_freight']) {
                        $visibleUsers[] = $entry['user'];
                    } else {
                        $maskedUsers[] = $entry['user'];
                    }
                }

                if ($visibleUsers !== []) {
                    $this->dispatcher->dispatchInAppAfterCommit(
                        recipients: $visibleUsers,
                        eventCode: $eventCode,
                        category: $category,
                        title: $title,
                        body: $bodyForViewer(true),
                        company: $company,
                        branchId: $branch?->id,
                        routeName: $routeName,
                        routeParams: $routeParams,
                        dedupeKey: $dedupeKey,
                        sourceType: $sourceType,
                        sourceId: $sourceId,
                    );
                }

                if ($maskedUsers !== []) {
                    $this->dispatcher->dispatchInAppAfterCommit(
                        recipients: $maskedUsers,
                        eventCode: $eventCode,
                        category: $category,
                        title: $title,
                        body: $bodyForViewer(false),
                        company: $company,
                        branchId: $branch?->id,
                        routeName: $routeName,
                        routeParams: $routeParams,
                        dedupeKey: $dedupeKey,
                        sourceType: $sourceType,
                        sourceId: $sourceId,
                    );
                }
            }

            if ($externalCandidateContacts !== []) {
                $this->dispatchAutoExternalChannels(
                    company: $company,
                    branch: $branch,
                    actor: $actor,
                    eventCode: $eventCode,
                    title: $title,
                    body: $bodyForViewer(true),
                    subjectType: $sourceType,
                    subjectId: $sourceId,
                    dedupeKey: $dedupeKey,
                    contacts: $externalCandidateContacts,
                    variables: $externalVariables,
                );
            }

            if ($whatsAppVariables !== []) {
                app(WhatsAppNotificationService::class)->alertCompany(
                    $company,
                    $branch,
                    $eventCode,
                    $title,
                    $whatsAppVariables,
                    $dedupeKey,
                    $sourceType,
                    $sourceId,
                );
            }
        } catch (Throwable $e) {
            Log::warning('communications.operational_bridge_failed', [
                'event_code' => $eventCode,
                'company_id' => $company->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  list<array{role: string, email: ?string, mobile: ?string, name: string}>  $contacts
     * @param  array<string, scalar>  $variables
     */
    private function dispatchAutoExternalChannels(
        Company $company,
        ?Branch $branch,
        ?User $actor,
        string $eventCode,
        string $title,
        string $body,
        string $subjectType,
        string $subjectId,
        string $dedupeKey,
        array $contacts,
        array $variables,
    ): void {
        // WhatsApp has its own approved templates and consent, handled by WhatsAppNotificationService.
        foreach ([CommunicationChannel::Email, CommunicationChannel::Sms] as $channel) {
            $policy = $this->recipients->resolvePolicy($company, $branch, $eventCode, $channel);
            if (! $policy['enabled'] || $policy['dispatch_mode'] !== 'auto') {
                continue;
            }

            foreach ($contacts as $contact) {
                if ($policy['recipient_roles'] !== [] && ! in_array($contact['role'], $policy['recipient_roles'], true)) {
                    continue;
                }

                $targetContact = $channel === CommunicationChannel::Email ? $contact['email'] : $contact['mobile'];
                if (! filled($targetContact)) {
                    continue;
                }

                $payload = array_filter([
                    'to_email' => $channel === CommunicationChannel::Email ? $targetContact : null,
                    'to_mobile' => $channel !== CommunicationChannel::Email ? $targetContact : null,
                    'subject' => $title,
                    'body' => $body,
                    'template_variables' => $variables,
                    'attachment_branch_id' => $branch?->id,
                ]);

                DB::afterCommit(function () use (
                    $company,
                    $branch,
                    $actor,
                    $eventCode,
                    $channel,
                    $payload,
                    $subjectType,
                    $subjectId,
                    $dedupeKey,
                    $contact,
                    $targetContact,
                ): void {
                    try {
                        $this->dispatch->queue(
                            company: $company,
                            eventCode: $eventCode,
                            channel: $channel,
                            payload: $payload,
                            recipientSnapshot: [
                                'subject_type' => $subjectType,
                                'subject_id' => $subjectId,
                                'recipient_role' => $contact['role'],
                                'recipient_name' => $contact['name'],
                                'recipient_contact' => $targetContact,
                            ],
                            dedupeKey: $dedupeKey.':'.$channel->value.':'.substr(hash('sha256', (string) $targetContact), 0, 12),
                            creditMicros: $channel->isChargeable() ? 1 : 0,
                            actor: $actor,
                            branch: $branch,
                        );
                    } catch (Throwable $e) {
                        Log::info('communications.auto_dispatch_skipped', [
                            'event_code' => $eventCode,
                            'channel' => $channel->value,
                            'company_id' => $company->id,
                            'reason' => $e->getMessage(),
                        ]);
                    }
                });
            }
        }
    }

    private function confirmDelivery(
        Company $company,
        Branch $branch,
        string $eventCode,
        ?Party $customer,
        string $lrNumber,
        string $subjectType,
        string $subjectId,
    ): void {
        app(WhatsAppNotificationService::class)->notifyParty(
            $company,
            $branch,
            $eventCode,
            $customer,
            'Delivery of Bilty '.$lrNumber,
            ['lr_number' => $lrNumber],
            $eventCode.':'.$subjectId,
            $subjectType,
            $subjectId,
        );
    }

    private function money(?string $currency, string $amount): string
    {
        return trim(($currency ?? 'INR').' '.number_format((float) $amount, 2));
    }

    private function displayDate(?string $date): string
    {
        return filled($date) ? CarbonImmutable::parse($date)->format('d M Y') : '';
    }

    private function tripLabel(Trip $trip): string
    {
        $trip->loadMissing('lorryReceipt:id,lr_number');

        return $trip->lorryReceipt?->lr_number !== null
            ? 'Trip LR '.$trip->lorryReceipt->lr_number
            : 'Trip '.substr($trip->id, 0, 8);
    }

    /**
     * @return list<array{role: string, email: ?string, mobile: ?string, name: string}>
     */
    private function lorryReceiptExternalContacts(LorryReceipt $lr): array
    {
        $contacts = [];
        foreach ([
            'consignor' => $lr->consignor,
            'consignee' => $lr->consignee,
            'customer' => $lr->billingCustomer,
        ] as $role => $party) {
            if ($party !== null) {
                $contacts[] = [
                    'role' => $role,
                    'email' => $party->email,
                    'mobile' => $party->contact_number,
                    'name' => $party->name,
                ];
            }
        }

        return $contacts;
    }
}
