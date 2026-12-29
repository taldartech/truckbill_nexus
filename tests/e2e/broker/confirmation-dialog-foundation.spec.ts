import { expect, test, type Locator, type Page } from '@playwright/test';
import {
    fillOperationalMt,
    loginAndEnterBrokerBranch,
    selectOptionAt,
} from '../fixtures/broker-workflow';
import { certifyConfirmation } from '../fixtures/confirmation-certification';
import { todayIsoDate } from '../fixtures/ist-dates';

/** Demo truck registrations derive from the company id, so trucks are matched by label. */
const MARKET_TRUCK = /Demo Broker Owner Transporter/;
const OWN_TRUCK = /Own vehicle/;
const FOUNDATION_SHOTS = 'storage/visual-certification/confirmations';

async function pickTruck(page: Page, label: RegExp): Promise<void> {
    await page.locator('#vehicle_id-trigger').click();
    const option = page
        .getByRole('listbox')
        .getByRole('option', { name: label })
        .first();
    await expect(option).toBeVisible({ timeout: 10_000 });
    await option.click();
    for (const name of ['Switch Truck', 'Confirm Payee']) {
        const button = page.getByRole('button', { name, exact: true });
        try {
            await button.waitFor({ state: 'visible', timeout: 1_500 });
            await button.click();
        } catch {
            // Confirmation not required for this selection.
        }
    }
}

async function fillGoods(page: Page, description: string): Promise<void> {
    await page.locator('#lr_date').fill(todayIsoDate());
    await selectOptionAt(page, 'select[name="goods[0][goods_type_id]"]', 0);
    await selectOptionAt(page, 'select[name="goods[0][package_type_id]"]', 0);
    await page
        .locator('input[name="goods[0][goods_description]"]')
        .fill(description);
    await page.locator('input[name="goods[0][package_count]"]').fill('12');
    await fillOperationalMt(page, 'Actual weight MT row 1', '8.25');
    await fillOperationalMt(page, 'Charged weight MT row 1', '9');
    await page.locator('input[name="goods[0][freight_rate]"]').fill('1850.5');
}

async function openConfirmation(
    page: Page,
    saveLabel: 'Save Bilty' | 'Save' = 'Save Bilty',
): Promise<Locator> {
    await page
        .getByRole('button', { name: saveLabel, exact: true })
        .first()
        .click();
    const dialog = page.getByTestId('confirmation-dialog');
    await expect(dialog).toBeVisible({ timeout: 10_000 });

    return dialog;
}

async function expectNoDropdownAboveDialog(page: Page): Promise<void> {
    await expect(
        page.locator('[data-searchable-combobox-panel]:visible'),
    ).toHaveCount(0);
}

test.describe('Confirmation dialog foundation — Bilty reference', () => {
    test.describe.configure({ mode: 'serial' });

    let createdBiltyPath = '';

    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('Broker create shows payee, TDS and freight; Back to Edit keeps values', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await loginAndEnterBrokerBranch(page);
        await page.goto('/lorry-receipts/create');
        await pickTruck(page, MARKET_TRUCK);
        await page.getByRole('button', { name: 'Truck Owner' }).click();
        const confirmPayee = page.getByRole('button', {
            name: 'Confirm Payee',
            exact: true,
        });
        if (
            await confirmPayee
                .waitFor({ state: 'visible', timeout: 1_500 })
                .then(() => true)
                .catch(() => false)
        ) {
            await confirmPayee.click();
        }
        await selectOptionAt(page, '#billing_customer_party_id', 0);
        await selectOptionAt(page, '#consignor_party_id', 0);
        await selectOptionAt(page, '#consignee_party_id', 0);
        await fillGoods(page, 'Confirmation foundation goods');

        const dialog = await openConfirmation(page);
        await expect(dialog).toHaveAttribute(
            'data-confirmation-tone',
            'create',
        );
        await expect(
            dialog.getByRole('heading', { name: 'Confirm Broker Bilty' }),
        ).toBeVisible();
        await expect(dialog.getByText('Vehicle & Payee')).toBeVisible();
        await expect(dialog.getByText('Pay To', { exact: true })).toBeVisible();
        await expect(dialog.getByTestId('confirmation-route')).toContainText(
            'Loading Station',
        );
        await expect(dialog.getByTestId('pan-status')).toBeVisible();
        await expect(dialog.getByTestId('declaration-status')).toBeVisible();
        await expect(dialog.getByText('Trip Planning')).toHaveCount(0);
        await expect(
            dialog.locator('[data-summary-role="customerFreight"]'),
        ).toContainText('₹');
        await expect(
            dialog.locator('[data-summary-role="total"]'),
        ).toContainText('₹');
        await expect(dialog.getByText(/\d\.\d{4,}/)).toHaveCount(0);
        await expect(
            dialog.getByRole('button', { name: 'Back to Edit' }),
        ).toBeVisible();
        await expectNoDropdownAboveDialog(page);
        await certifyConfirmation(page, 'foundation', 'broker-bilty-create', {
            directory: FOUNDATION_SHOTS,
        });

        await page.setViewportSize({ width: 1440, height: 900 });
        await dialog.getByRole('button', { name: 'Back to Edit' }).click();
        await expect(dialog).toBeHidden();
        await expect(
            page.locator('input[name="goods[0][goods_description]"]'),
        ).toHaveValue('Confirmation foundation goods');
        await expect(
            page.locator('input[name="goods[0][freight_rate]"]'),
        ).toHaveValue('1850.50');

        const reopened = await openConfirmation(page);
        await reopened
            .getByRole('button', { name: 'Confirm & Create' })
            .click();
        await expect(page).toHaveURL(/\/lorry-receipts\/[0-9a-f-]+$/, {
            timeout: 30_000,
        });
        createdBiltyPath = new URL(page.url()).pathname;
    });

    test('Broker edit shows the Field | Previous | Revised comparison', async ({
        page,
    }) => {
        test.skip(createdBiltyPath === '', 'Requires the created Bilty.');
        await page.setViewportSize({ width: 1440, height: 900 });
        await loginAndEnterBrokerBranch(page);
        await page.goto(`${createdBiltyPath}/edit`);
        const description = page.locator(
            'input[name="goods[0][goods_description]"]',
        );
        await expect(description).toBeVisible({ timeout: 15_000 });
        await description.fill('Confirmation foundation goods revised');

        const dialog = await openConfirmation(page);
        await expect(dialog).toHaveAttribute(
            'data-confirmation-tone',
            'update',
        );
        await expect(
            dialog.getByRole('heading', {
                name: 'Confirm Broker Bilty Update',
            }),
        ).toBeVisible();
        const table = dialog.getByTestId('change-comparison-table');
        await expect(table).toBeVisible();
        for (const header of ['Field', 'Previous', 'Revised']) {
            await expect(
                table.getByRole('columnheader', { name: header }),
            ).toBeVisible();
        }
        await expect(table).toContainText(
            'Confirmation foundation goods revised',
        );
        await expect(table).not.toContainText('MH12');
        await certifyConfirmation(page, 'foundation', 'broker-bilty-edit', {
            directory: FOUNDATION_SHOTS,
        });

        await page.setViewportSize({ width: 1440, height: 900 });
        await dialog.getByRole('button', { name: 'Confirm & Update' }).click();
        await expect(dialog).toBeHidden({ timeout: 30_000 });
    });

    test('OwnFleet create shows planned trip values and no payee or TDS', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await loginAndEnterBrokerBranch(page);
        await page.goto('/lorry-receipts/create');
        await pickTruck(page, OWN_TRUCK);
        await selectOptionAt(page, '#billing_customer_party_id', 0);
        await selectOptionAt(page, '#leg_0_from_station', 0);
        await selectOptionAt(page, '#leg_0_to_station', 1);
        await selectOptionAt(
            page,
            'select[name="route_legs[0][goods_type_id]"]',
            0,
        );
        await page.locator('#leg_0_actual_weight').fill('8.25');
        await page.locator('#leg_0_rate').fill('1850.5');

        const dialog = await openConfirmation(page, 'Save');
        await expect(
            dialog.getByRole('heading', {
                name: 'Confirm OwnFleet One Way Bilty',
            }),
        ).toBeVisible();
        await expect(dialog.getByText('Trip details')).toBeVisible();
        await expect(dialog.getByTestId('ownfleet-confirm-badge')).toHaveText(
            'Own Vehicle',
        );
        await expect(
            dialog.getByTestId('ownfleet-confirm-trip-type'),
        ).toHaveText('One Way');
        await expect(dialog.getByText('Pay To', { exact: true })).toHaveCount(
            0,
        );
        await expect(dialog.getByText(/TDS/)).toHaveCount(0);
        await expect(dialog.getByRole('table')).toContainText('8.25');
        await expect(dialog.getByRole('table')).toContainText('₹1,850.50');
        await expect(dialog.getByRole('table')).toContainText('4.5 KM/LTR');
        await expectNoDropdownAboveDialog(page);
        await certifyConfirmation(page, 'foundation', 'ownfleet-bilty-create', {
            directory: FOUNDATION_SHOTS,
        });

        await dialog.getByRole('button', { name: 'Cancel' }).click();
        await expect(dialog).toBeHidden();
    });
});
