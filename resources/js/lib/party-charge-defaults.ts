export const CHARGE_TYPE_FIXED = 'fixed';
export const CHARGE_TYPE_PERCENTAGE = 'percentage';

export type PartyChargeDefaults = {
    default_bilty_charge?: string | null;
    default_bilty_charge_type?: string | null;
    default_surcharge?: string | null;
    default_surcharge_type?: string | null;
    default_handling_charge?: string | null;
    default_handling_charge_type?: string | null;
};

export type PartyChargeFieldKey =
    | 'bilty_charge'
    | 'surcharge'
    | 'handling_charge';

type PartyChargeField = {
    key: PartyChargeFieldKey;
    amount: keyof PartyChargeDefaults;
    type: keyof PartyChargeDefaults;
};

export const PARTY_CHARGE_FIELDS: PartyChargeField[] = [
    {
        key: 'bilty_charge',
        amount: 'default_bilty_charge',
        type: 'default_bilty_charge_type',
    },
    {
        key: 'surcharge',
        amount: 'default_surcharge',
        type: 'default_surcharge_type',
    },
    {
        key: 'handling_charge',
        amount: 'default_handling_charge',
        type: 'default_handling_charge_type',
    },
];

export function isPercentageCharge(
    party: PartyChargeDefaults | null | undefined,
    field: PartyChargeField,
): boolean {
    return party?.[field.type] === CHARGE_TYPE_PERCENTAGE;
}

/**
 * Resolves a party default charge for bilty entry.
 * Percentage charges are computed against freight; returns null when unset.
 */
export function resolvePartyCharge(
    party: PartyChargeDefaults | null | undefined,
    field: PartyChargeField,
    freight: number,
): number | null {
    if (!party) {
        return null;
    }

    const raw = Number.parseFloat(String(party[field.amount] ?? ''));
    if (!Number.isFinite(raw) || raw < 0) {
        return null;
    }

    if (isPercentageCharge(party, field)) {
        const base = Number.isFinite(freight) ? freight : 0;

        return Number(((base * raw) / 100).toFixed(2));
    }

    return Number(raw.toFixed(2));
}

export function formatResolvedCharge(amount: number): string {
    return amount.toFixed(2);
}
