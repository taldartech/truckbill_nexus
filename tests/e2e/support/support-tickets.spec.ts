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

/**
 * SUP-01 / SUP-02 journeys using isolated e2e:ensure-auth-smoke personas.
 */
test.describe('platform support tickets', () => {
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
        await expect(page.getByText(/my support tickets/i).first()).toBeVisible();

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
    });
});
