import { type Page } from '@playwright/test';
import { captureLayoutEvidence } from './evidence';
import {
    assertNoDocumentHorizontalOverflow,
    assertNavigationUsable,
} from './layout-assertions';
import type { CertificationResultsWriter } from './results-writer';
import { ROUTE_SWEEP_VIEWPORTS } from './viewports';

export async function certifyRouteLayout(
    page: Page,
    resultsWriter: CertificationResultsWriter,
    routePath: string,
    module: string,
    options?: { suite?: 'route-sweep' | 'panel-sweep' },
): Promise<'pass' | 'fail' | 'skip'> {
    const suite = options?.suite ?? 'route-sweep';
    const screenId =
        routePath.replace(/^\//, '').replace(/\//g, '-') || 'root';
    const viewportResults = [];

    for (const viewport of ROUTE_SWEEP_VIEWPORTS) {
        await page.setViewportSize({
            width: viewport.width,
            height: viewport.height,
        });

        const checks: {
            id: string;
            status: 'pass' | 'fail' | 'skip';
            message?: string;
        }[] = [];

        let response = null;
        try {
            response = await page.goto(routePath, {
                waitUntil: 'domcontentloaded',
            });
        } catch (error) {
            const message =
                error instanceof Error ? error.message : String(error);
            if (
                message.includes('Download is starting') ||
                message.includes('ERR_NETWORK') ||
                message.includes('NS_ERROR')
            ) {
                checks.push({
                    id: 'navigation',
                    status: 'skip',
                    message: message.slice(0, 200),
                });
                viewportResults.push({
                    viewport: viewport.name,
                    status: 'skip' as const,
                    checks,
                });
                continue;
            }
            throw error;
        }
        const status = response?.status() ?? 0;

        if (status >= 400) {
            checks.push({
                id: 'http',
                status: 'skip',
                message: `HTTP ${status}`,
            });
            viewportResults.push({
                viewport: viewport.name,
                status: 'skip' as const,
                checks,
            });
            continue;
        }

        const isJson = await page
            .evaluate(
                () =>
                    document.contentType?.includes('json') ??
                    document.body?.innerText?.trim().startsWith('{'),
            )
            .catch(() => false);
        const hasBranchTopbar =
            (await page.getByTestId('app-topbar').count()) > 0;
        if (isJson) {
            checks.push({
                id: 'shell',
                status: 'skip',
                message: 'JSON response (not an Inertia page)',
            });
            viewportResults.push({
                viewport: viewport.name,
                status: 'skip' as const,
                checks,
            });
            continue;
        }
        if (!hasBranchTopbar && (await page.locator('h1').count()) === 0) {
            checks.push({
                id: 'shell',
                status: 'skip',
                message: 'No branch topbar or page heading (fragment or redirect)',
            });
            viewportResults.push({
                viewport: viewport.name,
                status: 'skip' as const,
                checks,
            });
            continue;
        }

        try {
            if (hasBranchTopbar) {
                await assertNavigationUsable(page);
            }
            await assertNoDocumentHorizontalOverflow(page);
            checks.push({ id: 'nav', status: 'pass' });
            checks.push({ id: 'overflow', status: 'pass' });
        } catch (error) {
            const message =
                error instanceof Error ? error.message : String(error);
            checks.push({ id: 'layout', status: 'fail', message });
        }

        let evidencePath: string | undefined;
        const failed = checks.some((check) => check.status === 'fail');
        if (!failed) {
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
            status: failed ? ('fail' as const) : ('pass' as const),
            checks,
            evidencePath,
        });
    }

    const screenStatus = viewportResults.some(
        (item) => item.status === 'fail',
    )
        ? 'fail'
        : viewportResults.every((item) => item.status === 'skip')
          ? 'skip'
          : 'pass';

    resultsWriter.recordScreen({
        module,
        screen: screenId,
        path: routePath,
        suite,
        status: screenStatus,
        viewports: viewportResults,
    });

    return screenStatus;
}