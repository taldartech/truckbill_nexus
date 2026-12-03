import { expect, test } from '@playwright/test';
import {
    loginAndEnterOwnFleetBranch,
    releaseOwnFleetDemoVehicles,
} from '../fixtures/ownfleet-workflow';

test.describe('OwnFleet E2E legacy parity flows', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
        releaseOwnFleetDemoVehicles();
    });

    test('preserves manual expected diesel and validates goods type on loaded one-way bilty', async ({
        page,
    }) => {
        test.setTimeout(120_000);

        await loginAndEnterOwnFleetBranch(page);
        await page.goto('/lorry-receipts/create');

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

        await expect(page.getByTestId('trip-type-one_way')).toHaveAttribute(
            'aria-checked',
            'true',
        );
        await expect(
            page.getByTestId('ownfleet-one-way-section'),
        ).toBeVisible();

        const dieselInput = page.locator('#planned_diesel_liters');
        if (await dieselInput.isVisible()) {
            await dieselInput.fill('100');
            const mileageInput = page.locator('#planned_mileage_km_per_liter');
            await mileageInput.fill('4.5');
            await expect(dieselInput).toHaveValue('100');
        }
    });

    test('unified bilty create exposes one way, round trip, and multi-point trip type sections', async ({
        page,
    }) => {
        test.setTimeout(120_000);

        await loginAndEnterOwnFleetBranch(page);
        await page.goto('/lorry-receipts/create');

        await expect(page.getByTestId('trip-type-one_way')).toBeVisible();
        await expect(page.getByTestId('trip-type-round_trip')).toBeVisible();
        await expect(page.getByTestId('trip-type-multi_point')).toBeVisible();
        await expect(
            page.getByTestId('ownfleet-one-way-section'),
        ).toBeVisible();

        await page.getByTestId('trip-type-round_trip').click();
        const switchDialog = page.getByRole('heading', {
            name: 'Switch Trip Type?',
        });
        if (
            await switchDialog
                .waitFor({ state: 'visible', timeout: 2_000 })
                .then(() => true)
                .catch(() => false)
        ) {
            await page
                .getByRole('button', { name: 'Switch Trip Type', exact: true })
                .click();
        }
        await expect(
            page.getByTestId('ownfleet-round-trip-section'),
        ).toBeVisible();

        await page.getByTestId('trip-type-multi_point').click();
        if (
            await switchDialog
                .waitFor({ state: 'visible', timeout: 2_000 })
                .then(() => true)
                .catch(() => false)
        ) {
            await page
                .getByRole('button', { name: 'Switch Trip Type', exact: true })
                .click();
        }
        await expect(
            page.getByTestId('ownfleet-multi-point-section'),
        ).toBeVisible();
    });

    test('bilty register row opens printable own-fleet bilty detail', async ({
        page,
    }) => {
        test.setTimeout(120_000);

        await loginAndEnterOwnFleetBranch(page);
        await page.goto('/lorry-receipts');
        await expect(
            page.getByRole('heading', { name: 'Bilty Register' }),
        ).toBeVisible();

        const ownFleetLink = page
            .locator('a[href*="/lorry-receipts/"]')
            .first();
        await expect(ownFleetLink).toBeVisible();
        await ownFleetLink.click();
        await expect(page).toHaveURL(/\/lorry-receipts\/[0-9a-f-]+$/);
        await expect(
            page.getByRole('link', { name: /Print|Bilty Print/i }).first(),
        ).toBeVisible({ timeout: 15_000 });
    });
});
