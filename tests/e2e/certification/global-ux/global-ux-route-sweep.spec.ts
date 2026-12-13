import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { loginAndEnterBrokerBranch } from '../../fixtures/broker-workflow';
import { certifyRouteLayout } from './certify-route';
import { isScreenSuiteFailure } from './certification-status';
import { CertificationResultsWriter } from './results-writer';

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

    test('branch-static GET routes — representative viewports', async ({
        page,
    }) => {
        test.setTimeout(14_400_000);
        const inventory = loadInventory();
        const routes = inventory.routes.filter(
            (route) => route.sweepTier === 'branch-static',
        );
        expect(routes.length).toBeGreaterThan(20);

        await loginAndEnterBrokerBranch(page);

        const useFullMatrix =
            process.env.GLOBAL_UX_ROUTE_SWEEP_FULL_VIEWPORTS === '1';
        const failures: string[] = [];
        try {
            for (const route of routes) {
                await certifyRouteLayout(
                    page,
                    resultsWriter,
                    route.path,
                    route.module,
                    {
                        routeSweepViewports: {
                            useFullCertificationViewports: useFullMatrix,
                        },
                    },
                );
            }
        } finally {
            const summary = resultsWriter.finalize();
            for (const screen of summary.screens) {
                if (isScreenSuiteFailure(screen.status)) {
                    failures.push(`${screen.path} (${screen.status})`);
                }
            }
        }

        expect(
            failures,
            `route sweep failures: ${failures.slice(0, 15).join(', ')}`,
        ).toEqual([]);
    });
});
