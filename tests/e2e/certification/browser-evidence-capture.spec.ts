import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { demoCredentials, loginAs } from '../fixtures/auth';
import { leaveBranchPanelIfActive } from '../fixtures/branch-entry';
import { enterDemoAlphaBranch } from '../fixtures/demo-workspace';

const EVIDENCE_ROOT = path.join(
    process.cwd(),
    'docs/implementation/evidence/browser',
);

async function saveShot(
    page: import('@playwright/test').Page,
    relativePath: string,
): Promise<void> {
    const target = path.join(EVIDENCE_ROOT, relativePath);
    fs.mkdirSync(path.dirname(target), { recursive: true });
    await page.screenshot({ path: target, fullPage: true });
}

test.describe('Browser evidence capture', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('capture operational paid invoices and accounting/subscription surfaces', async ({
        page,
    }) => {
        test.setTimeout(240_000);
        const { email, password } = demoCredentials();
        await loginAs(page, email, password);
        await enterDemoAlphaBranch(page);

        await page.goto('/invoices');
        await expect(
            page.getByRole('heading', { name: /Invoices/i }).first(),
        ).toBeVisible({
            timeout: 20_000,
        });
        await saveShot(page, 'broker/ftl-invoices-index.png');

        const paidRow = page
            .locator('table tbody tr')
            .filter({ hasText: /paid/i })
            .first();
        if ((await paidRow.count()) > 0) {
            await paidRow.getByRole('link').first().click();
            await expect(page.getByText(/paid/i).first()).toBeVisible({
                timeout: 20_000,
            });
            await saveShot(page, 'broker/paid-invoice-show.png');
            await saveShot(page, 'ownfleet/paid-invoice-show.png');
        }

        await page.goto('/invoices?source=partload');
        await expect(
            page.getByRole('heading', { name: 'Invoices', exact: true }),
        ).toBeVisible({ timeout: 20_000 });
        await saveShot(page, 'partload/invoices-index.png');
        const plPaid = page
            .locator('table tbody tr')
            .filter({ hasText: /paid/i })
            .first();
        if ((await plPaid.count()) > 0) {
            await plPaid.getByRole('link').first().click();
            await saveShot(page, 'partload/paid-invoice-show.png');
        }

        await page.goto('/accounting');
        await expect(page.getByText(/Accounting/i).first()).toBeVisible({
            timeout: 20_000,
        });
        await saveShot(page, 'accounting/hub.png');

        await page.goto('/accounting/vouchers');
        await expect(page.getByText(/Day Book|Voucher/i).first()).toBeVisible({
            timeout: 20_000,
        });
        await saveShot(page, 'accounting/day-book.png');

        await page.goto('/accounting/reports/trial-balance');
        await expect(page.getByText(/Trial Balance/i).first()).toBeVisible({
            timeout: 20_000,
        });
        await saveShot(page, 'accounting/trial-balance.png');

        await leaveBranchPanelIfActive(page);
        await page.goto('/subscriptions');
        await expect(page.getByText(/Subscription/i).first()).toBeVisible({
            timeout: 20_000,
        });
        await saveShot(page, 'subscription/owner-overview.png');
    });
});
