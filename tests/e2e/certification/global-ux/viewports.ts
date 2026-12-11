export type ViewportPreset = {
    name: string;
    width: number;
    height: number;
};

/**
 * Full matrix for high-frequency / complex operational families (PO viewport list).
 */
export const FULL_VIEWPORT_MATRIX: readonly ViewportPreset[] = [
    { name: 'desktop-1920x1080', width: 1920, height: 1080 },
    { name: 'laptop-1536x864', width: 1536, height: 864 },
    { name: 'laptop-1440x900', width: 1440, height: 900 },
    { name: 'laptop-1366x768', width: 1366, height: 768 },
    { name: 'laptop-1280x720', width: 1280, height: 720 },
    { name: 'tablet-1024x768', width: 1024, height: 768 },
    { name: 'tablet-768x1024', width: 768, height: 1024 },
    { name: 'mobile-430x932', width: 430, height: 932 },
    { name: 'mobile-390x844', width: 390, height: 844 },
    { name: 'mobile-360x800', width: 360, height: 800 },
] as const;

/** Alias used by specs that run the full PO viewport matrix. */
export const CERTIFICATION_VIEWPORTS: readonly ViewportPreset[] =
    FULL_VIEWPORT_MATRIX;

export type RouteSweepViewportOptions = {
    /** When true, route/panel sweeps use the full 10-viewport matrix. */
    useFullCertificationViewports?: boolean;
};

export function resolveRouteSweepViewports(
    options?: RouteSweepViewportOptions,
): readonly ViewportPreset[] {
    if (options?.useFullCertificationViewports) {
        return CERTIFICATION_VIEWPORTS;
    }

    return ROUTE_SWEEP_VIEWPORTS;
}

/** Representative subset for broad static route sweeps (keeps CI time bounded). */
export const ROUTE_SWEEP_VIEWPORTS: readonly ViewportPreset[] = [
    { name: 'mobile-390x844', width: 390, height: 844 },
    { name: 'tablet-1024x768', width: 1024, height: 768 },
    { name: 'desktop-1920x1080', width: 1920, height: 1080 },
] as const;
