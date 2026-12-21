<?php

namespace Database\Seeders;

use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Models\Permission;
use App\Models\RolePermission;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Idempotent Permission Master seed (P2-WS-3).
 *
 * Customer default matrix follows PRD §6. Delete is never assigned by default.
 * Internal ordinary roles are seeded without permissions (configurable by Super Admin).
 * Internal CRM dashboard permission codes remain unresolved until those modules are authorized.
 */
class RbacSeeder extends Seeder
{
    public function run(): void
    {
        $permissionDefinitions = $this->allPermissionDefinitions();
        $roleDefinitions = $this->allRoleDefinitions();
        $customerMatrix = $this->customerDefaultMatrix();
        $internalSupportMatrix = $this->internalSupportDefaultMatrix();

        $runSync = function () use ($permissionDefinitions, $roleDefinitions, $customerMatrix, $internalSupportMatrix): void {
            if ($this->alreadyMatchesBaseline($permissionDefinitions, $roleDefinitions, $customerMatrix, $internalSupportMatrix)) {
                return;
            }

            $permissions = $this->syncPermissions($permissionDefinitions);
            $roles = $this->syncRoles($roleDefinitions);
            $this->syncCustomerDefaultMatrix($roles, $permissions, $customerMatrix);
            $this->syncInternalDefaultMatrix($roles, $permissions, $internalSupportMatrix);
        };

        if (DB::transactionLevel() > 0) {
            $runSync();

            return;
        }

        DB::transaction($runSync);
    }

    /**
     * @param  list<array{domain: PermissionDomain, module: string, submodule: ?string, name: string, code: string, description: string}>  $permissionDefinitions
     * @param  list<array{domain: PermissionDomain, name: string, slug: string, is_default: bool, is_system: bool, description: string}>  $roleDefinitions
     * @param  array<string, list<string>>  $customerMatrix
     * @param  array<string, list<string>>  $internalMatrix
     */
    private function alreadyMatchesBaseline(
        array $permissionDefinitions,
        array $roleDefinitions,
        array $customerMatrix,
        array $internalMatrix,
    ): bool {
        $expectedMatrixCount = 0;
        foreach ([$customerMatrix, $internalMatrix] as $matrix) {
            foreach ($matrix as $codes) {
                $expectedMatrixCount += count($codes);
            }
        }

        $counts = DB::selectOne(
            'SELECT
                (SELECT COUNT(*) FROM permissions WHERE deleted_at IS NULL) AS p_count,
                (SELECT COUNT(*) FROM roles WHERE deleted_at IS NULL) AS r_count,
                (SELECT COUNT(*) FROM role_permissions WHERE deactivated_at IS NULL AND deleted_at IS NULL) AS rp_count'
        );

        return $counts !== null
            && (int) $counts->p_count === count($permissionDefinitions)
            && (int) $counts->r_count === count($roleDefinitions)
            && (int) $counts->rp_count === $expectedMatrixCount;
    }

    /**
     * @return array<string, list<string>>
     */
    private function customerDefaultMatrix(): array
    {
        return [
            'customer.admin' => [
                PermissionCodes::PLATFORM_VIEW,
                PermissionCodes::PLATFORM_CREATE,
                PermissionCodes::PLATFORM_EDIT,
                PermissionCodes::PLATFORM_CANCEL,
                PermissionCodes::PLATFORM_PRINT,
                PermissionCodes::PLATFORM_EXPORT,
                PermissionCodes::PLATFORM_MANAGE_SETTINGS,
                PermissionCodes::PLATFORM_VIEW_FREIGHT,
                PermissionCodes::SUPPORT_VIEW,
                PermissionCodes::SUPPORT_CREATE,
                PermissionCodes::SUPPORT_REPLY,
                // Delete intentionally omitted — explicit only.
            ],
            'customer.operator' => [
                PermissionCodes::PLATFORM_VIEW,
                PermissionCodes::PLATFORM_CREATE,
                PermissionCodes::PLATFORM_PRINT,
                PermissionCodes::PLATFORM_VIEW_FREIGHT,
                PermissionCodes::SUPPORT_VIEW,
                PermissionCodes::SUPPORT_CREATE,
                PermissionCodes::SUPPORT_REPLY,
            ],
            'customer.viewer' => [
                PermissionCodes::PLATFORM_VIEW,
                PermissionCodes::PLATFORM_PRINT,
                PermissionCodes::PLATFORM_VIEW_FREIGHT,
                PermissionCodes::SUPPORT_VIEW,
            ],
            'customer.operator_no_freight' => [
                PermissionCodes::PLATFORM_VIEW,
                PermissionCodes::PLATFORM_CREATE,
                PermissionCodes::PLATFORM_PRINT,
                PermissionCodes::SUPPORT_VIEW,
                PermissionCodes::SUPPORT_CREATE,
                PermissionCodes::SUPPORT_REPLY,
            ],
            'customer.viewer_no_freight' => [
                PermissionCodes::PLATFORM_VIEW,
                PermissionCodes::PLATFORM_PRINT,
                PermissionCodes::SUPPORT_VIEW,
            ],
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    private function internalSupportDefaultMatrix(): array
    {
        return [
            'internal.support_executive' => [
                PermissionCodes::INTERNAL_SUPPORT_VIEW,
                PermissionCodes::INTERNAL_SUPPORT_REPLY,
            ],
            'internal.support_manager' => [
                PermissionCodes::INTERNAL_SUPPORT_VIEW,
                PermissionCodes::INTERNAL_SUPPORT_REPLY,
                PermissionCodes::INTERNAL_SUPPORT_ASSIGN,
                PermissionCodes::INTERNAL_SUPPORT_MANAGE,
                PermissionCodes::INTERNAL_SUPPORT_REPORTS,
            ],
            'internal.support_admin' => [
                PermissionCodes::INTERNAL_SUPPORT_VIEW,
                PermissionCodes::INTERNAL_SUPPORT_REPLY,
                PermissionCodes::INTERNAL_SUPPORT_ASSIGN,
                PermissionCodes::INTERNAL_SUPPORT_MANAGE,
                PermissionCodes::INTERNAL_SUPPORT_CONFIGURE,
                PermissionCodes::INTERNAL_SUPPORT_REPORTS,
            ],
        ];
    }

    /**
     * @return list<array{domain: PermissionDomain, module: string, submodule: ?string, name: string, code: string, description: string}>
     */
    private function allPermissionDefinitions(): array
    {
        $definitions = [];

        $addGroup = static function (PermissionDomain $domain, array $rows) use (&$definitions): void {
            foreach ($rows as [$code, $module, $submodule, $name, $description]) {
                $definitions[] = [
                    'domain' => $domain,
                    'module' => $module,
                    'submodule' => $submodule,
                    'name' => $name,
                    'code' => $code,
                    'description' => $description,
                ];
            }
        };

        $addGroup(PermissionDomain::Customer, [
            [PermissionCodes::PLATFORM_VIEW, 'platform', 'operations', 'View', 'View operational records'],
            [PermissionCodes::PLATFORM_CREATE, 'platform', 'operations', 'Create', 'Create operational records'],
            [PermissionCodes::PLATFORM_EDIT, 'platform', 'operations', 'Edit', 'Edit operational records'],
            [PermissionCodes::PLATFORM_DELETE, 'platform', 'operations', 'Delete', 'Soft-delete operational records (explicit only)'],
            [PermissionCodes::PLATFORM_CANCEL, 'platform', 'operations', 'Cancel', 'Cancel operational records (subject to business restrictions)'],
            [PermissionCodes::PLATFORM_PRINT, 'platform', 'operations', 'Print', 'Print operational documents'],
            [PermissionCodes::PLATFORM_EXPORT, 'platform', 'operations', 'Export', 'Export operational data'],
            [PermissionCodes::PLATFORM_MANAGE_SETTINGS, 'platform', 'operations', 'Manage operational settings', 'Manage branch operational settings'],
            [PermissionCodes::PLATFORM_VIEW_FREIGHT, 'platform', 'operations', 'View freight', 'View freight amounts'],
            [PermissionCodes::MASTERS_VIEW, 'masters', 'general', 'View Masters', 'View Party, Vehicle, Bank/Cash, Station and Goods masters'],
            [PermissionCodes::MASTERS_CREATE, 'masters', 'general', 'Create Masters', 'Create operational master records'],
            [PermissionCodes::MASTERS_EDIT, 'masters', 'general', 'Edit Masters', 'Edit operational master records'],
            [PermissionCodes::MASTERS_MANAGE, 'masters', 'general', 'Manage Masters', 'Deactivate/manage operational master configurations'],
            [PermissionCodes::REPORTS_VIEW, 'reports', 'general', 'View Operational Reports', 'View branch operational and outstanding reports'],
            [PermissionCodes::REPORTS_EXPORT, 'reports', 'general', 'Export Operational Reports', 'Export branch operational and outstanding reports'],
            [PermissionCodes::ENQUIRY_VIEW, 'enquiry', null, 'View enquiries', 'View company/branch enquiries'],
            [PermissionCodes::ENQUIRY_CREATE, 'enquiry', null, 'Create enquiries', 'Create enquiries'],
            [PermissionCodes::ENQUIRY_EDIT, 'enquiry', null, 'Edit enquiries', 'Edit enquiries'],
            [PermissionCodes::ENQUIRY_ASSIGN, 'enquiry', null, 'Assign enquiries', 'Assign enquiries to branch/user'],
            [PermissionCodes::ENQUIRY_CONVERT, 'enquiry', null, 'Convert enquiries', 'Convert enquiries to Unified LR'],
            [PermissionCodes::ENQUIRY_DELETE, 'enquiry', null, 'Delete enquiries', 'Soft-delete enquiries (explicit only)'],
            [PermissionCodes::QUOTATION_VIEW, 'quotation', null, 'View quotations', 'View enquiry quotations'],
            [PermissionCodes::QUOTATION_CREATE, 'quotation', null, 'Create quotations', 'Create enquiry quotations'],
            [PermissionCodes::QUOTATION_EDIT, 'quotation', null, 'Edit quotations', 'Edit enquiry quotations'],
            [PermissionCodes::QUOTATION_SELECT, 'quotation', null, 'Select quotations', 'Select preferred quotation'],
            [PermissionCodes::QUOTATION_BROADCAST, 'quotation', null, 'Broadcast quotation requests', 'Enqueue quotation broadcast requests'],
            [PermissionCodes::LR_VIEW, 'lr', null, 'View LRs', 'View Unified Lorry Receipts'],
            [PermissionCodes::LR_CREATE, 'lr', null, 'Create LRs', 'Create Unified Lorry Receipts'],
            [PermissionCodes::LR_EDIT, 'lr', null, 'Edit LRs', 'Edit Unified Lorry Receipts'],
            [PermissionCodes::LR_CANCEL, 'lr', null, 'Cancel LRs', 'Cancel Unified Lorry Receipts'],
            [PermissionCodes::LR_DELETE, 'lr', null, 'Delete LRs', 'Soft-delete Unified Lorry Receipts (explicit only)'],
            [PermissionCodes::LR_NUMBER_ADJUST, 'lr', 'numbering', 'Adjust LR numbering', 'Adjust LR number sequences (restricted)'],
            [PermissionCodes::TRIP_VIEW, 'trip', null, 'View Trips', 'View OwnFleet Trips'],
            [PermissionCodes::TRIP_CREATE, 'trip', null, 'Create Trips', 'Create OwnFleet Trips from OwnFleet LRs'],
            [PermissionCodes::TRIP_EDIT, 'trip', null, 'Edit Trips', 'Edit OwnFleet Trip details and allocations'],
            [PermissionCodes::TRIP_DISPATCH, 'trip', null, 'Dispatch Trips', 'Dispatch OwnFleet Trips (Pending → In Progress)'],
            [PermissionCodes::TRIP_COMPLETE, 'trip', null, 'Complete Trips', 'Complete OwnFleet Trips'],
            [PermissionCodes::TRIP_CANCEL, 'trip', null, 'Cancel Trips', 'Cancel OwnFleet Trips (Owner/Admin business rule)'],
            [PermissionCodes::TRIP_DELETE, 'trip', null, 'Delete Trips', 'Soft-delete Pending OwnFleet Trips'],
            [PermissionCodes::GENERAL_EXPENSE_VIEW, 'general_expense', null, 'View General Expenses', 'View branch general business expenses'],
            [PermissionCodes::GENERAL_EXPENSE_CREATE, 'general_expense', null, 'Create General Expenses', 'Record general business expenses'],
            [PermissionCodes::GENERAL_EXPENSE_EDIT, 'general_expense', null, 'Edit General Expenses', 'Edit general business expenses'],
            [PermissionCodes::GENERAL_EXPENSE_DELETE, 'general_expense', null, 'Delete General Expenses', 'Soft-delete general business expenses'],
            [PermissionCodes::INVOICE_VIEW, 'invoice', null, 'View Invoices', 'View OwnFleet customer invoices'],
            [PermissionCodes::INVOICE_CREATE, 'invoice', null, 'Create Invoices', 'Create OwnFleet customer invoices'],
            [PermissionCodes::INVOICE_EDIT, 'invoice', null, 'Edit Invoices', 'Edit OwnFleet invoice additional charges'],
            [PermissionCodes::INVOICE_CANCEL, 'invoice', null, 'Cancel Invoices', 'Cancel unpaid OwnFleet invoices'],
            [PermissionCodes::INVOICE_DELETE, 'invoice', null, 'Delete Invoices', 'Soft-delete latest unpaid OwnFleet invoices'],
            [PermissionCodes::INVOICE_PRINT, 'invoice', null, 'Print Invoices', 'Print sample OwnFleet invoices'],
            [PermissionCodes::PAYMENT_VIEW, 'payment', null, 'View Payments', 'View OwnFleet invoice payments'],
            [PermissionCodes::PAYMENT_CREATE, 'payment', null, 'Record Payments', 'Record OwnFleet invoice payments'],
            [PermissionCodes::BROKER_LORRY_HIRE_VIEW, 'broker', 'lorry_hire', 'View Lorry Hires', 'View Broker Lorry Hires'],
            [PermissionCodes::BROKER_LORRY_HIRE_CREATE, 'broker', 'lorry_hire', 'Create Lorry Hires', 'Create Lorry Hires from Broker LRs'],
            [PermissionCodes::BROKER_LORRY_HIRE_EDIT, 'broker', 'lorry_hire', 'Edit Lorry Hires', 'Edit Broker Lorry Hires'],
            [PermissionCodes::BROKER_LORRY_HIRE_CANCEL, 'broker', 'lorry_hire', 'Cancel Lorry Hires', 'Cancel Broker Lorry Hires'],
            [PermissionCodes::BROKER_VOUCHER_VIEW, 'broker', 'voucher', 'View Vouchers', 'View transporter vouchers'],
            [PermissionCodes::BROKER_VOUCHER_CREATE, 'broker', 'voucher', 'Create Vouchers', 'Create transporter vouchers'],
            [PermissionCodes::BROKER_VOUCHER_EDIT, 'broker', 'voucher', 'Edit Vouchers', 'Edit transporter vouchers'],
            [PermissionCodes::BROKER_VOUCHER_STATUS, 'broker', 'voucher', 'Update Voucher Status', 'Mark transporter voucher status'],
            [PermissionCodes::BROKER_VOUCHER_BULK, 'broker', 'voucher', 'Bulk Voucher Actions', 'Bulk transporter voucher operations'],
            [PermissionCodes::BROKER_DELIVERY_VIEW, 'broker', 'delivery', 'View Deliveries', 'View Broker delivery memos/POD'],
            [PermissionCodes::BROKER_DELIVERY_MANAGE, 'broker', 'delivery', 'Manage Deliveries', 'Manage Broker delivery memos/POD'],
            [PermissionCodes::BROKER_ADJUSTMENT_VIEW, 'broker', 'adjustment', 'View Adjustments', 'View post-delivery Broker adjustments'],
            [PermissionCodes::BROKER_ADJUSTMENT_CREATE, 'broker', 'adjustment', 'Create Adjustments', 'Create post-delivery Broker adjustments'],
            [PermissionCodes::BROKER_INVOICE_VIEW, 'broker', 'invoice', 'View Broker Invoices', 'View Broker customer invoices'],
            [PermissionCodes::BROKER_INVOICE_CREATE, 'broker', 'invoice', 'Create Broker Invoices', 'Create Broker customer invoices'],
            [PermissionCodes::BROKER_INVOICE_EDIT, 'broker', 'invoice', 'Edit Broker Invoices', 'Edit unpaid Broker customer invoices'],
            [PermissionCodes::BROKER_INVOICE_CANCEL, 'broker', 'invoice', 'Cancel Broker Invoices', 'Cancel Broker customer invoices'],
            [PermissionCodes::BROKER_INVOICE_PRINT, 'broker', 'invoice', 'Print Broker Invoices', 'Print Broker customer invoices'],
            [PermissionCodes::BROKER_LINKED_BILTY_VIEW, 'broker', 'linked_bilty', 'View Linked Bilties', 'View linked bilty groups'],
            [PermissionCodes::BROKER_LINKED_BILTY_CREATE, 'broker', 'linked_bilty', 'Create Linked Bilties', 'Create linked bilty groups'],
            [PermissionCodes::BROKER_LINKED_BILTY_PAY, 'broker', 'linked_bilty', 'Pay Linked Bilties', 'Record linked bilty payments'],
            [PermissionCodes::BROKER_BOOK_BALANCE_VIEW, 'broker', 'book_balance', 'View Book Balance', 'View transporter book balance'],
            [PermissionCodes::BROKER_BOOK_BALANCE_MANAGE, 'broker', 'book_balance', 'Manage Book Balance', 'Record transporter advances, recoveries, adjustments and opening balance'],
            [PermissionCodes::PARTLOAD_CHALLAN_VIEW, 'partload', 'challan', 'View Challans', 'View Partload Challans'],
            [PermissionCodes::PARTLOAD_CHALLAN_CREATE, 'partload', 'challan', 'Create Challans', 'Create Partload Challans'],
            [PermissionCodes::PARTLOAD_CHALLAN_DISPATCH, 'partload', 'challan', 'Dispatch Challans', 'Dispatch Partload Challans'],
            [PermissionCodes::PARTLOAD_CHALLAN_CANCEL, 'partload', 'challan', 'Cancel Challans', 'Cancel Partload Challans'],
            [PermissionCodes::PARTLOAD_INWARD_VIEW, 'partload', 'inward', 'View Inward Registers', 'View Partload Inward Registers'],
            [PermissionCodes::PARTLOAD_INWARD_CREATE, 'partload', 'inward', 'Create Inward Registers', 'Create Partload Inward Registers'],
            [PermissionCodes::PARTLOAD_DR_VIEW, 'partload', 'delivery_receipt', 'View Delivery Receipts', 'View Partload Delivery Receipts'],
            [PermissionCodes::PARTLOAD_DR_CREATE, 'partload', 'delivery_receipt', 'Create Delivery Receipts', 'Create Partload Delivery Receipts'],
            [PermissionCodes::PARTLOAD_DR_EDIT, 'partload', 'delivery_receipt', 'Edit Delivery Receipts', 'Edit Partload Delivery Receipts'],
            [PermissionCodes::PARTLOAD_DR_DELETE, 'partload', 'delivery_receipt', 'Delete Delivery Receipts', 'Soft-delete Partload Delivery Receipts'],
            [PermissionCodes::BRANCH_ACCOUNTING_VIEW, 'accounting', 'workspace', 'View Accounting', 'View branch accounting workspace'],
            [PermissionCodes::BRANCH_ACCOUNTING_VOUCHER_CREATE, 'accounting', 'voucher', 'Create Accounting Vouchers', 'Create manual accounting vouchers'],
            [PermissionCodes::BRANCH_ACCOUNTING_REPORT_VIEW, 'accounting', 'report', 'View Accounting Reports', 'View Day Book, Ledger, Trial Balance and accounting registers'],
            [PermissionCodes::BRANCH_ACCOUNTING_APPROVE, 'accounting', 'voucher', 'Approve Accounting Entries', 'Approve opening balances and accounting reconciliations'],
            [PermissionCodes::BRANCH_ACCOUNTING_REVERSE, 'accounting', 'voucher', 'Reverse Accounting Vouchers', 'Reverse posted accounting vouchers via controlled entries'],
            [PermissionCodes::BRANCH_ACCOUNTING_MASTER_MANAGE, 'accounting', 'masters', 'Manage Accounting Ledgers & Groups', 'Create and manage account groups and ledgers'],
            [PermissionCodes::BRANCH_ACCOUNTING_VIEW_FINANCIAL, 'accounting', 'financial', 'View Financial Statements', 'View sensitive financial statements and profit/loss'],
            [PermissionCodes::BRANCH_ACCOUNTING_TALLY_EXPORT, 'accounting', 'export', 'Export for Tally', 'Export accounting masters and vouchers to TallyPrime-compatible Excel'],
            [PermissionCodes::FLEET_DOCUMENT_VIEW, 'fleet_assets', 'documents', 'View Vehicle Documents', 'View vehicle compliance documents and history'],
            [PermissionCodes::FLEET_DOCUMENT_MANAGE, 'fleet_assets', 'documents', 'Manage Vehicle Documents', 'Register, renew and configure vehicle documents'],
            [PermissionCodes::FLEET_TYRE_VIEW, 'fleet_assets', 'tyres', 'View Tyres', 'View tyres, positions and fitment history'],
            [PermissionCodes::FLEET_TYRE_MANAGE, 'fleet_assets', 'tyres', 'Manage Tyres', 'Install, rotate, remove, replace, retread and dispose tyres'],
            [PermissionCodes::FLEET_BATTERY_VIEW, 'fleet_assets', 'batteries', 'View Batteries', 'View batteries, inspections and warranty history'],
            [PermissionCodes::FLEET_BATTERY_MANAGE, 'fleet_assets', 'batteries', 'Manage Batteries', 'Install, inspect, replace, repair and dispose batteries'],
            [PermissionCodes::FLEET_MAINTENANCE_VIEW, 'fleet_assets', 'maintenance', 'View Maintenance', 'View vehicle maintenance, breakdowns and schedules'],
            [PermissionCodes::FLEET_MAINTENANCE_SCHEDULE, 'fleet_assets', 'maintenance', 'Schedule Maintenance', 'Configure and update vehicle service schedules'],
            [PermissionCodes::FLEET_MAINTENANCE_COMPLETE, 'fleet_assets', 'maintenance', 'Complete Maintenance', 'Record and complete quick or preventive maintenance'],
            [PermissionCodes::FLEET_JOB_CARD_CREATE, 'fleet_assets', 'job_cards', 'Create Job Cards', 'Create workshop job cards and breakdown conversions'],
            [PermissionCodes::FLEET_JOB_CARD_MANAGE, 'fleet_assets', 'job_cards', 'Manage Job Cards', 'Update tasks, labour, workshops and complete/cancel job cards'],
            [PermissionCodes::FLEET_SPARE_PART_MANAGE, 'fleet_assets', 'inventory', 'Manage Spare Parts', 'Manage spare part masters and vehicle compatibility'],
            [PermissionCodes::FLEET_STORE_MANAGE, 'fleet_assets', 'inventory', 'Manage Stores', 'Create and manage authorized branch/company stores'],
            [PermissionCodes::FLEET_INVENTORY_VIEW, 'fleet_assets', 'inventory', 'View Inventory', 'View stock register, stock movements and reorder alerts'],
            [PermissionCodes::FLEET_INVENTORY_PURCHASE, 'fleet_assets', 'inventory', 'Purchase Inventory', 'Record spare part/tyre/battery purchases and purchase returns'],
            [PermissionCodes::FLEET_INVENTORY_ISSUE, 'fleet_assets', 'inventory', 'Issue Inventory', 'Issue spare parts to job cards or maintenance and return unused parts'],
            [PermissionCodes::FLEET_INVENTORY_TRANSFER, 'fleet_assets', 'inventory', 'Transfer Inventory', 'Dispatch and receive store-to-store inventory transfers'],
            [PermissionCodes::FLEET_INVENTORY_ADJUST, 'fleet_assets', 'inventory', 'Adjust Stock', 'Perform physical stock counts and post stock adjustments'],
            [PermissionCodes::FLEET_EXPENSE_VIEW, 'fleet_assets', 'expenses', 'View Fleet Expenses', 'View fleet maintenance, inventory valuation and asset costs'],
            [PermissionCodes::FLEET_FINANCIAL_APPROVE, 'fleet_assets', 'expenses', 'Approve Fleet Financial Transactions', 'Approve fleet expenses, vendor settlements and blocking exceptions'],
            [PermissionCodes::FLEET_REPORT_VIEW, 'fleet_assets', 'reports', 'View Fleet Reports', 'View vehicle document, tyre, battery, maintenance, inventory and cost reports'],
            [PermissionCodes::FLEET_REPORT_EXPORT, 'fleet_assets', 'reports', 'Export Fleet Reports', 'Export fleet asset, maintenance, inventory and vehicle cost reports'],
            [PermissionCodes::SUPPORT_VIEW, 'support', 'tickets', 'View Support Tickets', 'View company/branch platform support tickets'],
            [PermissionCodes::SUPPORT_CREATE, 'support', 'tickets', 'Raise Support Tickets', 'Create platform support tickets'],
            [PermissionCodes::SUPPORT_REPLY, 'support', 'tickets', 'Reply to Support Tickets', 'Reply on platform support tickets'],
        ]);

        $addGroup(PermissionDomain::Internal, [
            [PermissionCodes::INTERNAL_SUPPORT_VIEW, 'support', 'tickets', 'View Platform Support', 'View all customer platform support tickets'],
            [PermissionCodes::INTERNAL_SUPPORT_REPLY, 'support', 'tickets', 'Reply on Platform Support', 'Reply on platform support tickets (customer-visible and internal notes)'],
            [PermissionCodes::INTERNAL_SUPPORT_ASSIGN, 'support', 'tickets', 'Assign Platform Support', 'Assign and reassign support tickets'],
            [PermissionCodes::INTERNAL_SUPPORT_MANAGE, 'support', 'tickets', 'Manage Platform Support', 'Resolve, close, reopen and escalate support tickets'],
            [PermissionCodes::INTERNAL_SUPPORT_CONFIGURE, 'support', 'configuration', 'Configure Platform Support', 'Manage support categories, SLA and configuration'],
            [PermissionCodes::INTERNAL_SUPPORT_REPORTS, 'support', 'reports', 'View Support Reports', 'View platform support operational reports'],
            [PermissionCodes::INTERNAL_CRM_VIEW, 'crm', 'leads', 'View CRM', 'View CRM dashboard, leads and support tickets'],
            [PermissionCodes::INTERNAL_CRM_CREATE, 'crm', 'leads', 'Create CRM Records', 'Create CRM leads and support tickets'],
            [PermissionCodes::INTERNAL_CRM_EDIT, 'crm', 'leads', 'Edit CRM Records', 'Edit CRM leads and support tickets'],
            [PermissionCodes::INTERNAL_CRM_MANAGE, 'crm', 'leads', 'Manage CRM', 'Assign, transition and manage CRM workflows'],
            [PermissionCodes::INTERNAL_USERS_VIEW, 'internal_users', 'users', 'View Internal Users', 'View internal staff register and role assignments'],
            [PermissionCodes::INTERNAL_USERS_CREATE, 'internal_users', 'users', 'Create Internal Users', 'Create new internal staff accounts'],
            [PermissionCodes::INTERNAL_USERS_EDIT, 'internal_users', 'users', 'Edit Internal Users', 'Modify internal staff details and role assignments'],
            [PermissionCodes::INTERNAL_USERS_MANAGE, 'internal_users', 'users', 'Manage Internal User Lifecycle', 'Deactivate or reactivate internal users (never last Super Admin)'],
            [PermissionCodes::INTERNAL_ONBOARDING_VIEW, 'customer_onboarding', 'companies', 'View Customer Onboarding', 'View customer companies and onboarding lifecycle'],
            [PermissionCodes::INTERNAL_ONBOARDING_MANAGE, 'customer_onboarding', 'companies', 'Manage Customer Onboarding', 'Activate/deactivate companies, ownership transfers and invitations'],
            [PermissionCodes::INTERNAL_MASTERS_VIEW, 'platform_masters', 'locations', 'View Platform Masters', 'View State and City platform masters'],
            [PermissionCodes::INTERNAL_MASTERS_CREATE, 'platform_masters', 'locations', 'Create Platform Masters', 'Create State and City platform masters'],
            [PermissionCodes::INTERNAL_MASTERS_EDIT, 'platform_masters', 'locations', 'Edit Platform Masters', 'Edit State and City platform masters'],
            [PermissionCodes::INTERNAL_MASTERS_MANAGE, 'platform_masters', 'locations', 'Manage Platform Masters', 'Toggle active status on State and City platform masters'],
            [PermissionCodes::INTERNAL_GST_VIEW, 'gst', 'rates', 'View GST Rates', 'View GST rate master'],
            [PermissionCodes::INTERNAL_GST_CREATE, 'gst', 'rates', 'Create GST Rates', 'Create GST rate entries'],
            [PermissionCodes::INTERNAL_GST_EDIT, 'gst', 'rates', 'Edit GST Rates', 'Edit GST rate entries'],
            [PermissionCodes::INTERNAL_GST_MANAGE, 'gst', 'rates', 'Manage GST Rates', 'Deactivate/manage GST rate entries'],
            [PermissionCodes::INTERNAL_TDS_VIEW, 'tds', 'rules', 'View TDS Rules', 'View TDS rule master'],
            [PermissionCodes::INTERNAL_TDS_CREATE, 'tds', 'rules', 'Create TDS Rules', 'Create TDS rule entries'],
            [PermissionCodes::INTERNAL_TDS_EDIT, 'tds', 'rules', 'Edit TDS Rules', 'Edit TDS rule entries'],
            [PermissionCodes::INTERNAL_TDS_MANAGE, 'tds', 'rules', 'Manage TDS Rules', 'Deactivate/manage TDS rule entries'],
            [PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_VIEW, 'subscription_billing', 'billing', 'View Subscription Billing', 'View platform billing profile and subscription invoices'],
            [PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE, 'subscription_billing', 'billing', 'Manage Subscription Billing', 'Configure platform billing profile, approve numbers and issue credit notes'],
            [PermissionCodes::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_VIEW, 'subscription_billing', 'direct_payments', 'View Direct Subscription Payments', 'View offline bank-transfer subscription payment receipts'],
            [PermissionCodes::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_RECORD, 'subscription_billing', 'direct_payments', 'Record Direct Subscription Payments', 'Record payments received in TruckBill bank accounts'],
            [PermissionCodes::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_VERIFY, 'subscription_billing', 'direct_payments', 'Verify Direct Subscription Payments', 'Verify received funds and activate purchased subscriptions'],
            [PermissionCodes::INTERNAL_SUBSCRIPTION_PROMOS_VIEW, 'subscription_billing', 'promo_codes', 'View Subscription Promo Codes', 'View promotional discount codes'],
            [PermissionCodes::INTERNAL_SUBSCRIPTION_PROMOS_MANAGE, 'subscription_billing', 'promo_codes', 'Manage Subscription Promo Codes', 'Create, edit and soft-delete promotional discount codes'],
            [PermissionCodes::INTERNAL_SETTINGS_VIEW, 'system_settings', 'roles', 'View System Settings & RBAC', 'View centralized Internal and Customer role definitions'],
            [PermissionCodes::INTERNAL_SETTINGS_MANAGE, 'system_settings', 'roles', 'Manage System Settings & RBAC', 'Create/edit roles and configure permissions within authority ceiling'],
            [PermissionCodes::INTERNAL_AUDIT_VIEW, 'audit', 'logs', 'View Platform Audit', 'View platform audit trails and role change logs'],
            [PermissionCodes::INTERNAL_AUDIT_EXPORT, 'audit', 'logs', 'Export Platform Audit', 'Export platform audit trails'],
            [PermissionCodes::INTERNAL_ULIP_VIEW, 'ulip', 'workspace', 'View ULIP', 'View ULIP integration workspace and catalogue'],
            [PermissionCodes::INTERNAL_ULIP_MCA_SEARCH, 'ulip', 'mca', 'Search MCA', 'Search MCA company and director records via ULIP'],
            [PermissionCodes::INTERNAL_ULIP_MCA_EXECUTE, 'ulip', 'mca', 'Execute MCA APIs', 'Dispatch MCA ULIP API calls'],
            [PermissionCodes::INTERNAL_ULIP_MANAGE, 'ulip', 'configuration', 'Manage ULIP', 'Manage ULIP API enablement, limits and permissions'],
            [PermissionCodes::INTERNAL_ULIP_LOGS, 'ulip', 'logs', 'View ULIP Logs', 'View ULIP transaction metadata and usage logs'],
        ]);

        return $definitions;
    }

    /**
     * @return list<array{domain: PermissionDomain, name: string, slug: string, is_default: bool, is_system: bool, description: string}>
     */
    private function allRoleDefinitions(): array
    {
        return [
            ['domain' => PermissionDomain::Internal, 'name' => 'Admin', 'slug' => 'internal.admin', 'is_default' => true, 'is_system' => true, 'description' => 'Ordinary Internal role (permissions configured by Super Admin).'],
            ['domain' => PermissionDomain::Internal, 'name' => 'Sales Executive', 'slug' => 'internal.sales_executive', 'is_default' => true, 'is_system' => true, 'description' => 'Ordinary Internal role (permissions configured by Super Admin).'],
            ['domain' => PermissionDomain::Internal, 'name' => 'Support Executive', 'slug' => 'internal.support_executive', 'is_default' => true, 'is_system' => true, 'description' => 'Platform support triage and customer-visible replies.'],
            ['domain' => PermissionDomain::Internal, 'name' => 'Support Manager', 'slug' => 'internal.support_manager', 'is_default' => true, 'is_system' => true, 'description' => 'Platform support assignment, resolution and reporting.'],
            ['domain' => PermissionDomain::Internal, 'name' => 'Support Admin', 'slug' => 'internal.support_admin', 'is_default' => true, 'is_system' => true, 'description' => 'Platform support configuration and full workspace administration.'],
            ['domain' => PermissionDomain::Customer, 'name' => 'Admin', 'slug' => 'customer.admin', 'is_default' => true, 'is_system' => true, 'description' => 'Customer default role (PRD §6).'],
            ['domain' => PermissionDomain::Customer, 'name' => 'Operator', 'slug' => 'customer.operator', 'is_default' => true, 'is_system' => true, 'description' => 'Customer default role (PRD §6).'],
            ['domain' => PermissionDomain::Customer, 'name' => 'Viewer', 'slug' => 'customer.viewer', 'is_default' => true, 'is_system' => true, 'description' => 'Customer default role (PRD §6).'],
            ['domain' => PermissionDomain::Customer, 'name' => 'Operator–No Freight', 'slug' => 'customer.operator_no_freight', 'is_default' => true, 'is_system' => true, 'description' => 'Customer default role (PRD §6).'],
            ['domain' => PermissionDomain::Customer, 'name' => 'Viewer–No Freight', 'slug' => 'customer.viewer_no_freight', 'is_default' => true, 'is_system' => true, 'description' => 'Customer default role (PRD §6).'],
        ];
    }

    /**
     * @param  list<array{domain: PermissionDomain, module: string, submodule: ?string, name: string, code: string, description: string}>  $definitions
     * @return array<string, string> code => id
     */
    private function syncPermissions(array $definitions): array
    {
        $now = now();
        $existing = DB::table('permissions')
            ->whereNull('deleted_at')
            ->get(['id', 'domain', 'module', 'submodule', 'name', 'code', 'description'])
            ->keyBy('code');
        $codeToId = [];
        $inserts = [];

        foreach ($definitions as $def) {
            /** @var object{id: string, domain: string, module: string, submodule: ?string, name: string, code: string, description: ?string}|null $current */
            $current = $existing->get($def['code']);

            if ($current === null) {
                $id = (string) Str::uuid();
                $codeToId[$def['code']] = $id;
                $inserts[] = [
                    'id' => $id,
                    'domain' => $def['domain']->value,
                    'module' => $def['module'],
                    'submodule' => $def['submodule'],
                    'name' => $def['name'],
                    'code' => $def['code'],
                    'description' => $def['description'],
                    'deactivated_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                continue;
            }

            $codeToId[$def['code']] = $current->id;
            if ($current->domain !== $def['domain']->value
                || $current->module !== $def['module']
                || $current->submodule !== $def['submodule']
                || $current->name !== $def['name']
                || $current->description !== $def['description']
            ) {
                DB::table('permissions')
                    ->where('id', $current->id)
                    ->update([
                        'domain' => $def['domain']->value,
                        'module' => $def['module'],
                        'submodule' => $def['submodule'],
                        'name' => $def['name'],
                        'description' => $def['description'],
                        'updated_at' => $now,
                    ]);
            }
        }

        if ($inserts !== []) {
            DB::table('permissions')->insert($inserts);
        }

        return $codeToId;
    }

    /**
     * @param  list<array{domain: PermissionDomain, name: string, slug: string, is_default: bool, is_system: bool, description: string}>  $definitions
     * @return array<string, string> "domain|slug" => id
     */
    private function syncRoles(array $definitions): array
    {
        $now = now();
        $existing = DB::table('roles')
            ->whereNull('deleted_at')
            ->get(['id', 'domain', 'name', 'slug', 'description', 'is_default', 'is_system'])
            ->keyBy(static fn (object $role): string => $role->domain.'|'.$role->slug);
        $keyToId = [];
        $inserts = [];

        foreach ($definitions as $def) {
            $key = $def['domain']->value.'|'.$def['slug'];
            /** @var object{id: string, domain: string, name: string, slug: string, description: ?string, is_default: mixed, is_system: mixed}|null $current */
            $current = $existing->get($key);

            if ($current === null) {
                $id = (string) Str::uuid();
                $keyToId[$key] = $id;
                $inserts[] = [
                    'id' => $id,
                    'domain' => $def['domain']->value,
                    'name' => $def['name'],
                    'slug' => $def['slug'],
                    'description' => $def['description'],
                    'is_default' => $def['is_default'],
                    'is_system' => $def['is_system'],
                    'deactivated_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                continue;
            }

            $keyToId[$key] = $current->id;
            if ($current->name !== $def['name']
                || $current->description !== $def['description']
                || (bool) $current->is_default !== $def['is_default']
                || (bool) $current->is_system !== $def['is_system']
            ) {
                DB::table('roles')
                    ->where('id', $current->id)
                    ->update([
                        'name' => $def['name'],
                        'description' => $def['description'],
                        'is_default' => $def['is_default'],
                        'is_system' => $def['is_system'],
                        'updated_at' => $now,
                    ]);
            }
        }

        if ($inserts !== []) {
            DB::table('roles')->insert($inserts);
        }

        return $keyToId;
    }

    /**
     * @param  array<string, string>  $roles
     * @param  array<string, string>  $permissions
     * @param  array<string, list<string>>  $matrix
     */
    private function syncCustomerDefaultMatrix(array $roles, array $permissions, array $matrix): void
    {
        $this->syncRolePermissionMatrix($roles, $permissions, $matrix, PermissionDomain::Customer);
    }

    /**
     * @param  array<string, string>  $roles
     * @param  array<string, string>  $permissions
     * @param  array<string, list<string>>  $matrix
     */
    private function syncInternalDefaultMatrix(array $roles, array $permissions, array $matrix): void
    {
        $this->syncRolePermissionMatrix($roles, $permissions, $matrix, PermissionDomain::Internal);
    }

    /**
     * @param  array<string, string>  $roles
     * @param  array<string, string>  $permissions
     * @param  array<string, list<string>>  $matrix
     */
    private function syncRolePermissionMatrix(
        array $roles,
        array $permissions,
        array $matrix,
        PermissionDomain $domain,
    ): void {
        $roleIds = [];
        foreach (array_keys($matrix) as $slug) {
            $roleId = $roles[$domain->value.'|'.$slug] ?? null;
            if ($roleId === null) {
                throw new \RuntimeException("Missing default role [{$domain->value}|{$slug}].");
            }
            $roleIds[$slug] = $roleId;
        }

        /** @var array<string, true> $existingPairs */
        $existingPairs = [];
        RolePermission::query()
            ->whereIn('role_id', array_values($roleIds))
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->get(['role_id', 'permission_id'])
            ->each(static function (RolePermission $pivot) use (&$existingPairs): void {
                $existingPairs[$pivot->role_id.'|'.$pivot->permission_id] = true;
            });

        $now = now();
        $inserts = [];

        foreach ($matrix as $slug => $codes) {
            $roleId = $roleIds[$slug];

            foreach ($codes as $code) {
                $permissionId = $permissions[$code] ?? null;
                if ($permissionId === null) {
                    throw new \RuntimeException("Missing permission [{$code}].");
                }

                $pairKey = $roleId.'|'.$permissionId;
                if (isset($existingPairs[$pairKey])) {
                    continue;
                }

                $existingPairs[$pairKey] = true;
                $inserts[] = [
                    'id' => (string) Str::uuid(),
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                    'deactivated_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if ($inserts !== []) {
            DB::table('role_permissions')->insert($inserts);
        }
    }
}
