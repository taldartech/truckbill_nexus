import { expect, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { e2eArtisanEnv, e2eProcessEnv } from '../e2e-environment';
import { loginAs } from '../fixtures/auth';
import { restoreSharedDemoWorkspace } from '../fixtures/restore-demo-workspace';
import {
    DEMO_OWNER_EMAIL,
    enterDemoAlphaBranch,
} from '../fixtures/demo-workspace';

const SUPER_ADMIN_EMAIL = 'sa.demo.lifecycle@demo.test';
const DEMO_PASSWORD =
    process.env.LOCAL_DEMO_PASSWORD ??
    process.env.E2E_USER_PASSWORD ??
    'TruckBillDemo!2026';

test.describe('Official TruckBill favicon verification', () => {
    test('login, registration, owner, branch, and internal admin panels serve TruckBill favicon assets with HTTP 200', async ({
        page,
        request,
    }) => {
        test.setTimeout(120_000);

        const env = e2eProcessEnv();
        if (env.DB_DATABASE === 'nexus_test' || env.APP_ENV === 'testing') {
            execFileSync(
                'php',
                [
                    'artisan',
                    'db:seed',
                    '--class=LocalDemoWorkspaceSeeder',
                    '--no-interaction',
                ],
                {
                    cwd: process.cwd(),
                    env: e2eArtisanEnv({ LOCAL_DEMO_PASSWORD: DEMO_PASSWORD }),
                    stdio: 'pipe',
                },
            );
        }

        const assetChecks = [
            { path: '/favicon.svg', mime: 'image/svg+xml' },
            { path: '/favicon.svg?v=2', mime: 'image/svg+xml' },
            { path: '/favicon-32x32.png?v=2', mime: 'image/png' },
            { path: '/favicon-16x16.png?v=2', mime: 'image/png' },
            { path: '/favicon.ico?v=2', mime: 'image/' },
            { path: '/apple-touch-icon.png?v=2', mime: 'image/png' },
            { path: '/site.webmanifest', mime: 'json' },
        ];

        for (const asset of assetChecks) {
            const res = await request.get(asset.path);
            expect(res.status(), `${asset.path} HTTP status`).toBe(200);
            expect(
                res.headers()['content-type'] ?? '',
                `${asset.path} content-type`,
            ).toContain(asset.mime);
        }

        const svgText = await (await request.get('/favicon.svg')).text();
        expect(svgText).not.toContain('#FF2D20');
        expect(svgText).toContain('#3ca58b');

        const assertFaviconDom = async (label: string) => {
            const hrefs = await page.evaluate(() =>
                Array.from(
                    document.querySelectorAll('head link[rel*="icon"]'),
                ).map((el) => el.getAttribute('href')),
            );
            expect(hrefs, `${label} icon links`).toContain('/favicon.svg?v=2');
            expect(hrefs, `${label} icon links`).toContain('/favicon.ico?v=2');
            expect(
                hrefs.filter(
                    (h) => h === '/favicon.svg' || h === '/favicon.ico',
                ).length,
                `${label} duplicate unversioned links`,
            ).toBe(0);
        };

        await page.goto('/login', { waitUntil: 'networkidle' });
        await assertFaviconDom('login');

        await page.goto('/forgot-password', { waitUntil: 'networkidle' });
        await assertFaviconDom('forgot-password');

        // Owner panel + Branch panel
        await loginAs(page, DEMO_OWNER_EMAIL, DEMO_PASSWORD, {
            forceFreshLogin: true,
        });
        await page.goto('/dashboard', { waitUntil: 'networkidle' });
        await assertFaviconDom('owner');

        await enterDemoAlphaBranch(page);
        await assertFaviconDom('branch');

        // Internal admin panel
        await page.context().clearCookies();
        await loginAs(page, SUPER_ADMIN_EMAIL, DEMO_PASSWORD, {
            forceFreshLogin: true,
        });
        await page.goto('/admin/summary-dashboard', {
            waitUntil: 'networkidle',
        });
        await assertFaviconDom('admin');
        restoreSharedDemoWorkspace();
    });
});
