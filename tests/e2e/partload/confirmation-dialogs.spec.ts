import { expect, test, type Locator, type Page } from '@playwright/test';
import {
    createPartloadLrViaUi,
    fillPartloadBiltyForm,
    fillPartloadChallanForm,
    loginAndEnterPartloadBranch,
    readCreatedPartloadLr,
    selectOptionAt,
} from '../fixtures/partload-workflow';
import { certifyConfirmation } from '../fixtures/confirmation-certification';

/**
 * Partload confirmations (Area D) across the Bilty → Challan → Main Challan →
 * Inward → Delivery Receipt → Invoice lifecycle. Destructive dialogs are
 * reviewed and dismissed; the main challan and the invoice created here are
 * cancelled through their confirmations so no draft documents remain.
 */
const DELIVERY_RECEIPT_SHOW_URL =
    /\/partload\/delivery-receipts\/(?!create)[^/?]+$/;
const LONG_GOODS =
    'Industrial hydraulic pump assemblies with spare impellers, gaskets and calibration certificates';

function confirmationDialog(page: Page): Locator {
    return page.getByTestId('confirmation-dialog');
}

async function dismiss(page: Page): Promise<void> {
    await confirmationDialog(page)
        .getByRole('button', { name: /^(Back to Edit|Go Back)$/ })
        .click();
    await expect(confirmationDialog(page)).toHaveCount(0);
}

async function confirm(page: Page, remark?: string): Promise<void> {
    const dialog = confirmationDialog(page);
    if (remark !== undefined) {
        await dialog.locator('#confirmation-reason').fill(remark);
    }
    await dialog.getByTestId('confirmation-confirm').click();
    const confirmError = dialog.getByTestId('confirmation-error');
    await expect
        .poll(
            async () => {
                if ((await dialog.count()) === 0 || (await dialog.isHidden())) {
                    return 'hidden';
                }
                if (
                    (await confirmError.count()) > 0 &&
                    (await confirmError.isVisible())
                ) {
                    const message = (await confirmError.innerText()).trim();
                    throw new Error(
                        `Confirmation failed: ${message || 'unknown validation error'}`,
                    );
                }
                return 'pending';
            },
            { timeout: 30_000 },
        )
        .toBe('hidden');
}

async function waitForToastsToClear(page: Page): Promise<void> {
    await expect(page.locator('[data-sonner-toast]')).toHaveCount(0, {
        timeout: 15_000,
    });
}

test.describe('Partload confirmation dialogs', () => {
    test.beforeEach(async ({ page }) => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
        test.setTimeout(900_000);
        await page.setViewportSize({ width: 1440, height: 900 });
        await loginAndEnterPartloadBranch(page);
    });

    test('lifecycle confirmations render at every certified resolution', async ({
        page,
    }) => {
        const goods = `${LONG_GOODS} ${Date.now()}`;
        const dialog = confirmationDialog(page);

        const bilty =
            await test.step('Bilty create, edit, cancel and delete reviews', async () => {
                await fillPartloadBiltyForm(page, goods);
                await page
                    .getByRole('button', { name: 'Review & Save Bilty' })
                    .click();
                await expect(dialog).toHaveAttribute(
                    'data-confirmation-tone',
                    'create',
                );
                await certifyConfirmation(
                    page,
                    'partload',
                    'bilty-create-long-goods',
                );
                await dismiss(page);
                await expect(
                    page.locator('input[name="goods[0][goods_description]"]'),
                ).toHaveValue(goods);
                await page
                    .getByRole('button', { name: 'Review & Save Bilty' })
                    .click();
                await dialog
                    .getByRole('button', { name: 'Confirm & Create' })
                    .click();
                const created = await readCreatedPartloadLr(page, goods);

                await page.getByRole('link', { name: 'Edit Bilty' }).click();
                await page
                    .locator('input[name="goods[0][freight_rate]"]')
                    .locator('visible=true')
                    .fill('2750');
                await page
                    .getByRole('button', { name: 'Review & Update Bilty' })
                    .click();
                await expect(
                    dialog.getByTestId('change-comparison-table'),
                ).toBeVisible();
                await certifyConfirmation(
                    page,
                    'partload',
                    'bilty-edit-comparison',
                );
                await dismiss(page);

                await page.goto(created.lrPath);
                await page
                    .getByRole('button', { name: 'Cancel', exact: true })
                    .click();
                await expect(dialog).toHaveAttribute(
                    'data-confirmation-tone',
                    'cancel',
                );
                await certifyConfirmation(page, 'partload', 'bilty-cancel');
                await dismiss(page);

                await page.goto('/partload/bilties');
                const row = page
                    .locator('table tbody tr')
                    .filter({ hasText: created.lrNumber ?? goods })
                    .first();
                await row.getByRole('button', { name: 'Delete Bilty' }).click();
                await expect(dialog).toHaveAttribute(
                    'data-confirmation-tone',
                    'delete',
                );
                await certifyConfirmation(page, 'partload', 'bilty-delete');
                await dismiss(page);

                return created;
            });

        const second = await createPartloadLrViaUi(
            page,
            `Second consignment ${Date.now()}`,
        );
        const lrNumbers = [bilty.lrNumber, second.lrNumber].filter(
            (value): value is string => value !== null,
        );

        const challanPath =
            await test.step('Challan draft, dispatch and cancel reviews', async () => {
                await fillPartloadChallanForm(page, lrNumbers);
                await page
                    .getByRole('button', { name: 'Review & Save Draft' })
                    .click();
                await expect(
                    dialog
                        .getByTestId('challan-bilties-review')
                        .getByText(lrNumbers[0], { exact: true }),
                ).toBeVisible();
                await certifyConfirmation(
                    page,
                    'partload',
                    'challan-create-bulk',
                );
                await confirm(page);
                await expect(page).toHaveURL(
                    /\/partload\/challans\/(?!create$)[^/]+$/,
                    {
                        timeout: 30_000,
                    },
                );
                await waitForToastsToClear(page);

                await page
                    .getByRole('button', { name: 'Dispatch', exact: true })
                    .click();
                await certifyConfirmation(page, 'partload', 'challan-dispatch');
                await dismiss(page);
                await page
                    .getByRole('button', { name: 'Cancel Challan' })
                    .click();
                await certifyConfirmation(
                    page,
                    'partload',
                    'challan-cancel-draft',
                );
                await dismiss(page);

                return page.url();
            });
        const challanNumber = (await page.title()).match(
            /Challan\s+(\S+)/i,
        )?.[1];

        await test.step('Main challan create, dispatch and cancel reviews', async () => {
            await page.goto('/partload/main-challans/create');
            const pick = page
                .locator('table tbody tr')
                .filter({ hasText: challanNumber ?? '' })
                .locator('input[type="checkbox"][aria-label^="Select"]')
                .first();
            await expect(pick).toBeVisible({ timeout: 20_000 });
            await pick.check();
            await selectOptionAt(page, '#from_station_id', 0);
            await selectOptionAt(page, '#to_station_id', 1);
            await selectOptionAt(page, '#vehicle_id', 0);
            await selectOptionAt(page, '#driver_party_id', 0);
            await page.locator('#truck_freight').fill('125000');
            await page
                .getByRole('button', { name: 'Review & Save Draft' })
                .click();
            await certifyConfirmation(page, 'partload', 'main-challan-create');
            await confirm(page);
            await expect(page).toHaveURL(
                /\/partload\/main-challans\/(?!create$)[^/]+$/,
                {
                    timeout: 30_000,
                },
            );
            await waitForToastsToClear(page);

            await page
                .getByRole('button', { name: 'Dispatch', exact: true })
                .click();
            await certifyConfirmation(
                page,
                'partload',
                'main-challan-dispatch',
            );
            await dismiss(page);
            await page
                .getByRole('button', { name: 'Cancel Main Challan' })
                .click();
            await certifyConfirmation(page, 'partload', 'main-challan-cancel');
            await confirm(page, 'Released by confirmation certification');
        });

        await test.step('Dispatched challan inward and cancel reviews', async () => {
            await page.goto(challanPath);
            await page
                .getByRole('button', { name: 'Dispatch', exact: true })
                .click();
            await confirm(page);
            await waitForToastsToClear(page);

            await page.getByRole('button', { name: 'Create Inward' }).click();
            await certifyConfirmation(
                page,
                'partload',
                'challan-create-inward',
            );
            await dismiss(page);
            await page.getByRole('button', { name: 'Cancel Challan' }).click();
            await certifyConfirmation(
                page,
                'partload',
                'challan-cancel-dispatched',
            );
            await dismiss(page);

            await page
                .getByRole('link', { name: /Receive Inward|Inward Entry/i })
                .click();
            const packages = page.locator(
                'table tbody input[inputmode="numeric"], table tbody input[type="number"][step="1"]',
            );
            await expect(packages.first()).toBeVisible({ timeout: 20_000 });
            await packages.first().fill('99');
            await page
                .getByRole('button', { name: 'Review Inward Entry' })
                .click();
            await expect(
                dialog.getByTestId('inward-over-received'),
            ).toBeVisible();
            await expect(
                dialog.getByTestId('confirmation-confirm'),
            ).toBeDisabled();
            await certifyConfirmation(
                page,
                'partload',
                'inward-over-received-blocked',
            );
            await dismiss(page);
            await packages.first().fill('5');
            await page
                .getByRole('button', { name: 'Review Inward Entry' })
                .click();
            await certifyConfirmation(page, 'partload', 'inward-create');
            await confirm(page);
            await expect(page).toHaveURL(
                /\/partload\/inwards\/(?!create)[^/]+$/,
                {
                    timeout: 30_000,
                },
            );
        });

        await test.step('Delivery receipt create, edit and delete reviews', async () => {
            await page.goto('/partload/pending-delivery');
            const pendingRow = (lrNumber: string) =>
                page
                    .locator('table tbody tr')
                    .filter({ hasText: lrNumber })
                    .first();

            await pendingRow(lrNumbers[1])
                .getByRole('link', { name: /Delivery|DR|Create/i })
                .first()
                .click();
            await page.locator('#payment_mode').selectOption('cash');
            await selectOptionAt(page, '#bank_cash_account_id', 0);
            await page.locator('#handling_charge').fill('1234567.5');
            await page
                .getByRole('button', { name: 'Review Delivery Receipt' })
                .click();
            await expect(
                dialog.getByTestId('delivery-receipt-summary'),
            ).toContainText('Collected');
            await certifyConfirmation(
                page,
                'partload',
                'delivery-receipt-cash-large',
            );
            await dismiss(page);
            await page.locator('#payment_mode').selectOption('due');
            await selectOptionAt(page, '#payment_due_from_party_id', 0);
            await page.locator('#handling_charge').fill('0');
            await page
                .getByRole('button', { name: 'Review Delivery Receipt' })
                .click();
            await confirm(page);
            await expect(page).toHaveURL(DELIVERY_RECEIPT_SHOW_URL, {
                timeout: 30_000,
            });

            await page.goto('/partload/pending-delivery');
            await pendingRow(lrNumbers[0])
                .getByRole('link', { name: /Delivery|DR|Create/i })
                .first()
                .click();
            await page.locator('#payment_mode').selectOption('due');
            await selectOptionAt(page, '#payment_due_from_party_id', 0);
            await page.locator('#delivery_charge').fill('850');
            await page
                .getByRole('button', { name: 'Review Delivery Receipt' })
                .click();
            await expect(
                dialog.getByTestId('delivery-receipt-summary'),
            ).toContainText('Outstanding (Due)');
            await certifyConfirmation(page, 'partload', 'delivery-receipt-due');
            await confirm(page);
            await expect(page).toHaveURL(DELIVERY_RECEIPT_SHOW_URL, {
                timeout: 30_000,
            });
            await waitForToastsToClear(page);
            const receiptPath = page.url();

            await page.getByRole('link', { name: 'Edit', exact: true }).click();
            await page.locator('#delivery_charge').fill('1350');
            await page
                .locator('#edit_remark')
                .fill('Delivery charge corrected after unloading');
            await page
                .getByRole('button', { name: 'Review Delivery Receipt Update' })
                .click();
            await expect(
                dialog.getByTestId('change-comparison-table'),
            ).toBeVisible();
            await certifyConfirmation(
                page,
                'partload',
                'delivery-receipt-edit-comparison',
            );
            await dismiss(page);

            await page.goto(receiptPath);
            await page
                .getByRole('button', { name: 'Delete Delivery Receipt' })
                .click();
            await certifyConfirmation(
                page,
                'partload',
                'delivery-receipt-delete',
            );
            await dismiss(page);
        });

        await test.step('Invoice create, receipt and cancel reviews', async () => {
            const selectCustomerWithBilties = async (): Promise<void> => {
                const customerSelect = page.locator(
                    '#billing_customer_party_id',
                );
                const options = customerSelect.locator(
                    'option[value]:not([value=""])',
                );
                const count = await options.count();
                for (let i = 0; i < count; i++) {
                    await selectOptionAt(page, '#billing_customer_party_id', i);
                    const visible = await page
                        .locator(
                            `[data-testid="ftl-bilty-row"][data-bilty-number="${lrNumbers[0]}"]`,
                        )
                        .waitFor({ state: 'visible', timeout: 1_500 })
                        .then(() => true)
                        .catch(() => false);
                    if (visible) {
                        return;
                    }
                }
                throw new Error(
                    'Partload bilty missing on unified FTL create.',
                );
            };

            const pick = (lrNumber: string) =>
                page.getByRole('checkbox', {
                    name: `Select Bilty ${lrNumber}`,
                    exact: true,
                });

            await page.goto('/invoices/ftl/create');
            await expect(
                page.getByRole('heading', {
                    name: 'Create Invoice',
                    level: 1,
                }),
            ).toBeVisible({ timeout: 20_000 });
            await selectCustomerWithBilties();
            await expect(pick(lrNumbers[0])).toBeVisible({ timeout: 20_000 });
            await pick(lrNumbers[0]).check();
            await page.getByTestId('ftl-review-invoice').click();
            await expect(
                dialog.getByTestId('ftl-invoice-confirmation'),
            ).toBeVisible();
            await certifyConfirmation(
                page,
                'partload',
                'invoice-create-single',
            );
            await dismiss(page);

            await pick(lrNumbers[1]).check();
            await page.getByTestId('ftl-review-invoice').click();
            await expect(
                dialog.getByTestId('ftl-confirmation-bilties'),
            ).toBeVisible();
            await certifyConfirmation(
                page,
                'partload',
                'invoice-create-multiple',
            );
            await confirm(page);
            await expect(page).toHaveURL(/\/broker\/invoices\/[0-9a-f-]+$/, {
                timeout: 30_000,
            });
            await waitForToastsToClear(page);

            await page.getByRole('tab', { name: 'Payments' }).click();
            await page.locator('#amount_received').fill('1000');
            await page.locator('#tds_amount').fill('20');
            await selectOptionAt(page, '#bank_cash_account_id', 0);
            await page
                .locator('#broker-invoice-payment-form')
                .getByRole('button', { name: 'Receive Payment' })
                .click();
            await expect(
                dialog.getByTestId('customer-receipt-summary'),
            ).toBeVisible();
            await certifyConfirmation(page, 'partload', 'invoice-receipt');
            await dismiss(page);

            await page.locator('#amount_received').fill('9999999');
            await page
                .locator('#broker-invoice-payment-form')
                .getByRole('button', { name: 'Receive Payment' })
                .click();
            await expect(
                dialog.getByTestId('customer-receipt-summary'),
            ).toBeVisible();
            await expect(dialog).toContainText('Remaining Outstanding');
            await certifyConfirmation(
                page,
                'partload',
                'invoice-receipt-exceeds-blocked',
            );
            await dismiss(page);

            await page.getByRole('button', { name: 'Cancel Invoice' }).click();
            await expect(dialog).toHaveAttribute(
                'data-confirmation-tone',
                'cancel',
            );
            await certifyConfirmation(page, 'partload', 'invoice-cancel');
            await confirm(page, 'Raised by confirmation certification');
        });
    });
});
