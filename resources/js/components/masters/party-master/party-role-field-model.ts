export const CUSTOMER_FAMILY = new Set(['customer']);

/** Truck Owner and Transporter share one tax / TDS / bank profile. */
export const PAYEE_ROLES = ['truck_owner', 'transporter'];

export const VENDOR_ROLES = new Set(['general_vendor', 'pump_vendor']);

export type PartyFieldModel = {
    needsCustomerFamily: boolean;
    needsTransporter: boolean;
    needsDriver: boolean;
    needsVendor: boolean;
    driverOnly: boolean;
    contactNumberRequired: boolean;
    stateCityRequired: boolean;
    contactPersonRequired: boolean;
    showBusinessContact: boolean;
    showGstBusinessTax: boolean;
    /** Party-level PAN in business section (transporters use the TDS panel). */
    showPartyPanField: boolean;
    partyPanRequired: boolean;
    /** Beneficiary bank details for roles the company pays. */
    showBankDetails: boolean;
};

export function derivePartyFieldModel(
    selectedRoles: string[],
): PartyFieldModel {
    const needsCustomerFamily = selectedRoles.some((role) =>
        CUSTOMER_FAMILY.has(role),
    );
    const needsTransporter = selectedRoles.some((role) =>
        PAYEE_ROLES.includes(role),
    );
    const needsDriver = selectedRoles.includes('driver');
    const needsVendor = selectedRoles.some((role) => VENDOR_ROLES.has(role));
    const driverOnly =
        needsDriver &&
        !needsCustomerFamily &&
        !needsTransporter &&
        !needsVendor;

    return {
        needsCustomerFamily,
        needsTransporter,
        needsDriver,
        needsVendor,
        driverOnly,
        contactNumberRequired:
            needsCustomerFamily ||
            needsTransporter ||
            needsDriver ||
            needsVendor,
        stateCityRequired: needsCustomerFamily || needsTransporter,
        contactPersonRequired: needsVendor,
        showBusinessContact:
            needsCustomerFamily || needsTransporter || needsVendor,
        showGstBusinessTax: needsCustomerFamily || needsVendor,
        showPartyPanField:
            (needsCustomerFamily || needsVendor) && !needsTransporter,
        partyPanRequired: needsTransporter,
        showBankDetails: needsTransporter || needsDriver || needsVendor,
    };
}
