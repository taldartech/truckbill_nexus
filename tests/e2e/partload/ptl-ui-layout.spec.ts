import { expect, test, type Locator, type Page } from '@playwright/test';
import {
    createPartloadLrViaUi,
    loginAndEnterPartloadBranch,
    selectOptionAt,
} from '../fixtures/partload-workflow';

/**
 * Partload final UI layout certification — bounding-box assertions and Quick Add.
 * Evidence: storage/app/e2e/partload-ui-final/
 * Requires: E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.
 */

const VIEWPORTS = [
    { name: 'desktop-1920', width: 1920, height: 1080 },
    { name: 'laptop-1536', width: 1536, height: 864 },
    { name: 'laptop-1440', width: 1440, height: 900 },
    { name: 'laptop-1366', width: 1366, height: 768 },
    { name: 'tablet-1024', width: 1024, height: 768 },
    { name: 'tablet-768', width: 768, height: 1024 },
    { name: 'mobile-390', width: 390, height: 844 },
] as const;

const EVIDENCE = 'storage/app/e2e/partload-ui-final';

type Box = { x: number; y: number; width: number; height: number };

function intersects(a: Box, b: Box): boolean {
    return !(
        a.x + a.width <= b.x ||
        b.x + b.width <= a.x ||
        a.y + a.height <= b.y ||
        b.y + b.height <= a.y
    );
}

async function boxOf(locator: Locator): Promise<Box> {
    const box = await locator.boundingBox();
    if (!box) {
        throw new Error('Missing bounding box');
    }
    return box;
}

async function assertNoPageOverflow(page: Page): Promise<void> {
    const overflow = await page.evaluate(() => {
        const root = document.documentElement;
        return {
            scrollWidth: root.scrollWidth,
            clientWidth: root.clientWidth,
        };
    });
    expect(
        overflow.scrollWidth,
        'page must not have unintended horizontal overflow',
    ).toBeLessThanOrEqual(overflow.clientWidth + 2);
}

async function assertQuickAddAligned(
    page: Page,
    control: Locator,
): Promise<void> {
    const id = await control.getAttribute('id');
    const labelRow =
        id !== null
            ? page.locator(`[data-searchable-combobox-label-row="${id}"]`)
            : page.locator('[data-searchable-combobox-label-row="missing"]');
    if ((await labelRow.count()) > 0) {
        await expect(labelRow).toBeVisible();
        const add = labelRow.locator('[data-quick-add-action]');
        if ((await add.count()) === 0) {
            return;
        }
        await expect(add).toBeVisible();
        const trigger = id !== null ? page.locator(`#${id}-trigger`) : control;
        const labelBox = await boxOf(labelRow);
        const addBox = await boxOf(add.first());
        const triggerBox = await boxOf(trigger);
        expect(addBox.y).toBeGreaterThanOrEqual(labelBox.y - 2);
        expect(addBox.y + addBox.height).toBeLessThanOrEqual(
            labelBox.y + labelBox.height + 2,
        );
        expect(triggerBox.y).toBeGreaterThanOrEqual(
            labelBox.y + labelBox.height - 2,
        );
        expect(intersects(addBox, triggerBox)).toBe(false);
        expect(addBox.width).toBeGreaterThan(20);

        return;
    }

    const group = control.locator(
        'xpath=ancestor::*[@data-quick-add-control][1]',
    );
    await expect(group).toBeVisible();
    const add = group.locator('[data-quick-add-action]');
    if ((await add.count()) === 0) {
        return;
    }
    await expect(add).toBeVisible();
    const groupBox = await boxOf(group);
    const controlBox = await boxOf(control);
    const addBox = await boxOf(add.first());
    // Approved layout: green "+ Add" sits above the input, right-aligned.
    expect(addBox.y + addBox.height).toBeLessThanOrEqual(controlBox.y + 4);
    expect(intersects(addBox, controlBox)).toBe(false);
    expect(addBox.width).toBeGreaterThan(20);
    expect(addBox.x + addBox.width).toBeGreaterThan(
        groupBox.x + groupBox.width * 0.5,
    );
    expect(controlBox.width).toBeGreaterThan(groupBox.width * 0.85);
}

async function assertPartyAddNotOverlappingLabel(page: Page): Promise<void> {
    // Partload bilty form has Consignor / Consignee only. Billing customer is
    // derived from the selected payment term (no separate control).
    for (const id of ['consignor_party_id', 'consignee_party_id']) {
        const labelRow = page.locator(
            `[data-searchable-combobox-label-row="${id}"]`,
        );
        const add = page
            .locator(`#${id}-trigger`)
            .locator(
                'xpath=ancestor::*[@data-quick-add-control][1]//button[@data-quick-add-action]',
            );
        if ((await add.count()) === 0) {
            continue;
        }
        await expect(add).toBeVisible();
        await expect(add).toBeEnabled();
        const labelBox = await boxOf(labelRow);
        const addBox = await boxOf(add);
        expect(
            intersects(labelBox, addBox),
            `${id} Add must not intersect the field label`,
        ).toBe(false);
        const group = page
            .locator(`#${id}-trigger`)
            .locator('xpath=ancestor::*[@data-quick-add-control][1]');
        const groupBox = await boxOf(group);
        expect(addBox.x).toBeGreaterThanOrEqual(groupBox.x - 1);
        expect(addBox.x + addBox.width).toBeLessThanOrEqual(
            groupBox.x + groupBox.width + 1,
        );
    }
}

test.describe('Partload final UI layout', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('layout assertions across viewports', async ({ page }, testInfo) => {
        test.setTimeout(360_000);
        const evidenceDir = testInfo.outputPath('partload-ui-final');
        await loginAndEnterPartloadBranch(page);

        for (const viewport of VIEWPORTS) {
            await page.setViewportSize({
                width: viewport.width,
                height: viewport.height,
            });
            await page.goto('/partload/bilties/create');
            await expect(
                page.getByRole('heading', { name: /Add Partload Bilty/i }),
            ).toBeVisible({ timeout: 20_000 });

            await assertPartyAddNotOverlappingLabel(page);
            await assertQuickAddAligned(page, page.locator('#from_station_id'));
            await assertQuickAddAligned(page, page.locator('#to_station_id'));
            await assertQuickAddAligned(
                page,
                page.locator('select[name="goods[0][goods_type_id]"]'),
            );
            await assertQuickAddAligned(
                page,
                page.locator('select[name="goods[0][package_type_id]"]'),
            );

            const rateType = page.locator(
                'select[name="goods[0][freight_rate_type]"]',
            );
            await expect(rateType).toBeVisible();
            const rateBox = await boxOf(rateType);
            expect(rateBox.width).toBeGreaterThan(120);

            // Measure the visible searchable select trigger, not the visually hidden native <select>.
            const goodsTrigger = page.locator('#goods-0-goods-type-trigger');
            await expect(goodsTrigger).toBeVisible();
            const goodsBox = await boxOf(goodsTrigger);
            expect(goodsBox.width).toBeGreaterThan(90);

            if (viewport.width >= 1024) {
                await assertNoPageOverflow(page);
            }

            await page.screenshot({
                path: `${evidenceDir}/create-${viewport.name}.png`,
                fullPage: true,
            });
            await page.screenshot({
                path: `${EVIDENCE}/create-${viewport.name}.png`,
                fullPage: true,
            });
        }
    });

    test('party cards and goods table evidence', async ({ page }, testInfo) => {
        test.setTimeout(240_000);
        const evidenceDir = testInfo.outputPath('partload-ui-final');
        await loginAndEnterPartloadBranch(page);
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.goto('/partload/bilties/create');
        await expect(
            page.getByRole('heading', { name: /Add Partload Bilty/i }),
        ).toBeVisible({ timeout: 20_000 });

        await expect(
            page.getByText('Consignor', { exact: true }).first(),
        ).toBeVisible();
        await expect(page.locator('.lrf-party-card__badge')).toHaveCount(0);

        await page.screenshot({
            path: `${evidenceDir}/booking-section.png`,
            fullPage: false,
        });
        await page
            .locator('#consignor_party_id-trigger')
            .scrollIntoViewIfNeeded();
        await page.screenshot({
            path: `${evidenceDir}/party-cards.png`,
            fullPage: false,
        });
        await page
            .locator('select[name="goods[0][freight_rate_type]"]')
            .scrollIntoViewIfNeeded();
        await page.screenshot({
            path: `${evidenceDir}/goods-one-row.png`,
            fullPage: false,
        });

        await page.getByRole('button', { name: /Add Goods Row/i }).click();
        await expect(
            page.locator('select[name="goods[1][goods_type_id]"]'),
        ).toBeVisible();
        await page.screenshot({
            path: `${evidenceDir}/goods-multi-row.png`,
            fullPage: false,
        });

        await page.screenshot({
            path: `${evidenceDir}/full-create-form.png`,
            fullPage: true,
        });
        await page.screenshot({
            path: `${EVIDENCE}/full-create-form.png`,
            fullPage: true,
        });

        // Validation error state without destroying layout
        await page
            .getByRole('button', { name: /Review & Save Bilty/i })
            .click();
        await page.waitForTimeout(500);
        await page.screenshot({
            path: `${evidenceDir}/validation-error-state.png`,
            fullPage: true,
        });
    });

    test('quick add masters then save bilty', async ({ page }, testInfo) => {
        test.setTimeout(480_000);
        const evidenceDir = testInfo.outputPath('partload-ui-final');
        const stamp = Date.now().toString(36);
        await loginAndEnterPartloadBranch(page);
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.goto('/partload/bilties/create');
        await expect(
            page.getByRole('heading', { name: /Add Partload Bilty/i }),
        ).toBeVisible({ timeout: 20_000 });

        const paymentBefore = await page
            .locator('#freight_payment_term')
            .inputValue();

        async function pickStateCity(scope: Locator) {
            await scope.locator('#state_id-trigger').click();
            await page
                .locator(
                    '[data-searchable-combobox-panel] input[type="search"]',
                )
                .fill('Maharashtra');
            await page
                .locator('[data-searchable-combobox-panel]')
                .getByRole('option', { name: /^Maharashtra$/i })
                .click();
            await scope.locator('#city_id-trigger').click();
            await page
                .locator(
                    '[data-searchable-combobox-panel] input[type="search"]',
                )
                .fill('Mumbai');
            await page
                .locator('[data-searchable-combobox-panel]')
                .getByRole('option')
                .first()
                .click();
        }

        // From Station Quick Add
        const fromAdd = page.locator(
            '[data-searchable-combobox-label-row="from_station_id"] [data-quick-add-action]',
        );
        if ((await fromAdd.count()) > 0) {
            await fromAdd.click();
            const sheet = page.getByRole('dialog', { name: /Add Station/i });
            await expect(sheet).toBeVisible({ timeout: 10_000 });
            await sheet.locator('#station-name').fill(`QA Station ${stamp}`);
            await pickStateCity(sheet);
            await sheet
                .getByRole('button', { name: /Create Station|Review/i })
                .click();
            const stationConfirm = page.getByTestId('confirmation-dialog');
            await expect(stationConfirm).toBeVisible({ timeout: 15_000 });
            await stationConfirm.getByTestId('confirmation-confirm').click();
            await expect(sheet).toHaveCount(0, { timeout: 20_000 });
            await expect(page.locator('#from_station_id')).not.toHaveValue('', {
                timeout: 20_000,
            });
        }

        expect(await page.locator('#freight_payment_term').inputValue()).toBe(
            paymentBefore,
        );

        // Party Quick Add — Consignor
        const consignorGroupAdd = page
            .locator('#consignor_party_id-trigger')
            .locator(
                'xpath=ancestor::*[@data-quick-add-control][1]//button[@data-quick-add-action]',
            );
        if ((await consignorGroupAdd.count()) > 0) {
            await consignorGroupAdd.click();
            const partySheet = page.getByRole('dialog', {
                name: /Add Consignor/i,
            });
            await expect(partySheet).toBeVisible({ timeout: 10_000 });
            await partySheet
                .locator('#quick-party-name')
                .fill(`QA Consignor ${stamp}`);
            await partySheet
                .locator('#quick-party-contact_number')
                .fill('9876501234');
            await pickStateCity(partySheet);
            await partySheet
                .getByRole('button', { name: 'Review & Create' })
                .click();
            const partyConfirm = page.getByTestId('confirmation-dialog');
            await expect(partyConfirm).toBeVisible({ timeout: 15_000 });
            await partyConfirm.getByTestId('confirmation-confirm').click();
            await expect(partySheet).toHaveCount(0, { timeout: 20_000 });
            await expect(page.locator('#consignor_party_id')).not.toHaveValue(
                '',
                { timeout: 20_000 },
            );
        }

        const consignorAfterQuickAdd = await page
            .locator('#consignor_party_id')
            .inputValue();
        const fromAfterQuickAdd = await page
            .locator('#from_station_id')
            .inputValue();
        expect(consignorAfterQuickAdd || fromAfterQuickAdd).not.toBe('');

        // Complete remaining fields on the same form (preserve Quick Add selections).
        // TBB derives billing customer from Consignor — there is no separate
        // #billing_customer_party_id control on the reconstructed Partload form.
        await page
            .locator('#freight_payment_term')
            .selectOption('tbb')
            .catch(async () => {
                await page
                    .locator('#freight_payment_term')
                    .selectOption({ label: /To Be Billed|TBB/i });
            });
        if ((await page.locator('#consignee_party_id').inputValue()) === '') {
            await selectOptionAt(page, '#consignee_party_id', 0);
        }
        if ((await page.locator('#to_station_id').inputValue()) === '') {
            await selectOptionAt(page, '#to_station_id', 1).catch(async () => {
                await selectOptionAt(page, '#to_station_id', 0);
            });
        }
        if ((await page.locator('#consignor_party_id').inputValue()) === '') {
            await selectOptionAt(page, '#consignor_party_id', 0);
        }
        if ((await page.locator('#from_station_id').inputValue()) === '') {
            await selectOptionAt(page, '#from_station_id', 0);
        }

        await selectOptionAt(page, 'select[name="goods[0][goods_type_id]"]', 0);
        await selectOptionAt(
            page,
            'select[name="goods[0][package_type_id]"]',
            0,
        );
        await page
            .locator('input[name="goods[0][goods_description]"]')
            .fill(`QA Goods ${stamp}`);
        await page
            .locator('input[name="goods[0][package_count]"]')
            .locator('visible=true')
            .fill('3');
        await page.getByLabel('Actual weight KG row 1').fill('1250');
        await page.getByLabel('Charged weight KG row 1').fill('1250');
        await page
            .locator('select[name="goods[0][freight_rate_type]"]')
            .selectOption('fixed_amount')
            .catch(async () => {
                await page
                    .locator('select[name="goods[0][freight_rate_type]"]')
                    .selectOption({ label: /Fixed/i });
            });
        await page
            .locator('input[name="goods[0][freight_rate]"]')
            .locator('visible=true')
            .fill('1500');

        // Quick Add selections must still be present after completing the form.
        if (fromAfterQuickAdd !== '') {
            expect(await page.locator('#from_station_id').inputValue()).toBe(
                fromAfterQuickAdd,
            );
        }
        if (consignorAfterQuickAdd !== '') {
            expect(await page.locator('#consignor_party_id').inputValue()).toBe(
                consignorAfterQuickAdd,
            );
        }

        await page
            .getByRole('button', { name: /Review & Save Bilty/i })
            .click();
        const dialog = page.getByTestId('confirmation-dialog');
        await expect(dialog).toBeVisible({ timeout: 15_000 });
        await page.screenshot({
            path: `${evidenceDir}/confirmation-dialog.png`,
            fullPage: false,
        });
        await page.screenshot({
            path: `${EVIDENCE}/confirmation-dialog.png`,
            fullPage: false,
        });
        await dialog.getByRole('button', { name: 'Confirm & Create' }).click();
        await expect(page).toHaveURL(/\/partload\/bilties\//, {
            timeout: 30_000,
        });
        await page.screenshot({
            path: `${evidenceDir}/bilty-saved-after-quick-add.png`,
            fullPage: true,
        });
        await page.screenshot({
            path: `${EVIDENCE}/bilty-saved-after-quick-add.png`,
            fullPage: true,
        });
    });

    test('edit form and workflow smoke evidence', async ({
        page,
    }, testInfo) => {
        test.setTimeout(480_000);
        const evidenceDir = testInfo.outputPath('partload-ui-final');
        await loginAndEnterPartloadBranch(page);
        const created = await createPartloadLrViaUi(
            page,
            `Layout Edit ${Date.now().toString(36)}`,
        );
        expect(created.lrPath).toContain('/partload/bilties/');

        await page.goto(`${created.lrPath}/edit`);
        await expect(
            page.getByRole('heading', { name: /Edit Partload Bilty/i }),
        ).toBeVisible({ timeout: 20_000 });
        await assertPartyAddNotOverlappingLabel(page);
        await page.screenshot({
            path: `${evidenceDir}/edit-form.png`,
            fullPage: true,
        });
        await page.screenshot({
            path: `${EVIDENCE}/edit-form.png`,
            fullPage: true,
        });
    });
});
