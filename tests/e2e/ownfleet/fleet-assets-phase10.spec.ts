import { expect, test, type Page } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import {
    ensureDemoFleetAssetsWorkspace,
    syncE2eOdometerFromDemoFleet,
} from '../fixtures/fleet-assets-workflow';
import { loginAndEnterOwnFleetBranch } from '../fixtures/ownfleet-workflow';

const evidenceDir = path.resolve(
    process.cwd(),
    'storage/app/e2e/phase10-fleet-assets',
);

async function capture(page: Page, name: string): Promise<void> {
    fs.mkdirSync(evidenceDir, { recursive: true });
    await page.screenshot({
        path: path.join(evidenceDir, `${name}.png`),
        fullPage: true,
    });
}

async function expectFleetPage(
    page: Page,
    marker: string | RegExp,
): Promise<void> {
    await expect(page.getByText(marker).first()).toBeVisible({
        timeout: 20_000,
    });
    await expect(page.getByText(/Module Not Included/i)).toHaveCount(0);
}

test.describe('Phase 10 OwnFleet Assets workspace', () => {
    test.beforeAll(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
        ensureDemoFleetAssetsWorkspace();
        syncE2eOdometerFromDemoFleet();
    });

    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('navigates vehicle documents, tyres, batteries, maintenance, job cards, inventory and reports', async ({
        page,
    }) => {
        test.setTimeout(300_000);
        await loginAndEnterOwnFleetBranch(page);

        const journeys: Array<{
            path: string;
            marker: string | RegExp;
            shot: string;
        }> = [
            {
                path: '/fleet/documents',
                marker: /Vehicle Documents/i,
                shot: 'vehicle-documents',
            },
            {
                path: '/fleet/tyres',
                marker: /Physical Tyre Register|Tyre Management|Register Tyre/i,
                shot: 'tyre-management',
            },
            {
                path: '/fleet/batteries',
                marker: /Battery Register|Battery Management|Register Battery/i,
                shot: 'battery-management',
            },
            {
                path: '/fleet/maintenance',
                marker: /Maintenance Register|Maintenance & Breakdown/i,
                shot: 'maintenance-register',
            },
            {
                path: '/fleet/service-schedules',
                marker: /Service Schedules|Preventive Service/i,
                shot: 'service-schedules',
            },
            {
                path: '/fleet/job-cards',
                marker: /Job Card Register|Job Cards/i,
                shot: 'job-cards',
            },
            {
                path: '/fleet/workshops',
                marker: /Workshop Register|Workshops/i,
                shot: 'workshops',
            },
            {
                path: '/fleet/spare-parts',
                marker: /Spare Parts/i,
                shot: 'spare-parts',
            },
            {
                path: '/fleet/stores',
                marker: /Fleet Stores|Stores/i,
                shot: 'stores',
            },
            {
                path: '/fleet/purchases',
                marker: /Purchase Register|Purchases/i,
                shot: 'purchase-register',
            },
            {
                path: '/fleet/stock-register',
                marker: /Stock Register/i,
                shot: 'stock-register',
            },
            {
                path: '/fleet/stock-transfers',
                marker: /Stock Transfer/i,
                shot: 'stock-transfers',
            },
            {
                path: '/fleet/stock-adjustments',
                marker: /Stock Adjustment/i,
                shot: 'stock-adjustments',
            },
            {
                path: '/fleet/reports?report=vehicle_costs',
                marker: /Vehicle Operating Cost|Fleet Reports/i,
                shot: 'fleet-reports-vehicle-costs',
            },
            {
                path: '/fleet/reports?report=inventory',
                marker: /Inventory Valuation|Fleet Reports|Low Stock/i,
                shot: 'fleet-reports-inventory',
            },
        ];

        for (const journey of journeys) {
            await page.goto(journey.path, { waitUntil: 'networkidle' });
            await expectFleetPage(page, journey.marker);
            await capture(page, journey.shot);
        }

        await page.goto('/vehicles', { waitUntil: 'networkidle' });
        const vehicleLink = page
            .locator('a[href*="/vehicles/"]')
            .filter({ hasNotText: /Create|New/i })
            .first();
        if (await vehicleLink.isVisible().catch(() => false)) {
            await vehicleLink.click();
            await expect(
                page.getByText(/Vehicle|Registration/i).first(),
            ).toBeVisible({ timeout: 15_000 });
            await capture(page, 'vehicle-asset-overview');

            for (const tab of [
                'Documents',
                'Tyres',
                'Batteries',
                'Maintenance',
                'Expenses',
                'Asset History',
            ]) {
                const tabButton = page
                    .getByRole('tab', { name: tab })
                    .or(page.getByRole('link', { name: tab }));
                if (
                    await tabButton
                        .first()
                        .isVisible()
                        .catch(() => false)
                ) {
                    await tabButton.first().click();
                    await page.waitForTimeout(400);
                    await capture(
                        page,
                        `vehicle-tab-${tab.toLowerCase().replace(/\s+/g, '-')}`,
                    );
                }
            }
        }
    });
});
