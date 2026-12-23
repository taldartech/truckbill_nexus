<?php

namespace App\Domains\Numbering;

use App\Domains\Accounting\Enums\AccountingVoucherType;
use App\Domains\Company\Enums\DataVisibility;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Models\Company;

/**
 * Configurable company document types and the legacy defaults used until an owner saves a configuration.
 */
final class DocumentNumberCatalog
{
    /**
     * @return list<array{
     *     type: DocumentNumberType,
     *     label: string,
     *     supports_branch_scope: bool,
     *     default_scope: DocumentNumberScopeType,
     *     default_prefix: string|null,
     *     default_digits: int,
     *     retains_statutory_numbers: bool
     * }>
     */
    public static function configurableTypes(): array
    {
        return [
            self::entry(DocumentNumberType::Enquiry, 'Enquiry', false, DocumentNumberScopeType::Company),
            self::entry(DocumentNumberType::LorryReceipt, 'Bilty', true, DocumentNumberScopeType::Branch),
            self::entry(DocumentNumberType::LorryHire, 'Lorry Hire', true, DocumentNumberScopeType::Branch),
            self::entry(DocumentNumberType::LinkedBiltyGroup, 'Linked Bilty Group', true, DocumentNumberScopeType::Branch),
            self::entry(DocumentNumberType::BrokerInvoice, 'Invoice', false, DocumentNumberScopeType::Company, retainsStatutoryNumbers: true),
            self::entry(DocumentNumberType::BrokerVoucher, 'Payment Voucher', true, DocumentNumberScopeType::Branch),
            self::entry(DocumentNumberType::BrokerCustomerReceipt, 'Receipt Voucher', false, DocumentNumberScopeType::Company),
            self::entry(DocumentNumberType::PartloadChallan, 'Challan', true, DocumentNumberScopeType::Branch),
            self::entry(DocumentNumberType::PartloadMainChallan, 'Main Challan', true, DocumentNumberScopeType::Branch),
            self::entry(DocumentNumberType::PartloadInward, 'Inward Register', true, DocumentNumberScopeType::Branch),
            self::entry(DocumentNumberType::PartloadDeliveryReceipt, 'Delivery Receipt', true, DocumentNumberScopeType::Branch),
            self::entry(DocumentNumberType::InventoryPurchase, 'Purchase', true, DocumentNumberScopeType::Branch, 'PUR', 5),
            self::entry(DocumentNumberType::PurchaseReturn, 'Purchase Return', true, DocumentNumberScopeType::Branch, 'PR', 5),
            self::entry(DocumentNumberType::StockTransfer, 'Stock Transfer', false, DocumentNumberScopeType::Company, 'ST', 5),
            self::entry(DocumentNumberType::StockAdjustment, 'Stock Adjustment', false, DocumentNumberScopeType::Company, 'ADJ', 5),
            self::entry(DocumentNumberType::TyreAsset, 'Tyre', false, DocumentNumberScopeType::Company, 'TYR', 5),
            self::entry(DocumentNumberType::BatteryAsset, 'Battery', false, DocumentNumberScopeType::Company, 'BAT', 5),
            self::entry(DocumentNumberType::JobCard, 'Job Card', true, DocumentNumberScopeType::Branch, 'JC', 5),
            self::entry(DocumentNumberType::VehicleMaintenance, 'Vehicle Maintenance', true, DocumentNumberScopeType::Branch, 'MNT', 5),
            self::entry(DocumentNumberType::VehicleBreakdown, 'Vehicle Breakdown', true, DocumentNumberScopeType::Branch, 'BDN', 5),
            self::entry(DocumentNumberType::AccountingContra, 'Accounting Contra', false, DocumentNumberScopeType::Company, 'CON', 6, true),
            self::entry(DocumentNumberType::AccountingPayment, 'Accounting Payment', false, DocumentNumberScopeType::Company, 'PAY', 6, true),
            self::entry(DocumentNumberType::AccountingReceipt, 'Accounting Receipt', false, DocumentNumberScopeType::Company, 'REC', 6, true),
            self::entry(DocumentNumberType::AccountingJournal, 'Accounting Journal', false, DocumentNumberScopeType::Company, 'JOU', 6, true),
            self::entry(DocumentNumberType::AccountingSales, 'Accounting Sales', false, DocumentNumberScopeType::Company, 'SAL', 6, true),
            self::entry(DocumentNumberType::AccountingPurchase, 'Accounting Purchase', false, DocumentNumberScopeType::Company, 'PUR', 6, true),
            self::entry(DocumentNumberType::AccountingCreditNote, 'Accounting Credit Note', false, DocumentNumberScopeType::Company, 'CRE', 6, true),
            self::entry(DocumentNumberType::AccountingDebitNote, 'Accounting Debit Note', false, DocumentNumberScopeType::Company, 'DEB', 6, true),
            self::entry(DocumentNumberType::AccountingOpening, 'Accounting Opening', false, DocumentNumberScopeType::Company, 'OPE', 6, true),
        ];
    }

    public static function legacyScope(Company $company, DocumentNumberType $type): DocumentNumberScopeType
    {
        if ($type === DocumentNumberType::LorryReceipt) {
            return $company->data_visibility === DataVisibility::SharedData
                ? DocumentNumberScopeType::Company
                : DocumentNumberScopeType::Branch;
        }

        return match ($type) {
            DocumentNumberType::InventoryPurchase,
            DocumentNumberType::PurchaseReturn,
            DocumentNumberType::JobCard,
            DocumentNumberType::VehicleMaintenance,
            DocumentNumberType::VehicleBreakdown => DocumentNumberScopeType::Branch,
            default => DocumentNumberScopeType::Company,
        };
    }

    public static function isConfigurable(DocumentNumberType $type): bool
    {
        foreach (self::configurableTypes() as $entry) {
            if ($entry['type'] === $type) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{
     *     type: DocumentNumberType,
     *     label: string,
     *     supports_branch_scope: bool,
     *     default_scope: DocumentNumberScopeType,
     *     default_prefix: string|null,
     *     default_digits: int,
     *     retains_statutory_numbers: bool
     * }
     */
    public static function definition(DocumentNumberType $type): array
    {
        foreach (self::configurableTypes() as $entry) {
            if ($entry['type'] === $type) {
                return $entry;
            }
        }

        return self::entry($type, $type->value, true, DocumentNumberScopeType::Company);
    }

    public static function retainsStatutoryNumbers(DocumentNumberType $type): bool
    {
        return self::definition($type)['retains_statutory_numbers'];
    }

    public static function accountingType(AccountingVoucherType $type): DocumentNumberType
    {
        return match ($type) {
            AccountingVoucherType::Contra => DocumentNumberType::AccountingContra,
            AccountingVoucherType::Payment => DocumentNumberType::AccountingPayment,
            AccountingVoucherType::Receipt => DocumentNumberType::AccountingReceipt,
            AccountingVoucherType::Journal => DocumentNumberType::AccountingJournal,
            AccountingVoucherType::Sales => DocumentNumberType::AccountingSales,
            AccountingVoucherType::Purchase => DocumentNumberType::AccountingPurchase,
            AccountingVoucherType::CreditNote => DocumentNumberType::AccountingCreditNote,
            AccountingVoucherType::DebitNote => DocumentNumberType::AccountingDebitNote,
            AccountingVoucherType::Opening => DocumentNumberType::AccountingOpening,
        };
    }

    public static function accountingVoucherType(DocumentNumberType $type): ?AccountingVoucherType
    {
        return match ($type) {
            DocumentNumberType::AccountingContra => AccountingVoucherType::Contra,
            DocumentNumberType::AccountingPayment => AccountingVoucherType::Payment,
            DocumentNumberType::AccountingReceipt => AccountingVoucherType::Receipt,
            DocumentNumberType::AccountingJournal => AccountingVoucherType::Journal,
            DocumentNumberType::AccountingSales => AccountingVoucherType::Sales,
            DocumentNumberType::AccountingPurchase => AccountingVoucherType::Purchase,
            DocumentNumberType::AccountingCreditNote => AccountingVoucherType::CreditNote,
            DocumentNumberType::AccountingDebitNote => AccountingVoucherType::DebitNote,
            DocumentNumberType::AccountingOpening => AccountingVoucherType::Opening,
            default => null,
        };
    }

    /**
     * @return array{
     *     type: DocumentNumberType,
     *     label: string,
     *     supports_branch_scope: bool,
     *     default_scope: DocumentNumberScopeType,
     *     default_prefix: string|null,
     *     default_digits: int,
     *     retains_statutory_numbers: bool
     * }
     */
    private static function entry(
        DocumentNumberType $type,
        string $label,
        bool $supportsBranchScope,
        DocumentNumberScopeType $defaultScope,
        ?string $defaultPrefix = null,
        int $defaultDigits = 0,
        bool $retainsStatutoryNumbers = false,
    ): array {
        return [
            'type' => $type,
            'label' => $label,
            'supports_branch_scope' => $supportsBranchScope,
            'default_scope' => $defaultScope,
            'default_prefix' => $defaultPrefix,
            'default_digits' => $defaultDigits,
            'retains_statutory_numbers' => $retainsStatutoryNumbers,
        ];
    }
}
