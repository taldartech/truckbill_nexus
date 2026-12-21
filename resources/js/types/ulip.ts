export type UlipFeatureKey =
    | 'gstin_lookup'
    | 'ewaybill_lookup'
    | 'sarathi_lookup'
    | 'sarathi_number_lookup'
    | 'sarathi_dob_lookup'
    | 'tgsarathi_lookup'
    | 'udyam_lookup'
    | 'mca';

export type UlipShare = {
    enabled: boolean;
    features: Record<UlipFeatureKey, boolean>;
};
