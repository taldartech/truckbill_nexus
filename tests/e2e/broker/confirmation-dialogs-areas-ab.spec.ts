import { expect, test, type Page } from '@playwright/test';
import {
    createBrokerLrAndContinueToHire,
    loginAndEnterBrokerBranch,
    selectMarketVehicle,
    selectOptionAt,
} from '../fixtures/broker-workflow';
import { certifyConfirmation } from '../fixtures/confirmation-certification';

const DESKTOP = { width: 1440, height: 900 };

async function dismiss(page: Page, label: string): Promise<void> {
    const dialog = page.getByTestId('confirmation-dialog');
    await dialog.getByRole('button', { name: label, exact: true }).click();
    await expect(dialog).toBeHidden();
}

test.describe('Confirmation dialogs — Bilty, Hires, Payments and Invoices', () => {
    test.describe.configure({ mode: 'serial' });

    let hirePath = '';

    test.beforeEach(async ({ page }) => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
        await page.setViewportSize(DESKTOP);
        await loginAndEnterBrokerBranch(page);
    });

    test('Pay To confirmation shows tax, bank and book balance panels', async ({
        page,
    }) => {
        await page.goto('/lorry-receipts/create');
        await selectMarketVehicle(page);
        const ownerPill = page.getByRole('button', { name: 'Truck Owner' });
        test.skip(
            await ownerPill.isDisabled(),
            'No owner payee on demo truck.',
        );
        await ownerPill.click();
        await expect(
            page
                .getByTestId('confirmation-dialog')
                .getByText('Available Book Balance'),
        ).toBeVisible({ timeout: 15_000 });

        const dialog = await certifyConfirmation(
            page,
            'a-bilty-hires',
            'pay-to',
        );
        await expect(dialog).toHaveAttribute(
            'data-confirmation-tone',
            'create',
        );
        await expect(dialog.getByText('Tax', { exact: true })).toBeVisible();
        await expect(dialog.getByTestId('payee-tds-rate')).toBeVisible();
        await expect(dialog.getByText('Available Book Balance')).toBeVisible();
        await dialog.getByRole('button', { name: 'Confirm Payee' }).click();
        await expect(dialog).toBeHidden();
    });

    test('Lorry Hire create, voucher payment, edit and cancellation reviews', async ({
        page,
    }) => {
        test.setTimeout(300_000);
        await createBrokerLrAndContinueToHire(
            page,
            `E2E confirm ${Date.now()}`,
        );
        await page.locator('#rate_0').fill('7500');
        await page.getByRole('button', { name: 'Create Lorry Hire' }).click();

        const createDialog = await certifyConfirmation(
            page,
            'a-bilty-hires',
            'lorry-hire-create',
        );
        await expect(
            createDialog.getByRole('heading', { name: 'Confirm Lorry Hire' }),
        ).toBeVisible();
        await expect(
            createDialog.getByTestId('hire-goods-review'),
        ).toBeVisible();
        await expect(
            createDialog.getByText('Before TDS withholding'),
        ).toBeVisible();
        await expect(
            createDialog.getByText(/\d\.\d{3,}\s*%|₹[\d,]+\.\d{3,}/),
        ).toHaveCount(0);
        await dismiss(page, 'Back to Edit');
        await expect(page.locator('#rate_0')).toHaveValue('7500.00');

        await page.getByRole('button', { name: 'Create Lorry Hire' }).click();
        await page
            .getByTestId('confirmation-dialog')
            .getByRole('button', { name: 'Confirm & Create' })
            .click();
        await expect(page).toHaveURL(/\/broker\/lorry-hires\/[0-9a-f-]+$/, {
            timeout: 30_000,
        });
        hirePath = new URL(page.url()).pathname;

        await page.getByRole('button', { name: 'Voucher Payment' }).click();
        const payDialog = page.getByRole('dialog');
        await expect(payDialog.getByText('Book Balance').first()).toBeVisible({
            timeout: 15_000,
        });
        await payDialog
            .getByLabel(/Payment amount for/)
            .first()
            .fill('1000');
        await payDialog.locator('#voucher_payment_mode').selectOption('cash');
        await selectOptionAt(page, '#voucher_bank_cash_account_id', 0);
        await payDialog.getByRole('button', { name: 'Submit Payment' }).click();

        const paymentDialog = await certifyConfirmation(
            page,
            'b-payments',
            'voucher-payment',
        );
        await expect(paymentDialog).toHaveAttribute(
            'data-confirmation-tone',
            'payment',
        );
        await expect(
            paymentDialog.getByTestId('payment-initial-status'),
        ).toContainText('In Progress');
        await expect(
            paymentDialog.getByTestId('payment-summary'),
        ).toContainText('Remaining');
        await paymentDialog
            .getByRole('button', { name: 'Confirm Payment', exact: true })
            .click();
        await expect(paymentDialog).toBeHidden({ timeout: 20_000 });

        await page.goto(`${hirePath}/edit`);
        const rate = page.locator('#rate_0');
        await expect(rate).toBeVisible({ timeout: 15_000 });
        await rate.fill('7600');
        await page.locator('#edit_remark').fill('E2E confirmation rate review');
        await page.getByRole('button', { name: 'Review changes' }).click();
        const editDialog = await certifyConfirmation(
            page,
            'a-bilty-hires',
            'lorry-hire-edit',
        );
        await expect(
            editDialog.getByTestId('change-comparison-table'),
        ).toBeVisible();
        await expect(
            editDialog.getByTestId('confirmation-edit-remark'),
        ).toContainText('E2E confirmation rate review');
        await dismiss(page, 'Back to Edit');
        await expect(rate).toHaveValue('7600.00');

        await page.goto(hirePath);
        await page
            .locator('#cancel_reason')
            .fill('E2E cancellation review only');
        await page.getByRole('button', { name: 'Review Cancellation' }).click();
        const cancelDialog = await certifyConfirmation(
            page,
            'a-bilty-hires',
            'lorry-hire-cancel',
        );
        await expect(cancelDialog).toHaveAttribute(
            'data-confirmation-tone',
            'cancel',
        );
        await expect(
            cancelDialog.getByTestId('lorry-hire-cancel-vouchers'),
        ).toBeVisible();
        await dismiss(page, 'Go Back');
    });

    test('Voucher status, voucher edit and Book Balance confirmations', async ({
        page,
    }) => {
        await page.goto('/broker/vouchers');
        const mark = page
            .getByRole('button', {
                name: /^Change Status to (In Progress|Paid)$/,
            })
            .first();
        await expect(mark).toBeVisible({ timeout: 15_000 });
        await mark.click();
        const statusDialog = await certifyConfirmation(
            page,
            'b-payments',
            'voucher-status',
        );
        await expect(
            statusDialog.getByTestId('voucher-status-consequences'),
        ).toBeVisible();
        await dismiss(page, 'Go Back');

        await page.getByRole('link', { name: 'Open voucher' }).first().click();
        await expect(page).toHaveURL(/\/broker\/vouchers\/[0-9a-f-]+/);
        const editLink = page
            .getByRole('link', { name: 'Edit voucher' })
            .first();
        if (await editLink.isVisible().catch(() => false)) {
            await editLink.click();
            await page.locator('#amount').fill('900');
            await page.locator('#remark').fill('E2E voucher edit review');
            await page.getByRole('button', { name: 'Save changes' }).click();
            const editDialog = await certifyConfirmation(
                page,
                'b-payments',
                'voucher-edit',
            );
            await expect(
                editDialog.getByTestId('change-comparison-table'),
            ).toContainText('Payment Amount');
            await expect(
                editDialog.getByTestId('voucher-edit-summary'),
            ).toBeVisible();
            await dismiss(page, 'Back to Edit');
            await expect(page.locator('#amount')).toHaveValue('900.00');
        }

        await page.goto('/broker/transporter-balances');
        await page
            .locator('tbody tr')
            .first()
            .getByRole('button', { name: 'Book Balance' })
            .click();
        const bbDialog = page.getByRole('dialog');
        await bbDialog.locator('#bb_amount').fill('2500');
        await bbDialog.locator('#bb_payment_mode').selectOption('cash');
        await bbDialog
            .getByRole('button', { name: 'Review transaction' })
            .click();
        const bookDialog = await certifyConfirmation(
            page,
            'b-payments',
            'book-balance',
        );
        await expect(
            bookDialog.getByTestId('book-balance-confirmation-summary'),
        ).toContainText('Book Balance After');
        await dismiss(page, 'Back to Edit');
        await expect(bbDialog.locator('#bb_amount')).toHaveValue('2500.00');
    });

    test('Bilty register delete and status confirmations', async ({ page }) => {
        await page.goto('/lorry-receipts');
        const deleteAction = page
            .getByRole('button', { name: /^Delete Bilty / })
            .first();
        if (await deleteAction.isVisible().catch(() => false)) {
            await deleteAction.click();
            const dialog = await certifyConfirmation(
                page,
                'a-bilty-hires',
                'bilty-delete',
            );
            await expect(dialog).toHaveAttribute(
                'data-confirmation-tone',
                'delete',
            );
            await expect(
                dialog.getByTestId('bilty-removal-consequences'),
            ).toBeVisible();
            await dismiss(page, 'Go Back');
        }

        const statusAction = page
            .getByRole('button', { name: /^Change Status to / })
            .first();
        if (await statusAction.isVisible().catch(() => false)) {
            await statusAction.click();
            const dialog = await certifyConfirmation(
                page,
                'a-bilty-hires',
                'bilty-status',
            );
            await expect(dialog).toHaveAttribute(
                'data-confirmation-tone',
                'status',
            );
            await dismiss(page, 'Go Back');
        }
    });

    test('Invoice create, custom invoice, receipt, edit and cancel confirmations', async ({
        page,
    }) => {
        test.setTimeout(240_000);
        await page.goto('/broker/custom-invoices/create');
        await selectOptionAt(page, '#billing_customer_party_id', 0);
        await page.locator('#lr_number').fill('E2E-CUSTOM-LR');
        await page.locator('#amount').fill('1250.5');
        await page
            .getByRole('button', { name: 'Create Custom Invoice' })
            .click();
        const customDialog = await certifyConfirmation(
            page,
            'b-invoices',
            'custom-invoice-create',
        );
        await expect(
            customDialog.getByTestId('custom-invoice-summary'),
        ).toContainText('1,250.50');
        await dismiss(page, 'Back to Edit');
        await expect(page.locator('#amount')).toHaveValue('1250.50');

        await page.goto('/invoices/ftl/create');
        await selectOptionAt(page, '#billing_customer_party_id', 0);
        await expect(page).toHaveURL(/customer_id=/, { timeout: 15_000 });
        const groupCheckbox = page
            .getByRole('checkbox', { name: /^Select all Bilties in / })
            .first();
        test.skip(
            !(await groupCheckbox.isVisible().catch(() => false)),
            'No uninvoiced demo Bilty.',
        );
        await groupCheckbox.check();
        const review = page.getByTestId('ftl-review-invoice');
        await expect(review).toBeEnabled({ timeout: 15_000 });
        await review.click();
        const createDialog = await certifyConfirmation(
            page,
            'b-invoices',
            'invoice-create',
        );
        await expect(
            createDialog.getByTestId('ftl-confirmation-final-amount'),
        ).toBeVisible();
        await expect(
            createDialog.getByTestId('ftl-confirmation-bilties'),
        ).toBeVisible();
        await dismiss(page, 'Back to Edit');
        await expect(groupCheckbox).toBeChecked();

        await review.click();
        await page
            .getByTestId('confirmation-dialog')
            .getByRole('button', { name: 'Confirm & Create Invoice' })
            .click();
        await expect(page).toHaveURL(/\/broker\/invoices\/[0-9a-f-]+$/, {
            timeout: 30_000,
        });

        await page.getByRole('tab', { name: 'Payments' }).click();
        const savePayment = page.getByRole('button', { name: 'Save payment' });
        if (await savePayment.isVisible().catch(() => false)) {
            await page.locator('input[name="amount_received"]').fill('100');
            await page.locator('input[name="tds_amount"]').fill('10');
            await savePayment.click();
            const receipt = await certifyConfirmation(
                page,
                'b-invoices',
                'customer-receipt',
            );
            await expect(
                receipt.getByTestId('customer-receipt-summary'),
            ).toContainText('Remaining Outstanding');
            await dismiss(page, 'Back to Edit');
        }

        const cancelInvoice = page.getByRole('button', {
            name: 'Cancel Invoice',
        });
        if (await cancelInvoice.isVisible().catch(() => false)) {
            await cancelInvoice.click();
            const dialog = await certifyConfirmation(
                page,
                'b-invoices',
                'invoice-cancel',
            );
            await expect(
                dialog.getByTestId('invoice-removal-consequences'),
            ).toBeVisible();
            await dismiss(page, 'Go Back');
        }

        const editInvoice = page.getByRole('link', { name: 'Edit invoice' });
        if (await editInvoice.isVisible().catch(() => false)) {
            await editInvoice.click();
            await expect(page).toHaveURL(/\/invoices\/ftl\/[0-9a-f-]+\/edit$/);
            await page.locator('#remark').fill('E2E edit remark preview');
            await page.getByTestId('ftl-review-invoice').click();
            const dialog = await certifyConfirmation(
                page,
                'b-invoices',
                'invoice-edit',
            );
            await expect(
                dialog.getByTestId('change-comparison-table'),
            ).toContainText('E2E edit remark preview');
            await dismiss(page, 'Back to Edit');
        }
    });
});
