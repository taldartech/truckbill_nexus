import { usePage } from '@inertiajs/react';
import type { UlipFeatureKey, UlipShare } from '@/types/ulip';

type PageWithUlip = {
    ulip?: UlipShare | null;
};

const DISABLED: UlipShare = {
    enabled: false,
    features: {
        gstin_lookup: false,
        ewaybill_lookup: false,
        sarathi_lookup: false,
        sarathi_number_lookup: false,
        sarathi_dob_lookup: false,
        tgsarathi_lookup: false,
        udyam_lookup: false,
        mca: false,
    },
};

export function readUlipShare(props: unknown): UlipShare {
    const ulip = (props as PageWithUlip | null | undefined)?.ulip;
    if (!ulip || typeof ulip !== 'object') {
        return DISABLED;
    }

    return {
        enabled: Boolean(ulip.enabled),
        features: {
            gstin_lookup: Boolean(ulip.features?.gstin_lookup),
            ewaybill_lookup: Boolean(ulip.features?.ewaybill_lookup),
            sarathi_lookup: Boolean(ulip.features?.sarathi_lookup),
            sarathi_number_lookup: Boolean(
                ulip.features?.sarathi_number_lookup,
            ),
            sarathi_dob_lookup: Boolean(ulip.features?.sarathi_dob_lookup),
            tgsarathi_lookup: Boolean(ulip.features?.tgsarathi_lookup),
            udyam_lookup: Boolean(ulip.features?.udyam_lookup),
            mca: Boolean(ulip.features?.mca),
        },
    };
}

export function useUlipAvailability(): UlipShare {
    return readUlipShare(usePage().props);
}

export function useUlipFeature(feature: UlipFeatureKey): boolean {
    return useUlipAvailability().features[feature] === true;
}
