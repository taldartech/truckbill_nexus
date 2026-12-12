import type { Page } from '@playwright/test';
import {
    CertificationResult,
    type CertificationCheckResult,
    type CertificationResultStatus,
    classifyNavigationError,
    isHttpFailureStatus,
} from './certification-status';
import {
    evaluateScreenIdentity,
    hasInertiaShellMarkers,
} from './screen-identity';

export type SurfaceClassification = {
    status: CertificationResultStatus;
    checks: CertificationCheckResult[];
    skipLayoutAssertions: boolean;
};

export async function classifyPageSurfaceAfterNavigation(
    page: Page,
    expectedRoutePath: string,
    httpStatus: number,
): Promise<SurfaceClassification> {
    const checks: CertificationCheckResult[] = [];

    if (isHttpFailureStatus(httpStatus)) {
        checks.push({
            id: 'http',
            status: CertificationResult.Failed,
            message: `HTTP ${httpStatus}`,
        });

        return {
            status: CertificationResult.Failed,
            checks,
            skipLayoutAssertions: true,
        };
    }

    const identityFailure = evaluateScreenIdentity(
        expectedRoutePath,
        page.url(),
    );
    if (identityFailure) {
        checks.push({
            id: 'screen-identity',
            status: CertificationResult.Failed,
            message: identityFailure.message,
        });

        return {
            status: CertificationResult.Failed,
            checks,
            skipLayoutAssertions: true,
        };
    }

    const isJson = await page
        .evaluate(() => {
            const contentType = document.contentType ?? '';
            if (contentType.includes('json')) {
                return true;
            }
            const text = document.body?.innerText?.trim() ?? '';

            return text.startsWith('{') || text.startsWith('[');
        })
        .catch(() => false);

    if (isJson) {
        checks.push({
            id: 'surface',
            status: CertificationResult.NotApplicable,
            message: 'JSON response (not an Inertia page)',
        });

        return {
            status: CertificationResult.NotApplicable,
            checks,
            skipLayoutAssertions: true,
        };
    }

    const hasBranchTopbar = (await page.getByTestId('app-topbar').count()) > 0;
    const headingCount = await page.locator('h1').count();

    if (!hasInertiaShellMarkers(hasBranchTopbar, headingCount)) {
        checks.push({
            id: 'surface',
            status: CertificationResult.NotApplicable,
            message:
                'No branch shell or page heading (fragment or non-layout response)',
        });

        return {
            status: CertificationResult.NotApplicable,
            checks,
            skipLayoutAssertions: true,
        };
    }

    return {
        status: CertificationResult.Passed,
        checks: [],
        skipLayoutAssertions: false,
    };
}

export function classifyNavigationThrownError(
    error: unknown,
): SurfaceClassification {
    const message = error instanceof Error ? error.message : String(error);
    const status = classifyNavigationError(message);
    const checks: CertificationCheckResult[] = [
        {
            id: 'navigation',
            status,
            message: message.slice(0, 240),
        },
    ];

    return {
        status,
        checks,
        skipLayoutAssertions: true,
    };
}
