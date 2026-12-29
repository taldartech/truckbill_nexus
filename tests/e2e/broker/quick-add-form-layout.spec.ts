import { expect, test, type Locator, type Page } from '@playwright/test';
import {
    loginAndEnterBrokerBranch,
    selectMarketVehicle,
} from '../fixtures/broker-workflow';
import { quickAddAction } from '../fixtures/quick-add';

const SCREENSHOTS = 'storage/visual-certification/quick-add';
const PANEL = '[data-searchable-combobox-panel]';
const VIEWPORTS = [
    { width: 1280, height: 800 },
    { width: 1366, height: 768 },
    { width: 1440, height: 900 },
] as const;

/** Design.md "Quick Add Form Standard" sheet widths. */
const SHEET_WIDTH = {
    compact: 440,
    standard: 600,
    driver: 680,
    truck: 720,
    party: 860,
} as const;

type SheetSize = keyof typeof SHEET_WIDTH;

function addButtonFor(scope: Page | Locator, fieldId: string): Locator {
    return quickAddAction(scope, fieldId);
}

/** The Quick Add action in the label row of the field holding `controlSelector`. */
function inlineAddFor(scope: Page | Locator, controlSelector: string): Locator {
    return scope
        .locator(controlSelector)
        .locator('xpath=ancestor::*[.//*[@data-quick-add-action]][1]')
        .locator('[data-quick-add-action]')
        .first();
}

/**
 * Shared Quick Add layout: governed width, compact header, sticky footer on
 * screen with Cancel + action on one row, and the sheet is the top layer.
 */
async function expectQuickAddLayout(
    page: Page,
    sheet: Locator,
    size: SheetSize,
    submitLabel: string,
): Promise<void> {
    await expect(sheet).toBeVisible();
    await expect(sheet).toHaveAttribute('data-quick-add-sheet', size);
    await expect(page.locator(PANEL)).toHaveCount(0);
    // Measure after the slide-in animation settles.
    await expect
        .poll(() => sheet.evaluate((element) => element.getAnimations().length))
        .toBe(0);

    const box = (await sheet.boundingBox())!;
    expect(Math.abs(box.width - SHEET_WIDTH[size])).toBeLessThanOrEqual(1);

    const viewport = page.viewportSize()!;
    const footer = sheet.locator('[data-quick-add-footer]');
    const footerBox = (await footer.boundingBox())!;
    expect(footerBox.y + footerBox.height).toBeLessThanOrEqual(
        viewport.height + 1,
    );

    const cancel = footer.getByRole('button', { name: 'Cancel' });
    const submit = footer.getByRole('button', {
        name: submitLabel,
        exact: true,
    });
    await expect(cancel).toBeVisible();
    await expect(submit).toBeVisible();
    const cancelBox = (await cancel.boundingBox())!;
    const submitBox = (await submit.boundingBox())!;
    expect(Math.abs(cancelBox.y - submitBox.y)).toBeLessThanOrEqual(1);
    expect(cancelBox.x).toBeLessThan(submitBox.x);

    const isTopLayer = await sheet.evaluate((element) => {
        const dialogs = document.querySelectorAll('[role="dialog"]');

        return dialogs[dialogs.length - 1] === element;
    });
    expect(isTopLayer).toBe(true);
}

/** Two fields share a row when their tops align. */
async function expectSameRow(first: Locator, second: Locator): Promise<void> {
    const a = (await first.boundingBox())!;
    const b = (await second.boundingBox())!;
    expect(Math.abs(a.y - b.y)).toBeLessThanOrEqual(1);
    expect(a.x).toBeLessThan(b.x);
}

async function expectNoBodyScroll(sheet: Locator): Promise<void> {
    const overflow = await sheet
        .locator('[data-quick-add-body]')
        .evaluate((body) => body.scrollHeight - body.clientHeight);
    expect(overflow).toBeLessThanOrEqual(1);
}

/** CSS lookup: Radix marks the parent dialog aria-hidden while a nested sheet is open. */
function voucherPaymentDialog(page: Page): Locator {
    return page
        .locator('[role="dialog"]')
        .filter({ has: page.locator('#voucher_payment_mode') });
}

async function cancelSheet(sheet: Locator): Promise<void> {
    await sheet
        .locator('[data-quick-add-footer]')
        .getByRole('button', { name: 'Cancel' })
        .click();
    await expect(sheet).toHaveCount(0);
}

test.describe('Quick Add form standard', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    for (const viewport of VIEWPORTS) {
        const tag = `${viewport.width}x${viewport.height}`;

        test(`Bilty Quick Adds follow the standard layout at ${tag}`, async ({
            page,
        }) => {
            test.setTimeout(180_000);
            await page.setViewportSize(viewport);
            await loginAndEnterBrokerBranch(page);
            await page.goto('/lorry-receipts/create');

            // Truck (Market) — compact two-column grid, Truck Number first and required.
            await page.locator('#vehicle_id-trigger').click();
            await addButtonFor(page, 'vehicle_id').click();
            const truckSheet = page.getByRole('dialog', { name: 'Add Truck' });
            await expectQuickAddLayout(
                page,
                truckSheet,
                'truck',
                'Review & Create',
            );
            await expect(
                truckSheet.locator('#quick-vehicle-reg'),
            ).toBeFocused();
            const truckType = truckSheet.locator('#quick-truck-type');
            await expectSameRow(
                truckSheet.locator('#quick-vehicle-reg'),
                (await truckType.count()) > 0
                    ? truckType
                    : truckSheet.locator('#quick-vehicle-owner-trigger'),
            );
            await expectNoBodyScroll(truckSheet);
            await page.screenshot({
                path: `${SCREENSHOTS}/truck-market-${tag}.png`,
            });

            // Nested Truck Owner — Party sheet with Tax and Compliance (PAN / Declaration / TDS).
            await addButtonFor(truckSheet, 'quick-vehicle-owner').click();
            const ownerSheet = page.getByRole('dialog', {
                name: /Add .*(?:Truck Owner|Transporter)/i,
            });
            await expectQuickAddLayout(
                page,
                ownerSheet,
                'party',
                'Review & Create',
            );
            await expect(
                ownerSheet.getByTestId('party-role-options'),
            ).toContainText('Truck Owner');
            for (const section of [
                'General Information',
                'Contact Information',
                'Address',
                'Tax and Compliance',
            ]) {
                await expect(
                    ownerSheet.getByRole('heading', { name: section }),
                ).toBeVisible();
            }
            await expect(
                ownerSheet.locator('#quick-party-transporter_pan'),
            ).toBeVisible();
            await expect(
                ownerSheet.getByRole('radiogroup', {
                    name: /declaration received/i,
                }),
            ).toBeVisible();
            await expect(ownerSheet.locator('#quick-party-gstin')).toHaveCount(
                0,
            );
            await expectSameRow(
                ownerSheet.locator('#quick-party-name'),
                ownerSheet.locator('#quick-party-short_name'),
            );
            await page.screenshot({
                path: `${SCREENSHOTS}/truck-owner-nested-${tag}.png`,
            });
            await cancelSheet(ownerSheet);
            await expect(truckSheet).toBeVisible();
            await expect(
                truckSheet.locator('#quick-vehicle-owner-trigger'),
            ).toBeFocused();

            // Nested Market Driver — Broker context hides Driver Type (always Temporary).
            await addButtonFor(truckSheet, 'quick-primary-driver').click();
            const driverSheet = page.getByRole('dialog', {
                name: 'Add Driver',
            });
            await expectQuickAddLayout(
                page,
                driverSheet,
                'driver',
                'Review & Create',
            );
            await expect(
                driverSheet.locator('#quick-party-driver_type'),
            ).toHaveCount(0);
            for (const section of [
                'Personal Information',
                'Contact Information',
                'Driving Licence',
                'Address',
            ]) {
                await expect(
                    driverSheet.getByRole('heading', { name: section }),
                ).toBeVisible();
            }
            await page.screenshot({
                path: `${SCREENSHOTS}/driver-broker-nested-${tag}.png`,
            });
            await cancelSheet(driverSheet);
            await expect(
                truckSheet.locator('#quick-primary-driver-trigger'),
            ).toBeFocused();

            // Own vehicle — sectioned layout with nested Truck Type and Tyre Layout Quick Adds.
            const ownRadio = truckSheet.getByRole('radio', {
                name: 'Own',
                exact: true,
            });
            if ((await ownRadio.count()) > 0) {
                await ownRadio.check();
                for (const section of [
                    'Vehicle Information',
                    'Registration Details',
                    'Vehicle Specifications',
                    'Tyre Layout',
                ]) {
                    await expect(
                        truckSheet.getByRole('heading', { name: section }),
                    ).toBeVisible();
                }
                await expect(
                    truckSheet.locator('#quick-vehicle-owner-trigger'),
                ).toHaveCount(0);
                await expectQuickAddLayout(
                    page,
                    truckSheet,
                    'truck',
                    'Review & Create',
                );
                await page.screenshot({
                    path: `${SCREENSHOTS}/truck-own-${tag}.png`,
                });

                await inlineAddFor(truckSheet, '#quick-tyre-layout').click();
                const tyreSheet = page.getByRole('dialog', {
                    name: 'Add Tyre Layout',
                });
                await expectQuickAddLayout(
                    page,
                    tyreSheet,
                    'standard',
                    'Create Tyre Layout',
                );
                await page.screenshot({
                    path: `${SCREENSHOTS}/tyre-layout-nested-${tag}.png`,
                });
                await cancelSheet(tyreSheet);

                await inlineAddFor(truckSheet, '#quick-truck-type').click();
                const truckTypeSheet = page.getByRole('dialog', {
                    name: 'Add Truck Type',
                });
                await expectQuickAddLayout(
                    page,
                    truckTypeSheet,
                    'compact',
                    'Create Truck Type',
                );
                await expectNoBodyScroll(truckTypeSheet);
                await page.screenshot({
                    path: `${SCREENSHOTS}/truck-type-nested-${tag}.png`,
                });
                await cancelSheet(truckTypeSheet);
                await expect(truckSheet).toBeVisible();
            }

            await cancelSheet(truckSheet);
            await expect(page.locator('#vehicle_id-trigger')).toBeFocused();
            await expect(page.locator(PANEL)).toHaveCount(0);

            // Bilty party Quick Add — Consignor shows GST in Tax and Compliance, no TDS panel.
            await selectMarketVehicle(page);
            await expect(page.locator('#lr_number')).toBeVisible();
            await page.locator('#consignor_party_id-trigger').click();
            await addButtonFor(page, 'consignor_party_id').click();
            const consignorSheet = page.getByRole('dialog', {
                name: /Add Customer/i,
            });
            await expectQuickAddLayout(
                page,
                consignorSheet,
                'party',
                'Review & Create',
            );
            await expect(
                consignorSheet.getByTestId('party-role-options'),
            ).toContainText('Customer');
            await expect(
                consignorSheet.getByRole('heading', {
                    name: 'Tax and Compliance',
                }),
            ).toBeVisible();
            await expect(
                consignorSheet.getByTestId('transporter-tds-panel'),
            ).toHaveCount(0);
            await page.screenshot({
                path: `${SCREENSHOTS}/consignor-${tag}.png`,
            });
            await cancelSheet(consignorSheet);
            await expect(
                page.locator('#consignor_party_id-trigger'),
            ).toBeFocused();

            // Goods Type — compact supporting master.
            await addButtonFor(page, 'goods_0_goods_type').click();
            const goodsSheet = page.getByRole('dialog', {
                name: 'Add Goods Type',
            });
            await expectQuickAddLayout(
                page,
                goodsSheet,
                'compact',
                'Create Goods Type',
            );
            await expectNoBodyScroll(goodsSheet);
            await page.screenshot({
                path: `${SCREENSHOTS}/goods-type-${tag}.png`,
            });
            await cancelSheet(goodsSheet);
            await expect(page.locator('[role="dialog"]')).toHaveCount(0);
        });

        test(`Station Quick Add is compact with State and City side by side at ${tag}`, async ({
            page,
        }) => {
            test.setTimeout(90_000);
            await page.setViewportSize(viewport);
            await loginAndEnterBrokerBranch(page);
            await page.goto('/stations');
            const addStation = page.getByRole('button', {
                name: 'Add station',
            });
            await addStation.click();

            const stationSheet = page.getByRole('dialog', {
                name: 'Add Station',
            });
            await expectQuickAddLayout(
                page,
                stationSheet,
                'compact',
                'Create Station',
            );
            await expect(stationSheet.getByText(/station code/i)).toHaveCount(
                0,
            );
            await expectSameRow(
                stationSheet.locator('[id$="state_id-trigger"]'),
                stationSheet.locator('[id$="city_id-trigger"]'),
            );
            await expectNoBodyScroll(stationSheet);
            await page.screenshot({
                path: `${SCREENSHOTS}/station-${tag}.png`,
            });
            await cancelSheet(stationSheet);
            await expect(addStation).toBeFocused();
        });

        test(`Linked Bilty customer Quick Add follows the standard layout at ${tag}`, async ({
            page,
        }) => {
            test.setTimeout(120_000);
            await page.setViewportSize(viewport);
            await loginAndEnterBrokerBranch(page);
            await page.goto('/broker/linked-bilties/create');
            await expect(page.getByTestId('linked-bilty-form')).toBeVisible();
            await selectMarketVehicle(page);

            const customerTrigger = page
                .locator('[id$="_customer-trigger"]')
                .first();
            await expect(customerTrigger).toBeVisible();
            const customerId = (await customerTrigger.getAttribute(
                'id',
            ))!.replace(/-trigger$/, '');
            await customerTrigger.click();
            await addButtonFor(page, customerId).click();
            const customerSheet = page.getByRole('dialog', {
                name: /Add Customer/i,
            });
            await expectQuickAddLayout(
                page,
                customerSheet,
                'party',
                'Review & Create',
            );
            await expect(
                customerSheet.getByTestId('party-role-options'),
            ).toContainText('Customer');
            await page.screenshot({
                path: `${SCREENSHOTS}/linked-bilty-customer-${tag}.png`,
            });
            await cancelSheet(customerSheet);
            await expect(page.locator(`#${customerId}-trigger`)).toBeFocused();
            await expect(page.getByTestId('linked-bilty-form')).toBeVisible();
        });

        test(`Voucher Payment Bank / Cash Quick Add layers above the dialog at ${tag}`, async ({
            page,
        }) => {
            test.setTimeout(120_000);
            await page.setViewportSize(viewport);
            await loginAndEnterBrokerBranch(page);
            await page.goto('/broker/lorry-hires');
            const hireBox = page
                .getByRole('checkbox', { name: /^Select hire / })
                .first();
            await expect(hireBox).toBeVisible({ timeout: 20_000 });
            await hireBox.check();
            await page.getByRole('button', { name: 'Voucher Payment' }).click();

            const payDialog = voucherPaymentDialog(page);
            await expect(payDialog).toBeVisible({ timeout: 15_000 });
            await payDialog
                .locator('#voucher_payment_mode')
                .selectOption('bank');
            await inlineAddFor(
                payDialog,
                '#voucher_bank_cash_account_id-trigger',
            ).click();

            const bankSheet = page.getByRole('dialog', {
                name: 'Add Bank / Cash Account',
            });
            await expectQuickAddLayout(
                page,
                bankSheet,
                'standard',
                'Create Account',
            );
            await expect(payDialog).toBeVisible();
            await expect(
                bankSheet.getByRole('heading', { name: 'Account Information' }),
            ).toBeVisible();
            await expectSameRow(
                bankSheet.locator('#bank-cash-kind'),
                bankSheet.locator('#bank-cash-name'),
            );
            await expectSameRow(
                bankSheet.locator('#bank-cash-bank-name'),
                bankSheet.locator('#bank-cash-holder'),
            );
            await expectSameRow(
                bankSheet.locator('#bank-cash-account-number'),
                bankSheet.locator('#bank-cash-ifsc'),
            );
            await expectNoBodyScroll(bankSheet);
            await page.screenshot({
                path: `${SCREENSHOTS}/bank-account-${tag}.png`,
            });

            // Cash accounts hide the bank-only fields.
            await bankSheet.locator('#bank-cash-kind').selectOption('cash');
            await expect(
                bankSheet.locator('#bank-cash-account-number'),
            ).toHaveCount(0);
            await expect(bankSheet.locator('#bank-cash-bank-name')).toHaveCount(
                0,
            );
            await page.screenshot({
                path: `${SCREENSHOTS}/cash-account-${tag}.png`,
            });

            // Client validation stays inside the sheet; the parent dialog is untouched.
            await bankSheet
                .locator('[data-quick-add-footer]')
                .getByRole('button', { name: 'Create Account' })
                .click();
            await expect(
                bankSheet.getByText('Name is required.'),
            ).toBeVisible();
            await expect(bankSheet).toBeVisible();
            await expect(payDialog).toBeVisible();

            await cancelSheet(bankSheet);
            await expect(payDialog).toBeVisible();
            await expect(
                payDialog.locator('#voucher_bank_cash_account_id-trigger'),
            ).toBeFocused();
            await expect(page.locator(PANEL)).toHaveCount(0);
        });
    }

    test('Quick Add create from the Voucher Payment dialog auto-selects and keeps parent values', async ({
        page,
    }) => {
        test.setTimeout(150_000);
        await page.setViewportSize({ width: 1366, height: 768 });
        await loginAndEnterBrokerBranch(page);
        await page.goto('/broker/lorry-hires');
        const hireBox = page
            .getByRole('checkbox', { name: /^Select hire / })
            .first();
        await expect(hireBox).toBeVisible({ timeout: 20_000 });
        await hireBox.check();
        await page.getByRole('button', { name: 'Voucher Payment' }).click();

        const payDialog = voucherPaymentDialog(page);
        await expect(payDialog).toBeVisible({ timeout: 15_000 });
        const remark = `E2E Quick Add remark ${Date.now().toString(36)}`;
        await payDialog.locator('#voucher_payment_mode').selectOption('cash');
        await payDialog.locator('#voucher_remark').fill(remark);

        await inlineAddFor(
            payDialog,
            '#voucher_bank_cash_account_id-trigger',
        ).click();
        const bankSheet = page.getByRole('dialog', {
            name: 'Add Bank / Cash Account',
        });
        await expect(bankSheet).toBeVisible();
        const accountName = `E2E QA Cash ${Date.now().toString(36)}`;
        await bankSheet.locator('#bank-cash-kind').selectOption('cash');
        await bankSheet.locator('#bank-cash-name').fill(accountName);
        await bankSheet
            .locator('[data-quick-add-footer]')
            .getByRole('button', { name: 'Create Account' })
            .click();

        // Returning from the confirmation keeps every entered value.
        const confirm = page.getByRole('dialog', {
            name: 'Confirm Bank / Cash Account',
        });
        await expect(confirm).toBeVisible();
        await expect(confirm.getByTestId('account-kind')).toHaveText(
            'Cash Account',
        );
        await expect(confirm).toContainText(accountName);
        // Cash accounts show only the fields that apply to them.
        await expect(confirm).not.toContainText('IFSC');
        await confirm.getByRole('button', { name: 'Back to Edit' }).click();
        await expect(confirm).toHaveCount(0);
        await expect(bankSheet).toBeVisible();
        await expect(bankSheet.locator('#bank-cash-name')).toHaveValue(
            accountName,
        );
        await expect(bankSheet.locator('#bank-cash-kind')).toHaveValue('cash');

        await bankSheet
            .locator('[data-quick-add-footer]')
            .getByRole('button', { name: 'Create Account' })
            .click();
        await page
            .getByRole('dialog', { name: 'Confirm Bank / Cash Account' })
            .getByRole('button', { name: 'Confirm & Create' })
            .click();

        await expect(bankSheet).toHaveCount(0, { timeout: 15_000 });
        await expect(payDialog).toBeVisible();
        await expect(
            payDialog.locator('#voucher_bank_cash_account_id-trigger'),
        ).toContainText(accountName);
        await expect(payDialog.locator('#voucher_remark')).toHaveValue(remark);
        await expect(payDialog.locator('#voucher_payment_mode')).toHaveValue(
            'cash',
        );
        await expect(page.locator(PANEL)).toHaveCount(0);
        await page.screenshot({
            path: `${SCREENSHOTS}/voucher-cash-auto-selected-1366x768.png`,
        });
    });
});
