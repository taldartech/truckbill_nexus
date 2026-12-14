export type DeliveryChargesInput = {
    freight: number;
    handling: number;
    delivery: number;
    stationery: number;
    demurrage: number;
    cartage: number;
    other: number;
    less: number;
    gstOn: string;
    gstPayBy: string;
};

export type DeliveryChargesResult = {
    gross: number;
    otherCharges: number;
    gstAmount: number;
    gstInTotal: number;
    isExempt: boolean;
    finalAmount: number;
};

/**
 * Delivery Receipt totals.
 * GST base is the full charge total, freight only, or every charge except freight
 * (`delivery_charge`, the legacy "GST on delivery charge" option).
 * GST is added to the payable total only when the transporter is liable.
 */
export function computeDeliveryCharges(
    input: DeliveryChargesInput,
    gstRatePercent: number,
    gstExemptionLimit: number,
): DeliveryChargesResult {
    const otherCharges =
        input.handling +
        input.delivery +
        input.stationery +
        input.demurrage +
        input.cartage +
        input.other;
    const gross = input.freight + otherCharges;
    const taxableBase =
        input.gstOn === 'freight_only'
            ? input.freight
            : input.gstOn === 'delivery_charge' ||
                input.gstOn === 'other_charges'
              ? otherCharges
              : gross;
    const isExempt =
        input.gstPayBy.toLowerCase() === 'exempted' ||
        (gstExemptionLimit > 0 && taxableBase <= gstExemptionLimit) ||
        gstRatePercent <= 0;
    const gstAmount = isExempt
        ? 0
        : Math.round(taxableBase * gstRatePercent) / 100;
    const gstInTotal =
        input.gstPayBy.toLowerCase() === 'transporter' ? gstAmount : 0;

    return {
        gross,
        otherCharges,
        gstAmount,
        gstInTotal,
        isExempt,
        finalAmount: gross + gstInTotal - input.less,
    };
}

/** Legacy DeliveryReceipts/Create.vue gst_on options (freight_only is not offered). */
export const GST_ON_LABEL: Record<string, string> = {
    total_charge: 'Total Charge',
    delivery_charge: 'Delivery Charge (excluding freight)',
};

export const GST_PAY_BY_OPTIONS = [
    'Consignee',
    'Consignor',
    'Transporter',
    'Exempted',
] as const;
