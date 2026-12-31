<?php

namespace App\Domains\Rbac;

/**
 * Default customer and internal role grants derived from implemented module actions.
 *
 * Customer Admin receives operational CRUD, including Delete. Restricted numbering,
 * accounting approval/reversal, and fleet financial approval stay explicit.
 * Existing installations are upgraded only when a system role is uninitialized
 * or still matches a recognized previous default matrix.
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
     * Implemented module matrix used immediately before this correction.
     *
     * @return array<string, list<string>>
     */
    public static function customerPreviousModuleMatrix(): array
    {
        $operator = self::except(self::operatorCodes(), self::whatsAppCodes());
        $viewer = self::except(self::viewerCodes(), self::whatsAppCodes());

        return [
            'customer.admin' => self::previousAdminCodes(),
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
            'internal.super_admin' => PermissionCodes::internalTeamCatalogue(),
            'internal.admin' => self::internalAdminCodes(),
            'internal.sales_executive' => self::salesExecutiveCodes(),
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
     * Previous internal defaults: support roles were seeded; Admin and Sales were empty.
     *
     * @return array<string, list<string>>
     */
    public static function internalPreviousDefaults(): array
    {
        $current = self::internalDefaults();

        return [
            'internal.super_admin' => [],
            'internal.admin' => [],
            'internal.sales_executive' => [],
            'internal.support_executive' => $current['internal.support_executive'],
            'internal.support_manager' => $current['internal.support_manager'],
            'internal.support_admin' => $current['internal.support_admin'],
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    public static function internalLegacyBaseline(): array
    {
        return self::internalPreviousDefaults();
    }

    /**
     * @return array<string, string>
     */
    public static function defaultRoleDescriptions(): array
    {
        return [
            'internal.super_admin' => 'Protected system role with complete Internal administrative access, including permissions introduced in future releases.',
            'internal.admin' => 'Day-to-day CRM, customer management, support, authorized subscription administration, and platform masters.',
            'internal.sales_executive' => 'CRM lead creation, updates, follow-ups, and permitted onboarding visibility.',
            'internal.support_executive' => 'View and respond to platform support tickets.',
            'internal.support_manager' => 'Support tickets, assignments, escalations, and support reports.',
            'internal.support_admin' => 'Complete support module administration, including configuration.',
            'customer.admin' => 'Manage operations in authorized branches: view, create, edit, delete, print, export, freight, accounting, and operational settings.',
            'customer.operator' => 'Create and view operational records, view freight, and print authorized documents. Cannot edit or delete.',
            'customer.viewer' => 'View operational records and freight, and print authorized documents. Cannot create or modify records.',
            'customer.operator_no_freight' => 'Operator permissions without stored freight, rates, profitability, or related financial visibility.',
            'customer.viewer_no_freight' => 'Viewer permissions without stored freight, rates, profitability, or related financial visibility.',
        ];
    }

    /**
     * Recognized unmodified grant sets for a default role, excluding the current matrix.
     *
     * @return list<list<string>>
     */
    public static function recognizedPreviousMatrices(string $slug): array
    {
        $matrices = [];

        if (isset(self::customerPreviousModuleMatrix()[$slug])) {
            $matrices[] = self::customerPreviousModuleMatrix()[$slug];
        }

        if ($slug === 'customer.admin') {
            $matrices[] = self::except(self::adminCodes(), self::whatsAppCodes());
            $matrices[] = self::except(self::adminCodes(), [...self::fastagTollCodes(), ...self::whatsAppCodes()]);
        }

        if ($slug === 'internal.admin') {
            $matrices[] = self::except(self::internalAdminCodes(), self::whatsAppCodes());
            $matrices[] = self::except(self::internalAdminCodes(), [
                PermissionCodes::INTERNAL_CRM_CONFIGURE,
            ]);
            $matrices[] = self::except(self::internalAdminCodes(), [
                PermissionCodes::INTERNAL_CRM_CONFIGURE,
                PermissionCodes::INTERNAL_USERS_EDIT,
            ]);
        }

        if (isset(self::customerLegacyBaseline()[$slug])) {
            $matrices[] = self::customerLegacyBaseline()[$slug];
        }

        if (isset(self::internalPreviousDefaults()[$slug])) {
            $matrices[] = self::internalPreviousDefaults()[$slug];
        }

        return $matrices;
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
        return self::except(PermissionCodes::customerAllCodes(), [
            PermissionCodes::LR_NUMBER_ADJUST,
            PermissionCodes::BRANCH_ACCOUNTING_APPROVE,
            PermissionCodes::BRANCH_ACCOUNTING_REVERSE,
            PermissionCodes::FLEET_FINANCIAL_APPROVE,
        ]);
    }

    /**
     * Previous Customer Admin defaults withheld Delete and financial-statement visibility.
     *
     * @return list<string>
     */
    private static function previousAdminCodes(): array
    {
        return self::except(self::adminCodes(), [
            PermissionCodes::PLATFORM_DELETE,
            PermissionCodes::ENQUIRY_DELETE,
            PermissionCodes::LR_DELETE,
            PermissionCodes::TRIP_DELETE,
            PermissionCodes::GENERAL_EXPENSE_DELETE,
            PermissionCodes::INVOICE_DELETE,
            PermissionCodes::PARTLOAD_DR_DELETE,
            PermissionCodes::BRANCH_ACCOUNTING_VIEW_FINANCIAL,
            ...self::fastagTollCodes(),
            ...self::whatsAppCodes(),
        ]);
    }

    /**
     * WhatsApp permissions added after the FASTag and toll permissions.
     *
     * @return list<string>
     */
    private static function whatsAppCodes(): array
    {
        return [
            PermissionCodes::WHATSAPP_SEND,
            PermissionCodes::WHATSAPP_HISTORY,
            PermissionCodes::INTERNAL_WHATSAPP_HISTORY,
            PermissionCodes::INTERNAL_WHATSAPP_USAGE,
        ];
    }

    /**
     * ULIP FASTag and toll permissions added after the module matrix correction.
     *
     * @return list<string>
     */
    private static function fastagTollCodes(): array
    {
        return [
            PermissionCodes::MASTERS_FASTAG_LOOKUP,
            PermissionCodes::TRIP_TOLL_FETCH,
            PermissionCodes::TRIP_TOLL_RATES,
        ];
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
            PermissionCodes::WHATSAPP_SEND,
            PermissionCodes::WHATSAPP_HISTORY,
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
            PermissionCodes::WHATSAPP_HISTORY,
        ];
    }

    /**
     * @return list<string>
     */
    private static function internalAdminCodes(): array
    {
        return [
            PermissionCodes::INTERNAL_CRM_VIEW,
            PermissionCodes::INTERNAL_CRM_CREATE,
            PermissionCodes::INTERNAL_CRM_EDIT,
            PermissionCodes::INTERNAL_CRM_MANAGE,
            PermissionCodes::INTERNAL_CRM_CONFIGURE,
            PermissionCodes::INTERNAL_ONBOARDING_VIEW,
            PermissionCodes::INTERNAL_ONBOARDING_MANAGE,
            PermissionCodes::INTERNAL_SUPPORT_VIEW,
            PermissionCodes::INTERNAL_SUPPORT_REPLY,
            PermissionCodes::INTERNAL_SUPPORT_ASSIGN,
            PermissionCodes::INTERNAL_SUPPORT_MANAGE,
            PermissionCodes::INTERNAL_SUPPORT_REPORTS,
            PermissionCodes::INTERNAL_USERS_VIEW,
            PermissionCodes::INTERNAL_USERS_EDIT,
            PermissionCodes::INTERNAL_MASTERS_VIEW,
            PermissionCodes::INTERNAL_MASTERS_CREATE,
            PermissionCodes::INTERNAL_MASTERS_EDIT,
            PermissionCodes::INTERNAL_MASTERS_MANAGE,
            PermissionCodes::INTERNAL_GST_VIEW,
            PermissionCodes::INTERNAL_GST_CREATE,
            PermissionCodes::INTERNAL_GST_EDIT,
            PermissionCodes::INTERNAL_GST_MANAGE,
            PermissionCodes::INTERNAL_TDS_VIEW,
            PermissionCodes::INTERNAL_TDS_CREATE,
            PermissionCodes::INTERNAL_TDS_EDIT,
            PermissionCodes::INTERNAL_TDS_MANAGE,
            PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_VIEW,
            PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE,
            PermissionCodes::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_VIEW,
            PermissionCodes::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_RECORD,
            PermissionCodes::INTERNAL_SUBSCRIPTION_PROMOS_VIEW,
            PermissionCodes::INTERNAL_SETTINGS_VIEW,
            PermissionCodes::INTERNAL_AUDIT_VIEW,
            PermissionCodes::INTERNAL_ULIP_VIEW,
            PermissionCodes::INTERNAL_ULIP_MCA_SEARCH,
            PermissionCodes::INTERNAL_ULIP_MCA_EXECUTE,
            PermissionCodes::INTERNAL_ULIP_LOGS,
            PermissionCodes::INTERNAL_WHATSAPP_HISTORY,
            PermissionCodes::INTERNAL_WHATSAPP_USAGE,
        ];
    }

    /**
     * @return list<string>
     */
    private static function salesExecutiveCodes(): array
    {
        return [
            PermissionCodes::INTERNAL_CRM_VIEW,
            PermissionCodes::INTERNAL_CRM_CREATE,
            PermissionCodes::INTERNAL_CRM_EDIT,
            PermissionCodes::INTERNAL_ONBOARDING_VIEW,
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
            PermissionCodes::BRANCH_ACCOUNTING_VIEW_FINANCIAL,
            PermissionCodes::FLEET_EXPENSE_VIEW,
            PermissionCodes::TRIP_TOLL_RATES,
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
