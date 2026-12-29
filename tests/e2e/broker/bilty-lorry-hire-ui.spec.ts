import { expect, test, type Page } from '@playwright/test';
import {
    createBrokerLrViaUi,
    loginAndEnterBrokerBranch,
    selectMarketVehicle,
} from '../fixtures/broker-workflow';

const VIEWPORTS = [
    { name: '1920x1080', width: 1920, height: 1080 },
    { name: '1440x900', width: 1440, height: 900 },
    { name: '1366x768', width: 1366, height: 768 },
    { name: '1280x800', width: 1280, height: 800 },
    { name: '1024x768', width: 1024, height: 768 },
    { name: '768x1024', width: 768, height: 1024 },
    { name: '390x844', width: 390, height: 844 },
] as const;

async function capture(
    page: Page,
    label: string,
    viewport: (typeof VIEWPORTS)[number],
): Promise<void> {
    await page.setViewportSize({
        width: viewport.width,
        height: viewport.height,
    });
    await page.waitForTimeout(250);
    await page.screenshot({
        path: `storage/visual-certification/bilty-lorry-hire/${label}-${viewport.name}.png`,
        fullPage: true,
    });
}

async function assertNoPageHorizontalOverflow(page: Page): Promise<void> {
    const overflow = await page.evaluate(() => {
        const doc = document.documentElement;
        return {
            scrollWidth: doc.scrollWidth,
            clientWidth: doc.clientWidth,
        };
    });
    expect(
        overflow.scrollWidth,
        `page scrollWidth ${overflow.scrollWidth} vs clientWidth ${overflow.clientWidth}`,
    ).toBeLessThanOrEqual(overflow.clientWidth + 2);
}

test.describe('Bilty UI + Lorry Hire financial workflow', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('journey A — readable Bilty Register and action buttons', async ({
        page,
    }) => {
        test.setTimeout(180_000);
        await loginAndEnterBrokerBranch(page);
        await page.goto('/lorry-receipts');
        await expect(
            page.getByRole('heading', { name: 'Bilty Register' }),
        ).toBeVisible();
        await expect(
            page.getByRole('columnheader', { name: 'Bilty Number' }),
        ).toBeVisible();
        await expect(
            page.getByRole('columnheader', { name: 'Truck' }),
        ).toBeVisible();
        await expect(
            page.getByRole('columnheader', { name: 'Action' }),
        ).toBeVisible();
        await assertNoPageHorizontalOverflow(page);

        for (const viewport of VIEWPORTS) {
            await capture(page, 'bilty-register', viewport);
            await assertNoPageHorizontalOverflow(page);
        }
    });

    test('journey B/C — optional goods description + independent transporter freight', async ({
        page,
    }) => {
        test.setTimeout(360_000);
        await loginAndEnterBrokerBranch(page);

        await page.goto('/lorry-receipts/create');
        await expect(
            page.getByRole('heading', {
                name: /Add New Good Receipt \(Bilty\)|Create Bilty/i,
            }),
        ).toBeVisible();
        await expect(page.getByText('Goods Description')).toHaveCount(0);
        await capture(page, 'bilty-create-truck-first', VIEWPORTS[0]);

        await selectMarketVehicle(page);
        await expect(page.getByText('Goods Description').first()).toBeVisible();
        await expect(page.getByText('Rate*').first()).toBeVisible();
        await expect(
            page.getByText('Goods Description').first(),
        ).not.toContainText('*');
        await expect(page.getByText('Wt./Unit (MT)').first()).toBeVisible();
        await expect(
            page.getByText('Actual Weight (MT)').first(),
        ).toBeVisible();
        await expect(
            page.getByText('Charged Weight (MT)').first(),
        ).toBeVisible();
        await expect(page.getByRole('button', { name: 'Remove' })).toHaveCount(
            0,
        );
        await capture(page, 'bilty-create-goods', VIEWPORTS[0]);
        await capture(page, 'bilty-create-goods', VIEWPORTS[6]);

        const lr = await createBrokerLrViaUi(page, '');
        expect(lr.lrNumber).toBeTruthy();

        await page.goto(lr.lrPath);
        // Broker detail labels Loading/Unloading from party-derived route.
        await expect(page.getByText('Loading', { exact: true })).toBeVisible({
            timeout: 10_000,
        });
        await expect(
            page.getByText('Unloading', { exact: true }),
        ).toBeVisible();
        await expect(page.getByText(/Customer/i).first()).toBeVisible();
        await capture(page, 'bilty-parties-route', VIEWPORTS[0]);

        await page
            .getByRole('link', { name: /Create Lorry Hire|Manage Lorry Hire/i })
            .first()
            .click();
        await expect(
            page.getByRole('heading', { name: /Add New Good Hire/i }),
        ).toBeVisible({ timeout: 15_000 });
        await page.locator('#rate_type_0').selectOption('per_charged_weight');
        // Loading/charged weight is inherited read-only from Bilty (8.000 MT).
        await expect(
            page.getByText('Charged Weight', { exact: true }).first(),
        ).toBeVisible();
        await expect(page.locator('#loading_weight_0')).toHaveCount(0);
        // ₹7500/MT × inherited 8 MT charged weight = ₹60000.
        await page.locator('#rate_0').fill('7500');
        await expect(
            page.getByText(/TR Freight|Balance|Hire Charges/i).first(),
        ).toBeVisible();
        await expect(page.getByText(/60,?000\.00/).first()).toBeVisible({
            timeout: 5_000,
        });
        await capture(page, 'lorry-hire-create', VIEWPORTS[0]);
        await capture(page, 'lorry-hire-create', VIEWPORTS[6]);

        await page.getByRole('button', { name: 'Create Lorry Hire' }).click();
        await expect(
            page.getByRole('heading', { name: 'Confirm Lorry Hire' }),
        ).toBeVisible({ timeout: 5_000 });
        await page
            .getByRole('dialog')
            .getByRole('button', { name: 'Confirm & Create' })
            .click();
        await expect(page).toHaveURL(/\/broker\/lorry-hires\/[0-9a-f-]+$/, {
            timeout: 30_000,
        });

        await expect(page.getByText(/60,?000\.00/).first()).toBeVisible();
        await expect(
            page.getByText(/58,?800\.00|60,?000\.00/).first(),
        ).toBeVisible();
        await expect(
            page.getByText(/Per Charged Weight/i).first(),
        ).toBeVisible();
        await capture(page, 'lorry-hire-detail', VIEWPORTS[0]);
        await capture(page, 'lorry-hire-detail', VIEWPORTS[3]);

        await page.goto('/lorry-receipts');
        await expect(
            page
                .getByRole('table')
                .getByText(lr.lrNumber!, { exact: true })
                .first(),
        ).toBeVisible();
    });
});
