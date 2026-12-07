import { expect, test } from '@playwright/test';
import { demoCredentials, loginAs } from '../fixtures/auth';

/**
 * SUP-01 / SUP-02 oriented journeys against seeded demo workspace.
 * Requires E2E_REQUIRE_DEMO=1 and LocalDemoWorkspaceSeeder.
 */
test.describe('platform support tickets', () => {
    test.beforeEach(({ }, testInfo) => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('SUP-01 owner can open Help & Support and raise a ticket', async ({
        page,
    }) => {
        const { email, password } = demoCredentials();
        await loginAs(page, email, password);

        await page.goto('/management/support');
        await expect(page.getByRole('heading', { name: /support/i })).toBeVisible();

        await page.goto('/management/support/create');
        await page.locator('#category_id').selectOption({ index: 1 });
        await page.locator('#subject').fill('E2E owner support ticket');
        await page
            .locator('#description')
            .fill('Playwright certification ticket for owner support flow.');
        await page.getByRole('button', { name: /submit|create|raise/i }).click();

        await expect(page).toHaveURL(/\/management\/support\//);
        await expect(page.getByText(/TB-SUP-\d{6}/)).toBeVisible();
    });

    test('SUP-02 branch support page is reachable for demo branch user', async ({
        page,
    }) => {
        const branchEmail = process.env.E2E_BRANCH_EMAIL ?? '';
        const branchPassword = process.env.E2E_BRANCH_PASSWORD ?? '';
        test.skip(
            branchEmail === '' || branchPassword === '',
            'Set E2E_BRANCH_EMAIL / E2E_BRANCH_PASSWORD for branch persona.',
        );

        await loginAs(page, branchEmail, branchPassword);
        await page.goto('/support');
        await expect(page.getByRole('heading', { name: /support/i })).toBeVisible();
    });
});
