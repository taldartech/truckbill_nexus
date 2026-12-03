import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

/**
 * Verifies disposable Legacy Broker / OwnFleet / Partload HTTP access for
 * print-parity certification. Does not mutate Legacy source.
 */
const EVIDENCE_ROOT = path.resolve(
    process.cwd(),
    'docs/implementation/evidence/print-parity',
);

const LEGACY_APPS = [
    {
        id: 'broker',
        baseURL: process.env.LEGACY_BROKER_URL ?? 'http://127.0.0.1:8001',
    },
    {
        id: 'ownfleet',
        baseURL: process.env.LEGACY_OWNFLEET_URL ?? 'http://127.0.0.1:8002',
    },
    {
        id: 'partload',
        baseURL: process.env.LEGACY_PARTLOAD_URL ?? 'http://127.0.0.1:8003',
    },
] as const;

test.describe('Legacy disposable print environments', () => {
    for (const app of LEGACY_APPS) {
        test(`${app.id} login page is reachable`, async ({ browser }) => {
            test.setTimeout(60_000);
            const context = await browser.newContext({ baseURL: app.baseURL });
            const page = await context.newPage();
            const response = await page.goto('/login', {
                waitUntil: 'domcontentloaded',
            });
            expect(response, `${app.id} should respond`).toBeTruthy();
            expect(
                response!.status(),
                `${app.id} login HTTP status`,
            ).toBeLessThan(500);

            const outDir = path.join(EVIDENCE_ROOT, app.id);
            fs.mkdirSync(outDir, { recursive: true });
            const shot = path.join(outDir, `00-legacy-${app.id}-login.png`);
            await page.screenshot({ path: shot, fullPage: true });
            expect(fs.existsSync(shot)).toBeTruthy();

            await context.close();
        });
    }
});
