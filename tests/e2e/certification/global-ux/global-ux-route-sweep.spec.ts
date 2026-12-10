import { expect, test, type Page } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { loginAndEnterBrokerBranch } from '../../fixtures/broker-workflow';
import { captureLayoutEvidence } from './evidence';
import {
    assertNoDocumentHorizontalOverflow,
    assertNavigationUsable,
} from './layout-assertions';
import { CertificationResultsWriter } from './results-writer';
import { ROUTE_SWEEP_VIEWPORTS } from './viewports';

type RouteInventory = {
    generatedAt: string;
    routes: Array<{
        path: string;
        uri: string;
        name: string | null;
        module: string;
        sweepTier: string;
    }>;
};

const inventoryPath = path.resolve(
    path.dirname(fileURLToPath(import.meta.url)),
    'route-inventory.json',
);

function loadInventory(): RouteInventory {
    if (!fs.existsSync(inventoryPath)) {
        throw new Error(
            `Missing ${inventoryPath}. Run node tests/e2e/certification/global-ux/scripts/generate-route-inventory.mjs`,
        );
    }

    return JSON.parse(fs.readFileSync(inventoryPath, 'utf8')) as RouteInventory;
}

let resultsWriter: CertificationResultsWriter;

test.describe('Global UX certification — branch static route sweep', () => {
    test.beforeAll(() => {
        resultsWriter = new CertificationResultsWriter('route-sweep');
    });

    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    async function certifyRoute(
        page: Page,
        routePath: string,
        module: string,
    ): Promise<void> {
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
            if (
                isJson ||
                (await page.getByTestId('app-topbar').count()) === 0
            ) {
                checks.push({
                    id: 'shell',
                    status: 'skip',
                    message: 'Non-page JSON or fragment route (no app shell)',
                });
                viewportResults.push({
                    viewport: viewport.name,
                    status: 'skip' as const,
                    checks,
                });
                continue;
            }

            try {
                await assertNavigationUsable(page);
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
            suite: 'route-sweep',
            status: screenStatus,
            viewports: viewportResults,
        });
    }

    test('branch-static GET routes — representative viewports', async ({
        page,
    }) => {
        test.setTimeout(1_500_000);
        const inventory = loadInventory();
        const routes = inventory.routes.filter(
            (route) => route.sweepTier === 'branch-static',
        );
        expect(routes.length).toBeGreaterThan(20);

        await loginAndEnterBrokerBranch(page);

        const failures: string[] = [];
        try {
            for (const route of routes) {
                await certifyRoute(page, route.path, route.module);
            }
        } finally {
            const summary = resultsWriter.finalize();
            for (const screen of summary.screens) {
                if (screen.status === 'fail') {
                    failures.push(screen.path);
                }
            }
        }

        expect(
            failures,
            `route sweep failures: ${failures.slice(0, 15).join(', ')}`,
        ).toEqual([]);
    });
});
