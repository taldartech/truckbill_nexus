export type UlipFeatureKey = 'gstin_lookup' | 'ewaybill_lookup' | 'mca';

export type UlipShare = {
    enabled: boolean;
    features: Record<UlipFeatureKey, boolean>;
};
