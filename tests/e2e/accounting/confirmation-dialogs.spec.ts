import { expect, test, type Locator, type Page } from '@playwright/test';
import { demoCredentials, loginAs } from '../fixtures/auth';
import { certifyConfirmation } from '../fixtures/confirmation-certification';
import { enterDemoAlphaBranch } from '../fixtures/demo-workspace';
import { todayIsoDate } from '../fixtures/ist-dates';

/**
 * Accounting confirmations (Area E): ledger review, balance blocking and
 * reversal. Reviews are dismissed except one journal that is posted and then
 * reversed through its confirmation, leaving the books net unchanged.
 */
const LONG_NARRATION =
    'Quarter-end settlement of Western Region transport receivables with consolidated bank charges and documentation fees';

function confirmationDialog(page: Page): Locator {
    return page.getByTestId('confirmation-dialog');
}

async function dismiss(page: Page, label = 'Back to Edit'): Promise<void> {
    await confirmationDialog(page)
        .getByRole('button', { name: label, exact: true })
        .click();
    await expect(confirmationDialog(page)).toHaveCount(0);
}

async function pickLedger(page: Page, index: number, optionIndex: number) {
    const select = page.locator(`#voucher-line-ledger-${index}`);
    const value = await select
        .locator('option[value]:not([value=""])')
        .nth(optionIndex)
        .getAttribute('value');
    await select.selectOption(value ?? '');
}

/** Amount inputs auto-balance on focus, so focus settles before the typed value replaces it. */
async function fillAmount(page: Page, name: string, value: string) {
    const input = page.locator(`input[name="${name}"]`);
    await input.focus();
    await expect(input)
        .not.toHaveValue(/^$/, { timeout: 2_000 })
        .catch(() => undefined);
    await input.fill(value);
    await expect(input).toHaveValue(value);
}

async function fillVoucher(
    page: Page,
    type: string,
    debit: string,
    credit: string,
): Promise<void> {
    await page.goto('/accounting/vouchers/create');
    await expect(page.locator('#voucher_type')).toBeVisible({
        timeout: 20_000,
    });
    await page.locator('#voucher_type').selectOption(type);
    await page.locator('#voucher_date').fill(todayIsoDate());
    await page.locator('#narration').fill(LONG_NARRATION);
    await pickLedger(page, 0, 0);
    await pickLedger(page, 1, 1);
    await fillAmount(page, 'lines[0][debit_amount]', debit);
    await fillAmount(page, 'lines[1][credit_amount]', credit);
}

test.describe('Accounting confirmation dialogs', () => {
    test.describe.configure({ mode: 'serial' });

    test.beforeEach(async ({ page }) => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
        test.setTimeout(240_000);
        await page.setViewportSize({ width: 1440, height: 900 });
        const { email, password } = demoCredentials();
        await loginAs(page, email, password);
        await enterDemoAlphaBranch(page);
    });

    test('voucher review shows the ledger table and blocks unbalanced entries', async ({
        page,
    }) => {
        await fillVoucher(page, 'payment', '1234567.89', '1234567.89');
        await page.getByRole('button', { name: 'Review Voucher' }).click();
        const dialog = confirmationDialog(page);
        await expect(dialog).toHaveAttribute(
            'data-confirmation-tone',
            'payment',
        );
        await expect(dialog.getByTestId('voucher-ledger-review')).toBeVisible();
        await expect(
            dialog.getByTestId('voucher-balance-summary'),
        ).toContainText('₹12,34,567.89');
        await expect(dialog.getByTestId('confirmation-confirm')).toHaveText(
            'Confirm Payment',
        );
        await certifyConfirmation(page, 'accounting', 'voucher-create-payment');
        await dismiss(page);
        await expect(page.locator('#narration')).toHaveValue(LONG_NARRATION);

        await fillAmount(page, 'lines[1][credit_amount]', '1000000');
        await page.getByRole('button', { name: 'Review Voucher' }).click();
        await expect(dialog.getByTestId('voucher-unbalanced')).toContainText(
            '₹2,34,567.89',
        );
        await expect(dialog.getByTestId('confirmation-confirm')).toBeDisabled();
        await certifyConfirmation(
            page,
            'accounting',
            'voucher-unbalanced-blocked',
        );
        await dismiss(page);
    });

    test('journal posts through its review and is reversed through the reversal confirmation', async ({
        page,
    }) => {
        await fillVoucher(page, 'journal', '275.5', '275.5');
        await page.getByRole('button', { name: 'Review Voucher' }).click();
        const dialog = confirmationDialog(page);
        await expect(dialog).toHaveAttribute(
            'data-confirmation-tone',
            'adjustment',
        );
        await dialog.getByRole('button', { name: 'Confirm & Create' }).click();
        await expect(page).toHaveURL(/\/accounting\/vouchers\/[0-9a-f-]+$/, {
            timeout: 30_000,
        });

        await expect(page.getByText(/^Voucher .+ posted\.$/)).toBeHidden({
            timeout: 15_000,
        });
        await page.getByRole('button', { name: 'Reverse Voucher' }).click();
        await expect(dialog).toHaveAttribute(
            'data-confirmation-tone',
            'cancel',
        );
        await expect(
            dialog.getByTestId('voucher-reversal-review'),
        ).toBeVisible();
        await expect(
            dialog.getByTestId('confirmation-consequences'),
        ).toContainText('marked Reversed permanently');
        await dialog.getByRole('button', { name: 'Confirm Reversal' }).click();
        await expect(
            dialog.getByText('Reversal Reason is required.'),
        ).toBeVisible();
        await dialog
            .locator('#confirmation-reason')
            .fill('E2E confirmation reversal check');

        try {
            await certifyConfirmation(page, 'accounting', 'voucher-reversal');
        } finally {
            await dialog
                .getByRole('button', { name: 'Confirm Reversal' })
                .click();
            await expect(dialog).toHaveCount(0, { timeout: 30_000 });
        }
    });

    test('fund transfer review shows the contra entry and blocks same-account transfers', async ({
        page,
    }) => {
        await page.goto('/accounting/fund-transfers/create');
        await page.locator('#amount').fill('50000');
        await page.locator('#narration').fill(LONG_NARRATION);
        await page.getByRole('button', { name: 'Review Transfer' }).click();
        const dialog = confirmationDialog(page);
        await expect(dialog.getByTestId('voucher-ledger-review')).toContainText(
            'Dr · Bank',
        );
        await certifyConfirmation(page, 'accounting', 'fund-transfer');
        await dismiss(page);

        await page.locator('#to_ledger').selectOption('cash');
        await page.getByRole('button', { name: 'Review Transfer' }).click();
        await expect(dialog.getByTestId('voucher-unbalanced')).toBeVisible();
        await expect(dialog.getByTestId('confirmation-confirm')).toBeDisabled();
        await certifyConfirmation(
            page,
            'accounting',
            'fund-transfer-same-account-blocked',
        );
        await dismiss(page);
    });

    test('opening balance review totals the opening lines', async ({
        page,
    }) => {
        await page.goto('/accounting/opening-balances/create');
        for (const index of [0, 1]) {
            const select = page.locator(`#opening-line-ledger-${index}`);
            const value = await select
                .locator('option[value]:not([value=""])')
                .nth(index)
                .getAttribute('value');
            await select.selectOption(value ?? '');
        }
        await fillAmount(page, 'lines[0][debit_amount]', '987654.32');
        await fillAmount(page, 'lines[1][credit_amount]', '987654.32');
        await page
            .getByRole('button', { name: 'Review Opening Balances' })
            .click();
        const dialog = confirmationDialog(page);
        await expect(
            dialog.getByTestId('voucher-balance-summary'),
        ).toContainText('₹9,87,654.32');
        await certifyConfirmation(page, 'accounting', 'opening-balances');
        await dismiss(page);
    });

    test('activation cutover and catch-up require review', async ({ page }) => {
        await page.goto('/accounting/activation');
        const catchUp = page.getByRole('button', { name: 'Review Catch-up' });
        await expect(catchUp).toBeVisible({ timeout: 20_000 });
        const cutover = page.getByRole('button', {
            name: 'Review Accounting Cutover',
        });
        if (await cutover.isEnabled()) {
            await cutover.click();
            await certifyConfirmation(page, 'accounting', 'activation-cutover');
            await dismiss(page);
        }
        if (await catchUp.isEnabled()) {
            await catchUp.click();
            await expect(
                confirmationDialog(page).getByRole('heading', {
                    name: 'Confirm Accounting Catch-up',
                }),
            ).toBeVisible();
            await certifyConfirmation(
                page,
                'accounting',
                'activation-catch-up',
            );
            await dismiss(page);
        }
    });
});
