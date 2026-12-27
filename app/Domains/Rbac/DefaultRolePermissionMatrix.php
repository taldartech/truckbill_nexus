<?php

namespace App\Domains\Rbac;

/**
 * Default customer and internal role grants derived from implemented module actions.
 *
 * Delete, financial approval, accounting reversal, financial statements and
 * restricted numbering adjustments stay explicit. Existing installations are
 * upgraded only through the explicit legacy-baseline upgrade path.
 */
final class DefaultRolePermissionMatrix
{
    /**
     * @return array<string, list<string>>
     */
    public static function customerDefaults(): array
    {
        $admin = self::adminCodes();
        $operator = self::operatorCodes();
        $viewer = self::viewerCodes();

        return [
            'customer.admin' => $admin,
            'customer.operator' => $operator,
            'customer.viewer' => $viewer,
            'customer.operator_no_freight' => self::withoutFreightVisibility($operator),
            'customer.viewer_no_freight' => self::withoutFreightVisibility($viewer),
        ];
    }

    /**
     * Pre-module platform and support grants used to recognize unmodified installations.
     *
     * @return array<string, list<string>>
     */
    public static function customerLegacyBaseline(): array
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
    public static function internalDefaults(): array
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
     * Internal Admin and Sales Executive remain configurable and seed with no grants.
     *
     * @return array<string, list<string>>
     */
    public static function internalLegacyBaseline(): array
    {
        return self::internalDefaults();
    }

    /**
     * @param  list<string>  $left
     * @param  list<string>  $right
     */
    public static function sameCodes(array $left, array $right): bool
    {
        $left = array_values(array_unique($left));
        $right = array_values(array_unique($right));
        sort($left);
        sort($right);

        return $left === $right;
    }

    /**
     * @return list<string>
     */
    private static function adminCodes(): array
    {
        $withheld = [
            PermissionCodes::PLATFORM_DELETE,
            PermissionCodes::ENQUIRY_DELETE,
            PermissionCodes::LR_DELETE,
            PermissionCodes::LR_NUMBER_ADJUST,
            PermissionCodes::TRIP_DELETE,
            PermissionCodes::GENERAL_EXPENSE_DELETE,
            PermissionCodes::INVOICE_DELETE,
            PermissionCodes::PARTLOAD_DR_DELETE,
            PermissionCodes::BRANCH_ACCOUNTING_APPROVE,
            PermissionCodes::BRANCH_ACCOUNTING_REVERSE,
            PermissionCodes::BRANCH_ACCOUNTING_VIEW_FINANCIAL,
            PermissionCodes::FLEET_FINANCIAL_APPROVE,
        ];

        return self::except(PermissionCodes::customerAllCodes(), $withheld);
    }

    /**
     * @return list<string>
     */
    private static function operatorCodes(): array
    {
        return [
            PermissionCodes::PLATFORM_VIEW,
            PermissionCodes::PLATFORM_CREATE,
            PermissionCodes::PLATFORM_PRINT,
            PermissionCodes::PLATFORM_VIEW_FREIGHT,
            PermissionCodes::MASTERS_VIEW,
            PermissionCodes::MASTERS_CREATE,
            PermissionCodes::REPORTS_VIEW,
            PermissionCodes::ENQUIRY_VIEW,
            PermissionCodes::ENQUIRY_CREATE,
            PermissionCodes::ENQUIRY_ASSIGN,
            PermissionCodes::ENQUIRY_CONVERT,
            PermissionCodes::QUOTATION_VIEW,
            PermissionCodes::QUOTATION_CREATE,
            PermissionCodes::QUOTATION_SELECT,
            PermissionCodes::QUOTATION_BROADCAST,
            PermissionCodes::LR_VIEW,
            PermissionCodes::LR_CREATE,
            PermissionCodes::TRIP_VIEW,
            PermissionCodes::TRIP_CREATE,
            PermissionCodes::TRIP_DISPATCH,
            PermissionCodes::TRIP_COMPLETE,
            PermissionCodes::GENERAL_EXPENSE_VIEW,
            PermissionCodes::GENERAL_EXPENSE_CREATE,
            PermissionCodes::INVOICE_VIEW,
            PermissionCodes::INVOICE_CREATE,
            PermissionCodes::INVOICE_PRINT,
            PermissionCodes::PAYMENT_VIEW,
            PermissionCodes::PAYMENT_CREATE,
            PermissionCodes::BROKER_LORRY_HIRE_VIEW,
            PermissionCodes::BROKER_LORRY_HIRE_CREATE,
            PermissionCodes::BROKER_VOUCHER_VIEW,
            PermissionCodes::BROKER_VOUCHER_CREATE,
            PermissionCodes::BROKER_DELIVERY_VIEW,
            PermissionCodes::BROKER_DELIVERY_MANAGE,
            PermissionCodes::BROKER_ADJUSTMENT_VIEW,
            PermissionCodes::BROKER_ADJUSTMENT_CREATE,
            PermissionCodes::BROKER_INVOICE_VIEW,
            PermissionCodes::BROKER_INVOICE_CREATE,
            PermissionCodes::BROKER_INVOICE_PRINT,
            PermissionCodes::BROKER_LINKED_BILTY_VIEW,
            PermissionCodes::BROKER_LINKED_BILTY_CREATE,
            PermissionCodes::BROKER_LINKED_BILTY_PAY,
            PermissionCodes::BROKER_BOOK_BALANCE_VIEW,
            PermissionCodes::PARTLOAD_CHALLAN_VIEW,
            PermissionCodes::PARTLOAD_CHALLAN_CREATE,
            PermissionCodes::PARTLOAD_CHALLAN_DISPATCH,
            PermissionCodes::PARTLOAD_INWARD_VIEW,
            PermissionCodes::PARTLOAD_INWARD_CREATE,
            PermissionCodes::PARTLOAD_DR_VIEW,
            PermissionCodes::PARTLOAD_DR_CREATE,
            PermissionCodes::BRANCH_ACCOUNTING_VIEW,
            PermissionCodes::BRANCH_ACCOUNTING_VOUCHER_CREATE,
            PermissionCodes::BRANCH_ACCOUNTING_REPORT_VIEW,
            PermissionCodes::FLEET_DOCUMENT_VIEW,
            PermissionCodes::FLEET_TYRE_VIEW,
            PermissionCodes::FLEET_BATTERY_VIEW,
            PermissionCodes::FLEET_MAINTENANCE_VIEW,
            PermissionCodes::FLEET_MAINTENANCE_COMPLETE,
            PermissionCodes::FLEET_JOB_CARD_CREATE,
            PermissionCodes::FLEET_INVENTORY_VIEW,
            PermissionCodes::FLEET_INVENTORY_PURCHASE,
            PermissionCodes::FLEET_INVENTORY_ISSUE,
            PermissionCodes::FLEET_INVENTORY_TRANSFER,
            PermissionCodes::FLEET_EXPENSE_VIEW,
            PermissionCodes::FLEET_REPORT_VIEW,
            PermissionCodes::SUPPORT_VIEW,
            PermissionCodes::SUPPORT_CREATE,
            PermissionCodes::SUPPORT_REPLY,
        ];
    }

    /**
     * @return list<string>
     */
    private static function viewerCodes(): array
    {
        return [
            PermissionCodes::PLATFORM_VIEW,
            PermissionCodes::PLATFORM_PRINT,
            PermissionCodes::PLATFORM_VIEW_FREIGHT,
            PermissionCodes::MASTERS_VIEW,
            PermissionCodes::REPORTS_VIEW,
            PermissionCodes::ENQUIRY_VIEW,
            PermissionCodes::QUOTATION_VIEW,
            PermissionCodes::LR_VIEW,
            PermissionCodes::TRIP_VIEW,
            PermissionCodes::GENERAL_EXPENSE_VIEW,
            PermissionCodes::INVOICE_VIEW,
            PermissionCodes::INVOICE_PRINT,
            PermissionCodes::PAYMENT_VIEW,
            PermissionCodes::BROKER_LORRY_HIRE_VIEW,
            PermissionCodes::BROKER_VOUCHER_VIEW,
            PermissionCodes::BROKER_DELIVERY_VIEW,
            PermissionCodes::BROKER_ADJUSTMENT_VIEW,
            PermissionCodes::BROKER_INVOICE_VIEW,
            PermissionCodes::BROKER_INVOICE_PRINT,
            PermissionCodes::BROKER_LINKED_BILTY_VIEW,
            PermissionCodes::BROKER_BOOK_BALANCE_VIEW,
            PermissionCodes::PARTLOAD_CHALLAN_VIEW,
            PermissionCodes::PARTLOAD_INWARD_VIEW,
            PermissionCodes::PARTLOAD_DR_VIEW,
            PermissionCodes::BRANCH_ACCOUNTING_VIEW,
            PermissionCodes::BRANCH_ACCOUNTING_REPORT_VIEW,
            PermissionCodes::FLEET_DOCUMENT_VIEW,
            PermissionCodes::FLEET_TYRE_VIEW,
            PermissionCodes::FLEET_BATTERY_VIEW,
            PermissionCodes::FLEET_MAINTENANCE_VIEW,
            PermissionCodes::FLEET_INVENTORY_VIEW,
            PermissionCodes::FLEET_EXPENSE_VIEW,
            PermissionCodes::FLEET_REPORT_VIEW,
            PermissionCodes::SUPPORT_VIEW,
        ];
    }

    /**
     * Accounting and fleet-cost visibility require freight permission in navigation.
     *
     * @param  list<string>  $codes
     * @return list<string>
     */
    private static function withoutFreightVisibility(array $codes): array
    {
        return self::except($codes, [
            PermissionCodes::PLATFORM_VIEW_FREIGHT,
            PermissionCodes::BRANCH_ACCOUNTING_VIEW,
            PermissionCodes::BRANCH_ACCOUNTING_VOUCHER_CREATE,
            PermissionCodes::BRANCH_ACCOUNTING_REPORT_VIEW,
            PermissionCodes::FLEET_EXPENSE_VIEW,
        ]);
    }

    /**
     * @param  list<string>  $codes
     * @param  list<string>  $withheld
     * @return list<string>
     */
    private static function except(array $codes, array $withheld): array
    {
        return array_values(array_diff($codes, $withheld));
    }
}
