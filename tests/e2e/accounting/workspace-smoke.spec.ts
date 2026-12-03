import { expect, test } from '@playwright/test';
import { demoCredentials, loginAs } from '../fixtures/auth';
import { enterDemoAlphaBranch } from '../fixtures/demo-workspace';

test.describe('Accounting workspace smoke', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('Accounting gateway, Day Book, Ledgers, and core reports load', async ({
        page,
    }) => {
        test.setTimeout(180_000);
        const { email, password } = demoCredentials();
        await loginAs(page, email, password);
        await enterDemoAlphaBranch(page);

        await page.goto('/accounting');
        await expect(
            page.getByRole('heading', { name: 'Accounting', exact: true }),
        ).toBeVisible({ timeout: 20_000 });
        await expect(
            page.getByRole('heading', { name: 'Transactions' }),
        ).toBeVisible();
        await page
            .getByRole('link', { name: /^Day Book/ })
            .first()
            .click();

        await page.waitForURL('**/accounting/vouchers');
        await expect(
            page.getByRole('heading', { name: /Day Book/i }),
        ).toBeVisible({ timeout: 20_000 });

        await page.goto('/accounting/vouchers/create');
        await expect(
            page.getByRole('heading', { name: /Voucher|Create/i }).first(),
        ).toBeVisible({ timeout: 20_000 });

        await page.goto('/accounting/ledgers');
        await expect(
            page.getByRole('heading', { name: /Ledger/i }).first(),
        ).toBeVisible({ timeout: 20_000 });

        await page.goto('/accounting/reports/trial-balance');
        await expect(
            page.getByRole('heading', { name: /Trial Balance/i }),
        ).toBeVisible({ timeout: 20_000 });

        await page.goto('/accounting/reports/profit-and-loss');
        await expect(
            page.getByRole('heading', { name: /Profit|Loss|P&L/i }).first(),
        ).toBeVisible({ timeout: 20_000 });

        await page.goto('/accounting/reports/balance-sheet');
        await expect(
            page.getByRole('heading', { name: /Balance Sheet/i }),
        ).toBeVisible({ timeout: 20_000 });

        await page.goto('/accounting/reports/cash-book');
        await expect(
            page.getByRole('heading', { name: /Cash Book/i }),
        ).toBeVisible({ timeout: 20_000 });

        await page.goto('/accounting/reports/outstanding');
        await expect(
            page.getByRole('heading', { name: /Outstanding/i }).first(),
        ).toBeVisible({ timeout: 20_000 });
    });

    test('journey — accounting hub links Day Book and voucher create', async ({
        page,
    }) => {
        test.setTimeout(120_000);
        const { email, password } = demoCredentials();
        await loginAs(page, email, password);
        await enterDemoAlphaBranch(page);

        await page.goto('/accounting');
        await page
            .getByRole('link', { name: /^Day Book/ })
            .first()
            .click();
        await expect(page).toHaveURL(/\/accounting\/vouchers/, {
            timeout: 20_000,
        });
        await page
            .getByRole('link', { name: /New voucher|Create voucher/i })
            .first()
            .click();
        await expect(page).toHaveURL(/\/accounting\/vouchers\/create/, {
            timeout: 20_000,
        });
        await expect(
            page.getByRole('heading', { name: /Voucher|Create/i }).first(),
        ).toBeVisible();
    });
});
