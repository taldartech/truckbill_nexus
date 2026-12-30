import { expect, test } from '@playwright/test';
import { demoCredentials, loginAs } from '../fixtures/auth';
import { selectMarketVehicle } from '../fixtures/broker-workflow';
import { enterDemoAlphaBranch } from '../fixtures/demo-workspace';

test.describe('Linked Bilty shared transport layout', () => {
    test('keeps Remarks directly under Bilty Date', async ({ page }) => {
        test.setTimeout(120_000);
        await page.setViewportSize({ width: 1440, height: 900 });
        const { email, password } = demoCredentials();
        await loginAs(page, email, password, { forceFreshLogin: true });
        await enterDemoAlphaBranch(page);
        await page.goto('/broker/linked-bilties/create');
        await expect(page.getByTestId('linked-bilty-form')).toBeVisible();
        await selectMarketVehicle(page);
        await expect(page.locator('#lr_date')).toBeVisible();
        await expect(page.locator('#linked_remarks')).toBeVisible();

        const dateBox = await page.locator('#lr_date').boundingBox();
        const remarksBox = await page.locator('#linked_remarks').boundingBox();
        expect(dateBox).toBeTruthy();
        expect(remarksBox).toBeTruthy();

        const gap =
            (remarksBox?.y ?? 0) - ((dateBox?.y ?? 0) + (dateBox?.height ?? 0));
        expect(gap).toBeGreaterThan(8);
        expect(gap).toBeLessThan(48);
    });
});
