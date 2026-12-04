import { expect, test } from '@playwright/test';
import { loginAs } from '../fixtures/auth';
import { confirmBranchEntryDialog } from '../fixtures/branch-entry';
import { e2eEmails, e2ePassword } from '../fixtures/company-create';
import {
    loadOwnerGlobalPanelFixture,
    partyCreateUrl,
} from '../fixtures/owner-global-panel';

test.describe('Party Master transporter TDS panel', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_COMPANY_CREATE !== '1',
            'Set E2E_REQUIRE_COMPANY_CREATE=1 after e2e:seed-company-create.',
        );
    });

    test('selecting transporter shows TDS panel and live preview region', async ({
        page,
    }) => {
        await loginAs(page, e2eEmails.owner, e2ePassword());
        const fixture = loadOwnerGlobalPanelFixture();

        await page.goto('/management/branches');
        await page.locator('#company').selectOption(fixture.shared.company_id);
        await page.getByRole('button', { name: /apply/i }).click();
        await expect(page).toHaveURL(new RegExp(fixture.shared.company_id));
        await page
            .getByRole('button', { name: 'Enter Branch Panel' })
            .first()
            .click();
        await confirmBranchEntryDialog(page);
        await expect(page).toHaveURL(/\/operations\/?$/);

        await page.goto(partyCreateUrl());
        await expect(page.getByRole('heading', { level: 1 })).toHaveText(
            'Create party',
        );

        await expect(page.getByTestId('transporter-tds-panel')).toHaveCount(0);

        await page.getByRole('checkbox', { name: /transporter/i }).click();

        const tdsPanel = page.getByTestId('transporter-tds-panel');
        await expect(tdsPanel).toBeVisible();
        const panStatus = tdsPanel.getByRole('radiogroup', {
            name: /pan status/i,
        });
        await expect(panStatus.getByRole('radio')).toHaveCount(2);
        await expect(
            panStatus.getByRole('radio', { name: 'Active', exact: true }),
        ).toBeVisible();
        await expect(
            panStatus.getByRole('radio', { name: 'Inactive', exact: true }),
        ).toBeVisible();
        const declaration = tdsPanel.getByRole('radiogroup', {
            name: /declaration received/i,
        });
        await expect(declaration.getByRole('radio')).toHaveCount(2);
        await declaration
            .getByRole('radio', { name: 'Yes', exact: true })
            .check();
        await panStatus
            .getByRole('radio', { name: 'Active', exact: true })
            .check();
        await expect(page.getByLabel(/goods vehicles count/i)).toBeVisible();
        await expect(page.getByText(/declaration type/i)).toHaveCount(0);

        const preview = page.getByTestId('tds-preview-panel');
        await expect(preview).toBeVisible();
        await expect(preview.getByTestId('applicable-tds-rate')).toBeVisible({
            timeout: 15_000,
        });
        await expect(preview.getByText(/Applicable TDS:/i)).toBeVisible();

        await page.getByLabel(/override applicable tds/i).check();
        await expect(page.getByLabel(/^tds %/i)).toBeVisible();
        await expect(page.getByLabel(/tds adjustment remark/i)).toBeVisible();
    });
});
