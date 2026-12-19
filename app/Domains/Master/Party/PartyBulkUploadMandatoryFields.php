<?php

declare(strict_types=1);

namespace App\Domains\Master\Party;

use App\Domains\Master\Party\Enums\DriverType;
use App\Domains\Master\Party\Enums\PartyRoleType;

/**
 * Single source of truth for Party bulk-upload columns and mandatory rules.
 *
 * Column visibility mirrors Party Master form / derivePartyFieldModel:
 * - Bank details: transporter, truck_owner, driver, vendors
 * - TDS / PAN status / declaration: transporter, truck_owner
 * - TDS Adjustment Remark: required when a payable row fills TDS Percentage
 * - Driver Type / License: driver
 * - Permanent-only driver fields: Joining Date, Aadhaar, Driver PAN,
 *   Emergency Contact Name/Mobile, Monthly Payment Base
 * - Contact person: customer family, transporter, vendors
 * - Partload default charges: customer only
 * - GSTIN / GST applicable: customer family, vendors
 * - State / City: required for customer family, transporter, truck_owner;
 *   optional for driver and vendors
 */
final class PartyBulkUploadMandatoryFields
{
    /**
     * Canonical column order for templates (subset chosen by selected UI roles).
     *
     * @return list<string>
     */
    public static function allHeadersInOrder(): array
    {
        return [
            'Party Name',
            'Short Name',
            'Roles',
            'Contact Person',
            'Address',
            'State',
            'City',
            'Mobile',
            'Email',
            'PAN Number',
            'GST Number',
            'GST Applicable',
            'Driver Type',
            'License Number',
            'License Expiry',
            'Joining Date',
            'Aadhaar',
            'Driver PAN',
            'Emergency Contact Name',
            'Emergency Contact Mobile',
            'Monthly Payment Base',
            'PAN Active',
            'Declaration Given',
            'Goods Vehicles Count',
            'TDS Percentage',
            'TDS Adjustment Remark',
            'Bank Name',
            'Account Holder Name',
            'Account Number',
            'IFSC Code',
            'Bank Short Name',
            'Beneficiary ID',
            'Group',
            'Bilty Charge',
            'Surcharge',
            'Handling Charge',
        ];
    }

    /**
     * Excel columns for the UI-selected roles.
     *
     * @param  list<string>  $selectedRoles
     * @return list<string>
     */
    public static function headersForSelectedRoles(array $selectedRoles): array
    {
        $roles = array_values(array_unique(array_filter($selectedRoles)));
        if ($roles === []) {
            $roles = [PartyRoleType::Customer->value];
        }

        $needsDriver = in_array(PartyRoleType::Driver->value, $roles, true);
        $needsTransporter = in_array(PartyRoleType::Transporter->value, $roles, true)
            || in_array(PartyRoleType::TruckOwner->value, $roles, true);
        $needsVendor = in_array(PartyRoleType::GeneralVendor->value, $roles, true)
            || in_array(PartyRoleType::PumpVendor->value, $roles, true);
        $needsCustomerFamily = array_intersect($roles, [
            PartyRoleType::Customer->value,
            PartyRoleType::Consignor->value,
            PartyRoleType::Consignee->value,
        ]) !== [];
        $needsCustomer = in_array(PartyRoleType::Customer->value, $roles, true);
        // Form: showBankDetails for transporter / driver / vendor.
        $needsBank = $needsTransporter || $needsDriver || $needsVendor;
        // Form: contact person for customer family / transporter / vendor.
        $needsContactPerson = $needsCustomerFamily || $needsTransporter || $needsVendor;
        // Form: GST business tax for customer family / vendor.
        $needsGst = $needsCustomerFamily || $needsVendor;
        // Form: party-level PAN when customer/vendor and not transporter.
        $needsPartyPan = ($needsCustomerFamily || $needsVendor) && ! $needsTransporter;

        $include = [
            'Party Name' => true,
            'Short Name' => true,
            'Roles' => true,
            'Contact Person' => $needsContactPerson,
            'Address' => true,
            'State' => true,
            'City' => true,
            'Mobile' => true,
            'Email' => true,
            'PAN Number' => $needsTransporter || $needsPartyPan,
            'GST Number' => $needsGst,
            'GST Applicable' => $needsGst,
            'Driver Type' => $needsDriver,
            'License Number' => $needsDriver,
            'License Expiry' => $needsDriver,
            'Joining Date' => $needsDriver,
            'Aadhaar' => $needsDriver,
            'Driver PAN' => $needsDriver,
            'Emergency Contact Name' => $needsDriver,
            'Emergency Contact Mobile' => $needsDriver,
            'Monthly Payment Base' => $needsDriver,
            'PAN Active' => $needsTransporter,
            'Declaration Given' => $needsTransporter,
            'Goods Vehicles Count' => $needsTransporter,
            'TDS Percentage' => $needsTransporter,
            'TDS Adjustment Remark' => $needsTransporter,
            'Bank Name' => $needsBank,
            'Account Holder Name' => $needsBank,
            'Account Number' => $needsBank,
            'IFSC Code' => $needsBank,
            'Bank Short Name' => $needsBank,
            'Beneficiary ID' => $needsBank,
            'Group' => $needsCustomerFamily,
            'Bilty Charge' => $needsCustomer,
            'Surcharge' => $needsCustomer,
            'Handling Charge' => $needsCustomer,
        ];

        $headers = [];
        foreach (self::allHeadersInOrder() as $label) {
            if ($include[$label] ?? false) {
                $headers[] = $label;
            }
        }

        return $headers;
    }

    /**
     * Optional column labels for CF (everything in the sheet that is not always/role mandatory).
     *
     * @param  list<string>  $selectedRoles
     * @return list<string>
     */
    public static function optionalLabelsForSelectedRoles(array $selectedRoles): array
    {
        $headers = self::headersForSelectedRoles($selectedRoles);
        $mandatory = array_fill_keys([
            ...self::commonLabels(),
            ...self::labelsForRoles($selectedRoles),
            ...(self::stateCityRequired($selectedRoles) ? ['State', 'City'] : []),
        ], true);

        $optional = [];
        foreach ($headers as $label) {
            if (isset($mandatory[$label])) {
                continue;
            }
            $optional[] = $label;
        }

        return $optional;
    }

    /**
     * @return list<string>
     */
    public static function commonLabels(): array
    {
        return ['Party Name'];
    }

    /**
     * @return array<string, list<string>>
     */
    public static function roleSpecificLabels(): array
    {
        $mobile = ['Mobile'];
        $transporter = ['PAN Number', 'PAN Active', 'Declaration Given', 'Mobile'];
        $vendor = ['Mobile', 'Contact Person'];

        return [
            PartyRoleType::Customer->value => $mobile,
            PartyRoleType::Consignor->value => $mobile,
            PartyRoleType::Consignee->value => $mobile,
            PartyRoleType::Driver->value => ['Driver Type', 'Mobile'],
            PartyRoleType::Transporter->value => $transporter,
            PartyRoleType::TruckOwner->value => $transporter,
            PartyRoleType::GeneralVendor->value => $vendor,
            PartyRoleType::PumpVendor->value => $vendor,
        ];
    }

    /**
     * @param  list<string>  $resolvedRoles
     * @return list<string>
     */
    public static function labelsForRoles(array $resolvedRoles): array
    {
        $map = self::roleSpecificLabels();
        $labels = [];
        foreach ($resolvedRoles as $role) {
            foreach ($map[$role] ?? [] as $label) {
                $labels[$label] = true;
            }
        }

        return array_keys($labels);
    }

    /**
     * @param  list<string>  $resolvedRoles
     */
    public static function mobileRequired(array $resolvedRoles): bool
    {
        return in_array('Mobile', self::labelsForRoles($resolvedRoles), true);
    }

    /**
     * Party form: State and City are required for customer family and payee roles.
     *
     * @param  list<string>  $resolvedRoles
     */
    public static function stateCityRequired(array $resolvedRoles): bool
    {
        $requiredRoles = [
            PartyRoleType::Customer->value,
            PartyRoleType::Consignor->value,
            PartyRoleType::Consignee->value,
            PartyRoleType::Transporter->value,
            PartyRoleType::TruckOwner->value,
        ];

        return array_intersect($resolvedRoles, $requiredRoles) !== [];
    }

    /**
     * Permanent drivers require a license. Temporary / market drivers do not.
     *
     * @param  list<string>  $resolvedRoles
     */
    public static function driverLicenseRequired(array $resolvedRoles, mixed $driverType = null): bool
    {
        if (! in_array(PartyRoleType::Driver->value, $resolvedRoles, true)) {
            return false;
        }

        return self::normalizeDriverType($driverType) === DriverType::Permanent->value;
    }

    /**
     * Accepts permanent / temporary. Rules §6 Market is stored as Temporary.
     */
    public static function normalizeDriverType(mixed $raw): ?string
    {
        $value = strtolower(trim((string) $raw));
        if ($value === '') {
            return null;
        }
        if ($value === 'market') {
            return DriverType::Temporary->value;
        }

        return DriverType::tryFrom($value)?->value;
    }

    /**
     * @return list<string>
     */
    public static function permanentDriverLabels(): array
    {
        return [
            'Joining Date',
            'Aadhaar',
            'Driver PAN',
            'Emergency Contact Name',
            'Emergency Contact Mobile',
            'Monthly Payment Base',
        ];
    }

    /**
     * @param  list<string>  $resolvedRoles
     */
    public static function transporterPanRequired(array $resolvedRoles): bool
    {
        return in_array('PAN Number', self::labelsForRoles($resolvedRoles), true);
    }

    /**
     * @param  list<string>  $resolvedRoles
     */
    public static function contactPersonRequired(array $resolvedRoles): bool
    {
        return in_array('Contact Person', self::labelsForRoles($resolvedRoles), true);
    }

    /**
     * Party form: Override applicable TDS requires TDS % and a remark.
     * Bulk upload treats a filled TDS Percentage as that override.
     *
     * @param  list<string>  $resolvedRoles
     */
    public static function transporterTdsRemarkRequired(array $resolvedRoles, mixed $tdsPercentage): bool
    {
        return self::transporterPanRequired($resolvedRoles)
            && trim((string) $tdsPercentage) !== '';
    }

    /**
     * Hidden helper flag keys. Excel CF formulas must stay under 255 characters.
     *
     * @return list<string>
     */
    public static function excelHelperKeys(): array
    {
        return [
            'anyRole',
            'customerFamily',
            'customer',
            'transporter',
            'driver',
            'vendor',
            'stateCityRequired',
            'contactPersonShown',
            'gstShown',
            'partyPanShown',
            'bankShown',
            'tdsRemarkRequired',
            'permanentDriver',
        ];
    }

    /**
     * Hidden helper formulas for one data row.
     * Colouring uses only that row's Roles cell. Blank Roles leaves the row white.
     *
     * @param  array<string, string>  $helperCols  helper key => column letter
     * @return array<string, string> helper key => Excel formula (no leading '=')
     */
    public static function excelHelperFormulas(
        int $row,
        string $rolesColLetter,
        array $helperCols,
        ?string $tdsColLetter,
        ?string $driverTypeColLetter = null,
    ): array {
        $rolesCell = '$'.$rolesColLetter.$row;
        $search = static fn (string $needle): string => 'ISNUMBER(SEARCH("'.$needle.'",'.$rolesCell.'))';

        $customerFamily = 'OR('.$search('customer').','.$search('consignor').','.$search('consignee').')';
        $customer = $search('customer');
        $transporter = 'OR('.$search('transporter').','.$search('truck_owner').','.$search('truck owner').')';
        $driver = $search('driver');
        $vendor = 'OR('.$search('general_vendor').','.$search('pump_vendor').','.$search('general vendor').','.$search('pump vendor').')';
        $anyRole = 'OR('.$customerFamily.','.$transporter.','.$driver.','.$vendor.')';
        $transporterCell = '$'.$helperCols['transporter'].$row;
        $driverCell = '$'.$helperCols['driver'].$row;
        $tdsFilled = $tdsColLetter === null
            ? 'FALSE()'
            : 'LEN(TRIM($'.$tdsColLetter.$row.'))>0';

        if ($driverTypeColLetter === null) {
            $permanentDriver = $driverCell;
        } else {
            $typeCell = '$'.$driverTypeColLetter.$row;
            $permanentDriver = 'AND('.$driverCell.',NOT(OR(ISNUMBER(SEARCH("temporary",'.$typeCell.')),ISNUMBER(SEARCH("market",'.$typeCell.')))))';
        }

        return [
            'anyRole' => $anyRole,
            'customerFamily' => $customerFamily,
            'customer' => $customer,
            'transporter' => $transporter,
            'driver' => $driver,
            'vendor' => $vendor,
            'stateCityRequired' => 'OR('.$customerFamily.','.$transporter.')',
            'contactPersonShown' => 'OR('.$customerFamily.','.$transporter.','.$vendor.')',
            'gstShown' => 'OR('.$customerFamily.','.$vendor.')',
            'partyPanShown' => 'AND(OR('.$customerFamily.','.$vendor.'),NOT('.$transporter.'))',
            'bankShown' => 'OR('.$transporter.','.$driver.','.$vendor.')',
            'tdsRemarkRequired' => 'AND('.$transporterCell.','.$tdsFilled.')',
            'permanentDriver' => $permanentDriver,
        ];
    }

    /**
     * Per-column Excel CF for one data row. Pink = mandatory for that row's roles.
     * Blue = optional for that row's roles. Neither → cell stays white.
     * Formulas reference hidden helper cells so each stays under Excel's 255-char CF limit.
     *
     * @param  array<string, string>  $helperCells  helper key => $AB2
     * @return array<string, array{pink: ?string, blue: ?string}>
     */
    public static function excelHighlightFormulas(array $helperCells): array
    {
        $customerFamily = $helperCells['customerFamily'];
        $customer = $helperCells['customer'];
        $transporter = $helperCells['transporter'];
        $driver = $helperCells['driver'];
        $vendor = $helperCells['vendor'];
        $anyRole = $helperCells['anyRole'];
        $stateCityRequired = $helperCells['stateCityRequired'];
        $contactPersonShown = $helperCells['contactPersonShown'];
        $gstShown = $helperCells['gstShown'];
        $partyPanShown = $helperCells['partyPanShown'];
        $bankShown = $helperCells['bankShown'];
        $tdsRemarkRequired = $helperCells['tdsRemarkRequired'];
        $permanentDriver = $helperCells['permanentDriver'];

        $blueIf = static fn (string $shown, ?string $pink = null): string => $pink === null
            ? 'AND('.$shown.')'
            : 'AND('.$shown.',NOT('.$pink.'))';

        return [
            'Party Name' => ['pink' => $anyRole, 'blue' => null],
            'Short Name' => ['pink' => null, 'blue' => $anyRole],
            'Roles' => ['pink' => $anyRole, 'blue' => null],
            'Contact Person' => [
                'pink' => $vendor,
                'blue' => $blueIf($contactPersonShown, $vendor),
            ],
            'Address' => ['pink' => null, 'blue' => $anyRole],
            'State' => [
                'pink' => $stateCityRequired,
                'blue' => $blueIf($anyRole, $stateCityRequired),
            ],
            'City' => [
                'pink' => $stateCityRequired,
                'blue' => $blueIf($anyRole, $stateCityRequired),
            ],
            'Mobile' => ['pink' => $anyRole, 'blue' => null],
            'Email' => ['pink' => null, 'blue' => $anyRole],
            'PAN Number' => [
                'pink' => $transporter,
                'blue' => $blueIf($partyPanShown, $transporter),
            ],
            'GST Number' => ['pink' => null, 'blue' => $gstShown],
            'GST Applicable' => ['pink' => null, 'blue' => $gstShown],
            'Driver Type' => ['pink' => $driver, 'blue' => null],
            'License Number' => [
                'pink' => $permanentDriver,
                'blue' => $blueIf($driver, $permanentDriver),
            ],
            'License Expiry' => ['pink' => null, 'blue' => $driver],
            'Joining Date' => ['pink' => null, 'blue' => $permanentDriver],
            'Aadhaar' => ['pink' => null, 'blue' => $permanentDriver],
            'Driver PAN' => ['pink' => null, 'blue' => $permanentDriver],
            'Emergency Contact Name' => ['pink' => null, 'blue' => $permanentDriver],
            'Emergency Contact Mobile' => ['pink' => null, 'blue' => $permanentDriver],
            'Monthly Payment Base' => ['pink' => null, 'blue' => $permanentDriver],
            'PAN Active' => ['pink' => $transporter, 'blue' => null],
            'Declaration Given' => ['pink' => $transporter, 'blue' => null],
            'Goods Vehicles Count' => ['pink' => null, 'blue' => $transporter],
            'TDS Percentage' => ['pink' => null, 'blue' => $transporter],
            'TDS Adjustment Remark' => [
                'pink' => $tdsRemarkRequired,
                'blue' => $blueIf($transporter, $tdsRemarkRequired),
            ],
            'Bank Name' => ['pink' => null, 'blue' => $bankShown],
            'Account Holder Name' => ['pink' => null, 'blue' => $bankShown],
            'Account Number' => ['pink' => null, 'blue' => $bankShown],
            'IFSC Code' => ['pink' => null, 'blue' => $bankShown],
            'Bank Short Name' => ['pink' => null, 'blue' => $bankShown],
            'Beneficiary ID' => ['pink' => null, 'blue' => $bankShown],
            'Group' => ['pink' => null, 'blue' => $customerFamily],
            'Bilty Charge' => ['pink' => null, 'blue' => $customer],
            'Surcharge' => ['pink' => null, 'blue' => $customer],
            'Handling Charge' => ['pink' => null, 'blue' => $customer],
        ];
    }
}
