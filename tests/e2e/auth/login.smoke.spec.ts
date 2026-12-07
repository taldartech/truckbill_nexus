import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { demoCredentials, loginAs } from '../fixtures/auth';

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
 * Smoke: login page renders, rejects invalid credentials, and the isolated
 * e2e Super Admin (e2e:ensure-auth-smoke) completes a real session lifecycle.
 */
test.describe('authentication smoke', () => {
    test('login page is reachable', async ({ page }) => {
        await page.goto('/login');
        await expect(page.locator('#email')).toBeVisible();
        await expect(page.locator('#password')).toBeVisible();
    });

    test('invalid credentials stay on login', async ({ page }) => {
        await page.goto('/login');
        await page.locator('#email').fill('nobody@example.com');
        await page.locator('#password').fill('definitely-wrong');
        await page.getByRole('button', { name: /log in|sign in/i }).click();
        await expect(
            page.getByText(/these credentials do not match our records/i),
        ).toBeVisible();
        await expect(page).toHaveURL(/\/login/);
    });

    test('isolated e2e super admin signs in, keeps the session and signs out', async ({
        page,
    }) => {
        const fixture = loadAuthSmokeFixture();
        test.skip(
            fixture === null,
            'Run php artisan e2e:ensure-auth-smoke against the Playwright database first.',
        );

        await loginAs(page, fixture.super_admin_email, fixture.password, {
            forceFreshLogin: true,
        });
        await expect(page).toHaveURL(/\/dashboard$/);

        await page.reload();
        await expect(page).toHaveURL(/\/dashboard$/);

        await page.getByRole('button', { name: 'Open user menu' }).click();
        await page.locator('[data-test="logout-button"]').click();
        await expect(page).not.toHaveURL(/\/dashboard$/);

        await page.goto('/dashboard');
        await expect(page).toHaveURL(/\/login$/);
    });

    test('demo owner can authenticate when seeded', async ({ page }) => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder for authenticated journeys.',
        );

        const { email, password } = demoCredentials();
        await loginAs(page, email, password);
        await expect(page).toHaveURL(
            /\/(management|operations|workspace|owner|dashboard)/,
        );
    });
});
