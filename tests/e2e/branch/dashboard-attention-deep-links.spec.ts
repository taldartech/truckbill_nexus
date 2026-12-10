import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { demoCredentials, loginAs } from '../fixtures/auth';
import {
    DEMO_OWNER_EMAIL,
    enterDemoAlphaBranch,
} from '../fixtures/demo-workspace';

const EVIDENCE_ROOT = path.resolve(
    process.cwd(),
    'storage/app/e2e/global-ux-certification/dashboard',
);

test.describe('Branch dashboard attention deep links', () => {
    test('broker metric cards open filtered registers', async ({ page }) => {
        fs.mkdirSync(EVIDENCE_ROOT, { recursive: true });
        const { password } = demoCredentials();

        await loginAs(page, DEMO_OWNER_EMAIL, password);
        await enterDemoAlphaBranch(page);
        await page.goto('/operations');
        await expect(page.getByTestId('app-topbar')).toBeVisible();

        await page.setViewportSize({ width: 1366, height: 768 });
        await page.screenshot({
            path: path.join(EVIDENCE_ROOT, 'operations-1366x768.png'),
            fullPage: true,
        });

        const awaitingHire = page.getByRole('link', {
            name: /Bilty awaiting Hire/i,
        });
        const openHires = page.getByRole('link', {
            name: /Open Lorry Hires/i,
        });

        if ((await awaitingHire.count()) > 0) {
            await awaitingHire.first().click();
            await expect(page).toHaveURL(/lorry-receipts/);
            expect(page.url()).toContain('without_lorry_hire=1');
            expect(page.url()).toContain('ownership=market');
            await expect(page.locator('#lr-awaiting-hire')).toBeChecked();
            await page.screenshot({
                path: path.join(
                    EVIDENCE_ROOT,
                    'awaiting-hire-register-1366x768.png',
                ),
                fullPage: true,
            });
            await page.goto('/operations');
        }

        if ((await openHires.count()) > 0) {
            await openHires.first().click();
            await expect(page).toHaveURL(/lorry-hires/);
            expect(page.url()).toContain('status=open');
            await expect(page.locator('#status')).toHaveValue('open');
            await page.screenshot({
                path: path.join(
                    EVIDENCE_ROOT,
                    'open-hires-register-1366x768.png',
                ),
                fullPage: true,
            });
        }

        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto('/operations');
        await page.screenshot({
            path: path.join(EVIDENCE_ROOT, 'operations-390x844.png'),
            fullPage: true,
        });
    });
});
