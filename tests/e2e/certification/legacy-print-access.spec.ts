import { expect, test } from '@playwright/test';
import { execSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

/**
 * Verifies disposable Legacy Broker / OwnFleet / Partload HTTP access and
 * captures Legacy print PDFs + preview PNGs for side-by-side certification.
 * Does not mutate Legacy source code.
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

function ensureDir(dir: string): void {
    fs.mkdirSync(dir, { recursive: true });
}

function assertValidPdf(filePath: string): void {
    expect(fs.existsSync(filePath), `${filePath} should exist`).toBeTruthy();
    const buf = fs.readFileSync(filePath);
    expect(buf.byteLength, `${filePath} should be non-empty`).toBeGreaterThan(
        1000,
    );
    expect(buf.subarray(0, 4).toString('utf8')).toBe('%PDF');
}

function renderPdfFirstPagePng(pdfPath: string, pngPath: string): void {
    try {
        execSync(
            `qlmanage -t -s 1200 -o "${path.dirname(pngPath)}" "${pdfPath}"`,
            { stdio: 'ignore', timeout: 15_000 },
        );
        const qlOut = `${pdfPath}.png`;
        if (fs.existsSync(qlOut)) {
            fs.renameSync(qlOut, pngPath);
        }
    } catch {
        // Fallback handled if QuickLook unavailable
    }
}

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
            ensureDir(outDir);
            const shot = path.join(outDir, `00-legacy-${app.id}-login.png`);
            await page.screenshot({ path: shot, fullPage: true });
            expect(fs.existsSync(shot)).toBeTruthy();

            await context.close();
        });
    }

    test('capture Legacy Broker print PDFs (9 formats)', async ({
        browser,
    }) => {
        test.setTimeout(240_000);
        const outDir = path.join(EVIDENCE_ROOT, 'broker');
        ensureDir(outDir);

        const context = await browser.newContext({
            baseURL: LEGACY_APPS[0].baseURL,
        });
        const page = await context.newPage();

        await page.goto('/login', { waitUntil: 'domcontentloaded' });
        await page.fill('input[name="email"]', 'super@broker.local');
        await page.fill('input[name="password"]', 'password');
        await Promise.all([
            page.waitForURL((u) => !u.pathname.includes('/login')),
            page.click('button[type="submit"]'),
        ]);
        await page.request.get('/company/enter/1');

        const downloads: Array<{
            id: string;
            url: string;
            previewUrl?: string;
        }> = [
            {
                id: '01-bilty-standard-legacy',
                url: '/reports/lr-copy-export?lr_id=1&type=pdf&template=classic',
            },
            {
                id: '02-bilty-modern-a-legacy',
                url: '/reports/lr-copy-export?lr_id=1&type=pdf&template=modern',
            },
            {
                id: '03-bilty-modern-c-legacy',
                url: '/reports/lr-copy-export?lr_id=1&type=pdf&template=compact',
            },
            {
                id: '04-voucher-legacy',
                url: '/reports/voucher-receipt-export?lr_id=1&template=classic',
            },
            {
                id: '05-lorry-hire-detailed-legacy',
                url: '/reports/voucher-receipt-export?lr_id=1&template=detailed',
            },
            {
                id: '06-invoice-standard-legacy',
                url: '/company/1/invoice-template-preview?template=classic&format=pdf',
                previewUrl:
                    '/company/1/invoice-template-preview?template=classic',
            },
            {
                id: '07-invoice-modern-legacy',
                url: '/company/1/invoice-template-preview?template=modern&format=pdf',
                previewUrl:
                    '/company/1/invoice-template-preview?template=modern',
            },
            {
                id: '08-invoice-compact-legacy',
                url: '/company/1/invoice-template-preview?template=compact&format=pdf',
                previewUrl:
                    '/company/1/invoice-template-preview?template=compact',
            },
            {
                id: '09-memo-legacy',
                url: '/reports/memo-copy-export?memo_id=MEMO-1001&type=pdf',
            },
        ];

        // Also capture the actual DB party bill export PDF
        const realPartyBillRes = await page.request.get(
            '/reports/party-bill-export?invoice_number=1&type=pdf',
        );
        expect(realPartyBillRes.status()).toBe(200);
        const realBillPdf = await realPartyBillRes.body();
        expect(realBillPdf.subarray(0, 4).toString('utf8')).toBe('%PDF');
        const realBillPath = path.join(
            outDir,
            '06b-party-bill-real-legacy.pdf',
        );
        fs.writeFileSync(realBillPath, realBillPdf);
        renderPdfFirstPagePng(
            realBillPath,
            path.join(outDir, '06b-party-bill-real-legacy-preview.png'),
        );

        for (const item of downloads) {
            const res = await page.request.get(item.url);
            expect(res.status(), `${item.id} HTTP status`).toBe(200);
            const pdfPath = path.join(outDir, `${item.id}.pdf`);
            fs.writeFileSync(pdfPath, await res.body());
            assertValidPdf(pdfPath);

            const pngPath = path.join(outDir, `${item.id}-preview.png`);
            if (item.previewUrl) {
                await page.goto(item.previewUrl, {
                    waitUntil: 'domcontentloaded',
                });
                await page.screenshot({ path: pngPath, fullPage: true });
            } else {
                renderPdfFirstPagePng(pdfPath, pngPath);
            }
        }

        await context.close();
    });

    test('capture Legacy OwnFleet print PDFs', async ({ browser }) => {
        test.setTimeout(180_000);
        const outDir = path.join(EVIDENCE_ROOT, 'ownfleet');
        ensureDir(outDir);

        const context = await browser.newContext({
            baseURL: LEGACY_APPS[1].baseURL,
        });
        const page = await context.newPage();

        await page.goto('/login', { waitUntil: 'domcontentloaded' });
        await page.fill('input[type="email"]', 'admin@test.truckbill.local');
        await page.fill('input[type="password"]', 'password');
        await Promise.all([
            page.waitForURL((u) => !u.pathname.includes('/login')),
            page.click('button[type="submit"]'),
        ]);

        const docs = [
            {
                id: '16-ownfleet-bilty-legacy',
                url: '/index.php/app/api/trips/bb6eec1d-959b-486b-a6a5-bfc0dd683a2d/bilty.pdf?with_freight=1',
            },
            {
                id: '17-ownfleet-invoice-legacy',
                url: '/index.php/app/api/invoices/39284194-f7ed-433c-9dd8-b8883a721844/pdf',
            },
        ];

        for (const doc of docs) {
            const res = await page.request.get(doc.url);
            expect(res.status(), `${doc.id} HTTP status`).toBe(200);
            const pdfPath = path.join(outDir, `${doc.id}.pdf`);
            fs.writeFileSync(pdfPath, await res.body());
            assertValidPdf(pdfPath);
            renderPdfFirstPagePng(
                pdfPath,
                path.join(outDir, `${doc.id}-preview.png`),
            );
        }

        const settlementExportRes = await page.request.get(
            '/index.php/app/api/attendances/settlement-sheet/export?month=2026-12',
        );
        expect(settlementExportRes.status()).toBe(200);
        const settlementXlsx = await settlementExportRes.body();
        expect(settlementXlsx.byteLength).toBeGreaterThan(1000);

        await context.close();
    });

    test('capture Legacy Partload print previews and PDFs (6 formats)', async ({
        browser,
    }) => {
        test.setTimeout(240_000);
        const outDir = path.join(EVIDENCE_ROOT, 'partload');
        ensureDir(outDir);

        const context = await browser.newContext({
            baseURL: LEGACY_APPS[2].baseURL,
        });
        await context.addInitScript(() => {
            window.print = () => {};
        });
        const page = await context.newPage();

        await page.goto('/login', { waitUntil: 'domcontentloaded' });
        const loginCsrf = await page
            .locator('meta[name="csrf-token"]')
            .getAttribute('content');
        const loginRes = await page.request.post('/login', {
            headers: loginCsrf ? { 'X-CSRF-TOKEN': loginCsrf } : undefined,
            form: {
                _token: loginCsrf ?? '',
                email: 'admin@example.com',
                password: 'password',
            },
        });
        expect(loginRes.status()).toBeLessThan(400);

        const routes = [
            { id: '10-partload-bilty-legacy', url: '/bilties/1/print' },
            { id: '11-partload-challan-legacy', url: '/challans/1/print' },
            {
                id: '12-partload-main-challan-legacy',
                url: '/main-challans/1/print',
            },
            {
                id: '13-partload-delivery-receipt-legacy',
                url: '/delivery-receipts/1/print',
            },
            { id: '14-partload-invoice-legacy', url: '/invoices/1/print' },
        ];

        for (const item of routes) {
            const res = await page.goto(item.url, {
                waitUntil: 'domcontentloaded',
            });
            expect(res?.status(), `${item.id} HTTP status`).toBe(200);
            await page.waitForTimeout(300);

            const shot = path.join(outDir, `${item.id}-preview.png`);
            const pdf = path.join(outDir, `${item.id}.pdf`);
            await page.screenshot({ path: shot, fullPage: true });
            await page.pdf({ path: pdf, format: 'A4', printBackground: true });
            assertValidPdf(pdf);
        }

        // Loading report is printed from POST /loading-reports/print (refresh CSRF after login)
        await page.goto('/loading-reports', { waitUntil: 'domcontentloaded' });
        const postLoginCsrf = await page
            .locator('meta[name="csrf-token"]')
            .getAttribute('content');
        const loadingReportRes = await page.request.post(
            '/loading-reports/print',
            {
                headers: postLoginCsrf
                    ? { 'X-CSRF-TOKEN': postLoginCsrf }
                    : undefined,
                form: {
                    _token: postLoginCsrf ?? '',
                    from_station_id: '1',
                    to_station_id: '2',
                    truck_id: '1',
                    driver_name: 'Legacy Driver',
                    date: '2026-12-03',
                    'details[0][bilty_id]': '1',
                },
            },
        );
        expect(loadingReportRes.status()).toBe(200);
        const html = await loadingReportRes.text();
        await page.setContent(html, { waitUntil: 'domcontentloaded' });
        const lrShot = path.join(
            outDir,
            '15-partload-loading-report-legacy-preview.png',
        );
        const lrPdf = path.join(
            outDir,
            '15-partload-loading-report-legacy.pdf',
        );
        await page.screenshot({ path: lrShot, fullPage: true });
        await page.pdf({ path: lrPdf, format: 'A4', printBackground: true });
        assertValidPdf(lrPdf);

        await context.close();
    });
});
