import { type Page } from '@playwright/test';
import { certifyRouteLayout } from './certify-route';
import {
    CertificationResult,
    type CertificationResultStatus,
} from './certification-status';
import type { RouteFixtureEntry } from './fixtures/load-route-fixtures';
import type { CertificationResultsWriter } from './results-writer';
import {
    resolveRouteSweepViewports,
    type RouteSweepViewportOptions,
} from './viewports';

export async function certifyRouteFixtureEntry(
    page: Page | null,
    resultsWriter: CertificationResultsWriter,
    entry: RouteFixtureEntry,
    options?: {
        routeSweepViewports?: RouteSweepViewportOptions;
    },
): Promise<CertificationResultStatus> {
    const viewports = resolveRouteSweepViewports(options?.routeSweepViewports);
    const screenId =
        entry.fixtureId.replace(/[^a-zA-Z0-9.-]+/g, '-') || 'dynamic';

    if (entry.resolution === 'not-applicable') {
        resultsWriter.recordScreen({
            module: entry.module,
            screen: screenId,
            path: entry.routeTemplate,
            suite: 'dynamic-route-sweep',
            status: CertificationResult.NotApplicable,
            requiredViewports: viewports.map((viewport) => viewport.name),
            viewports: viewports.map((viewport) => ({
                viewport: viewport.name,
                status: CertificationResult.NotApplicable,
                checks: [
                    {
                        id: 'fixture',
                        status: CertificationResult.NotApplicable,
                        message:
                            entry.blockedReason ??
                            'Route classified not applicable for layout sweep',
                    },
                ],
            })),
        });

        return CertificationResult.NotApplicable;
    }

    if (entry.resolution === 'blocked' || !entry.resolvedPath) {
        resultsWriter.recordScreen({
            module: entry.module,
            screen: screenId,
            path: entry.routeTemplate,
            suite: 'dynamic-route-sweep',
            status: CertificationResult.Blocked,
            requiredViewports: viewports.map((viewport) => viewport.name),
            viewports: viewports.map((viewport) => ({
                viewport: viewport.name,
                status: CertificationResult.Blocked,
                checks: [
                    {
                        id: 'fixture',
                        status: CertificationResult.Blocked,
                        message:
                            entry.blockedReason ??
                            'No resolved demo fixture for this route template',
                    },
                ],
            })),
        });

        return CertificationResult.Blocked;
    }

    if (page === null) {
        throw new Error(
            `Resolved route ${entry.resolvedPath} requires a Playwright page.`,
        );
    }

    return certifyRouteLayout(
        page,
        resultsWriter,
        entry.resolvedPath,
        entry.module,
        {
            suite: 'dynamic-route-sweep',
            routeSweepViewports: options?.routeSweepViewports,
        },
    );
}
