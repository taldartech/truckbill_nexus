import { expect, test, type Page } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { loginAs } from '../../fixtures/auth';
import { DEMO_OWNER_EMAIL } from '../../fixtures/demo-workspace';
import {
    companyContextUrl,
    postWorkspaceContext,
} from '../../fixtures/owner-global-panel';
import { loadBrokerJourneyCompanyId } from './fixtures/load-broker-journey';
import { certifyRouteLayout } from './certify-route';
import { isScreenSuiteFailure } from './certification-status';
import { CertificationResultsWriter } from './results-writer';

type RouteInventory = {
    routes: Array<{
        path: string;
        module: string;
        sweepTier: string;
    }>;
};

const inventoryPath = path.resolve(
    path.dirname(fileURLToPath(import.meta.url)),
    'route-inventory.json',
);

/** Canonical /management owner panel leaves (legacy /owner/* URLs 301 away). */
const OWNER_PANEL_PATHS: Array<{ path: string; module: string }> = [
    { path: '/management/companies', module: 'owner' },
    { path: '/management/branches', module: 'owner' },
    { path: '/management/users', module: 'owner' },
    { path: '/management/subscriptions', module: 'owner' },
    { path: '/management/support/tickets', module: 'owner' },
    { path: '/management/company/settings', module: 'owner' },
    { path: '/management/audit', module: 'owner' },
    { path: '/management/print-configuration', module: 'owner' },
    { path: '/management/subscription', module: 'owner' },
    { path: '/management/subscription/credits', module: 'owner' },
    { path: '/management/subscription/invoices', module: 'owner' },
    { path: '/management/subscription/payments', module: 'owner' },
    { path: '/management/subscription/purchase', module: 'owner' },
    { path: '/management/company/audit', module: 'owner' },
    { path: '/management/company/branches', module: 'owner' },
    { path: '/management/company/users', module: 'owner' },
    { path: '/settings/profile', module: 'owner' },
    { path: '/settings/security', module: 'owner' },
    { path: '/settings/appearance', module: 'owner' },
    { path: '/notifications', module: 'owner' },
    { path: '/workspace', module: 'owner' },
    { path: '/dashboard', module: 'owner' },
];

const SUPER_ADMIN = 'sa.demo.lifecycle@demo.test';

function loadInventory(): RouteInventory {
    return JSON.parse(fs.readFileSync(inventoryPath, 'utf8')) as RouteInventory;
}

function demoPassword(): string {
    return process.env.LOCAL_DEMO_PASSWORD ?? '';
}

let resultsWriter: CertificationResultsWriter;

test.describe('Global UX certification — admin / owner panel sweep', () => {
    test.beforeAll(() => {
        resultsWriter = new CertificationResultsWriter('panel-sweep');
    });

    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
        test.skip(
            demoPassword() === '',
            'Set LOCAL_DEMO_PASSWORD to authenticate demo personas.',
        );
    });

    async function runTargets(
        page: Page,
        targets: Array<{ path: string; module: string }>,
    ): Promise<string[]> {
        const failures: string[] = [];
        const useFullMatrix =
            process.env.GLOBAL_UX_ROUTE_SWEEP_FULL_VIEWPORTS === '1';
        for (const target of targets) {
            const status = await certifyRouteLayout(
                page,
                resultsWriter,
                target.path,
                target.module,
                {
                    suite: 'panel-sweep',
                    routeSweepViewports: {
                        useFullCertificationViewports: useFullMatrix,
                    },
                },
            );
            if (isScreenSuiteFailure(status)) {
                failures.push(`${target.path} (${status})`);
            }
        }

        return failures;
    }

    test('admin-static GET routes — representative viewports', async ({
        page,
    }) => {
        test.setTimeout(7_200_000);
        const inventory = loadInventory();
        const routes = inventory.routes
            .filter((route) => route.sweepTier === 'admin-static')
            .map((route) => ({
                path: route.path,
                module: route.module,
            }));
        expect(routes.length).toBeGreaterThan(10);

        await loginAs(page, SUPER_ADMIN, demoPassword());

        const failures = await runTargets(page, routes);
        resultsWriter.finalize();

        expect(
            failures,
            `admin panel sweep failures: ${failures.slice(0, 10).join(', ')}`,
        ).toEqual([]);
    });

    test('owner panel leaves — representative viewports', async ({ page }) => {
        test.setTimeout(3_600_000);

        await loginAs(page, DEMO_OWNER_EMAIL, demoPassword());
        const companyId = loadBrokerJourneyCompanyId();
        await postWorkspaceContext(
            page,
            companyContextUrl(companyId),
            '/management',
        );

        const failures = await runTargets(page, OWNER_PANEL_PATHS);
        resultsWriter.finalize();

        expect(
            failures,
            `owner panel sweep failures: ${failures.join(', ')}`,
        ).toEqual([]);
    });
});
