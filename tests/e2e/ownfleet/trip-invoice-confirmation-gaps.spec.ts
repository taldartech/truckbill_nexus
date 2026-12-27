import { expect, test } from '@playwright/test';
import { demoCredentials, loginAs } from '../fixtures/auth';
import { certifyConfirmation } from '../fixtures/confirmation-certification';
import { enterDemoAlphaBranch } from '../fixtures/demo-workspace';

test.describe('OwnFleet invoice payment confirmation (unified broker show)', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('reviews a customer payment and returns to the form', async ({
        page,
    }) => {
        test.setTimeout(180_000);
        const { email, password } = demoCredentials();
        await loginAs(page, email, password);
        await enterDemoAlphaBranch(page);

        await page.goto('/invoices?source=own_fleet');
        const row = page.getByRole('row', { name: /DEMO-OF-INV-PARTIAL/ });
        await row.getByRole('link', { name: 'View invoice' }).click();
        await page.getByRole('tab', { name: /Payments/i }).click();
        await expect(page.locator('#broker-invoice-payment-form')).toBeVisible({
            timeout: 15_000,
        });
        await page.locator('#amount_received').fill('1000');
        await page.locator('#reference').fill('UTR-CERT');
        await page.locator('#payment_mode').fill('NEFT');
        await page
            .locator('#broker-invoice-payment-form')
            .getByRole('button', { name: 'Receive Payment' })
            .click();
        const payment = await certifyConfirmation(
            page,
            'b-invoices',
            'customer-receipt-ownfleet-partial',
        );
        await expect(payment).toContainText('Confirm Customer Receipt');
        await expect(
            payment.getByTestId('customer-receipt-summary'),
        ).toBeVisible();
        await expect(payment).toContainText('UTR-CERT');
        await payment.getByRole('button', { name: 'Back to Edit' }).click();
        await expect(page.locator('#amount_received')).toHaveValue(
            /1000(\.00)?/,
        );
        await expect(page.locator('#reference')).toHaveValue('UTR-CERT');
    });
});
