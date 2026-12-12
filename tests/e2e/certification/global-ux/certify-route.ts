import { type Page } from '@playwright/test';
import {
    classifyNavigationThrownError,
    classifyPageSurfaceAfterNavigation,
} from './certify-page-surface';
import {
    aggregateScreenStatus,
    CertificationResult,
    type CertificationCheckResult,
    type CertificationResultStatus,
    isResponsiveCertified,
} from './certification-status';
import { captureLayoutEvidence } from './evidence';
import {
    assertNavigationUsable,
    assertNoDocumentHorizontalOverflow,
    type LayoutAssertionOptions,
} from './layout-assertions';
import type { CertificationResultsWriter } from './results-writer';
import {
    resolveRouteSweepViewports,
    type RouteSweepViewportOptions,
    type ViewportPreset,
} from './viewports';

export type CertifyRouteLayoutOptions = {
    suite?:
        | 'route-sweep'
        | 'panel-sweep'
        | 'dynamic-route-sweep'
        | 'framework-self-test';
    viewports?: readonly ViewportPreset[];
    routeSweepViewports?: RouteSweepViewportOptions;
    layout?: LayoutAssertionOptions;
};

export async function certifyRouteLayout(
    page: Page,
    resultsWriter: CertificationResultsWriter,
    routePath: string,
    module: string,
    options?: CertifyRouteLayoutOptions,
): Promise<CertificationResultStatus> {
    const suite = options?.suite ?? 'route-sweep';
    const screenId = routePath.replace(/^\//, '').replace(/\//g, '-') || 'root';
    const viewports =
        options?.viewports ??
        resolveRouteSweepViewports(options?.routeSweepViewports);
    const viewportResults = [];

    for (const viewport of viewports) {
        await page.setViewportSize({
            width: viewport.width,
            height: viewport.height,
        });

        let checks: CertificationCheckResult[] = [];
        let viewportStatus: CertificationResultStatus;

        try {
            const response = await page.goto(routePath, {
                waitUntil: 'domcontentloaded',
            });
            const httpStatus = response?.status() ?? 0;
            const surface = await classifyPageSurfaceAfterNavigation(
                page,
                routePath,
                httpStatus,
            );
            checks = [...surface.checks];

            if (surface.skipLayoutAssertions) {
                viewportStatus = surface.status;
            } else {
                try {
                    const hasTopbar =
                        (await page.getByTestId('app-topbar').count()) > 0;
                    if (hasTopbar) {
                        await assertNavigationUsable(page, {
                            requireTopbar: options?.layout?.requireTopbar,
                        });
                    }
                    await assertNoDocumentHorizontalOverflow(page);
                    checks.push({
                        id: 'nav',
                        status: CertificationResult.Passed,
                    });
                    checks.push({
                        id: 'overflow',
                        status: CertificationResult.Passed,
                    });
                    viewportStatus = CertificationResult.Passed;
                } catch (error) {
                    const message =
                        error instanceof Error ? error.message : String(error);
                    checks.push({
                        id: 'layout',
                        status: CertificationResult.Failed,
                        message,
                    });
                    viewportStatus = CertificationResult.Failed;
                }
            }
        } catch (error) {
            const surface = classifyNavigationThrownError(error);
            checks = surface.checks;
            viewportStatus = surface.status;
        }

        let evidencePath: string | undefined;
        if (viewportStatus === CertificationResult.Passed) {
            evidencePath = await captureLayoutEvidence(
                page,
                module,
                screenId,
                viewport.name,
                { fullPage: false },
            );
        }

        viewportResults.push({
            viewport: viewport.name,
            status: viewportStatus,
            checks,
            evidencePath,
        });
    }

    const requiredViewportNames = viewports.map((viewport) => viewport.name);
    const screenStatus = aggregateScreenStatus(
        viewportResults,
        requiredViewportNames,
    );

    resultsWriter.recordScreen({
        module,
        screen: screenId,
        path: routePath,
        suite,
        viewports: viewportResults,
        status: screenStatus,
        requiredViewports: requiredViewportNames,
    });

    return screenStatus;
}

export { isResponsiveCertified };
