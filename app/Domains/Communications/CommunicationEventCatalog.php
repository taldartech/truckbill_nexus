<?php

declare(strict_types=1);

namespace App\Domains\Communications;

/**
 * Authoritative Phase 9 Operational & Administration Communication Event Catalogue.
 *
 * Shared by database seeding, OperationalNotificationBridge, Internal Admin template
 * management, and Owner communication settings.
 */
final class CommunicationEventCatalog
{
    /**
     * @return list<array{
     *     code: string,
     *     name: string,
     *     category: string,
     *     mandatory: bool,
     *     approved_variables: list<string>,
     *     default_recipients: list<string>
     * }>
     */
    public static function definitions(): array
    {
        return [
            // Enquiry
            ['code' => 'enquiry.created', 'name' => 'Enquiry created', 'category' => 'enquiry', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'enquiry_number', 'customer_name', 'route'], 'default_recipients' => ['owner', 'admin', 'operator']],
            ['code' => 'enquiry.quotation_requested', 'name' => 'Transporter quotation requested', 'category' => 'enquiry', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'enquiry_number', 'from_station', 'to_station', 'vehicle_type', 'goods_description', 'weight_mt', 'loading_date', 'special_requirements', 'company_contact'], 'default_recipients' => ['transporter']],
            ['code' => 'enquiry.quotation_generated', 'name' => 'Enquiry quotation generated', 'category' => 'enquiry', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'enquiry_number', 'quotation_number', 'customer_name', 'amount'], 'default_recipients' => ['owner', 'admin', 'customer']],
            ['code' => 'enquiry.booking_details_requested', 'name' => 'Pending booking details requested', 'category' => 'enquiry', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'enquiry_number', 'route', 'agreed_freight', 'requested_details', 'company_contact'], 'default_recipients' => ['transporter']],
            ['code' => 'enquiry.converted', 'name' => 'Enquiry converted', 'category' => 'enquiry', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'enquiry_number', 'document_label', 'customer_name'], 'default_recipients' => ['owner', 'admin', 'operator']],
            ['code' => 'enquiry.closed', 'name' => 'Enquiry closed / cancelled', 'category' => 'enquiry', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'enquiry_number', 'status', 'customer_name'], 'default_recipients' => ['owner', 'admin']],

            // Broker & Unified Lorry Receipt
            ['code' => 'bilty.created', 'name' => 'Bilty created', 'category' => 'broker', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'lr_number', 'route', 'customer_name'], 'default_recipients' => ['owner', 'admin', 'operator', 'consignor', 'consignee']],
            ['code' => 'bilty.updated', 'name' => 'Bilty updated', 'category' => 'broker', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'lr_number', 'route', 'customer_name'], 'default_recipients' => ['owner', 'admin', 'operator']],
            ['code' => 'bilty.issued', 'name' => 'Bilty issued', 'category' => 'broker', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'lr_number', 'route', 'customer_name'], 'default_recipients' => ['owner', 'admin', 'consignor', 'consignee']],
            ['code' => 'bilty.cancelled', 'name' => 'Bilty cancelled', 'category' => 'broker', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'lr_number', 'remark'], 'default_recipients' => ['owner', 'admin', 'operator']],
            ['code' => 'broker.lorry_hire.created', 'name' => 'Broker Lorry Hire created', 'category' => 'broker', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'hire_number', 'lr_number', 'transporter_name', 'vehicle_number'], 'default_recipients' => ['owner', 'admin', 'transporter', 'truck_owner']],
            ['code' => 'broker.lorry_hire.cancelled', 'name' => 'Broker Lorry Hire cancelled', 'category' => 'broker', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'hire_number', 'lr_number', 'remark'], 'default_recipients' => ['owner', 'admin', 'transporter']],
            ['code' => 'broker.voucher.created', 'name' => 'Transporter Voucher created', 'category' => 'broker', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'voucher_number', 'hire_number', 'transporter_name', 'amount'], 'default_recipients' => ['owner', 'admin', 'transporter']],
            ['code' => 'broker.voucher.status_changed', 'name' => 'Transporter Voucher status changed', 'category' => 'broker', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'voucher_number', 'status', 'transporter_name'], 'default_recipients' => ['owner', 'admin']],
            ['code' => 'broker.voucher.payment_realized', 'name' => 'Transporter Voucher payment realized', 'category' => 'broker', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'voucher_number', 'transporter_name', 'amount', 'reference'], 'default_recipients' => ['owner', 'admin', 'transporter']],
            ['code' => 'broker.memo.assigned', 'name' => 'Broker Memo / POD assigned', 'category' => 'broker', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'lr_number', 'memo_number', 'pod_number'], 'default_recipients' => ['owner', 'admin', 'customer', 'transporter']],
            ['code' => 'broker.delivery.completed', 'name' => 'Broker delivery completed', 'category' => 'broker', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'lr_number', 'memo_number', 'customer_name'], 'default_recipients' => ['owner', 'admin', 'customer', 'consignor', 'consignee']],
            ['code' => 'broker.invoice.issued', 'name' => 'Broker customer invoice issued', 'category' => 'broker', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'invoice_number', 'customer_name', 'amount'], 'default_recipients' => ['owner', 'admin', 'customer']],
            ['code' => 'broker.invoice.payment_received', 'name' => 'Broker invoice payment received', 'category' => 'broker', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'invoice_number', 'receipt_number', 'customer_name', 'amount'], 'default_recipients' => ['owner', 'admin', 'customer']],
            ['code' => 'broker.invoice.fully_paid', 'name' => 'Broker invoice fully paid', 'category' => 'broker', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'invoice_number', 'customer_name', 'amount'], 'default_recipients' => ['owner', 'admin', 'customer']],
            ['code' => 'broker.invoice.cancelled', 'name' => 'Broker invoice cancelled', 'category' => 'broker', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'invoice_number', 'customer_name', 'remark'], 'default_recipients' => ['owner', 'admin']],

            // OwnFleet
            ['code' => 'ownfleet.bilty.created', 'name' => 'OwnFleet Bilty & Trip created', 'category' => 'ownfleet', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'lr_number', 'trip_number', 'vehicle_number'], 'default_recipients' => ['owner', 'admin', 'operator', 'driver']],
            ['code' => 'ownfleet.driver.assigned', 'name' => 'OwnFleet Driver assigned', 'category' => 'ownfleet', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'trip_number', 'vehicle_number', 'driver_name'], 'default_recipients' => ['owner', 'admin', 'driver']],
            ['code' => 'ownfleet.trip.started', 'name' => 'OwnFleet Trip started', 'category' => 'ownfleet', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'trip_number', 'lr_number', 'vehicle_number', 'driver_name'], 'default_recipients' => ['owner', 'admin', 'customer', 'driver']],
            ['code' => 'ownfleet.trip.delayed', 'name' => 'OwnFleet Trip completed delayed', 'category' => 'ownfleet', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'trip_number', 'lr_number', 'vehicle_number'], 'default_recipients' => ['owner', 'admin']],
            ['code' => 'ownfleet.trip.completed', 'name' => 'OwnFleet Trip completed', 'category' => 'ownfleet', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'trip_number', 'lr_number', 'vehicle_number'], 'default_recipients' => ['owner', 'admin', 'customer']],
            ['code' => 'ownfleet.driver.settlement', 'name' => 'OwnFleet Driver settlement / advance', 'category' => 'ownfleet', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'driver_name', 'entry_type', 'amount'], 'default_recipients' => ['owner', 'admin', 'driver']],
            ['code' => 'ownfleet.delivery.completed', 'name' => 'OwnFleet delivery completed', 'category' => 'ownfleet', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'lr_number', 'trip_number', 'customer_name'], 'default_recipients' => ['owner', 'admin', 'customer']],
            ['code' => 'ownfleet.invoice.issued', 'name' => 'OwnFleet Trip invoice issued', 'category' => 'ownfleet', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'invoice_number', 'customer_name', 'amount'], 'default_recipients' => ['owner', 'admin', 'customer']],
            ['code' => 'ownfleet.invoice.payment_received', 'name' => 'OwnFleet Trip invoice payment received', 'category' => 'ownfleet', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'invoice_number', 'customer_name', 'amount'], 'default_recipients' => ['owner', 'admin', 'customer']],
            ['code' => 'ownfleet.trip.cancelled', 'name' => 'OwnFleet Trip cancelled', 'category' => 'ownfleet', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'trip_number', 'lr_number', 'remark'], 'default_recipients' => ['owner', 'admin']],
            ['code' => 'ownfleet.invoice.cancelled', 'name' => 'OwnFleet Trip invoice cancelled', 'category' => 'ownfleet', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'invoice_number', 'customer_name', 'remark'], 'default_recipients' => ['owner', 'admin']],
            ['code' => 'fleet.document.expiring', 'name' => 'Vehicle Document expiring', 'category' => 'ownfleet', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'vehicle_number', 'document_type', 'expiry_date', 'lead_days'], 'default_recipients' => ['owner', 'admin', 'operator']],
            ['code' => 'fleet.document.expired', 'name' => 'Vehicle Document expired', 'category' => 'ownfleet', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'vehicle_number', 'document_type', 'expiry_date'], 'default_recipients' => ['owner', 'admin', 'operator']],
            ['code' => 'fleet.service.upcoming', 'name' => 'Vehicle Service upcoming', 'category' => 'ownfleet', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'vehicle_number', 'schedule_title', 'next_due_date', 'next_due_odometer'], 'default_recipients' => ['owner', 'admin', 'operator']],
            ['code' => 'fleet.service.due', 'name' => 'Vehicle Service due', 'category' => 'ownfleet', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'vehicle_number', 'schedule_title', 'next_due_date', 'next_due_odometer'], 'default_recipients' => ['owner', 'admin', 'operator']],
            ['code' => 'fleet.service.overdue', 'name' => 'Vehicle Service overdue', 'category' => 'ownfleet', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'vehicle_number', 'schedule_title', 'next_due_date', 'next_due_odometer'], 'default_recipients' => ['owner', 'admin', 'operator']],
            ['code' => 'fleet.job_card.completed', 'name' => 'Job Card completed', 'category' => 'ownfleet', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'job_card_number', 'vehicle_number'], 'default_recipients' => ['owner', 'admin', 'operator']],
            ['code' => 'fleet.stock.low', 'name' => 'Spare Parts below reorder level', 'category' => 'ownfleet', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'part_code', 'part_name', 'store_name', 'quantity'], 'default_recipients' => ['owner', 'admin', 'operator']],

            // Partload
            ['code' => 'partload.bilty.created', 'name' => 'Partload Bilty created', 'category' => 'partload', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'lr_number', 'route', 'customer_name'], 'default_recipients' => ['owner', 'admin', 'consignor', 'consignee']],
            ['code' => 'partload.challan.created', 'name' => 'Partload Challan created', 'category' => 'partload', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'challan_number', 'route', 'vehicle_number'], 'default_recipients' => ['owner', 'admin', 'operator']],
            ['code' => 'partload.challan.dispatched', 'name' => 'Partload Challan dispatched', 'category' => 'partload', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'challan_number', 'route', 'vehicle_number'], 'default_recipients' => ['owner', 'admin', 'driver']],
            ['code' => 'partload.inward.recorded', 'name' => 'Partload Inward recorded', 'category' => 'partload', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'inward_number', 'challan_number'], 'default_recipients' => ['owner', 'admin', 'operator']],
            ['code' => 'partload.delivery.completed', 'name' => 'Partload Delivery Receipt issued', 'category' => 'partload', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'dr_number', 'lr_number', 'consignee_name', 'amount'], 'default_recipients' => ['owner', 'admin', 'consignee']],
            ['code' => 'partload.invoice.issued', 'name' => 'Partload Invoice issued', 'category' => 'partload', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'invoice_number', 'customer_name', 'amount'], 'default_recipients' => ['owner', 'admin', 'customer']],
            ['code' => 'partload.invoice.payment_received', 'name' => 'Partload Invoice payment received', 'category' => 'partload', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'invoice_number', 'customer_name', 'amount'], 'default_recipients' => ['owner', 'admin', 'customer']],
            ['code' => 'partload.cancelled', 'name' => 'Partload document cancelled', 'category' => 'partload', 'mandatory' => false, 'approved_variables' => ['company_name', 'branch_name', 'document_label', 'remark'], 'default_recipients' => ['owner', 'admin']],

            // Administration & Security (mandatory where security/lifecycle critical)
            ['code' => 'admin.user.invited', 'name' => 'User invited', 'category' => 'administration', 'mandatory' => true, 'approved_variables' => ['company_name', 'email', 'role_name', 'invited_by'], 'default_recipients' => ['owner', 'admin']],
            ['code' => 'admin.membership.changed', 'name' => 'User role or membership changed', 'category' => 'administration', 'mandatory' => true, 'approved_variables' => ['company_name', 'branch_name', 'user_name', 'role_name'], 'default_recipients' => ['owner', 'admin']],
            ['code' => 'user.membership.deactivated', 'name' => 'Membership deactivated', 'category' => 'administration', 'mandatory' => true, 'approved_variables' => ['company_name', 'user_name'], 'default_recipients' => ['owner', 'admin']],
            ['code' => 'user.membership.reactivated', 'name' => 'Membership reactivated', 'category' => 'administration', 'mandatory' => true, 'approved_variables' => ['company_name', 'user_name'], 'default_recipients' => ['owner', 'admin']],
            ['code' => 'admin.subscription.activated', 'name' => 'Subscription activated', 'category' => 'administration', 'mandatory' => true, 'approved_variables' => ['company_name', 'plan_summary', 'ends_on'], 'default_recipients' => ['owner']],
            ['code' => 'admin.subscription.renewed', 'name' => 'Subscription renewed', 'category' => 'administration', 'mandatory' => true, 'approved_variables' => ['company_name', 'plan_summary', 'ends_on'], 'default_recipients' => ['owner']],
            ['code' => 'admin.subscription.trial_expiring', 'name' => 'Trial expiring reminder', 'category' => 'administration', 'mandatory' => true, 'approved_variables' => ['company_name', 'days_left', 'ends_at'], 'default_recipients' => ['owner']],
            ['code' => 'admin.subscription.trial_expired', 'name' => 'Trial expired', 'category' => 'administration', 'mandatory' => true, 'approved_variables' => ['company_name', 'ends_at'], 'default_recipients' => ['owner']],
            ['code' => 'admin.subscription.payment_failed', 'name' => 'Subscription payment failed', 'category' => 'administration', 'mandatory' => true, 'approved_variables' => ['company_name', 'amount', 'currency'], 'default_recipients' => ['owner']],
            ['code' => 'admin.subscription.grace_started', 'name' => 'Grace period started', 'category' => 'administration', 'mandatory' => true, 'approved_variables' => ['company_name', 'paid_through_date', 'grace_ends_on'], 'default_recipients' => ['owner']],
            ['code' => 'admin.subscription.restricted', 'name' => 'Subscription restricted', 'category' => 'administration', 'mandatory' => true, 'approved_variables' => ['company_name', 'effective_on'], 'default_recipients' => ['owner']],
            ['code' => 'admin.subscription.expired', 'name' => 'Subscription cancelled / expired', 'category' => 'administration', 'mandatory' => true, 'approved_variables' => ['company_name', 'effective_on'], 'default_recipients' => ['owner']],
            ['code' => 'admin.communication.credit_low', 'name' => 'Communication credit balance low', 'category' => 'administration', 'mandatory' => true, 'approved_variables' => ['company_name', 'channel', 'available_micros', 'threshold_micros'], 'default_recipients' => ['owner']],
            ['code' => 'admin.security.password_changed', 'name' => 'Password changed / reset', 'category' => 'security', 'mandatory' => true, 'approved_variables' => ['user_name', 'email'], 'default_recipients' => ['owner']],
            ['code' => 'admin.security.ownership_transferred', 'name' => 'Company ownership transferred', 'category' => 'security', 'mandatory' => true, 'approved_variables' => ['company_name', 'previous_owner', 'new_owner'], 'default_recipients' => ['owner', 'internal']],

            // Reminders and TruckBill messages also available on WhatsApp
            ['code' => 'bilty.eway_bill.expiring', 'name' => 'E-Way Bill expiring', 'category' => 'operations', 'mandatory' => false, 'approved_variables' => ['company_name', 'eway_bill_number', 'lr_number', 'expiry_date'], 'default_recipients' => ['owner', 'admin', 'operator']],
            ['code' => 'bilty.pod.pending', 'name' => 'POD pending', 'category' => 'operations', 'mandatory' => false, 'approved_variables' => ['company_name', 'lr_number', 'delivered_on'], 'default_recipients' => ['owner', 'admin', 'operator']],
            ['code' => 'driver.licence.expiring', 'name' => 'Driver licence expiring', 'category' => 'ownfleet', 'mandatory' => false, 'approved_variables' => ['company_name', 'driver_name', 'document_type', 'expiry_date'], 'default_recipients' => ['owner', 'admin']],
            ['code' => 'invoice.payment.outstanding', 'name' => 'Customer payment outstanding', 'category' => 'operations', 'mandatory' => false, 'approved_variables' => ['company_name', 'recipient_name', 'invoice_number', 'amount', 'due_date'], 'default_recipients' => ['customer']],
            ['code' => 'document.delivery_shared', 'name' => 'Memo/POD or Delivery Receipt shared', 'category' => 'communications', 'mandatory' => false, 'approved_variables' => ['company_name', 'recipient_name', 'document_label'], 'default_recipients' => ['customer']],
            ['code' => 'admin.whatsapp.welcome', 'name' => 'WhatsApp welcome message', 'category' => 'administration', 'mandatory' => true, 'approved_variables' => ['recipient_name', 'company_name'], 'default_recipients' => ['owner']],
            ['code' => 'admin.subscription.invoice_issued', 'name' => 'Subscription invoice issued', 'category' => 'administration', 'mandatory' => true, 'approved_variables' => ['company_name', 'invoice_number', 'amount'], 'default_recipients' => ['owner']],
            ['code' => 'admin.subscription.payment_confirmed', 'name' => 'Subscription payment confirmed', 'category' => 'administration', 'mandatory' => true, 'approved_variables' => ['company_name', 'payment_reference', 'amount'], 'default_recipients' => ['owner']],
            ['code' => 'support.ticket.updated', 'name' => 'Support ticket updated', 'category' => 'administration', 'mandatory' => true, 'approved_variables' => ['ticket_number', 'ticket_status', 'company_name'], 'default_recipients' => ['owner']],

            // Legacy / General sharing aliases
            ['code' => 'invoice.issued', 'name' => 'Customer invoice issued', 'category' => 'operations', 'mandatory' => false, 'approved_variables' => ['company_name', 'invoice_number', 'customer_name', 'amount'], 'default_recipients' => ['owner', 'admin', 'customer']],
            ['code' => 'document.manual_share', 'name' => 'Manual document share', 'category' => 'communications', 'mandatory' => false, 'approved_variables' => ['document_label', 'company_name', 'message_preview', 'short_link', 'recipient_name'], 'default_recipients' => ['customer', 'consignor', 'consignee', 'transporter']],
        ];
    }

    /**
     * @return list<string>
     */
    public static function approvedVariablesFor(string $eventCode): array
    {
        foreach (self::definitions() as $def) {
            if ($def['code'] === $eventCode) {
                return $def['approved_variables'];
            }
        }

        return ['company_name', 'branch_name', 'document_label', 'message_preview', 'recipient_name', 'short_link'];
    }

    public static function isMandatory(string $eventCode): bool
    {
        foreach (self::definitions() as $definition) {
            if ($definition['code'] === $eventCode) {
                return $definition['mandatory'];
            }
        }

        return false;
    }
}
