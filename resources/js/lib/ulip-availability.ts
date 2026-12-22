import { usePage } from '@inertiajs/react';
import type { UlipFeatureKey, UlipShare } from '@/types/ulip';

type PageWithUlip = {
    ulip?: UlipShare | null;
};

const DISABLED: UlipShare = {
    enabled: false,
    features: {
        gstin_lookup: false,
        echallan_lookup: false,
        mca: false,
        vahan_lookup: false,
        vahan_chassis_lookup: false,
        tgvahan_lookup: false,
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
            echallan_lookup: Boolean(ulip.features?.echallan_lookup),
            mca: Boolean(ulip.features?.mca),
            vahan_lookup: Boolean(ulip.features?.vahan_lookup),
            vahan_chassis_lookup: Boolean(ulip.features?.vahan_chassis_lookup),
            tgvahan_lookup: Boolean(ulip.features?.tgvahan_lookup),
        },
    };
}

export function useUlipAvailability(): UlipShare {
    return readUlipShare(usePage().props);
}

export function useUlipFeature(feature: UlipFeatureKey): boolean {
    return useUlipAvailability().features[feature] === true;
}
