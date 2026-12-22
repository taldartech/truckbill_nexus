export type UlipFeatureKey =
    | 'gstin_lookup'
    | 'echallan_lookup'
    | 'mca'
    | 'vahan_lookup'
    | 'vahan_chassis_lookup'
    | 'tgvahan_lookup';

export type UlipShare = {
    enabled: boolean;
    features: Record<UlipFeatureKey, boolean>;
};
