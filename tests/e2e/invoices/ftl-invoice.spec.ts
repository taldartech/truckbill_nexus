import { expect, type Locator, type Page, test } from '@playwright/test';
import { loginAndEnterBrokerBranch } from '../fixtures/broker-workflow';
import { certifyConfirmation } from '../fixtures/confirmation-certification';

/**
 * Unified FTL customer invoice (Broker + OwnFleet): customer-first retrieval, Memo / POD
 * grouping with NO POD last, selection, live summary, Rules §49 confirmation, creation,
 * printing, audited edit and cancellation (which returns the Bilties for the next run).
 *
 * Relies on LocalDemoWorkspaceSeeder `ensureFtlInvoiceFixtures` for "Alpha Retail Customer".
 */
const CUSTOMER = 'Alpha Retail Customer';
const MEMO_ONE = 'DEMO-FTL-MEMO-01';
const MEMO_MULTI_RATE = 'DEMO-FTL-MEMO-02';
const SCREENSHOTS = 'storage/visual-certification/ftl-invoice';

test.describe.configure({ mode: 'serial' });

let issuedNumber = '';

async function openCreateForCustomer(page: Page): Promise<void> {
    await page.goto('/invoices/ftl/create');
    await expect(
        page.getByRole('heading', { name: 'Create Invoice', level: 1 }),
    ).toBeVisible({ timeout: 20_000 });
    await expect(page.getByTestId('ftl-bilty-group')).toHaveCount(0);
    await expect(page.getByText('Invoice Details')).toHaveCount(0);

    const select = page.locator('#billing_customer_party_id');
    const option = select.locator('option', { hasText: CUSTOMER }).first();
    const customerId = await option.getAttribute('value');
    if (!customerId) {
        throw new Error(`${CUSTOMER} is not offered as a billing customer.`);
    }
    await page.goto(`/invoices/ftl/create?customer_id=${customerId}`);
    await expect(page).toHaveURL(/customer_id=/, { timeout: 15_000 });
    await expect(page.getByTestId('ftl-customer-card')).toContainText(CUSTOMER);
}

function group(page: Page, label: string): Locator {
    return page.locator(
        `[data-testid="ftl-bilty-group"][data-group-label="${label}"]`,
    );
}

async function firstOwnFleetRow(page: Page): Promise<Locator> {
    const row = group(page, 'NO POD')
        .getByTestId('ftl-bilty-row')
        .filter({ hasText: /MH12DEMO|OwnFleet/ })
        .first();
    await expect(row).toBeVisible();

    return row;
}

function certifyFtlConfirmation(
    page: Page,
    name: string,
    options: { mustFit?: boolean } = {},
): Promise<void> {
    return certifyConfirmation(page, 'ftl-invoice', name, {
        directory: SCREENSHOTS,
        mustFit: options.mustFit,
    }).then(() => undefined);
}

test.describe('Unified FTL customer invoice', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('creates, prints, edits and cancels a combined Broker + OwnFleet invoice', async ({
        page,
    }) => {
        test.setTimeout(240_000);
        await loginAndEnterBrokerBranch(page);
        await openCreateForCustomer(page);

        const groups = page.getByTestId('ftl-bilty-group');
        await expect(group(page, MEMO_ONE)).toBeVisible();
        await expect(group(page, MEMO_MULTI_RATE)).toBeVisible();
        await expect(groups.last()).toHaveAttribute(
            'data-group-label',
            'NO POD',
        );
        await expect(group(page, MEMO_ONE)).toContainText('Bilties: 2');
        await expect(group(page, MEMO_ONE)).toContainText(/\d{2}-\d{2}-\d{4}/);

        const multiRate = group(page, MEMO_MULTI_RATE)
            .getByTestId('ftl-bilty-row')
            .first();
        await expect(multiRate).toContainText('Multiple');
        await multiRate.getByRole('button', { name: /Multiple/ }).click();
        await expect(
            group(page, MEMO_MULTI_RATE).getByRole('table', {
                name: /^Goods of Bilty/,
            }),
        ).toBeVisible();

        await page
            .getByRole('checkbox', {
                name: `Select all Bilties in Memo ${MEMO_ONE}`,
            })
            .check();
        const ownFleetRow = await firstOwnFleetRow(page);
        await ownFleetRow.getByRole('checkbox').check();
        await expect(page.getByTestId('ftl-selected-count')).toContainText(
            /^3 of \d+ Bilties selected/,
        );
        await expect(
            page.getByRole('checkbox', {
                name: 'Select all Bilties in NO POD',
            }),
        ).toHaveAttribute('aria-checked', 'mixed');

        await expect(
            page.getByRole('heading', { name: 'Invoice Details' }),
        ).toBeVisible();
        const invoiceNumber = page.locator('#invoice_number');
        await expect(invoiceNumber).not.toHaveValue('');
        await expect(page.getByTestId('ftl-summary-cards')).toContainText(
            'Total Bilties',
        );
        await expect(page.getByTestId('ftl-final-amount')).toContainText('₹');

        await page.locator('#remark').fill('E2E unified FTL invoice');
        await page.getByTestId('ftl-review-invoice').click();
        await certifyFtlConfirmation(page, 'create-confirmation');

        const dialog = page.getByTestId('confirmation-dialog');
        await expect(dialog).toContainText('Invoice Information');
        await expect(dialog).toContainText('Financial Summary');
        await dialog.getByRole('button', { name: 'Back to Edit' }).click();
        await expect(dialog).toBeHidden();
        await expect(page.locator('#remark')).toHaveValue(
            'E2E unified FTL invoice',
        );
        await expect(page.getByTestId('ftl-selected-count')).toContainText(
            /^3 of/,
        );

        issuedNumber = await invoiceNumber.inputValue();
        await page.getByTestId('ftl-review-invoice').click();
        await page
            .getByRole('button', { name: 'Confirm & Create Invoice' })
            .click();
        await expect(page).toHaveURL(/\/broker\/invoices\/[0-9a-f-]+$/, {
            timeout: 30_000,
        });
        await expect(
            page.getByText(`Invoice ${issuedNumber} created.`),
        ).toBeVisible();
        const invoicePath = new URL(page.url()).pathname;
        const invoiceId = invoicePath.split('/').pop() ?? '';

        await page.getByRole('link', { name: 'Print / Preview' }).click();
        await expect(page).toHaveURL(/\/print/, { timeout: 15_000 });
        await expect(page.getByText(issuedNumber).first()).toBeVisible();

        await page.goto(`/invoices/ftl/${invoiceId}/edit`);
        await expect(
            page.getByRole('heading', { name: /Edit Invoice/, level: 1 }),
        ).toBeVisible({ timeout: 20_000 });
        await expect(page.locator('#invoice_number')).toHaveValue(issuedNumber);
        await expect(page.getByTestId('ftl-selected-count')).toContainText(
            /^3 of/,
        );
        await group(page, MEMO_MULTI_RATE)
            .getByTestId('ftl-bilty-row')
            .first()
            .getByRole('checkbox')
            .check();
        await (await firstOwnFleetRow(page)).getByRole('checkbox').uncheck();
        await page.getByTestId('ftl-review-invoice').click();
        await certifyFtlConfirmation(page, 'edit-confirmation', {
            mustFit: true,
        });

        const editDialog = page.getByTestId('confirmation-dialog');
        await expect(editDialog).toContainText('Added');
        await expect(editDialog).toContainText('Removed');
        await expect(editDialog).toContainText('Financial Difference');
        await editDialog
            .getByRole('button', { name: 'Confirm & Update Invoice' })
            .click();
        await expect(editDialog).toContainText('Edit Remark is required.');
        await editDialog
            .getByLabel(/Edit Remark/)
            .fill('E2E swap OwnFleet Bilty for multi-rate Bilty');
        await editDialog
            .getByRole('button', { name: 'Confirm & Update Invoice' })
            .click();
        await expect(page).toHaveURL(new RegExp(`${invoicePath}$`), {
            timeout: 30_000,
        });
        await expect(
            page.getByText(`Invoice ${issuedNumber} updated.`),
        ).toBeVisible();

        await page.getByRole('button', { name: 'Cancel Invoice' }).click();
        const cancelDialog = page.getByTestId('confirmation-dialog');
        await cancelDialog
            .getByLabel('Cancellation remark')
            .fill('E2E cleanup — release Bilties');
        await cancelDialog
            .getByRole('button', { name: 'Confirm Cancellation' })
            .click();
        await expect(cancelDialog).toBeHidden({ timeout: 20_000 });
        await expect(page.getByText(/Cancelled/).first()).toBeVisible();
    });

    test('paginates a large Bilty selection inside the standard confirmation', async ({
        page,
    }) => {
        await loginAndEnterBrokerBranch(page);
        await openCreateForCustomer(page);
        const groupToggles = page.getByRole('checkbox', {
            name: /^Select all Bilties in /,
        });
        for (const toggle of await groupToggles.all()) {
            await toggle.check();
        }
        const selected =
            (await page.getByTestId('ftl-selected-count').textContent()) ?? '';
        test.skip(
            Number.parseInt(selected, 10) <= 5,
            'Needs more than one confirmation page of eligible Bilties.',
        );

        await page.getByTestId('ftl-review-invoice').click();
        const dialog = page.getByTestId('confirmation-dialog');
        await expect(dialog).toHaveAttribute('data-confirmation-size', 'xl');
        const pages = dialog.getByRole('navigation', {
            name: 'Selected Bilties pages',
        });
        await expect(pages).toContainText('Page 1 of');
        await certifyFtlConfirmation(page, 'create-confirmation-paginated');
        await pages.getByRole('button', { name: 'Next' }).click();
        await expect(pages).toContainText('Page 2 of');
        await dialog.getByRole('button', { name: 'Back to Edit' }).click();
        await expect(dialog).toBeHidden();
    });

    test('rejects a duplicate manual invoice number inside the confirmation', async ({
        page,
    }) => {
        test.skip(issuedNumber === '', 'Needs the invoice issued above.');
        await loginAndEnterBrokerBranch(page);
        await openCreateForCustomer(page);
        await (await firstOwnFleetRow(page)).getByRole('checkbox').check();
        const invoiceNumber = page.locator('#invoice_number');
        await invoiceNumber.fill(issuedNumber);
        await expect(page.locator('#invoice_number_hint')).toContainText(
            'Manual number',
        );
        await page.getByTestId('ftl-review-invoice').click();
        await page
            .getByRole('button', { name: 'Confirm & Create Invoice' })
            .click();

        const dialog = page.getByTestId('confirmation-dialog');
        await expect(dialog.getByTestId('confirmation-error')).toBeVisible({
            timeout: 15_000,
        });
        await dialog.getByRole('button', { name: 'Back to Edit' }).click();
        await expect(dialog).toBeHidden();
        await expect(invoiceNumber).toHaveValue(issuedNumber);
    });

    test('reviews OwnFleet extras with particulars, invoice charge and TDS highlighting', async ({
        page,
    }) => {
        await loginAndEnterBrokerBranch(page);
        await openCreateForCustomer(page);
        await (await firstOwnFleetRow(page)).getByRole('checkbox').check();

        await page
            .locator('#particulars_mode')
            .selectOption('combined_freight');
        await page.getByRole('button', { name: 'Add charge' }).click();
        const chargeRow = page.getByTestId('ftl-invoice-charge-row').last();
        await chargeRow
            .getByTestId('ftl-invoice-charge-type')
            .selectOption({ label: 'Detention' });
        await chargeRow
            .getByTestId('ftl-invoice-charge-description')
            .fill('E2E detention');
        await chargeRow.getByTestId('ftl-invoice-charge-amount').fill('250.00');

        await expect(page.getByTestId('ftl-invoice-summary')).toContainText(
            'Invoice TDS',
        );
        await expect(page.getByTestId('ftl-final-amount')).toBeVisible();

        await page.getByTestId('ftl-review-invoice').click();
        const dialog = page.getByTestId('confirmation-dialog');
        await expect(dialog).toBeVisible({ timeout: 10_000 });
        await expect(dialog).toContainText(/Combined freight/i);
        await expect(dialog).toContainText('E2E detention');
        await expect(dialog).toContainText('Invoice TDS');
        await expect(
            dialog.getByTestId('ftl-confirmation-final-amount'),
        ).toBeVisible();
        await certifyFtlConfirmation(page, 'extras-confirmation');
        await dialog.getByRole('button', { name: 'Back to Edit' }).click();
        await expect(dialog).toBeHidden();
    });
});
