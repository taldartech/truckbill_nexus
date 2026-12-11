/** PO Global UX certification result ids (stable string enums). */
export const CertificationResult = {
    Passed: 'Passed',
    Failed: 'Failed',
    Partial: 'Partial',
    NotApplicable: 'NotApplicable',
    Blocked: 'Blocked',
} as const;

export type CertificationResultStatus =
    (typeof CertificationResult)[keyof typeof CertificationResult];

export type CertificationCheckResult = {
    id: string;
    status: CertificationResultStatus;
    message?: string;
};

export type CertificationViewportResult = {
    viewport: string;
    status: CertificationResultStatus;
    checks: CertificationCheckResult[];
    evidencePath?: string;
    error?: string;
};

export type CertificationScreenResult = {
    module: string;
    screen: string;
    path: string;
    suite:
        | 'high-frequency'
        | 'route-sweep'
        | 'panel-sweep'
        | 'dynamic-route-sweep'
        | 'framework-self-test';
    viewports: CertificationViewportResult[];
    status: CertificationResultStatus;
    responsiveCertified: boolean;
    finishedAt: string;
};

export type CertificationStatusCounts = Record<
    CertificationResultStatus,
    number
>;

export function emptyStatusCounts(): CertificationStatusCounts {
    return {
        Passed: 0,
        Failed: 0,
        Partial: 0,
        NotApplicable: 0,
        Blocked: 0,
    };
}

export function isHttpFailureStatus(httpStatus: number): boolean {
    return (
        httpStatus === 401 ||
        httpStatus === 403 ||
        httpStatus === 404 ||
        httpStatus === 500 ||
        (httpStatus >= 400 && httpStatus < 600)
    );
}

export function classifyNavigationError(
    message: string,
): CertificationResultStatus {
    const normalized = message.toLowerCase();
    if (normalized.includes('download is starting')) {
        return CertificationResult.NotApplicable;
    }
    if (
        normalized.includes('err_network') ||
        normalized.includes('err_connection') ||
        normalized.includes('err_internet_disconnected') ||
        normalized.includes('ns_error') ||
        normalized.includes('net::') ||
        normalized.includes('timeout')
    ) {
        return CertificationResult.Blocked;
    }

    return CertificationResult.Failed;
}

/**
 * A screen counts toward suite failure when it is not fully Passed / N/A-only ledger row.
 */
export function isScreenSuiteFailure(
    status: CertificationResultStatus,
): boolean {
    return (
        status === CertificationResult.Failed ||
        status === CertificationResult.Partial ||
        status === CertificationResult.Blocked
    );
}

export function isResponsiveCertified(
    status: CertificationResultStatus,
): boolean {
    return status === CertificationResult.Passed;
}

/**
 * Screen is Passed only when every required viewport is Passed.
 * Missing viewport rows => Partial. All viewports NotApplicable => NotApplicable.
 */
export function aggregateScreenStatus(
    viewportResults: CertificationViewportResult[],
    requiredViewportNames: readonly string[],
): CertificationResultStatus {
    if (requiredViewportNames.length === 0) {
        return CertificationResult.Partial;
    }

    const byViewport = new Map(
        viewportResults.map((result) => [result.viewport, result.status]),
    );

    const missing = requiredViewportNames.filter(
        (name) => !byViewport.has(name),
    );
    if (missing.length > 0) {
        return CertificationResult.Partial;
    }

    const statuses = requiredViewportNames.map(
        (name) => byViewport.get(name) ?? CertificationResult.Partial,
    );

    if (statuses.some((status) => status === CertificationResult.Failed)) {
        return CertificationResult.Failed;
    }
    if (statuses.some((status) => status === CertificationResult.Blocked)) {
        return CertificationResult.Blocked;
    }
    if (statuses.some((status) => status === CertificationResult.Partial)) {
        return CertificationResult.Partial;
    }
    if (
        statuses.every((status) => status === CertificationResult.NotApplicable)
    ) {
        return CertificationResult.NotApplicable;
    }
    if (statuses.every((status) => status === CertificationResult.Passed)) {
        return CertificationResult.Passed;
    }

    return CertificationResult.Partial;
}

export function aggregateCheckStatus(
    checks: CertificationCheckResult[],
): CertificationResultStatus {
    if (checks.length === 0) {
        return CertificationResult.Partial;
    }
    if (checks.some((check) => check.status === CertificationResult.Failed)) {
        return CertificationResult.Failed;
    }
    if (checks.some((check) => check.status === CertificationResult.Blocked)) {
        return CertificationResult.Blocked;
    }
    if (
        checks.every(
            (check) => check.status === CertificationResult.NotApplicable,
        )
    ) {
        return CertificationResult.NotApplicable;
    }
    if (checks.every((check) => check.status === CertificationResult.Passed)) {
        return CertificationResult.Passed;
    }

    return CertificationResult.Partial;
}

export function summarizeScreens(
    screens: Array<Pick<CertificationScreenResult, 'status'>>,
): CertificationStatusCounts {
    const counts = emptyStatusCounts();
    for (const screen of screens) {
        counts[screen.status] += 1;
    }

    return counts;
}

export function computeSuitePass(counts: CertificationStatusCounts): boolean {
    return counts.Failed === 0 && counts.Partial === 0 && counts.Blocked === 0;
}
