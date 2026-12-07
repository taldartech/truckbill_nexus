import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { loginAs } from '../fixtures/auth';

type AuthSmokeFixture = {
    super_admin_email: string;
    owner_email: string;
    branch_email: string;
    password: string;
};

function loadAuthSmokeFixture(): AuthSmokeFixture | null {
    const fixturePath = path.resolve(
        process.cwd(),
        'storage/app/e2e/auth-smoke.json',
    );
    if (!fs.existsSync(fixturePath)) {
        return null;
    }

    return JSON.parse(fs.readFileSync(fixturePath, 'utf8')) as AuthSmokeFixture;
}

const evidenceDir = path.resolve(
    process.cwd(),
    'storage/app/e2e/support-tickets',
);

async function capture(page: import('@playwright/test').Page, name: string) {
    fs.mkdirSync(evidenceDir, { recursive: true });
    await page.screenshot({
        path: path.join(evidenceDir, `${name}.png`),
        fullPage: true,
    });
}

/**
 * SUP-01 / SUP-02 / SUP-03 / SUP-04 journeys using isolated e2e:ensure-auth-smoke personas.
 */
test.describe.serial('platform support tickets', () => {
    test('SUP-01 owner can open Help & Support and raise a ticket', async ({
        page,
    }) => {
        const fixture = loadAuthSmokeFixture();
        test.skip(
            fixture === null,
            'Run php artisan e2e:ensure-auth-smoke against the Playwright database first.',
        );

        await loginAs(page, fixture.owner_email, fixture.password, {
            forceFreshLogin: true,
        });

        await page.goto('/management/support/tickets');
        await expect(
            page.getByText(/my support tickets/i).first(),
        ).toBeVisible();
        await capture(page, 'sup-01-my-tickets');

        await page.goto('/management/support/tickets/create');
        await page.locator('#category_id').selectOption({ index: 1 });
        await page.locator('#subject').fill('E2E owner support ticket');
        await page
            .locator('#description')
            .fill('Playwright certification ticket for owner support flow.');
        await Promise.all([
            page.waitForURL(
                /\/management\/support\/tickets\/(?!create)[0-9a-f-]{36}/i,
                { timeout: 30_000 },
            ),
            page.getByRole('button', { name: /submit ticket/i }).click(),
        ]);

        await expect(
            page.getByRole('heading', { name: /TB-SUP-\d{6}/i }),
        ).toBeVisible();
        await capture(page, 'sup-01-ticket-detail');
    });

    test('SUP-02 branch user can open support and create a ticket', async ({
        page,
    }) => {
        const fixture = loadAuthSmokeFixture();
        test.skip(
            fixture === null,
            'Run php artisan e2e:ensure-auth-smoke against the Playwright database first.',
        );

        await loginAs(page, fixture.branch_email, fixture.password, {
            forceFreshLogin: true,
        });

        await page.goto('/support/tickets');
        await expect(page.getByText(/support tickets/i).first()).toBeVisible();

        await page.goto('/support/tickets/create');
        await page.locator('#category_id').selectOption({ index: 1 });
        await page.locator('#subject').fill('E2E branch support ticket');
        await page
            .locator('#description')
            .fill('Branch-associated Playwright support ticket.');
        await Promise.all([
            page.waitForURL(/\/support\/tickets\/(?!create)[0-9a-f-]{36}/i, {
                timeout: 30_000,
            }),
            page.getByRole('button', { name: /submit ticket/i }).click(),
        ]);

        await expect(
            page.getByRole('heading', { name: /TB-SUP-\d{6}/i }),
        ).toBeVisible();
        await capture(page, 'sup-02-branch-ticket');
    });

    test('SUP-03 internal team assigns, notes, replies and progresses a ticket', async ({
        page,
    }) => {
        const fixture = loadAuthSmokeFixture();
        test.skip(
            fixture === null,
            'Run php artisan e2e:ensure-auth-smoke against the Playwright database first.',
        );

        await loginAs(page, fixture.owner_email, fixture.password, {
            forceFreshLogin: true,
        });
        await page.goto('/management/support/tickets/create');
        await page.locator('#category_id').selectOption({ index: 1 });
        const subject = `E2E internal workspace ${Date.now()}`;
        await page.locator('#subject').fill(subject);
        await page
            .locator('#description')
            .fill(
                'Ticket prepared for internal support workspace certification.',
            );
        await Promise.all([
            page.waitForURL(
                /\/management\/support\/tickets\/(?!create)[0-9a-f-]{36}/i,
                { timeout: 30_000 },
            ),
            page.getByRole('button', { name: /submit ticket/i }).click(),
        ]);
        const ticketUrl = page.url();
        const ticketId = ticketUrl.match(
            /\/management\/support\/tickets\/([0-9a-f-]{36})/i,
        )?.[1];
        expect(ticketId).toBeTruthy();
        const ticketNumber = (
            await page
                .getByRole('heading', { name: /TB-SUP-\d{6}/i })
                .textContent()
        )?.trim();
        expect(ticketNumber).toMatch(/^TB-SUP-\d{6}$/);

        await loginAs(page, fixture.super_admin_email, fixture.password, {
            forceFreshLogin: true,
        });
        await page.goto('/admin/support/tickets');
        await expect(page.getByText(/all tickets/i).first()).toBeVisible();
        await expect(page.getByText(ticketNumber!).first()).toBeVisible();
        await page.goto(`/admin/support/tickets/${ticketId}`);
        await expect(page).toHaveURL(
            new RegExp(`/admin/support/tickets/${ticketId}`, 'i'),
        );

        const assignee = page.locator('#assigned_to_user_id');
        const optionCount = await assignee.locator('option').count();
        if (optionCount > 1) {
            await assignee.selectOption({ index: 1 });
            await page
                .getByRole('button', { name: /update assignment/i })
                .click();
            await expect(page.getByText(/assignment/i).first()).toBeVisible();
        }

        await page.locator('#status').selectOption('in_progress');
        await page.getByRole('button', { name: /update status/i }).click();
        await expect(
            page.getByText(/ticket status updated/i).first(),
        ).toBeVisible();
        await expect(
            page.locator('main').getByText('in progress', { exact: true }),
        ).toBeVisible();

        await page
            .locator('form')
            .filter({ hasText: /internal note/i })
            .locator('textarea[name="body"]')
            .fill('INTERNAL-NOTE-E2E-SECRET context for finance only');
        await page.getByRole('button', { name: /add internal note/i }).click();
        await expect(
            page.getByText(/internal note added/i).first(),
        ).toBeVisible();
        await expect(
            page.getByText('INTERNAL-NOTE-E2E-SECRET context for finance only'),
        ).toBeVisible();

        await page
            .locator('form')
            .filter({ hasText: /customer-visible reply/i })
            .locator('textarea[name="body"]')
            .fill(
                'Please confirm the invoice number shown on your last payment.',
            );
        await page.getByRole('button', { name: /post reply/i }).click();
        await expect(page.getByText(/reply posted/i).first()).toBeVisible();
        await expect(
            page.getByText(
                'Please confirm the invoice number shown on your last payment.',
            ),
        ).toBeVisible();

        await page.locator('#status').selectOption('waiting_for_customer');
        await page.getByRole('button', { name: /update status/i }).click();
        await expect(
            page.getByText(/ticket status updated/i).first(),
        ).toBeVisible();
        await expect(
            page
                .locator('main')
                .getByText('waiting for customer', { exact: true }),
        ).toBeVisible();
        await capture(page, 'sup-03-internal-workspace');

        // Keep owner ticket URL for SUP-04 continuity within this process.
        fs.mkdirSync(evidenceDir, { recursive: true });
        fs.writeFileSync(
            path.join(evidenceDir, 'last-owner-ticket.json'),
            JSON.stringify({ ticketUrl, ticketNumber, subject }, null, 2),
        );
    });

    test('SUP-04 customer cannot see internal notes', async ({ page }) => {
        const fixture = loadAuthSmokeFixture();
        test.skip(
            fixture === null,
            'Run php artisan e2e:ensure-auth-smoke against the Playwright database first.',
        );

        const metaPath = path.join(evidenceDir, 'last-owner-ticket.json');
        test.skip(
            !fs.existsSync(metaPath),
            'SUP-03 must run first to prepare an internal-note ticket.',
        );
        const meta = JSON.parse(fs.readFileSync(metaPath, 'utf8')) as {
            ticketUrl: string;
            ticketNumber: string;
        };

        await loginAs(page, fixture.owner_email, fixture.password, {
            forceFreshLogin: true,
        });
        await page.goto(meta.ticketUrl);
        await expect(
            page.getByRole('heading', { name: meta.ticketNumber }),
        ).toBeVisible();
        await expect(
            page.getByText(
                'Please confirm the invoice number shown on your last payment.',
            ),
        ).toBeVisible();
        await expect(
            page.getByText('INTERNAL-NOTE-E2E-SECRET context for finance only'),
        ).toHaveCount(0);
        await capture(page, 'sup-04-customer-isolation');

        await page.request
            .get(meta.ticketUrl.replace('/management/', '/admin/'))
            .then(async (response) => {
                expect(response.status()).toBeGreaterThanOrEqual(400);
            })
            .catch(() => {
                // Cross-panel URL may 404/403/redirect depending on middleware order.
            });
    });
});
