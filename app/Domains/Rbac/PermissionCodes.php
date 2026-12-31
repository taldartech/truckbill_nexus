<?php

namespace App\Domains\Rbac;

/**
 * Stable permission codes.
 *
 * Customer operations & modules + Internal Team functional permissions.
 */
final class PermissionCodes
{
    // Customer Common Operations
    public const PLATFORM_VIEW = 'platform.operations.view';

    public const PLATFORM_CREATE = 'platform.operations.create';

    public const PLATFORM_EDIT = 'platform.operations.edit';

    public const PLATFORM_DELETE = 'platform.operations.delete';

    public const PLATFORM_CANCEL = 'platform.operations.cancel';

    public const PLATFORM_PRINT = 'platform.operations.print';

    public const PLATFORM_EXPORT = 'platform.operations.export';

    public const PLATFORM_MANAGE_SETTINGS = 'platform.operations.manage_settings';

    public const PLATFORM_VIEW_FREIGHT = 'platform.operations.view_freight';

    // Customer Masters & Reports
    public const MASTERS_VIEW = 'masters.view';

    public const MASTERS_CREATE = 'masters.create';

    public const MASTERS_EDIT = 'masters.edit';

    public const MASTERS_MANAGE = 'masters.manage';

    public const MASTERS_FASTAG_LOOKUP = 'masters.fastag_lookup';

    public const REPORTS_VIEW = 'reports.view';

    public const REPORTS_EXPORT = 'reports.export';

    // Customer Enquiries & Quotations
    public const ENQUIRY_VIEW = 'enquiry.view';

    public const ENQUIRY_CREATE = 'enquiry.create';

    public const ENQUIRY_EDIT = 'enquiry.edit';

    public const ENQUIRY_ASSIGN = 'enquiry.assign';

    public const ENQUIRY_CONVERT = 'enquiry.convert';

    public const ENQUIRY_DELETE = 'enquiry.delete';

    public const QUOTATION_VIEW = 'quotation.view';

    public const QUOTATION_CREATE = 'quotation.create';

    public const QUOTATION_EDIT = 'quotation.edit';

    public const QUOTATION_SELECT = 'quotation.select';

    public const QUOTATION_BROADCAST = 'quotation.broadcast';

    // Customer Unified Lorry Receipts
    public const LR_VIEW = 'lr.view';

    public const LR_CREATE = 'lr.create';

    public const LR_EDIT = 'lr.edit';

    public const LR_CANCEL = 'lr.cancel';

    public const LR_DELETE = 'lr.delete';

    public const LR_NUMBER_ADJUST = 'lr.number.adjust';

    // Customer OwnFleet Trips, Invoices & Payments
    public const TRIP_VIEW = 'trip.view';

    public const TRIP_CREATE = 'trip.create';

    public const TRIP_EDIT = 'trip.edit';

    public const TRIP_DISPATCH = 'trip.dispatch';

    public const TRIP_COMPLETE = 'trip.complete';

    public const TRIP_CANCEL = 'trip.cancel';

    public const TRIP_DELETE = 'trip.delete';

    public const TRIP_TOLL_FETCH = 'trip.toll_fetch';

    public const TRIP_TOLL_RATES = 'trip.toll_rates';

    public const GENERAL_EXPENSE_VIEW = 'general_expense.view';

    public const GENERAL_EXPENSE_CREATE = 'general_expense.create';

    public const GENERAL_EXPENSE_EDIT = 'general_expense.edit';

    public const GENERAL_EXPENSE_DELETE = 'general_expense.delete';

    public const INVOICE_VIEW = 'invoice.view';

    public const INVOICE_CREATE = 'invoice.create';

    public const INVOICE_EDIT = 'invoice.edit';

    public const INVOICE_CANCEL = 'invoice.cancel';

    public const INVOICE_DELETE = 'invoice.delete';

    public const INVOICE_PRINT = 'invoice.print';

    public const PAYMENT_VIEW = 'payment.view';

    public const PAYMENT_CREATE = 'payment.create';

    // Customer Broker
    public const BROKER_LORRY_HIRE_VIEW = 'broker.lorry_hire.view';

    public const BROKER_LORRY_HIRE_CREATE = 'broker.lorry_hire.create';

    public const BROKER_LORRY_HIRE_EDIT = 'broker.lorry_hire.edit';

    public const BROKER_LORRY_HIRE_CANCEL = 'broker.lorry_hire.cancel';

    public const BROKER_VOUCHER_VIEW = 'broker.voucher.view';

    public const BROKER_VOUCHER_CREATE = 'broker.voucher.create';

    public const BROKER_VOUCHER_EDIT = 'broker.voucher.edit';

    public const BROKER_VOUCHER_STATUS = 'broker.voucher.status';

    public const BROKER_VOUCHER_BULK = 'broker.voucher.bulk';

    public const BROKER_DELIVERY_VIEW = 'broker.delivery.view';

    public const BROKER_DELIVERY_MANAGE = 'broker.delivery.manage';

    public const BROKER_ADJUSTMENT_VIEW = 'broker.adjustment.view';

    public const BROKER_ADJUSTMENT_CREATE = 'broker.adjustment.create';

    public const BROKER_INVOICE_VIEW = 'broker.invoice.view';

    public const BROKER_INVOICE_CREATE = 'broker.invoice.create';

    public const BROKER_INVOICE_EDIT = 'broker.invoice.edit';

    public const BROKER_INVOICE_CANCEL = 'broker.invoice.cancel';

    public const BROKER_INVOICE_PRINT = 'broker.invoice.print';

    public const BROKER_LINKED_BILTY_VIEW = 'broker.linked_bilty.view';

    public const BROKER_LINKED_BILTY_CREATE = 'broker.linked_bilty.create';

    public const BROKER_LINKED_BILTY_PAY = 'broker.linked_bilty.pay';

    public const BROKER_BOOK_BALANCE_VIEW = 'broker.book_balance.view';

    public const BROKER_BOOK_BALANCE_MANAGE = 'broker.book_balance.manage';

    // Customer Partload
    public const PARTLOAD_CHALLAN_VIEW = 'partload.challan.view';

    public const PARTLOAD_CHALLAN_CREATE = 'partload.challan.create';

    public const PARTLOAD_CHALLAN_DISPATCH = 'partload.challan.dispatch';

    public const PARTLOAD_CHALLAN_CANCEL = 'partload.challan.cancel';

    public const PARTLOAD_INWARD_VIEW = 'partload.inward.view';

    public const PARTLOAD_INWARD_CREATE = 'partload.inward.create';

    public const PARTLOAD_DR_VIEW = 'partload.delivery_receipt.view';

    public const PARTLOAD_DR_CREATE = 'partload.delivery_receipt.create';

    public const PARTLOAD_DR_EDIT = 'partload.delivery_receipt.edit';

    public const PARTLOAD_DR_DELETE = 'partload.delivery_receipt.delete';

    // Customer Accounting Add-on & Financial Visibility
    public const BRANCH_ACCOUNTING_VIEW = 'branch.accounting.view';

    public const BRANCH_ACCOUNTING_VOUCHER_CREATE = 'branch.accounting.voucher.create';

    public const BRANCH_ACCOUNTING_REPORT_VIEW = 'branch.accounting.report.view';

    public const BRANCH_ACCOUNTING_APPROVE = 'branch.accounting.approve';

    public const BRANCH_ACCOUNTING_REVERSE = 'branch.accounting.reverse';

    public const BRANCH_ACCOUNTING_MASTER_MANAGE = 'branch.accounting.master.manage';

    public const BRANCH_ACCOUNTING_VIEW_FINANCIAL = 'branch.accounting.view_financial';

    public const BRANCH_ACCOUNTING_TALLY_EXPORT = 'branch.accounting.tally.export';

    // Customer OwnFleet Assets, Maintenance, Workshop & Inventory (Phase 10)
    public const FLEET_DOCUMENT_VIEW = 'fleet.document.view';

    public const FLEET_DOCUMENT_MANAGE = 'fleet.document.manage';

    public const FLEET_TYRE_VIEW = 'fleet.tyre.view';

    public const FLEET_TYRE_MANAGE = 'fleet.tyre.manage';

    public const FLEET_BATTERY_VIEW = 'fleet.battery.view';

    public const FLEET_BATTERY_MANAGE = 'fleet.battery.manage';

    public const FLEET_MAINTENANCE_VIEW = 'fleet.maintenance.view';

    public const FLEET_MAINTENANCE_SCHEDULE = 'fleet.maintenance.schedule';

    public const FLEET_MAINTENANCE_COMPLETE = 'fleet.maintenance.complete';

    public const FLEET_JOB_CARD_CREATE = 'fleet.job_card.create';

    public const FLEET_JOB_CARD_MANAGE = 'fleet.job_card.manage';

    public const FLEET_SPARE_PART_MANAGE = 'fleet.spare_part.manage';

    public const FLEET_STORE_MANAGE = 'fleet.store.manage';

    public const FLEET_INVENTORY_VIEW = 'fleet.inventory.view';

    public const FLEET_INVENTORY_PURCHASE = 'fleet.inventory.purchase';

    public const FLEET_INVENTORY_ISSUE = 'fleet.inventory.issue';

    public const FLEET_INVENTORY_TRANSFER = 'fleet.inventory.transfer';

    public const FLEET_INVENTORY_ADJUST = 'fleet.inventory.adjust';

    public const FLEET_EXPENSE_VIEW = 'fleet.expense.view';

    public const FLEET_FINANCIAL_APPROVE = 'fleet.financial.approve';

    public const FLEET_REPORT_VIEW = 'fleet.report.view';

    public const FLEET_REPORT_EXPORT = 'fleet.report.export';

    // Customer Platform Support
    public const SUPPORT_VIEW = 'support.view';

    public const SUPPORT_CREATE = 'support.create';

    public const SUPPORT_REPLY = 'support.reply';

    public const WHATSAPP_SEND = 'communications.whatsapp.send';

    public const WHATSAPP_HISTORY = 'communications.whatsapp.history';

    // Internal Team Functional Permissions
    public const INTERNAL_SUPPORT_VIEW = 'internal.support.view';

    public const INTERNAL_SUPPORT_REPLY = 'internal.support.reply';

    public const INTERNAL_SUPPORT_ASSIGN = 'internal.support.assign';

    public const INTERNAL_SUPPORT_MANAGE = 'internal.support.manage';

    public const INTERNAL_SUPPORT_CONFIGURE = 'internal.support.configure';

    public const INTERNAL_SUPPORT_REPORTS = 'internal.support.reports';

    public const INTERNAL_CRM_VIEW = 'internal.crm.view';

    public const INTERNAL_CRM_CREATE = 'internal.crm.create';

    public const INTERNAL_CRM_EDIT = 'internal.crm.edit';

    public const INTERNAL_CRM_MANAGE = 'internal.crm.manage';

    public const INTERNAL_CRM_CONFIGURE = 'internal.crm.configure';

    public const INTERNAL_USERS_VIEW = 'internal.users.view';

    public const INTERNAL_USERS_CREATE = 'internal.users.create';

    public const INTERNAL_USERS_EDIT = 'internal.users.edit';

    public const INTERNAL_USERS_MANAGE = 'internal.users.manage';

    public const INTERNAL_ONBOARDING_VIEW = 'internal.onboarding.view';

    public const INTERNAL_ONBOARDING_MANAGE = 'internal.onboarding.manage';

    public const INTERNAL_MASTERS_VIEW = 'internal.masters.view';

    public const INTERNAL_MASTERS_CREATE = 'internal.masters.create';

    public const INTERNAL_MASTERS_EDIT = 'internal.masters.edit';

    public const INTERNAL_MASTERS_MANAGE = 'internal.masters.manage';

    public const INTERNAL_GST_VIEW = 'internal.gst.view';

    public const INTERNAL_GST_CREATE = 'internal.gst.create';

    public const INTERNAL_GST_EDIT = 'internal.gst.edit';

    public const INTERNAL_GST_MANAGE = 'internal.gst.manage';

    public const INTERNAL_TDS_VIEW = 'internal.tds.view';

    public const INTERNAL_TDS_CREATE = 'internal.tds.create';

    public const INTERNAL_TDS_EDIT = 'internal.tds.edit';

    public const INTERNAL_TDS_MANAGE = 'internal.tds.manage';

    public const INTERNAL_SUBSCRIPTION_BILLING_VIEW = 'internal.subscription_billing.view';

    public const INTERNAL_SUBSCRIPTION_BILLING_MANAGE = 'internal.subscription_billing.manage';

    public const INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_VIEW = 'internal.subscription_direct_payment.view';

    public const INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_RECORD = 'internal.subscription_direct_payment.record';

    public const INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_VERIFY = 'internal.subscription_direct_payment.verify';

    public const INTERNAL_SUBSCRIPTION_PROMOS_VIEW = 'internal.subscription_promos.view';

    public const INTERNAL_SUBSCRIPTION_PROMOS_MANAGE = 'internal.subscription_promos.manage';

    public const INTERNAL_SETTINGS_VIEW = 'internal.settings.view';

    public const INTERNAL_SETTINGS_MANAGE = 'internal.settings.manage';

    public const INTERNAL_AUDIT_VIEW = 'internal.audit.view';

    public const INTERNAL_AUDIT_EXPORT = 'internal.audit.export';

    public const INTERNAL_WHATSAPP_MANAGE = 'internal.whatsapp.manage';

    public const INTERNAL_WHATSAPP_HISTORY = 'internal.whatsapp.history';

    public const INTERNAL_WHATSAPP_USAGE = 'internal.whatsapp.usage';

    public const INTERNAL_ULIP_VIEW = 'internal.ulip.view';

    public const INTERNAL_ULIP_MCA_SEARCH = 'internal.ulip.mca.search';

    public const INTERNAL_ULIP_MCA_EXECUTE = 'internal.ulip.mca.execute';

    public const INTERNAL_ULIP_MANAGE = 'internal.ulip.manage';

    public const INTERNAL_ULIP_LOGS = 'internal.ulip.logs';

    /**
     * All Customer-domain permission codes (never includes Internal permissions).
     *
     * @return list<string>
     */
    public static function customerAllCodes(): array
    {
        return array_values(array_unique(array_merge(
            self::customerPlatformCatalogue(),
            self::customerMastersAndReportsCatalogue(),
            self::customerPhase4Catalogue(),
            self::customerPhase5Catalogue(),
            self::customerPhase6Catalogue(),
            self::customerPartloadCatalogue(),
            self::customerAccountingCatalogue(),
            self::customerPhase10FleetCatalogue(),
            self::customerSupportCatalogue(),
            self::customerWhatsAppCatalogue(),
        )));
    }

    /**
     * @return list<string>
     */
    public static function customerPlatformCatalogue(): array
    {
        return [
            self::PLATFORM_VIEW,
            self::PLATFORM_CREATE,
            self::PLATFORM_EDIT,
            self::PLATFORM_DELETE,
            self::PLATFORM_CANCEL,
            self::PLATFORM_PRINT,
            self::PLATFORM_EXPORT,
            self::PLATFORM_MANAGE_SETTINGS,
            self::PLATFORM_VIEW_FREIGHT,
        ];
    }

    /**
     * @return list<string>
     */
    public static function customerMastersAndReportsCatalogue(): array
    {
        return [
            self::MASTERS_VIEW,
            self::MASTERS_CREATE,
            self::MASTERS_EDIT,
            self::MASTERS_MANAGE,
            self::MASTERS_FASTAG_LOOKUP,
            self::REPORTS_VIEW,
            self::REPORTS_EXPORT,
        ];
    }

    /**
     * @return list<string>
     */
    public static function customerPhase4Catalogue(): array
    {
        return [
            self::ENQUIRY_VIEW,
            self::ENQUIRY_CREATE,
            self::ENQUIRY_EDIT,
            self::ENQUIRY_ASSIGN,
            self::ENQUIRY_CONVERT,
            self::ENQUIRY_DELETE,
            self::QUOTATION_VIEW,
            self::QUOTATION_CREATE,
            self::QUOTATION_EDIT,
            self::QUOTATION_SELECT,
            self::QUOTATION_BROADCAST,
            self::LR_VIEW,
            self::LR_CREATE,
            self::LR_EDIT,
            self::LR_CANCEL,
            self::LR_DELETE,
            self::LR_NUMBER_ADJUST,
        ];
    }

    /**
     * @return list<string>
     */
    public static function customerPhase5Catalogue(): array
    {
        return [
            self::TRIP_VIEW,
            self::TRIP_CREATE,
            self::TRIP_EDIT,
            self::TRIP_DISPATCH,
            self::TRIP_COMPLETE,
            self::TRIP_CANCEL,
            self::TRIP_DELETE,
            self::TRIP_TOLL_FETCH,
            self::TRIP_TOLL_RATES,
            self::GENERAL_EXPENSE_VIEW,
            self::GENERAL_EXPENSE_CREATE,
            self::GENERAL_EXPENSE_EDIT,
            self::GENERAL_EXPENSE_DELETE,
            self::INVOICE_VIEW,
            self::INVOICE_CREATE,
            self::INVOICE_EDIT,
            self::INVOICE_CANCEL,
            self::INVOICE_DELETE,
            self::INVOICE_PRINT,
            self::PAYMENT_VIEW,
            self::PAYMENT_CREATE,
        ];
    }

    /**
     * @return list<string>
     */
    public static function customerPhase6Catalogue(): array
    {
        return [
            self::BROKER_LORRY_HIRE_VIEW,
            self::BROKER_LORRY_HIRE_CREATE,
            self::BROKER_LORRY_HIRE_EDIT,
            self::BROKER_LORRY_HIRE_CANCEL,
            self::BROKER_VOUCHER_VIEW,
            self::BROKER_VOUCHER_CREATE,
            self::BROKER_VOUCHER_EDIT,
            self::BROKER_VOUCHER_STATUS,
            self::BROKER_VOUCHER_BULK,
            self::BROKER_DELIVERY_VIEW,
            self::BROKER_DELIVERY_MANAGE,
            self::BROKER_ADJUSTMENT_VIEW,
            self::BROKER_ADJUSTMENT_CREATE,
            self::BROKER_INVOICE_VIEW,
            self::BROKER_INVOICE_CREATE,
            self::BROKER_INVOICE_EDIT,
            self::BROKER_INVOICE_CANCEL,
            self::BROKER_INVOICE_PRINT,
            self::BROKER_LINKED_BILTY_VIEW,
            self::BROKER_LINKED_BILTY_CREATE,
            self::BROKER_LINKED_BILTY_PAY,
            self::BROKER_BOOK_BALANCE_VIEW,
            self::BROKER_BOOK_BALANCE_MANAGE,
        ];
    }

    /**
     * @return list<string>
     */
    public static function customerPartloadCatalogue(): array
    {
        return [
            self::PARTLOAD_CHALLAN_VIEW,
            self::PARTLOAD_CHALLAN_CREATE,
            self::PARTLOAD_CHALLAN_DISPATCH,
            self::PARTLOAD_CHALLAN_CANCEL,
            self::PARTLOAD_INWARD_VIEW,
            self::PARTLOAD_INWARD_CREATE,
            self::PARTLOAD_DR_VIEW,
            self::PARTLOAD_DR_CREATE,
            self::PARTLOAD_DR_EDIT,
            self::PARTLOAD_DR_DELETE,
        ];
    }

    /**
     * @return list<string>
     */
    public static function customerAccountingCatalogue(): array
    {
        return [
            self::BRANCH_ACCOUNTING_VIEW,
            self::BRANCH_ACCOUNTING_VOUCHER_CREATE,
            self::BRANCH_ACCOUNTING_REPORT_VIEW,
            self::BRANCH_ACCOUNTING_APPROVE,
            self::BRANCH_ACCOUNTING_REVERSE,
            self::BRANCH_ACCOUNTING_MASTER_MANAGE,
            self::BRANCH_ACCOUNTING_VIEW_FINANCIAL,
            self::BRANCH_ACCOUNTING_TALLY_EXPORT,
        ];
    }

    /**
     * @return list<string>
     */
    public static function customerPhase10FleetCatalogue(): array
    {
        return [
            self::FLEET_DOCUMENT_VIEW,
            self::FLEET_DOCUMENT_MANAGE,
            self::FLEET_TYRE_VIEW,
            self::FLEET_TYRE_MANAGE,
            self::FLEET_BATTERY_VIEW,
            self::FLEET_BATTERY_MANAGE,
            self::FLEET_MAINTENANCE_VIEW,
            self::FLEET_MAINTENANCE_SCHEDULE,
            self::FLEET_MAINTENANCE_COMPLETE,
            self::FLEET_JOB_CARD_CREATE,
            self::FLEET_JOB_CARD_MANAGE,
            self::FLEET_SPARE_PART_MANAGE,
            self::FLEET_STORE_MANAGE,
            self::FLEET_INVENTORY_VIEW,
            self::FLEET_INVENTORY_PURCHASE,
            self::FLEET_INVENTORY_ISSUE,
            self::FLEET_INVENTORY_TRANSFER,
            self::FLEET_INVENTORY_ADJUST,
            self::FLEET_EXPENSE_VIEW,
            self::FLEET_FINANCIAL_APPROVE,
            self::FLEET_REPORT_VIEW,
            self::FLEET_REPORT_EXPORT,
        ];
    }

    /**
     * @return list<string>
     */
    public static function customerSupportCatalogue(): array
    {
        return [
            self::SUPPORT_VIEW,
            self::SUPPORT_CREATE,
            self::SUPPORT_REPLY,
        ];
    }

    /**
     * @return list<string>
     */
    public static function customerWhatsAppCatalogue(): array
    {
        return [
            self::WHATSAPP_SEND,
            self::WHATSAPP_HISTORY,
        ];
    }

    /**
     * @return list<string>
     */
    public static function internalTeamCatalogue(): array
    {
        return [
            self::INTERNAL_SUPPORT_VIEW,
            self::INTERNAL_SUPPORT_REPLY,
            self::INTERNAL_SUPPORT_ASSIGN,
            self::INTERNAL_SUPPORT_MANAGE,
            self::INTERNAL_SUPPORT_CONFIGURE,
            self::INTERNAL_SUPPORT_REPORTS,
            self::INTERNAL_CRM_VIEW,
            self::INTERNAL_CRM_CREATE,
            self::INTERNAL_CRM_EDIT,
            self::INTERNAL_CRM_MANAGE,
            self::INTERNAL_CRM_CONFIGURE,
            self::INTERNAL_USERS_VIEW,
            self::INTERNAL_USERS_CREATE,
            self::INTERNAL_USERS_EDIT,
            self::INTERNAL_USERS_MANAGE,
            self::INTERNAL_ONBOARDING_VIEW,
            self::INTERNAL_ONBOARDING_MANAGE,
            self::INTERNAL_MASTERS_VIEW,
            self::INTERNAL_MASTERS_CREATE,
            self::INTERNAL_MASTERS_EDIT,
            self::INTERNAL_MASTERS_MANAGE,
            self::INTERNAL_GST_VIEW,
            self::INTERNAL_GST_CREATE,
            self::INTERNAL_GST_EDIT,
            self::INTERNAL_GST_MANAGE,
            self::INTERNAL_TDS_VIEW,
            self::INTERNAL_TDS_CREATE,
            self::INTERNAL_TDS_EDIT,
            self::INTERNAL_TDS_MANAGE,
            self::INTERNAL_SUBSCRIPTION_BILLING_VIEW,
            self::INTERNAL_SUBSCRIPTION_BILLING_MANAGE,
            self::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_VIEW,
            self::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_RECORD,
            self::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_VERIFY,
            self::INTERNAL_SUBSCRIPTION_PROMOS_VIEW,
            self::INTERNAL_SUBSCRIPTION_PROMOS_MANAGE,
            self::INTERNAL_SETTINGS_VIEW,
            self::INTERNAL_SETTINGS_MANAGE,
            self::INTERNAL_AUDIT_VIEW,
            self::INTERNAL_AUDIT_EXPORT,
            self::INTERNAL_ULIP_VIEW,
            self::INTERNAL_ULIP_MCA_SEARCH,
            self::INTERNAL_ULIP_MCA_EXECUTE,
            self::INTERNAL_ULIP_MANAGE,
            self::INTERNAL_ULIP_LOGS,
            self::INTERNAL_WHATSAPP_MANAGE,
            self::INTERNAL_WHATSAPP_HISTORY,
            self::INTERNAL_WHATSAPP_USAGE,
        ];
    }
}
