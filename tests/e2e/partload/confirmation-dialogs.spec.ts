import { expect, test, type Locator, type Page } from '@playwright/test';
import {
    createPartloadLrViaUi,
    fillPartloadBiltyForm,
    fillPartloadChallanForm,
    loginAndEnterPartloadBranch,
    readCreatedPartloadLr,
    selectOptionAt,
    selectOptionByLabel,
} from '../fixtures/partload-workflow';
import { certifyConfirmation } from '../fixtures/confirmation-certification';

/**
 * Partload confirmations (Area D) across independent outgoing (Bilty → Challan →
 * Main Challan) and incoming (external Inward → Delivery Receipt) paths, then
 * Invoice. Destructive dialogs are reviewed and dismissed; the main challan and
 * the invoice created here are cancelled through their confirmations so no draft
 * documents remain. Inward must not be created from an outgoing Challan.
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
                    .getByRole('button', { name: 'Review & Save Challan' })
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
            await expect(
                page.getByText(/Create Main Challan/i).first(),
            ).toBeVisible({ timeout: 20_000 });
            await selectOptionAt(page, '#from_station_id', 0);
            await selectOptionAt(page, '#to_station_id', 1);
            await selectOptionAt(page, '#vehicle_id', 0);
            await selectOptionAt(page, '#driver_party_id', 0);
            const addChallanTrigger = page.locator(
                '#add_partload_challan-trigger',
            );
            await expect(addChallanTrigger).toBeEnabled({ timeout: 20_000 });
            await addChallanTrigger.click();
            const escaped = (challanNumber ?? '').replace(
                /[.*+?^${}()|[\]\\]/g,
                '\\$&',
            );
            await page
                .getByRole('listbox')
                .getByRole('option', { name: new RegExp(escaped, 'i') })
                .first()
                .click();
            await expect(
                page
                    .locator('table tbody tr')
                    .filter({ hasText: challanNumber ?? '' }),
            ).toBeVisible({ timeout: 10_000 });
            await page.locator('#truck_freight').fill('125000');
            await page
                .getByRole('button', { name: 'Review & Save Main Challan' })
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
                .getByRole('button', {
                    name: /^(Cancel|Cancel Main Challan)$/i,
                })
                .click();
            await certifyConfirmation(page, 'partload', 'main-challan-cancel');
            await dismiss(page);
        });

        await test.step('Outgoing challan cancel review (no Create Inward)', async () => {
            await page.goto(challanPath);
            await expect(
                page.getByRole('button', { name: 'Create Inward' }),
            ).toHaveCount(0);
            await expect(
                page.getByRole('link', {
                    name: /Receive Inward|Inward Entry/i,
                }),
            ).toHaveCount(0);
            await page.getByRole('button', { name: 'Cancel Challan' }).click();
            await certifyConfirmation(
                page,
                'partload',
                'challan-cancel-dispatched',
            );
            await dismiss(page);
        });

        const externalInward =
            await test.step('Independent external inward create review', async () => {
                await page.goto('/partload/inwards/create');
                await expect(
                    page.getByRole('heading', {
                        name: /Create Inward Register/i,
                    }),
                ).toBeVisible({ timeout: 15_000 });
                await expect(page.locator('#challan_number')).toBeVisible();
                await expect(page.locator('#partload_challan_id')).toHaveCount(
                    0,
                );

                const challanNumber = `EXT-${Date.now().toString().slice(-8)}`;
                const deliveryGrNumber = `GR-D-${Date.now().toString().slice(-6)}`;
                await page.locator('#challan_number').fill(challanNumber);
                await selectOptionAt(page, '#from_station_id', 0);
                await selectOptionAt(page, '#to_station_id', 1).catch(
                    async () => {
                        await selectOptionAt(page, '#to_station_id', 0);
                    },
                );
                await selectOptionAt(page, '#vehicle_id', 0);
                await selectOptionAt(page, '#driver_party_id', 0);
                await page.locator('#entry_gr_number').fill(deliveryGrNumber);
                await selectOptionAt(page, '#entry_from_station_id', 0);
                await selectOptionAt(page, '#entry_to_station_id', 1).catch(
                    async () => {
                        await selectOptionAt(page, '#entry_to_station_id', 0);
                    },
                );
                await selectOptionByLabel(
                    page,
                    '#entry_consignor_party_id',
                    /Alpha Consignor Mills/i,
                ).catch(async () => {
                    await selectOptionAt(page, '#entry_consignor_party_id', 0);
                });
                await selectOptionByLabel(
                    page,
                    '#entry_consignee_party_id',
                    /Alpha Consignee Depot/i,
                ).catch(async () => {
                    await selectOptionAt(page, '#entry_consignee_party_id', 0);
                });
                await selectOptionAt(page, '#entry_goods_type_id', 0);
                await page.locator('#entry_packages').fill('5');
                await page.locator('#entry_weight_kg').fill('100');
                await page.locator('#entry_freight').fill('500');
                await selectOptionByLabel(
                    page,
                    '#entry_agent_party_id',
                    /Alpha Heavy Fleet Transporter/i,
                ).catch(async () => {
                    await selectOptionAt(page, '#entry_agent_party_id', 0);
                });
                await page
                    .getByRole('button', { name: /Add to List/i })
                    .click();
                await page.getByRole('button', { name: /^Save$/i }).click();
                await certifyConfirmation(page, 'partload', 'inward-create');
                await confirm(page);
                await expect(page).toHaveURL(
                    /\/partload\/inwards\/(?!create)[^/]+$/,
                    { timeout: 30_000 },
                );

                return {
                    challanNumber,
                    deliveryGrNumber,
                    inwardPath: page.url(),
                };
            });
        expect(externalInward.inwardPath).toContain('/partload/inwards/');
        expect(externalInward.deliveryGrNumber.length).toBeGreaterThan(0);

        await test.step('Delivery receipt create, edit and delete reviews', async () => {
            await page.goto('/partload/pending-delivery');
            const createDr = page.getByRole('link', { name: /^Create DR$/i });
            await expect(createDr.last()).toBeVisible({ timeout: 20_000 });
            await createDr.last().click();
            await expect(
                page.getByRole('heading', {
                    name: /Create Delivery Receipt/i,
                }),
            ).toBeVisible({ timeout: 20_000 });

            const grTrigger = page.locator(
                '#gr_source-trigger, #lorry_receipt_id-trigger',
            );
            if ((await grTrigger.count()) > 0) {
                const grLabel = (await grTrigger.first().textContent()) ?? '';
                if (/Select GR/i.test(grLabel)) {
                    await grTrigger.first().click();
                    await page
                        .getByRole('listbox')
                        .getByRole('option')
                        .first()
                        .click();
                }
            }

            await page.locator('#payment_mode').selectOption('cash');
            if ((await page.locator('#bank_cash_account_id').count()) > 0) {
                await selectOptionAt(page, '#bank_cash_account_id', 0);
            }
            await page.locator('#handling_charge').fill('1234567.5');
            await page.getByRole('button', { name: /^Save$/i }).click();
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
            await page.locator('#delivery_charge').fill('850');
            await page.getByRole('button', { name: /^Save$/i }).click();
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
                .getByRole('button', {
                    name: /^(Delete|Delete Delivery Receipt)$/i,
                })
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
