import { expect, test, type Page } from '@playwright/test';
import { loginAndEnterBrokerBranch } from '../fixtures/broker-workflow';

const SCREENSHOTS = 'storage/visual-certification/party-master-tds-dialog';
const TRANSPORTER_PARTY = 'Demo Broker No Declaration Transporter';

async function selectGeography(page: Page): Promise<void> {
    const panel = page.locator('[data-searchable-combobox-panel]');
    await page.locator('#state_id-trigger').click();
    await page.getByPlaceholder(/search state/i).fill('Maharashtra');
    await panel.getByRole('option', { name: /^Maharashtra$/i }).click();
    await page.locator('#city_id-trigger').click();
    await page.getByPlaceholder(/search city/i).fill('Pune');
    await panel.getByRole('option', { name: /^Pune$/i }).click();
}

/** Selects only the given role (the create form pre-selects Customer). */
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

async function openPartyEdit(page: Page, name: string): Promise<void> {
    await page.goto(`/parties?q=${encodeURIComponent(name)}`);
    const row = page.getByRole('row').filter({ hasText: name }).first();
    await expect(row).toBeVisible({ timeout: 20_000 });
    await row.getByRole('link', { name: 'Edit party' }).click();
}

async function setTransporterTds(
    page: Page,
    panStatus: 'Active' | 'Inactive',
    declaration: 'Yes' | 'No',
): Promise<void> {
    const panel = page.getByTestId('transporter-tds-panel');
    await panel
        .getByRole('radiogroup', { name: /pan status/i })
        .getByRole('radio', { name: panStatus, exact: true })
        .check();
    await panel
        .getByRole('radiogroup', { name: /declaration received/i })
        .getByRole('radio', { name: declaration, exact: true })
        .check();
}

test.describe('Party confirmation dialog shows the applicable TDS', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('create dialog highlights TDS, declaration and PAN status with warnings', async ({
        page,
    }) => {
        test.setTimeout(120_000);
        await page.setViewportSize({ width: 1366, height: 900 });
        await loginAndEnterBrokerBranch(page);
        await page.goto('/parties/create');

        await chooseOnlyRole(page, 'Transporter');
        await page.locator('#name').fill('E2E TDS Dialog Haulage');
        await page.locator('#contact_number').fill('9000000321');
        await selectGeography(page);
        await page.locator('#transporter_pan').fill('ABCCE1234F');
        await setTransporterTds(page, 'Inactive', 'No');
        await expect(page.getByTestId('tds-preview-panel')).toContainText(/%/, {
            timeout: 15_000,
        });

        await page.getByRole('button', { name: 'Save', exact: true }).click();
        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();

        const rate = dialog.locator('[data-financial-role="tds"]').filter({
            hasText: /^\d+(\.\d+)?%$/,
        });
        await expect(rate).toBeVisible({ timeout: 15_000 });
        await expect(rate).toHaveCSS('font-weight', '700');
        await expect(dialog.getByTestId('declaration-status')).toHaveText(
            'Declaration Not Submitted',
        );
        await expect(dialog.getByTestId('declaration-status')).toHaveAttribute(
            'data-badge-tone',
            'warning',
        );
        await expect(dialog.getByTestId('pan-status')).toHaveText(
            'PAN Inactive',
        );
        await expect(dialog.getByTestId('pan-status')).toHaveAttribute(
            'data-badge-tone',
            'danger',
        );

        const warnings = dialog.getByTestId('confirmation-warnings');
        await expect(warnings).toContainText(
            'declaration has not been received',
        );
        await expect(warnings).toContainText('PAN is inactive');
        await page.screenshot({
            path: `${SCREENSHOTS}/create-inactive-1366.png`,
            fullPage: true,
        });

        // Warnings stay informational: the dialog can still be dismissed and re-opened,
        // and the confirm action is enabled.
        await expect(
            dialog.getByRole('button', { name: 'Confirm & Create' }),
        ).toBeEnabled();
        await dialog.getByRole('button', { name: 'Back to Edit' }).click();
        await expect(dialog).toHaveCount(0);

        await setTransporterTds(page, 'Active', 'Yes');
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(dialog.getByTestId('pan-status')).toHaveText('PAN Active');
        await expect(dialog.getByTestId('declaration-status')).toHaveText(
            'Declaration Submitted',
        );
        await expect(dialog.getByTestId('confirmation-warnings')).toHaveCount(
            0,
        );
        await page.screenshot({
            path: `${SCREENSHOTS}/create-active-declared-1366.png`,
            fullPage: true,
        });
    });

    test('create dialog shows 0% explicitly when no TDS is deducted', async ({
        page,
    }) => {
        test.setTimeout(120_000);
        await page.setViewportSize({ width: 1366, height: 900 });
        await loginAndEnterBrokerBranch(page);
        await page.goto('/parties/create');

        await chooseOnlyRole(page, 'Transporter');
        await page.locator('#name').fill('E2E Zero TDS Haulage');
        await page.locator('#contact_number').fill('9000000322');
        await selectGeography(page);
        await page.locator('#transporter_pan').fill('ABCPE1234F');
        await page.locator('#goods_vehicles_count').fill('4');
        await setTransporterTds(page, 'Active', 'Yes');
        await expect(page.getByTestId('tds-preview-panel')).toContainText(
            '0%',
            { timeout: 15_000 },
        );

        await page.getByRole('button', { name: 'Save', exact: true }).click();
        const dialog = page.getByRole('dialog');
        await expect(
            dialog
                .locator('[data-financial-role="tds"]')
                .filter({ hasText: /^0%$/ }),
        ).toBeVisible({ timeout: 15_000 });
        await page.screenshot({
            path: `${SCREENSHOTS}/create-zero-1366.png`,
            fullPage: true,
        });
    });

    test('create dialog omits TDS for roles without the Transporter role', async ({
        page,
    }) => {
        test.setTimeout(120_000);
        await page.setViewportSize({ width: 1366, height: 900 });
        await loginAndEnterBrokerBranch(page);
        await page.goto('/parties/create');

        await chooseOnlyRole(page, 'Customer');
        await page.locator('#name').fill('E2E No TDS Customer');
        await page.locator('#contact_number').fill('9000000323');
        await selectGeography(page);
        await page.getByRole('button', { name: 'Save', exact: true }).click();

        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();
        await expect(dialog.getByText('Applicable TDS')).toHaveCount(0);
        await expect(dialog.getByTestId('confirmation-warnings')).toHaveCount(
            0,
        );
    });

    test('edit dialog highlights the previous and revised TDS rates', async ({
        page,
    }) => {
        test.setTimeout(120_000);
        await page.setViewportSize({ width: 1366, height: 900 });
        await loginAndEnterBrokerBranch(page);
        await openPartyEdit(page, TRANSPORTER_PARTY);

        await expect(page.getByTestId('transporter-tds-panel')).toBeVisible();
        await setTransporterTds(page, 'Active', 'Yes');
        await expect(page.getByTestId('tds-preview-panel')).toContainText(/%/, {
            timeout: 15_000,
        });
        await page.locator('#remark').fill('E2E declaration received');
        await page.getByRole('button', { name: 'Save', exact: true }).click();

        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();
        const tdsRow = dialog
            .getByRole('row')
            .filter({ hasText: 'Applicable TDS' });
        await expect(tdsRow).toBeVisible({ timeout: 15_000 });
        await expect(
            tdsRow.locator('[data-review-tone="warning"]'),
        ).toHaveCount(2);
        await page.screenshot({
            path: `${SCREENSHOTS}/edit-rate-change-1366.png`,
            fullPage: true,
        });
    });
    test('quick-add transporter dialog shows the engine TDS and warnings', async ({
        page,
    }) => {
        test.setTimeout(120_000);
        await page.setViewportSize({ width: 1366, height: 900 });
        await loginAndEnterBrokerBranch(page);
        await page.goto('/vehicles/create');
        await page.locator('select#ownership').selectOption('market');

        await page
            .locator('[data-searchable-combobox-label-row="owner_party_id"]')
            .locator('[data-quick-add-action]')
            .click();
        const sheet = page.getByRole('dialog');
        await sheet.locator('#quick-party-name').fill('E2E Quick TDS Owner');
        await sheet.locator('#quick-party-contact_number').fill('9000000324');
        await sheet.locator('#quick-party-transporter_pan').fill('ABCCE1234F');
        await sheet
            .getByRole('radiogroup', { name: /pan status/i })
            .getByRole('radio', { name: 'Inactive', exact: true })
            .check();
        await sheet
            .getByRole('radiogroup', { name: /declaration received/i })
            .getByRole('radio', { name: 'No', exact: true })
            .check();
        await expect(sheet.getByTestId('tds-preview-panel')).toContainText(
            '%',
            { timeout: 15_000 },
        );
        await sheet.getByRole('button', { name: 'Review & create' }).click();

        const dialog = page.getByRole('dialog', {
            name: /^Confirm (Truck Owner|Agency)/,
        });
        await expect(
            dialog
                .locator('[data-financial-role="tds"]')
                .filter({ hasText: /^\d+(\.\d+)?%$/ }),
        ).toBeVisible({ timeout: 15_000 });
        await expect(dialog.getByTestId('pan-status')).toHaveText(
            'PAN Inactive',
        );
        await expect(dialog.getByTestId('confirmation-warnings')).toContainText(
            'PAN is inactive',
        );
        await expect(
            dialog.getByRole('button', { name: 'Confirm & Create' }),
        ).toBeEnabled();
        await page.screenshot({
            path: `${SCREENSHOTS}/quick-add-1366.png`,
            fullPage: true,
        });
    });
});
