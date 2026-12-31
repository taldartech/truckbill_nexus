<?php

declare(strict_types=1);

namespace App\Domains\WhatsApp\Enums;

/**
 * Application messages that can be mapped to an approved Meta template.
 */
enum WhatsAppMessagePurpose: string
{
    case WelcomeMessage = 'welcome_message';
    case TrialExpiryReminder = 'trial_expiry_reminder';
    case SubscriptionActivation = 'subscription_activation';
    case SubscriptionExpiryReminder = 'subscription_expiry_reminder';
    case SubscriptionInvoice = 'subscription_invoice';
    case PaymentConfirmation = 'payment_confirmation';
    case SupportTicketUpdate = 'support_ticket_update';
    case VehicleDocumentExpiry = 'vehicle_document_expiry';
    case DriverDocumentExpiry = 'driver_document_expiry';
    case EwayBillExpiry = 'eway_bill_expiry';
    case PendingPodReminder = 'pending_pod_reminder';
    case MaintenanceReminder = 'maintenance_reminder';
    case BiltyDocument = 'bilty_document';
    case LorryHireDocument = 'lorry_hire_document';
    case ChallanDocument = 'challan_document';
    case DeliveryDocument = 'delivery_document';
    case TransportInvoice = 'transport_invoice';
    case PaymentVoucher = 'payment_voucher';
    case PaymentReceipt = 'payment_receipt';
    case DeliveryConfirmation = 'delivery_confirmation';
    case OutstandingPaymentReminder = 'outstanding_payment_reminder';
    case QuotationRequest = 'quotation_request';
    case BookingDetailsRequest = 'booking_details_request';

    public static function forEvent(string $eventCode): ?self
    {
        foreach (self::cases() as $purpose) {
            if (in_array($eventCode, $purpose->eventCodes(), true)) {
                return $purpose;
            }
        }

        return null;
    }

    public function label(): string
    {
        return match ($this) {
            self::WelcomeMessage => 'Welcome message',
            self::TrialExpiryReminder => 'Trial expiry reminder',
            self::SubscriptionActivation => 'Subscription activation',
            self::SubscriptionExpiryReminder => 'Subscription expiry reminder',
            self::SubscriptionInvoice => 'Subscription invoice',
            self::PaymentConfirmation => 'Payment confirmation',
            self::SupportTicketUpdate => 'Support ticket update',
            self::VehicleDocumentExpiry => 'Vehicle document expiry',
            self::DriverDocumentExpiry => 'Driver licence expiry',
            self::EwayBillExpiry => 'E-Way Bill expiry',
            self::PendingPodReminder => 'Pending POD reminder',
            self::MaintenanceReminder => 'Upcoming maintenance',
            self::BiltyDocument => 'Bilty',
            self::LorryHireDocument => 'Lorry Hire',
            self::ChallanDocument => 'Challan and Main Challan',
            self::DeliveryDocument => 'Memo/POD and Delivery Receipt',
            self::TransportInvoice => 'Invoice',
            self::PaymentVoucher => 'Payment Voucher',
            self::PaymentReceipt => 'Payment Receipt',
            self::DeliveryConfirmation => 'Delivery confirmation',
            self::OutstandingPaymentReminder => 'Outstanding payment reminder',
            self::QuotationRequest => 'Transporter quotation request',
            self::BookingDetailsRequest => 'Pending booking details request',
        };
    }

    /**
     * Named parameters a template may use. Positional templates use this order.
     *
     * @return list<string>
     */
    public function variables(): array
    {
        return match ($this) {
            self::WelcomeMessage => ['recipient_name', 'company_name'],
            self::TrialExpiryReminder => ['company_name', 'days_left', 'ends_on'],
            self::SubscriptionActivation => ['company_name', 'ends_on'],
            self::SubscriptionExpiryReminder => ['company_name', 'subscription_status', 'effective_on'],
            self::SubscriptionInvoice => ['company_name', 'invoice_number', 'amount'],
            self::PaymentConfirmation => ['company_name', 'payment_reference', 'amount'],
            self::SupportTicketUpdate => ['ticket_number', 'ticket_status', 'company_name'],
            self::VehicleDocumentExpiry => ['vehicle_number', 'document_type', 'expiry_date', 'company_name'],
            self::DriverDocumentExpiry => ['driver_name', 'document_type', 'expiry_date', 'company_name'],
            self::EwayBillExpiry => ['eway_bill_number', 'lr_number', 'expiry_date', 'company_name'],
            self::PendingPodReminder => ['lr_number', 'delivered_on', 'company_name'],
            self::MaintenanceReminder => ['vehicle_number', 'schedule_title', 'due_on', 'company_name'],
            self::BiltyDocument,
            self::LorryHireDocument,
            self::ChallanDocument,
            self::DeliveryDocument,
            self::TransportInvoice,
            self::PaymentVoucher,
            self::PaymentReceipt => ['recipient_name', 'document_label', 'company_name'],
            self::DeliveryConfirmation => ['recipient_name', 'lr_number', 'company_name'],
            self::OutstandingPaymentReminder => ['recipient_name', 'invoice_number', 'amount', 'due_date', 'company_name'],
            self::QuotationRequest => ['company_name', 'enquiry_number', 'from_station', 'to_station', 'vehicle_type', 'goods_description', 'weight_mt', 'loading_date', 'company_contact'],
            self::BookingDetailsRequest => ['company_name', 'enquiry_number', 'route', 'requested_details', 'company_contact'],
        };
    }

    public function requiresDocument(): bool
    {
        return match ($this) {
            self::SubscriptionInvoice,
            self::BiltyDocument,
            self::LorryHireDocument,
            self::ChallanDocument,
            self::DeliveryDocument,
            self::TransportInvoice,
            self::PaymentVoucher,
            self::PaymentReceipt => true,
            default => false,
        };
    }

    /**
     * Messages to a transport company's own contacts, sent on that company's behalf.
     * Everything else goes from TruckBill to the TruckBill customer.
     */
    public function isForCompanyContacts(): bool
    {
        return match ($this) {
            self::BiltyDocument,
            self::LorryHireDocument,
            self::ChallanDocument,
            self::DeliveryDocument,
            self::TransportInvoice,
            self::PaymentVoucher,
            self::PaymentReceipt,
            self::DeliveryConfirmation,
            self::OutstandingPaymentReminder,
            self::QuotationRequest,
            self::BookingDetailsRequest => true,
            default => false,
        };
    }

    /**
     * Documents that show commercial amounts and so need freight visibility to send.
     */
    public function showsCommercialAmounts(): bool
    {
        return match ($this) {
            self::LorryHireDocument,
            self::TransportInvoice,
            self::PaymentVoucher,
            self::PaymentReceipt => true,
            default => false,
        };
    }

    /**
     * @return list<string>
     */
    public function eventCodes(): array
    {
        return match ($this) {
            self::WelcomeMessage => ['admin.whatsapp.welcome'],
            self::TrialExpiryReminder => ['admin.subscription.trial_expiring', 'admin.subscription.trial_expired'],
            self::SubscriptionActivation => ['admin.subscription.activated', 'admin.subscription.renewed'],
            self::SubscriptionExpiryReminder => ['admin.subscription.grace_started', 'admin.subscription.restricted', 'admin.subscription.expired'],
            self::SubscriptionInvoice => ['admin.subscription.invoice_issued'],
            self::PaymentConfirmation => ['admin.subscription.payment_confirmed'],
            self::SupportTicketUpdate => ['support.ticket.updated'],
            self::VehicleDocumentExpiry => ['fleet.document.expiring', 'fleet.document.expired'],
            self::DriverDocumentExpiry => ['driver.licence.expiring'],
            self::EwayBillExpiry => ['bilty.eway_bill.expiring'],
            self::PendingPodReminder => ['bilty.pod.pending'],
            self::MaintenanceReminder => ['fleet.service.upcoming', 'fleet.service.due', 'fleet.service.overdue'],
            self::BiltyDocument => ['bilty.created', 'ownfleet.bilty.created', 'partload.bilty.created'],
            self::LorryHireDocument => ['broker.lorry_hire.created'],
            self::ChallanDocument => ['partload.challan.created'],
            self::DeliveryDocument => ['document.delivery_shared'],
            self::TransportInvoice => ['broker.invoice.issued', 'ownfleet.invoice.issued', 'partload.invoice.issued'],
            self::PaymentVoucher => ['broker.voucher.created'],
            self::PaymentReceipt => ['broker.invoice.payment_received', 'broker.invoice.fully_paid'],
            self::DeliveryConfirmation => ['broker.delivery.completed', 'ownfleet.delivery.completed', 'partload.delivery.completed'],
            self::OutstandingPaymentReminder => ['invoice.payment.outstanding'],
            self::QuotationRequest => ['enquiry.quotation_requested'],
            self::BookingDetailsRequest => ['enquiry.booking_details_requested'],
        };
    }

    /**
     * Purposes that can be sent without someone pressing Send. Company documents never are.
     */
    public function supportsAutomaticSending(): bool
    {
        return match ($this) {
            self::SubscriptionInvoice => true,
            self::WelcomeMessage,
            self::QuotationRequest,
            self::BookingDetailsRequest => false,
            default => ! $this->requiresDocument(),
        };
    }
}
