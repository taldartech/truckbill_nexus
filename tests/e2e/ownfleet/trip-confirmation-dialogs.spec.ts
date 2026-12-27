import { expect, type Locator, type Page, test } from '@playwright/test';
import { certifyConfirmation } from '../fixtures/confirmation-certification';
import {
    confirmOwnFleetDialog,
    createOwnFleetLrViaUi,
    loginAndEnterOwnFleetBranch,
    openLrCreateTrip,
    releaseOwnFleetDemoVehicles,
    submitTripCreateFromLr,
} from '../fixtures/ownfleet-workflow';

const DISMISS = /^(Go Back|Back to Edit)$/;

function confirmationDialog(page: Page): Locator {
    return page.getByTestId('confirmation-dialog');
}

async function dismissConfirmation(page: Page): Promise<void> {
    await confirmationDialog(page)
        .getByRole('button', { name: DISMISS })
        .click();
    await expect(confirmationDialog(page)).toBeHidden();
}

async function selectOptionIndex(field: Locator, index: number): Promise<void> {
    const value = await field
        .locator('option[value]:not([value=""])')
        .nth(index)
        .getAttribute('value');
    if (!value) {
        throw new Error(`No option at index ${index}`);
    }
    await field.selectOption(value);
}

function todayIsoDate(): string {
    return new Date().toISOString().slice(0, 10);
}

test.describe('OwnFleet trip confirmation dialogs', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
        releaseOwnFleetDemoVehicles();
    });

    test('expenses, driver settlement, movement, multi-point points, delete and cancel', async ({
        page,
    }) => {
        test.setTimeout(420_000);
        const runId = Date.now().toString(36);

        await page.setViewportSize({ width: 1440, height: 900 });
        await loginAndEnterOwnFleetBranch(page);
        const lr = await createOwnFleetLrViaUi(
            page,
            `E2E confirmations ${runId}`,
        );
        expect(lr.lrNumber).toBeTruthy();
        await openLrCreateTrip(page);
        await submitTripCreateFromLr(page);

        const tripPath = new URL(page.url()).pathname.match(
            /\/trips\/[0-9a-f-]+/,
        )?.[0];
        expect(tripPath).toBeTruthy();
        await page.goto(`${tripPath}/expenses`);

        // Diesel expense — Back to Edit keeps entered values, then record.
        const expenseForm = page.locator('form[action$="/expenses"]');
        await page
            .getByRole('group', { name: 'Expense categories' })
            .getByRole('button', { name: 'Fuel' })
            .click();
        await expenseForm.locator('#diesel_litres').fill('40');
        await expenseForm.locator('#diesel_rate_per_litre').fill('95.5');
        await expenseForm.locator('#diesel_odometer').fill('8810');
        await expenseForm.getByRole('button', { name: 'Save expense' }).click();
        await expect(
            page.getByTestId('ownfleet-expense-confirmation-diesel'),
        ).toBeVisible();
        await expect(
            page.getByTestId('ownfleet-expense-summary'),
        ).toContainText('3,820.00');
        await certifyConfirmation(page, 'ownfleet', '01-expense-diesel');
        await dismissConfirmation(page);
        await expect(expenseForm.locator('#diesel_litres')).toHaveValue(
            '40.000',
        );
        await expenseForm.getByRole('button', { name: 'Save expense' }).click();
        await confirmOwnFleetDialog(page, 'Record Diesel Expense');
        await expect(page.getByText('3,820.00').first()).toBeVisible();

        // FASTag / Toll expense.
        await page
            .getByRole('group', { name: 'Expense categories' })
            .getByRole('button', { name: 'Toll / FASTag' })
            .click();
        await expenseForm.locator('#expense_date').fill(todayIsoDate());
        await expenseForm.locator('#amount').fill('450');
        await expenseForm.getByRole('button', { name: 'Save expense' }).click();
        await expect(
            page.getByTestId('ownfleet-expense-confirmation-fastag'),
        ).toBeVisible();
        await certifyConfirmation(page, 'ownfleet', '02-expense-fastag');
        await confirmOwnFleetDialog(page, 'Record FASTag / Toll Expense');

        // General expense accrued on credit to a vendor.
        const category = expenseForm.locator('#expense_category_id');
        const generalCategory = await category
            .locator('option[value]:not([value=""])')
            .evaluateAll(
                (options) =>
                    (options as HTMLOptionElement[]).find(
                        (option) =>
                            !/diesel|fuel|toll|fastag/i.test(option.text),
                    )?.value ?? null,
            );
        expect(generalCategory).toBeTruthy();
        await category.selectOption(generalCategory!);
        await expenseForm.locator('#expense_date').fill(todayIsoDate());
        await expenseForm.locator('#amount').fill('1200');
        await selectOptionIndex(expenseForm.locator('#vendor_party_id'), 0);
        await expenseForm.locator('input[name="is_credit_payable"]').check();
        await expenseForm.getByRole('button', { name: 'Save expense' }).click();
        await expect(
            page.getByTestId('ownfleet-expense-confirmation-general'),
        ).toBeVisible();
        await certifyConfirmation(
            page,
            'ownfleet',
            '03-expense-general-credit',
        );
        await confirmOwnFleetDialog(page, 'Record Trip Expense');

        // Vendor payment against the credit balance.
        const vendorForm = page.locator('form:has(#vp_vendor_party_id)');
        await expect(vendorForm).toBeVisible({ timeout: 15_000 });
        await selectOptionIndex(vendorForm.locator('#vp_vendor_party_id'), 0);
        await vendorForm.locator('#vp_amount').fill('500');
        await vendorForm
            .getByRole('button', { name: 'Pay Vendor Balance' })
            .click();
        await expect(
            page.getByTestId('ownfleet-vendor-payment-confirmation'),
        ).toBeVisible();
        await certifyConfirmation(page, 'ownfleet', '04-vendor-payment');
        await dismissConfirmation(page);

        // Driver advance, settlement and recovery.
        const driverForm = page.locator('form:has(#adv_entry_type)');
        await driverForm.locator('#adv_amount').fill('2500');
        await driverForm
            .getByRole('button', { name: 'Record Driver Entry' })
            .click();
        await expect(
            page.getByTestId('ownfleet-driver-entry-confirmation-advance'),
        ).toBeVisible();
        await certifyConfirmation(page, 'ownfleet', '05-driver-advance');

        // Server validation stays inside the open dialog; Back to Edit keeps values.
        await confirmationDialog(page)
            .getByRole('button', { name: 'Confirm Payment' })
            .click();
        await expect(page.getByTestId('confirmation-error')).toContainText(
            'Cash or Bank account is required',
            { timeout: 45_000 },
        );
        await expect(confirmationDialog(page)).toBeVisible();
        await dismissConfirmation(page);
        await expect(driverForm.locator('#adv_amount')).toHaveValue(
            /2500(\.00)?/,
        );
        await selectOptionIndex(
            driverForm.locator('#adv_bank_cash_account_id'),
            0,
        );
        await driverForm
            .getByRole('button', { name: 'Record Driver Entry' })
            .click();
        await confirmOwnFleetDialog(page, 'Confirm Payment');

        await driverForm.locator('#adv_entry_type').selectOption('settlement');
        await driverForm.locator('#adv_amount').fill('1800');
        await driverForm
            .getByRole('button', { name: 'Record Driver Entry' })
            .click();
        await expect(
            page.getByTestId('ownfleet-driver-settlement-table'),
        ).toBeVisible();
        await expect(
            page.getByTestId('ownfleet-driver-final-position'),
        ).toContainText('Receivable from Driver');
        await certifyConfirmation(page, 'ownfleet', '06-driver-settlement');
        await dismissConfirmation(page);

        await driverForm.locator('#adv_entry_type').selectOption('recovery');
        await driverForm.locator('#adv_amount').fill('300');
        await driverForm
            .getByRole('button', { name: 'Record Driver Entry' })
            .click();
        await expect(
            page.getByTestId('ownfleet-driver-entry-confirmation-recovery'),
        ).toBeVisible();
        await certifyConfirmation(page, 'ownfleet', '07-driver-recovery');
        await dismissConfirmation(page);

        // Remove expense (no confirmation existed before).
        await page
            .getByRole('button', { name: 'Remove', exact: true })
            .first()
            .click();
        await expect(
            page.getByTestId('ownfleet-expense-remove-consequences'),
        ).toBeVisible();
        await certifyConfirmation(page, 'ownfleet', '08-expense-remove');
        await dismissConfirmation(page);

        // Bilty status change — Mark In Progress.
        await page.getByRole('button', { name: 'Mark In Progress' }).click();
        await expect(
            page.getByTestId('ownfleet-trip-dispatch-confirmation'),
        ).toBeVisible();
        await expect(
            page.getByTestId('confirmation-status-change'),
        ).toBeVisible();
        await certifyConfirmation(
            page,
            'ownfleet',
            '09-bilty-mark-in-progress',
        );
        await dismissConfirmation(page);

        // Trip workspace — multi-point pickup, drop and allocation.
        await page.goto(tripPath!);
        const pickupForm = page.locator('form[action$="/pickups"]');
        await selectOptionIndex(pickupForm.locator('#pickup_station_id'), 0);
        await pickupForm
            .locator('input[name="goods_description"]')
            .fill('E2E confirm pickup');
        await pickupForm.locator('input[name="weight"]').fill('10');
        await pickupForm
            .locator('input[name="pickup_date"]')
            .fill(todayIsoDate());
        await pickupForm.getByRole('button', { name: 'Add pickup' }).click();
        await expect(
            page.getByTestId('ownfleet-pickup-confirmation'),
        ).toBeVisible();
        await certifyConfirmation(page, 'ownfleet', '10-pickup-add');
        await confirmOwnFleetDialog(page, 'Add Pickup');

        const dropForm = page.locator('form[action$="/drops"]');
        await selectOptionIndex(dropForm.locator('#drop_station_id'), 1);
        await dropForm.getByRole('button', { name: 'Add drop' }).click();
        await certifyConfirmation(page, 'ownfleet', '11-drop-add');
        await confirmOwnFleetDialog(page, 'Add Drop');

        const allocationForm = page.locator('form[action$="/allocations"]');
        const fillAllocation = async (
            weight: string,
            freight: string,
        ): Promise<void> => {
            await allocationForm
                .locator('select[name="trip_pickup_id"]')
                .selectOption({ index: 1 });
            await allocationForm
                .locator('select[name="trip_drop_id"]')
                .selectOption({ index: 1 });
            await allocationForm
                .locator('input[name="allocation_weight"]')
                .fill(weight);
            await allocationForm.locator('input[name="rate"]').fill('1000');
            await allocationForm.locator('input[name="freight"]').fill(freight);
            await allocationForm.locator('input[name="distance"]').fill('120');
            await allocationForm
                .getByRole('button', { name: 'Save allocation' })
                .click();
        };
        await fillAllocation('6', '6000');
        await expect(
            page.getByTestId('ownfleet-allocation-confirmation'),
        ).toBeVisible();
        await certifyConfirmation(page, 'ownfleet', '12-allocation-add');
        await confirmOwnFleetDialog(page, 'Save Allocation');

        await fillAllocation('10', '10000');
        await expect(page.getByTestId('change-comparison-table')).toBeVisible();
        await certifyConfirmation(page, 'ownfleet', '13-allocation-update');
        await confirmOwnFleetDialog(page, 'Update Allocation');

        // Point removals replace window.confirm.
        const removeButtons = page.getByRole('button', {
            name: 'Remove',
            exact: true,
        });
        await removeButtons.nth(0).click();
        await expect(
            page.getByTestId('ownfleet-remove-pickup-confirmation'),
        ).toBeVisible();
        await expect(
            page.getByTestId('ownfleet-removed-allocations'),
        ).toBeVisible();
        await certifyConfirmation(page, 'ownfleet', '14-pickup-remove');
        await dismissConfirmation(page);

        await removeButtons.nth(1).click();
        await expect(
            page.getByTestId('ownfleet-remove-drop-confirmation'),
        ).toBeVisible();
        await certifyConfirmation(page, 'ownfleet', '15-drop-remove');
        await dismissConfirmation(page);

        await removeButtons.nth(2).click();
        await expect(
            page.getByTestId('ownfleet-remove-allocation-confirmation'),
        ).toBeVisible();
        await certifyConfirmation(page, 'ownfleet', '16-allocation-remove');
        await dismissConfirmation(page);

        // Pending trip delete.
        await page.getByRole('button', { name: 'Delete pending trip' }).click();
        await certifyConfirmation(page, 'ownfleet', '17-trip-delete');
        await dismissConfirmation(page);

        // Dispatch from the Trip workspace.
        await page.getByRole('button', { name: 'Dispatch trip' }).click();
        await page.locator('#trip-movement-odometer').fill('8800');
        await expect(
            page.getByTestId('ownfleet-trip-movement-consequences'),
        ).toBeVisible();
        await certifyConfirmation(page, 'ownfleet', '18-trip-dispatch');
        await confirmOwnFleetDialog(page, 'Confirm Dispatch');

        // Delivery completion — server errors stay inside the dialog.
        await page.getByRole('button', { name: 'Complete trip' }).click();
        await page.locator('#trip-movement-odometer').fill('8700');
        await confirmationDialog(page)
            .getByRole('button', { name: 'Confirm Delivery' })
            .click();
        await expect(page.locator('#trip-movement-odometer')).toHaveAttribute(
            'aria-invalid',
            'true',
            { timeout: 45_000 },
        );
        await expect(confirmationDialog(page)).toBeVisible();
        await page.locator('#trip-movement-odometer').fill('9120');
        await expect(
            page.getByTestId('ownfleet-trip-complete-confirmation'),
        ).toBeVisible();
        await certifyConfirmation(page, 'ownfleet', '19-trip-complete');
        await dismissConfirmation(page);

        // Cancellation requires a reason and records it.
        await page.getByRole('button', { name: 'Cancel trip' }).click();
        await expect(
            page.getByTestId('ownfleet-trip-cancel-impact'),
        ).toBeVisible();
        await certifyConfirmation(page, 'ownfleet', '20-trip-cancel');
        await confirmationDialog(page)
            .getByRole('button', { name: 'Cancel Trip' })
            .click();
        await expect(
            confirmationDialog(page).getByText(
                'Cancellation Reason is required.',
            ),
        ).toBeVisible();
        await page
            .getByLabel('Cancellation Reason')
            .fill(`E2E confirmation certification ${runId}`);
        await confirmOwnFleetDialog(page, 'Cancel Trip');
        await expect(page.getByText('Cancelled').first()).toBeVisible({
            timeout: 15_000,
        });
    });
});
