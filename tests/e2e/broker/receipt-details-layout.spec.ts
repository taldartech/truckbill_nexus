import { expect, test, type Page } from '@playwright/test';
import { loginAndEnterBrokerBranch } from '../fixtures/broker-workflow';

/** Demo truck registrations derive from the company id, so trucks are matched by label. */
const MARKET_TRUCK = /Demo Broker No Declaration/;
const OWN_TRUCK = /Own vehicle/;

async function pickTruck(page: Page, label: RegExp): Promise<void> {
    await page.locator('#vehicle_id-trigger').click();
    const option = page
        .getByRole('listbox')
        .getByRole('option', { name: label })
        .first();
    await expect(option).toBeVisible({ timeout: 10_000 });
    await option.click();
    for (const name of ['Switch Truck', 'Confirm Payee']) {
        const button = page.getByRole('button', { name, exact: true });
        try {
            await button.waitFor({ state: 'visible', timeout: 1_500 });
            await button.click();
        } catch {
            // Confirmation not required for this selection.
        }
    }
}

test.describe('Bilty Receipt Details layout', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('Receipt Details show before a Truck and adapt to Broker and OwnFleet', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await loginAndEnterBrokerBranch(page);
        await page.goto('/lorry-receipts/create');

        await expect(
            page.getByRole('heading', { name: 'Receipt Details' }),
        ).toBeVisible();
        await expect(page.locator('#lr_number')).toBeVisible();
        await expect(page.locator('#lr_date')).toBeVisible();
        await expect(
            page.locator('#billing_customer_party_id-trigger'),
        ).toBeVisible();
        await expect(page.locator('#vehicle_id-trigger')).toBeVisible();
        await expect(
            page.getByRole('heading', { name: 'Parties & Route' }),
        ).toHaveCount(0);
        await expect(
            page.getByRole('heading', { name: 'Goods & Charges' }),
        ).toHaveCount(0);
        await expect(
            page.getByRole('heading', { name: 'Optional Details' }),
        ).toHaveCount(0);
        await expect(
            page.getByRole('button', { name: 'Save Bilty' }),
        ).toHaveCount(0);

        await page.locator('#lr_number').fill('LAYOUT-001');

        await pickTruck(page, MARKET_TRUCK);
        await expect(
            page.getByText('Vehicle & Payee', { exact: true }),
        ).toBeVisible();
        await expect(page.getByText('Pay To', { exact: true })).toBeVisible();
        await expect(page.locator('#driver_party_id-trigger')).toBeVisible();
        await expect(page.getByText('Driver (Temporary)')).toHaveCount(0);
        await expect(page.getByText('Driver / TDS')).toHaveCount(0);
        await page.getByRole('button', { name: 'Agency', exact: true }).click();
        await expect(page.getByTestId('payee-tds-badge')).toBeVisible();
        await expect(
            page.getByRole('heading', { name: 'Parties & Route' }),
        ).toBeVisible();
        await expect(page.locator('#lr_number')).toHaveValue('LAYOUT-001');

        await pickTruck(page, OWN_TRUCK);
        await expect(
            page.getByText('Vehicle & Driver', { exact: true }),
        ).toBeVisible();
        await expect(page.getByText('Pay To', { exact: true })).toHaveCount(0);
        await expect(page.getByTestId('payee-tds-badge')).toHaveCount(0);
        await expect(page.getByTestId('trip-type-segmented')).toBeVisible();
        await expect(
            page.getByRole('heading', { name: 'Route & Stops', exact: true }),
        ).toBeVisible();
        await expect(page.locator('#lr_number')).toHaveValue('LAYOUT-001');
    });
});
