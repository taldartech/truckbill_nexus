import { expect, test, type Locator, type Page } from '@playwright/test';
import { loginAndEnterBrokerBranch } from '../fixtures/broker-workflow';
import {
    certifyConfirmation,
    CONFIRMATION_VIEWPORTS,
} from '../fixtures/confirmation-certification';
import { quickAddAction } from '../fixtures/quick-add';

/**
 * Visual certification for Masters (Area F) confirmations, on master pages and inside
 * Quick Add sheets (Rules §49). Dialogs are reviewed and dismissed with Back to Edit, so
 * demo data stays unchanged; the only submission is a deliberately invalid one.
 */
const PANEL = '[data-searchable-combobox-panel]';
const LONG_NAME =
    'E2E Shree Ganesh Roadways And Logistics Private Limited Western Region';

function confirmationDialog(page: Page): Locator {
    return page.getByTestId('confirmation-dialog');
}

/** The confirmation is the top layer: nothing (sheet, parent dialog, overlay) covers it. */
async function expectTopLayer(page: Page): Promise<void> {
    const dialog = confirmationDialog(page);
    const box = (await dialog.boundingBox())!;
    const onTop = await dialog.evaluate(
        (element, point) =>
            element.contains(document.elementFromPoint(point.x, point.y)),
        { x: box.x + box.width / 2, y: box.y + 24 },
    );
    expect(onTop).toBe(true);
}

async function expectTitle(page: Page, title: string | RegExp): Promise<void> {
    await expect(
        page.getByRole('dialog', {
            name: title,
            ...(typeof title === 'string' ? { exact: true } : {}),
        }),
    ).toBeVisible({ timeout: 10_000 });
}

async function backToEdit(page: Page): Promise<void> {
    await confirmationDialog(page)
        .getByRole('button', { name: 'Back to Edit' })
        .click();
    await expect(confirmationDialog(page)).toHaveCount(0);
}

function addButtonFor(scope: Page | Locator, fieldId: string): Locator {
    return quickAddAction(scope, fieldId);
}

async function pickOption(
    scope: Page | Locator,
    page: Page,
    triggerSelector: string,
    search: string,
    option: RegExp,
): Promise<void> {
    await scope.locator(triggerSelector).click();
    await page.locator(`${PANEL} input[type="search"]`).fill(search);
    await page.locator(PANEL).getByRole('option', { name: option }).click();
    await expect(page.locator(PANEL)).toHaveCount(0);
}

async function chooseOnlyRole(page: Page, role: string): Promise<void> {
    const roles = page.getByTestId('party-role-options');
    const customer = roles.getByRole('checkbox', {
        name: 'Customer',
        exact: true,
    });
    if (
        role !== 'Customer' &&
        (await customer.getAttribute('aria-checked')) === 'true'
    ) {
        await customer.click();
    }
    const target = roles.getByRole('checkbox', { name: role, exact: true });
    if ((await target.getAttribute('aria-checked')) !== 'true') {
        await target.click();
    }
}

test.describe('Masters confirmation dialogs', () => {
    test.beforeEach(async ({ page }) => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
        test.setTimeout(240_000);
        await page.setViewportSize(CONFIRMATION_VIEWPORTS[1]);
        await loginAndEnterBrokerBranch(page);
    });

    test('Party create, server error inside the confirmation and edit comparison', async ({
        page,
    }) => {
        await page.goto('/parties/create');
        await chooseOnlyRole(page, 'Transporter');
        await page
            .getByTestId('party-role-options')
            .getByRole('checkbox', { name: 'Truck Owner', exact: true })
            .click();
        await page.locator('#name').fill(LONG_NAME);
        await page.locator('#contact_number').fill('9000000451');
        await pickOption(
            page,
            page,
            '#state_id-trigger',
            'Mahar',
            /^Maharashtra$/i,
        );
        await pickOption(page, page, '#city_id-trigger', 'Pune', /^Pune$/i);
        await page.locator('#transporter_pan').fill('ABCCE1234F');
        const tds = page.getByTestId('transporter-tds-panel');
        await tds
            .getByRole('radiogroup', { name: /pan status/i })
            .getByRole('radio', { name: 'Active', exact: true })
            .check();
        await tds
            .getByRole('radiogroup', { name: /declaration received/i })
            .getByRole('radio', { name: 'No', exact: true })
            .check();
        await expect(page.getByTestId('tds-preview-panel')).toContainText(/%/, {
            timeout: 15_000,
        });
        await page.locator('#bank_name').fill('HDFC Bank');
        await page.locator('#bank_account_number').fill('50100012345678');
        await page.locator('#bank_ifsc').fill('bad1');

        await page.getByRole('button', { name: 'Save', exact: true }).click();
        const dialog = confirmationDialog(page);
        await expectTitle(page, 'Confirm Party');
        const roles = dialog.getByTestId('party-roles');
        await expect(roles).toContainText('Transporter');
        await expect(roles).toContainText('Truck Owner');
        await expect(dialog.getByTestId('declaration-status')).toHaveText(
            'Declaration Not Submitted',
        );
        await expect(dialog.getByTestId('pan-status')).toHaveText('PAN Active');
        await expect(
            dialog.locator('[data-financial-role="tds"]').first(),
        ).toHaveCSS('font-weight', '700');
        await expect(dialog).toContainText('**********5678');
        await expect(dialog).not.toContainText('50100012345678');
        await certifyConfirmation(page, 'masters', 'party-create');

        // Back to Edit keeps every value.
        await backToEdit(page);
        await expect(page.locator('#name')).toHaveValue(LONG_NAME);
        await expect(page.locator('#bank_ifsc')).toHaveValue('BAD1');

        // A server rejection stays inside the confirmation, then maps to the field.
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await dialog.getByRole('button', { name: 'Confirm & Create' }).click();
        await expect(dialog.getByRole('alert')).toContainText(/IFSC/i, {
            timeout: 15_000,
        });
        await certifyConfirmation(page, 'masters', 'party-create-error');
        await backToEdit(page);
        await expect(
            page
                .locator('div', { has: page.locator('#bank_ifsc') })
                .last()
                .locator('[data-slot="input-error"]'),
        ).toContainText(/IFSC/i);
        await expect(page.locator('#name')).toHaveValue(LONG_NAME);

        // Edit: only changed fields with the remark.
        await page.goto(
            `/parties?q=${encodeURIComponent('Demo Broker No Declaration Transporter')}`,
        );
        await page
            .getByRole('row')
            .filter({ hasText: 'Demo Broker No Declaration Transporter' })
            .first()
            .getByRole('link', { name: 'Edit party' })
            .click();
        await page.locator('#address').fill('Plot 42, MIDC Bhosari, Pune');
        await page.locator('#remark').fill('E2E address correction review');
        await expect(page.getByText('Calculating applicable TDS…')).toHaveCount(
            0,
            {
                timeout: 15_000,
            },
        );
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expectTitle(page, 'Confirm Party Update');
        const changedRows = dialog.locator('tr[data-change-type]');
        await expect(changedRows).toHaveCount(1);
        await expect(changedRows.filter({ hasText: 'Address' })).toContainText(
            'Plot 42, MIDC Bhosari, Pune',
        );
        await expect(
            dialog.getByTestId('confirmation-edit-remark'),
        ).toContainText('E2E address correction review');
        await certifyConfirmation(page, 'masters', 'party-edit');
        await backToEdit(page);
    });

    test('Driver master create flags an expired licence and drops blank optional fields', async ({
        page,
    }) => {
        await page.goto('/drivers/create');
        await page
            .locator('#name')
            .fill('E2E Rameshwar Prasad Yadav Senior Driver');
        await page.locator('#contact_number').fill('9000000452');
        await page.locator('#license_number').fill('MH1220190012345');
        await page.locator('#license_expiry').fill('2024-01-15');
        await page.getByRole('button', { name: 'Save', exact: true }).click();

        const dialog = confirmationDialog(page);
        await expectTitle(page, 'Confirm Driver');
        await expect(dialog.getByTestId('driver-type')).toBeVisible();
        await expect(dialog.getByTestId('licence-expiry')).toHaveText(
            'Expired',
        );
        await expect(dialog.getByTestId('licence-expiry')).toHaveAttribute(
            'data-badge-tone',
            'danger',
        );
        await expect(dialog).toContainText('15-01-2024');
        await expect(dialog).not.toContainText('Bank Details');
        await expect(dialog).not.toContainText('Emergency Contact');
        await certifyConfirmation(page, 'masters', 'driver-create');
        await backToEdit(page);
        await expect(page.locator('#license_expiry')).toHaveValue('2024-01-15');
    });

    test('Station Quick Add create and Station edit comparison', async ({
        page,
    }) => {
        await page.goto('/stations');
        await page.getByRole('button', { name: 'Add station' }).click();
        const sheet = page.getByRole('dialog', { name: /Add Station/i });
        await sheet.locator('#station-name').fill(LONG_NAME);
        await pickOption(
            sheet,
            page,
            '#state_id-trigger',
            'Mahar',
            /^Maharashtra$/i,
        );
        await pickOption(sheet, page, '#city_id-trigger', 'Pune', /^Pune$/i);
        await sheet.getByRole('button', { name: 'Create Station' }).click();
        const dialog = confirmationDialog(page);
        await expectTitle(page, 'Confirm Station');
        await expect(dialog).toContainText('Maharashtra');
        await expectTopLayer(page);
        await certifyConfirmation(page, 'masters', 'station-create');
        await backToEdit(page);
        await expect(sheet.locator('#station-name')).toHaveValue(LONG_NAME);
        await sheet.getByRole('button', { name: 'Cancel' }).click();

        await page
            .locator('table tbody tr')
            .filter({ hasText: 'Bhiwandi Hub' })
            .getByRole('link')
            .nth(1)
            .click();
        await page.locator('#name').fill('Bhiwandi Hub Central Warehouse');
        await page.locator('#remark').fill('E2E station rename review');
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expectTitle(page, 'Confirm Station Update');
        await expect(
            dialog.getByRole('row').filter({ hasText: 'City' }),
        ).toHaveCount(0);
        await expect(
            dialog.getByRole('row').filter({ hasText: 'Station Name' }),
        ).toContainText('Bhiwandi Hub Central Warehouse');
        await certifyConfirmation(page, 'masters', 'station-edit');
        await backToEdit(page);
    });

    test('Catalogue and Tyre Layout create and edit confirmations', async ({
        page,
    }) => {
        await page.goto('/goods-types');
        await page.getByRole('button', { name: /^Add goods type/i }).click();
        await page
            .locator('#catalogue-name')
            .fill('E2E Refrigerated Pharmaceuticals');
        await page.getByRole('button', { name: 'Create Goods Type' }).click();
        const dialog = confirmationDialog(page);
        await expectTitle(page, 'Confirm Goods Type');
        await certifyConfirmation(page, 'masters', 'catalogue-create');
        await backToEdit(page);
        await page.getByRole('button', { name: 'Cancel' }).click();

        await page
            .getByRole('button', { name: 'Edit goods type' })
            .first()
            .click();
        const name = page.locator('#edit-catalogue-name');
        await name.fill(`${await name.inputValue()} Revised`);
        await page.locator('#edit-catalogue-remark').fill('E2E rename review');
        await page.getByRole('button', { name: 'Review' }).click();
        await expectTitle(page, 'Confirm Goods Type Update');
        await expect(
            dialog.getByTestId('confirmation-edit-remark'),
        ).toContainText('E2E rename review');
        await certifyConfirmation(page, 'masters', 'catalogue-edit');
        await backToEdit(page);

        await page.goto('/tyre-layouts');
        await page
            .getByRole('button', { name: 'Add tyre layout' })
            .first()
            .click();
        await page
            .locator('#tyre-layout-name')
            .fill('E2E 10-Wheel Heavy Haul Layout');
        await page.getByRole('button', { name: 'Create Tyre Layout' }).click();
        await expectTitle(page, 'Confirm Tyre Layout');
        await expect(dialog).toContainText('Axle 1: Single');
        await certifyConfirmation(page, 'masters', 'tyre-layout-create');
        await backToEdit(page);
        await page.getByRole('button', { name: 'Cancel' }).click();

        await page
            .getByRole('button', { name: 'Edit tyre layout' })
            .first()
            .click();
        await page.locator('#spare-tyre-count').fill('2');
        await page.locator('#edit-tyre-remark').fill('E2E spare tyre review');
        await page.getByRole('button', { name: 'Review' }).click();
        await expectTitle(page, 'Confirm Tyre Layout Update');
        await expect(
            dialog.getByRole('row').filter({ hasText: 'Spare Tyres' }),
        ).toBeVisible();
        await certifyConfirmation(page, 'masters', 'tyre-layout-edit');
        await backToEdit(page);
    });

    test('Bilty nested Quick Add: Truck Owner inside Truck, Driver and Truck confirmations', async ({
        page,
    }) => {
        await page.goto('/lorry-receipts/create');
        await page.locator('#vehicle_id-trigger').click();
        await addButtonFor(page, 'vehicle_id').click();
        const truckSheet = page.getByRole('dialog', { name: 'Add Truck' });
        await truckSheet.locator('#quick-vehicle-reg').fill('MH12AB4521');

        // Party (Truck Owner) inside the Truck sheet: confirmation above both sheets.
        await addButtonFor(truckSheet, 'quick-vehicle-owner').click();
        const ownerSheet = page.getByRole('dialog', {
            name: /Add .*(?:Truck Owner|Transporter)/i,
        });
        await ownerSheet.locator('#quick-party-name').fill(LONG_NAME);
        await ownerSheet
            .locator('#quick-party-contact_number')
            .fill('9000000453');
        await ownerSheet
            .getByRole('button', { name: 'Review & Create' })
            .click();
        const dialog = confirmationDialog(page);
        await expectTitle(page, /^Confirm (Truck Owner|Agency)/);
        await expectTopLayer(page);
        await certifyConfirmation(
            page,
            'masters',
            'truck-owner-quick-add-nested',
        );
        await backToEdit(page);
        await expect(ownerSheet.locator('#quick-party-name')).toHaveValue(
            LONG_NAME,
        );
        await ownerSheet
            .locator('[data-quick-add-footer]')
            .getByRole('button', { name: 'Cancel' })
            .click();

        // Driver from Bilty (via the Truck sheet), with a licence expiring soon.
        await addButtonFor(truckSheet, 'quick-primary-driver').click();
        const driverSheet = page.getByRole('dialog', { name: 'Add Driver' });
        await driverSheet.locator('#quick-party-name').fill('E2E Quick Driver');
        await driverSheet
            .locator('#quick-party-contact_number')
            .fill('9000000454');
        const soon = new Date(Date.now() + 10 * 24 * 60 * 60 * 1000);
        const soonIso = `${soon.getFullYear()}-${String(soon.getMonth() + 1).padStart(2, '0')}-${String(soon.getDate()).padStart(2, '0')}`;
        await driverSheet.locator('#quick-party-license_expiry').fill(soonIso);
        await driverSheet
            .getByRole('button', { name: 'Review & Create' })
            .click();
        await expectTitle(page, 'Confirm Driver');
        await expect(dialog.getByTestId('driver-type')).toHaveText('Temporary');
        await expect(dialog.getByTestId('licence-expiry')).toHaveText(
            'Expiring Soon',
        );
        await expectTopLayer(page);
        await certifyConfirmation(page, 'masters', 'driver-quick-add-nested');
        await backToEdit(page);
        await driverSheet
            .locator('[data-quick-add-footer]')
            .getByRole('button', { name: 'Cancel' })
            .click();

        // Market Truck: Truck Number prominent, only Market panels.
        await truckSheet
            .getByRole('button', { name: 'Review & Create' })
            .click();
        await expectTitle(page, 'Confirm Truck');
        await expect(
            dialog.getByTestId('confirmation-truck-number'),
        ).toHaveText('MH12AB4521');
        await expect(dialog.getByTestId('vehicle-ownership')).toHaveText(
            'Market Vehicle',
        );
        await expect(dialog).not.toContainText('Tyre Layout');
        await certifyConfirmation(page, 'masters', 'truck-market-create');
        await backToEdit(page);
        await expect(truckSheet.locator('#quick-vehicle-reg')).toHaveValue(
            'MH12AB4521',
        );
    });

    test('Bank / Cash Quick Add from the Voucher Payment dialog masks the account number', async ({
        page,
    }) => {
        await page.goto('/broker/lorry-hires');
        const hireBoxes = page.getByRole('checkbox', { name: /^Select hire / });
        await expect(hireBoxes.first()).toBeVisible({ timeout: 20_000 });
        const voucherPayment = page.getByRole('button', {
            name: 'Voucher Payment',
        });
        // Pick a hire that is still payable; demo hires change as other journeys pay them.
        for (let index = 0; index < (await hireBoxes.count()); index++) {
            await hireBoxes.nth(index).check();
            if (await voucherPayment.isEnabled()) {
                break;
            }
            await hireBoxes.nth(index).uncheck();
        }
        await voucherPayment.click();
        const payDialog = page
            .locator('[role="dialog"]')
            .filter({ has: page.locator('#voucher_payment_mode') });
        await expect(payDialog).toBeVisible({ timeout: 15_000 });
        await payDialog.locator('#voucher_payment_mode').selectOption('bank');

        await quickAddAction(payDialog, 'voucher_bank_cash_account_id').click();
        const bankSheet = page.getByRole('dialog', {
            name: 'Add Bank / Cash Account',
        });
        await bankSheet.locator('#bank-cash-kind').selectOption('bank');
        await bankSheet
            .locator('#bank-cash-name')
            .fill('E2E HDFC Current Account Operations');
        await bankSheet
            .locator('#bank-cash-account-number')
            .fill('50200012349876');
        await bankSheet
            .locator('[data-quick-add-footer]')
            .getByRole('button', { name: 'Create Account' })
            .click();

        const dialog = confirmationDialog(page);
        await expectTitle(page, 'Confirm Bank / Cash Account');
        await expect(dialog.getByTestId('account-kind')).toHaveText(
            'Bank Account',
        );
        await expect(dialog).toContainText('**********9876');
        await expect(dialog).not.toContainText('50200012349876');
        await expectTopLayer(page);
        await certifyConfirmation(
            page,
            'masters',
            'bank-account-quick-add-voucher',
        );
        await backToEdit(page);
        await expect(
            bankSheet.locator('#bank-cash-account-number'),
        ).toHaveValue('50200012349876');
    });
});
