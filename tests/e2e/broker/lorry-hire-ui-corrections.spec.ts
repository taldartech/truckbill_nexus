import { expect, test, type Locator, type Page } from '@playwright/test';
import {
    createBrokerLrViaUi,
    loginAndEnterBrokerBranch,
} from '../fixtures/broker-workflow';

const SHOTS = 'storage/visual-certification/lorry-hire-ui-corrections';
const LAPTOP = { width: 1366, height: 768 };

async function partyValue(page: Page, label: string): Promise<string> {
    const fact = page
        .getByTestId('lorry-hire-section-linked-bilty')
        .locator('.lrf-linked__fact')
        .filter({
            has: page.locator('.lrf-linked__fact-label', { hasText: label }),
        });

    return (await fact.locator('.lrf-linked__fact-value').innerText()).trim();
}

async function expectSingleRow(cards: Locator[]): Promise<void> {
    const boxes = await Promise.all(cards.map((card) => card.boundingBox()));
    const tops = boxes.map((box) => Math.round(box?.y ?? -1));
    expect(new Set(tops).size, `card tops ${tops.join(',')}`).toBe(1);
}

/** A modal must render inside the viewport with focus, close, and reopen without reload. */
async function expectModalOpensClosesReopens(
    page: Page,
    open: () => Promise<void>,
    testId: string,
    label: string,
    readyButton: string,
): Promise<void> {
    for (const attempt of [1, 2]) {
        await open();
        const dialog = page.getByTestId(testId);
        await expect(dialog).toBeVisible({ timeout: 15_000 });
        await expect(
            dialog.getByRole('button', { name: readyButton }),
        ).toBeVisible({ timeout: 15_000 });
        await page.waitForTimeout(300);
        const box = await dialog.boundingBox();
        const viewport = page.viewportSize();
        expect(box, `${label} dialog box`).not.toBeNull();
        expect(box!.y).toBeGreaterThanOrEqual(0);
        expect(box!.y + box!.height).toBeLessThanOrEqual(
            (viewport?.height ?? 0) + 1,
        );
        expect(
            await dialog.evaluate((node) =>
                node.contains(document.activeElement),
            ),
            `${label} focus inside dialog`,
        ).toBe(true);
        if (attempt === 1) {
            await page.screenshot({
                path: `${SHOTS}/${label}-open.png`,
            });
            await dialog
                .getByRole('button', { name: 'Close', exact: true })
                .last()
                .click();
        } else {
            await page.keyboard.press('Escape');
        }
        await expect(dialog).toBeHidden();
    }
}

test.describe('Lorry Hire UI corrections and display formatting', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('create shows bilty parties, customer vs transporter freight and live profit / loss', async ({
        page,
    }) => {
        test.setTimeout(360_000);
        await page.setViewportSize(LAPTOP);
        await loginAndEnterBrokerBranch(page);

        // 8 MT charged at ₹9,000 / MT → customer freight ₹72,000.00.
        const lr = await createBrokerLrViaUi(page, 'UI correction cargo');
        await page.goto(lr.lrPath);
        await page
            .getByRole('link', { name: /Create Lorry Hire|Manage Lorry Hire/i })
            .first()
            .click();
        await expect(
            page.getByRole('heading', { name: /Add New Good Hire/i }),
        ).toBeVisible({ timeout: 15_000 });

        const consignor = await partyValue(page, 'Consignor');
        const consignee = await partyValue(page, 'Consignee');
        expect(consignor).not.toBe('—');
        expect(consignee).not.toBe('—');

        await expect(page.getByText('Freight & Profitability')).toHaveCount(0);
        await expect(page.getByText(/Margin/i)).toHaveCount(0);
        const charges = page.getByTestId('lorry-hire-section-hire-charges');
        await expect(charges.locator('.lrf-step-num')).toHaveText('1');
        await expect(
            page
                .getByTestId('lorry-hire-section-optional-details')
                .locator('.lrf-step-num'),
        ).toHaveText('2');

        await expect(page.getByTestId('hire-charges-weight-0')).toHaveText(
            '8 MT',
        );
        await expect(page.getByTestId('customer_freight_0')).toHaveText(
            '₹72,000.00',
        );
        await expect(
            charges.getByText('Customer Freight · from Bilty'),
        ).toBeVisible();
        await expect(
            charges.getByText('Transporter Freight · payable'),
        ).toBeVisible();

        await page.locator('#rate_type_0').selectOption('per_charged_weight');
        await page.locator('#rate_0').fill('7500');
        await expect(page.getByTestId('line_freight_0')).toHaveText(
            '₹60,000.00',
        );
        const trRate = page.getByTestId('hire-card-tr-rate');
        const tds = page.getByTestId('hire-card-tds');
        const balance = page.getByTestId('hire-card-balance');
        const profit = page.getByTestId('hire-card-profit-loss');
        await expect(trRate).toContainText('₹7,500.00');
        await expect(tds).toContainText(/TDS \(\d+(\.\d{1,2})?%\)/);
        await expect(profit).toContainText('Profit');
        // Profit uses the liability before TDS: 72,000 − 60,000.
        await expect(profit).toContainText('₹12,000.00');
        await expect(profit).toHaveClass(/lrf-metric--tinted-positive/);
        await expect(tds).toHaveClass(/lrf-metric--tinted-warning/);
        await expect(balance).toHaveClass(/lrf-metric--tinted-positive/);
        await expectSingleRow([trRate, tds, balance, profit]);
        await page.screenshot({ path: `${SHOTS}/create-profit.png` });

        await page.locator('#rate_0').fill('9500');
        await expect(profit).toContainText('Loss');
        await expect(profit).toContainText('₹4,000.00');
        await expect(profit).toHaveClass(/lrf-metric--tinted-negative/);
        await page.screenshot({ path: `${SHOTS}/create-loss.png` });
        await page.locator('#rate_0').fill('7500');

        await page.getByRole('button', { name: 'Create Lorry Hire' }).click();
        const review = page.getByRole('dialog');
        await expect(
            review.getByRole('heading', { name: 'Confirm Lorry Hire' }),
        ).toBeVisible();
        await expect(review.getByText(consignor).first()).toBeVisible();
        await expect(review.getByText(consignee).first()).toBeVisible();
        await expect(review.getByText('₹12,000.00').first()).toBeVisible();
        await page.screenshot({ path: `${SHOTS}/create-confirmation.png` });
        await review.getByRole('button', { name: 'Confirm & Create' }).click();
        await expect(page).toHaveURL(/\/broker\/lorry-hires\/[0-9a-f-]+$/, {
            timeout: 30_000,
        });

        await expect(page.getByText(consignor).first()).toBeVisible();
        await expect(page.getByText(consignee).first()).toBeVisible();
        await expect(page.getByText('8 MT').first()).toBeVisible();
        await expect(page.getByText(/8\.000 MT/)).toHaveCount(0);
        const goodHireHeader = page
            .locator('.fb-detail-card-header')
            .filter({ hasText: /^Good hire / })
            .locator('.app-card-header__main');
        await expect(goodHireHeader).toBeVisible();
        await expect(
            goodHireHeader.getByText(/Pending|Active|Delivered|Cancelled/i),
        ).toHaveCount(0);
        await page.screenshot({ path: `${SHOTS}/view.png`, fullPage: true });

        await expectModalOpensClosesReopens(
            page,
            () => page.getByRole('button', { name: 'Voucher Payment' }).click(),
            'voucher-payment-modal',
            'voucher-payment',
            'Submit Payment',
        );
        await expectModalOpensClosesReopens(
            page,
            () =>
                page.getByRole('button', { name: 'Assign Memo / POD' }).click(),
            'memo-pod-modal',
            'assign-memo-pod',
            'Review Memo / POD',
        );
        await expect(page.getByText(consignor).first()).toBeVisible();
    });

    test('edit keeps parties and handles multiple goods rows', async ({
        page,
    }) => {
        test.setTimeout(240_000);
        await page.setViewportSize(LAPTOP);
        await loginAndEnterBrokerBranch(page);
        // Demo fixture: the pending Bilty's hire carries two goods rows.
        await page.goto('/broker/lorry-hires?per_page=50');
        await expect(page.getByTestId('good-hires-register')).toBeVisible({
            timeout: 20_000,
        });
        const editHrefs = await page
            .getByTestId('good-hires-register')
            .locator('a[href$="/edit"]')
            .evaluateAll((links) =>
                links.map((link) => link.getAttribute('href') ?? ''),
            );
        let multiGoods = false;
        for (const href of editHrefs) {
            await page.goto(href);
            await expect(
                page.getByRole('heading', { name: /Edit Good Hire/i }),
            ).toBeVisible({ timeout: 15_000 });
            if (
                (await page.getByTestId('hire-charges-row-1').count()) > 0 &&
                (await page
                    .getByTestId('hire-charges-weight-0')
                    .innerText()) === '0.6 MT' &&
                (await page
                    .getByTestId('hire-charges-weight-1')
                    .innerText()) === '0.4 MT'
            ) {
                multiGoods = true;
                break;
            }
        }
        expect(multiGoods, 'a demo hire with two goods rows').toBe(true);

        expect(await partyValue(page, 'Consignor')).not.toBe('—');
        expect(await partyValue(page, 'Consignee')).not.toBe('—');
        await expect(page.getByTestId('hire-charges-row-1')).toBeVisible();
        await expect(page.getByTestId('hire-charges-weight-0')).toHaveText(
            '0.6 MT',
        );
        await expect(page.getByTestId('hire-charges-weight-1')).toHaveText(
            '0.4 MT',
        );
        await expect(page.getByTestId('customer_freight_total')).toHaveText(
            '₹14,500.00',
        );
        await expect(page.getByTestId('hire-card-tr-rate')).toContainText(
            'Multiple rates',
        );
        await expect(
            page
                .getByTestId('lorry-hire-section-financial-summary')
                .locator('.lrf-step-num'),
        ).toHaveText('3');
        await page.screenshot({
            path: `${SHOTS}/edit-multi-goods.png`,
            fullPage: true,
        });
    });
});
