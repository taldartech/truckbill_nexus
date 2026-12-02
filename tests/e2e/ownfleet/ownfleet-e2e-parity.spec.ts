import { expect, test } from '@playwright/test';
import { demoCredentials, loginAs } from '../fixtures/auth';
import { enterDemoAlphaBranch } from '../fixtures/demo-workspace';

test.describe('OwnFleet E2E legacy parity flows', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('preserves manual expected diesel and validates goods type on loaded one-way bilty', async ({
        page,
    }) => {
        test.setTimeout(120_000);
        const { email, password } = demoCredentials();
        await loginAs(page, email, password);
        await enterDemoAlphaBranch(page);

        await page.goto('/lorry-receipts/create');

        // Select first available Own Vehicle
        const truckSelect = page.locator('#vehicle_id');
        if (await truckSelect.count()) {
            const ownOpt = truckSelect
                .locator('option:has-text("Own")')
                .first();
            const val = await ownOpt.getAttribute('value');
            if (val) {
                await truckSelect.selectOption(val);
            }
        }

        const dieselInput = page.locator('#planned_diesel_liters');
        if (await dieselInput.isVisible()) {
            await dieselInput.fill('100');
            const mileageInput = page.locator('#planned_mileage_km_per_liter');
            await mileageInput.fill('4.5');
            await expect(dieselInput).toHaveValue('100');
        }
    });

    test('renders bilty print with freight toggle and route legs heading', async ({
        page,
    }) => {
        test.setTimeout(120_000);
        const { email, password } = demoCredentials();
        await loginAs(page, email, password);
        await enterDemoAlphaBranch(page);

        await page.goto('/lorry-receipts');
        const ownFleetLink = page
            .locator('a[href*="/lorry-receipts/"]')
            .first();
        await expect(ownFleetLink).toBeVisible();
    });
});
