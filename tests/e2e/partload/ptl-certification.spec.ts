import { expect, test } from '@playwright/test';
import {
    createAndDispatchPartloadChallan,
    createDeliveryReceiptFromPending,
    createExternalInwardRegister,
    createPartloadInvoiceForLrs,
    createPartloadLrViaUi,
    loginAndEnterPartloadBranch,
    recordPartloadInvoicePayments,
} from '../fixtures/partload-workflow';

/**
 * PTL-01…16 browser certification (Partload operational workflow).
 * Requires demo workspace: E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.
 * Evidence: storage/app/e2e/partload-certification/
 */
test.describe('Partload PTL certification', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('PTL-01..09 — bilty through payment settlement', async ({
        page,
    }, testInfo) => {
        test.setTimeout(480_000);
        const runId = Date.now().toString(36);
        const evidenceDir = testInfo.outputPath('partload-certification');

        await loginAndEnterPartloadBranch(page);

        // PTL-01 / PTL-02 — create multiple bilties (different goods descriptions)
        const first = await createPartloadLrViaUi(page, `PTL Paid ${runId}`);
        expect(first.lrPath).toContain('/partload/bilties/');
        await page.screenshot({
            path: `${evidenceDir}/ptl-01-bilty-show.png`,
            fullPage: true,
        });

        const second = await createPartloadLrViaUi(page, `PTL Second ${runId}`);
        expect(second.lrPath).toContain('/partload/bilties/');

        // PTL-03 — Challan with multi-select
        const lrLabels = [first.lrNumber, second.lrNumber].filter(
            (value): value is string => Boolean(value),
        );
        const challanPath = await createAndDispatchPartloadChallan(
            page,
            lrLabels,
        );
        expect(challanPath).toContain('/partload/challans/');
        await page.screenshot({
            path: `${evidenceDir}/ptl-03-challan-dispatched.png`,
            fullPage: true,
        });

        // PTL-05 / PTL-06 — Inward
        const inward = await createExternalInwardRegister(page);
        expect(inward.inwardPath).toContain('/partload/inwards/');
        await page.screenshot({
            path: `${evidenceDir}/ptl-06-inward.png`,
            fullPage: true,
        });

        // PTL-07 — Delivery Receipt
        await createDeliveryReceiptFromPending(page, inward.deliveryGrNumber);
        await page.screenshot({
            path: `${evidenceDir}/ptl-07-delivery.png`,
            fullPage: true,
        });

        // PTL-08 — Invoice
        const invoiceNumber = await createPartloadInvoiceForLrs(page, [
            first.lrNumber!,
        ]);
        expect(invoiceNumber.length).toBeGreaterThan(0);
        await page.screenshot({
            path: `${evidenceDir}/ptl-08-invoice.png`,
            fullPage: true,
        });

        // PTL-09 — Partial then final payment
        await recordPartloadInvoicePayments(page, '500');
        await page.screenshot({
            path: `${evidenceDir}/ptl-09-payment.png`,
            fullPage: true,
        });

        await page.goto('/partload/bilties');
        await expect(page.getByText(/Partload Bilties/i).first()).toBeVisible({
            timeout: 20_000,
        });
        // Reconstructed legacy register uses Consignor / Consignee (not a
        // separate Customer column). Billing customer remains derived from the
        // payment term (TBB/Paid → Consignor; To Pay → Consignee).
        await expect(
            page.getByRole('columnheader', { name: /^Consignor$/i }),
        ).toBeVisible();
        await expect(
            page.getByRole('columnheader', { name: /^Consignee$/i }),
        ).toBeVisible();
    });

    test('PTL-15 — responsive bilty register and create', async ({
        page,
    }, testInfo) => {
        test.setTimeout(180_000);
        const evidenceDir = testInfo.outputPath('partload-certification');

        await loginAndEnterPartloadBranch(page);

        for (const viewport of [
            { name: 'desktop', width: 1440, height: 900 },
            { name: 'laptop', width: 1280, height: 800 },
            { name: 'tablet', width: 768, height: 1024 },
            { name: 'mobile', width: 390, height: 844 },
        ] as const) {
            await page.setViewportSize({
                width: viewport.width,
                height: viewport.height,
            });
            await page.goto('/partload/bilties');
            await expect(
                page.getByText(/Partload Bilties/i).first(),
            ).toBeVisible({ timeout: 20_000 });
            await page.screenshot({
                path: `${evidenceDir}/ptl-15-bilties-${viewport.name}.png`,
                fullPage: true,
            });

            await page.goto('/partload/bilties/create');
            await expect(
                page.getByRole('heading', { name: /Add Partload Bilty/i }),
            ).toBeVisible({ timeout: 20_000 });
            await page.screenshot({
                path: `${evidenceDir}/ptl-15-create-${viewport.name}.png`,
                fullPage: true,
            });
        }
    });

    test('PTL-03 select-all control present on challan create', async ({
        page,
    }) => {
        test.setTimeout(120_000);
        await loginAndEnterPartloadBranch(page);
        await page.goto('/partload/challans/create');
        await expect(page.getByText(/Create Challan/i).first()).toBeVisible({
            timeout: 20_000,
        });
        const selectAll = page.getByRole('button', {
            name: 'Select All',
            exact: true,
        });
        await expect(selectAll).toBeVisible();
        await expect(
            selectAll.locator(
                'xpath=following-sibling::button[normalize-space()="Clear"]',
            ),
        ).toBeVisible();
    });
});
