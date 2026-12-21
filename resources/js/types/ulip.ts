export type UlipFeatureKey = 'gstin_lookup' | 'echallan_lookup' | 'mca';

export type UlipShare = {
    enabled: boolean;
    features: Record<UlipFeatureKey, boolean>;
};
