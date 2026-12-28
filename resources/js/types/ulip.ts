export type UlipFeatureKey =
    | 'gstin_lookup'
    | 'ewaybill_lookup'
    | 'sarathi_lookup'
    | 'sarathi_number_lookup'
    | 'sarathi_dob_lookup'
    | 'tgsarathi_lookup'
    | 'udyam_lookup'
    | 'echallan_lookup'
    | 'mca'
    | 'vahan_lookup'
    | 'vahan_chassis_lookup'
    | 'tgvahan_lookup'
    | 'fastag_crossings'
    | 'fastag_details'
    | 'toll_rates';

export type UlipShare = {
    enabled: boolean;
    features: Record<UlipFeatureKey, boolean>;
};
