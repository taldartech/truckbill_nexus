import fs from 'node:fs';
import path from 'node:path';
import { expect, test, type Locator, type Page } from '@playwright/test';
import {
    createBrokerLrViaUi,
    createLorryHireFromLr,
    loginAndEnterBrokerBranch,
} from '../fixtures/broker-workflow';
import { certifyConfirmation } from '../fixtures/confirmation-certification';

/**
 * Delivery and Memo / POD are independent states (Rules §36): Mark as Delivered asks whether
 * the Memo / POD is available, Yes delivers and assigns together, No delivers alone, and a
 * memo can be assigned before or after delivery from the same dialog.
 */
const SHOTS = path.join(
    process.cwd(),
    'storage/visual-certification/delivery-memo-pod',
);
const VIEWPORTS = [
    { width: 1280, height: 800 },
    { width: 1366, height: 768 },
    { width: 1440, height: 900 },
];
const LAPTOP = VIEWPORTS[0];

function infoValue(page: Page, label: string): Locator {
    return page
        .locator('.fb-info-grid__item')
        .filter({
            has: page.locator('.fb-info-grid__label', {
                hasText: new RegExp(`^${label}$`),
            }),
        })
        .first()
        .locator('.fb-info-grid__value');
}

async function freshHire(
    page: Page,
    label: string,
): Promise<{
    hirePath: string;
    hireNumber: string;
    lrNumber: string;
}> {
    const runId = Date.now().toString(36);
    const lr = await createBrokerLrViaUi(
        page,
        `E2E delivery ${label} ${runId}`,
    );
    const hire = await createLorryHireFromLr(page);

    return { ...hire, lrNumber: lr.lrNumber ?? '' };
}

function markDeliveredButton(page: Page): Locator {
    return page.getByRole('button', { name: 'Mark as Delivered', exact: true });
}

function assignMemoButton(page: Page): Locator {
    return page.getByRole('button', { name: 'Assign Memo / POD', exact: true });
}

/** The dialog must not need scrolling at laptop sizes, and every action stays inside it. */
async function expectFitsViewport(page: Page, dialog: Locator): Promise<void> {
    await page.waitForTimeout(250);
    const box = await dialog.boundingBox();
    const viewport = page.viewportSize();
    expect(box).not.toBeNull();
    expect(box!.y).toBeGreaterThanOrEqual(0);
    expect(box!.y + box!.height).toBeLessThanOrEqual(
        (viewport?.height ?? 0) + 1,
    );
    for (const button of await dialog.getByRole('button').all()) {
        const buttonBox = await button.boundingBox();
        expect(buttonBox, 'action inside dialog').not.toBeNull();
        expect(buttonBox!.x).toBeGreaterThanOrEqual(box!.x - 1);
        expect(buttonBox!.x + buttonBox!.width).toBeLessThanOrEqual(
            box!.x + box!.width + 1,
        );
    }
    const overflowing = await dialog.evaluate((node) =>
        [node, ...node.querySelectorAll('*')].some((element) => {
            if (element.closest('[data-testid="memo-pod-selected-bilties"]')) {
                return false;
            }
            const style = getComputedStyle(element);
            return (
                /(auto|scroll)/.test(style.overflowY) &&
                element.scrollHeight > element.clientHeight + 1
            );
        }),
    );
    expect(overflowing, 'dialog content scrolls').toBe(false);
}

async function fillMemo(dialog: Locator, memoNumber: string): Promise<void> {
    await expect(dialog.locator('#memo_number')).toBeVisible({
        timeout: 20_000,
    });
    await dialog.locator('#memo_number').fill(memoNumber);
}

test.describe('Delivery and Memo / POD workflow', () => {
    test.beforeEach(async ({ page }) => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
        fs.mkdirSync(SHOTS, { recursive: true });
        await page.setViewportSize(LAPTOP);
        await loginAndEnterBrokerBranch(page);
    });

    test('Yes path delivers and assigns the Memo / POD in one step; Cancel changes nothing', async ({
        page,
    }) => {
        test.setTimeout(240_000);
        const hire = await freshHire(page, 'yes');
        await expect(infoValue(page, 'Delivery Status')).toContainText(
            'In Progress',
        );
        await expect(infoValue(page, 'Memo / POD')).toContainText(
            'Not Assigned',
        );
        await expect(markDeliveredButton(page)).toBeVisible();
        await expect(assignMemoButton(page)).toBeVisible();

        await markDeliveredButton(page).click();
        const prompt = page.getByRole('dialog', { name: 'Mark as Delivered' });
        await expect(
            prompt.getByText('Do you have the POD / Memo details available'),
        ).toBeVisible();
        for (const viewport of VIEWPORTS) {
            await page.setViewportSize(viewport);
            await expectFitsViewport(page, prompt);
            await page.screenshot({
                path: `${SHOTS}/prompt-${viewport.width}x${viewport.height}.png`,
            });
        }
        await page.setViewportSize(LAPTOP);
        await prompt.getByRole('button', { name: 'Cancel' }).click();
        await expect(prompt).toBeHidden();
        await expect(infoValue(page, 'Delivery Status')).toContainText(
            'In Progress',
        );
        await expect(markDeliveredButton(page)).toBeVisible();

        await markDeliveredButton(page).click();
        await prompt
            .getByRole('button', { name: 'Yes — Assign POD / Memo' })
            .click();
        await expect(prompt).toBeHidden();
        const dialog = page.getByTestId('memo-pod-modal');
        const memoNumber = `MEMO-YES-${Date.now().toString(36)}`;
        await fillMemo(dialog, memoNumber);
        await expect(
            dialog.getByTestId('memo-pod-mark-delivered-note'),
        ).toBeVisible();
        for (const viewport of VIEWPORTS) {
            await page.setViewportSize(viewport);
            await expectFitsViewport(page, dialog);
            await page.screenshot({
                path: `${SHOTS}/single-memo-${viewport.width}x${viewport.height}.png`,
            });
        }
        await page.setViewportSize(LAPTOP);

        await dialog.getByRole('button', { name: 'Review Memo / POD' }).click();
        const review = page.getByRole('dialog', {
            name: /^Confirm Delivery & Memo \/ POD — 1 Bilty$/,
        });
        await expect(review).toBeVisible();
        await expect(review.getByText(memoNumber)).toBeVisible();
        await expect(
            review.getByTestId('memo-pod-review-delivery'),
        ).toContainText('Delivered');
        await certifyConfirmation(page, 'sweep', 'memo-pod-deliver-review');
        await review
            .getByRole('button', { name: 'Mark Delivered & Assign' })
            .click();

        await expect(
            page.getByText(`Memo / POD ${memoNumber} assigned`).first(),
        ).toBeVisible({ timeout: 20_000 });
        await expect(infoValue(page, 'Delivery Status')).toContainText(
            'Delivered',
        );
        const goodHireHeader = page
            .locator('.fb-detail-card-header')
            .filter({ hasText: 'Good Hire Information' })
            .locator('.app-card-header__main');
        await expect(goodHireHeader).toBeVisible();
        await expect(
            goodHireHeader.getByText(/Pending|Active|Delivered|Cancelled/i),
        ).toHaveCount(0);
        await expect(infoValue(page, 'Memo / POD')).toContainText(memoNumber);
        await expect(infoValue(page, 'Delivery Date')).not.toContainText('—');
        await expect(markDeliveredButton(page)).toHaveCount(0);
        await expect(assignMemoButton(page)).toHaveCount(0);
        await expect(
            page.getByRole('link', { name: /Print Memo/i }).first(),
        ).toBeVisible();
        expect(hire.hirePath).toMatch(/\/broker\/lorry-hires\//);
        await page.screenshot({
            path: `${SHOTS}/view-delivered-with-memo.png`,
            fullPage: true,
        });
    });

    test('No path delivers once; the Memo / POD is assigned later without changing delivery', async ({
        page,
    }) => {
        test.setTimeout(240_000);
        await freshHire(page, 'no');

        await markDeliveredButton(page).click();
        const prompt = page.getByRole('dialog', { name: 'Mark as Delivered' });
        await prompt
            .getByRole('button', { name: 'No — Mark as Delivered' })
            .dblclick();
        await expect(
            page.getByText(
                /marked as delivered\. Memo \/ POD can be assigned later\./,
            ),
        ).toHaveCount(1, { timeout: 20_000 });
        await expect(prompt).toBeHidden();
        await expect(infoValue(page, 'Delivery Status')).toContainText(
            'Delivered',
        );
        await expect(infoValue(page, 'Memo / POD')).toContainText(
            'Not Assigned',
        );
        await expect(markDeliveredButton(page)).toHaveCount(0);
        await expect(assignMemoButton(page)).toBeVisible();
        const deliveryDate = await infoValue(page, 'Delivery Date').innerText();
        await page.screenshot({
            path: `${SHOTS}/view-delivered-no-memo.png`,
            fullPage: true,
        });

        await assignMemoButton(page).click();
        const dialog = page.getByTestId('memo-pod-modal');
        const memoNumber = `MEMO-LATER-${Date.now().toString(36)}`;
        await fillMemo(dialog, memoNumber);
        await expect(
            dialog.getByTestId('memo-pod-mark-delivered-note'),
        ).toBeVisible();
        await dialog.getByRole('button', { name: 'Review Memo / POD' }).click();
        const review = page.getByRole('dialog', {
            name: /^Confirm Memo \/ POD — 1 Bilty$/,
        });
        await expect(
            review.getByTestId('memo-pod-review-delivery'),
        ).toContainText('Delivered');
        await review
            .getByRole('button', { name: 'Assign Memo / POD', exact: true })
            .click();

        await expect(
            page.getByText(
                `Memo / POD ${memoNumber} assigned to 1 Bilty; marked delivered.`,
            ),
        ).toBeVisible({ timeout: 20_000 });
        await expect(infoValue(page, 'Delivery Status')).toContainText(
            'Delivered',
        );
        await expect(infoValue(page, 'Delivery Date')).toHaveText(deliveryDate);
        await expect(infoValue(page, 'Memo / POD')).toContainText(memoNumber);
        await expect(assignMemoButton(page)).toHaveCount(0);
    });

    test('Memo / POD assigned on its own marks the Bilty Delivered', async ({
        page,
    }) => {
        test.setTimeout(240_000);
        await freshHire(page, 'independent');

        await assignMemoButton(page).click();
        const dialog = page.getByTestId('memo-pod-modal');
        const memoNumber = `MEMO-IND-${Date.now().toString(36)}`;
        await fillMemo(dialog, memoNumber);
        await dialog.getByRole('button', { name: 'Review Memo / POD' }).click();
        await page
            .getByRole('dialog', { name: /^Confirm Memo \/ POD — 1 Bilty$/ })
            .getByRole('button', { name: 'Assign Memo / POD', exact: true })
            .click();

        await expect(
            page.getByText(
                `Memo / POD ${memoNumber} assigned to 1 Bilty; marked delivered.`,
            ),
        ).toBeVisible({ timeout: 20_000 });
        await expect(infoValue(page, 'Delivery Status')).toContainText(
            'Delivered',
        );
        const goodHireHeader = page
            .locator('.fb-detail-card-header')
            .filter({ hasText: 'Good Hire Information' })
            .locator('.app-card-header__main');
        await expect(goodHireHeader).toBeVisible();
        await expect(
            goodHireHeader.getByText(/Pending|Active|Delivered|Cancelled/i),
        ).toHaveCount(0);
        await expect(infoValue(page, 'Memo / POD')).toContainText(memoNumber);
        await expect(assignMemoButton(page)).toHaveCount(0);
        await expect(markDeliveredButton(page)).toHaveCount(0);
    });

    test('bulk Memo / POD shows the Selected Bilties table with totals and keeps delivery status', async ({
        page,
    }) => {
        test.setTimeout(300_000);
        const first = await freshHire(page, 'bulk-a');
        const second = await freshHire(page, 'bulk-b');

        await page.goto('/broker/lorry-hires?pending_memo=1');
        for (const hire of [first, second]) {
            await page
                .getByRole('checkbox', {
                    name: `Select hire ${hire.hireNumber}`,
                })
                .check();
        }
        await page
            .getByRole('button', { name: 'Memo / POD', exact: true })
            .click();
        const dialog = page.getByTestId('memo-pod-modal');
        const memoNumber = `MEMO-BULK-${Date.now().toString(36)}`;
        await fillMemo(dialog, memoNumber);

        const table = dialog.getByTestId('memo-pod-selected-bilties');
        await expect(table.locator('thead th')).toHaveText([
            'Bilty Number',
            'Truck Number',
            'Freight Rate',
            'Bilty Amount',
            'Shortage',
            'Damage',
        ]);
        await expect(table.locator('tbody tr')).toHaveCount(2);
        for (const hire of [first, second]) {
            const row = table.locator('tbody tr', { hasText: hire.lrNumber });
            await expect(row.locator('td').nth(2)).toContainText('9,000.00');
            await expect(row.locator('td').nth(3)).toContainText('72,000.00');
            await expect(row.locator('td').nth(4)).toContainText('0.00');
            await expect(row.locator('td').nth(5)).toContainText('0.00');
        }
        const totals = dialog.getByTestId('memo-pod-totals');
        await expect(totals).toContainText('1,44,000.00');
        await expect(
            dialog.getByText('(optional, shared by all)'),
        ).toBeVisible();
        for (const viewport of VIEWPORTS) {
            await page.setViewportSize(viewport);
            await expectFitsViewport(page, dialog);
            await page.screenshot({
                path: `${SHOTS}/bulk-memo-${viewport.width}x${viewport.height}.png`,
            });
        }
        await page.setViewportSize(LAPTOP);

        await dialog.getByRole('button', { name: 'Review Memo / POD' }).click();
        await page
            .getByRole('dialog', {
                name: /^Confirm Memo \/ POD — 2 Bilties$/,
            })
            .waitFor();
        const bulkReview = await certifyConfirmation(
            page,
            'sweep',
            'memo-pod-bulk-review',
        );
        await expect(
            bulkReview
                .getByTestId('memo-pod-review-bilties')
                .locator('tbody tr'),
        ).toHaveCount(2);
        await expect(
            bulkReview.getByTestId('memo-pod-review-delivery'),
        ).toContainText('Delivered');
        await expect(
            bulkReview.getByTestId('memo-pod-review-totals'),
        ).toContainText('1,44,000.00');
        await bulkReview
            .getByRole('button', { name: 'Assign Memo / POD', exact: true })
            .click();
        await expect(
            page.getByText(
                `Memo / POD ${memoNumber} assigned to 2 Bilties; marked delivered.`,
            ),
        ).toBeVisible({ timeout: 20_000 });

        for (const hire of [first, second]) {
            await page.goto(hire.hirePath);
            await expect(infoValue(page, 'Delivery Status')).toContainText(
                'Delivered',
            );
            await expect(infoValue(page, 'Memo / POD')).toContainText(
                memoNumber,
            );
        }
    });
});
